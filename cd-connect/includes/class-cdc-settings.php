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
		self::fix_htaccess();
		update_option( 'cdc_version', CDC_VERSION, false );
	}

	/** Runs once after the plugin is updated in place (activation hooks don't fire then). */
	public static function maybe_upgrade() {
		if ( get_option( 'cdc_version' ) !== CDC_VERSION ) {
			self::activate();
		}
	}

	const HTACCESS_MARKER = 'CD Connect';

	/**
	 * Many Apache + PHP-FPM/CGI hosts drop the Authorization header before PHP sees it,
	 * so Claude's token never arrives. Put a small block at the top of .htaccess that
	 * passes it through. Safe on hosts that don't need it; only touches Apache configs.
	 *
	 * @return true|WP_Error
	 */
	public static function fix_htaccess() {
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( (string) $_SERVER['SERVER_SOFTWARE'] ) : ''; // phpcs:ignore
		$file   = trailingslashit( ABSPATH ) . '.htaccess';
		if ( '' !== $server && false === strpos( $server, 'apache' ) && false === strpos( $server, 'litespeed' ) && ! file_exists( $file ) ) {
			return new WP_Error( 'not_apache', 'This server does not use .htaccess; ask the host to pass the Authorization header to PHP.' );
		}
		$current = file_exists( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore
		if ( false !== strpos( $current, '# BEGIN ' . self::HTACCESS_MARKER ) ) {
			return true;
		}
		if ( file_exists( $file ) ? ! is_writable( $file ) : ! is_writable( ABSPATH ) ) { // phpcs:ignore
			return new WP_Error( 'not_writable', '.htaccess is not writable. Add the lines from the CD Connect README by hand.' );
		}
		if ( '' !== $current ) {
			@copy( $file, $file . '.cdc-backup' ); // phpcs:ignore
		}
		$block = "# BEGIN " . self::HTACCESS_MARKER . "\n"
			. "# Pass the Authorization header to PHP so Claude's sign-in token reaches WordPress.\n"
			. "<IfModule mod_setenvif.c>\n"
			. "SetEnvIf Authorization \"(.+)\" HTTP_AUTHORIZATION=$1\n"
			. "</IfModule>\n"
			. "<IfModule mod_rewrite.c>\n"
			. "RewriteEngine On\n"
			. "RewriteCond %{HTTP:Authorization} .\n"
			. "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"
			. "</IfModule>\n"
			. "# END " . self::HTACCESS_MARKER . "\n\n";
		if ( false === file_put_contents( $file, $block . $current, LOCK_EX ) ) { // phpcs:ignore
			return new WP_Error( 'write_failed', 'Could not write .htaccess.' );
		}
		return true;
	}

	public static function remove_htaccess_block() {
		$file = trailingslashit( ABSPATH ) . '.htaccess';
		if ( ! file_exists( $file ) || ! is_writable( $file ) ) { // phpcs:ignore
			return;
		}
		$current = (string) file_get_contents( $file ); // phpcs:ignore
		$cleaned = preg_replace( '/# BEGIN ' . preg_quote( self::HTACCESS_MARKER, '/' ) . '.*?# END ' . preg_quote( self::HTACCESS_MARKER, '/' ) . "\n*/s", '', $current );
		if ( $cleaned !== $current ) {
			file_put_contents( $file, $cleaned, LOCK_EX ); // phpcs:ignore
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
