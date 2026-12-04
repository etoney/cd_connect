<?php
/**
 * A small OAuth 2.1 authorization server (authorization code + PKCE, dynamic client
 * registration, refresh-token rotation) so Claude can connect with a one-click
 * sign-in. Only a logged-in administrator of this site can approve a connection.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_OAuth {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'init', array( __CLASS__, 'well_known' ), 1 );
		add_action( 'admin_post_nopriv_cdc_authorize', array( __CLASS__, 'require_login' ) );
		add_action( 'admin_post_cdc_authorize', array( __CLASS__, 'authorize_screen' ) );
		add_action( 'admin_post_cdc_authorize_decision', array( __CLASS__, 'authorize_decision' ) );
	}

	/* ----- Discovery ---------------------------------------------------- */

	public static function issuer() {
		return untrailingslashit( rest_url( CDC_NS ) );
	}

	public static function authorization_endpoint() {
		return admin_url( 'admin-post.php?action=cdc_authorize' );
	}

	public static function server_metadata() {
		return array(
			'issuer'                                => self::issuer(),
			'authorization_endpoint'                => self::authorization_endpoint(),
			'token_endpoint'                        => rest_url( CDC_NS . '/oauth/token' ),
			'registration_endpoint'                 => rest_url( CDC_NS . '/oauth/register' ),
			'revocation_endpoint'                   => rest_url( CDC_NS . '/oauth/revoke' ),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none', 'client_secret_post' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none', 'client_secret_post' ),
			'scopes_supported'                      => array( 'wordpress' ),
			'service_documentation'                 => admin_url( 'options-general.php?page=cd-connect' ),
		);
	}

	public static function resource_metadata() {
		return array(
			'resource'                 => CDC_Settings::mcp_url(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => array( 'wordpress' ),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => get_bloginfo( 'name' ) . ' (CD Connect)',
		);
	}

	public static function resource_metadata_url() {
		return rest_url( CDC_NS . '/oauth-protected-resource' );
	}

	/**
	 * Answer the root /.well-known/ discovery URLs. Hosts that route unknown paths to
	 * WordPress (the normal pretty-permalink setup) reach this; the REST copies below
	 * cover the rest.
	 */
	public static function well_known() {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ); // phpcs:ignore
		$base = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( '' !== $base && 0 === strpos( $path, $base . '/.well-known/' ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		if ( 0 !== strpos( $path, '/.well-known/' ) ) {
			return;
		}
		$issuer_path = (string) wp_parse_url( self::issuer(), PHP_URL_PATH );
		$mcp_path    = (string) wp_parse_url( CDC_Settings::mcp_url(), PHP_URL_PATH );
		$data        = null;
		if ( in_array( $path, array( '/.well-known/oauth-authorization-server', '/.well-known/oauth-authorization-server' . $issuer_path, '/.well-known/openid-configuration' . $issuer_path ), true ) ) {
			$data = self::server_metadata();
		} elseif ( in_array( $path, array( '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource' . $mcp_path ), true ) ) {
			$data = self::resource_metadata();
		}
		if ( null === $data ) {
			return;
		}
		if ( true !== CDC_Settings::availability() ) {
			status_header( 404 );
			exit;
		}
		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Cache-Control: public, max-age=300' );
		echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		exit;
	}

	/* ----- REST routes -------------------------------------------------- */

	public static function routes() {
		$public = '__return_true';
		register_rest_route( CDC_NS, '/oauth-protected-resource', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_resource_metadata' ), 'permission_callback' => $public ) );
		foreach ( array( '/.well-known/openid-configuration', '/.well-known/oauth-authorization-server', '/oauth/metadata' ) as $route ) {
			register_rest_route( CDC_NS, $route, array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_server_metadata' ), 'permission_callback' => $public ) );
		}
		register_rest_route( CDC_NS, '/oauth/register', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'register' ), 'permission_callback' => $public ) );
		register_rest_route( CDC_NS, '/oauth/token', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'token' ), 'permission_callback' => $public ) );
		register_rest_route( CDC_NS, '/oauth/revoke', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'revoke' ), 'permission_callback' => $public ) );
		register_rest_route( CDC_NS, '/auth-check', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'auth_check' ), 'permission_callback' => $public ) );
	}

	private static function json( $data, $status = 200 ) {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Access-Control-Allow-Origin', '*' );
		return $response;
	}

	private static function oauth_error( $code, $description, $status = 400 ) {
		return self::json( array( 'error' => $code, 'error_description' => $description ), $status );
	}

	private static function unavailable() {
		$ok = CDC_Settings::availability();
		return true === $ok ? null : self::oauth_error( 'temporarily_unavailable', $ok->get_error_message(), 503 );
	}

	public static function rest_server_metadata() {
		return self::unavailable() ?: self::json( self::server_metadata() );
	}

	public static function rest_resource_metadata() {
		return self::unavailable() ?: self::json( self::resource_metadata() );
	}

	/** Diagnostic used by the settings page: did the Authorization header reach PHP? */
	public static function auth_check() {
		$header = CDC_Auth::authorization_header();
		return self::json( array( 'received' => 0 === strpos( $header, 'Bearer cdc-selftest' ) ) );
	}

	/** RFC 7591 dynamic client registration, limited to allowed redirect URIs. */
	public static function register( WP_REST_Request $request ) {
		if ( $error = self::unavailable() ) { // phpcs:ignore
			return $error;
		}
		$body      = $request->get_json_params();
		$body      = is_array( $body ) ? $body : $request->get_params();
		$redirects = isset( $body['redirect_uris'] ) ? (array) $body['redirect_uris'] : array();
		if ( empty( $redirects ) ) {
			return self::oauth_error( 'invalid_redirect_uri', 'redirect_uris is required.' );
		}
		foreach ( $redirects as $uri ) {
			if ( ! is_string( $uri ) || ! CDC_Settings::redirect_allowed( $uri ) ) {
				return self::oauth_error( 'invalid_redirect_uri', 'Redirect URI not allowed on this site: ' . ( is_string( $uri ) ? $uri : '?' ) . '. An administrator can allow it in Settings > CD Connect.' );
			}
		}
		$method = isset( $body['token_endpoint_auth_method'] ) ? (string) $body['token_endpoint_auth_method'] : 'none';
		if ( ! in_array( $method, array( 'none', 'client_secret_post' ), true ) ) {
			$method = 'none';
		}
		$name   = isset( $body['client_name'] ) ? sanitize_text_field( (string) $body['client_name'] ) : '';
		$name   = '' === $name ? 'Unnamed client' : substr( $name, 0, 100 );
		$result = CDC_Store::register_client( $name, $redirects, $method );
		if ( is_wp_error( $result ) ) {
			return self::oauth_error( 'invalid_client_metadata', $result->get_error_message() );
		}
		$out = array(
			'client_id'                  => $result['client_id'],
			'client_id_issued_at'        => $result['client']['created'],
			'client_name'                => $name,
			'redirect_uris'              => $result['client']['redirect_uris'],
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $method,
		);
		if ( $result['client_secret'] ) {
			$out['client_secret']            = $result['client_secret'];
			$out['client_secret_expires_at'] = 0;
		}
		return self::json( $out, 201 );
	}

	private static function authenticate_client( WP_REST_Request $request ) {
		$client_id = (string) $request->get_param( 'client_id' );
		$client    = $client_id ? CDC_Store::client( $client_id ) : null;
		if ( ! $client ) {
			return new WP_Error( 'invalid_client', 'Unknown client.' );
		}
		if ( 'none' !== $client['auth_method'] ) {
			$secret = (string) $request->get_param( 'client_secret' );
			if ( '' === $secret || ! hash_equals( $client['secret_hash'], CDC_Store::hash( $secret ) ) ) {
				return new WP_Error( 'invalid_client', 'Client authentication failed.' );
			}
		}
		return array( $client_id, $client );
	}

	public static function token( WP_REST_Request $request ) {
		if ( $error = self::unavailable() ) { // phpcs:ignore
			return $error;
		}
		$auth = self::authenticate_client( $request );
		if ( is_wp_error( $auth ) ) {
			return self::oauth_error( 'invalid_client', $auth->get_error_message(), 401 );
		}
		list( $client_id ) = $auth;
		$grant_type = (string) $request->get_param( 'grant_type' );

		if ( 'authorization_code' === $grant_type ) {
			$code = CDC_Store::consume_code( (string) $request->get_param( 'code' ) );
			if ( ! $code || $code['client_id'] !== $client_id ) {
				return self::oauth_error( 'invalid_grant', 'The authorization code is invalid or expired.' );
			}
			if ( (string) $request->get_param( 'redirect_uri' ) !== $code['redirect_uri'] ) {
				return self::oauth_error( 'invalid_grant', 'redirect_uri does not match the authorization request.' );
			}
			$verifier = (string) $request->get_param( 'code_verifier' );
			if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) || ! hash_equals( $code['challenge'], self::pkce( $verifier ) ) ) {
				return self::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
			}
			if ( ! CDC_Settings::user_allowed( $code['user_id'] ) ) {
				return self::oauth_error( 'invalid_grant', 'This user may no longer use the connector.' );
			}
			$client = CDC_Store::client( $client_id );
			$gid    = CDC_Store::create_grant( $client_id, $code['user_id'], 'oauth', $client['name'] );
			return self::json( CDC_Store::issue_tokens( $gid ) );
		}

		if ( 'refresh_token' === $grant_type ) {
			$refresh = (string) $request->get_param( 'refresh_token' );
			$grant   = CDC_Store::find_token( $refresh, array( 'refresh' ) );
			if ( ! $grant || $grant['client_id'] !== $client_id ) {
				return self::oauth_error( 'invalid_grant', 'The refresh token is invalid or expired.' );
			}
			if ( ! CDC_Settings::user_allowed( $grant['user_id'] ) ) {
				CDC_Store::revoke_grant( $grant['id'] );
				return self::oauth_error( 'invalid_grant', 'This user may no longer use the connector.' );
			}
			CDC_Store::delete_token( $refresh ); // Rotation: each refresh token works once.
			return self::json( CDC_Store::issue_tokens( $grant['id'] ) );
		}

		return self::oauth_error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.' );
	}

	/** RFC 7009 revocation: revoking any token of a grant ends the whole grant. */
	public static function revoke( WP_REST_Request $request ) {
		$auth = self::authenticate_client( $request );
		if ( is_wp_error( $auth ) ) {
			return self::oauth_error( 'invalid_client', $auth->get_error_message(), 401 );
		}
		$grant = CDC_Store::find_token( (string) $request->get_param( 'token' ), array( 'access', 'refresh' ) );
		if ( $grant && $grant['client_id'] === $auth[0] ) {
			CDC_Store::revoke_grant( $grant['id'] );
		}
		return self::json( array() );
	}

	public static function pkce( $verifier ) {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	/* ----- Authorization screen ---------------------------------------- */

	public static function require_login() {
		auth_redirect(); // Sends the visitor to wp-login.php and back here afterwards.
		exit;
	}

	/** Validate an authorization request. Returns the parameters or a WP_Error. */
	private static function authorization_request( array $source ) {
		$p = array();
		foreach ( array( 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource' ) as $key ) {
			$p[ $key ] = isset( $source[ $key ] ) ? (string) wp_unslash( $source[ $key ] ) : '';
		}
		$ok = CDC_Settings::availability();
		if ( true !== $ok ) {
			return $ok;
		}
		$client = $p['client_id'] ? CDC_Store::client( $p['client_id'] ) : null;
		if ( ! $client ) {
			return new WP_Error( 'invalid_client', 'This app is not registered with the site. Try connecting again from Claude.' );
		}
		if ( ! in_array( $p['redirect_uri'], $client['redirect_uris'], true ) ) {
			return new WP_Error( 'invalid_redirect', 'The redirect address does not match the registered app.' );
		}
		$p['client'] = $client;
		// From here on errors can safely go back to the (verified) redirect URI.
		if ( 'code' !== $p['response_type'] ) {
			$p['error'] = 'unsupported_response_type';
		} elseif ( 'S256' !== $p['code_challenge_method'] || ! preg_match( '/^[A-Za-z0-9\-_]{43}$/', $p['code_challenge'] ) ) {
			$p['error'] = 'invalid_request';
		}
		return $p;
	}

	private static function redirect_back( $p, array $args ) {
		if ( '' !== $p['state'] ) {
			$args['state'] = $p['state'];
		}
		$url = $p['redirect_uri'] . ( false === strpos( $p['redirect_uri'], '?' ) ? '?' : '&' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- validated against the client's registered URIs.
		exit;
	}

	public static function authorize_screen() {
		$p = self::authorization_request( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( is_wp_error( $p ) ) {
			self::page( 'Connection failed', '<p>' . esc_html( $p->get_error_message() ) . '</p>' );
		}
		if ( ! empty( $p['error'] ) ) {
			self::redirect_back( $p, array( 'error' => $p['error'] ) );
		}
		$user = wp_get_current_user();
		if ( ! CDC_Settings::user_allowed( $user->ID ) ) {
			self::page( 'Not allowed', '<p>Your account (' . esc_html( $user->user_login ) . ') is not allowed to connect apps to this site. An administrator can change this in Settings &gt; CD Connect.</p>' );
		}
		$host   = wp_parse_url( $p['redirect_uri'], PHP_URL_HOST );
		$fields = '';
		foreach ( array( 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource' ) as $key ) {
			$fields .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $p[ $key ] ) . '">';
		}
		$body  = '<p><strong>' . esc_html( $p['client']['name'] ) . '</strong> (returning to <code>' . esc_html( $host ) . '</code>) wants to manage <strong>' . esc_html( get_bloginfo( 'name' ) ) . '</strong> as <strong>' . esc_html( $user->display_name ) . '</strong>.</p>';
		$body .= '<p>It will be able to read and change theme and plugin files, content, settings and media, and run WP-CLI commands, with your administrator rights. You can revoke access at any time in Settings &gt; CD Connect.</p>';
		$body .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . $fields;
		$body .= '<input type="hidden" name="action" value="cdc_authorize_decision">' . wp_nonce_field( 'cdc_authorize', '_cdcnonce', true, false );
		$body .= '<p class="buttons"><button class="primary" name="decision" value="allow">Allow access</button> <button name="decision" value="deny">Deny</button></p></form>';
		self::page( 'Connect to ' . get_bloginfo( 'name' ), $body );
	}

	public static function authorize_decision() {
		if ( ! isset( $_POST['_cdcnonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['_cdcnonce'] ), 'cdc_authorize' ) ) {
			self::page( 'Expired', '<p>This approval page expired. Start the connection again from Claude.</p>' );
		}
		$p = self::authorization_request( $_POST );
		if ( is_wp_error( $p ) ) {
			self::page( 'Connection failed', '<p>' . esc_html( $p->get_error_message() ) . '</p>' );
		}
		if ( ! empty( $p['error'] ) ) {
			self::redirect_back( $p, array( 'error' => $p['error'] ) );
		}
		$user_id = get_current_user_id();
		if ( ! CDC_Settings::user_allowed( $user_id ) ) {
			self::page( 'Not allowed', '<p>Your account is not allowed to connect apps to this site.</p>' );
		}
		if ( ! isset( $_POST['decision'] ) || 'allow' !== $_POST['decision'] ) {
			self::redirect_back( $p, array( 'error' => 'access_denied' ) );
		}
		$code = CDC_Store::create_code( array(
			'client_id'    => $p['client_id'],
			'user_id'      => $user_id,
			'redirect_uri' => $p['redirect_uri'],
			'challenge'    => $p['code_challenge'],
		) );
		self::redirect_back( $p, array( 'code' => $code ) );
	}

	private static function page( $title, $body ) {
		nocache_headers();
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title>';
		echo '<style>body{font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:#f3f3f1;color:#1d1d1b;margin:0;padding:40px 16px}main{max-width:480px;margin:0 auto;background:#fff;border-radius:10px;padding:28px;box-shadow:0 1px 3px rgba(0,0,0,.12)}h1{font-size:20px;margin:0 0 12px}button{font:inherit;padding:9px 18px;border-radius:6px;border:1px solid #888;background:#fff;cursor:pointer}button.primary{background:#1d1d1b;color:#fff;border-color:#1d1d1b}code{background:#eee;padding:1px 4px;border-radius:3px}</style></head><body><main>';
		echo '<h1>' . esc_html( $title ) . '</h1>' . $body . '</main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput -- body is built from escaped parts.
		exit;
	}
}
