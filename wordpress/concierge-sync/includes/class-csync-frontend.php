<?php
/**
 * Front-end assets for the concierge widget.
 *
 * The widget itself is a shared, neutral component; this class only injects
 * the Site Profile (brand mark, colours, font and chat copy) on top of it.
 *
 * @package Concierge_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the widget on guest-facing pages.
 */
class CSYNC_Frontend {

	const HANDLE = 'csync-concierge';

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue() {
		if ( is_admin() ) {
			return;
		}

		if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) {
			return;
		}

		$settings = CSYNC_Settings::get_settings();
		$brand    = '' !== trim( (string) $settings['brand_name'] ) ? trim( (string) $settings['brand_name'] ) : get_bloginfo( 'name' );
		$mark     = $this->brand_mark( $brand );

		wp_enqueue_style(
			self::HANDLE,
			CSYNC_PLUGIN_URL . 'assets/css/concierge-widget.css',
			array(),
			CSYNC_VERSION
		);

		wp_enqueue_script(
			self::HANDLE,
			CSYNC_PLUGIN_URL . 'assets/js/concierge-widget.js',
			array(),
			CSYNC_VERSION,
			true
		);

		wp_add_inline_style( self::HANDLE, $this->profile_css( $settings ) );

		wp_localize_script(
			self::HANDLE,
			'TTC_WIDGET',
			array(
				'endpoint'    => esc_url_raw( rest_url( 'concierge-sync/v1/chat' ) ),
				'token'       => class_exists( 'CSYNC_REST_Controller' ) ? CSYNC_REST_Controller::token() : '',
				'brandMark'   => $mark,
				'storageKey'  => 'csync_chat_history_v1',
				'openKey'     => 'csync_widget_open',
				'posKey'      => 'csync_widget_pos',
				'launcherKey' => 'csync_launcher_pos',
				'nudgeKey'    => 'csync_nudge_count',
				'teaserKey'   => 'csync_teaser_seen',
				'nudge'       => array(
					'delay'    => 4000,
					'interval' => 12000,
					'max'      => 3,
				),
				'maxHistory'  => 10,
				'maxChars'    => 500,
				'greeting'    => $this->greeting( $settings, $brand ),
				'chips'       => $this->chips( $settings ),
				'strings'     => array(
					'title'       => sprintf( __( '%s Assistant', 'concierge-sync' ), $brand ),
					'status'      => __( 'Online 24/7 · replies in seconds', 'concierge-sync' ),
					'concierge'   => $brand,
					'starters'    => __( 'Quick questions', 'concierge-sync' ),
					'open'        => sprintf( __( 'Chat with %s', 'concierge-sync' ), $brand ),
					'close'       => __( 'Close chat', 'concierge-sync' ),
					'placeholder' => __( 'Ask about services, prices or hours…', 'concierge-sync' ),
					'send'        => __( 'Send', 'concierge-sync' ),
					'typing'      => __( 'Assistant is typing…', 'concierge-sync' ),
					'error'       => __( 'Sorry, I could not connect just now. Please try again.', 'concierge-sync' ),
					'timeout'     => __( 'That took longer than expected. Please try again.', 'concierge-sync' ),
					'retry'       => __( 'Retry', 'concierge-sync' ),
					'clear'       => __( 'Start a new conversation', 'concierge-sync' ),
					'disclaimer'  => __( 'AI can make mistakes — confirm important details with the team.', 'concierge-sync' ),
					'messenger'   => __( 'Message us on Messenger', 'concierge-sync' ),
					'whatsapp'    => __( 'Message us on WhatsApp', 'concierge-sync' ),
					'email'       => __( 'Email us', 'concierge-sync' ),
					'drag'        => __( 'Drag to move. Double-click to reset.', 'concierge-sync' ),
					'online'      => __( 'Online now · AI assistant', 'concierge-sync' ),
					'teaser'      => $this->teaser( $settings ),
					'teaserClose' => __( 'Dismiss message', 'concierge-sync' ),
				),
			)
		);
	}

	/**
	 * First visible character of the brand, used as the monogram.
	 *
	 * @param string $brand Brand name.
	 * @return string
	 */
	private function brand_mark( $brand ) {
		$brand = trim( wp_strip_all_tags( (string) $brand ) );
		if ( '' === $brand ) {
			return 'A';
		}

		if ( function_exists( 'mb_substr' ) ) {
			return mb_strtoupper( mb_substr( $brand, 0, 1 ) );
		}

		return strtoupper( substr( $brand, 0, 1 ) );
	}

	private function greeting( $settings, $brand ) {
		$greeting = isset( $settings['greeting'] ) ? trim( (string) $settings['greeting'] ) : '';
		if ( '' !== $greeting ) {
			return $greeting;
		}

		return sprintf(
			/* translators: %s: brand name. */
			__( 'Hi! I’m the %s assistant. Ask me about our services, prices or hours.', 'concierge-sync' ),
			$brand
		);
	}

	private function teaser( $settings ) {
		$teaser = isset( $settings['teaser'] ) ? trim( (string) $settings['teaser'] ) : '';
		if ( '' !== $teaser ) {
			return $teaser;
		}

		return __( 'Hi! I can answer questions about our services, prices and hours.', 'concierge-sync' );
	}

	/**
	 * Quick-question chips from the profile, falling back to defaults.
	 *
	 * @param array $settings Site profile.
	 * @return array
	 */
	private function chips( $settings ) {
		$raw   = isset( $settings['chips'] ) ? (string) $settings['chips'] : '';
		$lines = preg_split( '/[\r\n]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		$chips = array();

		foreach ( (array) $lines as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$chips[] = $line;
			}
		}

		if ( ! empty( $chips ) ) {
			return array_slice( $chips, 0, 4 );
		}

		return array(
			__( 'What services do you offer?', 'concierge-sync' ),
			__( 'How much does it cost?', 'concierge-sync' ),
			__( 'How do I get started?', 'concierge-sync' ),
			__( 'Where are you located?', 'concierge-sync' ),
		);
	}

	/**
	 * Inline CSS variables that theme the shared widget for this site.
	 *
	 * @param array $settings Site profile.
	 * @return string
	 */
	private function profile_css( $settings ) {
		$accent = (string) $settings['accent_color'];
		$hover  = (string) $settings['hover_color'];
		$header = (string) $settings['header_color'];
		$font   = (string) $settings['font_family'];

		$css = sprintf(
			'#ttc-concierge{--ttc-primary:%1$s;--ttc-primary-hover:%2$s;--ttc-primary-soft:%3$s;--ttc-header:%4$s;--ttc-header-dark:%5$s;--ttc-font:%6$s;--ttc-on-primary:%7$s;--ttc-on-header:%8$s;--ttc-on-hover:%9$s}',
			esc_attr( $accent ),
			esc_attr( $hover ),
			esc_attr( $this->tint( $accent, 0.9 ) ),
			esc_attr( $header ),
			esc_attr( $this->darken( $header, 0.82 ) ),
			esc_attr( $font ),
			esc_attr( $this->contrast_color( $accent ) ),
			esc_attr( $this->contrast_color( $header ) ),
			esc_attr( $this->contrast_color( $hover ) )
		);

		return $css;
	}

	/**
	 * Readable text colour (near-black or white) for a background.
	 *
	 * @param string $hex Background hex colour.
	 * @return string
	 */
	private function contrast_color( $hex ) {
		$rgb = self::hex_to_rgb( $hex );
		if ( ! $rgb ) {
			return '#ffffff';
		}

		$channels = array_map(
			function ( $value ) {
				$value = $value / 255;

				return $value <= 0.03928 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 );
			},
			$rgb
		);

		$luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

		return $luminance > 0.55 ? '#172b4d' : '#ffffff';
	}

	/**
	 * @param string $hex   Hex colour.
	 * @param float  $ratio Multiplier below 1.
	 * @return string
	 */
	private function darken( $hex, $ratio ) {
		$rgb = self::hex_to_rgb( $hex );
		if ( ! $rgb ) {
			return $hex;
		}

		return sprintf(
			'#%02x%02x%02x',
			(int) round( $rgb[0] * $ratio ),
			(int) round( $rgb[1] * $ratio ),
			(int) round( $rgb[2] * $ratio )
		);
	}

	/**
	 * Mix a colour with white.
	 *
	 * @param string $hex   Hex colour.
	 * @param float  $ratio Amount of white, 0-1.
	 * @return string
	 */
	private function tint( $hex, $ratio ) {
		$rgb = self::hex_to_rgb( $hex );
		if ( ! $rgb ) {
			return $hex;
		}

		return sprintf(
			'#%02x%02x%02x',
			(int) round( $rgb[0] + ( 255 - $rgb[0] ) * $ratio ),
			(int) round( $rgb[1] + ( 255 - $rgb[1] ) * $ratio ),
			(int) round( $rgb[2] + ( 255 - $rgb[2] ) * $ratio )
		);
	}

	/**
	 * @param string $hex Hex colour.
	 * @return array|false
	 */
	private static function hex_to_rgb( $hex ) {
		$hex = ltrim( trim( (string) $hex ), '#' );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		if ( ! preg_match( '/^[0-9a-f]{6}$/i', $hex ) ) {
			return false;
		}

		return array(
			hexdec( substr( $hex, 0, 2 ) ),
			hexdec( substr( $hex, 2, 2 ) ),
			hexdec( substr( $hex, 4, 2 ) ),
		);
	}
}
