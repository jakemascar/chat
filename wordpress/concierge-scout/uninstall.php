<?php
/**
 * Remove Concierge Scout data on uninstall.
 *
 * Only runs when "Delete settings, snapshot and crawl state" was enabled in
 * the plugin settings, so deleting the plugin by accident keeps the catalog.
 *
 * @package Concierge_Scout
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$cns_settings = get_option( 'cns_settings', array() );
$cns_settings = is_array( $cns_settings ) ? $cns_settings : array();

if ( empty( $cns_settings['remove_data_on_uninstall'] ) ) {
	return;
}

$cns_options = array(
	'cns_settings',
	'cns_catalog_snapshot',
	'cns_catalog_items',
	'cns_crawl_queue',
	'cns_crawl_state',
	'cns_token_usage',
	'cns_lock_crawl',
	'cns_lock_batch',
);

foreach ( $cns_options as $cns_option ) {
	delete_option( $cns_option );
}

foreach ( array( 'cns_alert_sent', 'cns_gemini_breaker', 'cns_models_available', 'cns_crawl_lock', 'cns_batch_lock' ) as $cns_transient ) {
	delete_transient( $cns_transient );
}

foreach ( array( 'cns_crawl_full', 'cns_crawl_batch', 'cns_crawl_refresh', 'cns_crawl_watchdog' ) as $cns_hook ) {
	wp_clear_scheduled_hook( $cns_hook );
}
