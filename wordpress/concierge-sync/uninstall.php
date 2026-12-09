<?php
/**
 * Remove Concierge Sync data on uninstall.
 *
 * Only runs when "Delete settings, snapshot cache and usage data" was enabled
 * in the plugin settings, so deleting the plugin by accident keeps the setup.
 * Data left by the earlier "TaskTweaky AI Concierge" build is removed too.
 *
 * @package Concierge_Sync
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$csync_settings = get_option( 'csync_settings', array() );
$csync_settings = is_array( $csync_settings ) ? $csync_settings : array();

if ( empty( $csync_settings ) ) {
	$csync_legacy = get_option( 'id_ai_settings', array() );
	if ( is_array( $csync_legacy ) ) {
		$csync_settings = $csync_legacy;
	}
}

if ( empty( $csync_settings['remove_data_on_uninstall'] ) ) {
	return;
}

foreach ( array( 'csync_settings', 'csync_token_usage', 'id_ai_settings', 'id_ai_token_usage' ) as $csync_option ) {
	delete_option( $csync_option );
}

foreach ( array( 'csync_catalog_context', 'csync_gemini_breaker', 'csync_models_available', 'id_ai_catalog_context', 'id_ai_gemini_breaker', 'id_ai_models_available' ) as $csync_transient ) {
	delete_transient( $csync_transient );
}
