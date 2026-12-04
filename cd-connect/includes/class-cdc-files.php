<?php
/**
 * Sandboxed file access with automatic backups and PHP syntax checks.
 *
 * Paths are given relative to the WordPress root, e.g. "wp-content/themes/mytheme/style.css".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_Files {

	const BACKUP_INDEX   = 'cdc_backups';
	const BACKUP_KEEP    = 500;
	const MAX_READ_BYTES = 400000;
	const SKIP_DIRS      = array( '.git', 'node_modules', '.svn', 'cdc-backups' );

	public static function root() {
		return untrailingslashit( wp_normalize_path( realpath( ABSPATH ) ?: ABSPATH ) );
	}

	public static function backup_dir() {
		return untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . '/cdc-backups';
	}

	/** Roots the connector may touch. */
	public static function allowed_roots() {
		$content = untrailingslashit( wp_normalize_path( realpath( WP_CONTENT_DIR ) ?: WP_CONTENT_DIR ) );
		if ( 'full' === CDC_Settings::get( 'file_scope' ) ) {
			return array_unique( array( self::root(), $content ) );
		}
		return array( $content );
	}

	public static function relative( $abs ) {
		$abs  = wp_normalize_path( $abs );
		$root = self::root();
		if ( $abs === $root ) {
			return '.';
		}
		return 0 === strpos( $abs, $root . '/' ) ? substr( $abs, strlen( $root ) + 1 ) : $abs;
	}

	private static function inside( $path, $dir ) {
		return $path === $dir || 0 === strpos( $path, $dir . '/' );
	}

	/**
	 * Resolve a user-supplied path to an absolute path inside the allowed roots.
	 *
	 * @param string $path  Path relative to the WordPress root (or absolute).
	 * @param string $mode  'read', 'write' or 'delete'.
	 * @return string|WP_Error
	 */
	public static function resolve( $path, $mode = 'read' ) {
		$path = trim( wp_normalize_path( (string) $path ) );
		if ( '' === $path || false !== strpos( $path, "\0" ) ) {
			return new WP_Error( 'bad_path', 'A path is required.' );
		}
		$root = self::root();
		$abs  = ( '/' === $path[0] || preg_match( '#^[A-Za-z]:/#', $path ) ) ? $path : $root . '/' . $path;

		// Collapse . and .. without touching the disk.
		$parts = array();
		foreach ( explode( '/', $abs ) as $i => $seg ) {
			if ( '..' === $seg ) {
				if ( count( $parts ) <= 1 ) {
					return new WP_Error( 'bad_path', 'Path escapes the filesystem root.' );
				}
				array_pop( $parts );
			} elseif ( '.' !== $seg && ( '' !== $seg || 0 === $i ) ) {
				$parts[] = $seg;
			}
		}
		$abs = implode( '/', $parts );

		// Resolve symlinks on the deepest part that exists.
		$existing = $abs;
		$suffix   = '';
		while ( ! file_exists( $existing ) ) {
			$suffix   = '/' . basename( $existing ) . $suffix;
			$parent   = dirname( $existing );
			if ( $parent === $existing ) {
				break;
			}
			$existing = $parent;
		}
		$real = realpath( $existing );
		if ( false === $real ) {
			return new WP_Error( 'bad_path', 'Path not found.' );
		}
		$abs = untrailingslashit( wp_normalize_path( $real ) ) . $suffix;

		$ok = false;
		foreach ( self::allowed_roots() as $allowed ) {
			if ( self::inside( $abs, $allowed ) ) {
				$ok = true;
				break;
			}
		}
		if ( ! $ok ) {
			$scope = 'full' === CDC_Settings::get( 'file_scope' ) ? 'the WordPress install' : 'wp-content';
			return new WP_Error( 'outside_scope', 'Path is outside ' . $scope . ': ' . $path . '. Paths are relative to the WordPress root, e.g. wp-content/themes/<theme>/style.css.' );
		}
		if ( 'wp-config.php' === basename( $abs ) ) {
			return new WP_Error( 'protected', 'wp-config.php holds database credentials and is never available through the connector.' );
		}
		if ( 'read' !== $mode ) {
			$self = untrailingslashit( wp_normalize_path( realpath( CDC_DIR ) ?: CDC_DIR ) );
			if ( self::inside( $abs, $self ) ) {
				return new WP_Error( 'protected', 'The CD Connect plugin cannot modify itself.' );
			}
			if ( self::inside( $abs, self::backup_dir() ) ) {
				return new WP_Error( 'protected', 'Backups are managed with restore_backup, not edited directly.' );
			}
		}
		return $abs;
	}

	public static function is_binary( $sample ) {
		return false !== strpos( $sample, "\0" );
	}

	/* ----- Listing and search ------------------------------------------- */

	public static function list_dir( $path, $depth, $limit = 1500 ) {
		$abs = self::resolve( $path, 'read' );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( ! is_dir( $abs ) ) {
			return new WP_Error( 'not_dir', 'Not a directory: ' . $path );
		}
		$out       = array();
		$truncated = false;
		self::walk_list( $abs, 1, max( 1, min( 6, (int) $depth ) ), $out, $limit, $truncated );
		return array( 'path' => self::relative( $abs ), 'entries' => $out, 'truncated' => $truncated );
	}

	private static function walk_list( $dir, $level, $depth, array &$out, $limit, &$truncated ) {
		$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $items ) {
			return;
		}
		foreach ( $items as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( count( $out ) >= $limit ) {
				$truncated = true;
				return;
			}
			$full   = $dir . '/' . $name;
			$is_dir = is_dir( $full );
			$entry  = array( 'path' => self::relative( $full ), 'type' => $is_dir ? 'dir' : 'file' );
			if ( ! $is_dir ) {
				$entry['size'] = @filesize( $full ); // phpcs:ignore
			}
			$entry['modified'] = gmdate( 'c', (int) @filemtime( $full ) ); // phpcs:ignore
			$out[]             = $entry;
			if ( $is_dir && $level < $depth && ! in_array( $name, self::SKIP_DIRS, true ) && ! is_link( $full ) ) {
				self::walk_list( $full, $level + 1, $depth, $out, $limit, $truncated );
			}
		}
	}

	public static function search( $path, $query, $regex, $glob, $max ) {
		$abs = self::resolve( $path, 'read' );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( $regex ) {
			$pattern = '~' . str_replace( '~', '\~', $query ) . '~u';
			if ( false === @preg_match( $pattern, '' ) ) { // phpcs:ignore
				return new WP_Error( 'bad_regex', 'Invalid regular expression.' );
			}
		}
		$results  = array();
		$scanned  = 0;
		$deadline = microtime( true ) + 20;
		$stack    = array( $abs );
		$stopped  = '';
		while ( $stack ) {
			$current = array_pop( $stack );
			$files   = is_dir( $current ) ? ( @scandir( $current ) ?: array() ) : array( '' ); // phpcs:ignore
			foreach ( $files as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$full = '' === $name ? $current : $current . '/' . $name;
				if ( '' !== $name && is_dir( $full ) ) {
					if ( ! in_array( $name, self::SKIP_DIRS, true ) && ! is_link( $full ) ) {
						$stack[] = $full;
					}
					continue;
				}
				if ( $glob && ! fnmatch( $glob, basename( $full ) ) ) {
					continue;
				}
				$size = @filesize( $full ); // phpcs:ignore
				if ( ! $size || $size > 2000000 ) {
					continue;
				}
				if ( ++$scanned > 30000 || microtime( true ) > $deadline ) {
					$stopped = 'Search stopped early (time or file limit). Narrow the path or glob.';
					break 2;
				}
				$content = @file_get_contents( $full ); // phpcs:ignore
				if ( false === $content || self::is_binary( substr( $content, 0, 1024 ) ) ) {
					continue;
				}
				$hit = $regex ? preg_match( $pattern, $content ) : ( false !== stripos( $content, $query ) );
				if ( ! $hit ) {
					continue;
				}
				foreach ( preg_split( '/\r\n|\n|\r/', $content ) as $n => $line ) {
					$match = $regex ? preg_match( $pattern, $line ) : ( false !== stripos( $line, $query ) );
					if ( $match ) {
						$results[] = self::relative( $full ) . ':' . ( $n + 1 ) . ': ' . mb_substr( trim( $line ), 0, 300 );
						if ( count( $results ) >= $max ) {
							$stopped = 'Reached max_results (' . $max . ').';
							break 3;
						}
					}
				}
			}
		}
		return array( 'matches' => $results, 'files_scanned' => $scanned, 'note' => $stopped );
	}

	/* ----- Read / write ------------------------------------------------- */

	public static function read( $path, $offset, $limit ) {
		$abs = self::resolve( $path, 'read' );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( ! is_file( $abs ) ) {
			return new WP_Error( 'not_found', 'File not found: ' . $path );
		}
		$size = filesize( $abs );
		$fh   = fopen( $abs, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$head = fread( $fh, 1024 ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore
		if ( self::is_binary( (string) $head ) ) {
			return new WP_Error( 'binary', 'Binary file (' . $size . ' bytes, ' . wp_check_filetype( $abs )['type'] . '); not shown.' );
		}
		if ( $size > 20000000 ) {
			return new WP_Error( 'too_big', 'File is too large to read (' . $size . ' bytes).' );
		}
		$lines = preg_split( '/(?<=\n)/', (string) file_get_contents( $abs ) ); // phpcs:ignore
		$total = count( $lines );
		$start = max( 1, (int) $offset );
		$slice = array_slice( $lines, $start - 1, $limit > 0 ? (int) $limit : null );
		$text  = implode( '', $slice );
		$note  = '';
		if ( strlen( $text ) > self::MAX_READ_BYTES ) {
			$text = substr( $text, 0, self::MAX_READ_BYTES );
			$note = ' Output cut at ' . self::MAX_READ_BYTES . ' bytes; use offset/limit to read the rest.';
		}
		$end = $start + count( $slice ) - 1;
		return array(
			'header'  => self::relative( $abs ) . " ({$total} lines, {$size} bytes; showing lines {$start}-{$end}).{$note}",
			'content' => $text,
		);
	}

	/** Check PHP syntax without running the code. */
	public static function lint_php( $code ) {
		try {
			token_get_all( $code, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			return new WP_Error( 'php_syntax', 'PHP syntax error on line ' . $e->getLine() . ': ' . $e->getMessage() . '. The file was not saved.' );
		}
		return true;
	}

	public static function write( $path, $content, $action = 'write' ) {
		$abs = self::resolve( $path, 'write' );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( is_dir( $abs ) ) {
			return new WP_Error( 'is_dir', 'That path is a directory.' );
		}
		if ( preg_match( '/\.(php|phtml|inc)$/i', $abs ) ) {
			$lint = self::lint_php( $content );
			if ( is_wp_error( $lint ) ) {
				return $lint;
			}
		}
		$backup = null;
		if ( file_exists( $abs ) ) {
			$backup = self::backup( $abs, $action );
			if ( is_wp_error( $backup ) ) {
				return $backup;
			}
		} elseif ( ! wp_mkdir_p( dirname( $abs ) ) ) {
			return new WP_Error( 'mkdir_failed', 'Could not create folder ' . self::relative( dirname( $abs ) ) );
		}
		if ( false === file_put_contents( $abs, $content, LOCK_EX ) ) { // phpcs:ignore
			return new WP_Error( 'write_failed', 'Could not write ' . self::relative( $abs ) . ' (check file permissions).' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $abs, true ); // phpcs:ignore
		}
		return array(
			'path'      => self::relative( $abs ),
			'bytes'     => strlen( $content ),
			'backup_id' => $backup,
			'created'   => null === $backup,
		);
	}

	public static function edit( $path, $old, $new, $replace_all ) {
		$abs = self::resolve( $path, 'write' );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( ! is_file( $abs ) ) {
			return new WP_Error( 'not_found', 'File not found: ' . $path );
		}
		if ( '' === $old ) {
			return new WP_Error( 'bad_args', 'old_string must not be empty.' );
		}
		$content = (string) file_get_contents( $abs ); // phpcs:ignore
		$count   = substr_count( $content, $old );
		if ( 0 === $count ) {
			return new WP_Error( 'no_match', 'old_string was not found in ' . $path . '. Read the file again and copy the text exactly, including whitespace.' );
		}
		if ( $count > 1 && ! $replace_all ) {
			return new WP_Error( 'ambiguous', 'old_string appears ' . $count . ' times. Add surrounding text to make it unique, or set replace_all.' );
		}
		$updated = $replace_all ? str_replace( $old, $new, $content ) : self::replace_once( $content, $old, $new );
		$result  = self::write( $path, $updated, 'edit' );
		if ( ! is_wp_error( $result ) ) {
			$result['replacements'] = $replace_all ? $count : 1;
		}
		return $result;
	}

	private static function replace_once( $haystack, $needle, $replacement ) {
		$pos = strpos( $haystack, $needle );
		return substr_replace( $haystack, $replacement, $pos, strlen( $needle ) );
	}

	public static function delete( $path ) {
		$abs = self::resolve( $path, 'delete' );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( ! is_file( $abs ) ) {
			return new WP_Error( 'not_found', 'Only single files can be deleted: ' . $path );
		}
		$backup = self::backup( $abs, 'delete' );
		if ( is_wp_error( $backup ) ) {
			return $backup;
		}
		if ( ! @unlink( $abs ) ) { // phpcs:ignore
			return new WP_Error( 'delete_failed', 'Could not delete ' . $path );
		}
		return array( 'deleted' => self::relative( $abs ), 'backup_id' => $backup );
	}

	/* ----- Backups ------------------------------------------------------ */

	public static function ensure_backup_dir() {
		$dir = self::backup_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
			file_put_contents( $dir . '/web.config', '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>' ); // phpcs:ignore
		}
		return $dir;
	}

	/** Copy a file into the backup folder. Returns the backup id. */
	public static function backup( $abs, $action ) {
		$dir = self::ensure_backup_dir() . '/files';
		wp_mkdir_p( $dir );
		$id   = gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 6 ) );
		// The .bak suffix keeps PHP backups from ever being executed by the web server.
		$file = $id . '__' . preg_replace( '/[^A-Za-z0-9._-]+/', '_', basename( $abs ) ) . '.bak';
		if ( ! @copy( $abs, $dir . '/' . $file ) ) { // phpcs:ignore
			return new WP_Error( 'backup_failed', 'Could not back up ' . self::relative( $abs ) . ' before changing it, so nothing was changed.' );
		}
		$index = get_option( self::BACKUP_INDEX, array() );
		$index = is_array( $index ) ? $index : array();
		array_unshift( $index, array(
			'id'     => $id,
			'path'   => self::relative( $abs ),
			'file'   => $file,
			'size'   => filesize( $abs ),
			'action' => $action,
			'time'   => time(),
		) );
		foreach ( array_slice( $index, self::BACKUP_KEEP ) as $old ) {
			@unlink( $dir . '/' . $old['file'] ); // phpcs:ignore
		}
		update_option( self::BACKUP_INDEX, array_slice( $index, 0, self::BACKUP_KEEP ), false );
		return $id;
	}

	public static function backups( $path = '' ) {
		$index = get_option( self::BACKUP_INDEX, array() );
		$index = is_array( $index ) ? $index : array();
		$out   = array();
		foreach ( $index as $row ) {
			if ( '' === $path || false !== strpos( $row['path'], $path ) ) {
				$out[] = array(
					'backup_id' => $row['id'],
					'path'      => $row['path'],
					'action'    => $row['action'],
					'size'      => $row['size'],
					'time'      => gmdate( 'c', $row['time'] ),
				);
			}
		}
		return array_slice( $out, 0, 100 );
	}

	public static function restore( $backup_id ) {
		$index = get_option( self::BACKUP_INDEX, array() );
		foreach ( (array) $index as $row ) {
			if ( $row['id'] === $backup_id ) {
				$content = @file_get_contents( self::backup_dir() . '/files/' . $row['file'] ); // phpcs:ignore
				if ( false === $content ) {
					return new WP_Error( 'missing', 'The backup file is missing.' );
				}
				$result = self::write( $row['path'], $content, 'restore' );
				if ( ! is_wp_error( $result ) ) {
					$result['restored_from'] = $backup_id;
				}
				return $result;
			}
		}
		return new WP_Error( 'not_found', 'No backup with id ' . $backup_id );
	}

	/* ----- Directory helpers (used by draft themes) ---------------------- */

	public static function copy_dir( $from, $to ) {
		if ( ! wp_mkdir_p( $to ) ) {
			return false;
		}
		foreach ( scandir( $from ) as $name ) {
			if ( '.' === $name || '..' === $name || in_array( $name, self::SKIP_DIRS, true ) ) {
				continue;
			}
			$src = $from . '/' . $name;
			$dst = $to . '/' . $name;
			if ( is_dir( $src ) && ! is_link( $src ) ) {
				if ( ! self::copy_dir( $src, $dst ) ) {
					return false;
				}
			} elseif ( is_file( $src ) && ! @copy( $src, $dst ) ) { // phpcs:ignore
				return false;
			}
		}
		return true;
	}

	/** Delete a directory tree. Refuses anything outside wp-content. */
	public static function delete_dir( $dir ) {
		$dir     = wp_normalize_path( $dir );
		$content = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		if ( 0 !== strpos( $dir, $content . '/' ) || ! is_dir( $dir ) ) {
			return false;
		}
		foreach ( scandir( $dir ) as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$full = $dir . '/' . $name;
			if ( is_dir( $full ) && ! is_link( $full ) ) {
				self::delete_dir( $full );
			} else {
				@unlink( $full ); // phpcs:ignore
			}
		}
		return @rmdir( $dir ); // phpcs:ignore
	}
}
