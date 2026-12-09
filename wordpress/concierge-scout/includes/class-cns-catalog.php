<?php
/**
 * Read access to the crawled catalog snapshot.
 *
 * @package Concierge_Scout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Snapshot storage: text, page IDs, URLs, titles and build metadata.
 *
 * The snapshot is produced only by CNS_Crawler from public page reads.
 */
class CNS_Catalog {

	/**
	 * Snapshot payload, or an empty shape when nothing has been crawled.
	 *
	 * @return array
	 */
	public static function get_snapshot() {
		$snapshot = get_option( CNS_OPTION_SNAPSHOT, array() );
		if ( ! is_array( $snapshot ) ) {
			$snapshot = array();
		}

		return array_merge(
			array(
				'text'     => '',
				'ids'      => array(),
				'urls'     => array(),
				'titles'   => array(),
				'items'    => 0,
				'counts'   => array(),
				'built_at' => 0,
				'source'   => '',
			),
			$snapshot
		);
	}

	public static function get_text() {
		$snapshot = self::get_snapshot();

		return isset( $snapshot['text'] ) ? (string) $snapshot['text'] : '';
	}

	/**
	 * @return int[]
	 */
	public static function get_ids() {
		$snapshot = self::get_snapshot();

		return array_map( 'absint', (array) $snapshot['ids'] );
	}

	/**
	 * @return array<int,string>
	 */
	public static function get_urls() {
		$snapshot = self::get_snapshot();

		return is_array( $snapshot['urls'] ) ? $snapshot['urls'] : array();
	}

	/**
	 * @return array<int,string>
	 */
	public static function get_titles() {
		$snapshot = self::get_snapshot();

		return is_array( $snapshot['titles'] ) ? $snapshot['titles'] : array();
	}

	public static function get_count() {
		$snapshot = self::get_snapshot();

		return (int) $snapshot['items'];
	}

	public static function get_built_at() {
		$snapshot = self::get_snapshot();

		return (int) $snapshot['built_at'];
	}

	/**
	 * Snapshot excerpt relevant to one question.
	 *
	 * Small sites get the full snapshot; larger sites get the header, the
	 * policies block and the best-matching page lines so prompts stay small.
	 *
	 * @param string $question Visitor question.
	 * @return string
	 */
	public static function context_for( $question ) {
		$snapshot = self::get_snapshot();
		$text     = trim( (string) $snapshot['text'] );

		if ( '' === $text ) {
			return '';
		}

		if ( (int) $snapshot['items'] < 60 ) {
			return self::cap( $text, 8000 );
		}

		$lines    = preg_split( '/\r\n|\r|\n/', $text );
		$lines    = is_array( $lines ) ? $lines : array();
		$terms    = self::terms( $question );
		$keep     = array();
		$header   = 0;
		$curated  = array();

		foreach ( $lines as $index => $line ) {
			if ( 0 === strpos( $line, '## ' ) ) {
				if ( 0 === $header ) {
					$header = $index;
				}
				if ( preg_match( '/^## (additional facts|company policies)/i', trim( $line ) ) ) {
					$curated[] = $index;
				}
				continue;
			}
			if ( 0 === $header ) {
				$keep[ $index ] = true;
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
	 * Whether a URL matches a crawled page, compared by path so relative and
	 * absolute forms both work.
	 *
	 * @param string $url Candidate URL or path.
	 * @return bool
	 */
	public static function is_known_url( $url ) {
		$needle = trim( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/' );
		if ( '' === $needle ) {
			return false;
		}

		foreach ( self::get_urls() as $known ) {
			if ( $needle === trim( (string) wp_parse_url( (string) $known, PHP_URL_PATH ), '/' ) ) {
				return true;
			}
		}

		return false;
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
}
