<?php
/**
 * MCP server over Streamable HTTP (stateless JSON responses) at /wp-json/cd-connect/v1/mcp.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_MCP {

	const PROTOCOL_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' );

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route( CDC_NS, '/mcp', array(
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Authentication happens in handle() so we can send a proper 401 challenge.
			),
			array(
				'methods'             => 'GET, DELETE',
				'callback'            => array( __CLASS__, 'not_supported' ),
				'permission_callback' => '__return_true',
			),
		) );
	}

	public static function not_supported() {
		$response = new WP_REST_Response( array( 'error' => 'This MCP server does not offer a server-sent event stream. Use POST.' ), 405 );
		$response->header( 'Allow', 'POST' );
		return $response;
	}

	private static function unauthorized( $message ) {
		$response = new WP_REST_Response( array(
			'jsonrpc' => '2.0',
			'id'      => null,
			'error'   => array( 'code' => -32001, 'message' => $message ),
		), 401 );
		$response->header( 'WWW-Authenticate', sprintf( 'Bearer realm="cd-connect", error="invalid_token", resource_metadata="%s"', CDC_OAuth::resource_metadata_url() ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public static function handle( WP_REST_Request $request ) {
		$available = CDC_Settings::availability();
		if ( true !== $available ) {
			return new WP_REST_Response( array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => -32000, 'message' => $available->get_error_message() ) ), 503 );
		}
		$grant = CDC_Auth::validate();
		if ( ! $grant ) {
			return self::unauthorized( 'Missing, invalid or expired access token.' );
		}
		wp_set_current_user( $grant['user_id'] );

		$payload = json_decode( $request->get_body(), true );
		if ( null === $payload ) {
			return self::reply( self::error( null, -32700, 'Parse error: body must be JSON.' ) );
		}
		$batch     = is_array( $payload ) && array_keys( $payload ) === range( 0, count( $payload ) - 1 );
		$messages  = $batch ? $payload : array( $payload );
		$responses = array();
		foreach ( $messages as $message ) {
			$result = self::dispatch( $message, $request );
			if ( null !== $result ) {
				$responses[] = $result;
			}
		}
		if ( ! $responses ) {
			return new WP_REST_Response( null, 202 ); // Only notifications or responses were sent.
		}
		return self::reply( $batch ? $responses : $responses[0] );
	}

	private static function reply( $body ) {
		$response = new WP_REST_Response( $body, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private static function error( $id, $code, $message ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $code, 'message' => $message ) );
	}

	private static function result( $id, $result ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result );
	}

	private static function dispatch( $message, WP_REST_Request $request ) {
		if ( ! is_array( $message ) || ! isset( $message['jsonrpc'] ) || '2.0' !== $message['jsonrpc'] ) {
			return self::error( null, -32600, 'Invalid JSON-RPC request.' );
		}
		if ( ! isset( $message['method'] ) ) {
			return null; // A response from the client (we never send requests); ignore.
		}
		$has_id = array_key_exists( 'id', $message );
		$id     = $has_id ? $message['id'] : null;
		$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();

		switch ( $message['method'] ) {
			case 'initialize':
				$asked   = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : '';
				$version = in_array( $asked, self::PROTOCOL_VERSIONS, true ) ? $asked : self::PROTOCOL_VERSIONS[0];
				return self::result( $id, array(
					'protocolVersion' => $version,
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
					'serverInfo'      => array(
						'name'    => 'cd-connect',
						'title'   => get_bloginfo( 'name' ) . ' (CD Connect)',
						'version' => CDC_VERSION,
					),
					'instructions'    => self::instructions(),
				) );
			case 'ping':
				return self::result( $id, new stdClass() );
			case 'tools/list':
				return self::result( $id, array( 'tools' => CDC_Tools::mcp_list() ) );
			case 'tools/call':
				return self::result( $id, self::call_tool( $params ) );
			case 'resources/list':
				return self::result( $id, array( 'resources' => array() ) );
			case 'resources/templates/list':
				return self::result( $id, array( 'resourceTemplates' => array() ) );
			case 'prompts/list':
				return self::result( $id, array( 'prompts' => array() ) );
			default:
				if ( ! $has_id || 0 === strpos( $message['method'], 'notifications/' ) ) {
					return null;
				}
				return self::error( $id, -32601, 'Method not found: ' . $message['method'] );
		}
	}

	private static function instructions() {
		return 'You are connected to the WordPress site ' . home_url() . ' as an administrator. '
			. 'File paths are relative to the WordPress root (e.g. wp-content/themes/<theme>/style.css). '
			. 'Every file write, edit and delete is backed up automatically (list_backups, restore_backup) and PHP is syntax-checked before saving. '
			. 'For theme changes, work in a draft (create_draft_theme), share get_preview_url with the user, and call publish_draft_theme only after the user explicitly approves going live. '
			. 'Prefer rest_write or WP-CLI over editing the database directly, so plugin hooks and caches stay consistent.';
	}

	private static function call_tool( array $params ) {
		$name  = isset( $params['name'] ) ? (string) $params['name'] : '';
		$args  = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
		$start = microtime( true );
		try {
			$result = CDC_Tools::call( $name, $args );
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'exception', get_class( $e ) . ': ' . $e->getMessage() );
		}
		$is_error = is_wp_error( $result );
		CDC_Store::log( array(
			'user'  => get_current_user_id(),
			'grant' => CDC_Auth::grant() ? CDC_Auth::grant()['label'] : '',
			'tool'  => $name,
			'args'  => self::summarize_args( $args ),
			'ok'    => ! $is_error,
			'error' => $is_error ? mb_substr( $result->get_error_message(), 0, 300 ) : '',
			'ms'    => (int) round( ( microtime( true ) - $start ) * 1000 ),
		) );
		if ( $is_error ) {
			$text = $result->get_error_message();
		} elseif ( is_string( $result ) ) {
			$text = $result;
		} else {
			$text = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		}
		if ( strlen( $text ) > CDC_Tools::MAX_OUTPUT ) {
			$text = mb_strcut( $text, 0, CDC_Tools::MAX_OUTPUT ) . "\n\n[Output cut at " . CDC_Tools::MAX_OUTPUT . ' bytes. Narrow the request (per_page, _fields, offset/limit) to see more.]';
		}
		$out = array(
			'content' => array( array( 'type' => 'text', 'text' => $text ) ),
			'isError' => $is_error,
		);
		return $out;
	}

	/** Short, credential-free record of the arguments for the activity log. */
	private static function summarize_args( array $args ) {
		$copy = array();
		foreach ( $args as $key => $value ) {
			if ( in_array( $key, array( 'content', 'base64_data', 'old_string', 'new_string' ), true ) && is_string( $value ) ) {
				$copy[ $key ] = '(' . strlen( $value ) . ' bytes)';
			} else {
				$copy[ $key ] = $value;
			}
		}
		return mb_substr( (string) wp_json_encode( $copy, JSON_UNESCAPED_SLASHES ), 0, 300 );
	}
}
