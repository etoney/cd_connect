<?php
/**
 * Bearer-token authentication for the MCP endpoint.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_Auth {

	/** @var array|null The grant behind the current request's token. */
	private static $grant = null;

	public static function init() {
		// Runs after core cookie/app-password checks so a valid connector token wins on our route only.
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 30 );
	}

	/** Read the Authorization header, including the places Apache/CGI setups hide it. */
	public static function authorization_header() {
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				return trim( wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			}
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( $name ) ) {
					return trim( $value );
				}
			}
		}
		return '';
	}

	public static function bearer_token() {
		$header = self::authorization_header();
		if ( preg_match( '/^Bearer\s+(cdc_[a-f0-9]{64})$/i', $header, $m ) ) {
			return $m[1];
		}
		return '';
	}

	private static function is_mcp_request() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore
		$route = '/' . CDC_NS . '/mcp';
		return false !== strpos( $uri, $route ) || false !== strpos( rawurldecode( $uri ), $route );
	}

	public static function determine_current_user( $user_id ) {
		if ( ! self::is_mcp_request() ) {
			return $user_id;
		}
		$grant = self::validate();
		return $grant ? $grant['user_id'] : $user_id;
	}

	/**
	 * Validate the bearer token on this request.
	 *
	 * @return array|null The grant, or null when the request is not authorized.
	 */
	public static function validate() {
		if ( null !== self::$grant ) {
			return self::$grant ?: null;
		}
		self::$grant = false;
		if ( true !== CDC_Settings::availability() ) {
			return null;
		}
		$token = self::bearer_token();
		if ( '' === $token ) {
			return null;
		}
		$grant = CDC_Store::find_token( $token, array( 'access', 'personal' ) );
		if ( ! $grant || ! CDC_Settings::user_allowed( $grant['user_id'] ) ) {
			return null;
		}
		CDC_Store::touch_grant( $grant['id'] );
		self::$grant = $grant;
		return $grant;
	}

	public static function grant() {
		return self::$grant ?: null;
	}
}
