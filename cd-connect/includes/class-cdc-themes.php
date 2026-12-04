<?php
/**
 * Draft themes: copy the live theme, edit the copy, preview it with a secret link,
 * then publish it over the live theme (with a full backup) once approved.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CDC_Themes {

	const SUFFIX      = '-cdc-draft';
	const KEY_OPTION  = 'cdc_preview_key';
	const COOKIE      = 'cdc_preview';
	const INDEX       = 'cdc_theme_backups';

	private static $previewing = false;

	public static function init() {
		self::maybe_preview();
	}

	public static function preview_key() {
		$key = get_option( self::KEY_OPTION );
		if ( ! $key ) {
			$key = bin2hex( random_bytes( 16 ) );
			update_option( self::KEY_OPTION, $key, false );
		}
		return $key;
	}

	public static function live_slug() {
		$slug = get_option( 'stylesheet' );
		// While previewing, report the real live theme rather than the draft.
		return self::SUFFIX === substr( $slug, -strlen( self::SUFFIX ) ) ? substr( $slug, 0, -strlen( self::SUFFIX ) ) : $slug;
	}

	public static function draft_slug() {
		return self::live_slug() . self::SUFFIX;
	}

	public static function theme_dir( $slug ) {
		return wp_normalize_path( get_theme_root( $slug ) . '/' . $slug );
	}

	/** Switch the theme for this request when a valid preview key is present (query string or cookie). */
	private static function maybe_preview() {
		// phpcs:disable WordPress.Security.NonceVerification
		$from_query = isset( $_GET['cdc_preview'] ) ? sanitize_text_field( wp_unslash( $_GET['cdc_preview'] ) ) : null;
		if ( '0' === $from_query ) {
			setcookie( self::COOKIE, '', time() - 3600, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true );
			return;
		}
		$key = $from_query ?: ( isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '' );
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		// phpcs:enable
		// Only the public front end is previewed; wp-admin, REST and login keep the live theme.
		if ( '' === $key || is_admin() || false !== strpos( $uri, '/wp-json/' ) || false !== strpos( $uri, 'rest_route=' ) || false !== strpos( $uri, 'wp-login.php' ) ) {
			return;
		}
		$stored = get_option( self::KEY_OPTION );
		if ( ! $stored || ! hash_equals( $stored, $key ) ) {
			return;
		}
		$draft = self::draft_slug();
		if ( ! is_dir( self::theme_dir( $draft ) ) ) {
			return;
		}
		if ( $from_query && ! headers_sent() ) {
			setcookie( self::COOKIE, $key, time() + HOUR_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true );
		}
		self::$previewing = true;
		$is_child         = get_option( 'template' ) !== get_option( 'stylesheet' );
		add_filter( 'pre_option_stylesheet', function () use ( $draft ) {
			return $draft;
		} );
		if ( ! $is_child ) {
			add_filter( 'pre_option_template', function () use ( $draft ) {
				return $draft;
			} );
		}
		add_action( 'send_headers', function () {
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow' );
		} );
		add_action( 'wp_footer', array( __CLASS__, 'preview_badge' ) );
	}

	public static function preview_badge() {
		echo '<div style="position:fixed;bottom:12px;left:12px;z-index:999999;background:#1d1d1b;color:#fff;font:13px/1.4 sans-serif;padding:6px 10px;border-radius:6px">Draft theme preview &middot; <a style="color:#fff" href="' . esc_url( add_query_arg( 'cdc_preview', '0' ) ) . '">exit</a></div>';
	}

	public static function preview_url( $path = '/' ) {
		return add_query_arg( 'cdc_preview', self::preview_key(), home_url( $path ?: '/' ) );
	}

	public static function status() {
		$draft = self::draft_slug();
		$dir   = self::theme_dir( $draft );
		return array(
			'live_theme'  => self::live_slug(),
			'draft_theme' => is_dir( $dir ) ? $draft : null,
			'draft_path'  => is_dir( $dir ) ? CDC_Files::relative( $dir ) : null,
		);
	}

	public static function create_draft( $overwrite ) {
		$live  = self::live_slug();
		$draft = self::draft_slug();
		$src   = self::theme_dir( $live );
		$dst   = self::theme_dir( $draft );
		if ( is_dir( $dst ) ) {
			if ( ! $overwrite ) {
				return new WP_Error( 'exists', 'A draft already exists at ' . CDC_Files::relative( $dst ) . '. Keep editing it, or pass overwrite=true to start over from the live theme.' );
			}
			CDC_Files::delete_dir( $dst );
		}
		if ( ! CDC_Files::copy_dir( $src, $dst ) ) {
			return new WP_Error( 'copy_failed', 'Could not copy the live theme (check folder permissions).' );
		}
		$style = $dst . '/style.css';
		if ( is_file( $style ) ) {
			$css = (string) file_get_contents( $style ); // phpcs:ignore
			$css = preg_replace( '/^(\s*\*?\s*Theme Name:\s*)(.+)$/mi', '$1$2 (CD Draft)', $css, 1 );
			file_put_contents( $style, $css ); // phpcs:ignore
		}
		wp_clean_themes_cache();
		return array(
			'draft_theme' => $draft,
			'draft_path'  => CDC_Files::relative( $dst ),
			'preview_url' => self::preview_url(),
			'note'        => 'Edit files under ' . CDC_Files::relative( $dst ) . ', then share preview_url. Publish only after the user approves.',
		);
	}

	public static function delete_draft() {
		$dst = self::theme_dir( self::draft_slug() );
		if ( ! is_dir( $dst ) ) {
			return new WP_Error( 'missing', 'There is no draft theme.' );
		}
		CDC_Files::delete_dir( $dst );
		wp_clean_themes_cache();
		return array( 'deleted' => CDC_Files::relative( $dst ) );
	}

	/** Snapshot a whole theme folder into the backup area. */
	public static function backup_theme( $slug, $reason ) {
		$base = CDC_Files::ensure_backup_dir() . '/themes';
		$id   = gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 4 ) );
		if ( ! CDC_Files::copy_dir( self::theme_dir( $slug ), $base . '/' . $id ) ) {
			return new WP_Error( 'backup_failed', 'Could not back up the live theme, so nothing was changed.' );
		}
		$index = get_option( self::INDEX, array() );
		$index = is_array( $index ) ? $index : array();
		array_unshift( $index, array( 'id' => $id, 'theme' => $slug, 'reason' => $reason, 'time' => time() ) );
		foreach ( array_slice( $index, 10 ) as $old ) {
			CDC_Files::delete_dir( $base . '/' . $old['id'] );
		}
		update_option( self::INDEX, array_slice( $index, 0, 10 ), false );
		return $id;
	}

	/** Make $dst an exact mirror of $src (minus skipped folders). */
	private static function mirror( $src, $dst ) {
		foreach ( scandir( $dst ) as $name ) {
			if ( '.' === $name || '..' === $name || in_array( $name, CDC_Files::SKIP_DIRS, true ) ) {
				continue;
			}
			if ( ! file_exists( $src . '/' . $name ) ) {
				$full = $dst . '/' . $name;
				is_dir( $full ) ? CDC_Files::delete_dir( $full ) : @unlink( $full ); // phpcs:ignore
			}
		}
		return CDC_Files::copy_dir( $src, $dst );
	}

	public static function publish_draft() {
		$live  = self::live_slug();
		$draft = self::draft_slug();
		$src   = self::theme_dir( $draft );
		$dst   = self::theme_dir( $live );
		if ( ! is_dir( $src ) ) {
			return new WP_Error( 'missing', 'There is no draft theme to publish.' );
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( preg_match( '/\.php$/i', $file->getFilename() ) ) {
				$lint = CDC_Files::lint_php( (string) file_get_contents( $file->getPathname() ) ); // phpcs:ignore
				if ( is_wp_error( $lint ) ) {
					return new WP_Error( 'php_syntax', CDC_Files::relative( $file->getPathname() ) . ': ' . $lint->get_error_message() . ' Nothing was published.' );
				}
			}
		}
		$backup = self::backup_theme( $live, 'publish' );
		if ( is_wp_error( $backup ) ) {
			return $backup;
		}
		if ( ! self::mirror( $src, $dst ) ) {
			return new WP_Error( 'copy_failed', 'Copying the draft failed partway. Restore with restore_theme_backup backup_id=' . $backup );
		}
		$style = $dst . '/style.css';
		if ( is_file( $style ) ) {
			file_put_contents( $style, str_replace( ' (CD Draft)', '', (string) file_get_contents( $style ) ) ); // phpcs:ignore
		}
		self::after_theme_change();
		return array(
			'published'        => $live,
			'theme_backup_id'  => $backup,
			'draft_kept'       => CDC_Files::relative( $src ),
			'note'             => 'The draft is kept for further edits. Undo with restore_theme_backup.',
		);
	}

	public static function theme_backups() {
		$index = get_option( self::INDEX, array() );
		$out   = array();
		foreach ( (array) $index as $row ) {
			$out[] = array( 'backup_id' => $row['id'], 'theme' => $row['theme'], 'reason' => $row['reason'], 'time' => gmdate( 'c', $row['time'] ) );
		}
		return $out;
	}

	public static function restore_theme( $backup_id ) {
		foreach ( (array) get_option( self::INDEX, array() ) as $row ) {
			if ( $row['id'] === $backup_id ) {
				$src = CDC_Files::backup_dir() . '/themes/' . $row['id'];
				if ( ! is_dir( $src ) ) {
					return new WP_Error( 'missing', 'Backup folder is missing.' );
				}
				$safety = self::backup_theme( $row['theme'], 'before restore of ' . $backup_id );
				if ( is_wp_error( $safety ) ) {
					return $safety;
				}
				if ( ! self::mirror( $src, self::theme_dir( $row['theme'] ) ) ) {
					return new WP_Error( 'copy_failed', 'Restore failed partway.' );
				}
				self::after_theme_change();
				return array( 'restored' => $row['theme'], 'from' => $backup_id, 'safety_backup_id' => $safety );
			}
		}
		return new WP_Error( 'not_found', 'No theme backup with id ' . $backup_id );
	}

	private static function after_theme_change() {
		wp_clean_themes_cache();
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore
		}
		wp_cache_flush();
		do_action( 'cdc_theme_published' );
	}
}
