<?php
/**
 * Plugin Name: TaskTweaky AI Concierge
 * Plugin URI:  https://tasktweaky.com
 * Description: AI website concierge chat widget that answers from your published pages and links visitors straight to the right page or task form.
 * Version:     1.0.2
 * Author:      TaskTweaky
 * License:     GPL-2.0+
 * Text Domain: tasktweaky-ai-concierge
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ID_AI_VERSION', '1.0.2' );
define( 'ID_AI_PLUGIN_FILE', __FILE__ );
define( 'ID_AI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ID_AI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ID_AI_OPTION_SETTINGS', 'id_ai_settings' );
define( 'ID_AI_TRANSIENT_CATALOG', 'id_ai_catalog_context' );

/**
 * Default settings used on activation and as a fallback when an option is missing.
 *
 * @return array
 */
function id_ai_default_settings() {
	return array(
		'api_key'                     => '',
		'model'                       => 'gemini-3.5-flash-lite',
		'policies'                    => __( "How TaskTweaky works\n- A task is a fixed-scope job: you describe it, we quote a fixed price up front, and the work starts after payment.\n- Fixed tasks start from $39. The exact price depends on the task and is confirmed before work begins.\n- Standard turnaround is 1–3 business days. Larger jobs are split into fixed tasks.\n- Payment is upfront through PayPal or Wise.\n- If the task is not listed, the visitor should use the Submit a Task page so the team can quote it.\n- TaskTweaky works remotely; support runs 24/7.", 'tasktweaky-ai-concierge' ),
		'messenger_url'               => '',
		'whatsapp_url'                => '',
		'contact_email'               => '',
		'submit_task_url'             => '/submit-task',
		'submit_task_label'           => __( 'Submit a Task', 'tasktweaky-ai-concierge' ),
		'excluded_product_ids'        => '',
	);
}

/**
 * Seed defaults without overwriting values already saved by the admin.
 */
function id_ai_activate() {
	$existing = get_option( ID_AI_OPTION_SETTINGS, array() );
	$existing = is_array( $existing ) ? $existing : array();
	update_option( ID_AI_OPTION_SETTINGS, array_merge( id_ai_default_settings(), $existing ) );
}
register_activation_hook( __FILE__, 'id_ai_activate' );

$id_ai_includes = array(
	'includes/class-ai-settings.php',
	'includes/class-ai-context-builder.php',
	'includes/class-ai-gemini-client.php',
	'includes/class-ai-rest-controller.php',
	'includes/class-ai-frontend.php',
);

foreach ( $id_ai_includes as $id_ai_include ) {
	$id_ai_path = ID_AI_PLUGIN_DIR . $id_ai_include;
	if ( is_readable( $id_ai_path ) ) {
		require_once $id_ai_path;
	}
	unset( $id_ai_path );
}
unset( $id_ai_include, $id_ai_includes );

add_action(
	'plugins_loaded',
	function () {
		if ( class_exists( 'ID_AI_Settings' ) ) {
			new ID_AI_Settings();
		}
		if ( class_exists( 'ID_AI_Context_Builder' ) ) {
			new ID_AI_Context_Builder();
		}
		if ( class_exists( 'ID_AI_REST_Controller' ) ) {
			new ID_AI_REST_Controller();
		}
		if ( class_exists( 'ID_AI_Frontend' ) ) {
			new ID_AI_Frontend();
		}
	}
);
