<?php
/**
 * Snapshot building and storage.
 *
 * @package Concierge_Scout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Groups crawled items into the grounded text the assistant reads.
 */
class CNS_Snapshot {

	/**
	 * Build the snapshot array from crawled items.
	 *
	 * @param array $items Parsed items keyed by ID.
	 * @return array
	 */
	public static function build( $items ) {
		$settings = CNS_Settings::get_settings();
		$brand    = isset( $settings['brand_name'] ) ? trim( (string) $settings['brand_name'] ) : '';
		if ( '' === $brand ) {
			$brand = get_bloginfo( 'name' );
		}

		$prefixes = CNS_Sitemap::excluded_prefixes();
		$sections = array();
		$ids      = array();
		$urls     = array();
		$titles   = array();

		foreach ( (array) $items as $item ) {
			if ( empty( $item['line'] ) || empty( $item['url'] ) ) {
				continue;
			}
			if ( CNS_Sitemap::is_excluded( $item['url'], $prefixes ) ) {
				continue;
			}

			$section                = ! empty( $item['section'] ) ? $item['section'] : __( 'Pages', 'concierge-scout' );
			$sections[ $section ][] = $item['line'];
			$ids[]                  = isset( $item['id'] ) ? (int) $item['id'] : 0;
			$urls[]                 = $item['url'];
			$titles[]               = isset( $item['title'] ) ? $item['title'] : '';
		}

		$total = count( $urls );
		if ( 0 === $total ) {
			return array(
				'text'     => '',
				'ids'      => array(),
				'urls'     => array(),
				'titles'   => array(),
				'items'    => 0,
				'counts'   => array(),
				'built_at' => time(),
				'source'   => 'sitemap',
			);
		}

		$pages_label = __( 'Pages', 'concierge-scout' );
		$posts_label = __( 'Blog posts', 'concierge-scout' );

		uksort(
			$sections,
			function ( $a, $b ) use ( $pages_label, $posts_label ) {
				$weight = function ( $name ) use ( $pages_label, $posts_label ) {
					if ( $pages_label === $name ) {
						return 10;
					}
					if ( $posts_label === $name ) {
						return 20;
					}

					return 50;
				};

				$left  = $weight( $a );
				$right = $weight( $b );

				return $left === $right ? strcasecmp( $a, $b ) : $left - $right;
			}
		);

		$blocks = array();
		$counts = array();
		foreach ( $sections as $section => $lines ) {
			$counts[ $section ] = count( $lines );
			sort( $lines, SORT_NATURAL | SORT_FLAG_CASE );
			$blocks[] = '## ' . $section . "\n" . implode( "\n", $lines );
		}

		$header = array(
			$brand . ' SITE SNAPSHOT (' . $total . ' pages)',
			'Built automatically from the site\'s public pages. Content can change; the linked page is the source of truth.',
			'Base URL: ' . home_url( '/' ),
			'Each line starts with the page type and title, then the page URL, then a short content digest. Only mention pages and links from this list. Never invent services, prices, guarantees or availability.',
			'',
		);

		// Curated blocks come first so retrieval can never drop them.
		$text = implode( "\n", $header ) . "\n";

		$knowledge = isset( $settings['knowledge'] ) ? trim( (string) $settings['knowledge'] ) : '';
		if ( '' !== $knowledge ) {
			$text .= "\n## Additional facts & FAQ\n" . $knowledge;
		}

		$policies = isset( $settings['policies'] ) ? trim( (string) $settings['policies'] ) : '';
		if ( '' !== $policies ) {
			$text .= "\n\n## Company policies & process\n" . $policies;
		}

		$text .= "\n\n" . implode( "\n\n", $blocks );

		return array(
			'text'     => $text,
			'ids'      => array_values( array_unique( $ids ) ),
			'urls'     => $urls,
			'titles'   => $titles,
			'items'    => $total,
			'counts'   => $counts,
			'built_at' => time(),
			'source'   => 'sitemap',
		);
	}

	/**
	 * Build and store the snapshot.
	 *
	 * Stored with autoload disabled: only chat requests need it, and the raw
	 * snapshot is far too large to load on every page view.
	 *
	 * @param array $items Parsed items.
	 * @return array Snapshot that was stored.
	 */
	public static function commit( $items ) {
		$snapshot = self::build( $items );
		update_option( CNS_OPTION_SNAPSHOT, $snapshot, false );

		return $snapshot;
	}
}
