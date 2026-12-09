<?php
/**
 * DOM-based page parsing: title, content digest, metadata and skip rules.
 *
 * @package Concierge_Scout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns fetched HTML into a snapshot item.
 */
class CNS_Parser {

	const PAGE_CHARS = 600;
	const POST_CHARS = 240;

	/**
	 * Block-level tags that separate text runs.
	 *
	 * @var array
	 */
	private static $block_tags = array(
		'address', 'article', 'aside', 'blockquote', 'br', 'dd', 'div', 'dl', 'dt',
		'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
		'header', 'li', 'main', 'nav', 'ol', 'p', 'section', 'table', 'td', 'th',
		'tr', 'ul',
	);

	/**
	 * Parse one fetched page into a snapshot item.
	 *
	 * @param array  $entry Queue entry: id, url, post_type, order.
	 * @param string $html  Fetched HTML.
	 * @return array|WP_Error
	 */
	public static function parse( $entry, $html ) {
		$url = isset( $entry['url'] ) ? esc_url_raw( (string) $entry['url'] ) : '';
		if ( '' === $url ) {
			return new WP_Error( 'cns_url', __( 'Missing page URL.', 'concierge-scout' ) );
		}

		$doc = self::load_dom( (string) $html );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}

		$xp = new DOMXPath( $doc );

		if ( self::is_noindex( $xp ) ) {
			return new WP_Error( 'cns_noindex', __( 'Page is marked noindex.', 'concierge-scout' ) );
		}

		if ( self::is_duplicate( $xp, $url ) ) {
			return new WP_Error( 'cns_canonical', __( 'Page duplicates another canonical URL.', 'concierge-scout' ) );
		}

		$title = self::page_title( $xp );
		if ( '' === $title ) {
			return new WP_Error( 'cns_title', __( 'Page has no readable title.', 'concierge-scout' ) );
		}

		self::strip_chrome( $xp );

		$type        = isset( $entry['post_type'] ) ? (string) $entry['post_type'] : '';
		$is_post     = in_array( $type, array( 'post', 'post_tag' ), true );
		$content     = self::extract_content( $xp );
		$description = self::meta_description( $xp );

		$content = preg_replace( '/^' . preg_quote( $title, '/' ) . '\s*/iu', '', $content );

		if ( strlen( $content ) < 120 && '' !== $description ) {
			$content = $description;
		}

		$digest = self::compose_digest( $content, $is_post ? self::POST_CHARS : self::PAGE_CHARS );
		$label  = $is_post ? __( 'Post', 'concierge-scout' ) : __( 'Page', 'concierge-scout' );

		$line = '[' . $label . '] ' . $title . ' — ' . $url;
		if ( '' !== $digest ) {
			$line .= ' — ' . $digest;
		}

		return array(
			'id'         => isset( $entry['id'] ) ? (int) $entry['id'] : self::url_key( $url ),
			'url'        => $url,
			'title'      => $title,
			'post_type'  => $type,
			'section'    => self::section_for( $type, $url ),
			'line'       => $line,
			'chars'      => strlen( $digest ),
			'order'      => isset( $entry['order'] ) ? (int) $entry['order'] : 0,
			'fetched_at' => time(),
		);
	}

	/**
	 * Stable numeric cache key for a URL.
	 *
	 * @param string $url Page URL.
	 * @return int
	 */
	public static function url_key( $url ) {
		return (int) ( abs( crc32( strtolower( untrailingslashit( $url ) ) ) ) % 2000000000 ) + 1;
	}

	/**
	 * Normalise text: decode entities and collapse whitespace.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function clean( $value ) {
		$value = wp_strip_all_tags( (string) $value );
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = preg_replace( '/\s+/u', ' ', $value );

		return trim( (string) $value );
	}

	/**
	 * Trim to a character budget, appending an ellipsis.
	 *
	 * @param string $value Raw value.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	public static function trim_text( $value, $limit ) {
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

	/**
	 * Build a digest that keeps the opening sentence, the fact-bearing
	 * sentences (prices, numbers, terms) and up to two FAQ pairs.
	 *
	 * @param string $content Page text.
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
		$first   = self::clean( $sentences[0] );
		$picked  = array( 0 => true );
		$length  = self::length( $first );
		$scored  = array();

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
	 * Extract question → answer pairs from the page text.
	 *
	 * @param string $content Page text.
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
	 * Whether a URL path belongs to a taxonomy sitemap type.
	 *
	 * @param string $type Sitemap type.
	 * @return string Section label.
	 */
	private static function section_for( $type, $url ) {
		$map = array(
			'post'     => __( 'Blog posts', 'concierge-scout' ),
			'post_tag' => __( 'Tags', 'concierge-scout' ),
			'tag'      => __( 'Tags', 'concierge-scout' ),
			'category' => __( 'Categories', 'concierge-scout' ),
			'author'   => __( 'Authors', 'concierge-scout' ),
		);

		if ( isset( $map[ $type ] ) ) {
			return $map[ $type ];
		}

		if ( '' !== $type && 'page' !== $type ) {
			return ucwords( str_replace( array( '-', '_' ), ' ', $type ) );
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( false !== strpos( $path, '/blog/' ) ) {
			return __( 'Blog posts', 'concierge-scout' );
		}

		return __( 'Pages', 'concierge-scout' );
	}

	/**
	 * @param string $html Page HTML.
	 * @return DOMDocument|WP_Error
	 */
	private static function load_dom( $html ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return new WP_Error( 'cns_dom', 'The DOM extension is not available.' );
		}

		if ( strlen( $html ) < 100 ) {
			return new WP_Error( 'cns_empty_body', 'Empty page body.' );
		}

		$doc = new DOMDocument();

		$previous = libxml_use_internal_errors( true );
		$loaded   = $doc->loadHTML(
			'<?xml encoding="utf-8" ?>' . $html,
			LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			return new WP_Error( 'cns_html', 'Unreadable HTML.' );
		}

		return $doc;
	}

	/**
	 * Whether the page asks search engines not to index it.
	 *
	 * @param DOMXPath $xp Document.
	 * @return bool
	 */
	private static function is_noindex( DOMXPath $xp ) {
		foreach ( array( '//meta[@name="robots"]', '//meta[@name="googlebot"]' ) as $query ) {
			$nodes = $xp->query( $query );
			if ( ! $nodes instanceof DOMNodeList ) {
				continue;
			}
			foreach ( $nodes as $node ) {
				if ( preg_match( '/\bnoindex\b/i', (string) $node->getAttribute( 'content' ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether the page declares a different canonical path on this site.
	 *
	 * @param DOMXPath $xp  Document.
	 * @param string   $url Requested URL.
	 * @return bool
	 */
	private static function is_duplicate( DOMXPath $xp, $url ) {
		$nodes = $xp->query( '//link[@rel="canonical"]' );
		if ( ! $nodes instanceof DOMNodeList || 0 === $nodes->length ) {
			return false;
		}

		$canonical = esc_url_raw( (string) $nodes->item( 0 )->getAttribute( 'href' ) );
		if ( '' === $canonical || ! CNS_Fetcher::is_site_url( $canonical ) ) {
			return false;
		}

		$canonical_path = untrailingslashit( (string) wp_parse_url( $canonical, PHP_URL_PATH ) );
		$requested_path = untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );

		return '' !== $canonical_path && $canonical_path !== $requested_path;
	}

	/**
	 * First content heading, falling back to the document title.
	 *
	 * @param DOMXPath $xp Document.
	 * @return string
	 */
	private static function page_title( DOMXPath $xp ) {
		$headings = $xp->query( '//h1[not(ancestor::nav) and not(ancestor::footer) and not(ancestor::aside)]' );
		if ( $headings instanceof DOMNodeList ) {
			foreach ( $headings as $heading ) {
				$title = self::clean( $heading->textContent );
				if ( '' !== $title ) {
					return $title;
				}
			}
		}

		$titles = $xp->query( '//title' );
		if ( $titles instanceof DOMNodeList && $titles->length > 0 ) {
			$title = self::clean( $titles->item( 0 )->textContent );
			$site  = self::clean( get_bloginfo( 'name' ) );
			if ( '' !== $site ) {
				$title = preg_replace( '/\s*[-|–—]\s*' . preg_quote( $site, '/' ) . '\s*$/i', '', $title );
			}

			return trim( (string) $title );
		}

		return '';
	}

	/**
	 * Remove navigation, scripts and hidden text before extraction.
	 *
	 * @param DOMXPath $xp Document.
	 */
	private static function strip_chrome( DOMXPath $xp ) {
		$queries = array(
			'//script',
			'//style',
			'//noscript',
			'//svg',
			'//iframe',
			'//form',
			'//template',
			'//nav',
			'//footer',
			'//aside',
			'//header[not(ancestor::main) and not(ancestor::article)]',
			'//*[@hidden]',
			'//*[@aria-hidden="true"]',
			'//*[contains(@style,"display:none")]',
			'//*[contains(@style,"display: none")]',
		);

		foreach ( $queries as $query ) {
			$nodes = $xp->query( $query );
			if ( ! $nodes instanceof DOMNodeList ) {
				continue;
			}

			$list = array();
			foreach ( $nodes as $node ) {
				$list[] = $node;
			}

			foreach ( $list as $node ) {
				if ( $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
			}
		}
	}

	/**
	 * Readable body text from the main content region.
	 *
	 * @param DOMXPath $xp Document.
	 * @return string
	 */
	private static function extract_content( DOMXPath $xp ) {
		$candidates = array(
			'//main',
			'//article',
			'//*[@id="content"]',
			'//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]',
			'//*[contains(concat(" ", normalize-space(@class), " "), " site-main ")]',
			'//*[contains(concat(" ", normalize-space(@class), " "), " post-content ")]',
		);

		foreach ( $candidates as $query ) {
			$nodes = $xp->query( $query );
			if ( ! $nodes instanceof DOMNodeList || 0 === $nodes->length ) {
				continue;
			}

			$text = self::node_text( $nodes->item( 0 ) );
			if ( strlen( $text ) > 120 ) {
				return $text;
			}
		}

		$body = $xp->query( '//body' );
		if ( $body instanceof DOMNodeList && $body->length > 0 ) {
			return self::node_text( $body->item( 0 ) );
		}

		return '';
	}

	/**
	 * Meta description used when a page body is mostly markup.
	 *
	 * @param DOMXPath $xp Document.
	 * @return string
	 */
	private static function meta_description( DOMXPath $xp ) {
		$queries = array(
			'//meta[@name="description"]',
			'//meta[@property="og:description"]',
		);

		foreach ( $queries as $query ) {
			$nodes = $xp->query( $query );
			if ( ! $nodes instanceof DOMNodeList || 0 === $nodes->length ) {
				continue;
			}

			$description = self::clean( (string) $nodes->item( 0 )->getAttribute( 'content' ) );
			if ( '' !== $description ) {
				return $description;
			}
		}

		return '';
	}

	/**
	 * Flatten a DOM subtree to text with block spacing.
	 *
	 * @param DOMNode $node Root node.
	 * @return string
	 */
	private static function node_text( DOMNode $node ) {
		$text = '';
		self::walk( $node, $text );

		return self::clean( $text );
	}

	/**
	 * @param DOMNode $node Current node.
	 * @param string  $text Accumulated text (by reference).
	 */
	private static function walk( DOMNode $node, &$text ) {
		if ( XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType ) {
			$text .= $node->nodeValue;

			return;
		}

		if ( XML_ELEMENT_NODE !== $node->nodeType ) {
			return;
		}

		$tag   = strtolower( $node->nodeName );
		$block = in_array( $tag, self::$block_tags, true );

		if ( $block ) {
			$text .= ' ';
		}

		foreach ( $node->childNodes as $child ) {
			self::walk( $child, $text );
		}

		if ( $block ) {
			$text .= ' ';
		}
	}
}
