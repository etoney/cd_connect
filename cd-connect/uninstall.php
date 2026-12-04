<?php
/**
 * Remove CD Connect's options, tokens and log when the plugin is deleted.
 * File backups in wp-content/cdc-backups are left in place on purpose.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
foreach ( array( 'cdc_settings', 'cdc_clients', 'cdc_grants', 'cdc_tokens', 'cdc_activity', 'cdc_backups', 'cdc_theme_backups', 'cdc_preview_key' ) as $option ) {
	delete_option( $option );
}
