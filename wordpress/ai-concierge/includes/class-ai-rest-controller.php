<?php
/**
 * Public chat REST endpoint with IP rate limiting and graceful fallbacks.
 *
 * @package TaskTweaky_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers POST /tasktweaky-ai/v1/chat.
 */
class ID_AI_REST_Controller {

	const NAMESPACE_V1 = 'tasktweaky-ai/v1';
	const ROUTE        = '/chat';

	const MAX_MESSAGES      = 10;
	const MAX_USER_CHARS    = 500;
	const MAX_MODEL_CHARS   = 1200;
	const RATE_PER_MINUTE   = 15;
	const RATE_PER_HOUR     = 60;

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_chat' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'messages' => array(
						'required' => true,
						'type'     => 'array',
					),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_chat( $request ) {
		$messages = $this->prepare_messages( $request->get_param( 'messages' ) );

		if ( is_wp_error( $messages ) ) {
			return $messages;
		}

		$limited = self::rate_limit( self::client_ip() );
		if ( '' !== $limited ) {
			return $this->fallback_response( $limited );
		}

		$result = ID_AI_Gemini_Client::generate( $messages );

		if ( is_wp_error( $result ) ) {
			return $this->fallback_response( $result->get_error_code() );
		}

		$reply = wp_strip_all_tags( (string) $result['reply'] );
		$reply = self::sanitize_page_links( $reply );
		$reply = trim( $reply );

		if ( '' === $reply ) {
			return $this->fallback_response( 'empty_reply' );
		}

		$response = rest_ensure_response(
			array(
				'reply'    => $reply,
				'fallback' => false,
				'links'    => (object) self::contact_links(),
			)
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Keep the last 10 turns, sanitize roles and cap message sizes.
	 *
	 * @param mixed $raw Submitted messages.
	 * @return array|WP_Error
	 */
	public function prepare_messages( $raw ) {
		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'id_ai_invalid_messages', 'messages must be an array.', array( 'status' => 400 ) );
		}

		$clean = array();
		foreach ( array_slice( $raw, -self::MAX_MESSAGES ) as $message ) {
			if ( ! is_array( $message ) || ! isset( $message['content'] ) || ! is_scalar( $message['content'] ) ) {
				continue;
			}

			$role = isset( $message['role'] ) && 'assistant' === $message['role'] ? 'assistant' : 'user';
			$text = trim( sanitize_textarea_field( wp_unslash( (string) $message['content'] ) ) );
			if ( '' === $text ) {
				continue;
			}

			$limit = 'assistant' === $role ? self::MAX_MODEL_CHARS : self::MAX_USER_CHARS;
			if ( function_exists( 'mb_substr' ) ) {
				$text = mb_substr( $text, 0, $limit );
			} else {
				$text = substr( $text, 0, $limit );
			}

			$clean[] = array(
				'role'    => $role,
				'content' => $text,
			);
		}

		if ( empty( $clean ) || 'user' !== $clean[ count( $clean ) - 1 ]['role'] ) {
			return new WP_Error( 'id_ai_no_message', 'Send a user message to start the conversation.', array( 'status' => 400 ) );
		}

		return $clean;
	}

	/**
	 * Increment the IP counters. Returns '' when allowed, else the fallback reason.
	 *
	 * @param string $ip Client IP.
	 * @return string
	 */
	public static function rate_limit( $ip ) {
		$suffix = md5( 'id_ai|' . $ip . '|' . wp_salt( 'nonce' ) );
		$minute = 'id_ai_rl_m_' . $suffix;
		$hour   = 'id_ai_rl_h_' . $suffix;

		$per_minute = (int) get_transient( $minute );
		$per_hour   = (int) get_transient( $hour );

		if ( $per_minute >= self::RATE_PER_MINUTE || $per_hour >= self::RATE_PER_HOUR ) {
			return 'rate_limited';
		}

		set_transient( $minute, $per_minute + 1, MINUTE_IN_SECONDS );
		set_transient( $hour, $per_hour + 1, HOUR_IN_SECONDS );

		return '';
	}

	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filter the IP used for rate limiting (e.g. behind a trusted proxy).
		 *
		 * @param string $ip Client IP.
		 */
		return (string) apply_filters( 'id_ai_client_ip', $ip );
	}

	/**
	 * Validate [PAGE_LINK] tags against snapshot URLs and the configured CTA.
	 *
	 * @param string $reply AI reply.
	 * @return string
	 */
	public static function sanitize_page_links( $reply ) {
		$reply = (string) $reply;

		$reply = preg_replace_callback(
			'/\[PAGE_LINK:([^\]]*)\]/i',
			function ( $matches ) {
				$inner = $matches[1];

				if ( ! preg_match( '/url\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s|]+))/i', $inner, $url_match ) ) {
					return '';
				}

				$raw = '';
				foreach ( array( 1, 2, 3 ) as $index ) {
					if ( isset( $url_match[ $index ] ) && '' !== trim( $url_match[ $index ] ) ) {
						$raw = trim( $url_match[ $index ] );
						break;
					}
				}

				$url = self::allowed_target( $raw );
				if ( '' === $url ) {
					return '';
				}

				$label = 'Open page';
				if ( preg_match( '/label\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^|]+))/i', $inner, $label_match ) ) {
					foreach ( array( 1, 2, 3 ) as $index ) {
						if ( isset( $label_match[ $index ] ) && '' !== trim( $label_match[ $index ] ) ) {
							$label = trim( $label_match[ $index ] );
							break;
						}
					}
				}

				$label = trim( preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', wp_strip_all_tags( $label ) ) );
				$label = str_replace( array( '"', ']', '[' ), '', $label );
				if ( function_exists( 'mb_substr' ) ) {
					$label = mb_substr( $label, 0, 40 );
				} else {
					$label = substr( $label, 0, 40 );
				}
				if ( '' === $label ) {
					$label = 'Open page';
				}

				return '[PAGE_LINK: url="' . esc_url_raw( $url ) . '" | label="' . $label . '"]';
			},
			$reply
		);

		$reply = preg_replace( '/\[BOOK_BUTTON:[^\]]*\]/i', '', (string) $reply );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( (string) $reply, 0, 2000 );
		}

		return substr( (string) $reply, 0, 2000 );
	}

	/**
	 * Absolute URL when the target is a known snapshot page or the configured CTA.
	 *
	 * @param string $url Raw URL from the tag.
	 * @return string
	 */
	private static function allowed_target( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}

		$settings = ID_AI_Settings::get_settings();
		$cta_path = trim( (string) wp_parse_url( ID_AI_Settings::absolute_url( isset( $settings['submit_task_url'] ) ? $settings['submit_task_url'] : '' ), PHP_URL_PATH ), '/' );
		$url_path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );

		if ( '' !== $cta_path && $cta_path === $url_path ) {
			return ID_AI_Settings::absolute_url( $url );
		}

		if ( ID_AI_Context_Builder::is_known_url( $url ) ) {
			return ID_AI_Settings::absolute_url( $url );
		}

		return '';
	}

	private static function contact_links() {
		$settings = ID_AI_Settings::get_settings();
		$links    = array();

		if ( ! empty( $settings['messenger_url'] ) ) {
			$links['messenger'] = esc_url_raw( $settings['messenger_url'] );
		}
		if ( ! empty( $settings['whatsapp_url'] ) ) {
			$links['whatsapp'] = esc_url_raw( $settings['whatsapp_url'] );
		}
		if ( empty( $links ) && ! empty( $settings['contact_email'] ) ) {
			$links['email'] = esc_url_raw( 'mailto:' . $settings['contact_email'] );
		}

		return $links;
	}

	/**
	 * HTTP 200 payload so the widget can always render something.
	 *
	 * @param string $reason Error code or 'rate_limited'.
	 * @return WP_REST_Response
	 */
	private function fallback_response( $reason ) {
		$links    = self::contact_links();
		$settings = ID_AI_Settings::get_settings();

		if ( 'rate_limited' === $reason ) {
			$message = __( 'You are sending messages a little too quickly. Please wait a moment and try again.', 'tasktweaky-ai-concierge' );
		} else {
			$message = __( "I don't have that detail yet. Send us a message and the team will help you directly.", 'tasktweaky-ai-concierge' );

			$cta_url = ID_AI_Settings::absolute_url( isset( $settings['submit_task_url'] ) ? $settings['submit_task_url'] : '' );
			if ( '' !== $cta_url ) {
				$label    = isset( $settings['submit_task_label'] ) ? trim( (string) $settings['submit_task_label'] ) : '';
				$message .= ' [PAGE_LINK: url="' . esc_url_raw( $cta_url ) . '" | label="' . ( '' !== $label ? $label : __( 'Contact us', 'tasktweaky-ai-concierge' ) ) . '"]';
			}

			if ( isset( $links['email'] ) ) {
				$message .= ' ' . sprintf( __( 'Or email us at %s.', 'tasktweaky-ai-concierge' ), $settings['contact_email'] );
			} elseif ( $links ) {
				$message .= ' ' . __( 'You can also message the team on Messenger or WhatsApp.', 'tasktweaky-ai-concierge' );
			}
		}

		$response = rest_ensure_response(
			array(
				'reply'    => self::sanitize_page_links( $message ),
				'fallback' => true,
				'links'    => (object) $links,
			)
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
