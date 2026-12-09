<?php
/**
 * Plugin Name: Concierge Scout
 * Plugin URI:  https://tasktweaky.com
 * Description: AI assistant that crawls the site's public sitemap and pages and answers visitor questions. Site-specific look and copy live in the Site Profile.
 * Version:     1.2.2
 * Author:      TaskTweaky
 * License:     GPL-2.0+
 * Text Domain: concierge-scout
 * Requires at least: 6.4
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CNS_VERSION', '1.2.2' );
define( 'CNS_PLUGIN_FILE', __FILE__ );
define( 'CNS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CNS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CNS_OPTION_SETTINGS', 'cns_settings' );
define( 'CNS_OPTION_SNAPSHOT', 'cns_catalog_snapshot' );
define( 'CNS_OPTION_ITEMS', 'cns_catalog_items' );
define( 'CNS_OPTION_QUEUE', 'cns_crawl_queue' );
define( 'CNS_OPTION_STATE', 'cns_crawl_state' );

/**
 * Default Site Profile and crawler settings.
 *
 * @return array
 */
function cns_default_settings() {
	return array(
		'api_key'             => '',
		'model'               => 'gemini-3.5-flash-lite',
		'brand_name'          => 'TaskTweaky',
		'font_family'         => 'Inter, Arial, sans-serif',
		'accent_color'        => '#ff5b4a',
		'hover_color'         => '#172b4d',
		'header_color'        => '#5b3cf5',
		'greeting'            => '',
		'teaser'              => '',
		'chips'               => __( "What does a fix cost?\nHow fast is delivery?\nCan you fix a WooCommerce bug?\nHow do I submit a task?", 'concierge-scout' ),
		'cta_label'           => 'Submit a Task',
		'cta_url'             => '/submit-task',
		'policies'            => __( "How it works\n- Fixed-scope web-development tasks start from \$39. The exact fixed price is confirmed before work starts.\n- Payment is made upfront via PayPal or Wise.\n- Standard delivery is 1-3 business days after the brief and payment are confirmed.\n- Work is done remotely and everything is handled online.\n\nScope\n- Supported platforms include Shopify, WordPress, WooCommerce, Wix, Webflow, Laravel and Vue.js.\n- For work outside the listed services, ask the visitor to submit a task so the team can quote it.\n\nSupport\n- Support is available 24/7; replies are usually within a few hours.\n- Account-specific questions (status of my task, billing) belong to the My Tasks page or the team.", 'concierge-scout' ),
		'knowledge'           => '',
		'messenger_url'       => '',
		'whatsapp_url'        => '',
		'contact_email'       => '',
		'robots_consent'      => 0,
		'max_pages'           => 200,
		'batch_size'          => 30,
		'extra_excluded_urls' => '',
		'daily_token_budget'  => 250000,
		'remove_data_on_uninstall' => 0,
	);
}

/**
 * Seed defaults without overwriting saved values, then schedule the crawler.
 */
function cns_activate() {
	$existing = get_option( CNS_OPTION_SETTINGS, array() );
	$existing = is_array( $existing ) ? $existing : array();
	update_option( CNS_OPTION_SETTINGS, array_merge( cns_default_settings(), $existing ) );

	if ( class_exists( 'CNS_Crawler' ) ) {
		CNS_Crawler::schedule_events();
	}
}
register_activation_hook( __FILE__, 'cns_activate' );

/**
 * Remove scheduled jobs so no orphaned cron events remain.
 */
function cns_deactivate() {
	if ( class_exists( 'CNS_Crawler' ) ) {
		CNS_Crawler::clear_events();
	}
}
register_deactivation_hook( __FILE__, 'cns_deactivate' );

$cns_includes = array(
	'includes/class-cns-settings.php',
	'includes/class-cns-catalog.php',
	'includes/class-cns-fetcher.php',
	'includes/class-cns-parser.php',
	'includes/class-cns-sitemap.php',
	'includes/class-cns-snapshot.php',
	'includes/class-cns-crawler.php',
	'includes/class-cns-gemini-client.php',
	'includes/class-cns-rest-controller.php',
	'includes/class-cns-frontend.php',
);

foreach ( $cns_includes as $cns_include ) {
	$cns_path = CNS_PLUGIN_DIR . $cns_include;
	if ( is_readable( $cns_path ) ) {
		require_once $cns_path;
	}
	unset( $cns_path );
}
unset( $cns_include, $cns_includes );

// Register custom intervals at include time so activation can schedule them.
if ( class_exists( 'CNS_Crawler' ) ) {
	add_filter( 'cron_schedules', array( 'CNS_Crawler', 'schedules' ) );
}

add_action(
	'plugins_loaded',
	function () {
		if ( class_exists( 'CNS_Settings' ) ) {
			new CNS_Settings();
		}
		if ( class_exists( 'CNS_Crawler' ) ) {
			new CNS_Crawler();
		}
		if ( class_exists( 'CNS_REST_Controller' ) ) {
			new CNS_REST_Controller();
		}
		if ( class_exists( 'CNS_Frontend' ) ) {
			new CNS_Frontend();
		}
	}
);
