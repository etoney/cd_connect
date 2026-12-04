<?php
/**
 * Storage for OAuth clients, grants, tokens and the activity log.
 *
 * Tokens are never stored in plain text: only their SHA-256 hash is kept, so a
 * database leak does not hand out working credentials.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_Store {

	const CLIENTS = 'cdc_clients';
	const GRANTS  = 'cdc_grants';
	const TOKENS  = 'cdc_tokens';
	const LOG     = 'cdc_activity';

	const ACCESS_TTL  = HOUR_IN_SECONDS;
	const REFRESH_TTL = 30 * DAY_IN_SECONDS;
	const CODE_TTL    = 600;
	const MAX_CLIENTS = 50;
	const LOG_SIZE    = 200;

	private static function get( $key ) {
		$value = get_option( $key, array() );
		return is_array( $value ) ? $value : array();
	}

	private static function put( $key, $value ) {
		update_option( $key, $value, false );
	}

	public static function hash( $token ) {
		return hash( 'sha256', (string) $token );
	}

	public static function random( $prefix, $bytes = 32 ) {
		return $prefix . bin2hex( random_bytes( $bytes ) );
	}

	/* ----- Clients ------------------------------------------------------ */

	public static function register_client( $name, array $redirect_uris, $auth_method ) {
		$clients = self::prune_clients( self::get( self::CLIENTS ) );
		if ( count( $clients ) >= self::MAX_CLIENTS ) {
			return new WP_Error( 'too_many_clients', 'Too many registered clients. Remove unused ones in Settings > CD Connect.' );
		}
		$id     = self::random( 'cdc-client-', 12 );
		$secret = null;
		$client = array(
			'name'          => $name,
			'redirect_uris' => array_values( $redirect_uris ),
			'auth_method'   => $auth_method,
			'secret_hash'   => null,
			'created'       => time(),
		);
		if ( 'none' !== $auth_method ) {
			$secret                = self::random( 'cdcs_', 32 );
			$client['secret_hash'] = self::hash( $secret );
		}
		$clients[ $id ] = $client;
		self::put( self::CLIENTS, $clients );
		return array( 'client_id' => $id, 'client_secret' => $secret, 'client' => $client );
	}

	public static function client( $client_id ) {
		$clients = self::get( self::CLIENTS );
		return isset( $clients[ $client_id ] ) ? $clients[ $client_id ] : null;
	}

	public static function clients() {
		return self::get( self::CLIENTS );
	}

	public static function delete_client( $client_id ) {
		$clients = self::get( self::CLIENTS );
		unset( $clients[ $client_id ] );
		self::put( self::CLIENTS, $clients );
		foreach ( self::grants() as $gid => $grant ) {
			if ( $grant['client_id'] === $client_id ) {
				self::revoke_grant( $gid );
			}
		}
	}

	/** Drop clients that registered over a day ago but were never authorized. */
	private static function prune_clients( array $clients ) {
		$used = array();
		foreach ( self::grants() as $grant ) {
			$used[ $grant['client_id'] ] = true;
		}
		foreach ( $clients as $id => $client ) {
			if ( empty( $used[ $id ] ) && $client['created'] < time() - DAY_IN_SECONDS ) {
				unset( $clients[ $id ] );
			}
		}
		return $clients;
	}

	/* ----- Authorization codes ----------------------------------------- */

	public static function create_code( array $data ) {
		$code = self::random( 'cdcc_', 24 );
		set_transient( 'cdc_code_' . self::hash( $code ), $data + array( 'expires' => time() + self::CODE_TTL ), self::CODE_TTL );
		return $code;
	}

	/** Codes are single use: reading one deletes it. */
	public static function consume_code( $code ) {
		$key  = 'cdc_code_' . self::hash( $code );
		$data = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $data ) || $data['expires'] < time() ) {
			return null;
		}
		return $data;
	}

	/* ----- Grants and tokens ------------------------------------------- */

	public static function grants() {
		return self::get( self::GRANTS );
	}

	public static function create_grant( $client_id, $user_id, $type, $label ) {
		$grants         = self::grants();
		$gid            = self::random( 'g', 8 );
		$grants[ $gid ] = array(
			'client_id' => $client_id,
			'user_id'   => (int) $user_id,
			'type'      => $type, // 'oauth' or 'personal'.
			'label'     => $label,
			'created'   => time(),
			'last_used' => 0,
		);
		self::put( self::GRANTS, $grants );
		return $gid;
	}

	public static function revoke_grant( $gid ) {
		$grants = self::grants();
		unset( $grants[ $gid ] );
		self::put( self::GRANTS, $grants );
		$tokens = self::get( self::TOKENS );
		foreach ( $tokens as $hash => $token ) {
			if ( $token['grant'] === $gid ) {
				unset( $tokens[ $hash ] );
			}
		}
		self::put( self::TOKENS, $tokens );
	}

	public static function revoke_all() {
		self::put( self::GRANTS, array() );
		self::put( self::TOKENS, array() );
	}

	private static function save_token( $token, $gid, $kind, $ttl ) {
		$tokens = self::get( self::TOKENS );
		$now    = time();
		foreach ( $tokens as $hash => $row ) {
			if ( $row['exp'] && $row['exp'] < $now ) {
				unset( $tokens[ $hash ] );
			}
		}
		$tokens[ self::hash( $token ) ] = array(
			'grant' => $gid,
			'kind'  => $kind,
			'exp'   => $ttl ? $now + $ttl : 0,
		);
		self::put( self::TOKENS, $tokens );
	}

	public static function issue_tokens( $gid ) {
		$access  = self::random( 'cdc_', 32 );
		$refresh = self::random( 'cdcr_', 32 );
		self::save_token( $access, $gid, 'access', self::ACCESS_TTL );
		self::save_token( $refresh, $gid, 'refresh', self::REFRESH_TTL );
		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope'         => 'wordpress',
		);
	}

	public static function issue_personal( $user_id, $label ) {
		$gid   = self::create_grant( '', $user_id, 'personal', $label );
		$token = self::random( 'cdc_', 32 );
		self::save_token( $token, $gid, 'personal', 0 );
		return $token;
	}

	/**
	 * Look up a token of one of the given kinds. Returns the grant row (with its id) or null.
	 */
	public static function find_token( $token, array $kinds ) {
		$tokens = self::get( self::TOKENS );
		$hash   = self::hash( $token );
		if ( ! isset( $tokens[ $hash ] ) ) {
			return null;
		}
		$row = $tokens[ $hash ];
		if ( ! in_array( $row['kind'], $kinds, true ) || ( $row['exp'] && $row['exp'] < time() ) ) {
			return null;
		}
		$grants = self::grants();
		if ( ! isset( $grants[ $row['grant'] ] ) ) {
			return null;
		}
		return $grants[ $row['grant'] ] + array( 'id' => $row['grant'], 'kind' => $row['kind'] );
	}

	public static function delete_token( $token ) {
		$tokens = self::get( self::TOKENS );
		unset( $tokens[ self::hash( $token ) ] );
		self::put( self::TOKENS, $tokens );
	}

	public static function touch_grant( $gid ) {
		$grants = self::grants();
		if ( isset( $grants[ $gid ] ) && $grants[ $gid ]['last_used'] < time() - 60 ) {
			$grants[ $gid ]['last_used'] = time();
			self::put( self::GRANTS, $grants );
		}
	}

	/* ----- Activity log ------------------------------------------------- */

	public static function log( array $entry ) {
		$log = self::get( self::LOG );
		array_unshift( $log, $entry + array( 'time' => time() ) );
		self::put( self::LOG, array_slice( $log, 0, self::LOG_SIZE ) );
	}

	public static function activity() {
		return self::get( self::LOG );
	}
}
