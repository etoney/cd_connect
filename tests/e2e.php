<?php
/**
 * End-to-end test against a running WordPress with CD Connect active.
 *
 *   php tests/e2e.php http://localhost:8080 admin password
 *
 * It walks the full OAuth flow (registration, admin login, consent, PKCE, refresh,
 * revocation) and calls every tool. It changes the test site: use a throwaway install.
 */

if ( $argc < 4 ) {
	fwrite( STDERR, "Usage: php tests/e2e.php <site-url> <admin-user> <admin-password>\n" );
	exit( 2 );
}
list( , $base, $user, $pass ) = $argv;
$base     = rtrim( $base, '/' );
$jar      = tempnam( sys_get_temp_dir(), 'cdc' );
$failures = 0;
$passes   = 0;

function http( $method, $url, $opts = array() ) {
	global $jar;
	$ch      = curl_init( $url );
	$headers = isset( $opts['headers'] ) ? $opts['headers'] : array();
	curl_setopt_array( $ch, array(
		CURLOPT_CUSTOMREQUEST  => $method,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER         => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT        => 120,
	) );
	if ( ! empty( $opts['cookies'] ) ) {
		curl_setopt( $ch, CURLOPT_COOKIEJAR, $jar );
		curl_setopt( $ch, CURLOPT_COOKIEFILE, $jar );
	}
	if ( isset( $opts['json'] ) ) {
		$headers[] = 'Content-Type: application/json';
		curl_setopt( $ch, CURLOPT_POSTFIELDS, json_encode( $opts['json'] ) );
	} elseif ( isset( $opts['form'] ) ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, http_build_query( $opts['form'] ) );
	}
	curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers );
	$raw  = curl_exec( $ch );
	$size = curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	$code = curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	curl_close( $ch );
	$head = substr( $raw, 0, $size );
	$body = substr( $raw, $size );
	preg_match( '/^Location:\s*(.+)$/mi', $head, $loc );
	return array( 'code' => $code, 'head' => $head, 'body' => $body, 'json' => json_decode( $body, true ), 'location' => isset( $loc[1] ) ? trim( $loc[1] ) : '' );
}

function check( $label, $cond, $detail = '' ) {
	global $failures, $passes;
	if ( $cond ) {
		$passes++;
		echo "  ok   $label\n";
	} else {
		$failures++;
		echo "  FAIL $label" . ( $detail ? "\n       " . substr( is_string( $detail ) ? $detail : json_encode( $detail ), 0, 600 ) : '' ) . "\n";
	}
}

function b64url( $bin ) {
	return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
}

$redirect = 'http://localhost:9999/callback';

echo "Discovery\n";
$r = http( 'POST', "$base/wp-json/cd-connect/v1/mcp", array( 'json' => array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize' ) ) );
check( 'MCP without token is 401', 401 === $r['code'] );
check( '401 carries resource_metadata', (bool) preg_match( '/resource_metadata="([^"]+)"/', $r['head'], $m ) );
$prm = http( 'GET', $m[1] )['json'];
check( 'protected resource metadata', isset( $prm['authorization_servers'][0] ), $prm );
$issuer = $prm['authorization_servers'][0];
$path   = parse_url( $issuer, PHP_URL_PATH );
$asm    = http( 'GET', "$base/.well-known/oauth-authorization-server$path" )['json'];
check( 'authorization server metadata (RFC 8414 path)', isset( $asm['issuer'] ) && $asm['issuer'] === $issuer, $asm );
$oidc = http( 'GET', "$issuer/.well-known/openid-configuration" )['json'];
check( 'authorization server metadata (OIDC path append)', isset( $oidc['token_endpoint'] ), $oidc );

echo "Registration\n";
$bad = http( 'POST', $asm['registration_endpoint'], array( 'json' => array( 'client_name' => 'Evil', 'redirect_uris' => array( 'https://evil.example/cb' ) ) ) );
check( 'unknown redirect URI is refused', 400 === $bad['code'] && 'invalid_redirect_uri' === $bad['json']['error'], $bad['body'] );
$reg = http( 'POST', $asm['registration_endpoint'], array( 'json' => array( 'client_name' => 'E2E Test', 'redirect_uris' => array( $redirect ), 'token_endpoint_auth_method' => 'none' ) ) );
check( 'client registers', 201 === $reg['code'] && ! empty( $reg['json']['client_id'] ), $reg['body'] );
$client_id = $reg['json']['client_id'];

function auth_url( $challenge, $state ) {
	global $asm, $client_id, $redirect;
	return $asm['authorization_endpoint'] . '&' . http_build_query( array(
		'response_type' => 'code', 'client_id' => $client_id, 'redirect_uri' => $redirect,
		'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => $state, 'scope' => 'wordpress',
	) );
}

function get_code( $verifier, $state ) {
	$page = http( 'GET', auth_url( b64url( hash( 'sha256', $verifier, true ) ), $state ), array( 'cookies' => true ) );
	if ( ! preg_match( '/name="_cdcnonce" value="([^"]+)"/', $page['body'], $n ) ) {
		return array( null, $page );
	}
	$fields = array();
	preg_match_all( '/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $page['body'], $all, PREG_SET_ORDER );
	foreach ( $all as $f ) {
		$fields[ $f[1] ] = html_entity_decode( $f[2], ENT_QUOTES );
	}
	$fields['_cdcnonce'] = $n[1];
	$fields['decision']  = 'allow';
	global $base;
	$res = http( 'POST', "$base/wp-admin/admin-post.php", array( 'cookies' => true, 'form' => $fields ) );
	parse_str( (string) parse_url( $res['location'], PHP_URL_QUERY ), $q );
	return array( $q, $res );
}

echo "Authorization\n";
$anon = http( 'GET', auth_url( b64url( hash( 'sha256', str_repeat( 'a', 43 ), true ) ), 's' ) );
check( 'not logged in -> sent to wp-login', 302 === $anon['code'] && false !== strpos( $anon['location'], 'wp-login.php' ), $anon['location'] );
http( 'GET', "$base/wp-login.php", array( 'cookies' => true ) );
$login = http( 'POST', "$base/wp-login.php", array( 'cookies' => true, 'headers' => array( 'Cookie: wordpress_test_cookie=WP%20Cookie%20check' ), 'form' => array( 'log' => $user, 'pwd' => $pass, 'testcookie' => 1, 'redirect_to' => "$base/wp-admin/" ) ) );
check( 'admin logs in', 302 === $login['code'], $login['code'] . ' ' . substr( strip_tags( $login['body'] ), 0, 300 ) );

$v1         = b64url( random_bytes( 32 ) );
list( $q1 ) = get_code( $v1, 'state-1' );
check( 'consent returns a code and the state', ! empty( $q1['code'] ) && 'state-1' === $q1['state'], $q1 );
$tok = http( 'POST', $asm['token_endpoint'], array( 'form' => array( 'grant_type' => 'authorization_code', 'code' => $q1['code'], 'client_id' => $client_id, 'redirect_uri' => $redirect, 'code_verifier' => b64url( random_bytes( 32 ) ) ) ) );
check( 'wrong PKCE verifier is refused', 400 === $tok['code'] && 'invalid_grant' === $tok['json']['error'], $tok['body'] );

$v2         = b64url( random_bytes( 32 ) );
list( $q2 ) = get_code( $v2, 'state-2' );
$exchange   = array( 'grant_type' => 'authorization_code', 'code' => $q2['code'], 'client_id' => $client_id, 'redirect_uri' => $redirect, 'code_verifier' => $v2 );
$tok        = http( 'POST', $asm['token_endpoint'], array( 'form' => $exchange ) );
check( 'code exchanges for tokens', 200 === $tok['code'] && ! empty( $tok['json']['access_token'] ) && ! empty( $tok['json']['refresh_token'] ), $tok['body'] );
$again = http( 'POST', $asm['token_endpoint'], array( 'form' => $exchange ) );
check( 'code cannot be used twice', 400 === $again['code'], $again['body'] );
$access  = $tok['json']['access_token'];
$refresh = $tok['json']['refresh_token'];

$rpc_id = 10;
function rpc( $method, $params = null, $token = null ) {
	global $base, $access, $rpc_id;
	$msg = array( 'jsonrpc' => '2.0', 'id' => ++$rpc_id, 'method' => $method );
	if ( null !== $params ) {
		$msg['params'] = $params;
	}
	return http( 'POST', "$base/wp-json/cd-connect/v1/mcp", array( 'json' => $msg, 'headers' => array( 'Authorization: Bearer ' . ( $token ?: $access ), 'Accept: application/json, text/event-stream' ) ) );
}
function tool( $name, $args = array() ) {
	$r = rpc( 'tools/call', array( 'name' => $name, 'arguments' => (object) $args ) );
	$res = isset( $r['json']['result'] ) ? $r['json']['result'] : null;
	return array( 'error' => $res ? $res['isError'] : true, 'text' => $res ? $res['content'][0]['text'] : $r['body'] );
}

echo "MCP\n";
$init = rpc( 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 'e2e', 'version' => '1' ) ) );
check( 'initialize', '2025-06-18' === ( $init['json']['result']['protocolVersion'] ?? '' ), $init['body'] );
$note = http( 'POST', "$base/wp-json/cd-connect/v1/mcp", array( 'json' => array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ), 'headers' => array( 'Authorization: Bearer ' . $access ) ) );
check( 'notification gets 202', 202 === $note['code'], $note['code'] );
$list  = rpc( 'tools/list' );
$names = array_column( $list['json']['result']['tools'] ?? array(), 'name' );
check( 'tools/list (' . count( $names ) . ' tools)', in_array( 'write_file', $names, true ) && in_array( 'publish_draft_theme', $names, true ), $list['body'] );
check( 'empty properties is a JSON object', false !== strpos( $list['body'], '"properties":{}' ), '' );

$info = tool( 'site_info' );
$site = json_decode( $info['text'], true );
check( 'site_info', ! $info['error'] && ! empty( $site['active_theme']['slug'] ), $info['text'] );
$theme_path = $site['active_theme']['path'];

$t = tool( 'list_files', array( 'path' => $theme_path, 'depth' => 1 ) );
check( 'list_files', ! $t['error'] && false !== strpos( $t['text'], 'style.css' ), $t['text'] );
$t = tool( 'read_file', array( 'path' => "$theme_path/style.css", 'limit' => 5 ) );
check( 'read_file with limit', ! $t['error'] && false !== strpos( $t['text'], 'Theme Name' ), $t['text'] );
$t = tool( 'read_file', array( 'path' => 'wp-config.php' ) );
check( 'wp-config.php is blocked', $t['error'], $t['text'] );
$t = tool( 'read_file', array( 'path' => 'wp-content/../../../etc/passwd' ) );
check( 'path traversal is blocked', $t['error'], $t['text'] );
$t = tool( 'write_file', array( 'path' => 'wp-content/plugins/cd-connect/x.txt', 'content' => 'x' ) );
check( 'plugin cannot modify itself', $t['error'], $t['text'] );
$t = tool( 'search_files', array( 'query' => 'Theme Name', 'glob' => '*.css' ) );
check( 'search_files', ! $t['error'] && false !== strpos( $t['text'], 'style.css:' ), $t['text'] );

$t = tool( 'write_file', array( 'path' => 'wp-content/mu-plugins/cdc-e2e.php', 'content' => "<?php\nfunction cdc_e2e( { }\n" ) );
check( 'PHP with a syntax error is not saved', $t['error'] && false !== strpos( $t['text'], 'syntax error' ), $t['text'] );
$t = tool( 'write_file', array( 'path' => 'wp-content/cdc-e2e/hello.txt', 'content' => "one\ntwo\n" ) );
check( 'write_file creates a file', ! $t['error'], $t['text'] );
$t = tool( 'edit_file', array( 'path' => 'wp-content/cdc-e2e/hello.txt', 'old_string' => 'two', 'new_string' => 'three' ) );
$edit = json_decode( $t['text'], true );
check( 'edit_file backs up and edits', ! $t['error'] && ! empty( $edit['backup_id'] ), $t['text'] );
$t = tool( 'restore_backup', array( 'backup_id' => $edit['backup_id'] ) );
$t2 = tool( 'read_file', array( 'path' => 'wp-content/cdc-e2e/hello.txt' ) );
check( 'restore_backup restores the old text', ! $t['error'] && false !== strpos( $t2['text'], 'two' ), $t2['text'] );
$t = tool( 'list_backups', array( 'path' => 'cdc-e2e' ) );
check( 'list_backups', ! $t['error'] && false !== strpos( $t['text'], 'hello.txt' ), $t['text'] );
$t = tool( 'delete_file', array( 'path' => 'wp-content/cdc-e2e/hello.txt' ) );
check( 'delete_file', ! $t['error'], $t['text'] );

$t = tool( 'rest_get', array( 'route' => '/wp/v2/settings' ) );
check( 'rest_get as admin (settings)', ! $t['error'] && false !== strpos( $t['text'], '"status": 200' ), $t['text'] );
$t = tool( 'rest_write', array( 'method' => 'POST', 'route' => '/wp/v2/pages', 'body' => array( 'title' => 'CDC E2E', 'status' => 'draft' ) ) );
$page = json_decode( $t['text'], true );
check( 'rest_write creates a draft page', ! $t['error'] && 201 === $page['status'], $t['text'] );
$t = tool( 'rest_write', array( 'method' => 'DELETE', 'route' => '/wp/v2/pages/' . $page['data']['id'], 'query' => array( 'force' => true ) ) );
check( 'rest_write deletes it', ! $t['error'] && false !== strpos( $t['text'], '"status": 200' ), $t['text'] );

$t = tool( 'run_wp_cli', array( 'command' => 'wp option get blogname' ) );
check( 'run_wp_cli (or clean unavailable message)', ! $t['error'] || false !== strpos( $t['text'], 'not available' ), $t['text'] );
echo '       ' . str_replace( "\n", ' | ', trim( $t['text'] ) ) . "\n";

$png = base64_encode( base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ) );
$t   = tool( 'upload_media', array( 'base64_data' => $png, 'filename' => 'cdc-e2e.png', 'alt_text' => 'dot' ) );
check( 'upload_media (base64)', ! $t['error'] && false !== strpos( $t['text'], 'cdc-e2e' ), $t['text'] );

$t = tool( 'create_draft_theme', array( 'overwrite' => true ) );
$draft = json_decode( $t['text'], true );
check( 'create_draft_theme', ! $t['error'] && ! empty( $draft['preview_url'] ), $t['text'] );
$t = tool( 'write_file', array( 'path' => $draft['draft_path'] . '/functions.php', 'content' => "<?php\nadd_action( 'wp_head', function () { echo '<meta name=\"cdc-e2e\" content=\"draft\">'; } );\n" ) );
check( 'write into the draft theme', ! $t['error'], $t['text'] );
$t = tool( 'get_page_html', array( 'path' => '/', 'preview' => true ) );
check( 'preview shows the draft', false !== strpos( $t['text'], 'cdc-e2e' ), substr( $t['text'], 0, 300 ) );
$t = tool( 'get_page_html', array( 'path' => '/' ) );
check( 'live site does not show the draft', ! $t['error'] && false === strpos( $t['text'], 'cdc-e2e' ), substr( $t['text'], 0, 300 ) );
$t = tool( 'audit_page', array( 'path' => '/' ) );
check( 'audit_page', ! $t['error'] && false !== strpos( $t['text'], '"headings"' ), $t['text'] );
$t = tool( 'publish_draft_theme', array( 'confirm' => 'yes' ) );
check( 'publish needs confirm="publish"', $t['error'], $t['text'] );
$t   = tool( 'publish_draft_theme', array( 'confirm' => 'publish' ) );
$pub = json_decode( $t['text'], true );
check( 'publish_draft_theme', ! $t['error'] && ! empty( $pub['theme_backup_id'] ), $t['text'] );
$t = tool( 'get_page_html', array( 'path' => '/' ) );
check( 'live site now shows the change', false !== strpos( $t['text'], 'cdc-e2e' ), substr( $t['text'], 0, 300 ) );
$t = tool( 'restore_theme_backup', array( 'backup_id' => $pub['theme_backup_id'] ) );
$t2 = tool( 'get_page_html', array( 'path' => '/' ) );
check( 'restore_theme_backup undoes the publish', ! $t['error'] && false === strpos( $t2['text'], 'cdc-e2e' ), $t['text'] );
$t = tool( 'delete_draft_theme' );
check( 'delete_draft_theme', ! $t['error'], $t['text'] );

echo "Tokens\n";
$ref = http( 'POST', $asm['token_endpoint'], array( 'form' => array( 'grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client_id ) ) );
check( 'refresh issues new tokens', 200 === $ref['code'] && ! empty( $ref['json']['access_token'] ), $ref['body'] );
$old = http( 'POST', $asm['token_endpoint'], array( 'form' => array( 'grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client_id ) ) );
check( 'old refresh token no longer works', 400 === $old['code'], $old['body'] );
$access = $ref['json']['access_token'];
check( 'new access token works', 200 === rpc( 'ping' )['code'] );
http( 'POST', $asm['revocation_endpoint'], array( 'form' => array( 'token' => $access, 'client_id' => $client_id ) ) );
check( 'revoked token is refused', 401 === rpc( 'ping' )['code'] );

echo "\n$passes passed, $failures failed\n";
@unlink( $jar );
exit( $failures ? 1 : 0 );
