<?php
/**
 * Plugin Name: Concierge Sync
 * Plugin URI:  https://tasktweaky.com
 * Description: AI website concierge for WordPress sites with database access: answers from published content and links visitors to the right page.
 * Version:     1.1.0
 * Author:      TaskTweaky
 * License:     GPL-2.0+
 * Text Domain: concierge-sync
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CSYNC_VERSION', '1.1.0' );
define( 'CSYNC_PLUGIN_FILE', __FILE__ );
define( 'CSYNC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CSYNC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CSYNC_OPTION_SETTINGS', 'csync_settings' );
define( 'CSYNC_TRANSIENT_CATALOG', 'csync_catalog_context' );

/**
 * Default settings used on activation and as a fallback when an option is missing.
 *
 * @return array
 */
function csync_default_settings() {
	return array(
		'api_key'                     => '',
		'model'                       => 'gemini-3.5-flash-lite',
		'brand_name'                  => 'TaskTweaky',
		'business_description'        => __( 'A remote web-development task service: fixed-scope tasks, a fixed price confirmed up front, delivered in 1–3 business days.', 'concierge-sync' ),
		'font_family'                 => 'Inter, Arial, sans-serif',
		'accent_color'                => '#ff5b4a',
		'hover_color'                 => '#172b4d',
		'header_color'                => '#5b3cf5',
		'greeting'                    => '',
		'teaser'                      => '',
		'chips'                       => __( "What does a fix cost?\nHow fast is delivery?\nCan you fix a WooCommerce bug?\nHow do I submit a task?", 'concierge-sync' ),
		'policies'                    => __( "How TaskTweaky works\n- A task is a fixed-scope job: you describe it, we quote a fixed price up front, and the work starts after payment.\n- Fixed tasks start from $39. The exact price depends on the task and is confirmed before work begins.\n- Standard turnaround is 1–3 business days. Larger jobs are split into fixed tasks.\n- Payment is upfront through PayPal or Wise.\n- If the task is not listed, the visitor should use the Submit a Task page so the team can quote it.\n- TaskTweaky works remotely; support runs 24/7.", 'concierge-sync' ),
		'knowledge'                   => '',
		'messenger_url'               => '',
		'whatsapp_url'                => '',
		'contact_email'               => '',
		'submit_task_url'             => '/submit-task',
		'submit_task_label'           => __( 'Submit a Task', 'concierge-sync' ),
		'daily_token_budget'          => 250000,
		'remove_data_on_uninstall'    => 0,
	);
}

/**
 * Seed defaults without overwriting values already saved by the admin.
 *
 * Settings saved by the earlier "TaskTweaky AI Concierge" build are imported
 * once so an existing site keeps its key, copy and contact channels.
 */
function csync_activate() {
	$existing = get_option( CSYNC_OPTION_SETTINGS, array() );
	$existing = is_array( $existing ) ? $existing : array();

	if ( empty( $existing ) ) {
		$legacy = get_option( 'id_ai_settings', array() );
		if ( is_array( $legacy ) && ! empty( $legacy ) ) {
			$existing = $legacy;
		}
	}

	update_option( CSYNC_OPTION_SETTINGS, array_merge( csync_default_settings(), $existing ) );
}
register_activation_hook( __FILE__, 'csync_activate' );

$csync_includes = array(
	'includes/class-csync-settings.php',
	'includes/class-csync-context-builder.php',
	'includes/class-csync-gemini-client.php',
	'includes/class-csync-rest-controller.php',
	'includes/class-csync-frontend.php',
);

foreach ( $csync_includes as $csync_include ) {
	$csync_path = CSYNC_PLUGIN_DIR . $csync_include;
	if ( is_readable( $csync_path ) ) {
		require_once $csync_path;
	}
	unset( $csync_path );
}
unset( $csync_include, $csync_includes );

add_action(
	'plugins_loaded',
	function () {
		if ( class_exists( 'CSYNC_Settings' ) ) {
			new CSYNC_Settings();
		}
		if ( class_exists( 'CSYNC_Context_Builder' ) ) {
			new CSYNC_Context_Builder();
		}
		if ( class_exists( 'CSYNC_REST_Controller' ) ) {
			new CSYNC_REST_Controller();
		}
		if ( class_exists( 'CSYNC_Frontend' ) ) {
			new CSYNC_Frontend();
		}
	}
);
