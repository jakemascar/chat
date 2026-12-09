<?php
/**
 * Builds the compact site knowledge snapshot cached in a transient.
 *
 * @package Concierge_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serializes published WordPress pages and posts into plain text for the AI.
 */
class CSYNC_Context_Builder {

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
		delete_transient( CSYNC_TRANSIENT_CATALOG );
	}

	/**
	 * Cached snapshot payload: text, built_at, items, counts, ids.
	 *
	 * @return array
	 */
	public static function get_catalog() {
		$cached = get_transient( CSYNC_TRANSIENT_CATALOG );
		if ( is_array( $cached ) && isset( $cached['text'], $cached['ids'] ) && is_string( $cached['text'] ) ) {
			return $cached;
		}

		$catalog = self::build();
		$ttl     = ! empty( $catalog['items'] ) ? self::CACHE_TTL : self::EMPTY_CACHE_TTL;
		set_transient( CSYNC_TRANSIENT_CATALOG, $catalog, $ttl );

		return $catalog;
	}

	public static function get_catalog_text() {
		$catalog = self::get_catalog();

		return isset( $catalog['text'] ) ? $catalog['text'] : '';
	}

	/**
	 * Snapshot excerpt relevant to one question.
	 *
	 * Small sites get the full snapshot; larger sites get the header, the
	 * curated knowledge and policies blocks and the best-matching entries so
	 * prompts stay small.
	 *
	 * @param string $question Visitor question.
	 * @return string
	 */
	public static function context_for( $question ) {
		$catalog = self::get_catalog();
		$text    = trim( (string) ( isset( $catalog['text'] ) ? $catalog['text'] : '' ) );

		if ( '' === $text ) {
			return '';
		}

		if ( (int) ( isset( $catalog['items'] ) ? $catalog['items'] : 0 ) < 60 ) {
			return self::cap( $text, 8000 );
		}

		$lines   = preg_split( '/\r\n|\r|\n/', $text );
		$lines   = is_array( $lines ) ? $lines : array();
		$terms   = self::terms( $question );
		$keep    = array();
		$header  = 0;
		$curated = array();

		foreach ( $lines as $index => $line ) {
			if ( 0 === strpos( $line, '## ' ) ) {
				if ( 0 === $header ) {
					$header = $index;
				}
				if ( preg_match( '/^## (additional facts|company policies)/i', trim( $line ) ) ) {
					$curated[] = $index;
				}
			}
		}

		for ( $i = 0; $i < $header; $i++ ) {
			$keep[ $i ] = true;
		}

		// Manual knowledge and policies are always sent, wherever they sit.
		foreach ( $curated as $start ) {
			$end = count( $lines );
			for ( $i = $start + 1; $i < count( $lines ); $i++ ) {
				if ( 0 === strpos( $lines[ $i ], '## ' ) ) {
					$end = $i;
					break;
				}
			}
			for ( $i = $start; $i < $end; $i++ ) {
				$keep[ $i ] = true;
			}
		}

		$scores = array();

		if ( ! empty( $terms ) ) {
			foreach ( $lines as $index => $line ) {
				if ( 0 === strpos( $line, '## ' ) ) {
					continue;
				}
				$haystack = strtolower( $line );
				$score    = 0;
				foreach ( $terms as $term ) {
					if ( false !== strpos( $haystack, $term ) ) {
						$score += 1;
					}
				}
				if ( $score > 0 ) {
					$scores[ $index ] = $score;
				}
			}

			arsort( $scores );
			$picked = 0;
			foreach ( array_keys( $scores ) as $index ) {
				if ( $picked >= 14 ) {
					break;
				}
				$keep[ $index ] = true;
				$picked++;

				for ( $i = $index - 1; $i >= 0; $i-- ) {
					if ( 0 === strpos( $lines[ $i ], '## ' ) ) {
						$keep[ $i ] = true;
						break;
					}
				}
			}
		}

		if ( empty( $scores ) ) {
			return self::cap( $text, 8000 );
		}

		ksort( $keep );
		$out = array();
		foreach ( array_keys( $keep ) as $index ) {
			$out[] = $lines[ $index ];
		}

		return self::cap( implode( "\n", $out ), 6000 );
	}

	/**
	 * Build the snapshot without touching the cache.
	 *
	 * @return array
	 */
	public static function build() {
		$settings = CSYNC_Settings::get_settings();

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

		$brand = isset( $settings['brand_name'] ) ? trim( (string) $settings['brand_name'] ) : '';
		if ( '' === $brand ) {
			$brand = get_bloginfo( 'name' );
		}

		$knowledge = isset( $settings['knowledge'] ) ? trim( (string) $settings['knowledge'] ) : '';
		$policies  = isset( $settings['policies'] ) ? trim( (string) $settings['policies'] ) : '';

		if ( 0 === $total && '' === $knowledge && '' === $policies ) {
			return array(
				'text'     => '',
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
			$brand . ' SITE SNAPSHOT (' . $total . ' pages & posts)',
			'Base URL: ' . home_url( '/' ),
			'Each entry lists the type, title, URL and a content digest. Answer from this snapshot and the policies below only; never invent prices, guarantees or turnaround times that are not listed. Link to the relevant page when a visitor wants to know more or to start.',
			'',
		);

		// Curated blocks come first so retrieval can never drop them.
		$text = implode( "\n", $header ) . "\n";

		if ( '' !== $knowledge ) {
			$text .= "\n## Additional facts & FAQ\n" . $knowledge;
		}

		if ( '' !== $policies ) {
			$text .= "\n\n## Company policies & process\n" . $policies;
		}

		$text .= "\n\n" . implode( "\n\n", $pieces );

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
		$digest = self::compose_digest( $digest, $limit );

		$line = $prefix . ' ' . $title . ' — ' . $url;
		if ( '' !== $digest ) {
			$line .= ' — ' . $digest;
		}

		return $line;
	}

	/**
	 * Digest that keeps the opening sentence, fact-bearing sentences
	 * (prices, numbers, terms) and up to two FAQ pairs.
	 *
	 * @param string $content Post text.
	 * @param int    $limit   Summary budget in characters.
	 * @return string
	 */
	private static function compose_digest( $content, $limit ) {
		$content = self::clean( $content );
		if ( '' === $content ) {
			return '';
		}

		$sentences = preg_split( '/(?<=[.!?])\s+/u', $content, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $sentences ) || count( $sentences ) < 2 ) {
			$summary = self::trim_text( $content, $limit );
		} else {
			$summary = self::pick_sentences( $sentences, $limit );
		}

		$pairs = self::faq_pairs( $content, 2 );
		if ( '' !== $summary && ! empty( $pairs ) ) {
			$summary .= ' FAQ: ' . implode( ' | ', $pairs );
		}

		return self::trim_text( $summary, $limit + 260 );
	}

	/**
	 * Keep the first sentence plus the highest-value remaining sentences,
	 * in their original order.
	 *
	 * @param array $sentences Page sentences.
	 * @param int   $limit     Character budget.
	 * @return string
	 */
	private static function pick_sentences( $sentences, $limit ) {
		$first  = self::clean( $sentences[0] );
		$picked = array( 0 => true );
		$length = self::length( $first );
		$scored = array();

		foreach ( $sentences as $index => $sentence ) {
			if ( 0 === $index ) {
				continue;
			}
			$scored[ $index ] = self::sentence_score( $sentence );
		}

		arsort( $scored );

		foreach ( array_keys( $scored ) as $index ) {
			$length += self::length( $sentences[ $index ] ) + 1;
			if ( $length > $limit ) {
				continue;
			}
			$picked[ $index ] = true;
		}

		ksort( $picked );
		$out = array();
		foreach ( array_keys( $picked ) as $index ) {
			$out[] = self::clean( $sentences[ $index ] );
		}

		return implode( ' ', $out );
	}

	/**
	 * Sentences carrying prices, numbers or commercial terms score higher.
	 *
	 * @param string $sentence Sentence text.
	 * @return int
	 */
	private static function sentence_score( $sentence ) {
		$score = 0;

		if ( preg_match( '/[$€£₱₹]|\b\d[\d.,]*\b/u', $sentence ) ) {
			$score += 2;
		}

		foreach ( array( 'price', 'cost', 'fee', 'from', 'start', 'delivery', 'within', 'days', 'hours', 'support', 'payment', 'pay', 'refund', 'guarantee', 'includes', 'included' ) as $word ) {
			if ( false !== stripos( $sentence, $word ) ) {
				$score++;
				break;
			}
		}

		return $score;
	}

	/**
	 * Extract question → answer pairs from the post text.
	 *
	 * @param string $content Post text.
	 * @param int    $max     Maximum pairs.
	 * @return array
	 */
	private static function faq_pairs( $content, $max ) {
		$pairs = array();
		$seen  = array();

		if ( ! preg_match_all( '/([^.!?\n]{9,120}\?)\s+([^?]{25,220})/u', $content, $matches, PREG_SET_ORDER ) ) {
			return $pairs;
		}

		foreach ( $matches as $match ) {
			$question = self::trim_text( $match[1], 120 );
			$answer   = self::trim_text( $match[2], 180 );

			if ( ! preg_match( '/\b(what|how|why|when|where|who|can|do|does|is|are|will|which)\b/i', $question ) ) {
				continue;
			}

			$key = strtolower( $question );
			if ( '' === $question || '' === $answer || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$pairs[] = 'Q: ' . $question . ' A: ' . $answer;
			if ( count( $pairs ) >= $max ) {
				break;
			}
		}

		return $pairs;
	}

	/**
	 * Length in characters, multibyte aware.
	 *
	 * @param string $value Text.
	 * @return int
	 */
	private static function length( $value ) {
		$value = (string) $value;

		return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
	}

	/**
	 * Search terms from a question.
	 *
	 * @param string $question Visitor question.
	 * @return array
	 */
	private static function terms( $question ) {
		$stop = array( 'the', 'and', 'for', 'you', 'your', 'are', 'can', 'how', 'what', 'does', 'with', 'this', 'that', 'have', 'from', 'about', 'much', 'many', 'there', 'their', 'will', 'would', 'should', 'could' );
		$raw  = preg_split( '/[^\p{L}\p{N}]+/u', strtolower( (string) $question ), -1, PREG_SPLIT_NO_EMPTY );
		$raw  = is_array( $raw ) ? $raw : array();
		$out  = array();

		foreach ( $raw as $word ) {
			if ( strlen( $word ) < 3 || in_array( $word, $stop, true ) ) {
				continue;
			}
			$out[ $word ] = true;
			if ( count( $out ) >= 12 ) {
				break;
			}
		}

		return array_keys( $out );
	}

	/**
	 * @param string $text  Text.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private static function cap( $text, $limit ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_strlen( $text ) > $limit ? mb_substr( $text, 0, $limit ) : $text;
		}

		return strlen( $text ) > $limit ? substr( $text, 0, $limit ) : $text;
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
