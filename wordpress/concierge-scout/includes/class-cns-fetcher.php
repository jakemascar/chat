<?php
/**
 * Same-site HTTP access: single fetches, parallel fetches and XML loading.
 *
 * @package Concierge_Scout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches public pages from this site only.
 */
class CNS_Fetcher {

	const TIMEOUT   = 15;
	const REDIRECTS = 2;
	const MAX_BYTES = 2621440;

	/**
	 * Response validators per URL from the most recent fetch.
	 *
	 * @var array
	 */
	private static $meta = array();

	/**
	 * Fetch one same-site URL as HTML.
	 *
	 * @param string $url Page URL.
	 * @return string|WP_Error
	 */
	public static function fetch_html( $url ) {
		$url   = esc_url_raw( (string) $url );
		$valid = self::validate( $url );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => self::REDIRECTS,
				'sslverify'           => self::verify_ssl(),
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => self::request_headers(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'cns_fetch', $response->get_error_message() );
		}

		self::$meta[ $url ] = array(
			'etag'          => (string) wp_remote_retrieve_header( $response, 'etag' ),
			'last_modified' => (string) wp_remote_retrieve_header( $response, 'last-modified' ),
		);

		return self::read_body(
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_body( $response )
		);
	}

	/**
	 * Fetch several same-site URLs in parallel.
	 *
	 * The caller controls concurrency by limiting the batch size.
	 *
	 * @param array $urls         URLs.
	 * @param array $conditionals Optional URL => array( etag, last_modified ).
	 * @return array Map of URL => string|WP_Error.
	 */
	public static function fetch_many( $urls, $conditionals = array() ) {
		$urls   = array_values( array_unique( array_map( 'strval', (array) $urls ) ) );
		$result = array();
		self::$meta = array();

		if ( empty( $urls ) ) {
			return $result;
		}

		$class = self::requests_class();
		if ( '' === $class ) {
			foreach ( $urls as $url ) {
				$result[ $url ] = self::fetch_html( $url );
			}

			return $result;
		}

		$requests = array();
		foreach ( $urls as $url ) {
			$url   = esc_url_raw( $url );
			$valid = self::validate( $url );
			if ( is_wp_error( $valid ) ) {
				$result[ $url ] = $valid;
				continue;
			}

			$headers     = self::request_headers();
			$conditional = isset( $conditionals[ $url ] ) && is_array( $conditionals[ $url ] ) ? $conditionals[ $url ] : array();
			if ( ! empty( $conditional['etag'] ) ) {
				$headers['If-None-Match'] = (string) $conditional['etag'];
			}
			if ( ! empty( $conditional['last_modified'] ) ) {
				$headers['If-Modified-Since'] = (string) $conditional['last_modified'];
			}

			$requests[ $url ] = array(
				'url'     => $url,
				'type'    => 'GET',
				'headers' => $headers,
			);
		}

		if ( empty( $requests ) ) {
			return $result;
		}

		$responses = $class::request_multiple(
			$requests,
			array(
				'timeout'   => self::TIMEOUT,
				'redirects' => self::REDIRECTS,
				'verify'    => self::verify_ssl(),
			)
		);

		foreach ( $requests as $url => $request ) {
			$response       = isset( $responses[ $url ] ) ? $responses[ $url ] : null;
			$result[ $url ] = self::read_requests_response( $response, $url );
		}

		return $result;
	}

	/**
	 * ETag and Last-Modified captured for one URL during the last fetch.
	 *
	 * @param string $url Page URL.
	 * @return array
	 */
	public static function headers_for( $url ) {
		$url = esc_url_raw( (string) $url );

		return isset( self::$meta[ $url ] )
			? self::$meta[ $url ]
			: array(
				'etag'          => '',
				'last_modified' => '',
			);
	}

	/**
	 * Fetch one public WordPress REST listing as decoded JSON.
	 *
	 * Only /wp-json/wp/v2/ reads are allowed: that endpoint is site content
	 * published for anonymous visitors, never admin or private data.
	 *
	 * @param string $url REST URL.
	 * @return array|WP_Error
	 */
	public static function fetch_json( $url ) {
		$url  = esc_url_raw( (string) $url );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( ! self::is_site_url( $url ) || 0 !== strpos( $path, '/wp-json/wp/v2/' ) ) {
			return new WP_Error( 'cns_url', __( 'Refused to read a non-public REST URL.', 'concierge-scout' ) );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => self::REDIRECTS,
				'sslverify'           => self::verify_ssl(),
				'limit_response_size' => 1048576,
				'headers'             => array(
					'Accept'          => 'application/json',
					'Accept-Encoding' => 'identity',
					'User-Agent'      => 'ConciergeScout/' . CNS_VERSION . ' (+' . home_url( '/' ) . ')',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'cns_fetch', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'cns_rest', 'HTTP ' . $code );
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $data ) ? $data : new WP_Error( 'cns_rest', 'Unreadable REST response.' );
	}

	/**
	 * Fetch and parse one same-site XML document.
	 *
	 * @param string $url XML URL.
	 * @return SimpleXMLElement|WP_Error
	 */
	public static function remote_xml( $url ) {
		$body = self::fetch_html( $url );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$xml = self::load_xml( $body );

		return $xml ? $xml : new WP_Error( 'cns_xml', 'Unreadable XML response.' );
	}

	/**
	 * Fetch and parse several same-site XML documents in parallel.
	 *
	 * @param array $urls XML URLs.
	 * @return array Map of URL => SimpleXMLElement|WP_Error.
	 */
	public static function remote_xml_many( $urls ) {
		$bodies = self::fetch_many( $urls );
		$result = array();

		foreach ( $bodies as $url => $body ) {
			if ( is_wp_error( $body ) ) {
				$result[ $url ] = $body;
				continue;
			}

			$xml            = self::load_xml( $body );
			$result[ $url ] = $xml ? $xml : new WP_Error( 'cns_xml', 'Unreadable XML response.' );
		}

		return $result;
	}

	/**
	 * Whether a URL belongs to this site (host and effective port).
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	public static function is_site_url( $url ) {
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		$home   = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		if ( ! $host || ! $home || 0 !== strcasecmp( $host, $home ) ) {
			return false;
		}

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		$home_scheme = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) );
		$home_port   = (int) wp_parse_url( home_url( '/' ), PHP_URL_PORT );
		$url_port    = (int) wp_parse_url( $url, PHP_URL_PORT );
		$home_port   = $home_port > 0 ? $home_port : ( 'https' === $home_scheme ? 443 : 80 );
		$url_port    = $url_port > 0 ? $url_port : ( 'https' === $scheme ? 443 : 80 );

		return $home_port === $url_port;
	}

	/**
	 * Skip certificate verification only for known local development hosts.
	 *
	 * @return bool
	 */
	public static function verify_ssl() {
		$host  = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$local = in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true )
			|| (bool) preg_match( '/\.(test|local|localhost)$/i', $host );

		return (bool) apply_filters( 'cns_ssl_verify', ! $local );
	}

	/**
	 * Reject empty, foreign and private WordPress URLs.
	 *
	 * @param string $url URL.
	 * @return true|WP_Error
	 */
	private static function validate( $url ) {
		if ( '' === $url ) {
			return new WP_Error( 'cns_url', __( 'Missing page URL.', 'concierge-scout' ) );
		}

		if ( ! self::is_site_url( $url ) ) {
			return new WP_Error( 'cns_host', __( 'Refused to fetch a URL outside this site.', 'concierge-scout' ) );
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		foreach ( array( '/wp-admin', '/wp-login', '/wp-json', '/wp-cron' ) as $private ) {
			if ( 0 === strpos( $path, $private ) ) {
				return new WP_Error( 'cns_private', __( 'Refused to fetch a private WordPress path.', 'concierge-scout' ) );
			}
		}

		return true;
	}

	private static function request_headers() {
		return array(
			'Accept'          => 'text/html,application/xhtml+xml,application/xml',
			'Accept-Encoding' => 'identity',
			'Cache-Control'   => 'no-cache',
			'User-Agent'      => 'ConciergeScout/' . CNS_VERSION . ' (+' . home_url( '/' ) . ')',
		);
	}

	/**
	 * @param array  $response Requests response or exception.
	 * @param string $url      Requested URL.
	 * @return string|WP_Error
	 */
	private static function read_requests_response( $response, $url ) {
		if ( null === $response ) {
			return new WP_Error( 'cns_fetch', 'No response.' );
		}

		if ( $response instanceof WP_Error ) {
			return $response;
		}

		if ( $response instanceof Exception ) {
			return new WP_Error( 'cns_fetch', $response->getMessage() );
		}

		if ( ! is_object( $response ) || ! isset( $response->status_code, $response->body ) ) {
			return new WP_Error( 'cns_fetch', 'Unreadable response.' );
		}

		if ( isset( $response->headers ) ) {
			self::$meta[ $url ] = array(
				'etag'          => self::header_value( $response->headers, 'etag' ),
				'last_modified' => self::header_value( $response->headers, 'last-modified' ),
			);
		}

		return self::read_body( (int) $response->status_code, (string) $response->body );
	}

	/**
	 * @param array|object $headers Response headers.
	 * @param string       $name    Header name.
	 * @return string
	 */
	private static function header_value( $headers, $name ) {
		if ( is_object( $headers ) && isset( $headers[ $name ] ) ) {
			return (string) $headers[ $name ];
		}

		if ( is_array( $headers ) && isset( $headers[ $name ] ) ) {
			return (string) $headers[ $name ];
		}

		return '';
	}

	/**
	 * @param int    $code HTTP status.
	 * @param string $body Response body.
	 * @return string|WP_Error
	 */
	private static function read_body( $code, $body ) {
		if ( 304 === $code ) {
			return new WP_Error( 'cns_not_modified', 'Page has not changed.' );
		}
		if ( 404 === $code || 410 === $code ) {
			return new WP_Error( 'cns_gone', 'Page no longer exists.' );
		}
		if ( 200 !== $code ) {
			return new WP_Error( 'cns_http', 'HTTP ' . $code );
		}
		if ( strlen( $body ) > self::MAX_BYTES ) {
			$body = substr( $body, 0, self::MAX_BYTES );
		}
		if ( strlen( $body ) < 100 ) {
			return new WP_Error( 'cns_empty_body', 'Empty page body.' );
		}

		return $body;
	}

	/**
	 * Bundled PHP HTTP library, whichever namespace the WordPress version ships.
	 *
	 * @return string Class name or ''.
	 */
	private static function requests_class() {
		if ( class_exists( 'WpOrg\\Requests\\Requests' ) ) {
			return 'WpOrg\\Requests\\Requests';
		}
		if ( class_exists( 'Requests' ) ) {
			return 'Requests';
		}

		return '';
	}

	/**
	 * Safely parse an XML string.
	 *
	 * @param string $body XML body.
	 * @return SimpleXMLElement|false
	 */
	private static function load_xml( $body ) {
		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return false;
		}

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( (string) $body, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $xml ? $xml : false;
	}
}
