<?php
/**
 * Sitemap discovery, public REST fallback and public-URL filtering.
 *
 * Supports the WordPress core sitemap, Yoast/Rank Math style sitemap indexes
 * and plain single-file sitemaps. Child sitemaps are fetched in parallel.
 * Falls back to /wp-json/wp/v2 listings and then homepage links.
 *
 * @package Concierge_Scout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the crawl queue from the public URL surface of the site.
 */
class CNS_Sitemap {

	const MAX_CHILDREN = 30;

	/**
	 * URL fragments that never belong in the knowledge base.
	 *
	 * @var array
	 */
	private static $skip_parts = array(
		'/cart',
		'/checkout',
		'/my-account',
		'/my-tasks',
		'/order-received',
		'/order-pay',
		'/lost-password',
		'/login',
		'/logout',
		'/search/',
		'/feed/',
		'/wp-admin',
		'/wp-login',
		'/wp-json',
		'/wp-cron',
		'/author/',
		'/page/',
		'?s=',
	);

	/**
	 * Find every public URL for the crawl queue.
	 *
	 * Ladder: sitemaps first (exact list, post types), then the public
	 * WordPress REST listing (works without a sitemap), then the homepage's
	 * internal links as a last resort.
	 *
	 * @return array|WP_Error
	 */
	public static function discover() {
		$prefixes = self::excluded_prefixes();

		foreach ( array( 'wp-sitemap.xml', 'sitemap_index.xml', 'sitemap.xml' ) as $file ) {
			$index_url = home_url( '/' . $file );
			$xml       = CNS_Fetcher::remote_xml( $index_url );
			if ( is_wp_error( $xml ) ) {
				continue;
			}

			$entries = self::entries_from_document( $xml, $index_url, $prefixes );
			if ( ! empty( $entries ) ) {
				return $entries;
			}
		}

		$entries = self::entries_from_rest( $prefixes );
		if ( ! empty( $entries ) ) {
			return $entries;
		}

		$entries = self::entries_from_homepage( $prefixes );
		if ( ! empty( $entries ) ) {
			return $entries;
		}

		return new WP_Error( 'cns_sitemap', __( 'No sitemap, public REST listing or homepage links could be read on this site.', 'concierge-scout' ) );
	}

	/**
	 * Public REST listing fallback: /wp-json/wp/v2/pages and /posts.
	 *
	 * Enabled by default on most WordPress sites even when sitemaps are off.
	 *
	 * @param array $prefixes Excluded prefixes.
	 * @return array
	 */
	private static function entries_from_rest( $prefixes ) {
		$seen    = array();
		$entries = array();

		foreach ( array( 'pages' => 'page', 'posts' => 'post' ) as $endpoint => $type ) {
			for ( $page = 1; $page <= 10; $page++ ) {
				$url = add_query_arg(
					array(
						'per_page' => 100,
						'page'     => $page,
						'_fields'  => 'link',
					),
					home_url( '/wp-json/wp/v2/' . $endpoint )
				);

				$data = CNS_Fetcher::fetch_json( $url );
				if ( is_wp_error( $data ) || ! is_array( $data ) ) {
					break;
				}

				$items = array_values( array_filter( $data, 'is_array' ) );
				if ( empty( $items ) ) {
					break;
				}

				foreach ( $items as $item ) {
					if ( ! empty( $item['link'] ) ) {
						self::add_entry( $entries, $seen, $item['link'], $type, $prefixes );
					}
				}

				if ( count( $items ) < 100 ) {
					break;
				}
			}
		}

		return $entries;
	}

	/**
	 * Last resort: internal links found on the homepage.
	 *
	 * @param array $prefixes Excluded prefixes.
	 * @return array
	 */
	private static function entries_from_homepage( $prefixes ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return array();
		}

		$html = CNS_Fetcher::fetch_html( home_url( '/' ) );
		if ( is_wp_error( $html ) ) {
			return array();
		}

		$previous = libxml_use_internal_errors( true );
		$doc      = new DOMDocument();
		$loaded   = $doc->loadHTML(
			'<?xml encoding="utf-8" ?>' . $html,
			LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			return array();
		}

		$anchors = ( new DOMXPath( $doc ) )->query( '//a[@href]' );
		if ( ! $anchors instanceof DOMNodeList ) {
			return array();
		}

		$seen    = array();
		$entries = array();

		self::add_entry( $entries, $seen, home_url( '/' ), 'page', $prefixes );

		foreach ( $anchors as $anchor ) {
			if ( count( $entries ) >= 500 ) {
				break;
			}

			$href = trim( (string) $anchor->getAttribute( 'href' ) );
			if ( '' === $href || '#' === $href[0] ) {
				continue;
			}
			if ( preg_match( '#^(mailto|tel|javascript|data):#i', $href ) ) {
				continue;
			}

			$url = self::absolute_href( $href );
			if ( '' !== $url ) {
				self::add_entry( $entries, $seen, $url, '', $prefixes );
			}
		}

		return $entries;
	}

	/**
	 * Resolve a homepage href to an absolute on-site URL.
	 *
	 * @param string $href Raw href.
	 * @return string
	 */
	private static function absolute_href( $href ) {
		$href = strtok( (string) $href, '#' );
		if ( false === $href || '' === $href ) {
			return '';
		}

		if ( 0 === strpos( $href, '//' ) ) {
			$scheme = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );

			return esc_url_raw( $scheme . ':' . $href );
		}

		if ( preg_match( '#^https?://#i', $href ) ) {
			return esc_url_raw( $href );
		}

		if ( '/' === $href[0] ) {
			return esc_url_raw( home_url( $href ) );
		}

		return esc_url_raw( home_url( '/' . ltrim( $href, './' ) ) );
	}

	/**
	 * Configuration prefixes that must never enter the knowledge base.
	 *
	 * @return array
	 */
	public static function excluded_prefixes() {
		$settings = CNS_Settings::get_settings();
		$raw      = isset( $settings['extra_excluded_urls'] ) ? (string) $settings['extra_excluded_urls'] : '';
		$lines    = preg_split( '/[\r\n]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		$prefixes = array();

		foreach ( (array) $lines as $line ) {
			$line = untrailingslashit( trim( (string) $line ) );
			if ( '' !== $line ) {
				$prefixes[] = $line;
			}
		}

		return $prefixes;
	}

	/**
	 * Whether a URL starts with one of the excluded prefixes.
	 *
	 * @param string $url      Page URL.
	 * @param array  $prefixes Excluded prefixes.
	 * @return bool
	 */
	public static function is_excluded( $url, $prefixes ) {
		if ( empty( $prefixes ) ) {
			return false;
		}

		$url = untrailingslashit( (string) $url );
		foreach ( $prefixes as $prefix ) {
			if ( 0 === stripos( $url, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param SimpleXMLElement $xml      Parsed sitemap or sitemap index.
	 * @param string           $source   URL the document came from.
	 * @param array            $prefixes Excluded prefixes.
	 * @return array
	 */
	private static function entries_from_document( $xml, $source, $prefixes ) {
		$children = self::sitemap_locs( $xml );

		if ( empty( $children ) ) {
			return self::collect( array( '' => self::url_locs( $xml ) ), $prefixes );
		}

		$children = array_slice( $children, 0, self::MAX_CHILDREN );
		$urls     = array();

		foreach ( $children as $child_url ) {
			if ( ! CNS_Fetcher::is_site_url( $child_url ) ) {
				continue;
			}
			if ( self::should_skip_child( $child_url ) ) {
				continue;
			}
			$urls[] = $child_url;
		}

		$documents = CNS_Fetcher::remote_xml_many( $urls );
		$sets      = array();

		foreach ( $urls as $child_url ) {
			$child = isset( $documents[ $child_url ] ) ? $documents[ $child_url ] : null;
			if ( ! $child instanceof SimpleXMLElement ) {
				continue;
			}
			$sets[ $child_url ] = self::url_locs( $child );
		}

		if ( empty( $sets ) ) {
			return array();
		}

		return self::collect( $sets, $prefixes );
	}

	/**
	 * Turn child sitemap URL sets into queue entries.
	 *
	 * @param array $sets     Sitemap URL => list of page URLs.
	 * @param array $prefixes Excluded prefixes.
	 * @return array
	 */
	private static function collect( $sets, $prefixes ) {
		$seen    = array();
		$entries = array();

		foreach ( $sets as $sitemap_url => $urls ) {
			$type = self::post_type_from_sitemap( (string) $sitemap_url );

			foreach ( $urls as $url ) {
				self::add_entry( $entries, $seen, $url, $type, $prefixes );
			}
		}

		return $entries;
	}

	/**
	 * Append an allowed URL to the entry list.
	 *
	 * @param array  $entries  Entry list (by reference).
	 * @param array  $seen     Seen URL keys (by reference).
	 * @param string $url      Candidate URL.
	 * @param string $type     Post type.
	 * @param array  $prefixes Excluded prefixes.
	 */
	private static function add_entry( &$entries, &$seen, $url, $type, $prefixes ) {
		$url = esc_url_raw( (string) $url );

		if ( ! self::is_allowed_url( $url ) || self::is_excluded( $url, $prefixes ) ) {
			return;
		}

		$key = strtolower( untrailingslashit( $url ) );
		if ( isset( $seen[ $key ] ) ) {
			return;
		}
		$seen[ $key ] = true;

		if ( '' === $type && false !== strpos( (string) wp_parse_url( $url, PHP_URL_PATH ), '/blog/' ) ) {
			$type = 'post';
		}

		$entries[] = array(
			'id'        => CNS_Parser::url_key( $url ),
			'url'       => $url,
			'title'     => '',
			'post_type' => $type,
			'order'     => count( $entries ),
		);
	}

	/**
	 * Whether a URL is a crawlable public page.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	private static function is_allowed_url( $url ) {
		if ( ! CNS_Fetcher::is_site_url( $url ) ) {
			return false;
		}

		$path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( preg_match( '/\.(jpe?g|png|gif|svg|webp|avif|pdf|zip|gz|mp4|mp3|css|js|ico|xml|json|txt)$/i', $path ) ) {
			return false;
		}

		$lower = strtolower( $url );
		foreach ( self::$skip_parts as $part ) {
			if ( '?s=' === $part ) {
				if ( false !== strpos( $lower, '?s=' ) ) {
					return false;
				}
				continue;
			}
			if ( false !== strpos( $path, $part ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * User and author sitemaps add no answerable content.
	 *
	 * @param string $url Child sitemap URL.
	 * @return bool
	 */
	private static function should_skip_child( $url ) {
		return (bool) preg_match( '/(?:users|author)[-_]sitemap|wp-sitemap-users-/i', $url );
	}

	/**
	 * Post type encoded in a sitemap filename.
	 *
	 * @param string $url Child sitemap URL.
	 * @return string
	 */
	private static function post_type_from_sitemap( $url ) {
		if ( '' === $url ) {
			return '';
		}

		if ( preg_match( '/wp-sitemap-(?:posts|taxonomies)-([a-z0-9_-]+)-\d+\.xml/i', $url, $match ) ) {
			return strtolower( $match[1] );
		}

		if ( preg_match( '#/([a-z0-9_-]+)-sitemap\d*\.xml#i', $url, $match ) ) {
			$name = strtolower( $match[1] );
			$map  = array(
				'post'     => 'post',
				'page'     => 'page',
				'category' => 'category',
				'post_tag' => 'post_tag',
				'tag'      => 'post_tag',
				'author'   => 'author',
			);

			return isset( $map[ $name ] ) ? $map[ $name ] : $name;
		}

		return '';
	}

	/**
	 * Child sitemap locations from an index document.
	 *
	 * @param SimpleXMLElement $xml Parsed sitemap.
	 * @return array
	 */
	private static function sitemap_locs( $xml ) {
		$root = self::ns_root( $xml );
		$locs = array();

		if ( isset( $root->sitemap ) ) {
			foreach ( $root->sitemap as $node ) {
				$loc = trim( (string) $node->loc );
				if ( '' !== $loc ) {
					$locs[] = esc_url_raw( $loc );
				}
			}
		}

		return $locs;
	}

	/**
	 * Page locations from a URL set document.
	 *
	 * @param SimpleXMLElement $xml Parsed sitemap.
	 * @return array
	 */
	private static function url_locs( $xml ) {
		$root = self::ns_root( $xml );
		$urls = array();

		if ( isset( $root->url ) ) {
			foreach ( $root->url as $node ) {
				$loc = trim( (string) $node->loc );
				if ( '' !== $loc ) {
					$urls[] = esc_url_raw( $loc );
				}
			}
		}

		return $urls;
	}

	/**
	 * Root children resolved against the document's default namespace.
	 *
	 * @param SimpleXMLElement $xml Parsed sitemap.
	 * @return SimpleXMLElement
	 */
	private static function ns_root( $xml ) {
		$namespaces = $xml->getDocNamespaces( true );

		if ( isset( $namespaces[''] ) && '' !== (string) $namespaces[''] ) {
			return $xml->children( $namespaces[''] );
		}

		return $xml->children();
	}
}
