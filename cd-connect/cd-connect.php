<?php
/**
 * Plugin Name:       CD Connect
 * Description:       Private MCP connector that lets Claude manage this site (theme files, REST API, WP-CLI, media, draft themes) through a secured OAuth endpoint. Built for castledangermusic.com.
 * Version:           0.1.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Castle Danger
 * License:           GPL-2.0-or-later
 * Text Domain:       cd-connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CDC_VERSION', '0.1.1' );
define( 'CDC_FILE', __FILE__ );
define( 'CDC_DIR', __DIR__ );
define( 'CDC_NS', 'cd-connect/v1' );

require_once CDC_DIR . '/includes/class-cdc-settings.php';
require_once CDC_DIR . '/includes/class-cdc-store.php';
require_once CDC_DIR . '/includes/class-cdc-auth.php';
require_once CDC_DIR . '/includes/class-cdc-oauth.php';
require_once CDC_DIR . '/includes/class-cdc-files.php';
require_once CDC_DIR . '/includes/class-cdc-themes.php';
require_once CDC_DIR . '/includes/class-cdc-tools.php';
require_once CDC_DIR . '/includes/class-cdc-mcp.php';
require_once CDC_DIR . '/includes/class-cdc-admin.php';

CDC_Auth::init();
CDC_OAuth::init();
CDC_MCP::init();
CDC_Themes::init();
CDC_Admin::init();

register_activation_hook( __FILE__, array( 'CDC_Settings', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CDC_Settings', 'remove_htaccess_block' ) );
add_action( 'admin_init', array( 'CDC_Settings', 'maybe_upgrade' ) );
