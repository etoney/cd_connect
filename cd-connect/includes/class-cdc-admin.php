<?php
/**
 * Settings > CD Connect: connection details, health checks, access control and activity.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_Admin {

	const PAGE = 'cd-connect';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_cdc_admin', array( __CLASS__, 'save' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CDC_FILE ), array( __CLASS__, 'action_link' ) );
	}

	public static function menu() {
		add_options_page( 'CD Connect', 'CD Connect', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function action_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">Settings</a>' );
		return $links;
	}

	private static function page_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'options-general.php?page=' . self::PAGE ) );
	}

	/** Loopback checks that catch the usual reasons a connector fails (stripped auth header, unreachable discovery URLs). */
	private static function health() {
		$checks = array();
		$checks['Pretty permalinks'] = get_option( 'permalink_structure' ) ? array( true, 'On' ) : array( false, 'Plain permalinks: turn on any other structure in Settings > Permalinks so /wp-json/ URLs work.' );

		$r = wp_remote_get( rest_url( CDC_NS . '/auth-check' ), array( 'timeout' => 10, 'headers' => array( 'Authorization' => 'Bearer cdc-selftest' ) ) );
		if ( is_wp_error( $r ) ) {
			$checks['Authorization header'] = array( null, 'Could not test (the server cannot reach itself: ' . $r->get_error_message() . ').' );
		} else {
			$body = json_decode( wp_remote_retrieve_body( $r ), true );
			$checks['Authorization header'] = ! empty( $body['received'] )
				? array( true, 'Reaches WordPress' )
				: array( false, 'Your server strips the Authorization header, so Claude\'s token never arrives. Use the button below to fix it. If it still fails afterwards, ask your host to pass the Authorization header to PHP (for Apache: CGIPassAuth On).' );
			$GLOBALS['cdc_auth_header_missing'] = empty( $body['received'] );
		}

		$r = wp_remote_get( home_url( '/.well-known/oauth-protected-resource' ), array( 'timeout' => 10 ) );
		if ( is_wp_error( $r ) ) {
			$checks['Discovery URL'] = array( null, 'Could not test: ' . $r->get_error_message() );
		} else {
			$body = json_decode( wp_remote_retrieve_body( $r ), true );
			$checks['Discovery URL'] = ! empty( $body['resource'] )
				? array( true, '/.well-known/ answers' )
				: array( null, '/.well-known/ is not routed to WordPress (HTTP ' . wp_remote_retrieve_response_code( $r ) . '). Claude can usually still connect through the REST copy, but if connecting fails, route /.well-known/oauth-* to index.php.' );
		}
		$checks['WP-CLI'] = CDC_Tools::wp_cli_binary() ? array( true, CDC_Tools::wp_cli_binary() ) : array( null, 'Not available on this host. Everything else works; run_wp_cli will report it is unavailable.' );
		$checks['Domain lock'] = CDC_Settings::host_ok() ? array( true, 'Locked to ' . CDC_Settings::get( 'locked_host' ) ) : array( false, 'Locked to ' . CDC_Settings::get( 'locked_host' ) . ' but this site is ' . CDC_Settings::current_host() . '. The connector is off until you re-lock it below.' );
		return $checks;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s       = CDC_Settings::all();
		$grants  = CDC_Store::grants();
		$clients = CDC_Store::clients();
		$new     = get_transient( 'cdc_new_token_' . get_current_user_id() );
		if ( $new ) {
			delete_transient( 'cdc_new_token_' . get_current_user_id() );
		}
		$admins = get_users( array( 'role' => 'administrator', 'fields' => array( 'ID', 'user_login', 'display_name' ) ) );
		$form   = function ( $op, $inner, $confirm = '' ) {
			return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"' . ( $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . '>'
				. '<input type="hidden" name="action" value="cdc_admin"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">'
				. wp_nonce_field( 'cdc_admin', '_wpnonce', true, false ) . $inner . '</form>';
		};
		?>
		<div class="wrap">
			<h1>CD Connect</h1>
			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore ?>
				<div class="notice notice-success is-dismissible"><p>Saved.</p></div>
			<?php endif; ?>
			<?php if ( $new ) : ?>
				<div class="notice notice-warning"><p><strong>Copy this token now; it will not be shown again:</strong></p><p><code style="font-size:14px;user-select:all"><?php echo esc_html( $new ); ?></code></p></div>
			<?php endif; ?>

			<h2>Connect Claude</h2>
			<p>Status: <strong><?php echo true === CDC_Settings::availability() ? 'On' : 'Off'; ?></strong></p>
			<p>Connector URL:<br><input type="text" readonly class="large-text code" value="<?php echo esc_attr( CDC_Settings::mcp_url() ); ?>" onclick="this.select()"></p>
			<ol>
				<li>In Claude, open <strong>Settings &gt; Connectors &gt; Add custom connector</strong>, name it (for example "Castle Danger"), and paste the URL above. Leave the OAuth fields empty.</li>
				<li>Click <strong>Connect</strong>. You are sent to this site; sign in as an administrator and click <strong>Allow access</strong>.</li>
				<li>Claude Code: <code>claude mcp add --transport http castle-danger <?php echo esc_html( CDC_Settings::mcp_url() ); ?></code>, then run <code>/mcp</code> to sign in. Or create a personal token below and add <code>--header "Authorization: Bearer &lt;token&gt;"</code>.</li>
			</ol>

			<h2>Health</h2>
			<table class="widefat striped" style="max-width:900px"><tbody>
			<?php foreach ( self::health() as $label => $row ) : ?>
				<tr><td style="width:200px"><?php echo esc_html( $label ); ?></td><td><?php echo true === $row[0] ? '✅' : ( false === $row[0] ? '❌' : '⚠️' ); ?> <?php echo esc_html( $row[1] ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
			<?php if ( ! empty( $GLOBALS['cdc_auth_header_missing'] ) ) : ?>
				<p><?php echo $form( 'fix_htaccess', '<button class="button button-primary">Fix the Authorization header automatically</button> <span class="description">Adds a small block to the top of .htaccess (a copy is saved as .htaccess.cdc-backup).</span>' ); // phpcs:ignore ?></p>
			<?php endif; ?>
			<?php if ( ! CDC_Settings::host_ok() ) : ?>
				<p><?php echo $form( 'relock', '<button class="button button-primary">Lock to ' . esc_html( CDC_Settings::current_host() ) . '</button>', 'Only do this if this site really moved to the new domain. Continue?' ); // phpcs:ignore ?></p>
			<?php endif; ?>

			<h2>Connected apps</h2>
			<?php if ( ! $grants ) : ?>
				<p>Nothing is connected.</p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:900px">
					<thead><tr><th>App</th><th>Type</th><th>User</th><th>Connected</th><th>Last used</th><th></th></tr></thead><tbody>
					<?php foreach ( $grants as $gid => $g ) : $u = get_userdata( $g['user_id'] ); ?>
						<tr>
							<td><?php echo esc_html( $g['label'] ); ?></td>
							<td><?php echo 'personal' === $g['type'] ? 'Personal token' : 'OAuth'; ?></td>
							<td><?php echo esc_html( $u ? $u->user_login : '#' . $g['user_id'] ); ?></td>
							<td><?php echo esc_html( wp_date( 'Y-m-d H:i', $g['created'] ) ); ?></td>
							<td><?php echo $g['last_used'] ? esc_html( human_time_diff( $g['last_used'] ) . ' ago' ) : 'never'; ?></td>
							<td><?php echo $form( 'revoke', '<input type="hidden" name="grant" value="' . esc_attr( $gid ) . '"><button class="button-link-delete button-link">Revoke</button>' ); // phpcs:ignore ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody></table>
				<p><?php echo $form( 'revoke_all', '<button class="button">Revoke everything</button>', 'Disconnect every app and token?' ); // phpcs:ignore ?></p>
			<?php endif; ?>

			<h3>Personal access token</h3>
			<p>For Claude Code or scripts that send a fixed <code>Authorization: Bearer</code> header. Acts as you; revoke it above when no longer needed.</p>
			<?php echo $form( 'personal', '<input type="text" name="label" placeholder="Label, e.g. Claude Code laptop" class="regular-text" required> <button class="button">Create token</button>' ); // phpcs:ignore ?>

			<h2>Settings</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cdc_admin"><input type="hidden" name="op" value="settings">
				<?php wp_nonce_field( 'cdc_admin' ); ?>
				<table class="form-table" role="presentation">
					<tr><th>Connector</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> On (switch off to block all access instantly)</label></td></tr>
					<tr><th>File access</th><td>
						<label><input type="radio" name="file_scope" value="content" <?php checked( 'content', $s['file_scope'] ); ?>> wp-content only (themes, plugins, uploads) — recommended</label><br>
						<label><input type="radio" name="file_scope" value="full" <?php checked( 'full', $s['file_scope'] ); ?>> Whole WordPress install (wp-config.php always stays blocked)</label>
					</td></tr>
					<tr><th>WP-CLI</th><td><label><input type="checkbox" name="allow_wp_cli" value="1" <?php checked( $s['allow_wp_cli'] ); ?>> Offer the run_wp_cli tool</label><br>
						<input type="text" name="wp_cli_path" value="<?php echo esc_attr( $s['wp_cli_path'] ); ?>" class="regular-text code" placeholder="Auto-detect (path to wp or wp-cli.phar)"></td></tr>
					<tr><th>Who can connect</th><td>
						<?php foreach ( $admins as $admin ) : ?>
							<label><input type="checkbox" name="allowed_user_ids[]" value="<?php echo (int) $admin->ID; ?>" <?php checked( in_array( (int) $admin->ID, array_map( 'intval', $s['allowed_user_ids'] ), true ) ); ?>> <?php echo esc_html( $admin->display_name . ' (' . $admin->user_login . ')' ); ?></label><br>
						<?php endforeach; ?>
						<p class="description">Leave all unchecked to allow any administrator.</p>
					</td></tr>
					<tr><th>Redirect URIs</th><td>
						<p>Always allowed: <code><?php echo esc_html( implode( '</code>, <code>', CDC_Settings::DEFAULT_REDIRECTS ) ); ?></code></p>
						<label><input type="checkbox" name="allow_loopback" value="1" <?php checked( $s['allow_loopback'] ); ?>> Allow http://localhost callbacks (needed for Claude Code sign-in)</label>
						<p>Extra allowed redirect URIs, one per line:</p>
						<textarea name="extra_redirects" rows="3" class="large-text code"><?php echo esc_textarea( implode( "\n", $s['extra_redirects'] ) ); ?></textarea>
					</td></tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>

			<h2>Recent activity</h2>
			<table class="widefat striped"><thead><tr><th>When</th><th>Tool</th><th>App</th><th>Arguments</th><th>Result</th><th>ms</th></tr></thead><tbody>
			<?php foreach ( array_slice( CDC_Store::activity(), 0, 50 ) as $row ) : ?>
				<tr>
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $row['time'] ) ); ?></td>
					<td><code><?php echo esc_html( $row['tool'] ); ?></code></td>
					<td><?php echo esc_html( $row['grant'] ); ?></td>
					<td><code style="word-break:break-all"><?php echo esc_html( $row['args'] ); ?></code></td>
					<td><?php echo $row['ok'] ? 'OK' : esc_html( 'Error: ' . $row['error'] ); ?></td>
					<td><?php echo (int) $row['ms']; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
			<p class="description"><?php echo count( $clients ); ?> registered OAuth client(s). Unused registrations are removed after a day.</p>
		</div>
		<?php
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'cdc_admin' );
		$op = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		switch ( $op ) {
			case 'settings':
				$redirects = array();
				foreach ( preg_split( '/\s+/', (string) wp_unslash( $_POST['extra_redirects'] ?? '' ) ) as $uri ) { // phpcs:ignore
					if ( '' !== $uri && wp_http_validate_url( $uri ) && 'https' === wp_parse_url( $uri, PHP_URL_SCHEME ) ) {
						$redirects[] = esc_url_raw( $uri );
					}
				}
				CDC_Settings::update( array(
					'enabled'          => ! empty( $_POST['enabled'] ),
					'file_scope'       => ( isset( $_POST['file_scope'] ) && 'full' === $_POST['file_scope'] ) ? 'full' : 'content',
					'allow_wp_cli'     => ! empty( $_POST['allow_wp_cli'] ),
					'allow_loopback'   => ! empty( $_POST['allow_loopback'] ),
					'wp_cli_path'      => sanitize_text_field( wp_unslash( $_POST['wp_cli_path'] ?? '' ) ),
					'allowed_user_ids' => array_map( 'intval', (array) ( $_POST['allowed_user_ids'] ?? array() ) ),
					'extra_redirects'  => $redirects,
				) );
				break;
			case 'revoke':
				CDC_Store::revoke_grant( sanitize_text_field( wp_unslash( $_POST['grant'] ?? '' ) ) );
				break;
			case 'revoke_all':
				CDC_Store::revoke_all();
				break;
			case 'personal':
				$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
				$token = CDC_Store::issue_personal( get_current_user_id(), '' !== $label ? $label : 'Personal token' );
				set_transient( 'cdc_new_token_' . get_current_user_id(), $token, 120 );
				break;
			case 'fix_htaccess':
				$fixed = CDC_Settings::fix_htaccess();
				if ( is_wp_error( $fixed ) ) {
					wp_die( esc_html( $fixed->get_error_message() ), 'CD Connect', array( 'back_link' => true ) );
				}
				break;
			case 'relock':
				CDC_Settings::update( array( 'locked_host' => CDC_Settings::current_host() ) );
				break;
		}
		wp_safe_redirect( self::page_url( array( 'updated' => 1 ) ) );
		exit;
	}
}
