<?php
/**
 * Builds the compact site knowledge snapshot cached in a transient.
 *
 * @package TaskTweaky_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serializes published WordPress pages and posts into plain text for the AI.
 */
class ID_AI_Context_Builder {

	const CACHE_TTL       = HOUR_IN_SECONDS;
	const EMPTY_CACHE_TTL = 10 * MINUTE_IN_SECONDS;
	const MAX_PAGES       = 80;
	const MAX_POSTS       = 30;
	const MAX_ENTRIES     = 60;
	const MAX_TEXT_CHARS  = 32000;
	const PAGE_CHARS      = 600;
	const POST_CHARS      = 240;

	/**
	 * Path fragments that never belong in the knowledge snapshot.
	 *
	 * @var string[]
	 */
	private static $skip_parts = array(
		'cart',
		'checkout',
		'my-account',
		'my-tasks',
		'order-received',
		'order-pay',
		'lost-password',
		'login',
		'logout',
		'search',
		'feed',
		'wp-admin',
		'wp-login',
		'wp-json',
	);

	public function __construct() {
		add_action( 'save_post', array( __CLASS__, 'invalidate' ) );
		add_action( 'deleted_post', array( __CLASS__, 'invalidate' ) );
		add_action( 'trashed_post', array( __CLASS__, 'invalidate' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'invalidate' ) );
	}

	public static function invalidate() {
		delete_transient( ID_AI_TRANSIENT_CATALOG );
	}

	/**
	 * Cached snapshot payload: text, built_at, items, counts, ids.
	 *
	 * @return array
	 */
	public static function get_catalog() {
		$cached = get_transient( ID_AI_TRANSIENT_CATALOG );
		if ( is_array( $cached ) && isset( $cached['text'], $cached['ids'] ) && '' !== $cached['text'] ) {
			return $cached;
		}

		$catalog = self::build();
		$ttl     = ! empty( $catalog['items'] ) ? self::CACHE_TTL : self::EMPTY_CACHE_TTL;
		set_transient( ID_AI_TRANSIENT_CATALOG, $catalog, $ttl );

		return $catalog;
	}

	public static function get_catalog_text() {
		$catalog = self::get_catalog();

		return isset( $catalog['text'] ) ? $catalog['text'] : '';
	}

	/**
	 * Build the snapshot without touching the cache.
	 *
	 * @return array
	 */
	public static function build() {
		$settings = ID_AI_Settings::get_settings();

		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => self::MAX_PAGES,
				'orderby'        => 'menu_order title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => self::MAX_POSTS,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);

		$page_lines = array();
		$post_lines = array();
		$ids        = array();
		$urls       = array();
		$total      = 0;

		foreach ( (array) $pages as $page ) {
			if ( ! self::is_allowed( $page ) ) {
				continue;
			}

			$line = self::entry_line( '[Page]', $page, self::PAGE_CHARS );
			if ( '' === $line ) {
				continue;
			}
			$page_lines[] = $line;
			$ids[]        = (int) $page->ID;
			$urls[]       = (string) get_permalink( $page );
			$total++;
		}

		foreach ( (array) $posts as $post ) {
			if ( ! self::is_allowed( $post ) ) {
				continue;
			}

			$line = self::entry_line( '[Post]', $post, self::POST_CHARS );
			if ( '' === $line ) {
				continue;
			}
			$post_lines[] = $line;
			$ids[]        = (int) $post->ID;
			$urls[]       = (string) get_permalink( $post );
			$total++;
		}

		if ( 0 === $total ) {
			return array(
				'text'     => 'The site content snapshot is empty. Ask the visitor to use the contact page so the TaskTweaky team can help.',
				'built_at' => time(),
				'items'    => 0,
				'counts'   => array( 'pages' => 0, 'posts' => 0 ),
				'ids'      => array(),
				'urls'     => array(),
			);
		}

		$pieces = array();
		$length = 0;
		$shown  = 0;

		$sections = array(
			'## Site pages' => $page_lines,
			'## Blog posts' => $post_lines,
		);

		foreach ( $sections as $heading => $lines ) {
			if ( empty( $lines ) ) {
				continue;
			}

			$section = $heading;
			$count   = 0;
			foreach ( $lines as $line ) {
				if ( $shown >= self::MAX_ENTRIES || $length + strlen( $line ) > self::MAX_TEXT_CHARS ) {
					break;
				}
				$section .= "\n" . $line;
				$length  += strlen( $line ) + 1;
				$shown++;
				$count++;
			}
			if ( 0 === $count ) {
				continue;
			}
			$skipped = count( $lines ) - $count;
			if ( $skipped > 0 ) {
				$section .= "\n(+" . $skipped . ' more not shown)';
			}
			$pieces[] = $section;
		}

		$header = array(
			get_bloginfo( 'name' ) . ' SITE SNAPSHOT (' . $total . ' pages & posts)',
			'Base URL: ' . home_url( '/' ),
			'Each entry lists the type, title, URL and a content digest. Answer from this snapshot only; never invent prices, guarantees or turnaround times that are not listed. Link to the relevant page when a visitor wants to know more or to start a task.',
			'',
		);

		$text = implode( "\n", $header ) . "\n" . implode( "\n\n", $pieces );

		$policies = isset( $settings['policies'] ) ? trim( (string) $settings['policies'] ) : '';
		if ( '' !== $policies ) {
			$text .= "\n\n## Company policies & process\n" . $policies;
		}

		$counts = array(
			'pages' => count( $page_lines ),
			'posts' => count( $post_lines ),
		);

		return array(
			'text'     => $text,
			'built_at' => time(),
			'items'    => count( $page_lines ) + count( $post_lines ),
			'counts'   => $counts,
			'ids'      => array_values( array_unique( $ids ) ),
			'urls'     => array_values( array_unique( $urls ) ),
		);
	}

	/**
	 * Whether a URL appears in the snapshot (or is the front page).
	 *
	 * @param string $url Site-relative or absolute URL.
	 * @return bool
	 */
	public static function is_known_url( $url ) {
		$catalog = self::get_catalog();
		$urls    = isset( $catalog['urls'] ) && is_array( $catalog['urls'] ) ? $catalog['urls'] : array();

		$known = array();
		foreach ( $urls as $item ) {
			$path           = trim( (string) wp_parse_url( (string) $item, PHP_URL_PATH ), '/' );
			$known[ $path ] = true;
		}

		$target = trim( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/' );

		return isset( $known[ $target ] );
	}

	/**
	 * Whether a page/post URL should be part of the snapshot.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	private static function is_allowed( $post ) {
		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
			return false;
		}

		$url  = (string) get_permalink( $post );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = trim( $path, '/' );

		if ( '' === $path ) {
			return true; // Front page.
		}

		foreach ( self::$skip_parts as $part ) {
			if ( $part === $path || false !== strpos( $path, $part ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One snapshot line: prefix, title, URL and content digest.
	 *
	 * @param string  $prefix Label such as "[Page]".
	 * @param WP_Post $post   Post object.
	 * @param int     $limit  Digest character limit.
	 * @return string
	 */
	private static function entry_line( $prefix, $post, $limit ) {
		$title = self::clean( $post->post_title );
		if ( '' === $title ) {
			return '';
		}

		$url    = (string) get_permalink( $post );
		$digest = self::clean( $post->post_excerpt );
		if ( '' === $digest ) {
			$digest = self::clean( $post->post_content );
		}
		$digest = self::trim_text( $digest, $limit );

		$line = $prefix . ' ' . $title . ' — ' . $url;
		if ( '' !== $digest ) {
			$line .= ' — ' . $digest;
		}

		return $line;
	}

	private static function clean( $value ) {
		$value = (string) $value;
		$value = strip_shortcodes( $value );
		$value = wp_strip_all_tags( $value );
		$value = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		$value = preg_replace( '/\s+/u', ' ', $value );

		return trim( (string) $value );
	}

	private static function trim_text( $value, $limit ) {
		$value = self::clean( $value );
		if ( '' === $value ) {
			return '';
		}

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $value ) > $limit ) {
				return rtrim( mb_substr( $value, 0, $limit - 1 ) ) . '…';
			}
			return $value;
		}

		if ( strlen( $value ) > $limit ) {
			return rtrim( substr( $value, 0, $limit - 1 ) ) . '…';
		}

		return $value;
	}
}
