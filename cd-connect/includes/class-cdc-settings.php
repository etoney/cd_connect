<?php
/**
 * Plugin settings and the domain lock.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_Settings {

	const OPTION = 'cdc_settings';

	/** Redirect URIs that may register as OAuth clients without extra configuration. */
	const DEFAULT_REDIRECTS = array(
		'https://claude.ai/api/mcp/auth_callback',
		'https://claude.com/api/mcp/auth_callback',
	);

	public static function defaults() {
		return array(
			'enabled'          => true,
			'file_scope'       => 'content', // 'content' = wp-content only, 'full' = whole install.
			'allow_wp_cli'     => true,
			'allow_loopback'   => true,      // Allow http://localhost / 127.0.0.1 redirect URIs (Claude Code CLI).
			'extra_redirects'  => array(),
			'allowed_user_ids' => array(),   // Empty = any administrator.
			'wp_cli_path'      => '',
			'locked_host'      => '',
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function update( array $changes ) {
		$all = array_merge( self::all(), $changes );
		update_option( self::OPTION, $all, false );
		return $all;
	}

	public static function activate() {
		if ( '' === self::get( 'locked_host' ) ) {
			self::update( array( 'locked_host' => self::current_host() ) );
		}
	}

	public static function current_host() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * The connector only answers on the domain it was locked to, so a cloned copy
	 * of the database (staging, backup restore elsewhere) can't be driven by old tokens.
	 */
	public static function host_ok() {
		$locked = self::get( 'locked_host' );
		return '' === $locked || $locked === self::current_host();
	}

	/** Whether the connector will accept requests right now, and why not. */
	public static function availability() {
		if ( ! self::get( 'enabled' ) ) {
			return new WP_Error( 'cdc_disabled', 'The connector is switched off in Settings > CD Connect.' );
		}
		if ( ! self::host_ok() ) {
			return new WP_Error( 'cdc_host_mismatch', 'The connector is locked to ' . self::get( 'locked_host' ) . ' but this site now answers as ' . self::current_host() . '. An administrator must re-lock it in Settings > CD Connect.' );
		}
		return true;
	}

	/** May this user authorize and use the connector? */
	public static function user_allowed( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! user_can( $user_id, 'manage_options' ) ) {
			return false;
		}
		$allowed = array_map( 'intval', (array) self::get( 'allowed_user_ids' ) );
		return empty( $allowed ) || in_array( $user_id, $allowed, true );
	}

	public static function redirect_allowed( $uri ) {
		$uri = (string) $uri;
		$allowed = array_merge( self::DEFAULT_REDIRECTS, (array) self::get( 'extra_redirects' ) );
		if ( in_array( $uri, $allowed, true ) ) {
			return true;
		}
		if ( self::get( 'allow_loopback' ) ) {
			$parts = wp_parse_url( $uri );
			if ( is_array( $parts ) && isset( $parts['scheme'], $parts['host'] ) && 'http' === $parts['scheme']
				&& in_array( $parts['host'], array( 'localhost', '127.0.0.1', '[::1]' ), true ) && empty( $parts['user'] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function mcp_url() {
		return rest_url( CDC_NS . '/mcp' );
	}
}
