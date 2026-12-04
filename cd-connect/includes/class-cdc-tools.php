<?php
/**
 * The tools Claude can call.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_Tools {

	const MAX_OUTPUT = 200000;

	/** Tool definitions in MCP format, plus the handler for each. */
	public static function definitions() {
		$path_note = 'Path relative to the WordPress root, e.g. "wp-content/themes/<theme>/style.css".';
		$tools     = array(
			'site_info'             => array(
				'description' => 'Overview of the site: WordPress and PHP versions, active theme (and draft theme if any), active plugins, permalinks, WP-CLI availability and the file scope the connector allows. Run this first.',
				'read_only'   => true,
				'props'       => array(),
			),
			'list_files'            => array(
				'description' => 'List files and folders. Folders like node_modules and .git are listed but not entered.',
				'read_only'   => true,
				'props'       => array(
					'path'  => array( 'type' => 'string', 'description' => $path_note . ' Defaults to wp-content.' ),
					'depth' => array( 'type' => 'integer', 'description' => 'How many levels to descend (1-6, default 2).' ),
				),
			),
			'read_file'             => array(
				'description' => 'Read a text file. Large files can be read in parts with offset and limit (line numbers, 1-based).',
				'read_only'   => true,
				'props'       => array(
					'path'   => array( 'type' => 'string', 'description' => $path_note ),
					'offset' => array( 'type' => 'integer', 'description' => 'First line to return (default 1).' ),
					'limit'  => array( 'type' => 'integer', 'description' => 'Number of lines to return (default all).' ),
				),
				'required'    => array( 'path' ),
			),
			'search_files'          => array(
				'description' => 'Search file contents under a folder (case-insensitive text, or a PCRE regex). Returns path:line: text.',
				'read_only'   => true,
				'props'       => array(
					'query'       => array( 'type' => 'string', 'description' => 'Text or regex to find.' ),
					'path'        => array( 'type' => 'string', 'description' => $path_note . ' Defaults to the active theme folder.' ),
					'regex'       => array( 'type' => 'boolean', 'description' => 'Treat query as a regular expression.' ),
					'glob'        => array( 'type' => 'string', 'description' => 'Only files whose name matches, e.g. "*.php".' ),
					'max_results' => array( 'type' => 'integer', 'description' => 'Default 100, max 500.' ),
				),
				'required'    => array( 'query' ),
			),
			'write_file'            => array(
				'description' => 'Create or overwrite a file. The previous version is backed up first (see list_backups / restore_backup) and PHP files are syntax-checked before saving; a file with a syntax error is not saved. Prefer edit_file for small changes. For theme work, edit the draft theme (create_draft_theme) rather than the live one.',
				'props'       => array(
					'path'    => array( 'type' => 'string', 'description' => $path_note ),
					'content' => array( 'type' => 'string', 'description' => 'Full new file contents.' ),
				),
				'required'    => array( 'path', 'content' ),
			),
			'edit_file'             => array(
				'description' => 'Replace an exact piece of text in a file. old_string must match exactly once unless replace_all is set. Backed up and syntax-checked like write_file.',
				'props'       => array(
					'path'        => array( 'type' => 'string', 'description' => $path_note ),
					'old_string'  => array( 'type' => 'string', 'description' => 'Exact text to replace, including whitespace.' ),
					'new_string'  => array( 'type' => 'string', 'description' => 'Replacement text.' ),
					'replace_all' => array( 'type' => 'boolean', 'description' => 'Replace every occurrence.' ),
				),
				'required'    => array( 'path', 'old_string', 'new_string' ),
			),
			'delete_file'           => array(
				'description' => 'Delete one file (backed up first, so it can be restored).',
				'destructive' => true,
				'props'       => array( 'path' => array( 'type' => 'string', 'description' => $path_note ) ),
				'required'    => array( 'path' ),
			),
			'list_backups'          => array(
				'description' => 'List automatic file backups made before writes, edits and deletes (newest first).',
				'read_only'   => true,
				'props'       => array( 'path' => array( 'type' => 'string', 'description' => 'Only backups whose path contains this text.' ) ),
			),
			'restore_backup'        => array(
				'description' => 'Put a backed-up file version back in place. The current version is backed up first.',
				'props'       => array( 'backup_id' => array( 'type' => 'string' ) ),
				'required'    => array( 'backup_id' ),
			),
			'rest_get'              => array(
				'description' => 'Read from the WordPress REST API as the connected administrator, without HTTP overhead. Example routes: /wp/v2/pages, /wp/v2/posts/123, /wp/v2/settings, /wp/v2/plugins, /wp/v2/media, /wp/v2/templates. Use "/" to discover namespaces.',
				'read_only'   => true,
				'props'       => array(
					'route' => array( 'type' => 'string', 'description' => 'Route starting with /, e.g. /wp/v2/pages.' ),
					'query' => array( 'type' => 'object', 'description' => 'Query parameters, e.g. {"per_page": 20, "context": "edit"}.' ),
				),
				'required'    => array( 'route' ),
			),
			'rest_write'            => array(
				'description' => 'Create, update or delete through the WordPress REST API (POST, PUT, PATCH, DELETE). Prefer this over raw database changes: it runs WordPress and plugin hooks.',
				'destructive' => true,
				'props'       => array(
					'method' => array( 'type' => 'string', 'enum' => array( 'POST', 'PUT', 'PATCH', 'DELETE' ) ),
					'route'  => array( 'type' => 'string', 'description' => 'Route starting with /, e.g. /wp/v2/pages/42.' ),
					'body'   => array( 'type' => 'object', 'description' => 'JSON body, e.g. {"title": "About", "status": "draft"}.' ),
					'query'  => array( 'type' => 'object', 'description' => 'Query parameters, e.g. {"force": true}.' ),
				),
				'required'    => array( 'method', 'route' ),
			),
			'run_wp_cli'            => array(
				'description' => 'Run a WP-CLI command on the server, e.g. "plugin list", "option get blogname", "cache flush", "post list --post_type=page". The leading "wp" is optional. Only available when the host has WP-CLI and PHP may start processes.',
				'destructive' => true,
				'props'       => array(
					'command' => array( 'type' => 'string' ),
					'timeout' => array( 'type' => 'integer', 'description' => 'Seconds, default 60, max 300.' ),
				),
				'required'    => array( 'command' ),
			),
			'upload_media'          => array(
				'description' => 'Add an image or file to the Media Library from a public URL or base64 data. Returns the attachment id and URL.',
				'props'       => array(
					'url'         => array( 'type' => 'string', 'description' => 'Public http(s) URL to download.' ),
					'base64_data' => array( 'type' => 'string', 'description' => 'File contents as base64 (instead of url).' ),
					'filename'    => array( 'type' => 'string', 'description' => 'File name with extension (required with base64_data).' ),
					'title'       => array( 'type' => 'string' ),
					'alt_text'    => array( 'type' => 'string' ),
					'caption'     => array( 'type' => 'string' ),
					'post_id'     => array( 'type' => 'integer', 'description' => 'Attach to this post or page.' ),
				),
			),
			'get_page_html'         => array(
				'description' => 'Fetch a page of this site as a visitor sees it and return its HTML (cut to max_chars). Set preview=true to view it with the draft theme.',
				'read_only'   => true,
				'props'       => array(
					'path'      => array( 'type' => 'string', 'description' => 'Path on this site, e.g. "/" or "/about/".' ),
					'preview'   => array( 'type' => 'boolean' ),
					'max_chars' => array( 'type' => 'integer', 'description' => 'Default 60000.' ),
				),
				'required'    => array( 'path' ),
			),
			'audit_page'            => array(
				'description' => 'Quick SEO and accessibility check of a page on this site: status, load time, title, meta description, canonical, headings, images missing alt text, link counts, Open Graph tags, scripts and styles.',
				'read_only'   => true,
				'props'       => array(
					'path'    => array( 'type' => 'string', 'description' => 'Path on this site, e.g. "/".' ),
					'preview' => array( 'type' => 'boolean' ),
				),
				'required'    => array( 'path' ),
			),
			'create_draft_theme'    => array(
				'description' => 'Copy the live theme into a draft theme folder (<theme>-cdc-draft) for safe editing. Returns the draft folder and a private preview URL. Edit draft files with write_file/edit_file, show the user the preview, and publish only when they say so.',
				'props'       => array( 'overwrite' => array( 'type' => 'boolean', 'description' => 'Replace an existing draft with a fresh copy of the live theme.' ) ),
			),
			'get_preview_url'       => array(
				'description' => 'Private preview link that shows the draft theme. The link sets a one-hour cookie so the user can browse the whole site in preview.',
				'read_only'   => true,
				'props'       => array( 'path' => array( 'type' => 'string', 'description' => 'Page path, default "/".' ) ),
			),
			'publish_draft_theme'   => array(
				'description' => 'Copy the draft theme over the live theme. The live theme is fully backed up first (restore_theme_backup undoes it). Only call this after the user explicitly says to publish or go live.',
				'destructive' => true,
				'props'       => array( 'confirm' => array( 'type' => 'string', 'description' => 'Must be the word "publish".' ) ),
				'required'    => array( 'confirm' ),
			),
			'delete_draft_theme'    => array(
				'description' => 'Delete the draft theme folder.',
				'destructive' => true,
				'props'       => array(),
			),
			'list_theme_backups'    => array(
				'description' => 'List full live-theme snapshots taken before publishes and restores.',
				'read_only'   => true,
				'props'       => array(),
			),
			'restore_theme_backup'  => array(
				'description' => 'Restore the live theme from a snapshot (the current theme is snapshotted first).',
				'destructive' => true,
				'props'       => array( 'backup_id' => array( 'type' => 'string' ) ),
				'required'    => array( 'backup_id' ),
			),
		);
		if ( ! CDC_Settings::get( 'allow_wp_cli' ) ) {
			unset( $tools['run_wp_cli'] );
		}
		return $tools;
	}

	public static function mcp_list() {
		$out = array();
		foreach ( self::definitions() as $name => $def ) {
			$schema = array(
				'type'       => 'object',
				'properties' => empty( $def['props'] ) ? new stdClass() : $def['props'],
			);
			if ( ! empty( $def['required'] ) ) {
				$schema['required'] = $def['required'];
			}
			$read_only = ! empty( $def['read_only'] );
			$out[]     = array(
				'name'        => $name,
				'title'       => ucwords( str_replace( '_', ' ', $name ) ),
				'description' => $def['description'],
				'inputSchema' => $schema,
				'annotations' => array(
					'readOnlyHint'    => $read_only,
					'destructiveHint' => ! $read_only && ! empty( $def['destructive'] ),
					'openWorldHint'   => false,
				),
			);
		}
		return $out;
	}

	/**
	 * Run a tool. Returns string|array on success or WP_Error.
	 */
	public static function call( $name, array $args ) {
		$defs = self::definitions();
		if ( ! isset( $defs[ $name ] ) ) {
			return new WP_Error( 'unknown_tool', 'Unknown tool: ' . $name );
		}
		foreach ( isset( $defs[ $name ]['required'] ) ? $defs[ $name ]['required'] : array() as $req ) {
			if ( ! isset( $args[ $req ] ) ) {
				return new WP_Error( 'missing_argument', 'Missing required argument: ' . $req );
			}
		}
		$method = 'tool_' . $name;
		return self::$method( $args );
	}

	private static function arg( array $args, $key, $default = null ) {
		return isset( $args[ $key ] ) ? $args[ $key ] : $default;
	}

	/* ----- Site --------------------------------------------------------- */

	private static function tool_site_info() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active  = (array) get_option( 'active_plugins', array() );
		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			$plugins[] = array(
				'file'    => $file,
				'name'    => $data['Name'],
				'version' => $data['Version'],
				'active'  => in_array( $file, $active, true ) || is_plugin_active_for_network( $file ),
			);
		}
		$theme = wp_get_theme();
		return array(
			'name'             => get_bloginfo( 'name' ),
			'tagline'          => get_bloginfo( 'description' ),
			'home_url'         => home_url(),
			'site_url'         => site_url(),
			'admin_url'        => admin_url(),
			'wordpress'        => get_bloginfo( 'version' ),
			'php'              => PHP_VERSION,
			'multisite'        => is_multisite(),
			'language'         => get_locale(),
			'timezone'         => wp_timezone_string(),
			'permalinks'       => get_option( 'permalink_structure' ) ?: 'plain',
			'active_theme'     => array(
				'slug'        => $theme->get_stylesheet(),
				'name'        => $theme->get( 'Name' ),
				'version'     => $theme->get( 'Version' ),
				'parent'      => $theme->parent() ? $theme->get_template() : null,
				'block_theme' => function_exists( 'wp_is_block_theme' ) ? wp_is_block_theme() : false,
				'path'        => CDC_Files::relative( $theme->get_stylesheet_directory() ),
			),
			'draft_theme'      => CDC_Themes::status()['draft_theme'],
			'plugins'          => $plugins,
			'wp_cli'           => self::wp_cli_binary() ? 'available' : 'unavailable',
			'file_scope'       => 'full' === CDC_Settings::get( 'file_scope' ) ? 'whole WordPress install (except wp-config.php)' : 'wp-content only',
			'connector'        => 'CD Connect ' . CDC_VERSION,
			'connected_as'     => wp_get_current_user()->user_login,
		);
	}

	/* ----- Files -------------------------------------------------------- */

	private static function tool_list_files( $a ) {
		$path = self::arg( $a, 'path', CDC_Files::relative( WP_CONTENT_DIR ) );
		return CDC_Files::list_dir( $path, (int) self::arg( $a, 'depth', 2 ) );
	}

	private static function tool_read_file( $a ) {
		$r = CDC_Files::read( $a['path'], (int) self::arg( $a, 'offset', 1 ), (int) self::arg( $a, 'limit', 0 ) );
		return is_wp_error( $r ) ? $r : $r['header'] . "\n\n" . $r['content'];
	}

	private static function tool_search_files( $a ) {
		$path = self::arg( $a, 'path', CDC_Files::relative( get_stylesheet_directory() ) );
		$max  = max( 1, min( 500, (int) self::arg( $a, 'max_results', 100 ) ) );
		return CDC_Files::search( $path, (string) $a['query'], (bool) self::arg( $a, 'regex', false ), (string) self::arg( $a, 'glob', '' ), $max );
	}

	private static function tool_write_file( $a ) {
		return CDC_Files::write( $a['path'], (string) $a['content'] );
	}

	private static function tool_edit_file( $a ) {
		return CDC_Files::edit( $a['path'], (string) $a['old_string'], (string) $a['new_string'], (bool) self::arg( $a, 'replace_all', false ) );
	}

	private static function tool_delete_file( $a ) {
		return CDC_Files::delete( $a['path'] );
	}

	private static function tool_list_backups( $a ) {
		return CDC_Files::backups( (string) self::arg( $a, 'path', '' ) );
	}

	private static function tool_restore_backup( $a ) {
		return CDC_Files::restore( (string) $a['backup_id'] );
	}

	/* ----- REST --------------------------------------------------------- */

	private static function rest( $method, $route, $query, $body ) {
		$route = '/' . ltrim( (string) $route, '/' );
		if ( false !== strpos( $route, '?' ) ) {
			list( $route, $qs ) = explode( '?', $route, 2 );
			parse_str( $qs, $extra );
			$query = array_merge( $extra, (array) $query );
		}
		if ( 0 === strpos( $route, '/' . CDC_NS ) ) {
			return new WP_Error( 'blocked', 'The connector\'s own routes cannot be called through rest tools.' );
		}
		$request = new WP_REST_Request( $method, $route );
		if ( $query ) {
			$request->set_query_params( (array) $query );
		}
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
			$request->set_body_params( (array) $body );
		}
		$response = rest_do_request( $request );
		$server   = rest_get_server();
		$data     = $server->response_to_data( $response, ! empty( $query['_embed'] ) );
		$out      = array( 'status' => $response->get_status() );
		$headers  = $response->get_headers();
		foreach ( array( 'X-WP-Total', 'X-WP-TotalPages' ) as $h ) {
			if ( isset( $headers[ $h ] ) ) {
				$out[ strtolower( $h ) ] = $headers[ $h ];
			}
		}
		$out['data'] = $data;
		return $out;
	}

	private static function tool_rest_get( $a ) {
		return self::rest( 'GET', $a['route'], self::arg( $a, 'query', array() ), null );
	}

	private static function tool_rest_write( $a ) {
		$method = strtoupper( (string) $a['method'] );
		if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
			return new WP_Error( 'bad_method', 'method must be POST, PUT, PATCH or DELETE.' );
		}
		return self::rest( $method, $a['route'], self::arg( $a, 'query', array() ), self::arg( $a, 'body', null ) );
	}

	/* ----- WP-CLI ------------------------------------------------------- */

	private static function can_spawn() {
		if ( ! function_exists( 'proc_open' ) ) {
			return false;
		}
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		return ! in_array( 'proc_open', $disabled, true );
	}

	public static function wp_cli_binary() {
		static $found = null;
		if ( null !== $found ) {
			return $found;
		}
		$found = '';
		if ( ! self::can_spawn() ) {
			return $found;
		}
		$configured = (string) CDC_Settings::get( 'wp_cli_path' );
		if ( '' !== $configured ) {
			$found = is_file( $configured ) ? $configured : '';
			return $found;
		}
		$out = self::spawn( array( '/bin/sh', '-c', 'command -v wp' ), 10 );
		if ( 0 === $out['exit_code'] && '' !== trim( $out['stdout'] ) ) {
			$found = trim( strtok( $out['stdout'], "\n" ) );
		}
		return $found;
	}

	/** Split a command line into arguments, honouring quotes (no shell is involved). */
	public static function split_args( $command ) {
		$args  = array();
		$cur   = '';
		$quote = '';
		$has   = false;
		$len   = strlen( $command );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $command[ $i ];
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
				} elseif ( '\\' === $c && '"' === $quote && $i + 1 < $len && in_array( $command[ $i + 1 ], array( '"', '\\' ), true ) ) {
					$cur .= $command[ ++$i ];
				} else {
					$cur .= $c;
				}
			} elseif ( '"' === $c || "'" === $c ) {
				$quote = $c;
				$has   = true;
			} elseif ( ctype_space( $c ) ) {
				if ( $has ) {
					$args[] = $cur;
				}
				$cur = '';
				$has = false;
			} elseif ( '\\' === $c && $i + 1 < $len ) {
				$cur .= $command[ ++$i ];
				$has  = true;
			} else {
				$cur .= $c;
				$has  = true;
			}
		}
		if ( '' !== $quote ) {
			return new WP_Error( 'bad_command', 'Unclosed quote in command.' );
		}
		if ( $has ) {
			$args[] = $cur;
		}
		return $args;
	}

	private static function spawn( array $cmd, $timeout ) {
		$pipes = array();
		$proc  = proc_open( $cmd, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, ABSPATH ); // phpcs:ignore
		if ( ! is_resource( $proc ) ) {
			return array( 'exit_code' => -1, 'stdout' => '', 'stderr' => 'Could not start process.' );
		}
		fclose( $pipes[0] ); // phpcs:ignore
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		$stdout   = '';
		$stderr   = '';
		$deadline = microtime( true ) + $timeout;
		$timed    = false;
		while ( true ) {
			$read   = array( $pipes[1], $pipes[2] );
			$write  = null;
			$except = null;
			if ( false === @stream_select( $read, $write, $except, 0, 200000 ) ) { // phpcs:ignore
				break;
			}
			foreach ( $read as $pipe ) {
				$chunk = fread( $pipe, 65536 ); // phpcs:ignore
				if ( $pipe === $pipes[1] ) {
					$stdout .= $chunk;
				} else {
					$stderr .= $chunk;
				}
			}
			$status = proc_get_status( $proc );
			if ( ! $status['running'] ) {
				$stdout .= stream_get_contents( $pipes[1] );
				$stderr .= stream_get_contents( $pipes[2] );
				$code    = $status['exitcode'];
				break;
			}
			if ( microtime( true ) > $deadline ) {
				proc_terminate( $proc, 9 );
				$timed = true;
				$code  = -1;
				break;
			}
		}
		fclose( $pipes[1] ); // phpcs:ignore
		fclose( $pipes[2] ); // phpcs:ignore
		proc_close( $proc );
		return array( 'exit_code' => isset( $code ) ? $code : -1, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => $timed );
	}

	private static function tool_run_wp_cli( $a ) {
		$bin = self::wp_cli_binary();
		if ( '' === $bin ) {
			return new WP_Error( 'unavailable', 'WP-CLI is not available on this host (no "wp" binary found, or proc_open is disabled). Use rest_get / rest_write instead, or set the WP-CLI path in Settings > CD Connect.' );
		}
		$args = self::split_args( trim( (string) $a['command'] ) );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		if ( $args && 'wp' === $args[0] ) {
			array_shift( $args );
		}
		if ( ! $args ) {
			return new WP_Error( 'bad_command', 'Empty command.' );
		}
		foreach ( $args as $arg ) {
			if ( preg_match( '/^--(path|ssh|http|require|exec)(=|$)/', $arg ) ) {
				return new WP_Error( 'blocked', 'The ' . $arg . ' flag is not allowed.' );
			}
		}
		$cmd = preg_match( '/\.phar$/', $bin ) ? array( self::php_cli(), $bin ) : array( $bin );
		$cmd = array_merge( $cmd, $args, array( '--path=' . untrailingslashit( ABSPATH ), '--url=' . home_url(), '--no-color' ) );
		$out = self::spawn( $cmd, max( 5, min( 300, (int) self::arg( $a, 'timeout', 60 ) ) ) );
		$text = 'exit code: ' . $out['exit_code'] . ( $out['timed_out'] ? ' (timed out)' : '' ) . "\n";
		if ( '' !== $out['stdout'] ) {
			$text .= "\n" . $out['stdout'];
		}
		if ( '' !== trim( $out['stderr'] ) ) {
			$text .= "\n[stderr]\n" . $out['stderr'];
		}
		return 0 === $out['exit_code'] ? $text : new WP_Error( 'wp_cli_failed', $text );
	}

	private static function php_cli() {
		if ( defined( 'PHP_BINDIR' ) && is_file( PHP_BINDIR . '/php' ) ) {
			return PHP_BINDIR . '/php';
		}
		return 'php';
	}

	/* ----- Media -------------------------------------------------------- */

	private static function tool_upload_media( $a ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$url  = (string) self::arg( $a, 'url', '' );
		$data = (string) self::arg( $a, 'base64_data', '' );
		if ( '' !== $url ) {
			if ( ! wp_http_validate_url( $url ) ) {
				return new WP_Error( 'bad_url', 'url must be a public http(s) address.' );
			}
			$tmp = download_url( $url, 60 );
			if ( is_wp_error( $tmp ) ) {
				return $tmp;
			}
			$name = (string) self::arg( $a, 'filename', '' );
			$name = '' !== $name ? $name : basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		} elseif ( '' !== $data ) {
			$name = (string) self::arg( $a, 'filename', '' );
			if ( '' === $name ) {
				return new WP_Error( 'bad_args', 'filename is required with base64_data.' );
			}
			$bytes = base64_decode( preg_replace( '/^data:[^,]+,/', '', $data ), true );
			if ( false === $bytes ) {
				return new WP_Error( 'bad_args', 'base64_data is not valid base64.' );
			}
			$tmp = wp_tempnam( $name );
			file_put_contents( $tmp, $bytes ); // phpcs:ignore
		} else {
			return new WP_Error( 'bad_args', 'Give either url or base64_data.' );
		}
		$file = array( 'name' => sanitize_file_name( $name ), 'tmp_name' => $tmp );
		$id   = media_handle_sideload( $file, (int) self::arg( $a, 'post_id', 0 ), self::arg( $a, 'title', null ) );
		if ( is_wp_error( $id ) ) {
			@unlink( $tmp ); // phpcs:ignore
			return $id;
		}
		if ( null !== self::arg( $a, 'alt_text' ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $a['alt_text'] ) );
		}
		if ( null !== self::arg( $a, 'caption' ) ) {
			wp_update_post( array( 'ID' => $id, 'post_excerpt' => wp_kses_post( $a['caption'] ) ) );
		}
		return array(
			'id'        => $id,
			'url'       => wp_get_attachment_url( $id ),
			'mime_type' => get_post_mime_type( $id ),
			'edit_url'  => admin_url( 'post.php?post=' . $id . '&action=edit' ),
		);
	}

	/* ----- Pages -------------------------------------------------------- */

	private static function fetch_page( $path, $preview ) {
		$path = (string) $path;
		if ( preg_match( '#^https?://#i', $path ) ) {
			if ( wp_parse_url( $path, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
				return new WP_Error( 'other_host', 'Only pages on this site can be fetched.' );
			}
			$url = $path;
		} else {
			$url = home_url( '/' . ltrim( $path, '/' ) );
		}
		if ( $preview ) {
			$url = add_query_arg( 'cdc_preview', CDC_Themes::preview_key(), $url );
		}
		$start    = microtime( true );
		$response = wp_remote_get( $url, array( 'timeout' => 30, 'redirection' => 5, 'headers' => array( 'Cache-Control' => 'no-cache' ) ) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'fetch_failed', 'Could not load ' . $url . ' from the server itself: ' . $response->get_error_message() );
		}
		return array(
			'url'    => $url,
			'status' => wp_remote_retrieve_response_code( $response ),
			'ms'     => (int) round( ( microtime( true ) - $start ) * 1000 ),
			'html'   => (string) wp_remote_retrieve_body( $response ),
		);
	}

	private static function tool_get_page_html( $a ) {
		$page = self::fetch_page( $a['path'], (bool) self::arg( $a, 'preview', false ) );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$max  = max( 1000, (int) self::arg( $a, 'max_chars', 60000 ) );
		$html = $page['html'];
		$cut  = strlen( $html ) > $max;
		return 'HTTP ' . $page['status'] . ' ' . $page['url'] . ' (' . strlen( $html ) . ' bytes, ' . $page['ms'] . ' ms' . ( $cut ? ', showing first ' . $max : '' ) . ")\n\n" . ( $cut ? substr( $html, 0, $max ) : $html );
	}

	private static function tool_audit_page( $a ) {
		$page = self::fetch_page( $a['path'], (bool) self::arg( $a, 'preview', false ) );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $page['html'] );
		libxml_clear_errors();
		$xp   = new DOMXPath( $doc );
		$meta = function ( $query ) use ( $xp ) {
			$n = $xp->query( $query )->item( 0 );
			return $n ? trim( $n->getAttribute( 'content' ) ?: $n->getAttribute( 'href' ) ) : null;
		};
		$headings = array();
		foreach ( $xp->query( '//h1|//h2|//h3' ) as $h ) {
			$headings[] = strtoupper( $h->nodeName ) . ': ' . mb_substr( trim( preg_replace( '/\s+/', ' ', $h->textContent ) ), 0, 120 );
		}
		$missing_alt = array();
		$images      = $xp->query( '//img' );
		foreach ( $images as $img ) {
			if ( ! $img->hasAttribute( 'alt' ) ) {
				$missing_alt[] = $img->getAttribute( 'src' );
			}
		}
		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		$internal = 0;
		$external = 0;
		foreach ( $xp->query( '//a[@href]' ) as $link ) {
			$h = wp_parse_url( $link->getAttribute( 'href' ), PHP_URL_HOST );
			( ! $h || $h === $host ) ? $internal++ : $external++;
		}
		$og = array();
		foreach ( $xp->query( '//meta[starts-with(@property,"og:")]' ) as $m ) {
			$og[ $m->getAttribute( 'property' ) ] = $m->getAttribute( 'content' );
		}
		$title = $xp->query( '//title' )->item( 0 );
		$desc  = $meta( '//meta[@name="description"]' );
		$h1s   = $xp->query( '//h1' )->length;
		$notes = array();
		if ( ! $title || '' === trim( $title->textContent ) ) {
			$notes[] = 'Missing <title>.';
		}
		if ( ! $desc ) {
			$notes[] = 'Missing meta description.';
		}
		if ( 1 !== $h1s ) {
			$notes[] = 'Page has ' . $h1s . ' <h1> elements (1 is recommended).';
		}
		if ( $missing_alt ) {
			$notes[] = count( $missing_alt ) . ' image(s) without an alt attribute.';
		}
		if ( ! $xp->query( '//meta[@name="viewport"]' )->length ) {
			$notes[] = 'Missing viewport meta tag.';
		}
		return array(
			'url'                 => $page['url'],
			'status'              => $page['status'],
			'load_ms'             => $page['ms'],
			'html_bytes'          => strlen( $page['html'] ),
			'title'               => $title ? trim( $title->textContent ) : null,
			'meta_description'    => $desc,
			'canonical'           => $meta( '//link[@rel="canonical"]' ),
			'robots'              => $meta( '//meta[@name="robots"]' ),
			'lang'                => $doc->documentElement ? $xp->query( '//html' )->item( 0 )->getAttribute( 'lang' ) : null,
			'headings'            => array_slice( $headings, 0, 60 ),
			'images'              => $images->length,
			'images_missing_alt'  => array_slice( $missing_alt, 0, 30 ),
			'links_internal'      => $internal,
			'links_external'      => $external,
			'scripts'             => $xp->query( '//script[@src]' )->length,
			'inline_scripts'      => $xp->query( '//script[not(@src)]' )->length,
			'stylesheets'         => $xp->query( '//link[@rel="stylesheet"]' )->length,
			'open_graph'          => $og,
			'issues'              => $notes,
		);
	}

	/* ----- Draft themes ------------------------------------------------- */

	private static function tool_create_draft_theme( $a ) {
		return CDC_Themes::create_draft( (bool) self::arg( $a, 'overwrite', false ) );
	}

	private static function tool_get_preview_url( $a ) {
		$status = CDC_Themes::status();
		if ( ! $status['draft_theme'] ) {
			return new WP_Error( 'missing', 'There is no draft theme yet. Call create_draft_theme first.' );
		}
		return array( 'preview_url' => CDC_Themes::preview_url( (string) self::arg( $a, 'path', '/' ) ), 'exit_preview_url' => add_query_arg( 'cdc_preview', '0', home_url( '/' ) ) ) + $status;
	}

	private static function tool_publish_draft_theme( $a ) {
		if ( 'publish' !== $a['confirm'] ) {
			return new WP_Error( 'not_confirmed', 'Set confirm to "publish" once the user has approved going live.' );
		}
		return CDC_Themes::publish_draft();
	}

	private static function tool_delete_draft_theme() {
		return CDC_Themes::delete_draft();
	}

	private static function tool_list_theme_backups() {
		return CDC_Themes::theme_backups();
	}

	private static function tool_restore_theme_backup( $a ) {
		return CDC_Themes::restore_theme( (string) $a['backup_id'] );
	}
}
