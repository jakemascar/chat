<?php
/**
 * Crawl orchestration for Concierge Scout.
 *
 * The crawler owns the queue, state, locks and cron chaining. Fetching,
 * parsing, sitemap discovery and snapshot storage live in their own classes.
 *
 * @package Concierge_Scout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Crawls the site and maintains the catalog snapshot.
 */
class CNS_Crawler {

	const TIME_BUDGET        = 20;
	const FETCH_CONCURRENCY  = 5;
	const MIN_SNAPSHOT_RATIO = 0.9;
	const MAX_FAILURE_RATIO  = 0.05;
	const LOCK_TTL           = 600;
	const BATCH_LOCK_TTL     = 300;
	const STALL_MINUTES      = 15;
	const ALERT_TRANSIENT    = 'cns_alert_sent';

	const LOCK_CRAWL = 'cns_lock_crawl';
	const LOCK_BATCH = 'cns_lock_batch';

	/**
	 * Parser errors that mean "page intentionally excluded", not "broken".
	 *
	 * @var array
	 */
	private static $skip_codes = array( 'cns_noindex', 'cns_canonical' );

	public function __construct() {
		add_action( 'cns_crawl_full', array( __CLASS__, 'run_scheduled_full' ) );
		add_action( 'cns_crawl_batch', array( __CLASS__, 'process_batch' ) );
		add_action( 'cns_crawl_refresh', array( __CLASS__, 'refresh_slice' ) );
		add_action( 'cns_crawl_watchdog', array( __CLASS__, 'watchdog' ) );
	}

	/**
	 * Custom cron interval used while a crawl is in progress.
	 *
	 * @param array $schedules Registered schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules['cns_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes', 'concierge-scout' ),
		);

		return $schedules;
	}

	/**
	 * Schedule the recurring crawl jobs.
	 */
	public static function schedule_events() {
		if ( ! wp_next_scheduled( 'cns_crawl_full' ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'weekly', 'cns_crawl_full' );
		}
		if ( ! wp_next_scheduled( 'cns_crawl_batch' ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'cns_five_minutes', 'cns_crawl_batch' );
		}
		if ( ! wp_next_scheduled( 'cns_crawl_refresh' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cns_crawl_refresh' );
		}
		if ( ! wp_next_scheduled( 'cns_crawl_watchdog' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'cns_crawl_watchdog' );
		}
	}

	/**
	 * Remove the recurring crawl jobs.
	 */
	public static function clear_events() {
		foreach ( array( 'cns_crawl_full', 'cns_crawl_batch', 'cns_crawl_refresh', 'cns_crawl_watchdog' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	public static function run_scheduled_full() {
		self::start_full( 'cron' );
	}

	/**
	 * Queue a full crawl of every public page found in the sitemap.
	 *
	 * @param string $source Who started the crawl.
	 * @return true|WP_Error
	 */
	public static function start_full( $source = 'manual' ) {
		$state = self::get_state();
		$stale = 'crawling' === $state['stage'] && ( time() - (int) $state['updated_at'] ) > 30 * MINUTE_IN_SECONDS;

		if ( $stale ) {
			self::release_lock( self::LOCK_CRAWL );
			self::release_lock( self::LOCK_BATCH );
		} elseif ( 'crawling' === $state['stage'] ) {
			return new WP_Error( 'cns_locked', __( 'A catalog crawl is already running.', 'concierge-scout' ) );
		}

		if ( ! self::acquire_lock( self::LOCK_CRAWL, self::LOCK_TTL ) ) {
			return new WP_Error( 'cns_locked', __( 'A catalog crawl is already running.', 'concierge-scout' ) );
		}

		$entries = CNS_Sitemap::discover();
		if ( is_wp_error( $entries ) ) {
			self::release_lock( self::LOCK_CRAWL );
			$state['stage']      = 'failed';
			$state['last_error'] = $entries->get_error_message();
			self::save_state( $state );

			return $entries;
		}

		$settings = CNS_Settings::get_settings();
		$max      = isset( $settings['max_pages'] ) ? (int) $settings['max_pages'] : 200;
		$max      = max( 10, min( 5000, $max ) );
		$entries  = array_slice( $entries, 0, $max );

		if ( empty( $entries ) ) {
			self::release_lock( self::LOCK_CRAWL );

			return new WP_Error( 'cns_empty', __( 'The sitemap did not list any public pages.', 'concierge-scout' ) );
		}

		self::save_option( CNS_OPTION_QUEUE, $entries );
		self::save_option( CNS_OPTION_ITEMS, array() );
		self::save_state(
			array(
				'stage'       => 'crawling',
				'total'       => count( $entries ),
				'done'        => 0,
				'failed'      => 0,
				'skipped'     => 0,
				'failed_urls' => array(),
				'source'      => (string) $source,
				'last_error'  => '',
				'started_at'  => time(),
				'updated_at'  => time(),
			)
		);

		wp_schedule_single_event( time() + 5, 'cns_crawl_batch' );
		self::spawn();

		return true;
	}

	/**
	 * Crawl the next slice of the queue.
	 */
	public static function process_batch() {
		if ( ! self::acquire_lock( self::LOCK_BATCH, self::BATCH_LOCK_TTL ) ) {
			return;
		}

		$queue = get_option( CNS_OPTION_QUEUE, array() );
		if ( ! is_array( $queue ) || empty( $queue ) ) {
			self::release_lock( self::LOCK_BATCH );
			self::finalize_full();

			return;
		}

		$settings  = CNS_Settings::get_settings();
		$size      = isset( $settings['batch_size'] ) ? (int) $settings['batch_size'] : 30;
		$size      = max( 5, min( 100, $size ) );
		$state     = self::get_state();
		$items     = get_option( CNS_OPTION_ITEMS, array() );
		$items     = is_array( $items ) ? $items : array();
		$started   = microtime( true );
		$processed = 0;

		while ( ! empty( $queue ) && $processed < $size && ( microtime( true ) - $started ) < self::TIME_BUDGET ) {
			$take  = min( self::FETCH_CONCURRENCY, $size - $processed, count( $queue ) );
			$chunk = array_splice( $queue, 0, $take );
			$urls  = array();

			foreach ( $chunk as $entry ) {
				if ( ! empty( $entry['url'] ) ) {
					$urls[] = $entry['url'];
				}
			}

			$bodies = CNS_Fetcher::fetch_many( $urls );

			foreach ( $chunk as $entry ) {
				$url  = isset( $entry['url'] ) ? (string) $entry['url'] : '';
				$body = isset( $bodies[ $url ] ) ? $bodies[ $url ] : new WP_Error( 'cns_fetch', 'No response.' );

				if ( is_wp_error( $body ) ) {
					self::record_failure( $state, $url );
				} else {
					$item = CNS_Parser::parse( $entry, $body );
					if ( is_wp_error( $item ) ) {
						if ( in_array( $item->get_error_code(), self::$skip_codes, true ) ) {
							$state['skipped'] = (int) $state['skipped'] + 1;
						} else {
							self::record_failure( $state, $url );
						}
					} else {
						$items[ $item['id'] ] = array_merge( $item, CNS_Fetcher::headers_for( $url ) );
					}
				}

				$state['done'] = (int) $state['done'] + 1;
				$processed++;
			}

			self::save_option( CNS_OPTION_QUEUE, $queue );
			self::save_option( CNS_OPTION_ITEMS, $items );
			$state['updated_at'] = time();
			self::save_state( $state );
		}

		// Keep writes bounded: persist whenever the loop ends early too.
		self::save_option( CNS_OPTION_QUEUE, $queue );
		self::save_option( CNS_OPTION_ITEMS, $items );
		$state['updated_at'] = time();
		self::save_state( $state );

		self::release_lock( self::LOCK_BATCH );

		if ( empty( $queue ) ) {
			self::finalize_full();
		} else {
			wp_schedule_single_event( time() + 1, 'cns_crawl_batch' );
			self::spawn();
		}
	}

	/**
	 * Publish the crawled items as the new snapshot when enough pages survived.
	 */
	public static function finalize_full() {
		$state = self::get_state();
		if ( 'crawling' !== $state['stage'] ) {
			self::release_lock( self::LOCK_CRAWL );
			self::release_lock( self::LOCK_BATCH );

			return;
		}

		$items = get_option( CNS_OPTION_ITEMS, array() );
		$items = is_array( $items ) ? $items : array();
		$kept  = count( $items );
		$total = (int) $state['total'];
		$tried = max( 0, $total - (int) $state['skipped'] );

		if ( $kept <= 0 ) {
			$state['stage']      = 'failed';
			$state['last_error'] = __( 'No pages could be read, so the previous snapshot was kept.', 'concierge-scout' );
			self::save_state( $state );
			self::release_lock( self::LOCK_CRAWL );

			return;
		}

		if ( $tried > 0 && $kept < (int) ceil( $tried * self::MIN_SNAPSHOT_RATIO ) ) {
			$state['stage']      = 'failed';
			$state['last_error'] = sprintf(
				/* translators: 1: pages kept, 2: pages attempted. */
				__( 'Only %1$d of %2$d pages were readable, so the previous snapshot was kept.', 'concierge-scout' ),
				$kept,
				$tried
			);
			self::save_state( $state );
			self::release_lock( self::LOCK_CRAWL );

			return;
		}

		CNS_Snapshot::commit( $items );

		$state['stage']      = 'complete';
		$state['done']       = $total;
		$state['updated_at'] = time();
		self::save_state( $state );
		delete_option( CNS_OPTION_QUEUE );

		self::alert_if_needed( $state );
		self::release_lock( self::LOCK_CRAWL );
	}

	/**
	 * Stop a running crawl; the previous snapshot stays live.
	 *
	 * @return bool
	 */
	public static function cancel() {
		$state = self::get_state();
		if ( 'crawling' !== $state['stage'] ) {
			return false;
		}

		$state['stage']      = 'cancelled';
		$state['last_error'] = __( 'Crawl stopped manually. The previous snapshot is still live.', 'concierge-scout' );
		$state['updated_at'] = time();
		self::save_state( $state );

		delete_option( CNS_OPTION_QUEUE );
		self::release_lock( self::LOCK_CRAWL );
		self::release_lock( self::LOCK_BATCH );

		return true;
	}

	/**
	 * Restart a stalled crawl. Runs hourly.
	 */
	public static function watchdog() {
		$state = self::get_state();
		if ( 'crawling' !== $state['stage'] ) {
			return;
		}

		$age = time() - (int) $state['updated_at'];
		if ( $age < self::STALL_MINUTES * MINUTE_IN_SECONDS ) {
			return;
		}

		if ( $age > 2 * HOUR_IN_SECONDS ) {
			$state['stage']      = 'failed';
			$state['last_error'] = __( 'The crawl stalled and was stopped. The previous snapshot was kept.', 'concierge-scout' );
			self::save_state( $state );
			delete_option( CNS_OPTION_QUEUE );
			self::release_lock( self::LOCK_CRAWL );
			self::release_lock( self::LOCK_BATCH );

			return;
		}

		$queue = get_option( CNS_OPTION_QUEUE, array() );
		if ( is_array( $queue ) && ! empty( $queue ) ) {
			self::release_lock( self::LOCK_BATCH );
			wp_schedule_single_event( time() + 1, 'cns_crawl_batch' );
			self::spawn();
		}
	}

	/**
	 * Re-read the least recently fetched pages so edits reach the AI daily.
	 */
	public static function refresh_slice() {
		$state = self::get_state();

		// Only refresh the item set that produced the live snapshot.
		if ( ! in_array( $state['stage'], array( 'complete', 'idle' ), true ) ) {
			return;
		}

		$items = get_option( CNS_OPTION_ITEMS, array() );
		if ( ! is_array( $items ) || empty( $items ) ) {
			return;
		}

		uasort(
			$items,
			function ( $a, $b ) {
				$left  = isset( $a['fetched_at'] ) ? (int) $a['fetched_at'] : 0;
				$right = isset( $b['fetched_at'] ) ? (int) $b['fetched_at'] : 0;

				return $left - $right;
			}
		);

		$limit = (int) apply_filters( 'cns_refresh_pages', 30 );
		$limit = max( 1, min( count( $items ), $limit ) );
		$slice = array_slice( $items, 0, $limit, true );

		$entries      = array();
		$urls         = array();
		$conditionals = array();
		foreach ( $slice as $id => $item ) {
			if ( empty( $item['url'] ) ) {
				continue;
			}
			$entries[ $id ] = array(
				'id'        => (int) $id,
				'url'       => $item['url'],
				'post_type' => isset( $item['post_type'] ) ? $item['post_type'] : '',
				'order'     => isset( $item['order'] ) ? (int) $item['order'] : 0,
			);
			$urls[]         = $item['url'];
			$conditionals[ $item['url'] ] = array(
				'etag'          => isset( $item['etag'] ) ? (string) $item['etag'] : '',
				'last_modified' => isset( $item['last_modified'] ) ? (string) $item['last_modified'] : '',
			);
		}

		if ( empty( $entries ) ) {
			return;
		}

		$bodies  = CNS_Fetcher::fetch_many( $urls, $conditionals );
		$touched = false;
		$changed = false;

		foreach ( $entries as $id => $entry ) {
			$body = isset( $bodies[ $entry['url'] ] ) ? $bodies[ $entry['url'] ] : null;

			if ( is_wp_error( $body ) && 'cns_not_modified' === $body->get_error_code() ) {
				$items[ $id ]['fetched_at'] = time();
				$touched                    = true;
				continue;
			}

			if ( is_wp_error( $body ) || null === $body ) {
				continue;
			}

			$fresh = CNS_Parser::parse( $entry, $body );
			if ( is_wp_error( $fresh ) ) {
				continue;
			}

			$items[ $id ] = array_merge( $fresh, CNS_Fetcher::headers_for( $entry['url'] ) );
			$touched      = true;
			$changed      = true;
		}

		if ( $touched ) {
			self::save_option( CNS_OPTION_ITEMS, $items );
		}

		if ( $changed ) {
			CNS_Snapshot::commit( $items );
		}
	}

	/**
	 * Crawl state with defaults filled in.
	 *
	 * @return array
	 */
	public static function get_state() {
		$state = get_option( CNS_OPTION_STATE, array() );
		$state = is_array( $state ) ? $state : array();

		return array_merge(
			array(
				'stage'       => 'idle',
				'total'       => 0,
				'done'        => 0,
				'failed'      => 0,
				'skipped'     => 0,
				'failed_urls' => array(),
				'source'      => '',
				'last_error'  => '',
				'started_at'  => 0,
				'updated_at'  => 0,
			),
			$state
		);
	}

	/**
	 * Number of URLs still waiting in the queue.
	 *
	 * @return int
	 */
	public static function get_queue_count() {
		$queue = get_option( CNS_OPTION_QUEUE, array() );

		return is_array( $queue ) ? count( $queue ) : 0;
	}

	/**
	 * Rough seconds remaining for the running crawl, 0 when idle.
	 *
	 * @return int
	 */
	public static function eta_seconds() {
		$state = self::get_state();
		if ( 'crawling' !== $state['stage'] || (int) $state['done'] <= 0 ) {
			return 0;
		}

		$elapsed = max( 1, time() - (int) $state['started_at'] );
		$rate    = (int) $state['done'] / $elapsed;
		$left    = max( 0, (int) $state['total'] - (int) $state['done'] );

		return (int) ceil( $left / max( 0.001, $rate ) );
	}

	/**
	 * @param array  $state Crawl state (by reference).
	 * @param string $url   Failed URL.
	 */
	private static function record_failure( &$state, $url ) {
		$state['failed']      = (int) $state['failed'] + 1;
		$state['failed_urls'] = array_slice( (array) $state['failed_urls'], -19 );
		$state['failed_urls'][] = (string) $url;
	}

	/**
	 * Atomic option-based lock (add_option fails when the row exists).
	 *
	 * @param string $name Lock option name.
	 * @param int    $ttl  Seconds after which the lock is considered stale.
	 * @return bool
	 */
	private static function acquire_lock( $name, $ttl ) {
		$now = time();

		if ( add_option( $name, $now, '', false ) ) {
			return true;
		}

		$held = (int) get_option( $name, 0 );
		if ( $held > 0 && ( $now - $held ) > $ttl ) {
			update_option( $name, $now, false );

			return true;
		}

		return false;
	}

	/**
	 * @param string $name Lock option name.
	 */
	private static function release_lock( $name ) {
		delete_option( $name );
	}

	/**
	 * Store a crawler option without autoloading it on every page view.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 */
	private static function save_option( $name, $value ) {
		update_option( $name, $value, false );
	}

	/**
	 * @param array $state Crawl state.
	 */
	private static function save_state( $state ) {
		self::save_option( CNS_OPTION_STATE, $state );
	}

	/**
	 * Ask WP-Cron to run pending events now instead of waiting for traffic.
	 */
	private static function spawn() {
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * Email the site admin when too many pages failed.
	 *
	 * @param array $state Crawl state.
	 */
	private static function alert_if_needed( $state ) {
		$total   = isset( $state['total'] ) ? (int) $state['total'] : 0;
		$failed  = isset( $state['failed'] ) ? (int) $state['failed'] : 0;
		$skipped = isset( $state['skipped'] ) ? (int) $state['skipped'] : 0;
		$tried   = max( 0, $total - $skipped );

		if ( $tried <= 0 || $failed <= 0 || ( $failed / $tried ) <= self::MAX_FAILURE_RATIO ) {
			return;
		}

		if ( get_transient( self::ALERT_TRANSIENT ) ) {
			return;
		}

		$lines = array(
			sprintf( 'Concierge Scout crawl finished with %d of %d pages failing.', $failed, $tried ),
			'',
			'Sample failed URLs:',
		);
		foreach ( (array) ( isset( $state['failed_urls'] ) ? $state['failed_urls'] : array() ) as $url ) {
			$lines[] = '- ' . $url;
		}
		$lines[] = '';
		$lines[] = 'Catalog: ' . admin_url( 'admin.php?page=concierge-scout' );

		wp_mail(
			get_option( 'admin_email' ),
			'[Concierge Scout] Catalog crawl issues on ' . wp_parse_url( home_url( '/' ), PHP_URL_HOST ),
			implode( "\n", $lines )
		);

		set_transient( self::ALERT_TRANSIENT, 1, 12 * HOUR_IN_SECONDS );
	}
}
