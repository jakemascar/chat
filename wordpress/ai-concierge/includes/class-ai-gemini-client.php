<?php
/**
 * Gemini generateContent client.
 *
 * @package TaskTweaky_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends the concierge conversation to the Gemini API.
 */
class ID_AI_Gemini_Client {

	const ENDPOINT      = 'https://generativelanguage.googleapis.com/v1beta/models/';
	const TEMPERATURE   = 0.3;
	const MAX_TOKENS    = 500;
	const REQUEST_TIMEOUT = 15;

	/**
	 * Run one conversation turn.
	 *
	 * @param array $messages Sanitized history: [ ['role' => 'user', 'content' => '...'], ... ].
	 * @return array|WP_Error ['reply' => string] on success.
	 */
	public static function generate( $messages ) {
		$key   = ID_AI_Settings::get_api_key();
		$model = self::get_model();

		if ( '' === $key ) {
			return new WP_Error( 'id_ai_missing_key', 'Gemini API key is not configured.' );
		}

		$catalog = ID_AI_Context_Builder::get_catalog_text();
		if ( '' === $catalog ) {
			return new WP_Error( 'id_ai_empty_catalog', 'Site snapshot is empty.' );
		}

		$payload = array(
			'systemInstruction' => array(
				'parts' => array(
					array( 'text' => self::build_system_instruction( $catalog ) ),
				),
			),
			'contents'          => self::build_contents( $messages ),
			'generationConfig'  => array(
				'temperature'     => self::TEMPERATURE,
				'maxOutputTokens' => self::MAX_TOKENS,
			),
		);

		$response = wp_remote_post(
			self::ENDPOINT . rawurlencode( $model ) . ':generateContent',
			array(
				'timeout' => self::REQUEST_TIMEOUT,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'x-goog-api-key' => $key,
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::http_error_to_wp_error( $response );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status ) {
			return new WP_Error( 'id_ai_http_' . $status, 'Gemini returned HTTP ' . $status . '.' );
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'id_ai_bad_json', 'Gemini returned an unreadable response.' );
		}

		if ( ! empty( $data['promptFeedback']['blockReason'] ) ) {
			return new WP_Error( 'id_ai_blocked', 'Prompt blocked by Gemini safety settings.' );
		}

		$reply = self::extract_text( $data );
		if ( '' === $reply ) {
			return new WP_Error( 'id_ai_empty_reply', 'Gemini returned no text.' );
		}

		return array( 'reply' => $reply );
	}

	/**
	 * Model ID sanitized to the characters Gemini accepts.
	 *
	 * @return string
	 */
	private static function get_model() {
		$settings = ID_AI_Settings::get_settings();
		$model    = isset( $settings['model'] ) ? (string) $settings['model'] : '';
		$model    = preg_replace( '/[^A-Za-z0-9._-]/', '', $model );

		return '' !== $model ? $model : 'gemini-3.5-flash-lite';
	}

	/**
	 * Merge consecutive roles because Gemini expects alternating turns.
	 *
	 * @param array $messages Sanitized history.
	 * @return array
	 */
	private static function build_contents( $messages ) {
		$contents = array();

		foreach ( (array) $messages as $message ) {
			if ( ! is_array( $message ) || empty( $message['content'] ) ) {
				continue;
			}

			$role = ( 'assistant' === $message['role'] || 'model' === $message['role'] ) ? 'model' : 'user';
			$text = (string) $message['content'];
			$last = count( $contents ) - 1;

			if ( $last >= 0 && $contents[ $last ]['role'] === $role ) {
				$contents[ $last ]['parts'][0]['text'] .= "\n\n" . $text;
			} else {
				$contents[] = array(
					'role'  => $role,
					'parts' => array( array( 'text' => $text ) ),
				);
			}
		}

		while ( ! empty( $contents ) && 'user' !== $contents[0]['role'] ) {
			array_shift( $contents );
		}

		return $contents;
	}

	private static function build_system_instruction( $catalog ) {
		$settings = ID_AI_Settings::get_settings();
		$cta_url  = ID_AI_Settings::absolute_url( isset( $settings['submit_task_url'] ) ? $settings['submit_task_url'] : '' );
		$cta_label = isset( $settings['submit_task_label'] ) ? (string) $settings['submit_task_label'] : 'Submit a Task';

		$rules = array(
			'You are the 24/7 AI assistant for TaskTweaky (tasktweaky.com), a remote web-development task service. Visitors describe a task, receive a fixed up-front price, and the finished job is delivered in 1-3 business days.',
			'Answer ONLY with facts from the SITE SNAPSHOT and COMPANY POLICIES below. Never invent services, prices, turnaround times, guarantees, discounts, or team members.',
			'Known basics: fixed-scope tasks start from $39; the exact price is confirmed before work starts; payment is upfront via PayPal or Wise; standard delivery is 1-3 business days; support is available 24/7.',
			'Supported platforms include Shopify, WordPress, WooCommerce, Wix, Webflow, Laravel and Vue.js - mention them only when the snapshot or policies list them.',
			'Be a helpful service-desk assistant: identify what the visitor needs, point to the most relevant page, and offer to start a task.',
			'For account-specific or order-specific questions (status of my task, billing, already-paid work), do not guess: direct the visitor to their "My Tasks" page or the contact page.',
			'Never claim work is finished, in progress, or scheduled. Never promise a delivery date beyond the stated 1-3 business day standard.',
			'Answer in the visitor\'s language but always keep prices in USD.',
			'Keep replies concise and mobile-friendly: under 120 words, short paragraphs or a few bullets.',
			'Write plain text only: no markdown, no asterisks, no headings, no HTML.',
			'When you point the visitor to a specific page, append exactly one action tag on its own line at the very end:',
			'[PAGE_LINK: url="/quick-services/" | label="See Quick Services"]',
			'The url MUST be a page URL that appears in the SITE SNAPSHOT below (site-relative or full). The label is 1-4 words. Use at most one action tag per reply. Never invent a URL.',
			'When the visitor is ready to start a new task, use this preferred action:',
			'[PAGE_LINK: url="' . $cta_url . '" | label="' . $cta_label . '"]',
			'',
			'SITE SNAPSHOT AND POLICIES:',
		);

		return implode( "\n", $rules ) . "\n" . $catalog;
	}

	private static function extract_text( $data ) {
		if ( empty( $data['candidates'][0]['content']['parts'] ) || ! is_array( $data['candidates'][0]['content']['parts'] ) ) {
			return '';
		}

		$chunks = array();
		foreach ( $data['candidates'][0]['content']['parts'] as $part ) {
			if ( isset( $part['text'] ) && is_string( $part['text'] ) ) {
				$chunks[] = trim( $part['text'] );
			}
		}

		return trim( implode( "\n", array_filter( $chunks ) ) );
	}

	private static function http_error_to_wp_error( $response ) {
		$code    = $response->get_error_code();
		$message = (string) $response->get_error_message();

		if ( 'http_request_timeout' === $code || false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'curl error 28' ) ) {
			return new WP_Error( 'id_ai_timeout', 'Gemini request timed out.' );
		}

		return new WP_Error( 'id_ai_request_failed', 'Gemini request failed: ' . $code );
	}
}
