<?php
/**
 * Uninstall handler for WP Smooth Moves.
 *
 * Runs when the user deletes the plugin from the WordPress admin
 * (NOT when they merely deactivate it). Cleans up every piece of
 * state the plugin wrote to the database + filesystem so the site
 * is left exactly as it was before WP Smooth Moves was installed.
 *
 * Removes:
 *   - wpsm_bg_progress_* transients (background-import progress per session)
 *   - wpsm_preserve_overrides option (per-site preserve-list overrides)
 *   - wp-content/uploads/wpsm_tmp/ entirely (session files, in-progress
 *     upload state files, fetched-from-URL temp archives, pre-import
 *     SQL backup files, .wpress extraction work area)
 *   - wp-content/uploads/wpsm_logs/ entirely (per-run import/export logs)
 *
 * Does NOT touch:
 *   - wp-content/uploads/wpsm_exports/ - the user's archive backups.
 *     Treated as user data; if they want those gone they can use the
 *     "Delete all" button on the Manage Exports panel before uninstalling.
 *   - any post, option, attachment, or table unrelated to this plugin
 *   - any of the imported site's files or DB rows
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/**
 * Drop every wpsm_bg_progress_* transient on the current site.
 * The session_id suffix is variable so we can't enumerate the keys
 * up front; query the options table for both the regular and
 * site-wide transient prefixes.
 */
function wpsm_uninstall_drop_transients() {
	global $wpdb;
	$prefixes = [ '_transient_wpsm_bg_progress_', '_transient_timeout_wpsm_bg_progress_' ];
	foreach ( $prefixes as $p ) {
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( $p ) . '%'
		) );
	}
	// Site-wide transients live in sitemeta on multisite, options on single-site.
	if ( is_multisite() ) {
		foreach ( [ '_site_transient_wpsm_bg_progress_', '_site_transient_timeout_wpsm_bg_progress_' ] as $sp ) {
			$wpdb->query( $wpdb->prepare(
				"DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s",
				$wpdb->esc_like( $sp ) . '%'
			) );
		}
	}
}

/**
 * Recursively delete WPSM_TMP_DIR contents and the directory itself.
 * Skips wpsm_exports/ deliberately - those are user backups.
 */
function wpsm_uninstall_rmrf( $dir ) {
	if ( ! is_dir( $dir ) ) return;
	$items = @scandir( $dir );
	if ( ! is_array( $items ) ) return;
	foreach ( $items as $item ) {
		if ( $item === '.' || $item === '..' ) continue;
		$path = $dir . '/' . $item;
		if ( is_dir( $path ) ) {
			wpsm_uninstall_rmrf( $path );
		} else {
			@unlink( $path );
		}
	}
	@rmdir( $dir );
}

$tmp_dir = WP_CONTENT_DIR . '/uploads/wpsm_tmp';
$log_dir = WP_CONTENT_DIR . '/uploads/wpsm_logs';

wpsm_uninstall_drop_transients();
delete_option( 'wpsm_preserve_overrides' );
wpsm_uninstall_rmrf( $tmp_dir );
wpsm_uninstall_rmrf( $log_dir );

if ( is_multisite() ) {
	$sites = get_sites( [ 'fields' => 'ids', 'number' => 0 ] );
	foreach ( $sites as $site_id ) {
		switch_to_blog( $site_id );
		wpsm_uninstall_drop_transients();
		delete_option( 'wpsm_preserve_overrides' );
		// wpsm_tmp lives in WP_CONTENT_DIR (shared), already cleaned above.
		restore_current_blog();
	}
}
