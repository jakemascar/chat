<?php
/**
 * Admin settings page, crawl status panel and the Site Profile.
 *
 * The Site Profile is the only per-site configuration: brand name, colours,
 * font, chat copy and CTA. Knowledge extraction is identical on every site.
 *
 * @package Concierge_Scout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the settings page and the cns_settings option.
 */
class CNS_Settings {

	const PAGE_SLUG = 'concierge-scout';
	const GROUP     = 'cns_settings_group';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_cns_rebuild', array( $this, 'handle_rebuild' ) );
		add_action( 'admin_post_cns_clear', array( $this, 'handle_clear' ) );
		add_action( 'admin_post_cns_batch', array( $this, 'handle_batch' ) );
		add_action( 'admin_post_cns_cancel', array( $this, 'handle_cancel' ) );
		add_action( 'wp_ajax_cns_progress', array( $this, 'ajax_progress' ) );
		add_action( 'update_option_' . CNS_OPTION_SETTINGS, array( $this, 'refresh_snapshot_on_save' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CNS_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Rebuild the snapshot after a settings save so knowledge and policies
	 * apply immediately instead of waiting for the next crawl.
	 */
	public function refresh_snapshot_on_save() {
		if ( ! class_exists( 'CNS_Crawler' ) || ! class_exists( 'CNS_Snapshot' ) ) {
			return;
		}

		$state = CNS_Crawler::get_state();
		if ( ! in_array( $state['stage'], array( 'complete', 'idle' ), true ) ) {
			return;
		}

		$items = get_option( CNS_OPTION_ITEMS, array() );
		if ( ! is_array( $items ) || empty( $items ) ) {
			return;
		}

		CNS_Snapshot::commit( $items );
	}

	/**
	 * Stored settings merged over defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$stored = get_option( CNS_OPTION_SETTINGS, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array_merge( cns_default_settings(), $stored );
	}

	/**
	 * Turn a site-relative path into an absolute URL.
	 *
	 * @param string $path Path or full URL.
	 * @return string
	 */
	public static function absolute_url( $path ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return '';
		}

		if ( preg_match( '#^https?://#i', $path ) ) {
			return esc_url_raw( $path );
		}

		return esc_url_raw( home_url( '/' . ltrim( $path, '/' ) ) );
	}

	/**
	 * Gemini key: plugin constant first, then the pilot constant, then the option.
	 *
	 * @return string
	 */
	public static function get_api_key() {
		foreach ( array( 'CNS_GEMINI_API_KEY', 'ID_AI_GEMINI_API_KEY' ) as $constant ) {
			if ( defined( $constant ) && '' !== trim( (string) constant( $constant ) ) ) {
				return trim( (string) constant( $constant ) );
			}
		}

		$settings = self::get_settings();

		return isset( $settings['api_key'] ) ? trim( (string) $settings['api_key'] ) : '';
	}

	/**
	 * Whether a wp-config.php constant supplies the key.
	 *
	 * @return bool
	 */
	public static function is_api_key_constant() {
		return self::get_api_key() !== '' && '' !== (string) self::constant_key_name();
	}

	/**
	 * Name of the constant currently supplying the key, or ''.
	 *
	 * @return string
	 */
	private static function constant_key_name() {
		foreach ( array( 'CNS_GEMINI_API_KEY', 'ID_AI_GEMINI_API_KEY' ) as $constant ) {
			if ( defined( $constant ) && '' !== trim( (string) constant( $constant ) ) ) {
				return $constant;
			}
		}

		return '';
	}

	public function register_menu() {
		add_menu_page(
			__( 'Concierge Scout', 'concierge-scout' ),
			__( 'Concierge Scout', 'concierge-scout' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-format-chat',
			58
		);
	}

	public function plugin_action_links( $links ) {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'concierge-scout' ) . '</a>';

		return $links;
	}

	public function register_settings() {
		register_setting(
			self::GROUP,
			CNS_OPTION_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => cns_default_settings(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitize submitted settings. A blank key field keeps the saved key.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$settings = self::get_settings();
		$defaults = cns_default_settings();

		delete_transient( 'cns_models_available' );

		if ( '' === (string) $this->constant_key_name() ) {
			$submitted           = isset( $input['api_key'] ) ? sanitize_text_field( wp_unslash( $input['api_key'] ) ) : '';
			$settings['api_key'] = '' !== $submitted ? $submitted : $settings['api_key'];
		}

		$model             = isset( $input['model'] ) ? sanitize_text_field( wp_unslash( $input['model'] ) ) : '';
		$settings['model'] = '' !== $model ? $model : $defaults['model'];

		$settings['brand_name'] = isset( $input['brand_name'] )
			? $this->clean_line( wp_unslash( $input['brand_name'] ), 60 )
			: '';

		$settings['font_family'] = isset( $input['font_family'] )
			? $this->sanitize_font( wp_unslash( $input['font_family'] ) )
			: $defaults['font_family'];

		$settings['accent_color'] = $this->sanitize_color(
			isset( $input['accent_color'] ) ? wp_unslash( $input['accent_color'] ) : '',
			$defaults['accent_color']
		);
		$settings['hover_color'] = $this->sanitize_color(
			isset( $input['hover_color'] ) ? wp_unslash( $input['hover_color'] ) : '',
			$defaults['hover_color']
		);
		$settings['header_color'] = $this->sanitize_color(
			isset( $input['header_color'] ) ? wp_unslash( $input['header_color'] ) : '',
			$defaults['header_color']
		);

		$settings['greeting'] = isset( $input['greeting'] ) ? $this->clean_line( wp_unslash( $input['greeting'] ), 200 ) : '';
		$settings['teaser']   = isset( $input['teaser'] ) ? $this->clean_line( wp_unslash( $input['teaser'] ), 200 ) : '';
		$settings['chips']    = isset( $input['chips'] ) ? $this->sanitize_chips( wp_unslash( $input['chips'] ) ) : '';

		$settings['cta_label'] = isset( $input['cta_label'] ) ? $this->clean_line( wp_unslash( $input['cta_label'] ), 40 ) : '';
		$settings['cta_url']   = isset( $input['cta_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $input['cta_url'] ) ) ) : '';

		$settings['policies'] = isset( $input['policies'] )
			? sanitize_textarea_field( wp_unslash( $input['policies'] ) )
			: $defaults['policies'];

		$settings['knowledge'] = isset( $input['knowledge'] )
			? $this->clean_textarea( wp_unslash( $input['knowledge'] ), 6000 )
			: '';

		$settings['messenger_url'] = isset( $input['messenger_url'] ) ? esc_url_raw( wp_unslash( $input['messenger_url'] ) ) : '';
		$settings['whatsapp_url']  = isset( $input['whatsapp_url'] ) ? esc_url_raw( wp_unslash( $input['whatsapp_url'] ) ) : '';
		$settings['contact_email'] = isset( $input['contact_email'] ) ? sanitize_email( wp_unslash( $input['contact_email'] ) ) : '';

		$settings['extra_excluded_urls'] = isset( $input['extra_excluded_urls'] )
			? $this->sanitize_url_list( wp_unslash( $input['extra_excluded_urls'] ) )
			: '';

		$settings['robots_consent'] = empty( $input['robots_consent'] ) ? 0 : 1;

		$settings['max_pages'] = isset( $input['max_pages'] ) ? (int) $input['max_pages'] : 200;
		$settings['max_pages'] = max( 10, min( 5000, $settings['max_pages'] ) );

		$settings['batch_size'] = isset( $input['batch_size'] ) ? (int) $input['batch_size'] : 30;
		$settings['batch_size'] = max( 5, min( 100, $settings['batch_size'] ) );

		$settings['daily_token_budget'] = isset( $input['daily_token_budget'] ) ? (int) $input['daily_token_budget'] : 250000;
		$settings['daily_token_budget'] = max( 0, min( 10000000, $settings['daily_token_budget'] ) );

		$settings['remove_data_on_uninstall'] = empty( $input['remove_data_on_uninstall'] ) ? 0 : 1;

		return $settings;
	}

	/**
	 * Multi-line text: tags stripped, blank lines kept, capped.
	 *
	 * @param string $value Raw value.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private function clean_textarea( $value, $limit ) {
		$value = trim( sanitize_textarea_field( (string) $value ) );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $limit );
		}

		return substr( $value, 0, $limit );
	}

	/**
	 * Single-line text trimmed to a character budget.
	 *
	 * @param string $value Raw value.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private function clean_line( $value, $limit ) {
		$value = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $value ) ) );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $limit );
		}

		return substr( $value, 0, $limit );
	}

	/**
	 * Font stack restricted to names, commas and hyphens so it cannot break
	 * out of the inline CSS variable it is injected into.
	 *
	 * @param string $value Raw font family.
	 * @return string
	 */
	private function sanitize_font( $value ) {
		$defaults = cns_default_settings();
		$value    = trim( (string) $value );

		if ( '' === $value || ! preg_match( '/^[A-Za-z0-9 ,\-]+$/', $value ) ) {
			return $defaults['font_family'];
		}

		return substr( $value, 0, 80 );
	}

	/**
	 * Valid hex colour, else the default for that token.
	 *
	 * @param string $value    Raw value.
	 * @param string $fallback Default colour.
	 * @return string
	 */
	private function sanitize_color( $value, $fallback ) {
		$color = sanitize_hex_color( (string) $value );
		if ( ! $color ) {
			return $fallback;
		}

		$hex = ltrim( $color, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		return '#' . strtolower( $hex );
	}

	/**
	 * Up to four quick-question chips, one per line.
	 *
	 * @param string $value Raw textarea.
	 * @return string
	 */
	private function sanitize_chips( $value ) {
		$lines = preg_split( '/[\r\n]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
		$chips = array();

		foreach ( (array) $lines as $line ) {
			$line = $this->clean_line( $line, 60 );
			if ( '' !== $line ) {
				$chips[] = $line;
			}
			if ( count( $chips ) >= 4 ) {
				break;
			}
		}

		return implode( "\n", $chips );
	}

	private function sanitize_url_list( $value ) {
		$lines = preg_split( '/[\r\n]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
		$urls  = array_filter( array_map( 'esc_url_raw', array_map( 'trim', (array) $lines ) ) );

		return implode( "\n", array_unique( $urls ) );
	}

	public function handle_rebuild() {
		$this->verify_action( 'cns_rebuild' );

		$settings = self::get_settings();
		if ( empty( $settings['robots_consent'] ) ) {
			$this->redirect( 'consent' );
		}

		$result = CNS_Crawler::start_full( 'manual' );
		if ( is_wp_error( $result ) ) {
			$this->redirect( 'error', $result->get_error_message() );
		}

		$this->redirect( 'started' );
	}

	public function handle_batch() {
		$this->verify_action( 'cns_batch' );
		CNS_Crawler::process_batch();
		$this->redirect( 'batch' );
	}

	public function handle_cancel() {
		$this->verify_action( 'cns_cancel' );

		$stopped = CNS_Crawler::cancel();
		$this->redirect( $stopped ? 'cancelled' : 'error', $stopped ? '' : __( 'No crawl was running.', 'concierge-scout' ) );
	}

	public function handle_clear() {
		$this->verify_action( 'cns_clear' );

		delete_option( CNS_OPTION_SNAPSHOT );
		delete_option( CNS_OPTION_ITEMS );
		delete_option( CNS_OPTION_QUEUE );
		delete_option( CNS_OPTION_STATE );
		delete_option( 'cns_lock_crawl' );
		delete_option( 'cns_lock_batch' );
		delete_transient( 'cns_alert_sent' );
		delete_transient( 'cns_crawl_lock' );
		delete_transient( 'cns_batch_lock' );

		$this->redirect( 'cleared' );
	}

	/**
	 * Live crawl progress for the admin panel.
	 */
	public function ajax_progress() {
		check_ajax_referer( 'cns_progress', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to manage this plugin.', 'concierge-scout' ) ), 403 );
		}

		$state    = CNS_Crawler::get_state();
		$snapshot = CNS_Catalog::get_snapshot();
		$total    = (int) $state['total'];
		$done     = (int) $state['done'];
		$failed   = (int) $state['failed'];
		$percent  = $total > 0 ? min( 100, (int) round( $done / $total * 100 ) ) : 0;
		if ( 'complete' === (string) $state['stage'] ) {
			$percent = 100;
		}

		wp_send_json_success(
			array(
				'stage'       => (string) $state['stage'],
				'total'       => $total,
				'done'        => $done,
				'failed'      => $failed,
				'skipped'     => (int) $state['skipped'],
				'queued'      => CNS_Crawler::get_queue_count(),
				'percent'     => $percent,
				'eta'         => CNS_Crawler::eta_seconds(),
				'failed_urls' => array_values( (array) $state['failed_urls'] ),
				'pages'       => (int) ( isset( $snapshot['items'] ) ? $snapshot['items'] : 0 ),
				'snapshot'    => ! empty( $snapshot['built_at'] ) ? wp_date( 'M j, Y H:i', (int) $snapshot['built_at'] ) : '',
				'error'       => isset( $state['last_error'] ) ? (string) $state['last_error'] : '',
			)
		);
	}

	private function verify_action( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this plugin.', 'concierge-scout' ) );
		}
		check_admin_referer( $action );
	}

	private function redirect( $notice, $detail = '' ) {
		$args = array(
			'page'       => self::PAGE_SLUG,
			'cns_notice' => $notice,
		);
		if ( '' !== $detail ) {
			$args['cns_detail'] = rawurlencode( $detail );
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render_notice() {
		if ( ! isset( $_GET['page'] ) || self::PAGE_SLUG !== $_GET['page'] || empty( $_GET['cns_notice'] ) ) {
			return;
		}

		$notice = sanitize_key( wp_unslash( $_GET['cns_notice'] ) );
		$detail = isset( $_GET['cns_detail'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cns_detail'] ) ) ) : '';

		$messages = array(
			'started'   => array( 'success', __( 'Catalog rebuild started. Progress below updates automatically.', 'concierge-scout' ) ),
			'batch'     => array( 'success', __( 'One batch was processed. Progress below updates automatically.', 'concierge-scout' ) ),
			'cancelled' => array( 'success', __( 'Crawl stopped. The previous snapshot is still live.', 'concierge-scout' ) ),
			'cleared'   => array( 'success', __( 'Catalog snapshot and crawl queue cleared.', 'concierge-scout' ) ),
			'consent'   => array( 'error', __( 'Tick the robots.txt / terms confirmation before crawling.', 'concierge-scout' ) ),
			'error'     => array( 'error', $detail ? $detail : __( 'The crawl could not start.', 'concierge-scout' ) ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $messages[ $notice ][0] ),
			esc_html( $messages[ $notice ][1] )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = self::get_settings();
		$snapshot = CNS_Catalog::get_snapshot();
		$state    = CNS_Crawler::get_state();
		$queued   = CNS_Crawler::get_queue_count();
		$key_set  = '' !== self::get_api_key();
		$constant = $this->constant_key_name();

		$built       = ! empty( $snapshot['built_at'] ) ? wp_date( 'M j, Y H:i', (int) $snapshot['built_at'] ) : '';
		$crawl_stage = isset( $state['stage'] ) ? (string) $state['stage'] : '';
		$crawl_total = isset( $state['total'] ) ? (int) $state['total'] : 0;
		$crawl_done  = isset( $state['done'] ) ? (int) $state['done'] : 0;
		$crawl_fail  = isset( $state['failed'] ) ? (int) $state['failed'] : 0;
		$crawl_skip  = isset( $state['skipped'] ) ? (int) $state['skipped'] : 0;
		$crawl_pct   = $crawl_total > 0 ? min( 100, (int) round( $crawl_done / $crawl_total * 100 ) ) : 0;
		if ( 'complete' === $crawl_stage ) {
			$crawl_pct = 100;
		}

		$eta          = 'crawling' === $crawl_stage ? CNS_Crawler::eta_seconds() : 0;
		$eta_label    = $eta > 0 ? sprintf( __( 'about %s left', 'concierge-scout' ), human_time_diff( time(), time() + $eta ) ) : '';
		$usage        = self::token_usage();
		$budget       = (int) $settings['daily_token_budget'];
		$cta_check    = $this->cta_status( $settings );
		$model_check  = $this->model_status( $settings );
		$cron_blocked = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		if ( $crawl_total <= 0 ) {
			$crawl_line = __( 'Waiting for the first batch…', 'concierge-scout' );
		} elseif ( 'complete' === $crawl_stage ) {
			/* translators: 1: pages kept, 2: pages discovered. */
			$crawl_line = sprintf( __( '%1$d / %2$d pages · complete', 'concierge-scout' ), (int) $snapshot['items'], $crawl_total );
		} else {
			/* translators: 1: pages processed, 2: pages skipped, 3: percent, 4: pages discovered. */
			$crawl_line = sprintf( __( '%1$d processed · %2$d skipped · %3$d%% of %4$d', 'concierge-scout' ), $crawl_done, $crawl_skip, $crawl_pct, $crawl_total );
			if ( $crawl_fail > 0 ) {
				$crawl_line .= ' · ' . sprintf( __( '%d failed', 'concierge-scout' ), $crawl_fail );
			}
			if ( '' !== $eta_label ) {
				$crawl_line .= ' · ' . $eta_label;
			}
			if ( 'failed' === $crawl_stage ) {
				$crawl_line .= ' · ' . __( 'stopped', 'concierge-scout' );
			}
			if ( 'cancelled' === $crawl_stage ) {
				$crawl_line .= ' · ' . __( 'cancelled', 'concierge-scout' );
			}
		}
		?>
		<div class="wrap cns-wrap">
			<h1><?php esc_html_e( 'Concierge Scout', 'concierge-scout' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Builds the AI knowledge base from your public pages: sitemap first, then the public REST listing, then homepage links. Only the Site Profile below is site-specific: brand, colours, chat copy, knowledge and CTA.', 'concierge-scout' ); ?>
			</p>

			<style>
				.cns-wrap .cns-status{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px;max-width:1100px;margin:14px 0 16px}
				.cns-wrap .cns-stat{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:8px 10px}
				.cns-wrap .cns-stat span{display:block;color:#646970;font-size:11px;text-transform:uppercase;letter-spacing:.04em}
				.cns-wrap .cns-stat strong{display:block;font-size:15px;line-height:1.4;overflow-wrap:anywhere}
				.cns-wrap .cns-actions{display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 16px;align-items:center}
				.cns-wrap .cns-ok{color:#007017}
				.cns-wrap .cns-bad{color:#b32d2e}
				.cns-wrap .form-table th{width:190px}
				.cns-wrap .form-table td{padding:8px 10px 8px 0}
				.cns-wrap .form-table td p{margin:4px 0 0}
				.cns-wrap h2{font-size:15px;margin:22px 0 4px}
				.cns-wrap .cns-color{width:44px;height:30px;padding:0;border:1px solid #8c8f94;border-radius:4px;vertical-align:middle}
				.cns-wrap .cns-hint{max-width:720px}
				.cns-wrap .cns-actions form{display:inline}
				.cns-wrap .cns-progress{max-width:1100px;margin:0 0 16px}
				.cns-wrap .cns-progress-track{height:10px;background:#dcdcde;border-radius:999px;overflow:hidden}
				.cns-wrap .cns-progress-fill{height:100%;width:0;background:#2271b1;border-radius:999px;transition:width .4s ease}
				.cns-wrap .cns-progress[data-stage="complete"] .cns-progress-fill{background:#00a32a}
				.cns-wrap .cns-progress[data-stage="failed"] .cns-progress-fill{background:#d63638}
				.cns-wrap .cns-progress-text{margin:5px 0 0;color:#646970;font-size:12px}
				.cns-wrap .cns-failed-list{margin:6px 0 0;padding-left:18px;color:#b32d2e;font-size:12px;max-height:110px;overflow:auto}
				.cns-wrap .cns-failed-list li{margin:0 0 2px;overflow-wrap:anywhere}
			</style>

			<div class="cns-status">
				<div class="cns-stat"><span><?php esc_html_e( 'Snapshot', 'concierge-scout' ); ?></span><strong id="cns-snapshot"><?php echo $built ? esc_html( $built ) : esc_html__( 'Not built yet', 'concierge-scout' ); ?></strong></div>
				<div class="cns-stat"><span><?php esc_html_e( 'Pages', 'concierge-scout' ); ?></span><strong id="cns-pages"><?php echo (int) ( isset( $snapshot['items'] ) ? $snapshot['items'] : 0 ); ?></strong></div>
				<div class="cns-stat"><span><?php esc_html_e( 'Brand', 'concierge-scout' ); ?></span><strong><?php echo esc_html( '' !== $settings['brand_name'] ? $settings['brand_name'] : get_bloginfo( 'name' ) ); ?></strong></div>
				<div class="cns-stat"><span><?php esc_html_e( 'Queue', 'concierge-scout' ); ?></span><strong id="cns-queue"><?php echo (int) $queued; ?><?php echo $crawl_stage ? ' · ' . esc_html( $crawl_stage ) : ''; ?></strong></div>
				<div class="cns-stat"><span><?php esc_html_e( 'Crawl progress', 'concierge-scout' ); ?></span><strong id="cns-crawl"><?php echo (int) $crawl_done; ?> / <?php echo (int) $crawl_total; ?><?php echo $crawl_skip ? ' · ' . esc_html( sprintf( __( '%d skipped', 'concierge-scout' ), $crawl_skip ) ) : ''; ?><?php echo $crawl_fail ? ' · ' . esc_html( sprintf( __( '%d failed', 'concierge-scout' ), $crawl_fail ) ) : ''; ?></strong></div>
				<div class="cns-stat"><span><?php esc_html_e( 'AI tokens today', 'concierge-scout' ); ?></span><strong><?php echo esc_html( number_format_i18n( $usage['total'] ) ); ?><?php echo $budget > 0 ? ' / ' . esc_html( number_format_i18n( $budget ) ) : ' · ' . esc_html__( 'no cap', 'concierge-scout' ); ?></strong></div>
				<div class="cns-stat"><span><?php esc_html_e( 'API key', 'concierge-scout' ); ?></span><strong class="<?php echo $key_set ? 'cns-ok' : 'cns-bad'; ?>"><?php echo $key_set ? esc_html( $constant ? __( 'From wp-config.php', 'concierge-scout' ) : __( 'Saved', 'concierge-scout' ) ) : esc_html__( 'Missing', 'concierge-scout' ); ?></strong></div>
			</div>

			<?php if ( $crawl_total > 0 ) : ?>
				<div class="cns-progress" id="cns-progress"
					data-stage="<?php echo esc_attr( $crawl_stage ); ?>"
					data-nonce="<?php echo esc_attr( wp_create_nonce( 'cns_progress' ) ); ?>"
					data-busy="<?php echo esc_attr__( 'Rebuilding…', 'concierge-scout' ); ?>"
					data-idle="<?php echo esc_attr__( 'Rebuild catalog now', 'concierge-scout' ); ?>">
					<div class="cns-progress-track"><div class="cns-progress-fill" id="cns-progress-fill" style="width:<?php echo (int) $crawl_pct; ?>%"></div></div>
					<p class="cns-progress-text" id="cns-progress-text"><?php echo esc_html( $crawl_line ); ?></p>
					<ul class="cns-failed-list" id="cns-failed"<?php echo empty( $state['failed_urls'] ) ? ' hidden' : ''; ?>>
						<?php foreach ( (array) $state['failed_urls'] as $failed_url ) : ?>
							<li><?php echo esc_html( $failed_url ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php if ( empty( $settings['robots_consent'] ) ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Crawling is disabled until you confirm that this site permits automated catalog reads.', 'concierge-scout' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $cron_blocked ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'DISABLE_WP_CRON is set, so WP-Cron never runs on its own. Batched crawling and the daily refresh need a real server cron hitting wp-cron.php every minute.', 'concierge-scout' ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_array( $model_check ) ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( $model_check['message'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_array( $cta_check ) && 'ok' !== $cta_check['level'] ) : ?>
				<div class="notice notice-<?php echo esc_attr( 'error' === $cta_check['level'] ? 'error' : 'warning' ); ?> inline"><p><?php echo esc_html( $cta_check['message'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! empty( $state['last_error'] ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $state['last_error'] ); ?></p></div>
			<?php endif; ?>

			<div class="cns-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'cns_rebuild' ); ?>
					<input type="hidden" name="action" value="cns_rebuild" />
					<?php
					submit_button(
						'crawling' === $crawl_stage ? __( 'Rebuilding…', 'concierge-scout' ) : __( 'Rebuild catalog now', 'concierge-scout' ),
						'primary',
						'cns-rebuild',
						false,
						'crawling' === $crawl_stage ? array( 'disabled' => 'disabled' ) : array()
					);
					?>
				</form>
				<?php if ( 'crawling' === $crawl_stage ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'cns_cancel' ); ?>
						<input type="hidden" name="action" value="cns_cancel" />
						<?php submit_button( __( 'Stop crawl', 'concierge-scout' ), 'secondary', 'cns-cancel', false ); ?>
					</form>
				<?php endif; ?>
				<?php if ( $queued > 0 ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'cns_batch' ); ?>
						<input type="hidden" name="action" value="cns_batch" />
						<?php submit_button( __( 'Process next batch', 'concierge-scout' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete the catalog snapshot and crawl queue?', 'concierge-scout' ) ); ?>');">
					<?php wp_nonce_field( 'cns_clear' ); ?>
					<input type="hidden" name="action" value="cns_clear" />
					<?php submit_button( __( 'Clear catalog', 'concierge-scout' ), 'delete', 'submit', false ); ?>
				</form>
				<span class="description"><?php printf( esc_html__( 'Next full crawl: %s', 'concierge-scout' ), esc_html( $this->next_run( 'cns_crawl_full' ) ) ); ?></span>
			</div>

			<script>
			(function () {
				var bar = document.getElementById('cns-progress');
				if (!bar || !window.ajaxurl) {
					return;
				}

				var fill = document.getElementById('cns-progress-fill');
				var text = document.getElementById('cns-progress-text');
				var queueEl = document.getElementById('cns-queue');
				var crawlEl = document.getElementById('cns-crawl');
				var pagesEl = document.getElementById('cns-pages');
				var snapshotEl = document.getElementById('cns-snapshot');
				var button = document.getElementById('cns-rebuild');
				var nonce = bar.getAttribute('data-nonce');
				var stage = bar.getAttribute('data-stage');
				var timer = null;
				var busy = false;

				function etaText(seconds) {
					seconds = Number(seconds) || 0;
					if (seconds <= 0) {
						return '';
					}
					if (seconds < 60) {
						return 'less than a minute left';
					}
					return 'about ' + Math.round(seconds / 60) + ' min left';
				}

				function render(data) {
					var total = Number(data.total) || 0;
					var done = Number(data.done) || 0;
					var failed = Number(data.failed) || 0;
					var skipped = Number(data.skipped) || 0;
					var queued = Number(data.queued) || 0;
					var percent = Math.max(0, Math.min(100, Number(data.percent) || 0));
					var failedEl = document.getElementById('cns-failed');
					var line;

					if ('complete' === data.stage) {
						percent = 100;
						line = done + ' / ' + total + ' pages \u00b7 complete';
					} else if (total > 0) {
						line = done + ' read \u00b7 ' + skipped + ' skipped \u00b7 ' + percent + '% of ' + total;
						if (failed > 0) {
							line += ' \u00b7 ' + failed + ' failed';
						}
						if (etaText(data.eta)) {
							line += ' \u00b7 ' + etaText(data.eta);
						}
						if ('failed' === data.stage) {
							line += ' \u00b7 stopped';
						}
						if ('cancelled' === data.stage) {
							line += ' \u00b7 cancelled';
						}
					} else {
						line = 'Waiting for the first batch\u2026';
					}

					bar.setAttribute('data-stage', data.stage);
					fill.style.width = percent + '%';
					text.textContent = line;
					if (queueEl) {
						queueEl.textContent = queued + (data.stage ? ' \u00b7 ' + data.stage : '');
					}
					if (crawlEl) {
						var summary = done + ' / ' + total;
						if (skipped) {
							summary += ' \u00b7 ' + skipped + ' skipped';
						}
						if (failed) {
							summary += ' \u00b7 ' + failed + ' failed';
						}
						crawlEl.textContent = summary;
					}
					if (failedEl) {
						failedEl.innerHTML = '';
						var urls = data.failed_urls || [];
						for (var i = Math.max(0, urls.length - 20); i < urls.length; i++) {
							if (!urls[i]) {
								continue;
							}
							var li = document.createElement('li');
							li.textContent = urls[i];
							failedEl.appendChild(li);
						}
						failedEl.hidden = urls.length === 0;
					}
					if (pagesEl && data.pages) {
						pagesEl.textContent = data.pages;
					}
					if (snapshotEl && data.snapshot) {
						snapshotEl.textContent = data.snapshot;
					}
					if (button) {
						button.disabled = 'crawling' === data.stage;
						button.value = 'crawling' === data.stage ? bar.getAttribute('data-busy') : bar.getAttribute('data-idle');
					}
				}

				function poll() {
					if (busy || document.hidden) {
						return;
					}
					busy = true;
					var xhr = new XMLHttpRequest();
					xhr.open('POST', window.ajaxurl, true);
					xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
					xhr.onload = function () {
						busy = false;
						var res = null;
						try {
							res = JSON.parse(xhr.responseText);
						} catch (e) {
							return;
						}
						if (!res || !res.success || !res.data) {
							return;
						}
						var was = stage;
						stage = res.data.stage;
						render(res.data);
						if ('crawling' === was && 'crawling' !== stage) {
							window.clearInterval(timer);
							window.setTimeout(function () { window.location.reload(); }, 900);
						}
					};
					xhr.onerror = function () { busy = false; };
					xhr.send('action=cns_progress&nonce=' + encodeURIComponent(nonce));
				}

				if ('crawling' === stage) {
					timer = window.setInterval(poll, 3000);
					document.addEventListener('visibilitychange', function () {
						if (!document.hidden) {
							poll();
						}
					});
				}
			})();
			</script>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<h2><?php esc_html_e( 'AI service', 'concierge-scout' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php if ( $constant ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'API key', 'concierge-scout' ); ?></th>
							<td><p class="description cns-hint"><?php esc_html_e( 'Provided by a constant in wp-config.php. No key is stored here and nothing needs to be entered.', 'concierge-scout' ); ?></p></td>
						</tr>
					<?php else : ?>
						<tr>
							<th scope="row"><label for="cns-api-key"><?php esc_html_e( 'Gemini API key', 'concierge-scout' ); ?></label></th>
							<td>
								<input type="password" class="regular-text" id="cns-api-key" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[api_key]" value="" autocomplete="off" />
								<p class="description cns-hint"><?php esc_html_e( 'Paste the key here, or define it in wp-config.php to keep it out of the database. Leave blank to keep the saved key.', 'concierge-scout' ); ?></p>
							</td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="cns-model"><?php esc_html_e( 'Gemini model', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="cns-model" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[model]" value="<?php echo esc_attr( $settings['model'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Any Gemini model that supports generateContent. The name is checked against your API key automatically: if it is unavailable a warning appears here and replies use the built-in fallback. See docs/README.md for cheap, effective choices.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-budget"><?php esc_html_e( 'Daily token budget', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="number" min="0" max="10000000" step="10000" id="cns-budget" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[daily_token_budget]" value="<?php echo esc_attr( (int) $settings['daily_token_budget'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Assistant replies stop for the rest of the day after this many Gemini tokens, protecting the key from runaway cost. 0 removes the cap.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Site profile', 'concierge-scout' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="cns-brand"><?php esc_html_e( 'Brand name', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="cns-brand" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[brand_name]" value="<?php echo esc_attr( $settings['brand_name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Used in the assistant prompt and the widget header. Blank uses the site title.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-font"><?php esc_html_e( 'Font family', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="cns-font" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[font_family]" value="<?php echo esc_attr( $settings['font_family'] ); ?>" />
							<p class="description"><?php esc_html_e( 'A web-safe stack such as Inter, Arial, sans-serif. The font must already be loaded by the site or the browser.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Colours', 'concierge-scout' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Accent', 'concierge-scout' ); ?> <input type="color" class="cns-color" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[accent_color]" value="<?php echo esc_attr( $settings['accent_color'] ); ?>" /></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'Accent hover', 'concierge-scout' ); ?> <input type="color" class="cns-color" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[hover_color]" value="<?php echo esc_attr( $settings['hover_color'] ); ?>" /></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'Header', 'concierge-scout' ); ?> <input type="color" class="cns-color" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[header_color]" value="<?php echo esc_attr( $settings['header_color'] ); ?>" /></label>
							<p class="description"><?php esc_html_e( 'Launcher, send button and link buttons follow the accent; the header gradient starts at the header colour.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-greeting"><?php esc_html_e( 'Greeting', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="text" class="large-text" id="cns-greeting" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[greeting]" value="<?php echo esc_attr( $settings['greeting'] ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-teaser"><?php esc_html_e( 'Teaser', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="text" class="large-text" id="cns-teaser" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[teaser]" value="<?php echo esc_attr( $settings['teaser'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Bubble shown next to the launcher on first visit. Blank uses the default copy.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-chips"><?php esc_html_e( 'Quick questions', 'concierge-scout' ); ?></label></th>
						<td>
							<textarea id="cns-chips" class="large-text code" rows="4" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[chips]"><?php echo esc_textarea( $settings['chips'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One starter question per line, up to four. Blank uses the defaults.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-cta-label"><?php esc_html_e( 'CTA button', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="cns-cta-label" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[cta_label]" value="<?php echo esc_attr( $settings['cta_label'] ); ?>" placeholder="<?php esc_attr_e( 'Get started', 'concierge-scout' ); ?>" style="max-width:200px" />
							<input type="text" class="regular-text" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[cta_url]" value="<?php echo esc_attr( $settings['cta_url'] ); ?>" placeholder="<?php esc_attr_e( '/contact/', 'concierge-scout' ); ?>" />
							<p class="description"><?php esc_html_e( 'Label and page the assistant offers when a visitor is ready to act. The page is accepted even when it is not in the crawled snapshot.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-policies"><?php esc_html_e( 'Policies & process', 'concierge-scout' ); ?></label></th>
						<td>
							<textarea id="cns-policies" class="large-text" rows="7" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[policies]"><?php echo esc_textarea( $settings['policies'] ); ?></textarea>
							<p class="description cns-hint"><?php esc_html_e( 'Appended to the snapshot. Keep it to facts the pages do not state: hours, response times, payment or delivery terms.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-knowledge"><?php esc_html_e( 'Knowledge base', 'concierge-scout' ); ?></label></th>
						<td>
							<textarea id="cns-knowledge" class="large-text" rows="8" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[knowledge]"><?php echo esc_textarea( $settings['knowledge'] ); ?></textarea>
							<p class="description cns-hint"><?php esc_html_e( 'Facts the assistant always gets, before any crawled page: one fact per line, and FAQ pairs as "Question? Answer." Use it for prices, guarantees or answers the pages state badly. Applied on save, no rebuild needed.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-messenger"><?php esc_html_e( 'Messenger URL', 'concierge-scout' ); ?></label></th>
						<td><input type="url" class="regular-text" id="cns-messenger" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[messenger_url]" value="<?php echo esc_attr( $settings['messenger_url'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-whatsapp"><?php esc_html_e( 'WhatsApp URL', 'concierge-scout' ); ?></label></th>
						<td><input type="url" class="regular-text" id="cns-whatsapp" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[whatsapp_url]" value="<?php echo esc_attr( $settings['whatsapp_url'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-email"><?php esc_html_e( 'Contact email', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="email" class="regular-text" id="cns-email" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[contact_email]" value="<?php echo esc_attr( $settings['contact_email'] ); ?>" placeholder="hello@example.com" />
							<p class="description"><?php esc_html_e( 'Used in chat replies and the email button when both Messenger and WhatsApp are empty.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Crawler', 'concierge-scout' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Consent', 'concierge-scout' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[robots_consent]" value="1" <?php checked( ! empty( $settings['robots_consent'] ) ); ?> /> <?php esc_html_e( 'I confirm this site\'s robots.txt and terms allow automated catalog reads', 'concierge-scout' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-excluded-urls"><?php esc_html_e( 'Excluded URLs', 'concierge-scout' ); ?></label></th>
						<td>
							<textarea id="cns-excluded-urls" class="large-text code" rows="3" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[extra_excluded_urls]"><?php echo esc_textarea( $settings['extra_excluded_urls'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One URL prefix per line. Matching pages are never crawled or quoted.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cns-max"><?php esc_html_e( 'Limits', 'concierge-scout' ); ?></label></th>
						<td>
							<input type="number" min="10" max="5000" step="10" id="cns-max" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[max_pages]" value="<?php echo esc_attr( (int) $settings['max_pages'] ); ?>" class="small-text" /> <?php esc_html_e( 'max pages', 'concierge-scout' ); ?>
							&nbsp;
							<input type="number" min="5" max="100" step="5" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[batch_size]" value="<?php echo esc_attr( (int) $settings['batch_size'] ); ?>" class="small-text" /> <?php esc_html_e( 'pages per batch', 'concierge-scout' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'On uninstall', 'concierge-scout' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( CNS_OPTION_SETTINGS ); ?>[remove_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['remove_data_on_uninstall'] ) ); ?> /> <?php esc_html_e( 'Delete settings, snapshot and crawl state when the plugin is deleted', 'concierge-scout' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default: deleting the plugin keeps your settings so a reinstall resumes where it left off.', 'concierge-scout' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save settings', 'concierge-scout' ) ); ?>
			</form>

			<?php if ( ! empty( $snapshot['text'] ) ) : ?>
				<details style="max-width:1100px;margin-top:10px">
					<summary style="cursor:pointer"><?php esc_html_e( 'Preview knowledge sent to Gemini', 'concierge-scout' ); ?></summary>
					<textarea class="large-text code" rows="14" readonly style="margin-top:8px"><?php echo esc_textarea( $snapshot['text'] ); ?></textarea>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	private function next_run( $hook ) {
		$next = wp_next_scheduled( $hook );
		if ( ! $next ) {
			return __( 'not scheduled', 'concierge-scout' );
		}

		return wp_date( 'M j, Y H:i', $next );
	}

	/**
	 * Today's Gemini token usage recorded by the chat endpoint.
	 *
	 * @return array{day:string,total:int}
	 */
	private static function token_usage() {
		$today = gmdate( 'Y-m-d' );
		$usage = get_option( 'cns_token_usage', array() );

		if ( ! is_array( $usage ) || ! isset( $usage['day'] ) || $today !== (string) $usage['day'] ) {
			return array(
				'day'   => $today,
				'total' => 0,
			);
		}

		return array(
			'day'   => $today,
			'total' => isset( $usage['total'] ) ? (int) $usage['total'] : 0,
		);
	}

	/**
	 * Whether the configured CTA page resolves. Cached for 12h on success, 1h
	 * on problems so a fixed page clears the warning quickly.
	 *
	 * @param array $settings Site profile.
	 * @return array{level:string,message:string}
	 */
	private function cta_status( $settings ) {
		$url = self::absolute_url( isset( $settings['cta_url'] ) ? $settings['cta_url'] : '' );
		if ( '' === $url ) {
			return array(
				'level'   => 'warning',
				'message' => __( 'No CTA page is set, so chat replies cannot offer a next step.', 'concierge-scout' ),
			);
		}

		$cache_key = 'cns_cta_check_' . md5( $url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => 6,
				'redirection' => 2,
				'sslverify'   => CNS_Fetcher::verify_ssl(),
				'headers'     => array( 'User-Agent' => 'ConciergeScout/' . CNS_VERSION ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$status = array(
				'level'   => 'warning',
				/* translators: 1: URL, 2: error message. */
				'message' => sprintf( __( 'The CTA page %1$s could not be verified: %2$s', 'concierge-scout' ), $url, $response->get_error_message() ),
			);
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 400 && 405 !== $code && 501 !== $code ) {
				$status = array(
					'level'   => 'error',
					/* translators: 1: URL, 2: HTTP status. */
					'message' => sprintf( __( 'The CTA page %1$s returns HTTP %2$d, so chat links lead to a broken page.', 'concierge-scout' ), $url, $code ),
				);
			} else {
				$status = array(
					'level'   => 'ok',
					'message' => '',
				);
			}
		}

		set_transient( $cache_key, $status, 'ok' === $status['level'] ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );

		return $status;
	}

	/**
	 * Warning when the configured model is not offered to this API key.
	 *
	 * @param array $settings Site profile.
	 * @return array|null
	 */
	private function model_status( $settings ) {
		if ( '' === self::get_api_key() ) {
			return null;
		}

		$models = self::available_models();
		if ( ! is_array( $models ) || empty( $models ) ) {
			return array(
				'level'   => 'warning',
				'message' => __( 'The Gemini model list could not be verified. If replies fail, check the API key.', 'concierge-scout' ),
			);
		}

		$model = isset( $settings['model'] ) ? (string) $settings['model'] : '';
		if ( in_array( $model, $models, true ) ) {
			return null;
		}

		return array(
			'level'   => 'warning',
			/* translators: 1: configured model, 2: fallback model. */
			'message' => sprintf( __( 'Model "%1$s" is not available to this API key. Replies will use "%2$s" instead.', 'concierge-scout' ), $model, CNS_Gemini_Client::FALLBACK_MODEL ),
		);
	}

	/**
	 * Model IDs that support generateContent, cached for 12 hours.
	 *
	 * @return array|null Null when the request failed.
	 */
	private static function available_models() {
		$cached = get_transient( 'cns_models_available' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$key = self::get_api_key();
		if ( '' === $key ) {
			return null;
		}

		$response = wp_remote_get(
			'https://generativelanguage.googleapis.com/v1beta/models',
			array(
				'timeout' => 8,
				'headers' => array( 'x-goog-api-key' => $key ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['models'] ) || ! is_array( $data['models'] ) ) {
			return null;
		}

		$models = array();
		foreach ( $data['models'] as $model ) {
			if ( empty( $model['name'] ) ) {
				continue;
			}
			if ( ! empty( $model['supportedGenerationMethods'] ) && ! in_array( 'generateContent', (array) $model['supportedGenerationMethods'], true ) ) {
				continue;
			}
			$name = preg_replace( '#^models/#', '', (string) $model['name'] );
			if ( '' !== $name ) {
				$models[] = $name;
			}
		}

		set_transient( 'cns_models_available', $models, 12 * HOUR_IN_SECONDS );

		return $models;
	}
}
