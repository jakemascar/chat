<?php
/**
 * Front-end assets for the concierge widget.
 *
 * @package TaskTweaky_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the widget on guest-facing pages.
 */
class ID_AI_Frontend {

	const HANDLE = 'id-ai-concierge';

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

		wp_enqueue_style(
			self::HANDLE,
			ID_AI_PLUGIN_URL . 'assets/css/concierge-widget.css',
			array(),
			ID_AI_VERSION
		);

		wp_enqueue_script(
			self::HANDLE,
			ID_AI_PLUGIN_URL . 'assets/js/concierge-widget.js',
			array(),
			ID_AI_VERSION,
			true
		);

		wp_localize_script(
			self::HANDLE,
			'TTC_WIDGET',
			array(
				'endpoint'    => esc_url_raw( rest_url( 'tasktweaky-ai/v1/chat' ) ),
				'brandMark'   => 'T',
				'storageKey'  => 'tt_ai_chat_history_v1',
				'openKey'     => 'tt_ai_widget_open',
				'posKey'      => 'tt_ai_widget_pos',
				'launcherKey' => 'tt_ai_launcher_pos',
				'nudgeKey'    => 'tt_ai_nudge_count',
				'teaserKey'   => 'tt_ai_teaser_seen',
				'nudge'       => array(
					'delay'    => 4000,
					'interval' => 12000,
					'max'      => 3,
				),
				'maxHistory'  => 10,
				'maxChars'    => 500,
				'greeting'    => __( 'Hi! I’m the TaskTweaky assistant. Ask me about a task, fixed pricing or turnaround times.', 'tasktweaky-ai-concierge' ),
				'chips'       => array(
					__( 'What does a fix cost?', 'tasktweaky-ai-concierge' ),
					__( 'How fast is delivery?', 'tasktweaky-ai-concierge' ),
					__( 'Can you fix a WooCommerce bug?', 'tasktweaky-ai-concierge' ),
					__( 'How do I submit a task?', 'tasktweaky-ai-concierge' ),
				),
				'strings'     => array(
					'title'       => __( 'TaskTweaky Assistant', 'tasktweaky-ai-concierge' ),
					'status'      => __( 'Online 24/7 · replies in seconds', 'tasktweaky-ai-concierge' ),
					'concierge'   => __( 'TaskTweaky', 'tasktweaky-ai-concierge' ),
					'starters'    => __( 'Quick questions', 'tasktweaky-ai-concierge' ),
					'open'        => __( 'Chat with TaskTweaky', 'tasktweaky-ai-concierge' ),
					'close'       => __( 'Close chat', 'tasktweaky-ai-concierge' ),
					'placeholder' => __( 'Ask about a task, price or turnaround…', 'tasktweaky-ai-concierge' ),
					'send'        => __( 'Send', 'tasktweaky-ai-concierge' ),
					'typing'      => __( 'Assistant is typing…', 'tasktweaky-ai-concierge' ),
					'error'       => __( 'Sorry, I could not connect just now. Please try again.', 'tasktweaky-ai-concierge' ),
					'disclaimer'  => __( 'Fixed tasks from $39 · AI can make mistakes — confirm with the team.', 'tasktweaky-ai-concierge' ),
					'messenger'   => __( 'Message us on Messenger', 'tasktweaky-ai-concierge' ),
					'whatsapp'    => __( 'Message us on WhatsApp', 'tasktweaky-ai-concierge' ),
					'email'       => __( 'Email us', 'tasktweaky-ai-concierge' ),
					'drag'        => __( 'Drag to move. Double-click to reset.', 'tasktweaky-ai-concierge' ),
					'online'      => __( 'Online now · AI assistant', 'tasktweaky-ai-concierge' ),
					'teaser'      => __( 'Need a fix? Ask me about tasks, prices and turnaround.', 'tasktweaky-ai-concierge' ),
					'teaserClose' => __( 'Dismiss message', 'tasktweaky-ai-concierge' ),
				),
			)
		);
	}
}
