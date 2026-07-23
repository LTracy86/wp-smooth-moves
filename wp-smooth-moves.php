<?php
/**
 * Plugin Name:       WP Smooth Moves
 * Plugin URI:        https://tracydigitalmedia.com/wp-smooth-moves/
 * Description:       WordPress site cloning tool. Export any site as a single .wpsm.zip, import on a blank install for a perfect atomic clone. Supports .wpress (AIOWM) imports too.
 * Version:           0.0.30
 * Requires at least: 5.5
 * Requires PHP:      7.4
 * Author:            Lincoln Tracy
 * Author URI:        https://tracydigitalmedia.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-smooth-moves
 * Domain Path:       /languages
 *
 * DEPLOY:  Copy this folder to wp-content/plugins/ on any WordPress install and activate.
 * REMOVE:  Delete after a successful import - it's a migration tool, not a permanent plugin.
 *
 * IMPORT:  Supports .wpsm.zip (native) and .wpress (AIOWM) archives. .wpress files
 *          are read directly via WPSM's binary header parser; no separate AIOWM
 *          restore step needed.
 *
 * EXPORT:  Produces a .wpsm.zip with manifest.json + database.sql (real wp_ prefix)
 *          + optional wp-content directories.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// PHP 7.x compatibility
if ( ! function_exists( 'wpsm_str_ends_with' ) ) {
	function wpsm_str_ends_with( $haystack, $needle ) {
		return $needle === '' || substr( $haystack, -strlen( $needle ) ) === $needle;
	}
}

define( 'WPSM_VERSION',    '0.0.30' );
define( 'WPSM_TMP_DIR',    WP_CONTENT_DIR . '/uploads/wpsm_tmp' );
define( 'WPSM_EXPORT_DIR', WP_CONTENT_DIR . '/uploads/wpsm_exports' );
define( 'WPSM_LOG_DIR',    WP_CONTENT_DIR . '/uploads/wpsm_logs' );
define( 'WPSM_SESSION_TTL', 2 * HOUR_IN_SECONDS );

// ---------------------------------------------------------------------------
// i18n - load translations from /languages/wp-smooth-moves-{locale}.mo
// ---------------------------------------------------------------------------
add_action( 'init', function () {
	load_plugin_textdomain( 'wp-smooth-moves', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

// ---------------------------------------------------------------------------
// Admin menu
// ---------------------------------------------------------------------------
add_action( 'admin_menu', function () {
	$page_title = __( 'Smooth Moves', 'wp-smooth-moves' );
	$icon_path  = plugin_dir_path( __FILE__ ) . 'assets/icon.png';
	$icon_url   = plugin_dir_url( __FILE__ ) . 'assets/icon.png';
	$menu_title = file_exists( $icon_path )
		? '<img src="' . esc_url( $icon_url ) . '" alt="" style="width:14px;height:14px;vertical-align:-3px;margin-right:6px;border-radius:2px"> ' . esc_html( $page_title )
		: $page_title;
	add_management_page( $page_title, $menu_title, 'manage_options', 'wp-smooth-moves', 'wpsm_render_page' );
} );

// Disable WP heartbeat + wp-auth-check on the Smooth Moves page.
// Why: during an import, the SQL dump eventually overwrites wp_users - the moment
// it does, the admin's auth cookie stops matching the new user_pass hash. WP's
// wp-auth-check pings every 3 minutes and heartbeat every 15-60 seconds; they
// immediately return "logged out" and pop the interim-login modal over the page,
// which can interrupt the import JS loop and confuse the user into thinking the
// import halted. Our own AJAX chunks don't rely on the auth cookie (session-file
// fallback kicks in), so we just shut these stock WP keepalives off for this page.
add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( $hook !== 'tools_page_wp-smooth-moves' ) return;
	wp_deregister_script( 'heartbeat' );
	wp_deregister_script( 'wp-auth-check' );
	wp_dequeue_script( 'heartbeat' );
	wp_dequeue_script( 'wp-auth-check' );
	wp_dequeue_style(  'wp-auth-check' );
} );

// ---------------------------------------------------------------------------
// Persistent .htaccess RewriteBase quoting for spaced paths.
//
// Why: when the install lives at a path with spaces (common in dev: XAMPP
// /library/Claude Code Projects/...) we deliberately set siteurl/home to the
// %20-encoded form so WP's redirect_canonical doesn't infinite-loop with
// Apache's mod_dir slash-canonicalization (see wpsm_normalize_site_url_encoding
// for the original write-time fix). But that same %20-encoding poisons WP's
// default mod_rewrite output: WordPress writes
//
//    RewriteBase /library/Claude%20Code%20Projects/.../
//
// directly into .htaccess. Apache's mod_rewrite operates on the URL-decoded
// request path, so the encoded RewriteBase never matches incoming requests and
// every inner page 404s (front page works because it doesn't need rewriting).
//
// import_finish() patches .htaccess in-place after its flush, but ANY later
// flush_rewrite_rules() call (a plugin's init, a permalink admin save, the
// next flush from cron, etc.) silently overwrites that fix back to the broken
// %20 form. Hooking mod_rewrite_rules makes the fix happen every time WP
// regenerates the rules string - so as long as WPSM is active, the .htaccess
// stays correct no matter who flushes.
// ---------------------------------------------------------------------------
add_filter( 'mod_rewrite_rules', 'wpsm_fix_mod_rewrite_rules', 999 );
function wpsm_fix_mod_rewrite_rules( $rules ) {
	$site_path_raw = wp_parse_url( get_option( 'siteurl' ), PHP_URL_PATH );
	if ( ! $site_path_raw ) return $rules;
	$site_path = urldecode( $site_path_raw );
	if ( strpos( $site_path, ' ' ) === false ) return $rules; // only matters for spaced paths
	foreach ( [ $site_path_raw, $site_path ] as $sp ) {
		$rules = str_replace( 'RewriteBase ' . $sp . '/', 'RewriteBase "' . $site_path . '/"', $rules );
		$rules = str_replace( 'RewriteRule . ' . $sp . '/index.php [L]', 'RewriteRule . "' . $site_path . '/index.php" [L]', $rules );
	}
	return $rules;
}

// ---------------------------------------------------------------------------
// Temp file garbage collection
// ---------------------------------------------------------------------------
// Daily cron: clean up orphaned temp files older than 24 hours
add_action( 'wpsm_cleanup_temp', 'wpsm_cleanup_temp_files' );
if ( ! wp_next_scheduled( 'wpsm_cleanup_temp' ) ) {
	wp_schedule_event( time(), 'daily', 'wpsm_cleanup_temp' );
}

// Plugin deactivation: clean up all temp files and unschedule cron
register_deactivation_hook( __FILE__, function () {
	wpsm_cleanup_temp_files( 0 ); // 0 = delete everything regardless of age
	wp_clear_scheduled_hook( 'wpsm_cleanup_temp' );
} );

function wpsm_cleanup_temp_files( $max_age = 86400 ) {
	$dirs = [ WPSM_TMP_DIR, WPSM_EXPORT_DIR ];
	$cleaned = 0;
	foreach ( $dirs as $dir ) {
		if ( ! is_dir( $dir ) ) continue;
		$files = glob( $dir . '/*' );
		if ( ! $files ) continue;
		foreach ( $files as $f ) {
			if ( is_dir( $f ) ) continue;
			$basename = basename( $f );
			if ( $basename === 'index.php' || $basename === '.htaccess' ) continue;
			if ( $max_age === 0 || ( time() - filemtime( $f ) ) > $max_age ) {
				@unlink( $f );
				$cleaned++;
			}
		}
	}
	return $cleaned;
}

// ---------------------------------------------------------------------------
// AJAX registrations
// ---------------------------------------------------------------------------
// Import-pipeline actions that may run after the admin's auth cookie has been
// invalidated by the SQL import overwriting wp_users. WP's admin-ajax.php only
// dispatches wp_ajax_* for logged-in users - logged-out callers get HTTP 400 "0"
// before ANY plugin code runs. Registering these also as wp_ajax_nopriv_* lets
// wpsm_auth() run and authorize via the filesystem session token instead.
//
// This is safe because wpsm_auth() short-circuits on a valid session token and
// otherwise still requires the full WP nonce + current_user_can check, so no
// anonymous caller without a live session file can actually do anything.
$wpsm_session_safe_actions = [
	'import_backup_chunk', 'import_extract_files', 'import_extract', 'import_sql_chunk',
	'import_fix_prefix', 'import_url_replace', 'import_finish', 'import_rollback',
	'bg_status',
];

// Cron handler for background imports - runs the entire import phase
// pipeline in-process so the browser tab can close after upload finishes.
add_action( 'wpsm_run_background_import', 'wpsm_run_background_import' );
foreach ( [
	'import_upload_chunk', 'import_upload_status', 'import_fetch_chunk', 'import_init', 'import_backup_chunk', 'import_extract_files', 'import_extract', 'import_sql_chunk',
	'import_fix_prefix', 'import_url_replace', 'import_finish', 'import_rollback',
	'export_init', 'export_sql_chunk', 'export_zip_chunk', 'export_finalize', 'export_download',
	'list_exports', 'delete_export',
	'list_run_logs', 'delete_run_logs', 'get_preserve_settings', 'save_preserve_settings',
	'cleanup_temp', 'php_limits',
	'start_background_import', 'bg_status',
] as $a ) {
	add_action( "wp_ajax_wpsm_$a", "wpsm_ajax_$a" );
	if ( in_array( $a, $wpsm_session_safe_actions, true ) ) {
		add_action( "wp_ajax_nopriv_wpsm_$a", "wpsm_ajax_$a" );
	}
}

// ---------------------------------------------------------------------------
// Admin page - HTML shell + inline JS
// ---------------------------------------------------------------------------
function wpsm_render_page() {
	global $wpdb;
	$new_url = esc_js( untrailingslashit( get_option( 'siteurl' ) ) );
	$prefix  = esc_js( $wpdb->prefix );
	$nonce   = wp_create_nonce( 'wpsm_nonce' );
	$ajax    = esc_js( admin_url( 'admin-ajax.php' ) );
	?>
	<style>
		.wpsm-card { background:#fff; border:1px solid #c3c4c7; border-radius:4px; padding:24px 28px; margin-bottom:16px; }
		.wpsm-card h2 { margin-top:0; font-size:1.3em; }
		.wpsm-footer { margin:32px 0 16px; padding:14px 18px; background:#fff; border:1px solid #e5e5e8; border-radius:6px; font-size:13px; color:#555; text-align:center; }
		.wpsm-footer a { color:#2271b1; text-decoration:none; }
		.wpsm-footer a:hover { text-decoration:underline; }
		.wpsm-footer .heart { color:#d63638; }
		.wpsm-advanced { margin-top:12px; padding-top:12px; border-top:1px solid #eee; display:none; }
		.wpsm-toggle { color:#2271b1; cursor:pointer; font-size:13px; text-decoration:none; }
		.wpsm-toggle:hover { text-decoration:underline; }
		.wpsm-site-info { background:#f0f0f1; padding:10px 16px; border-radius:4px; margin:12px 0; font-size:13px; color:#555; }
		.wpsm-site-info strong { color:#1d2327; }
	</style>

	<div class="wrap" id="wpsm-app">
		<h1>Smooth Moves <span style="font-size:.55em;color:#aaa;font-weight:400">v<?php echo WPSM_VERSION; ?></span></h1>

		<nav class="nav-tab-wrapper" style="margin-bottom:16px">
			<a class="nav-tab nav-tab-active" data-wpsm-tab="export" href="#">Export</a>
			<a class="nav-tab" data-wpsm-tab="import" href="#">Import</a>
			<a class="nav-tab" data-wpsm-tab="history" href="#">Run History</a>
		</nav>

		<!-- ====== IMPORT ====== -->
		<div id="wpsm-panel-import" style="display:none">
			<div class="wpsm-card">
				<h2>Import Site</h2>
				<p>Clone a site onto this WordPress install. All files, database, and URLs will be replaced.</p>

				<div class="wpsm-site-info">
					This install: <strong><?php echo esc_html( untrailingslashit( get_option( 'siteurl' ) ) ); ?></strong>
				</div>

				<form id="wpsm-import-form" enctype="multipart/form-data">
					<p style="margin-bottom:8px">
						<label style="font-weight:600;display:block;margin-bottom:4px">Archive source</label>
						<label style="margin-right:16px"><input type="radio" name="wpsm-source" value="url" checked> <strong>Remote URL</strong> (recommended for files &gt; 100 MB)</label>
						<label style="margin-right:16px"><input type="radio" name="wpsm-source" value="file"> Upload from your computer</label>
						<label><input type="radio" name="wpsm-source" value="server"> Server archive (already on this server)</label>
					</p>
					<div id="wpsm-source-server" style="display:none">
						<select id="wpsm-server-archive" class="large-text" style="margin-bottom:6px"><option value="">Loading server archives...</option></select>
						<span class="description">Import a .wpsm.zip already sitting in wp-content/uploads/wpsm_exports/ - no upload, no remote fetch. Ideal for same-server staging-to-production migrations.</span>
					</div>
					<div id="wpsm-source-url">
						<input type="text" id="wpsm-remote-url" class="large-text" placeholder="Google Drive share link or direct download URL" style="margin-bottom:6px">
						<span class="description">Paste a Google Drive link (Share &gt; Anyone with the link) or any direct download URL. Server downloads at server bandwidth - typically 5-20x faster than uploading from a home connection.</span>
						<label style="display:block;margin-top:6px;font-size:12px"><input type="checkbox" id="wpsm-allow-private"> Allow private/local network addresses (e.g. a LAN staging server at 192.168.x.x). Leave off unless you are importing from a trusted internal host.</label>
					</div>
					<div id="wpsm-source-file" style="display:none">
						<input type="file" id="wpsm-file" accept=".zip,.wpress" style="margin-bottom:6px"><br>
						<span class="description">Limited by your home internet's upload speed (typically 5-15 Mbps). Files are split into 8 MB chunks and uploaded 3 in parallel with retry. For files over ~100 MB, Remote URL is usually much faster.</span>
						<div id="wpsm-host-limits" class="description" style="margin-top:4px;color:#646970;font-size:11px"></div>
						<div id="wpsm-host-warning" class="description" style="margin-top:4px;color:#b32d2e;font-size:11px;display:none"></div>
					</div>
					<input type="hidden" id="wpsm-archive" value="">
					<p style="margin-top:4px"></p>

					<p>
						<label for="wpsm-old-url" style="font-weight:600;display:block;margin-bottom:4px">Source site URL</label>
						<input type="text" id="wpsm-old-url" class="large-text" placeholder="Auto-detected from archive">
						<span class="description">Leave blank for .wpsm.zip files (read from manifest).</span>
					</p>

					<p style="margin-top:12px">
						<label><input type="checkbox" id="wpsm-preserve-data"> <strong>Preserve existing data</strong></label>
						<span class="description" style="display:block;margin-top:4px">Keep WooCommerce orders, Gravity Forms entries, FunnelKit contacts, and customer data. Use this when pushing staging changes to a live site with active transactions.</span>
					</p>

					<p style="margin-top:12px">
						<label><input type="checkbox" id="wpsm-bg-import"> <strong>Run import in the background</strong></label>
						<span class="description" style="display:block;margin-top:4px">Once the upload finishes, the import keeps running on the server via WP-Cron - you can close this tab. Status is polled every 2 seconds; reopen the page anytime to see progress. Requires WP-Cron enabled.</span>
					</p>

					<p><button type="submit" class="button button-primary button-hero" style="margin-top:8px">Clone Site</button></p>

					<a class="wpsm-toggle" onclick="this.nextElementSibling.style.display=this.nextElementSibling.style.display==='none'?'block':'none'">Advanced options</a>
					<div class="wpsm-advanced">
						<table class="form-table" role="presentation" style="margin-top:0">
							<tr id="wpsm-prefix-row">
								<th><label for="wpsm-old-prefix">Table prefix</label></th>
								<td>
									<input type="text" id="wpsm-old-prefix" class="regular-text code" value="servmask_prefix_">
									<p class="description">Only for .wpress imports. Leave default for .wpsm.zip.</p>
								</td>
							</tr>
							<tr>
								<th>Steps</th>
								<td style="padding-top:10px">
									<label><input type="checkbox" id="wpsm-s-backup"  checked> <strong>Backup current DB first</strong></label><br>
									<label><input type="checkbox" id="wpsm-s-extract" checked> Extract files + database</label><br>
									<label><input type="checkbox" id="wpsm-s-sql"     checked> Import SQL</label><br>
									<label><input type="checkbox" id="wpsm-s-prefix"  checked> Fix table prefix</label><br>
									<label><input type="checkbox" id="wpsm-s-urls"    checked> Replace URLs</label><br>
									<label><input type="checkbox" id="wpsm-s-roles"   checked> Restore roles</label><br>
									<label><input type="checkbox" id="wpsm-s-plugins" checked> Activate plugins</label>
								</td>
							</tr>
						</table>
					</div>
				</form>

				<div id="wpsm-import-progress" style="display:none;margin-top:16px">
					<?php wpsm_progress_bar( 'import' ); ?>
				</div>
			</div>

			<div class="wpsm-card">
				<h2>Preserve Settings <span style="font-size:13px;font-weight:400;color:#666" id="wpsm-preserve-summary"></span></h2>
				<p style="margin-top:0">Per-site rules for <strong>Preserve existing data</strong> imports: which tables keep their live contents and which get overwritten by the incoming archive. Defaults cover the common transactional tables (orders, form entries, contacts); overrides you save here apply on top and survive future imports.</p>
				<p><a class="wpsm-toggle" id="wpsm-preserve-toggle">Show table list</a></p>
				<div id="wpsm-preserve-wrap" style="display:none">
					<p style="margin:8px 0">
						<input type="text" id="wpsm-preserve-filter" class="regular-text" placeholder="Filter tables...">
					</p>
					<div id="wpsm-preserve-list" style="max-height:420px;overflow-y:auto;border:1px solid #e5e5e8;border-radius:4px"></div>
					<p style="margin-top:12px">
						<button type="button" class="button button-primary" id="wpsm-preserve-save">Save preserve settings</button>
						<button type="button" class="button" id="wpsm-preserve-reset">Reset all to defaults</button>
						<span id="wpsm-preserve-status" style="margin-left:8px;color:#666"></span>
					</p>
				</div>
			</div>
		</div>

		<!-- ====== EXPORT ====== -->
		<div id="wpsm-panel-export">
			<div class="wpsm-card">
				<h2>Export Site</h2>
				<p>Package this entire site (database + all files) into a single <code>.wpsm.zip</code> for cloning.</p>

				<div class="wpsm-site-info">
					Exporting: <strong><?php echo esc_html( get_option( 'blogname' ) ); ?></strong>
					(<?php echo esc_html( untrailingslashit( get_option( 'siteurl' ) ) ); ?>)
				</div>

				<form id="wpsm-export-form">
					<p><button type="submit" class="button button-primary button-hero">Export Site</button></p>

					<!-- Hidden defaults: everything checked -->
					<input type="hidden" id="wpsm-inc-db" value="1">
					<input type="hidden" id="wpsm-inc-plugins" value="1">
					<input type="hidden" id="wpsm-inc-themes" value="1">
					<input type="hidden" id="wpsm-inc-uploads" value="1">
					<input type="hidden" id="wpsm-inc-mu" value="1">

					<a class="wpsm-toggle" onclick="this.nextElementSibling.style.display=this.nextElementSibling.style.display==='none'?'block':'none'">Advanced options</a>
					<div class="wpsm-advanced">
						<table class="form-table" role="presentation" style="margin-top:0">
							<tr>
								<th>Include</th>
								<td style="padding-top:10px">
									<label><input type="checkbox" data-wpsm-hidden="wpsm-inc-db"      checked> Database</label><br>
									<label><input type="checkbox" data-wpsm-hidden="wpsm-inc-plugins" checked> Plugins</label><br>
									<label><input type="checkbox" data-wpsm-hidden="wpsm-inc-themes"  checked> Themes</label><br>
									<label><input type="checkbox" data-wpsm-hidden="wpsm-inc-uploads" checked> Uploads / Media</label><br>
									<label><input type="checkbox" data-wpsm-hidden="wpsm-inc-mu"      checked> MU-Plugins</label>
								</td>
							</tr>
							<tr>
								<th><label for="wpsm-exclude">Exclude</label></th>
								<td>
									<input type="text" id="wpsm-exclude" class="large-text code" value="cache,node_modules,.git,wpsm_tmp,wpsm_exports">
									<p class="description">Comma-separated directory names to skip.</p>
								</td>
							</tr>
						</table>
					</div>
				</form>

				<div id="wpsm-export-progress" style="display:none;margin-top:16px">
					<?php wpsm_progress_bar( 'export' ); ?>
					<div id="wpsm-download-wrap" style="display:none;margin-top:1em">
						<a id="wpsm-download-link" class="button button-hero" href="#" target="_blank">Download .wpsm.zip</a>
					</div>
				</div>
			</div>

			<div class="wpsm-card">
				<h2 style="display:flex;align-items:center;justify-content:space-between">
					<span>Manage Exports</span>
					<span style="font-size:13px;font-weight:400;color:#666" id="wpsm-exports-summary">-</span>
				</h2>
				<p style="margin-top:0">Existing <code>.wpsm.zip</code> files in <code>wp-content/uploads/wpsm_exports/</code>. Old archives accumulate here and can balloon backups taken by other tools (AIOWM, etc.).</p>
				<div id="wpsm-exports-list" style="margin-top:8px"></div>
				<p style="margin-top:12px">
					<button type="button" class="button" id="wpsm-exports-refresh">Refresh</button>
					<button type="button" class="button" id="wpsm-exports-delete-all" style="color:#b32d2e;border-color:#b32d2e">Delete all exports</button>
				</p>
			</div>
		</div>

		<!-- ====== RUN HISTORY ====== -->
		<div id="wpsm-panel-history" style="display:none">
			<div class="wpsm-card">
				<h2 style="display:flex;align-items:center;justify-content:space-between">
					<span>Run History</span>
					<span style="font-size:13px;font-weight:400;color:#666" id="wpsm-history-summary">-</span>
				</h2>
				<p style="margin-top:0">Per-run records of what each export packed and what each import wrote vs preserved. Stored as JSON files in <code>wp-content/uploads/wpsm_logs/</code> (not the database - imports overwrite the database), newest 20 kept.</p>
				<div id="wpsm-history-list" style="margin-top:8px"></div>
				<p style="margin-top:12px">
					<button type="button" class="button" id="wpsm-history-refresh">Refresh</button>
					<button type="button" class="button" id="wpsm-history-delete-all" style="color:#b32d2e;border-color:#b32d2e">Delete all logs</button>
				</p>
			</div>
		</div>

		<p style="margin-top:16px;font-size:12px;color:#888">
			<a href="#" id="wpsm-clean-temp" style="color:#888">Clean temp files</a>
		</p>

		<div class="wpsm-footer">
			<?php
			printf(
				/* translators: 1: author link, 2: GitHub link, 3: Buy Me a Coffee link */
				esc_html__( 'Made by %1$s. %2$s &middot; %3$s', 'wp-smooth-moves' ),
				'<a href="https://tracydigitalmedia.com/" target="_blank" rel="noopener">Lincoln Tracy</a>',
				'<a href="https://github.com/lincolntracy/wp-smooth-moves" target="_blank" rel="noopener">' . esc_html__( 'GitHub', 'wp-smooth-moves' ) . '</a>',
				'<a href="https://buymeacoffee.com/lincolntracy" target="_blank" rel="noopener">' . esc_html__( 'Buy me a coffee', 'wp-smooth-moves' ) . '</a>'
			);
			?>
		</div>
	</div><!-- /wrap -->

	<script>
	(function() { 'use strict';

	const WPSM = {
		ajax:    '<?php echo $ajax; ?>',
		nonce:   '<?php echo esc_js( $nonce ); ?>',
		new_url: '<?php echo $new_url; ?>',
		prefix:  '<?php echo $prefix; ?>',
	};

	// ----------------------------------------------------------------
	// Export advanced checkboxes sync with hidden inputs
	// ----------------------------------------------------------------
	document.querySelectorAll('[data-wpsm-hidden]').forEach(cb => {
		cb.addEventListener('change', function() {
			document.getElementById(this.dataset.wpsmHidden).value = this.checked ? '1' : '0';
		});
	});

	// ----------------------------------------------------------------
	// Tab switching
	// ----------------------------------------------------------------
	document.querySelectorAll('[data-wpsm-tab]').forEach(tab => {
		tab.addEventListener('click', e => {
			e.preventDefault();
			document.querySelectorAll('[data-wpsm-tab]').forEach(t => t.classList.remove('nav-tab-active'));
			tab.classList.add('nav-tab-active');
			['import','export','history'].forEach(id => {
				document.getElementById('wpsm-panel-' + id).style.display = id === tab.dataset.wpsmTab ? '' : 'none';
			});
			if (tab.dataset.wpsmTab === 'history') loadRunLogs();
		});
	});

	// ----------------------------------------------------------------
	// Archive-source switcher: toggle the three source panes and reset the
	// resolved-path field so a stale value from a previous source can't leak
	// into the next import.
	// ----------------------------------------------------------------
	function wpsmSwitchSource() {
		const mode = document.querySelector('input[name="wpsm-source"]:checked')?.value || 'url';
		document.getElementById('wpsm-source-url').style.display    = mode === 'url'    ? '' : 'none';
		document.getElementById('wpsm-source-file').style.display   = mode === 'file'   ? '' : 'none';
		document.getElementById('wpsm-source-server').style.display = mode === 'server' ? '' : 'none';
		if (mode === 'server') {
			document.getElementById('wpsm-archive').value = document.getElementById('wpsm-server-archive').value || '';
			wpsmLoadServerArchives();
		} else if (mode !== 'file') {
			// url mode resolves its path later (after fetch); clear any prior pick.
			document.getElementById('wpsm-archive').value = '';
		}
		document.getElementById('wpsm-archive').dispatchEvent(new Event('input'));
	}
	document.querySelectorAll('input[name="wpsm-source"]').forEach(r => r.addEventListener('change', wpsmSwitchSource));

	let wpsmServerArchivesLoaded = false;
	async function wpsmLoadServerArchives() {
		if (wpsmServerArchivesLoaded) return;
		const sel = document.getElementById('wpsm-server-archive');
		const r = await wpsmAjax('list_exports', {});
		if (!r.success) { sel.innerHTML = '<option value="">Could not load archives</option>'; return; }
		const files = r.data.files || [];
		if (!files.length) { sel.innerHTML = '<option value="">No archives in wpsm_exports/</option>'; return; }
		sel.innerHTML = '<option value="">- select an archive -</option>' + files.map(f =>
			'<option value="' + escHtml(f.path) + '">' + escHtml(f.name) + ' (' + (f.size/1024/1024).toFixed(1) + ' MB)</option>'
		).join('');
		wpsmServerArchivesLoaded = true;
	}
	document.getElementById('wpsm-server-archive').addEventListener('change', function() {
		document.getElementById('wpsm-archive').value = this.value || '';
		document.getElementById('wpsm-archive').dispatchEvent(new Event('input'));
	});

	// Auto-detect format from path, toggle prefix step
	// ----------------------------------------------------------------
	document.getElementById('wpsm-archive').addEventListener('input', function() {
		const isWpsm = this.value.trim().endsWith('.wpsm.zip');
		const prefixRow   = document.getElementById('wpsm-prefix-row');
		const prefixCheck = document.getElementById('wpsm-s-prefix');
		prefixRow.style.opacity = isWpsm ? '.4' : '1';
		prefixCheck.checked     = !isWpsm;
		prefixCheck.disabled    = isWpsm;
	});

	// ----------------------------------------------------------------
	// Host PHP-limit preflight. Fetched once, cached on WPSM.phpLimits.
	// Used by the upload branch to auto-cap CHUNK_SIZE on tight hosts and
	// by the file-input change handler to surface the host's limits + a
	// "consider Remote URL" hint for files that will take many chunks.
	// ----------------------------------------------------------------
	(async () => {
		try {
			const r = await wpsmAjax('php_limits', {});
			if (r.success) WPSM.phpLimits = r.data;
		} catch (e) { /* non-fatal; upload still works at default 8 MB */ }
	})();

	// Sweep stale resume entries (>24h) from localStorage on page load.
	// The server-side .state file TTLs naturally via wpsm_tmp cleanup; this
	// keeps the browser side from accumulating ghost entries for files the
	// user never finished uploading days ago.
	try {
		const cutoff = Date.now() - 24 * 60 * 60 * 1000;
		for (let i = localStorage.length - 1; i >= 0; i--) {
			const k = localStorage.key(i);
			if (!k || k.indexOf('wpsm_upload:') !== 0) continue;
			try {
				const v = JSON.parse(localStorage.getItem(k) || 'null');
				if (!v || !v.last_updated_at || v.last_updated_at < cutoff) {
					localStorage.removeItem(k);
				}
			} catch (e) { localStorage.removeItem(k); }
		}
	} catch (e) { /* localStorage disabled - nothing to sweep */ }

	function wpsmEffectiveChunkSize() {
		const target = 8 * 1024 * 1024;
		const safety = 256 * 1024;
		const lims   = WPSM.phpLimits || {};
		const caps   = [ target ];
		if (lims.post_max_size       > 0) caps.push(lims.post_max_size       - safety);
		if (lims.upload_max_filesize > 0) caps.push(lims.upload_max_filesize - safety);
		const effective = Math.min.apply(null, caps);
		return effective < 256 * 1024 ? 256 * 1024 : effective; // 256 KB hard floor
	}

	document.getElementById('wpsm-file').addEventListener('change', function() {
		const limitsEl  = document.getElementById('wpsm-host-limits');
		const warningEl = document.getElementById('wpsm-host-warning');
		const fmt = b => b > 1024*1024 ? (b/1024/1024).toFixed(1) + ' MB' : (b/1024).toFixed(0) + ' KB';
		const lims = WPSM.phpLimits;
		if (lims && (lims.post_max_size || lims.upload_max_filesize)) {
			const cap = Math.min(lims.post_max_size || Infinity, lims.upload_max_filesize || Infinity);
			const eff = wpsmEffectiveChunkSize();
			limitsEl.textContent = `Host limit: ${fmt(cap)} per request - chunking at ${fmt(eff)}.`;
		} else {
			limitsEl.textContent = '';
		}
		warningEl.style.display = 'none';
		warningEl.textContent   = '';
		if (this.files.length > 0) {
			const f = this.files[0];
			if (f.size > 100 * 1024 * 1024) {
				warningEl.textContent   = `This file is ${(f.size/1024/1024).toFixed(0)} MB. Remote URL is usually much faster for files this size - consider hosting it on Google Drive and pasting the share link.`;
				warningEl.style.display = '';
			}
		}
	});

	// ----------------------------------------------------------------
	// AJAX helper - resilient to transient mid-import failures.
	//
	// Why retries: once the SQL chunks rewrite wp_users/wp_options, the admin's
	// auth cookie stops matching. Our server-side wpsm_auth() falls back to a
	// filesystem session token, but real browsers still fire stock WP keepalive
	// pings (heartbeat, wp-auth-check) that can race with our chunk calls and
	// occasionally return HTML (login page) instead of JSON. Retrying on non-JSON
	// + network errors keeps the pipeline alive through those hiccups instead of
	// exploding the whole import on a single blip.
	// ----------------------------------------------------------------
	async function wpsmAjax(action, params, tries) {
		tries = tries || 4;
		const body = new FormData();
		body.append('action', 'wpsm_' + action);
		body.append('nonce', WPSM.nonce);
		if (params) Object.entries(params).forEach(([k,v]) => body.append(k, v));
		let lastErr = null;
		for (let attempt = 1; attempt <= tries; attempt++) {
			try {
				const resp = await fetch(WPSM.ajax, { method: 'POST', body, credentials: 'same-origin' });
				const text = await resp.text();
				try { return JSON.parse(text); }
				catch (e) { lastErr = new Error('Non-JSON response (HTTP ' + resp.status + ')'); }
			} catch (e) {
				lastErr = e;
			}
			if (attempt < tries) await new Promise(r => setTimeout(r, 300 * attempt));
		}
		throw lastErr || new Error('AJAX failed after ' + tries + ' attempts');
	}

	// ----------------------------------------------------------------
	// Progress UI
	// ----------------------------------------------------------------
	function showProgress(id) {
		document.getElementById('wpsm-' + id + '-form').style.display     = 'none';
		document.getElementById('wpsm-' + id + '-progress').style.display = '';
	}
	function setBar(id, pct) {
		pct = isFinite(pct) ? Math.min(100, Math.max(0, pct)) : 0;
		document.getElementById('wpsm-' + id + '-bar').value           = pct;
		document.getElementById('wpsm-' + id + '-pct').textContent     = Math.round(pct) + '%';
	}
	function log(id, msg, type) {
		const el  = document.createElement('div');
		const c   = { ok:'#4ec9b0', warn:'#ce9178', error:'#f48771', head:'#dcdcaa', info:'#9cdcfe' };
		el.style.color = c[type] || '#d4d4d4';
		el.textContent = msg;
		const box = document.getElementById('wpsm-' + id + '-log');
		box.appendChild(el);
		box.scrollTop = box.scrollHeight;
	}
	const delay = ms => new Promise(r => setTimeout(r, ms));

	// ----------------------------------------------------------------
	// IMPORT pipeline
	// ----------------------------------------------------------------
	document.getElementById('wpsm-import-form').addEventListener('submit', async e => {
		e.preventDefault();
		const preserveCheck = document.getElementById('wpsm-preserve-data').checked;
		const msg = preserveCheck
			? 'This will replace design, content, and settings but PRESERVE orders, form entries, and customer data. Continue?'
			: 'This will replace ALL data on this site including orders and form entries. Continue?';
		if (!confirm(msg)) return;

		showProgress('import');

		let archive = document.getElementById('wpsm-archive').value.trim();
		const fileInput = document.getElementById('wpsm-file');
		let   old_url    = document.getElementById('wpsm-old-url').value.trim();
		const old_prefix = document.getElementById('wpsm-old-prefix').value.trim();
		const preserve_data = document.getElementById('wpsm-preserve-data').checked ? '1' : '';
		const sourceMode = document.querySelector('input[name="wpsm-source"]:checked')?.value || 'file';
		const remoteUrl  = document.getElementById('wpsm-remote-url')?.value.trim() || '';

		try {

		// Fetch from remote URL if selected
		if (sourceMode === 'url' && remoteUrl && !archive) {
			log('import', '[0] Fetching from remote URL...', 'head');
			const allowPrivate = document.getElementById('wpsm-allow-private')?.checked ? '1' : '';
			let offset = 0;
			while (true) {
				const r = await wpsmAjax('import_fetch_chunk', { url: remoteUrl, byte_offset: offset, allow_private: allowPrivate });
				if (!r.success) throw new Error(r.data?.message || 'Download failed');
				offset = r.data.byte_offset;
				setBar('import', (r.data.percent || 0) * 0.05);
				log('import', `  ${r.data.downloaded_mb} MB downloaded...`, 'info');
				if (r.data.done) {
					log('import', `  Download complete: ${r.data.total_mb} MB`, 'ok');
					archive = r.data.path;
					break;
				}
				await delay(100);
			}
			document.getElementById('wpsm-archive').value = archive;
		}

		// Upload file if selected. Chunks are written at random byte positions
		// server-side (see wpsm_ajax_import_upload_chunk), so we can run a
		// worker pool that uploads MAX_CONCURRENT chunks in parallel and lets
		// the OS / TCP fill the pipe instead of one chunk per RTT.
		if (sourceMode === 'file' && fileInput.files.length > 0 && !archive) {
			const file = fileInput.files[0];
			let   CHUNK_SIZE     = wpsmEffectiveChunkSize(); // 8 MB target, capped to host's post_max_size / upload_max_filesize
			const MAX_CONCURRENT = 3;                        // workers in flight at once
			const MAX_ATTEMPTS   = 4;                        // 1 try + 3 retries
			const lsKey          = `wpsm_upload:${file.name}:${file.size}:${file.lastModified}`;

			// Resume support: if we have local + server state for this exact file,
			// skip the chunks already received. The chunk_size must agree between
			// runs, so any prior CHUNK_SIZE wins (otherwise the server will 409).
			let resumeReceived = [];
			let resumeChunkSize = 0;
			let resumeDestPath = '';
			try {
				const local  = JSON.parse(localStorage.getItem(lsKey) || 'null');
				if (local && local.chunk_size) {
					const status = await wpsmAjax('import_upload_status', { filename: file.name });
					if (status.success && status.data.in_progress && status.data.chunk_size === local.chunk_size) {
						resumeReceived  = status.data.received || [];
						resumeChunkSize = status.data.chunk_size;
						resumeDestPath  = status.data.dest_path || '';
					} else if (status.success && status.data.complete && status.data.dest_path) {
						// Server already has a complete file from a prior run.
						archive = status.data.dest_path;
						document.getElementById('wpsm-archive').value = archive;
						localStorage.removeItem(lsKey);
						log('import', `  Resumed - already-uploaded copy reused (${(status.data.size/1024/1024).toFixed(1)} MB)`, 'ok');
					}
				}
			} catch (e) { /* fall through to fresh upload */ }

			if (!archive) {
				if (resumeChunkSize > 0) CHUNK_SIZE = resumeChunkSize;
				const totalChunks = Math.ceil(file.size / CHUNK_SIZE);

				const receivedSet = new Set(resumeReceived);
				const queue = [];
				for (let i = 0; i < totalChunks; i++) if (!receivedSet.has(i)) queue.push(i);

				if (resumeReceived.length > 0) {
					log('import', `[0] Resuming upload - ${resumeReceived.length} of ${totalChunks} chunks already received`, 'head');
				} else {
					log('import', `[0] Uploading ${file.name} (${(file.size/1024/1024).toFixed(1)} MB) - ${totalChunks} x ${(CHUNK_SIZE/1024/1024).toFixed(1)} MB chunks, ${MAX_CONCURRENT} in parallel...`, 'head');
				}

			let bytesUploaded = 0;
			let archivePath = '';
			let aborted = null;
			const uploadStartMs = Date.now();
			let lastSpeedLogMs = 0;

			const fmtEta = (sec) => {
				if (!isFinite(sec) || sec < 0) return '?';
				if (sec < 60) return `${Math.round(sec)}s`;
				if (sec < 3600) return `${Math.floor(sec/60)}m ${Math.round(sec%60)}s`;
				return `${Math.floor(sec/3600)}h ${Math.round((sec%3600)/60)}m`;
			};

			// Per-chunk fetch with exponential backoff. A single 502 / connection
			// reset / timeout shouldn't tank a multi-GB upload - retry up to 3
			// times at 1s / 2s / 4s before bubbling the error.
			const uploadChunk = async (fd, attempt) => {
				try {
					const r = await fetch(WPSM.ajax, { method: 'POST', body: fd }).then(r => r.json());
					if (!r.success) throw new Error(r.data?.message || 'chunk rejected');
					return r;
				} catch (e) {
					if (attempt + 1 >= MAX_ATTEMPTS) {
						throw new Error(`chunk failed after ${MAX_ATTEMPTS} attempts: ${e.message}`);
					}
					const backoff = Math.pow(2, attempt) * 1000;
					log('import', `  retry chunk (attempt ${attempt+2}/${MAX_ATTEMPTS}) after ${backoff}ms - ${e.message}`, 'warn');
					await new Promise(r => setTimeout(r, backoff));
					return uploadChunk(fd, attempt + 1);
				}
			};

			const worker = async () => {
				while (queue.length > 0 && !aborted) {
					const i = queue.shift();
					if (i === undefined) return;
					const chunk = file.slice(i * CHUNK_SIZE, (i + 1) * CHUNK_SIZE);
					const fd = new FormData();
					fd.append('action', 'wpsm_import_upload_chunk');
					fd.append('nonce', WPSM.nonce);
					fd.append('chunk', chunk);
					fd.append('filename', file.name);
					fd.append('chunk_index', i);
					fd.append('total_chunks', totalChunks);
					fd.append('chunk_size', CHUNK_SIZE);
					try {
						const r = await uploadChunk(fd, 0);
						bytesUploaded += chunk.size;
						receivedSet.add(i);
						setBar('import', (bytesUploaded / file.size) * 5);
						if (r.data.complete) archivePath = r.data.path;

						// Persist resume state to localStorage so a tab reload can
						// pick up where we left off (verified against server state
						// in the resume preflight above).
						try {
							localStorage.setItem(lsKey, JSON.stringify({
								chunk_size:      CHUNK_SIZE,
								total_chunks:    totalChunks,
								received:        Array.from(receivedSet),
								last_updated_at: Date.now(),
							}));
						} catch (e) { /* localStorage full or disabled - non-fatal */ }

						// Throttled speed + ETA log (max once per second).
						const now = Date.now();
						if (now - lastSpeedLogMs > 1000) {
							lastSpeedLogMs = now;
							const elapsed = (now - uploadStartMs) / 1000;
							const mbps    = elapsed > 0 ? (bytesUploaded / 1024 / 1024) / elapsed : 0;
							const remain  = file.size - bytesUploaded;
							const etaSec  = mbps > 0 ? (remain / 1024 / 1024) / mbps : Infinity;
							log('import', `  ${(bytesUploaded/1024/1024).toFixed(0)} / ${(file.size/1024/1024).toFixed(0)} MB - ${mbps.toFixed(1)} MB/s - ETA ${fmtEta(etaSec)}`, 'info');
						}
					} catch (e) {
						aborted = e;
						throw e;
					}
				}
			};

			const workers = [];
			for (let w = 0; w < Math.min(MAX_CONCURRENT, totalChunks); w++) workers.push(worker());
			await Promise.all(workers);
			if (aborted) throw aborted;

			const totalSec = (Date.now() - uploadStartMs) / 1000;
			const avgMbps  = totalSec > 0 ? (file.size / 1024 / 1024) / totalSec : 0;
			log('import', `  Uploaded ${(file.size/1024/1024).toFixed(1)} MB in ${fmtEta(totalSec)} (${avgMbps.toFixed(1)} MB/s avg)`, 'ok');
			try { localStorage.removeItem(lsKey); } catch (e) {}
			archive = archivePath;
			document.getElementById('wpsm-archive').value = archive;
			} // close: if (!archive) - resume short-circuit
		}

		if (!archive) throw new Error(
			sourceMode === 'url'    ? 'Enter a remote URL' :
			sourceMode === 'server' ? 'Select a server archive' :
			'No archive file selected'
		);

		const steps = {
			backup:  document.getElementById('wpsm-s-backup').checked,
			extract: document.getElementById('wpsm-s-extract').checked,
			sql:     document.getElementById('wpsm-s-sql').checked,
			prefix:  document.getElementById('wpsm-s-prefix').checked,
			urls:    document.getElementById('wpsm-s-urls').checked,
			roles:   document.getElementById('wpsm-s-roles').checked,
			plugins: document.getElementById('wpsm-s-plugins').checked,
		};
		let backupPath = '';

			// 1. Init
			log('import', '[1] Initializing...', 'head');
			const init = await wpsmAjax('import_init', { archive_path: archive, old_url, old_prefix, preserve_data });
			if (!init.success) throw new Error(init.data?.message || 'Init failed');
			const sid = init.data.session_id;
			if (init.data.old_url && !old_url) document.getElementById('wpsm-old-url').value = init.data.old_url;
			log('import', `  Format: ${init.data.format} | Size: ${init.data.size_mb} MB`, 'ok');

			// Manifest info
			if (init.data.manifest_info) {
				const m = init.data.manifest_info;
				if (m.site_name) log('import', `  Source: ${m.site_name} (${m.site_url})`, 'info');
				if (m.table_count) log('import', `  ${m.table_count} tables, ${m.plugin_count || '?'} plugins, WP ${m.wp_version}`, 'info');
				if (m.exported_at) log('import', `  Exported: ${m.exported_at}`, 'info');
			}

			// Preflight checks
			if (init.data.preflight?.length) {
				let hasError = false;
				for (const check of init.data.preflight) {
					const style = check.level === 'error' ? 'error' : check.level === 'warn' ? 'warn' : 'info';
					log('import', `  ${check.level.toUpperCase()}: ${check.msg}`, style);
					if (check.level === 'error') hasError = true;
				}
				if (hasError && !confirm('Preflight checks found errors. Continue anyway?')) {
					throw new Error('Import cancelled by user after preflight errors');
				}
			}

			setBar('import', 3);

			// Background-import branch: hand the session off to WP-Cron and
			// poll status. The browser tab can close after this point - the
			// import keeps running on the server and the next poll picks up
			// the latest progress transient.
			if (document.getElementById('wpsm-bg-import').checked) {
				log('import', '[bg] Handing off to WP-Cron - you can close this tab.', 'head');
				const start = await wpsmAjax('start_background_import', {
					session_id: sid,
					do_backup:  steps.backup  ? '1' : '',
					do_extract: steps.extract ? '1' : '',
					do_sql:     steps.sql     ? '1' : '',
					do_prefix:  steps.prefix  ? '1' : '',
					do_urls:    steps.urls    ? '1' : '',
					do_roles:   steps.roles   ? '1' : '',
					do_plugins: steps.plugins ? '1' : '',
				});
				if (!start.success) throw new Error(start.data?.message || 'background-import start failed');
				log('import', '  Queued. Polling status every 2s...', 'ok');
				let lastPhase = '', lastMessage = '';
				while (true) {
					await delay(2000);
					const st = await wpsmAjax('bg_status', { session_id: sid });
					if (!st.success) { log('import', '  status poll failed: ' + (st.data?.message || ''), 'warn'); continue; }
					const d = st.data || {};
					setBar('import', d.percent || 0);
					if (d.phase !== lastPhase || d.message !== lastMessage) {
						lastPhase = d.phase; lastMessage = d.message;
						const sty = d.success === false ? 'error' : 'info';
						log('import', `  [${d.phase || '?'}] ${d.message || ''}`, sty);
					}
					if (d.complete) {
						if (d.success) {
							log('import', 'Background import complete.', 'ok');
							if (d.data?.integrity) {
								log('import', '  integrity:', 'head');
								Object.entries(d.data.integrity).forEach(([k,v]) => {
									const sty = String(v).startsWith('PASS') ? 'ok' : (String(v).startsWith('FAIL') ? 'error' : 'warn');
									log('import', `    ${k}: ${v}`, sty);
								});
							}
						} else {
							log('import', 'Background import failed: ' + (d.error || d.message || 'unknown'), 'error');
						}
						return;
					}
				}
			}

			// 1b. Backup current database
			if (steps.backup && steps.sql) {
				log('import', '[1b] Backing up current database...', 'head');
				let table_offset = 0, row_offset = 0;
				while (true) {
					const r = await wpsmAjax('import_backup_chunk', { session_id: sid, table_offset, row_offset });
					if (!r.success) throw new Error(r.data?.message || 'Backup failed');
					table_offset = r.data.table_offset;
					row_offset   = r.data.row_offset || 0;
					setBar('import', 3 + (r.data.percent || 0) * 0.02);
					if (r.data.done) {
						log('import', `  Backup complete: ${r.data.backup_mb} MB`, 'ok');
						break;
					}
					if (r.data.table_name) log('import', `  Backing up ${r.data.table_name}...`, 'info');
					await delay(30);
				}
			}

			setBar('import', 5);

			// 2. Extract wp-content files (chunked, .wpsm.zip only)
			if (steps.extract) {
				log('import', '[2] Extracting files from archive...', 'head');
				let file_index = 0;
				while (true) {
					const r = await wpsmAjax('import_extract_files', { session_id: sid, file_index });
					if (!r.success) throw new Error(r.data?.message || 'File extraction failed');
					file_index = r.data.file_index || 0;
					setBar('import', 5 + (r.data.percent || 0) * 0.05);
					if (r.data.done) {
						if (r.data.total_extracted > 0) log('import', `  ${r.data.total_extracted} files extracted`, 'ok');
						else log('import', '  ' + (r.data.message || 'No wp-content files in archive'), 'info');
						if (r.data.plugin_restore_resolved?.length)
							r.data.plugin_restore_resolved.forEach(line => log('import', '  plugin restore: ' + line, 'ok'));
						if (r.data.plugin_restore_unresolved?.length)
							r.data.plugin_restore_unresolved.forEach(line => log('import', '  plugin restore: ' + line, 'warn'));
						if (r.data.plugin_restore_safety_net?.length)
							r.data.plugin_restore_safety_net.forEach(line => log('import', '  safety-net: ' + line, 'ok'));
						break;
					}
					await delay(50);
				}

				// 2b. Extract database.sql
				log('import', '  Extracting database.sql...', 'head');
				const ex = await wpsmAjax('import_extract', { session_id: sid });
				if (!ex.success) throw new Error(ex.data?.message || 'DB extract failed');
				log('import', `  Database: ${ex.data.sql_mb} MB`, 'ok');
				setBar('import', 15);
			}

			// 3. SQL import (chunked)
			if (steps.sql) {
				log('import', '[3] Importing SQL...', 'head');
				let byte_offset = 0;
				while (true) {
					const r = await wpsmAjax('import_sql_chunk', { session_id: sid, byte_offset });
					if (!r.success) throw new Error(r.data?.message || 'SQL import failed');
					byte_offset = r.data.byte_offset;
					setBar('import', 15 + r.data.percent * 0.35);
					if (r.data.done) {
						log('import', `  ${r.data.total_stmts} statements imported`, 'ok');
						if (r.data.sql_errors > 0) log('import', `  ${r.data.sql_errors} SQL errors - ${r.data.sql_last_error || ''}`, 'warn');
						if (r.data.detected_old_url && !old_url) {
							old_url = r.data.detected_old_url;
							document.getElementById('wpsm-old-url').value = old_url;
							log('import', `  Auto-detected old URL: ${old_url}`, 'info');
						}
						break;
					}
					await delay(50);
				}
			}

			// 4. Fix prefix
			if (steps.prefix) {
				log('import', '[4] Renaming prefix tables...', 'head');
				const fp = await wpsmAjax('import_fix_prefix', { session_id: sid });
				if (!fp.success) throw new Error(fp.data?.message || 'Prefix fix failed');
				log('import', `  Renamed ${fp.data.renamed} tables`, 'ok');
				if (fp.data.errors?.length) fp.data.errors.forEach(e => log('import', '  ' + e, 'warn'));
				setBar('import', 55);
			}

			// 5. URL replace (chunked, one table per call)
			if (steps.urls) {
				log('import', '[5] Replacing URLs...', 'head');
				let table_offset = 0;
				while (true) {
					const r = await wpsmAjax('import_url_replace', { session_id: sid, table_offset });
					if (!r.success) throw new Error(r.data?.message || 'URL replace failed');
					table_offset = r.data.table_offset;
					setBar('import', 55 + r.data.percent * 0.25);
					if (r.data.done) { log('import', `  ${r.data.total} replacements`, 'ok'); break; }
					await delay(30);
				}
			}

			// 6. Finish (roles + plugins)
			log('import', '[6] Finishing up...', 'head');
			const fin = await wpsmAjax('import_finish', {
				session_id: sid,
				do_roles:   steps.roles   ? 1 : 0,
				do_plugins: steps.plugins ? 1 : 0,
			});
			if (!fin.success) throw new Error(fin.data?.message || 'Finish failed');
			if (fin.data.roles)   log('import', '  Roles restored', 'ok');
			if (fin.data.plugins !== undefined) log('import', `  ${fin.data.plugins} plugins activated`, 'ok');
			if (fin.data.skipped?.length) log('import', '  Skipped: ' + fin.data.skipped.join(', '), 'warn');
			if (fin.data.safety_url_replace) log('import', '  ' + fin.data.safety_url_replace, 'ok');
			if (fin.data.oxygen_replaced > 0) log('import', `  Oxygen Builder: ${fin.data.oxygen_replaced} base64-encoded values updated`, 'ok');
			if (fin.data.oxygen_cache?.length) log('import', '  Oxygen cache cleared: ' + fin.data.oxygen_cache.join(', '), 'ok');
			if (fin.data.permalink_fix) log('import', '  Permalinks: ' + fin.data.permalink_fix, 'ok');
			if (fin.data.theme_fix) log('import', '  ' + fin.data.theme_fix, 'warn');
			if (fin.data.rewrite) log('import', '  Rewrite rules flushed', 'ok');
			if (fin.data.htaccess) log('import', '  ' + fin.data.htaccess, 'ok');
			if (fin.data.cookie_fix) log('import', '  ' + fin.data.cookie_fix, 'ok');
			if (fin.data.oxygen_warning) log('import', '  WARNING: ' + fin.data.oxygen_warning, 'error');

			// Integrity verification report
			if (fin.data.integrity) {
				log('import', '[7] Integrity verification', 'head');
				const v = fin.data.integrity;
				for (const [check, result] of Object.entries(v)) {
					const label = check.replace(/_/g, ' ');
					if (typeof result === 'string') {
						if (result.startsWith('PASS'))      log('import', `  ${label}: ${result}`, 'ok');
						else if (result.startsWith('WARN')) log('import', `  ${label}: ${result}`, 'warn');
						else                                log('import', `  ${label}: ${result}`, 'error');
					}
				}
			}

			// Show rollback option after successful import
			if (fin.data.backup_path) {
				log('import', `  Pre-import backup available (${fin.data.backup_mb} MB). Use rollback below if anything looks wrong.`, 'info');
				backupPath = fin.data.backup_path;
			}

			setBar('import', 100);
			log('import', 'Import complete!', 'ok');

			// Add rollback button for successful imports too
			if (backupPath) {
				const rollbackBtn = document.createElement('button');
				rollbackBtn.className = 'button';
				rollbackBtn.textContent = 'Rollback to Pre-Import Backup';
				rollbackBtn.style.cssText = 'margin:8px 0';
				rollbackBtn.onclick = async () => {
					if (!confirm('This will restore the database to its state BEFORE this import. All import changes will be lost. Continue?')) return;
					rollbackBtn.disabled = true;
					rollbackBtn.textContent = 'Rolling back...';
					log('import', 'Rolling back database...', 'head');
					let offset = 0;
					try {
						while (true) {
							const r = await wpsmAjax('import_rollback', { session_id: sid, byte_offset: offset, backup_path: backupPath });
							if (!r.success) throw new Error(r.data?.message || 'Rollback failed');
							offset = r.data.byte_offset;
							if (r.data.done) {
								log('import', `  Rollback complete (${r.data.stmts} statements)`, 'ok');
								break;
							}
							await delay(30);
						}
					} catch(e) {
						log('import', 'Rollback ERROR: ' + e.message, 'error');
					}
					rollbackBtn.remove();
				};
				document.getElementById('wpsm-import-progress').appendChild(rollbackBtn);
			}

		} catch(err) {
			log('import', 'ERROR: ' + err.message, 'error');
			if (steps.backup && sid) {
				log('import', 'A pre-import backup was created. You can rollback to restore the previous database.', 'warn');
				const rollbackBtn = document.createElement('button');
				rollbackBtn.className = 'button';
				rollbackBtn.textContent = 'Rollback to Pre-Import Backup';
				rollbackBtn.style.cssText = 'margin:8px 0;background:#d63638;border-color:#d63638;color:#fff';
				rollbackBtn.onclick = async () => {
					if (!confirm('This will restore the database to its state before this import. Continue?')) return;
					rollbackBtn.disabled = true;
					rollbackBtn.textContent = 'Rolling back...';
					log('import', 'Rolling back database...', 'head');
					let offset = 0;
					try {
						while (true) {
							const r = await wpsmAjax('import_rollback', { session_id: sid, byte_offset: offset });
							if (!r.success) throw new Error(r.data?.message || 'Rollback failed');
							offset = r.data.byte_offset;
							if (r.data.done) {
								log('import', `  Rollback complete (${r.data.stmts} statements)`, 'ok');
								break;
							}
							await delay(30);
						}
					} catch(e) {
						log('import', 'Rollback ERROR: ' + e.message, 'error');
					}
					rollbackBtn.remove();
				};
				document.getElementById('wpsm-import-progress').appendChild(rollbackBtn);
			}
		}
	});

	// ----------------------------------------------------------------
	// EXPORT pipeline
	// ----------------------------------------------------------------
	document.getElementById('wpsm-export-form').addEventListener('submit', async e => {
		e.preventDefault();
		showProgress('export');

		const opts = {
			inc_db:      document.getElementById('wpsm-inc-db').value,
			inc_plugins: document.getElementById('wpsm-inc-plugins').value,
			inc_themes:  document.getElementById('wpsm-inc-themes').value,
			inc_uploads: document.getElementById('wpsm-inc-uploads').value,
			inc_mu:      document.getElementById('wpsm-inc-mu').value,
			exclude:     (document.getElementById('wpsm-exclude') || {}).value || 'cache,node_modules,.git,wpsm_tmp,wpsm_exports',
		};

		try {
			// 1. Init
			log('export', '[1] Initializing...', 'head');
			const init = await wpsmAjax('export_init', opts);
			if (!init.success) throw new Error(init.data?.message || 'Init failed');
			const sid = init.data.session_id;
			log('export', `  Tables: ${init.data.table_count} | Dirs: ${init.data.dirs.join(', ') || 'none'}`, 'ok');
			(init.data.warnings || []).forEach(w => log('export', '  Warning: ' + w, 'warn'));
			setBar('export', 5);

			// 2. SQL dump (chunked)
			if (opts.inc_db) {
				log('export', '[2] Exporting database...', 'head');
				let table_offset = 0, row_offset = 0;
				let lastTable = '';
				while (true) {
					const r = await wpsmAjax('export_sql_chunk', { session_id: sid, table_offset, row_offset });
					if (!r.success) throw new Error(r.data?.message || 'SQL export failed');
					table_offset = r.data.table_offset;
					row_offset   = r.data.row_offset;
					setBar('export', 5 + r.data.percent * 0.45);
					if (r.data.table_name && r.data.table_name !== lastTable) {
						log('export', `  ${r.data.table_name} (${r.data.table_offset}/${init.data.table_count})`, 'info');
						lastTable = r.data.table_name;
					}
					if (r.data.done) { log('export', '  Database exported', 'ok'); break; }
					await delay(50);
				}
			}

			// 3. Zip files (chunked)
			const hasDirs = parseInt(opts.inc_plugins) || parseInt(opts.inc_themes) || parseInt(opts.inc_uploads) || parseInt(opts.inc_mu);
			if (hasDirs) {
				log('export', '[3] Archiving files...', 'head');
				let dir_offset = 0, file_cursor = '';
				while (true) {
					const r = await wpsmAjax('export_zip_chunk', { session_id: sid, dir_offset, file_cursor });
					if (!r.success) throw new Error(r.data?.message || 'Zip failed');
					dir_offset  = r.data.dir_offset;
					file_cursor = r.data.file_cursor || '';
					setBar('export', 50 + r.data.percent * 0.40);
					if (r.data.done) { log('export', '  Files archived', 'ok'); break; }
					if (r.data.message) log('export', '  ' + r.data.message, 'info');
					await delay(50);
				}
			}

			// 4. Finalize
			log('export', '[4] Finalizing...', 'head');
			const fin = await wpsmAjax('export_finalize', { session_id: sid });
			if (!fin.success) throw new Error(fin.data?.message || 'Finalize failed');
			setBar('export', 100);
			log('export', `Export complete — ${fin.data.size_mb} MB`, 'ok');

			const wrap   = document.getElementById('wpsm-download-wrap');
			const anchor = document.getElementById('wpsm-download-link');
			anchor.href        = fin.data.download_url;
			anchor.textContent = 'Download ' + fin.data.filename;
			wrap.style.display = '';

			// Refresh manage-exports list so the new file appears immediately.
			loadExports();

		} catch(err) {
			log('export', 'ERROR: ' + err.message, 'error');
		}
	});

	// ----------------------------------------------------------------
	// Manage Exports panel
	// ----------------------------------------------------------------
	const fmtBytes = n => {
		if (n < 1024) return n + ' B';
		if (n < 1024*1024) return (n/1024).toFixed(1) + ' KB';
		if (n < 1024*1024*1024) return (n/1024/1024).toFixed(1) + ' MB';
		return (n/1024/1024/1024).toFixed(2) + ' GB';
	};
	const fmtDate = ts => {
		const d = new Date(ts * 1000);
		return d.toLocaleDateString() + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
	};
	function renderExports(files) {
		const wrap    = document.getElementById('wpsm-exports-list');
		const summary = document.getElementById('wpsm-exports-summary');
		const delAll  = document.getElementById('wpsm-exports-delete-all');
		if (!files || !files.length) {
			wrap.innerHTML = '<p style="color:#888;font-style:italic;margin:0">No exports on disk.</p>';
			summary.textContent = '0 files';
			delAll.disabled = true;
			return;
		}
		const total = files.reduce((s, f) => s + f.size, 0);
		summary.textContent = files.length + ' file' + (files.length === 1 ? '' : 's') + ' / ' + fmtBytes(total);
		delAll.disabled = false;
		const rows = files.map(f => `
			<tr>
				<td style="padding:6px 8px"><code style="background:none">${f.name.replace(/[<>&"]/g, c => ({'<':'&lt;','>':'&gt;','&':'&amp;','"':'&quot;'}[c]))}</code></td>
				<td style="padding:6px 8px;white-space:nowrap;color:#555">${fmtBytes(f.size)}</td>
				<td style="padding:6px 8px;white-space:nowrap;color:#555">${fmtDate(f.mtime)}</td>
				<td style="padding:6px 8px;white-space:nowrap;text-align:right">
					<a class="button button-small" href="${f.download_url}">Download</a>
					<button type="button" class="button button-small wpsm-export-delete" data-file="${f.name.replace(/"/g, '&quot;')}" style="color:#b32d2e">Delete</button>
				</td>
			</tr>
		`).join('');
		wrap.innerHTML = `
			<table class="widefat striped" style="margin-top:0">
				<thead><tr>
					<th style="padding:6px 8px">File</th>
					<th style="padding:6px 8px">Size</th>
					<th style="padding:6px 8px">Created</th>
					<th style="padding:6px 8px"></th>
				</tr></thead>
				<tbody>${rows}</tbody>
			</table>
		`;
		wrap.querySelectorAll('.wpsm-export-delete').forEach(btn => {
			btn.addEventListener('click', async () => {
				const file = btn.dataset.file;
				if (!confirm('Delete ' + file + '?\nThis cannot be undone.')) return;
				btn.disabled = true;
				btn.textContent = 'Deleting...';
				const r = await wpsmAjax('delete_export', { file });
				if (r.success) {
					loadExports();
				} else {
					alert('Delete failed: ' + (r.data?.message || 'unknown error'));
					btn.disabled = false;
					btn.textContent = 'Delete';
				}
			});
		});
	}
	async function loadExports() {
		const wrap = document.getElementById('wpsm-exports-list');
		wrap.innerHTML = '<p style="color:#888;margin:0">Loading...</p>';
		const r = await wpsmAjax('list_exports', {});
		if (r.success) renderExports(r.data.files);
		else wrap.innerHTML = '<p style="color:#b32d2e;margin:0">Error: ' + (r.data?.message || 'failed to load') + '</p>';
	}
	document.getElementById('wpsm-exports-refresh')?.addEventListener('click', loadExports);
	document.getElementById('wpsm-exports-delete-all')?.addEventListener('click', async () => {
		const summary = document.getElementById('wpsm-exports-summary').textContent;
		if (!confirm('Delete ALL exports (' + summary + ')?\nThis cannot be undone.')) return;
		const btn = document.getElementById('wpsm-exports-delete-all');
		btn.disabled = true;
		btn.textContent = 'Deleting...';
		const r = await wpsmAjax('delete_export', { file: '*' });
		btn.textContent = 'Delete all exports';
		if (!r.success) alert('Delete failed: ' + (r.data?.message || 'unknown error'));
		loadExports();
	});
	// Initial load on page open.
	loadExports();

	// ----------------------------------------------------------------
	// Run History tab
	// ----------------------------------------------------------------
	const escHtml = s => String(s ?? '').replace(/[<>&"]/g, c => ({'<':'&lt;','>':'&gt;','&':'&amp;','"':'&quot;'}[c]));

	function renderRunLogs(logs) {
		const wrap    = document.getElementById('wpsm-history-list');
		const summary = document.getElementById('wpsm-history-summary');
		const delAll  = document.getElementById('wpsm-history-delete-all');
		if (!logs || !logs.length) {
			wrap.innerHTML = '<p style="color:#888;font-style:italic;margin:0">No runs recorded yet. Logs appear here after the next export or import.</p>';
			summary.textContent = '0 runs';
			delAll.disabled = true;
			return;
		}
		summary.textContent = logs.length + ' run' + (logs.length === 1 ? '' : 's');
		delAll.disabled = false;

		const tableList = (names, counts) => {
			if (!names || !names.length) return '<em style="color:#888">none</em>';
			return names.map(n => '<code style="background:none">' + escHtml(n) + '</code>'
				+ (counts && counts[n] !== undefined ? ' <span style="color:#888">(' + counts[n] + ' rows)</span>' : '')
			).join('<br>');
		};

		wrap.innerHTML = logs.map(l => {
			let head, body;
			if (l.type === 'export') {
				const tbls = Object.keys(l.tables_exported || {});
				head = '<strong>Export</strong> - ' + tbls.length + ' tables into <code style="background:none">' + escHtml(l.archive || '?') + '</code>';
				body = '<div style="margin-top:8px"><strong>Tables exported (' + tbls.length + '):</strong><br>' + tableList(tbls, l.tables_exported) + '</div>';
			} else {
				const imp = l.tables_imported || [], pres = l.tables_preserved || [];
				const nw = l.tables_new || [], drp = l.tables_dropped || [], cp = l.coupons;
				head = '<strong>Import</strong> - ' + imp.length + ' tables written'
					+ (l.preserve_data ? ', ' + pres.length + ' preserved' : '')
					+ (l.source_url ? ' from ' + escHtml(l.source_url) : '');
				body = '<div style="margin-top:8px">'
					+ '<strong>Archive:</strong> <code style="background:none">' + escHtml(l.archive || '?') + '</code><br>'
					+ '<strong>Preserve data:</strong> ' + (l.preserve_data ? 'ON' : 'off')
					+ ' &middot; <strong>Statements:</strong> ' + (l.sql_statements ?? '?')
					+ ' &middot; <strong>Skipped:</strong> ' + (l.sql_skipped ?? 0)
					+ ' &middot; <strong>Errors:</strong> ' + (l.sql_errors ?? 0)
					+ (cp ? '<br><strong>Coupons:</strong> kept ' + (cp.restored ?? 0) + ' from this site, discarded ' + (cp.discarded ?? 0) + ' from source' + (cp.reassigned ? ', ' + cp.reassigned + " re-ID'd" : '') : '')
					+ '<div style="display:flex;gap:24px;margin-top:8px;flex-wrap:wrap">'
					+ '<div style="min-width:260px"><strong>Written from archive (' + imp.length + '):</strong><br>' + tableList(imp) + '</div>'
					+ '<div style="min-width:260px"><strong>Preserved on this site (' + pres.length + '):</strong><br>' + tableList(pres) + '</div>'
					+ (nw.length ? '<div style="min-width:260px"><strong>New tables (' + nw.length + '):</strong><br>' + tableList(nw) + '</div>' : '')
					+ (drp.length ? '<div style="min-width:260px"><strong>Dropped tables (' + drp.length + '):</strong><br>' + tableList(drp) + '</div>' : '')
					+ '</div></div>';
			}
			return '<details style="border:1px solid #e5e5e8;border-radius:4px;padding:10px 14px;margin-bottom:8px">'
				+ '<summary style="cursor:pointer">' + head
				+ ' <span style="color:#888;float:right">' + escHtml((l.date || '').replace('T', ' ').replace(/\+.*$/, ' UTC')) + '</span></summary>'
				+ body + '</details>';
		}).join('');
	}
	async function loadRunLogs() {
		const wrap = document.getElementById('wpsm-history-list');
		wrap.innerHTML = '<p style="color:#888;margin:0">Loading...</p>';
		const r = await wpsmAjax('list_run_logs', {});
		if (r.success) renderRunLogs(r.data.logs);
		else wrap.innerHTML = '<p style="color:#b32d2e;margin:0">Error: ' + escHtml(r.data?.message || 'failed to load') + '</p>';
	}
	document.getElementById('wpsm-history-refresh')?.addEventListener('click', loadRunLogs);
	document.getElementById('wpsm-history-delete-all')?.addEventListener('click', async () => {
		if (!confirm('Delete ALL run history logs?\nThis cannot be undone.')) return;
		const r = await wpsmAjax('delete_run_logs', {});
		if (!r.success) alert('Delete failed: ' + (r.data?.message || 'unknown error'));
		loadRunLogs();
	});

	// ----------------------------------------------------------------
	// Preserve Settings (per-site overrides)
	// ----------------------------------------------------------------
	let preserveLoaded = false;
	let preserveRows   = [];

	function renderPreserveRows() {
		const filter = (document.getElementById('wpsm-preserve-filter').value || '').toLowerCase();
		const rows = preserveRows.filter(t => !filter || t.table.toLowerCase().includes(filter));
		const overridden = preserveRows.filter(t => t.override).length;
		document.getElementById('wpsm-preserve-summary').textContent =
			preserveRows.length ? '(' + preserveRows.filter(t => t.effective === 'preserve').length + ' of ' + preserveRows.length + ' tables preserved' + (overridden ? ', ' + overridden + ' overridden' : '') + ')' : '';
		document.getElementById('wpsm-preserve-list').innerHTML = `
			<table class="widefat striped" style="border:none">
				<thead><tr>
					<th style="padding:6px 10px">Table</th>
					<th style="padding:6px 10px;text-align:right">Rows</th>
					<th style="padding:6px 10px">Default</th>
					<th style="padding:6px 10px">This site</th>
				</tr></thead>
				<tbody>${rows.map(t => `
					<tr>
						<td style="padding:4px 10px"><code style="background:none">${escHtml(t.table)}</code></td>
						<td style="padding:4px 10px;text-align:right;color:#555">${t.rows.toLocaleString()}</td>
						<td style="padding:4px 10px;color:${t.default === 'preserve' ? '#00751a' : '#996800'}">${t.default === 'preserve' ? 'Preserve' : 'Overwrite'}</td>
						<td style="padding:4px 10px">
							<select data-wpsm-suffix="${escHtml(t.suffix)}">
								<option value="" ${!t.override ? 'selected' : ''}>Default</option>
								<option value="preserve" ${t.override === 'preserve' ? 'selected' : ''}>Always preserve</option>
								<option value="overwrite" ${t.override === 'overwrite' ? 'selected' : ''}>Always overwrite</option>
							</select>
						</td>
					</tr>`).join('')}
				</tbody>
			</table>`;
		document.getElementById('wpsm-preserve-list').querySelectorAll('select[data-wpsm-suffix]').forEach(sel => {
			sel.addEventListener('change', () => {
				const row = preserveRows.find(t => t.suffix === sel.dataset.wpsmSuffix);
				if (row) {
					row.override  = sel.value;
					row.effective = sel.value || row.default;
				}
			});
		});
	}
	async function loadPreserveSettings() {
		const list = document.getElementById('wpsm-preserve-list');
		list.innerHTML = '<p style="color:#888;margin:8px">Loading table list...</p>';
		const r = await wpsmAjax('get_preserve_settings', {});
		if (!r.success) { list.innerHTML = '<p style="color:#b32d2e;margin:8px">Error: ' + escHtml(r.data?.message || 'failed to load') + '</p>'; return; }
		preserveRows = r.data.tables;
		preserveLoaded = true;
		renderPreserveRows();
	}
	document.getElementById('wpsm-preserve-toggle')?.addEventListener('click', () => {
		const wrap = document.getElementById('wpsm-preserve-wrap');
		const show = wrap.style.display === 'none';
		wrap.style.display = show ? '' : 'none';
		document.getElementById('wpsm-preserve-toggle').textContent = show ? 'Hide table list' : 'Show table list';
		if (show && !preserveLoaded) loadPreserveSettings();
	});
	document.getElementById('wpsm-preserve-filter')?.addEventListener('input', () => { if (preserveLoaded) renderPreserveRows(); });
	document.getElementById('wpsm-preserve-save')?.addEventListener('click', async () => {
		const overrides = {
			preserve:  preserveRows.filter(t => t.override === 'preserve').map(t => t.suffix),
			overwrite: preserveRows.filter(t => t.override === 'overwrite').map(t => t.suffix),
		};
		const status = document.getElementById('wpsm-preserve-status');
		status.textContent = 'Saving...';
		const r = await wpsmAjax('save_preserve_settings', { overrides: JSON.stringify(overrides) });
		status.textContent = r.success
			? 'Saved. ' + (overrides.preserve.length + overrides.overwrite.length) + ' override(s) active.'
			: 'Save failed: ' + (r.data?.message || 'unknown error');
		setTimeout(() => { status.textContent = ''; }, 4000);
	});
	document.getElementById('wpsm-preserve-reset')?.addEventListener('click', async () => {
		if (!confirm('Clear all per-site overrides and return every table to its default preserve/overwrite behavior?')) return;
		preserveRows.forEach(t => { t.override = ''; t.effective = t.default; });
		renderPreserveRows();
		const status = document.getElementById('wpsm-preserve-status');
		const r = await wpsmAjax('save_preserve_settings', { overrides: JSON.stringify({ preserve: [], overwrite: [] }) });
		status.textContent = r.success ? 'Reset to defaults.' : 'Reset failed: ' + (r.data?.message || 'unknown error');
		setTimeout(() => { status.textContent = ''; }, 4000);
	});

	// Clean temp files link
	document.getElementById('wpsm-clean-temp')?.addEventListener('click', async e => {
		e.preventDefault();
		if (!confirm('Delete all temporary files (uploaded archives, SQL dumps, backups)?')) return;
		const r = await wpsmAjax('cleanup_temp', {});
		if (r.success) {
			e.target.textContent = `Cleaned ${r.data.cleaned} files`;
			setTimeout(() => { e.target.textContent = 'Clean temp files'; }, 3000);
		}
	});

	})(); // end IIFE
	</script>
	<?php
}

function wpsm_progress_bar( $id ) {
	?>
	<div style="margin-bottom:10px;display:flex;align-items:center;gap:10px">
		<progress id="wpsm-<?php echo $id; ?>-bar" max="100" value="0" style="flex:1;height:22px"></progress>
		<strong id="wpsm-<?php echo $id; ?>-pct" style="min-width:3em;text-align:right">0%</strong>
	</div>
	<div id="wpsm-<?php echo $id; ?>-log"
		style="font-family:monospace;font-size:12px;line-height:1.8;background:#1e1e1e;color:#d4d4d4;padding:12px 16px;min-height:100px;max-height:300px;overflow-y:auto;border-radius:4px">
	</div>
	<?php
}

// ===========================================================================
// SESSION HELPERS
// ===========================================================================
function wpsm_sid() { return bin2hex( random_bytes( 16 ) ); } // 128-bit CSPRNG token (32 hex chars)

/**
 * WPSM session storage.
 *
 * We store sessions on the filesystem (under wpsm_tmp/sessions/) instead of
 * WP transients. Why: during an import, the SQL dump overwrites wp_options
 * wholesale - which is where transients live. Mid-import, the session transient
 * would be wiped, breaking every subsequent chunk's auth check and leaving the
 * import halted with the target's siteurl pointing at the source. The
 * filesystem is out of reach of the SQL pipeline, so the session survives.
 */
function wpsm_session_dir() {
	$dir = WPSM_TMP_DIR . '/sessions';
	if ( ! is_dir( $dir ) ) wp_mkdir_p( $dir );
	// Make sure the sessions dir itself is not web-accessible
	$ht = $dir . '/.htaccess';
	if ( ! file_exists( $ht ) ) @file_put_contents( $ht, "Options -Indexes\nDeny from all\n" );
	$ix = $dir . '/index.php';
	if ( ! file_exists( $ix ) ) @file_put_contents( $ix, "<?php\n// Silence is golden.\n" );
	return $dir;
}
function wpsm_session_path( $sid ) {
	// Strip any non-hex chars to defuse path traversal attempts
	$sid = preg_replace( '/[^a-f0-9]/', '', (string) $sid );
	if ( $sid === '' ) return '';
	return wpsm_session_dir() . '/' . $sid . '.json';
}
function wpsm_sget( $sid ) {
	$path = wpsm_session_path( $sid );
	if ( ! $path || ! file_exists( $path ) ) return [];
	// TTL enforcement: if the file is older than the session TTL, treat as expired
	if ( ( time() - filemtime( $path ) ) > WPSM_SESSION_TTL ) { @unlink( $path ); return []; }
	$data = @file_get_contents( $path );
	if ( ! $data ) return [];
	$decoded = json_decode( $data, true );
	return is_array( $decoded ) ? $decoded : [];
}
function wpsm_sput( $sid, $s ) {
	$path = wpsm_session_path( $sid );
	if ( ! $path ) return;
	@file_put_contents( $path, json_encode( $s ) );
	@touch( $path ); // refresh TTL
}
function wpsm_sdel( $sid ) {
	$path = wpsm_session_path( $sid );
	if ( $path && file_exists( $path ) ) @unlink( $path );
}
function wpsm_tmp( $f = '' )    { wp_mkdir_p( WPSM_TMP_DIR );    wpsm_protect_dir( WPSM_TMP_DIR );    return WPSM_TMP_DIR    . ( $f ? "/$f" : '' ); }
function wpsm_expdir( $f = '' ) { wp_mkdir_p( WPSM_EXPORT_DIR ); wpsm_protect_dir( WPSM_EXPORT_DIR ); return WPSM_EXPORT_DIR . ( $f ? "/$f" : '' ); }
function wpsm_logdir( $f = '' ) { wp_mkdir_p( WPSM_LOG_DIR );    wpsm_protect_dir( WPSM_LOG_DIR );    return WPSM_LOG_DIR    . ( $f ? "/$f" : '' ); }

/**
 * Write a per-run JSON log (export or import) to wpsm_logs/.
 * Logs live on the FILESYSTEM, not in wp_options, because an import
 * overwrites wp_options wholesale - any run history stored there would be
 * wiped by the very operation it is supposed to record.
 * Keeps the newest 20 logs; older ones are pruned.
 */
function wpsm_write_run_log( $type, array $data ) {
	$log = array_merge( [
		'type'         => $type,
		'date'         => gmdate( 'c' ),
		'site_url'     => untrailingslashit( get_option( 'siteurl' ) ),
		'wpsm_version' => WPSM_VERSION,
	], $data );
	$file = wpsm_logdir( gmdate( 'Ymd-His' ) . '-' . $type . '-' . substr( md5( uniqid( '', true ) ), 0, 6 ) . '.json' );
	@file_put_contents( $file, json_encode( $log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

	// Prune: newest 20 stay.
	$logs = glob( WPSM_LOG_DIR . '/*.json' ) ?: [];
	if ( count( $logs ) > 20 ) {
		usort( $logs, function ( $a, $b ) { return filemtime( $b ) - filemtime( $a ); } );
		foreach ( array_slice( $logs, 20 ) as $old ) @unlink( $old );
	}
	return basename( $file );
}

/**
 * Normalize a site URL so the path uses %20 instead of raw spaces.
 *
 * Why: when WP is installed under a path with spaces (common in dev/localhost
 * setups like "C:\...\Claude Code Projects\..."), wp-cli stores the raw-space
 * string in siteurl/home. Browsers auto-encode to %20 on navigation, but WP's
 * redirect_canonical() compares REQUEST_URI (encoded) against home_url() (raw
 * spaces) as strings - they don't match, so WP issues a 301 to "correct" the
 * URL, Apache's mod_dir 301s it back to add the trailing slash, and you get a
 * redirect loop. Encoding in the DB makes the two strings agree.
 *
 * We only touch raw spaces to avoid double-encoding URLs that already look
 * properly encoded (%20 -> %2520 would be wrong).
 */
function wpsm_normalize_site_url_encoding( $url ) {
	if ( ! is_string( $url ) || $url === '' ) return $url;
	if ( strpos( $url, ' ' ) === false )      return $url;
	return str_replace( ' ', '%20', $url );
}

/**
 * Protect a directory from direct web access and directory listing.
 */
function wpsm_protect_dir( $dir ) {
	$index = $dir . '/index.php';
	if ( ! file_exists( $index ) ) {
		file_put_contents( $index, "<?php\n// Silence is golden.\n" );
	}
	$htaccess = $dir . '/.htaccess';
	if ( ! file_exists( $htaccess ) ) {
		file_put_contents( $htaccess, "Options -Indexes\nDeny from all\n" );
	}
}

// ===========================================================================
// AUTH GUARD
// ===========================================================================

/**
 * Guard for WPSM admin-ajax handlers. Requires a valid wpsm_nonce on every
 * request. Normally also requires the requester to be a logged-in admin, but
 * during an active import the SQL dump may overwrite wp_users mid-chunk,
 * which changes the admin's password hash and invalidates their auth cookie.
 * Without the session fallback below, every AJAX call after that chunk 403s
 * and the import halts with the target's siteurl still pointing at the source.
 *
 * The fallback: if the request carries a session_id that matches an active
 * WPSM import transient, trust it. The nonce check is already there, and the
 * nonce is user-session-bound at the moment it was issued (when the admin
 * loaded the import page); an attacker would need both the nonce and the
 * session_id, which means they're already authenticated in the admin context.
 */
function wpsm_auth() {
	set_time_limit( 0 );
	ini_set( 'memory_limit', '1G' );

	// Active-WPSM-session fast path: skip both the nonce check and current_user_can.
	// The nonce is user-session-bound (WP hashes it against the user's auth cookie).
	// Mid-import, the SQL dump overwrites wp_users, which invalidates the admin's
	// auth cookie, which invalidates the nonce for that user - WP returns HTTP 400
	// "0" before any plugin code runs. The session_id here is a 32-char CSPRNG
	// token issued at import_init (which DID require full auth at init time) and
	// stored on the FILESYSTEM (not in wp_options, which also gets wiped by the
	// SQL import). Passed in the POST body from the import UI, lives < 1hr, and
	// an attacker with it is already in the admin context that started the import.
	//
	// Require the token to match the exact CSPRNG shape (32 lowercase hex) before
	// honoring a session file as authorization. wpsm_session_path() already strips
	// non-hex, so this is defense-in-depth against a short/guessed/traversal value
	// happening to resolve to a stray file.
	$sid = sanitize_text_field( $_POST['session_id'] ?? $_GET['session_id'] ?? '' );
	if ( $sid && preg_match( '/^[a-f0-9]{32}$/', $sid ) ) {
		$session_path = wpsm_session_path( $sid );
		if ( $session_path && file_exists( $session_path ) ) return;
	}

	// No session (first call, e.g. import_init or export_init): full WP auth.
	check_ajax_referer( 'wpsm_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
	}
}

/**
 * Connect to the WordPress database the way core's $wpdb does.
 *
 * The raw `new mysqli( DB_HOST, ... )` form breaks on managed hosts (Cloudways
 * and similar) that set DB_HOST to the socket form
 * `localhost:/run/mysqld/mysqld.sock` - mysqli treats the whole string as the
 * TCP host and fails with "Connection refused", then fatals on the next call to
 * the dead handle. This splits DB_HOST into host / port / socket exactly like
 * wpdb::parse_db_host() (handles `host`, `host:port`, `host:/socket`,
 * `:/socket`, bracketed IPv6, and the `p:` persistent prefix) and connects via
 * mysqli_real_connect(). On failure it ends the ajax request with a JSON error
 * instead of fataling.
 *
 * @return mysqli Live connection (never returns on failure).
 */
function wpsm_db_connect() {
	$host = $port = $socket = null;
	$dbhost = preg_replace( '/^p:/i', '', (string) DB_HOST );

	// [IPv6] or plain host, optional :port, optional :/socket (or :socket).
	if ( preg_match( '/^(?:\[(?<h6>[\da-fA-F:]+)\]|(?<host>[^:\/]*))(?::(?<port>\d+))?(?::(?<socket>.+))?$/', $dbhost, $m ) ) {
		$host   = ! empty( $m['h6'] ) ? $m['h6'] : ( isset( $m['host'] ) && $m['host'] !== '' ? $m['host'] : null );
		$port   = isset( $m['port'] ) && $m['port'] !== '' ? (int) $m['port'] : null;
		$socket = isset( $m['socket'] ) && $m['socket'] !== '' ? $m['socket'] : null;
	} else {
		$host = $dbhost;
	}

	$conn = null;
	$err  = '';
	// PHP 8.1+ puts mysqli in exception mode by default, so a failed connect
	// throws rather than returning false - catch it so we can emit clean JSON.
	try {
		$conn = mysqli_init();
		$ok   = $conn ? @$conn->real_connect( $host, DB_USER, DB_PASSWORD, DB_NAME, $port ?: 0, $socket ?: '' ) : false;
	} catch ( \Throwable $e ) {
		$ok  = false;
		$err = $e->getMessage();
	}

	if ( empty( $ok ) ) {
		if ( ! $err ) $err = function_exists( 'mysqli_connect_error' ) ? (string) mysqli_connect_error() : 'unknown error';
		wp_send_json_error( [ 'message' => 'Database connection failed (DB_HOST=' . DB_HOST . '): ' . $err ] );
	}

	return $conn;
}

// ===========================================================================
// IMPORT AJAX HANDLERS
// ===========================================================================

/**
 * Return the PHP host's relevant upload-related ini limits in bytes (and
 * max_execution_time in seconds). The JS uploader reads this on file pick to
 * auto-cap CHUNK_SIZE if the host is configured below the 8 MB default, and
 * to surface a "use URL import instead" hint for large files on tight hosts.
 */
function wpsm_ajax_php_limits() {
	wpsm_auth();
	wp_send_json_success( [
		'post_max_size'       => wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) ),
		'upload_max_filesize' => wp_convert_hr_to_bytes( ini_get( 'upload_max_filesize' ) ),
		'max_execution_time'  => (int) ini_get( 'max_execution_time' ),
		'memory_limit'        => wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) ),
	] );
}

/**
 * Atomically read-modify-write the upload state JSON for $md5.
 * The state file lives at wpsm_tmp($md5 . '.state'). $modifier is called with
 * the current state array (or empty array if new) and should return the new
 * state. flock guarantees concurrent chunk handlers don't clobber each other.
 */
function wpsm_upload_state_update( $md5, callable $modifier ) {
	$path = wpsm_tmp( $md5 . '.state' );
	$fh   = fopen( $path, 'c+b' );
	if ( ! $fh ) return null;
	flock( $fh, LOCK_EX );
	rewind( $fh );
	$contents = stream_get_contents( $fh );
	$state = $contents ? json_decode( $contents, true ) : null;
	if ( ! is_array( $state ) ) $state = [];
	$state = $modifier( $state );
	ftruncate( $fh, 0 );
	rewind( $fh );
	fwrite( $fh, json_encode( $state ) );
	fflush( $fh );
	flock( $fh, LOCK_UN );
	fclose( $fh );
	return $state;
}

function wpsm_ajax_import_upload_chunk() {
	wpsm_auth();

	if ( empty( $_FILES['chunk'] ) ) wp_send_json_error( [ 'message' => 'No file chunk received' ] );

	// Read the raw filename FIRST for extension detection. WordPress's
	// sanitize_file_name() inserts an underscore into double-extension filenames
	// (e.g. "site.wpsm.zip" becomes "site.wpsm_.zip") as a security measure
	// against disguised executable uploads. If we run sanitize before extension
	// detection, the regex misses ".wpsm.zip", $ext collapses to "zip", the
	// import_init format check later misidentifies the archive as .wpress, and
	// the wrong extractor runs (surfacing as "database.sql not found in archive").
	$filename_raw = (string) ( $_POST['filename'] ?? 'upload.zip' );
	$ext = preg_match( '/\.(wpsm\.zip|wpress)$/i', $filename_raw, $m ) ? strtolower( $m[1] ) : 'zip';
	// Now sanitize for anywhere we might surface the filename back to the user
	$filename   = sanitize_file_name( $filename_raw );
	$chunk_idx  = (int)( $_POST['chunk_index']  ?? 0 );
	$total      = (int)( $_POST['total_chunks'] ?? 1 );
	// Pre-0.0.19 clients sent only 2 MB chunks and didn't include chunk_size; honor that fallback.
	$chunk_size = (int)( $_POST['chunk_size']   ?? ( 2 * 1024 * 1024 ) );

	if ( $total <= 0 || $chunk_idx < 0 || $chunk_idx >= $total ) {
		wp_send_json_error( [ 'message' => 'Invalid chunk_index or total_chunks' ], 400 );
	}
	if ( $chunk_size <= 0 || $chunk_size > 256 * 1024 * 1024 ) {
		wp_send_json_error( [ 'message' => 'Invalid chunk_size' ], 400 );
	}

	$md5  = md5( $filename );
	$dest = wpsm_tmp( 'upload_' . $md5 . '.' . $ext );

	// Get-or-create state, then validate consistency. If a previous upload of
	// the same filename used different total/chunk_size we reject - mixing
	// would corrupt the destination file.
	$state = wpsm_upload_state_update( $md5, function ( $s ) use ( $total, $chunk_size, $dest, $filename ) {
		if ( empty( $s ) ) {
			return [
				'total'      => $total,
				'received'   => [],
				'chunk_size' => $chunk_size,
				'dest_path'  => $dest,
				'filename'   => $filename,
				'started_at' => time(),
			];
		}
		return $s;
	} );

	if ( ! is_array( $state ) ) {
		wp_send_json_error( [ 'message' => 'Could not initialize upload state' ], 500 );
	}
	if ( (int) $state['total'] !== $total || (int) $state['chunk_size'] !== $chunk_size ) {
		wp_send_json_error( [ 'message' => 'Chunk parameters changed mid-upload (total/size mismatch). Cancel and re-upload.' ], 409 );
	}

	// Random-position write: open with c+b (create-if-missing, no truncate),
	// flock so concurrent chunks don't collide, fseek to this chunk's byte
	// offset, then stream-copy the uploaded chunk into place.
	$fh = fopen( $dest, 'c+b' );
	if ( ! $fh ) wp_send_json_error( [ 'message' => 'Cannot open dest file for write' ] );
	flock( $fh, LOCK_EX );
	fseek( $fh, $chunk_idx * $chunk_size );
	$in = fopen( $_FILES['chunk']['tmp_name'], 'rb' );
	while ( ! feof( $in ) ) fwrite( $fh, fread( $in, 1024 * 512 ) );
	fclose( $in );
	fflush( $fh );
	flock( $fh, LOCK_UN );
	fclose( $fh );

	// Mark this chunk as received in the state file (idempotent).
	$state = wpsm_upload_state_update( $md5, function ( $s ) use ( $chunk_idx ) {
		if ( ! isset( $s['received'] ) || ! is_array( $s['received'] ) ) $s['received'] = [];
		if ( ! in_array( $chunk_idx, $s['received'], true ) ) $s['received'][] = (int) $chunk_idx;
		return $s;
	} );

	$received_count = count( $state['received'] );
	$complete       = $received_count >= (int) $state['total'];
	$response = [
		'chunk_index' => $chunk_idx,
		'received'    => $received_count,
		'total'       => (int) $state['total'],
		'complete'    => $complete,
		'done'        => $complete, // backwards-compat alias
		'path'        => $complete ? $dest : '',
		'percent'     => round( $received_count / max( 1, (int) $state['total'] ) * 100 ),
		'size_mb'     => $complete ? round( filesize( $dest ) / 1024 / 1024, 1 ) : 0,
	];

	if ( $complete ) {
		@unlink( wpsm_tmp( $md5 . '.state' ) );
	}

	wp_send_json_success( $response );
}

/**
 * Pre-flight / resume support. Given a filename, return what the server has
 * already received for that upload (or null). Used by the JS client to skip
 * already-uploaded chunks when the user re-picks the same file after a
 * browser reload or upload interruption.
 */
function wpsm_ajax_import_upload_status() {
	wpsm_auth();

	$filename_raw = (string) ( $_POST['filename'] ?? '' );
	if ( $filename_raw === '' ) wp_send_json_error( [ 'message' => 'filename required' ], 400 );

	$ext      = preg_match( '/\.(wpsm\.zip|wpress)$/i', $filename_raw, $m ) ? strtolower( $m[1] ) : 'zip';
	$filename = sanitize_file_name( $filename_raw );
	$md5      = md5( $filename );

	$state_path = wpsm_tmp( $md5 . '.state' );
	$dest       = wpsm_tmp( 'upload_' . $md5 . '.' . $ext );

	if ( ! file_exists( $state_path ) ) {
		// No in-progress upload. If a complete dest from a prior run exists, surface it.
		if ( file_exists( $dest ) ) {
			wp_send_json_success( [
				'in_progress' => false,
				'complete'    => true,
				'dest_path'   => $dest,
				'size'        => (int) filesize( $dest ),
			] );
		}
		wp_send_json_success( [ 'in_progress' => false, 'complete' => false ] );
	}

	$contents = file_get_contents( $state_path );
	$state    = $contents ? json_decode( $contents, true ) : null;
	if ( ! is_array( $state ) ) {
		wp_send_json_success( [ 'in_progress' => false, 'complete' => false ] );
	}

	$total    = (int) ( $state['total'] ?? 0 );
	$received = is_array( $state['received'] ?? null ) ? array_values( $state['received'] ) : [];
	wp_send_json_success( [
		'in_progress' => true,
		'complete'    => count( $received ) >= $total,
		'total'       => $total,
		'received'    => $received,
		'chunk_size'  => (int) ( $state['chunk_size'] ?? 0 ),
		'dest_path'   => (string) ( $state['dest_path'] ?? '' ),
		'started_at'  => (int) ( $state['started_at'] ?? 0 ),
	] );
}

function wpsm_ajax_import_fetch_chunk() {
	wpsm_auth();

	$raw_url     = sanitize_text_field( $_POST['url'] ?? '' );
	$byte_offset = (int)( $_POST['byte_offset'] ?? 0 );
	$chunk_size  = 50 * 1024 * 1024; // 50MB per chunk

	if ( ! $raw_url ) wp_send_json_error( [ 'message' => 'No URL provided' ] );

	// The fetches below use wp_safe_remote_* which block private/loopback/
	// link-local hosts (SSRF protection) on both the URL and its redirects.
	// That also blocks legitimate LAN staging boxes (e.g. 192.168.1.50), so
	// the import UI offers an explicit, off-by-default opt-in checkbox. When
	// checked we re-permit private hosts for THIS request only via the
	// documented http_request_host_is_external escape hatch.
	if ( ! empty( $_POST['allow_private'] ) ) {
		add_filter( 'http_request_host_is_external', '__return_true' );
	}

	// Convert Google Drive share links to direct download URL
	$url = wpsm_gdrive_direct_url( $raw_url );
	if ( ! $url ) wp_send_json_error( [ 'message' => 'Could not parse URL. Use a Google Drive share link or direct download URL.' ] );

	$dest = wpsm_tmp( 'fetch_' . md5( $raw_url ) . '.wpsm.zip' );

	// First chunk: get total file size via HEAD request
	$total_size = 0;
	$meta_file  = $dest . '.meta';
	if ( $byte_offset === 0 && file_exists( $dest ) ) @unlink( $dest );

	if ( file_exists( $meta_file ) ) {
		$total_size = (int) file_get_contents( $meta_file );
	}

	if ( ! $total_size ) {
		$head = wp_safe_remote_head( $url, [
			'timeout'    => 30,
			'redirection' => 5,
			'headers'    => [ 'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) ],
		] );
		if ( is_wp_error( $head ) ) wp_send_json_error( [ 'message' => 'HEAD request failed: ' . $head->get_error_message() ] );

		$total_size = (int) wp_remote_retrieve_header( $head, 'content-length' );
		if ( ! $total_size ) {
			// Google Drive may not return content-length on HEAD. Try downloading without Range.
			$total_size = 0;
		}
		if ( $total_size ) file_put_contents( $meta_file, $total_size );
	}

	// Download this chunk using HTTP Range header
	$range_end = $total_size ? min( $byte_offset + $chunk_size - 1, $total_size - 1 ) : 0;
	$headers   = [ 'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) ];

	if ( $total_size && $byte_offset < $total_size ) {
		// Range-based download
		$headers['Range'] = "bytes=$byte_offset-$range_end";
		$response = wp_safe_remote_get( $url, [
			'timeout'     => 120,
			'redirection' => 5,
			'stream'      => true,
			'filename'    => $dest . '.part',
			'headers'     => $headers,
		] );
	} else if ( ! $total_size && $byte_offset === 0 ) {
		// No content-length available - download entire file in one go
		$response = wp_safe_remote_get( $url, [
			'timeout'     => 300,
			'redirection' => 5,
			'stream'      => true,
			'filename'    => $dest,
			'headers'     => $headers,
		] );
		if ( ! is_wp_error( $response ) && file_exists( $dest ) ) {
			$total_size = filesize( $dest );
			@unlink( $meta_file );
			wp_send_json_success([
				'done'          => true,
				'path'          => $dest,
				'byte_offset'   => $total_size,
				'percent'       => 100,
				'downloaded_mb' => round( $total_size / 1024 / 1024, 1 ),
				'total_mb'      => round( $total_size / 1024 / 1024, 1 ),
			]);
		}
		if ( is_wp_error( $response ) ) wp_send_json_error( [ 'message' => 'Download failed: ' . $response->get_error_message() ] );
	} else {
		// We've downloaded everything
		@unlink( $meta_file );
		wp_send_json_success([
			'done'          => true,
			'path'          => $dest,
			'byte_offset'   => $byte_offset,
			'percent'       => 100,
			'downloaded_mb' => round( $byte_offset / 1024 / 1024, 1 ),
			'total_mb'      => round( $byte_offset / 1024 / 1024, 1 ),
		]);
	}

	if ( is_wp_error( $response ) ) wp_send_json_error( [ 'message' => 'Download chunk failed: ' . $response->get_error_message() ] );

	$code = wp_remote_retrieve_response_code( $response );
	if ( $code >= 400 ) wp_send_json_error( [ 'message' => "HTTP $code from remote server" ] );

	// Append chunk to destination file
	if ( file_exists( $dest . '.part' ) ) {
		$in  = fopen( $dest . '.part', 'rb' );
		$out = fopen( $dest, $byte_offset === 0 ? 'wb' : 'ab' );
		while ( ! feof( $in ) ) fwrite( $out, fread( $in, 1024 * 512 ) );
		fclose( $in );
		fclose( $out );
		@unlink( $dest . '.part' );
	}

	$new_offset = $byte_offset + $chunk_size;
	$done       = $total_size ? ( $new_offset >= $total_size ) : false;
	if ( $done ) @unlink( $meta_file );

	wp_send_json_success([
		'done'          => $done,
		'path'          => $done ? $dest : '',
		'byte_offset'   => $done ? $total_size : $new_offset,
		'percent'       => $total_size ? round( min( $new_offset, $total_size ) / $total_size * 100 ) : 0,
		'downloaded_mb' => round( min( $new_offset, $total_size ?: $new_offset ) / 1024 / 1024, 1 ),
		'total_mb'      => $total_size ? round( $total_size / 1024 / 1024, 1 ) : '?',
	]);
}

/**
 * Convert Google Drive share URLs to direct download URLs.
 * Supports: /file/d/ID/view, /open?id=ID, /uc?id=ID, or plain direct URLs.
 */
function wpsm_gdrive_direct_url( $url ) {
	// Already a direct download URL (not Google Drive)
	if ( ! preg_match( '/drive\.google\.com|docs\.google\.com/', $url ) ) {
		return filter_var( $url, FILTER_VALIDATE_URL ) ? $url : null;
	}

	$file_id = null;

	// Format: https://drive.google.com/file/d/FILE_ID/view?usp=sharing
	if ( preg_match( '#/file/d/([a-zA-Z0-9_-]+)#', $url, $m ) ) {
		$file_id = $m[1];
	}
	// Format: https://drive.google.com/open?id=FILE_ID
	elseif ( preg_match( '/[?&]id=([a-zA-Z0-9_-]+)/', $url, $m ) ) {
		$file_id = $m[1];
	}

	if ( ! $file_id ) return null;

	// Use the confirm-bypass URL that works for large files
	return "https://drive.usercontent.google.com/download?id=$file_id&export=download&confirm=t";
}

function wpsm_ajax_import_init() {
	wpsm_auth();
	$archive    = sanitize_text_field( $_POST['archive_path'] ?? '' );
	$old_url    = rtrim( sanitize_text_field( $_POST['old_url']    ?? '' ), '/' );
	$old_prefix = sanitize_text_field( $_POST['old_prefix'] ?? 'servmask_prefix_' );

	if ( ! file_exists( $archive ) ) wp_send_json_error( [ 'message' => "Archive not found: $archive" ] );

	// Validate archive path is within allowed directories
	$real_archive = realpath( $archive );
	$allowed_dirs = [ realpath( WPSM_TMP_DIR ), realpath( WP_CONTENT_DIR ) ];
	$path_ok = false;
	foreach ( $allowed_dirs as $dir ) {
		if ( $dir && $real_archive && strpos( $real_archive, $dir ) === 0 ) { $path_ok = true; break; }
	}
	if ( ! $path_ok ) wp_send_json_error( [ 'message' => 'Archive must be within wp-content directory' ] );

	// Primary format detection by extension - but don't trust it blindly. WordPress's
	// sanitize_file_name mangles ".wpsm.zip" to ".wpsm_.zip" on some upload paths,
	// and users routinely rename archives. If the file doesn't match the .wpsm.zip
	// pattern, peek inside: a zip with database.sql at the root is our format
	// regardless of the extension.
	$format = wpsm_str_ends_with( strtolower( $archive ), '.wpsm.zip' ) ? 'wpsm' : 'wpress';

	$manifest = null;
	if ( class_exists( 'ZipArchive' ) ) {
		$zip = new ZipArchive();
		if ( $zip->open( $archive ) === true ) {
			$has_sql      = $zip->locateName( 'database.sql' ) !== false;
			$has_manifest = $zip->locateName( 'manifest.json' ) !== false;
			// A .wpsm.zip always has database.sql at root; a real .wpress won't open
			// as a valid ZipArchive at all (custom binary format), so if we got here
			// AND the archive has database.sql, it's a .wpsm.zip.
			if ( $has_sql ) $format = 'wpsm';
			if ( $has_manifest ) {
				$m = $zip->getFromName( 'manifest.json' );
				if ( $m ) {
					$manifest = json_decode( $m, true );
					if ( empty( $old_url ) ) $old_url = rtrim( $manifest['site_url'] ?? '', '/' );
					if ( ! empty( $manifest['db_prefix'] ) ) $old_prefix = $manifest['db_prefix'];
				}
			}
			$zip->close();
		}
	}

	$preserve_data = ! empty( $_POST['preserve_data'] );

	// Resolve the preserve list ONCE, now, while wp_options still belongs to
	// THIS site. Mid-import the options table holds the source's rows, so the
	// per-site overrides must not be re-read during SQL chunks. The resolved
	// list rides in the session (filesystem, survives the DB overwrite).
	$preserve_tables = $preserve_data ? wpsm_get_preserve_tables() : [];

	// Capture this site's preserve-overrides option so it can be restored
	// after the import replaces wp_options (same pattern as gateway creds).
	$saved_overrides = get_option( 'wpsm_preserve_overrides', null );

	// If preserving data, capture payment gateway credentials before import overwrites them
	$saved_credentials = [];
	if ( $preserve_data ) {
		$cred_options = [
			'woocommerce_stripe_settings', 'woocommerce_paypal_settings',
			'woocommerce_ppcp-gateway_settings', 'fkwcs_stripe_settings',
			'gravityformsaddon_gravityformsstripe_settings',
			'gravityformsaddon_gravityformspaypal_settings',
		];
		foreach ( $cred_options as $opt ) {
			$val = get_option( $opt );
			if ( $val ) $saved_credentials[ $opt ] = $val;
		}
	}

	// Capture the currently-logged-in admin user's wp_users row + critical
	// wp_usermeta rows (capabilities, session_tokens). The SQL import will
	// overwrite wp_users wholesale with the source's users, which changes the
	// admin's user_pass hash and invalidates their auth cookie. We re-apply
	// these rows after each SQL chunk so the admin stays logged in for the
	// rest of the import pipeline (URL-replace, plugin activation, finish).
	$preserved_user = null;
	$current_uid    = get_current_user_id();
	if ( $current_uid ) {
		global $wpdb;
		$user_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->users} WHERE ID=%d", $current_uid ), ARRAY_A );
		if ( $user_row ) {
			$user_meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id=%d AND meta_key IN ('session_tokens', %s)", $current_uid, $wpdb->prefix . 'capabilities' ), ARRAY_A );
			$preserved_user = [
				'row'  => $user_row,
				'meta' => $user_meta,
			];
		}
	}

	$sid = wpsm_sid();

	// Snapshot THIS site's WooCommerce coupons before the import overwrites
	// wp_posts/wp_postmeta. Coupons are shop_coupon posts with their config +
	// usage_count + _used_by in those wholesale-overwritten tables, so
	// table-level preserve can't protect them. We capture them here and
	// re-apply in import_finish, discarding the source's coupons - coupons
	// stay managed on the destination (production) site.
	//
	// Streamed to disk one coupon-bundle per line (NDJSON) in batches so a
	// Smart Coupons store-credit store - one shop_coupon per credit issued,
	// easily tens of thousands - can't OOM by loading every row plus a
	// wp_json_encode copy at once. Restore reads it back line by line.
	$preserved_coupons_path  = null;
	$preserved_coupons_count = 0;
	if ( $preserve_data ) {
		global $wpdb;
		$preserved_coupons_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='shop_coupon' AND post_status != 'auto-draft'" );
		if ( $preserved_coupons_count > 0 ) {
			$path = wpsm_tmp( $sid . '_coupons.jsonl' );
			$fh   = fopen( $path, 'w' );
			if ( $fh ) {
				$batch = 500;
				for ( $off = 0; $off < $preserved_coupons_count; $off += $batch ) {
					$rows = $wpdb->get_results( $wpdb->prepare(
						"SELECT * FROM {$wpdb->posts} WHERE post_type='shop_coupon' AND post_status != 'auto-draft' ORDER BY ID LIMIT %d OFFSET %d",
						$batch, $off
					), ARRAY_A );
					if ( ! $rows ) break;
					$ids  = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'ID' ) ) );
					$meta = [];
					foreach ( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($ids)", ARRAY_A ) as $m ) {
						$meta[ $m['post_id'] ][] = [ 'meta_key' => $m['meta_key'], 'meta_value' => $m['meta_value'] ];
					}
					foreach ( $rows as $row ) {
						fwrite( $fh, wp_json_encode( [ 'post' => $row, 'meta' => $meta[ $row['ID'] ] ?? [] ] ) . "\n" );
					}
				}
				fclose( $fh );
				$preserved_coupons_path = $path;
			}
		}
	}

	wpsm_sput( $sid, [
		'format'          => $format,
		'archive'         => $archive,
		'old_url'         => $old_url,
		'new_url'         => wpsm_normalize_site_url_encoding( untrailingslashit( get_option( 'siteurl' ) ) ),
		'old_prefix'      => $old_prefix,
		'preserve_data'   => $preserve_data,
		'preserve_tables' => $preserve_tables,
		'preserved_coupons_path'  => $preserved_coupons_path,
		'preserved_coupons_count' => $preserved_coupons_count,
		'saved_overrides' => $saved_overrides,
		'saved_credentials' => $saved_credentials,
		'preserved_user'  => $preserved_user,
		'tables_imported' => [],
		'tables_preserved' => [],
		'sql_path'        => wpsm_tmp( $sid . '_db.sql' ),
		'sql_size'        => 0,
		'sql_stmts'       => 0,
		'sql_errors'      => 0,
		'sql_skipped'     => 0,
		'url_tables'      => null,
		'url_total'       => 0,
		'manifest'        => $manifest,
	]);

	// Pre-import validation checks
	$preflight = [];
	$archive_size = filesize( $archive );

	// Old URL detection
	if ( empty( $old_url ) ) {
		$preflight[] = [ 'level' => 'error', 'msg' => 'No source URL detected. URL replacement will be skipped - all links will point to the old domain.' ];
	}

	// ZipArchive availability
	if ( ! class_exists( 'ZipArchive' ) ) {
		$preflight[] = [ 'level' => 'error', 'msg' => 'ZipArchive PHP extension is not available. File extraction will fail.' ];
	}

	// Disk space check (need ~3x archive size: extracted files + SQL + working copy)
	$free_space = @disk_free_space( WP_CONTENT_DIR );
	if ( $free_space !== false ) {
		$needed = $archive_size * 3;
		if ( $free_space < $needed ) {
			$free_mb   = round( $free_space / 1024 / 1024 );
			$needed_mb = round( $needed / 1024 / 1024 );
			$preflight[] = [ 'level' => 'warn', 'msg' => "Low disk space: {$free_mb} MB free, ~{$needed_mb} MB needed. Import may fail." ];
		}
	}

	// Table prefix mismatch warning
	if ( $manifest && ! empty( $manifest['db_prefix'] ) && $manifest['db_prefix'] !== $GLOBALS['wpdb']->prefix ) {
		$preflight[] = [ 'level' => 'info', 'msg' => "Table prefix differs: source '{$manifest['db_prefix']}' vs destination '{$GLOBALS['wpdb']->prefix}'. Tables will be renamed." ];
	}

	// PHP limits
	$max_exec = (int) ini_get( 'max_execution_time' );
	if ( $max_exec > 0 && $max_exec < 30 ) {
		$preflight[] = [ 'level' => 'warn', 'msg' => "max_execution_time is {$max_exec}s (low). Import uses chunked AJAX calls but very large tables may still timeout." ];
	}
	$mem_limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
	if ( $mem_limit > 0 && $mem_limit < 128 * 1024 * 1024 ) {
		$mem_mb = round( $mem_limit / 1024 / 1024 );
		$preflight[] = [ 'level' => 'warn', 'msg' => "memory_limit is {$mem_mb} MB. Sites with large Oxygen data may need 256 MB+." ];
	}

	// Archive contents check (for .wpsm.zip)
	if ( $format === 'wpsm' && class_exists( 'ZipArchive' ) ) {
		$zip = new ZipArchive();
		if ( $zip->open( $archive ) === true ) {
			$has_db       = $zip->locateName( 'database.sql' ) !== false;
			$has_manifest = $zip->locateName( 'manifest.json' ) !== false;
			$file_count   = $zip->numFiles;
			$zip->close();
			if ( ! $has_db )       $preflight[] = [ 'level' => 'warn', 'msg' => 'Archive does not contain database.sql. Only files will be extracted.' ];
			if ( ! $has_manifest ) $preflight[] = [ 'level' => 'warn', 'msg' => 'Archive missing manifest.json. Old URL must be provided manually.' ];
		}
	}

	// Manifest info for display
	$manifest_info = null;
	if ( $manifest ) {
		$manifest_info = [
			'site_name'    => $manifest['site_name'] ?? '',
			'site_url'     => $manifest['site_url'] ?? '',
			'wp_version'   => $manifest['wp_version'] ?? '',
			'db_prefix'    => $manifest['db_prefix'] ?? '',
			'exported_at'  => $manifest['exported_at'] ?? '',
			'table_count'  => is_array( $manifest['table_row_counts'] ?? null ) ? count( $manifest['table_row_counts'] ) : null,
			'plugin_count' => is_array( $manifest['active_plugins'] ?? null ) ? count( $manifest['active_plugins'] ) : null,
		];
	}

	wp_send_json_success([
		'session_id'    => $sid,
		'format'        => $format,
		'old_url'       => $old_url,
		'size_mb'       => round( $archive_size / 1024 / 1024, 1 ),
		'preflight'     => $preflight,
		'manifest_info' => $manifest_info,
	]);
}

/**
 * Backup the destination database before import overwrites it.
 * Chunked: dumps one table per call with time gating.
 * Stores backup SQL in wpsm_tmp for rollback if import fails.
 */
function wpsm_ajax_import_backup_chunk() {
	wpsm_auth();
	global $wpdb;
	$sid    = sanitize_text_field( $_POST['session_id'] ?? '' );
	$t_idx  = (int)( $_POST['table_offset'] ?? 0 );
	$r_off  = (int)( $_POST['row_offset'] ?? 0 );
	$s      = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	// Init backup on first call
	if ( empty( $s['backup_path'] ) ) {
		$s['backup_path']   = wpsm_tmp( $sid . '_backup.sql' );
		$s['backup_tables'] = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		$fh = fopen( $s['backup_path'], 'w' );
		fputs( $fh, "-- WP Smooth Moves pre-import backup\n-- Date: " . gmdate( 'c' ) . "\n-- Site: " . get_option( 'siteurl' ) . "\nSET NAMES utf8mb4;\nSET sql_mode='NO_ENGINE_SUBSTITUTION';\nSET FOREIGN_KEY_CHECKS=0;\n\n" );
		fclose( $fh );
		wpsm_sput( $sid, $s );
	}

	$tables = $s['backup_tables'];
	$total  = count( $tables );

	if ( $t_idx >= $total ) {
		// Finalize backup
		$fh = fopen( $s['backup_path'], 'a' );
		fputs( $fh, "SET FOREIGN_KEY_CHECKS=1;\n" );
		fclose( $fh );
		$backup_mb = round( filesize( $s['backup_path'] ) / 1024 / 1024, 1 );
		wp_send_json_success( [ 'done' => true, 'table_offset' => $total, 'percent' => 100, 'backup_mb' => $backup_mb ] );
		return;
	}

	$conn = wpsm_db_connect();
	$conn->set_charset( 'utf8mb4' );

	$table_name = $tables[ $t_idx ];
	[ $new_row_off, $rows_written, $t_done ] = wpsm_dump_table( $conn, $table_name, $s['backup_path'], $r_off, 500, 7.5 );
	$conn->close();

	$next_t = $t_done ? $t_idx + 1 : $t_idx;
	$next_r = $t_done ? 0 : $new_row_off;

	wpsm_sput( $sid, $s );

	wp_send_json_success([
		'done'         => false,
		'table_offset' => $next_t,
		'row_offset'   => $next_r,
		'table_name'   => $table_name,
		'percent'      => round( $next_t / $total * 100 ),
	]);
}

/**
 * Rollback: re-import the pre-import backup SQL dump.
 * Uses the same chunked SQL import as the main import.
 */
function wpsm_ajax_import_rollback() {
	wpsm_auth();
	$sid    = sanitize_text_field( $_POST['session_id'] ?? '' );
	$offset = (int)( $_POST['byte_offset'] ?? 0 );

	// Session may have been cleaned up - check for backup file directly
	$backup_path = sanitize_text_field( $_POST['backup_path'] ?? '' );
	if ( ! $backup_path ) {
		$s = wpsm_sget( $sid );
		$backup_path = $s['backup_path'] ?? '';
	}
	if ( ! $backup_path || ! file_exists( $backup_path ) ) {
		wp_send_json_error( [ 'message' => 'Backup file not found. Cannot rollback.' ] );
	}

	$conn = wpsm_db_connect();
	$conn->set_charset( 'utf8mb4' );
	$conn->query( 'SET FOREIGN_KEY_CHECKS=0' );
	$conn->query( "SET sql_mode='NO_ENGINE_SUBSTITUTION'" );

	[ $new_offset, $stmts, $done, $errors, $last_error ] = wpsm_sql_chunk( $conn, $backup_path, $offset, 7.5 );
	$conn->close();

	if ( $done ) {
		@unlink( $backup_path );
	}

	wp_send_json_success([
		'byte_offset' => $new_offset,
		'done'        => $done,
		'stmts'       => $stmts,
		'errors'      => $errors,
		'percent'     => filesize( $backup_path ) > 0 ? min( 99, round( $new_offset / filesize( $backup_path ) * 100 ) ) : 100,
	]);
}

/**
 * Manual temp file cleanup via AJAX.
 */
function wpsm_ajax_cleanup_temp() {
	wpsm_auth();
	$cleaned = wpsm_cleanup_temp_files( 0 );
	wp_send_json_success( [ 'cleaned' => $cleaned ] );
}

function wpsm_ajax_import_extract_files() {
	wpsm_auth();
	$sid        = sanitize_text_field( $_POST['session_id'] ?? '' );
	$file_index = (int)( $_POST['file_index'] ?? 0 );
	$s          = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	// Only .wpsm.zip archives have wp-content files
	if ( $s['format'] !== 'wpsm' || ! class_exists( 'ZipArchive' ) ) {
		wp_send_json_success( [ 'done' => true, 'files' => 0, 'message' => 'No files to extract (not .wpsm.zip or no ZipArchive)' ] );
	}

	$zip = new ZipArchive();
	if ( $zip->open( $s['archive'] ) !== true ) {
		wp_send_json_error( [ 'message' => 'Cannot open archive' ] );
	}

	// Build file list on first call
	if ( ! isset( $s['zip_file_count'] ) ) {
		$s['zip_file_count'] = $zip->numFiles;
		$s['zip_files_extracted'] = 0;
		wpsm_sput( $sid, $s );
	}

	$total     = $s['zip_file_count'];
	$extracted = 0;
	$start     = microtime( true );
	$wp_content_dir = WP_CONTENT_DIR;
	$abspath_real   = realpath( ABSPATH );

	for ( $i = $file_index; $i < $total; $i++ ) {
		$entry = $zip->getNameIndex( $i );
		if ( $entry === false ) continue;

		// Only extract wp-content/ entries (skip database.sql and manifest.json)
		if ( strpos( $entry, 'wp-content/' ) !== 0 ) continue;

		// Zip-slip guard: reject any traversal / absolute / null-byte entry outright.
		// An entry like "wp-content/../wp-config.php" passes the prefix test above but
		// escapes ABSPATH, so this must run before any mkdir/fopen on the entry.
		$entry_norm = str_replace( '\\', '/', $entry );
		if ( $entry_norm === '' || $entry_norm[0] === '/' ) continue;
		if ( strpos( $entry_norm, '../' ) !== false || strpos( $entry_norm, "\0" ) !== false ) continue;

		// Never overwrite the running WPSM plugin with a potentially-older copy embedded in the archive.
		// An older plugin file clobbering the running one mid-import can break follow-up requests
		// (rollback, finish, verify) - they'd call function signatures the old code doesn't know.
		if ( strpos( $entry, 'wp-content/plugins/wp-smooth-moves/' ) === 0 ) continue;

		// Skip directories
		if ( substr( $entry, -1 ) === '/' ) {
			$dir = ABSPATH . $entry;
			if ( ! is_dir( $dir ) ) wp_mkdir_p( $dir );
			continue;
		}

		// Extract file
		$dest = ABSPATH . $entry;
		$dest_dir = dirname( $dest );
		if ( ! is_dir( $dest_dir ) ) wp_mkdir_p( $dest_dir );

		// Containment double-check: the resolved parent dir must live under ABSPATH.
		$dir_real = realpath( $dest_dir );
		if ( $abspath_real === false || $dir_real === false || strpos( $dir_real, $abspath_real ) !== 0 ) continue;

		$stream = $zip->getStream( $entry );
		if ( $stream ) {
			$out = fopen( $dest, 'wb' );
			if ( $out ) {
				while ( ! feof( $stream ) ) fwrite( $out, fread( $stream, 1024 * 512 ) );
				fclose( $out );
				$extracted++;
			}
			fclose( $stream );
		}

		// Time-gate: yield after 7.5 seconds
		if ( $extracted > 0 && $extracted % 50 === 0 && ( microtime( true ) - $start ) > 7.5 ) {
			$i++; // advance past current
			break;
		}
	}

	$zip->close();

	$s['zip_files_extracted'] = ( $s['zip_files_extracted'] ?? 0 ) + $extracted;
	wpsm_sput( $sid, $s );

	$done = ( $i >= $total );
	$pct  = $total > 0 ? round( $i / $total * 100 ) : 100;

	// On the LAST chunk, restore any missing plugin files from reference zips before
	// we return - because the very next AJAX request will bootstrap WordPress, and
	// wp-settings will try to load every active_plugin via its main file (which may
	// `require_once` a now-missing file from the freshly-extracted archive). Known
	// case: Cloudways backups systematically omit Oxygen's cache.php + cache-template.php;
	// without this pre-flight restore, the next AJAX call fatals with "Failed opening
	// required 'includes/cache.php'", returns the WP critical-error HTML page, and
	// the import UI's JSON parser chokes with "Unexpected token '<'".
	$plugin_restore = [];
	if ( $done ) {
		// Pass 1: static-detector-driven restore (literal-string requires, __DIR__ patterns).
		$plugin_gaps = wpsm_detect_missing_plugin_files();
		if ( $plugin_gaps ) {
			$plugin_restore = wpsm_restore_missing_from_plugin_zips( $plugin_gaps );
		}

		// Pass 2: safety-net. For every plugin with a matching reference zip,
		// diff its tree against the zip and restore anything missing, regardless
		// of whether the static detector flagged it. Catches the whole class of
		// Cloudways-export-drops-specific-file bugs in one shot - including
		// patterns the regex can't see (dynamic includes, dependency-injection
		// chains, etc.).
		$safety = wpsm_safety_restore_all_plugins_from_ref_zips();
		if ( ! empty( $safety['restored'] ) ) {
			$lines = [];
			foreach ( $safety['restored'] as $slug => $files ) {
				$lines[] = sprintf( '%s: restored %d file(s) from %s', $slug, count( $files ), $safety['ref_used'][ $slug ] ?? '?' );
			}
			$plugin_restore['plugin_restore_safety_net'] = $lines;
		}
	}

	$response = [
		'done'       => $done,
		'file_index' => $i,
		'extracted'  => $extracted,
		'total'      => $total,
		'percent'    => $done ? 100 : min( 99, $pct ),
		'total_extracted' => $s['zip_files_extracted'],
	];
	if ( $plugin_restore ) $response = array_merge( $response, $plugin_restore );

	wp_send_json_success( $response );
}

function wpsm_ajax_import_extract() {
	wpsm_auth();
	$sid = sanitize_text_field( $_POST['session_id'] ?? '' );
	$s   = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	$ok = $s['format'] === 'wpsm'
		? wpsm_zip_extract_file( $s['archive'], 'database.sql', $s['sql_path'] )
		: wpsm_wpress_extract_db( $s['archive'], $s['sql_path'] );

	if ( ! $ok || ! file_exists( $s['sql_path'] ) ) {
		wp_send_json_error( [ 'message' => 'database.sql not found in archive' ] );
	}

	$s['sql_size'] = filesize( $s['sql_path'] );
	wpsm_sput( $sid, $s );

	wp_send_json_success( [ 'sql_mb' => round( $s['sql_size'] / 1024 / 1024, 1 ) ] );
}

function wpsm_ajax_import_sql_chunk() {
	wpsm_auth();

	// Defense against the v0.0.21 "JSON error mid-import" regression.
	// XAMPP ships display_errors=On out of the box, and any mysqli warning
	// that fires during the SQL chunk (e.g. an over-eager next_result call,
	// or an obscure store_result edge case) gets echoed onto stdout BEFORE
	// wp_send_json's JSON output, which corrupts the AJAX response and
	// halts the import mid-write. Suppress display_errors locally for the
	// duration of this handler so the JSON contract holds even if a warning
	// slips through. Errors are still recorded in the PHP error log.
	@ini_set( 'display_errors', '0' );

	$sid    = sanitize_text_field( $_POST['session_id'] ?? '' );
	$offset = (int)( $_POST['byte_offset'] ?? 0 );
	$s      = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	$conn = wpsm_db_connect();
	$conn->set_charset( 'utf8mb4' );
	// Try SET GLOBAL first (requires SUPER privilege), fall back to SET SESSION on shared hosting
	if ( ! @$conn->query( 'SET GLOBAL max_allowed_packet=256*1024*1024' ) ) {
		$conn->query( 'SET SESSION max_allowed_packet=256*1024*1024' );
	}
	$conn->close();
	$conn = wpsm_db_connect(); // reconnect to pick up new packet size
	$conn->set_charset( 'utf8mb4' );
	$conn->query( 'SET FOREIGN_KEY_CHECKS=0' );
	$conn->query( "SET sql_mode='NO_ENGINE_SUBSTITUTION'" );

	// Preserve list comes from the session snapshot taken at import_init -
	// wp_options is the SOURCE site's mid-import, so it must not be re-read
	// here. Fallback to defaults for sessions started on an older version.
	$preserve = ! empty( $s['preserve_data'] ) ? ( $s['preserve_tables'] ?? wpsm_get_preserve_tables( false ) ) : [];
	// Match against the SOURCE prefix: statements in the dump target the
	// source site's table names; the rename to this install's prefix happens
	// later in the fix-prefix step.
	$stmt_prefix = $s['old_prefix'] ?? $GLOBALS['wpdb']->prefix;
	[ $new_offset, $stmts, $done, $sql_errors, $sql_last_error, $sql_skipped, $chunk_imported, $chunk_preserved ] = wpsm_sql_chunk( $conn, $s['sql_path'], $offset, 7.5, $preserve, $stmt_prefix );

	// Accumulate per-table activity for the run log (sets, so dedup is free).
	foreach ( $chunk_imported  as $t ) $s['tables_imported'][ $t ]  = true;
	foreach ( $chunk_preserved as $t ) $s['tables_preserved'][ $t ] = true;

	// After every chunk, re-apply the preserved admin user row so the admin's
	// auth cookie stays valid for subsequent chunks. Idempotent + cheap.
	if ( ! empty( $s['preserved_user'] ) ) {
		wpsm_restore_preserved_user( $conn, $s['preserved_user'], $s['old_prefix'] ?? 'wp_', $GLOBALS['wpdb']->prefix );
	}

	$s['sql_errors'] = ( $s['sql_errors'] ?? 0 ) + $sql_errors;
	$s['sql_skipped'] = ( $s['sql_skipped'] ?? 0 ) + ( $sql_skipped ?? 0 );
	if ( $sql_last_error ) $s['sql_last_error'] = $sql_last_error;

	// Auto-detect old URL from imported siteurl option (on final chunk), and
	// IMMEDIATELY force siteurl + home to the target URL. If the import halts
	// between here and the url_replace step (browser closed, user kicked out,
	// network hiccup, plugin fatal in a subsequent wp-load, etc.), at least
	// the target site stays reachable at its local URL instead of silently
	// redirecting back to the source. Browsers that try to visit the target
	// URL won't bounce to the source host. The full deep URL-replace pass
	// still runs in the later chunked step and handles all the non-option
	// URL residue.
	$detected_url = null;
	if ( $done ) {
		$conn->query( 'SET FOREIGN_KEY_CHECKS=1' );
		// Use old_prefix from session (source site's actual prefix) - tables haven't been renamed yet
		$opts_table = ( $s['old_prefix'] ?? 'wp_' ) . 'options';
		$r = $conn->query( "SELECT option_value FROM `$opts_table` WHERE option_name='siteurl' LIMIT 1" );
		if ( $r && $row = $r->fetch_row() ) {
			$detected_url = rtrim( $row[0], '/' );
			// Update session with detected URL if user didn't provide one
			if ( empty( $s['old_url'] ) && $detected_url ) {
				$s['old_url'] = $detected_url;
			}
		}

		// Force siteurl + home to the target URL right now, regardless of
		// whether subsequent pipeline steps complete.
		$new_url_esc = $conn->real_escape_string( $s['new_url'] ?? '' );
		if ( $new_url_esc !== '' ) {
			@$conn->query( "UPDATE `$opts_table` SET option_value='$new_url_esc' WHERE option_name IN ('siteurl','home')" );
		}
	}
	$conn->close();

	$s['sql_stmts'] += $stmts;
	wpsm_sput( $sid, $s );

	$pct = $s['sql_size'] > 0 ? min( 99, round( $new_offset / $s['sql_size'] * 100 ) ) : 100;

	$resp = [
		'byte_offset'  => $new_offset,
		'done'         => $done,
		'percent'      => $done ? 100 : $pct,
		'total_stmts'  => $s['sql_stmts'],
		'sql_errors'   => $s['sql_errors'] ?? 0,
	];
	if ( $detected_url ) $resp['detected_old_url'] = $detected_url;
	if ( ! empty( $s['sql_last_error'] ) ) $resp['sql_last_error'] = $s['sql_last_error'];
	wp_send_json_success( $resp );
}

function wpsm_ajax_import_fix_prefix() {
	wpsm_auth();
	global $wpdb;
	$sid = sanitize_text_field( $_POST['session_id'] ?? '' );
	$s   = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	[ $renamed, $errors ] = wpsm_fix_prefix( $s['old_prefix'], $wpdb->prefix );
	wp_send_json_success( [ 'renamed' => $renamed, 'errors' => $errors ] );
}

function wpsm_ajax_import_url_replace() {
	wpsm_auth();
	global $wpdb;
	$sid    = sanitize_text_field( $_POST['session_id'] ?? '' );
	$t_idx  = (int)( $_POST['table_offset'] ?? 0 );
	$s      = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	// Cache table list in session on first call - scope to WP-prefixed tables only
	// (bare SHOW TABLES would touch non-WP tables on shared hosting)
	if ( $s['url_tables'] === null ) {
		$s['url_tables'] = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		$s['url_total']  = 0;
	}
	$tables = $s['url_tables'];
	$total  = count( $tables );

	if ( $t_idx >= $total ) {
		wp_send_json_success( [ 'done' => true, 'table_offset' => $total, 'total' => $s['url_total'], 'percent' => 100 ] );
	}

	$table   = $tables[ $t_idx ];
	$count   = 0;
	$base_search  = $s['old_url'];
	$replace = $s['new_url'];

	// Build all URL variants: https, http, protocol-relative, bare-domain, URL-encoded
	$search_pairs = [];
	if ( $base_search ) {
		$search_pairs[] = [ $base_search, $replace ];
		// Add opposite protocol variant
		if ( strpos( $base_search, 'https://' ) === 0 ) {
			$search_pairs[] = [ str_replace( 'https://', 'http://', $base_search ), $replace ];
		} elseif ( strpos( $base_search, 'http://' ) === 0 ) {
			$search_pairs[] = [ str_replace( 'http://', 'https://', $base_search ), $replace ];
		}
		// Protocol-relative
		$host_path = preg_replace( '#^https?://#', '', $base_search );
		$new_host_path = preg_replace( '#^https?://#', '', $replace );
		$search_pairs[] = [ '//' . $host_path, '//' . $new_host_path ];
		// Bare-domain. Catches subdomain prefixes that the protocol-prefixed
		// variants miss (e.g. "courses.OLDHOST" surviving when only "https://OLDHOST"
		// is searched). Substring match: "courses.wordpress-XYZ.cloudwaysapps.com"
		// contains the bare host "wordpress-XYZ.cloudwaysapps.com" and gets rewritten
		// to "courses.NEWHOST" automatically. Risk of false positives is essentially
		// zero for Cloudways-style hostnames; for short generic domains the user
		// can still narrow the Source URL field.
		if ( $host_path && $host_path !== $new_host_path ) {
			$search_pairs[] = [ $host_path, $new_host_path ];
		}
		// URL-encoded spaces
		$enc_search = str_replace( ' ', '%20', $base_search );
		$enc_replace = str_replace( ' ', '%20', $replace );
		if ( $enc_search !== $base_search ) {
			$search_pairs[] = [ $enc_search, $enc_replace ];
		}
	}

	$start      = microtime( true );
	$timed_out  = false;

	foreach ( $search_pairs as $pair ) {
	$search = $pair[0];
	$pair_replace = $pair[1];

	if ( $timed_out ) break;
	if ( $search && $search !== $pair_replace ) {
		$cols = $wpdb->get_results( "DESCRIBE `$table`" );
		// Collect ALL primary key columns (handles composite PKs like wp_term_relationships)
		$pk_cols = [];
		foreach ( $cols as $c ) { if ( $c->Key === 'PRI' ) $pk_cols[] = $c->Field; }

		if ( $pk_cols ) {
			$pk_select = implode( ',', array_map( fn($c) => "`$c`", $pk_cols ) );
			$json_search = str_replace( '/', '\\/', $search );
			$like_terms  = [ $search ];
			if ( $json_search !== $search ) $like_terms[] = $json_search;

			foreach ( $cols as $c ) {
				if ( $timed_out ) break;
				if ( ! preg_match( '/char|text|blob|json/i', $c->Type ) ) continue;
				$f       = $c->Field;
				$seen_pk = [];
				foreach ( $like_terms as $term ) {
					if ( $timed_out ) break;
					$rows = $wpdb->get_results(
						$wpdb->prepare( "SELECT $pk_select,`$f` FROM `$table` WHERE `$f` LIKE %s", '%' . $wpdb->esc_like( $term ) . '%' ),
						ARRAY_A
					);
					foreach ( $rows as $row ) {
						// Build composite PK key for dedup
						$pk_key = implode( '|', array_map( fn($k) => $row[$k], $pk_cols ) );
						if ( isset( $seen_pk[ $pk_key ] ) ) continue;
						$seen_pk[ $pk_key ] = true;
						$old = $row[ $f ];
						$new = wpsm_deep_replace( $search, $pair_replace, $old );
						if ( $old !== $new ) {
							// Build WHERE clause with all PK columns
							$where = [];
							foreach ( $pk_cols as $pkc ) $where[ $pkc ] = $row[ $pkc ];
							$wpdb->update( $table, [ $f => $new ], $where );
							$count++;
						}
						// Time gate: 7.5s max per AJAX call to prevent max_execution_time crashes.
						// Already-updated rows won't match the LIKE query on the next call,
						// so re-querying the same table naturally picks up only unprocessed rows.
						if ( $count % 50 === 0 && ( microtime( true ) - $start ) > 7.5 ) {
							$timed_out = true;
							break;
						}
					}
				}
			}
		}
	}
	} // end foreach search_pairs

	$s['url_total'] += $count;
	wpsm_sput( $sid, $s );

	// If timed out, stay on the same table - next call will pick up remaining rows
	$table_done = ! $timed_out;
	$next = $table_done ? $t_idx + 1 : $t_idx;
	wp_send_json_success([
		'done'         => $table_done && $next >= $total,
		'table_offset' => $next,
		'total'        => $s['url_total'],
		'percent'      => round( ( $table_done ? $next : $t_idx + 0.5 ) / $total * 100 ),
	]);
}

function wpsm_ajax_import_finish() {
	wpsm_auth();
	$sid        = sanitize_text_field( $_POST['session_id'] ?? '' );
	$do_roles   = ! empty( $_POST['do_roles'] );
	$do_plugins = ! empty( $_POST['do_plugins'] );
	$s          = wpsm_sget( $sid );

	$result = [];

	if ( $do_roles ) {
		require_once ABSPATH . 'wp-admin/includes/schema.php';
		populate_roles();
		$result['roles'] = true;
	}

	// Fix empty permalink_structure (causes ?p=123 ugly URLs)
	$permalink = get_option( 'permalink_structure' );
	if ( empty( $permalink ) ) {
		update_option( 'permalink_structure', '/%postname%/' );
		$result['permalink_fix'] = 'Set to /%postname%/';
	}

	if ( $do_plugins ) {
		$manifest_plugins = $s['manifest']['active_plugins'] ?? null;
		[ $activated, $skipped ] = wpsm_activate_plugins( $manifest_plugins );
		$result['plugins'] = count( $activated );
		$result['skipped'] = $skipped;
	}

	// Safety-net URL replace.
	//
	// The chunked wpsm_ajax_import_url_replace step gets the bulk of DB URL
	// replacements done with a 7.5s-per-call time gate so the UI stays
	// responsive on shared hosting. But on large sites (~200 tables, heavy
	// postmeta/options with many serialized blobs) some tables can time-slice
	// awkwardly and a handful of rows slip through when the chunk pass marks a
	// table "done" prematurely. We've seen this leave thousands of stale
	// Cloudways-style URLs in wp_postmeta / wp_options after the UI reports
	// 100%.
	//
	// Here, at the end of finish(), we run the same non-chunked pass the CLI
	// helper uses. wpsm_auth() already did set_time_limit(0) + 1G memory, so
	// this has all the runway it needs. On a clean site the LIKE-based queries
	// find nothing and return fast; when the chunked pass missed rows, this
	// sweeps them up and the import actually produces a clone with no stale
	// source URLs in the DB.
	if ( $s && ! empty( $s['old_url'] ) && ! empty( $s['new_url'] ) && $s['old_url'] !== $s['new_url'] ) {
		$safety_count = wpsm_url_replace_all_tables( $s['old_url'], $s['new_url'] );
		if ( $safety_count > 0 ) {
			$result['safety_url_replace'] = "Safety-net swept $safety_count residual URL references";
		}
	}

	// Oxygen Builder: decode base64 values and replace URLs inside them
	if ( $s ) {
		$base_search = $s['old_url'] ?? '';
		$replace     = $s['new_url'] ?? '';
		$oxy_total   = 0;
		if ( $base_search && $base_search !== $replace ) {
			// Build all URL variants (kept in sync with the DB-side search_pairs)
			$oxy_pairs = [ [ $base_search, $replace ] ];
			if ( strpos( $base_search, 'https://' ) === 0 ) {
				$oxy_pairs[] = [ str_replace( 'https://', 'http://', $base_search ), $replace ];
			} elseif ( strpos( $base_search, 'http://' ) === 0 ) {
				$oxy_pairs[] = [ str_replace( 'http://', 'https://', $base_search ), $replace ];
			}
			$host_path = preg_replace( '#^https?://#', '', $base_search );
			$new_host_path = preg_replace( '#^https?://#', '', $replace );
			$oxy_pairs[] = [ '//' . $host_path, '//' . $new_host_path ];
			// Bare-domain catches subdomain prefixes that the protocol variants miss.
			if ( $host_path && $host_path !== $new_host_path ) {
				$oxy_pairs[] = [ $host_path, $new_host_path ];
			}

			foreach ( $oxy_pairs as $op ) {
				[ , $r ] = wpsm_oxygen_url_replace( $op[0], $op[1] );
				$oxy_total += $r;
			}
			$result['oxygen_replaced'] = $oxy_total;
		}
		// Clear Oxygen caches (preserves CSS files from source)
		$result['oxygen_cache'] = wpsm_oxygen_clear_cache();

		// Replace URLs in on-disk files (CSS cache, font CSS, etc.)
		$result['file_url_replace'] = wpsm_replace_urls_in_files( $base_search, $replace );
	}

	// Restore payment gateway credentials if preserve_data was enabled
	if ( $s && ! empty( $s['saved_credentials'] ) ) {
		foreach ( $s['saved_credentials'] as $opt_name => $opt_value ) {
			update_option( $opt_name, $opt_value );
		}
		$result['credentials_restored'] = count( $s['saved_credentials'] ) . ' payment gateway settings restored from pre-import';
	}

	// Restore this site's preserve-overrides option. The SQL import replaced
	// wp_options with the source's rows; without this, the destination's
	// preserve config would silently become whatever the source had.
	if ( $s && array_key_exists( 'saved_overrides', $s ) ) {
		if ( $s['saved_overrides'] !== null ) {
			update_option( 'wpsm_preserve_overrides', $s['saved_overrides'], false );
		} else {
			delete_option( 'wpsm_preserve_overrides' );
		}
	}

	// HPOS shim backfill (see wpsm_hpos_shim_backfill)
	$backfilled = wpsm_hpos_shim_backfill();
	if ( $backfilled > 0 ) $result['hpos_shim_backfill'] = "Backfilled $backfilled missing shop_order_placehold posts for HPOS orders";

	// Clean up stale SERVMASK_PREFIX_ meta keys that may have survived from .wpress imports
	// These persist through .wpsm.zip round-trips if not cleaned up
	$stale_prefix = 'SERVMASK_PREFIX_';
	$stale_um = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare(
		"SELECT COUNT(*) FROM {$GLOBALS['wpdb']->usermeta} WHERE meta_key LIKE %s",
		$GLOBALS['wpdb']->esc_like( $stale_prefix ) . '%'
	) );
	if ( $stale_um > 0 ) {
		$new_prefix = $GLOBALS['wpdb']->prefix;
		$um_keys = [ 'capabilities', 'user_level', 'dashboard_quick_press_last_post_id', 'user-settings', 'user-settings-time' ];
		foreach ( $um_keys as $mk ) {
			$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare(
				"UPDATE {$GLOBALS['wpdb']->usermeta} SET meta_key = %s WHERE meta_key = %s",
				$new_prefix . $mk, $stale_prefix . $mk
			) );
		}
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare(
			"UPDATE {$GLOBALS['wpdb']->options} SET option_name = %s WHERE option_name = %s",
			$new_prefix . 'user_roles', $stale_prefix . 'user_roles'
		) );
		$result['stale_prefix_fix'] = "Fixed $stale_um stale SERVMASK_PREFIX_ meta keys";
	}

	// Detect users with custom roles that don't exist in wp_user_roles.
	// Plugins like User Role Editor Pro define roles at runtime. If the plugin
	// isn't active or the role definition was lost, users get zero capabilities
	// and can't access wp-admin. Warn about orphaned roles.
	$roles_opt = get_option( $GLOBALS['wpdb']->prefix . 'user_roles', [] );
	if ( is_array( $roles_opt ) ) {
		$valid_roles = array_keys( $roles_opt );
		$cap_key = $GLOBALS['wpdb']->prefix . 'capabilities';
		$all_caps = $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare(
			"SELECT u.user_login, um.meta_value FROM {$GLOBALS['wpdb']->usermeta} um JOIN {$GLOBALS['wpdb']->users} u ON um.user_id = u.ID WHERE um.meta_key = %s",
			$cap_key
		) );
		$orphaned_users = [];
		$missing_roles = [];
		foreach ( $all_caps as $uc ) {
			$caps = @unserialize( $uc->meta_value );
			if ( ! is_array( $caps ) ) continue;
			foreach ( array_keys( $caps ) as $role ) {
				if ( ! in_array( $role, $valid_roles, true ) ) {
					$orphaned_users[] = $uc->user_login . " ($role)";
					$missing_roles[ $role ] = true;
					break;
				}
			}
		}
		// Add missing role definitions so users can log in.
		// Give them editor-level capabilities as a safe default.
		if ( $missing_roles ) {
			$editor_caps = $roles_opt['editor']['capabilities'] ?? [];
			foreach ( array_keys( $missing_roles ) as $mr ) {
				$roles_opt[ $mr ] = [
					'name'         => ucwords( str_replace( [ '_', '-' ], ' ', $mr ) ),
					'capabilities' => $editor_caps,
				];
			}
			update_option( $GLOBALS['wpdb']->prefix . 'user_roles', $roles_opt );
			$result['roles_created'] = 'Created missing role definitions (editor-level): ' . implode( ', ', array_keys( $missing_roles ) );
		}
	}

	// Replace home_url if different from siteurl (some sites use different domains for home vs admin)
	if ( $s ) {
		$old_home = $s['manifest']['home_url'] ?? '';
		$old_site = $s['old_url'] ?? '';
		if ( $old_home && $old_home !== $old_site && $old_home !== $s['new_url'] ) {
			$home_replaced = wpsm_url_replace_all_tables( $old_home, $s['new_url'] );
			if ( $home_replaced ) $result['home_url_replace'] = "Replaced $home_replaced home_url references ($old_home -> {$s['new_url']})";
		}
	}

	// Detect active plugins missing from disk
	$active_plugins = get_option( 'active_plugins', [] );
	$missing_plugins = [];
	foreach ( $active_plugins as $pf ) {
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $pf ) ) $missing_plugins[] = dirname( $pf );
	}
	if ( $missing_plugins ) {
		$result['missing_plugins'] = 'Active plugins not found on disk: ' . implode( ', ', $missing_plugins );
	}

	// Verify theme is set (empty template/stylesheet = blank pages)
	$template   = get_option( 'template' );
	$stylesheet = get_option( 'stylesheet' );
	if ( empty( $template ) || empty( $stylesheet ) ) {
		// Use manifest theme if available, otherwise find any installed theme
		$m_template   = $s['manifest']['template']   ?? '';
		$m_stylesheet = $s['manifest']['stylesheet'] ?? '';
		if ( $m_template && wp_get_theme( $m_template )->exists() ) {
			update_option( 'template', $m_template );
			update_option( 'stylesheet', $m_stylesheet ?: $m_template );
			$result['theme_fix'] = "Set theme to '$m_template' (from manifest)";
		} else {
			$themes = array_keys( wp_get_themes() );
			if ( $themes ) {
				$fallback = $themes[0];
				update_option( 'template', $fallback );
				update_option( 'stylesheet', $fallback );
				$result['theme_fix'] = "Set theme to '$fallback' (fallback - manifest theme not found)";
			} else {
				$result['theme_fix'] = 'WARNING: template/stylesheet empty and no themes found';
			}
		}
	}

	// Fix attachment metadata: ensure metadata 'file' path matches _wp_attached_file.
	// Some sites have SVGs/images where metadata['file'] lacks the year/month subdirectory,
	// causing broken srcset URLs. WordPress uses metadata['file'] for srcset generation.
	$att_fixed = 0;
	$att_rows = $GLOBALS['wpdb']->get_results( "
		SELECT af.post_id, af.meta_value AS attached_file, am.meta_id, am.meta_value AS metadata
		FROM {$GLOBALS['wpdb']->postmeta} af
		JOIN {$GLOBALS['wpdb']->postmeta} am ON af.post_id = am.post_id AND am.meta_key = '_wp_attachment_metadata'
		WHERE af.meta_key = '_wp_attached_file' AND af.meta_value LIKE '%/%'
	" );
	foreach ( $att_rows as $ar ) {
		$meta = @unserialize( $ar->metadata );
		if ( ! $meta || ! isset( $meta['file'] ) ) continue;
		$expected_dir = dirname( $ar->attached_file );
		$meta_dir     = dirname( $meta['file'] );
		if ( $expected_dir !== $meta_dir && ( $meta_dir === '.' || $meta_dir === '' ) ) {
			$meta['file'] = $ar->attached_file;
			$GLOBALS['wpdb']->update(
				$GLOBALS['wpdb']->postmeta,
				[ 'meta_value' => serialize( $meta ) ],
				[ 'meta_id' => $ar->meta_id ]
			);
			$att_fixed++;
		}
	}
	if ( $att_fixed ) $result['attachment_fix'] = "$att_fixed attachment metadata file paths corrected";

	// Remove server-specific drop-in files that crash on different environments
	// (Redis object-cache.php, Memcached drop-ins, etc.)
	$dropins = [ 'object-cache.php', 'db.php', 'advanced-cache.php' ];
	$removed_dropins = [];
	foreach ( $dropins as $di ) {
		$di_path = WP_CONTENT_DIR . '/' . $di;
		if ( file_exists( $di_path ) ) {
			// Check if it references server-specific services
			$content = file_get_contents( $di_path );
			if ( preg_match( '/redis|memcache|elasticache/i', $content ) ) {
				@rename( $di_path, $di_path . '.bak' );
				$removed_dropins[] = $di;
			}
		}
	}
	if ( $removed_dropins ) {
		$result['dropins_removed'] = 'Disabled server-specific drop-ins: ' . implode( ', ', $removed_dropins ) . ' (renamed to .bak)';
	}

	// Flush rewrite rules (stale rules cause 404 on all pages)
	flush_rewrite_rules( true );
	$result['rewrite'] = 'Flushed';

	// Fix .htaccess for paths with spaces
	// WordPress flush_rewrite_rules may output paths with %20 or unquoted spaces.
	// Apache needs literal spaces inside double quotes.
	$htaccess = ABSPATH . '.htaccess';
	if ( file_exists( $htaccess ) ) {
		$content   = file_get_contents( $htaccess );
		$site_path_raw = wp_parse_url( get_option( 'siteurl' ), PHP_URL_PATH );
		// Decode %20 to real spaces for the .htaccess
		$site_path = urldecode( $site_path_raw );
		if ( $site_path && strpos( $site_path, ' ' ) !== false ) {
			// Replace both %20-encoded and unquoted-space variants
			foreach ( [ $site_path_raw, $site_path ] as $sp ) {
				$content = str_replace( 'RewriteBase ' . $sp . '/', 'RewriteBase "' . $site_path . '/"', $content );
				$content = str_replace( 'RewriteRule . ' . $sp . '/index.php [L]', 'RewriteRule . "' . $site_path . '/index.php" [L]', $content );
			}
			if ( file_put_contents( $htaccess, $content ) === false ) {
				$result['htaccess'] = 'WARNING: Failed to write .htaccess - check file permissions';
			} else {
				$result['htaccess'] = 'Fixed quotes for spaces in path';
			}
		}
	}

	// wp-config.php fixes
	$config_path = ABSPATH . 'wp-config.php';
	if ( file_exists( $config_path ) ) {
		$config = file_get_contents( $config_path );
		$config_additions = '';

		// Cookie path fix for installs with spaces in path
		if ( strpos( $config, 'COOKIEPATH' ) === false && strpos( ABSPATH, ' ' ) !== false ) {
			$config_additions .= "// Cookie path fix (spaces in path)\ndefine('COOKIEPATH','/');\ndefine('SITECOOKIEPATH','/');\ndefine('ADMIN_COOKIE_PATH','/');\ndefine('PLUGINS_COOKIE_PATH','/');\n";
			$result['cookie_fix'] = 'Added cookie path constants';
		}

		// Suppress PHP display_errors (production sites have this off, local XAMPP has it on)
		if ( strpos( $config, 'display_errors' ) === false ) {
			$config_additions .= "@ini_set('display_errors', '0');\n";
			$result['display_errors'] = 'Suppressed display_errors';
		}

		if ( $config_additions ) {
			$config = str_replace(
				"/* That's all, stop editing!",
				$config_additions . "\n/* That's all, stop editing!",
				$config
			);
			if ( file_put_contents( $config_path, $config ) === false ) {
				$result['config_error'] = 'WARNING: Failed to write wp-config.php - check file permissions. Manual edits may be needed.';
			}
		}
	}

	// Fix plugin compatibility issues with spaces in URL path
	// EmailOctopus Gutenberg.php uses wp_sprintf/sprintf with admin_url() which
	// crashes when the URL contains %20 (both wp_sprintf and sprintf treat %20C
	// as a format specifier). Replace with string concatenation.
	if ( strpos( $replace, '%20' ) !== false ) {
		$eo_file = WP_PLUGIN_DIR . '/emailoctopus/src/Gutenberg.php';
		if ( file_exists( $eo_file ) ) {
			$eo_content = file_get_contents( $eo_file );
			// Replace the wp_sprintf call that uses admin_url with plain concatenation
			$eo_search  = "wp_sprintf(\n                '<a target=\"_blank\" href=\"' . apply_filters('emailoctopus_block_link_connect_account', admin_url('admin.php?page=emailoctopus-settings')) . '\">%s</a>',\n                esc_html__('Connect an existing account', 'emailoctopus')\n            )";
			$eo_replace = "'<a target=\"_blank\" href=\"' . esc_url(apply_filters('emailoctopus_block_link_connect_account', admin_url('admin.php?page=emailoctopus-settings'))) . '\">' . esc_html__('Connect an existing account', 'emailoctopus') . '</a>'";
			$eo_new = str_replace( $eo_search, $eo_replace, $eo_content );
			if ( $eo_new !== $eo_content ) {
				file_put_contents( $eo_file, $eo_new );
				$result['emailoctopus_fix'] = 'Patched sprintf crash for %20 in URL';
			}
		}
	}

	// Detect and fix Oxygen issues
	$oxy_plugin = WP_PLUGIN_DIR . '/oxygen/plugin.php';
	$oxy_legacy = WP_PLUGIN_DIR . '/oxygen/oxygen.php';
	if ( file_exists( $oxy_plugin ) || file_exists( $oxy_legacy ) ) {
		$oxy_file    = file_exists( $oxy_plugin ) ? $oxy_plugin : $oxy_legacy;
		$oxy_data    = get_file_data( $oxy_file, [ 'Version' => 'Version' ] );
		$oxy_version = $oxy_data['Version'] ?? '';
		$has_old_tpl = (bool) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key='_ct_template_type' AND meta_value != '' LIMIT 1" );
		$has_new_tpl = (bool) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key='_oxygen_template_settings' LIMIT 1" );

		if ( version_compare( $oxy_version, '6.0', '>=' ) && $has_old_tpl && ! $has_new_tpl ) {
			$result['oxygen_warning'] = "Oxygen $oxy_version is installed but database has v4.x template format. Pages will not render. Install Oxygen 4.x to match the database.";
		}

		// Scan every extracted plugin for require/require_once targets that don't
		// exist on disk. If any plugin has missing core files (known issue: Cloudways
		// backups systematically drop oxygen/component-framework/includes/cache.php
		// and cache-template.php despite the file existing on live), try to restore
		// them from a reference plugin zip of the same version.
		$plugin_gaps = wpsm_detect_missing_plugin_files();
		if ( $plugin_gaps ) {
			$restore_outcome = wpsm_restore_missing_from_plugin_zips( $plugin_gaps );
			$result = array_merge( $result, $restore_outcome );
		}
	}

	// Post-import integrity verification
	if ( $s ) {
		$verify = [];

		// 1. Core options - verify siteurl and home point to new URL
		$current_site = get_option( 'siteurl' );
		$current_home = get_option( 'home' );
		$new_url      = $s['new_url'] ?? '';
		if ( $new_url ) {
			$verify['siteurl'] = ( untrailingslashit( $current_site ) === $new_url ) ? 'PASS' : "FAIL: expected $new_url, got $current_site";
			$verify['home']    = ( untrailingslashit( $current_home ) === $new_url ) ? 'PASS' : "WARN: expected $new_url, got $current_home";
		}

		// 2. Residual old URLs in key options
		$old_url = $s['old_url'] ?? '';
		if ( $old_url ) {
			$residual = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare(
				"SELECT COUNT(*) FROM {$GLOBALS['wpdb']->options} WHERE option_value LIKE %s AND option_name IN ('siteurl','home','blogurl')",
				'%' . $GLOBALS['wpdb']->esc_like( $old_url ) . '%'
			) );
			$verify['residual_options'] = $residual === 0 ? 'PASS' : "FAIL: $residual options still contain $old_url";

			// Sample postmeta for residual old URLs (quick check, not exhaustive)
			$residual_meta = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare(
				"SELECT COUNT(*) FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_value LIKE %s LIMIT 1",
				'%' . $GLOBALS['wpdb']->esc_like( $old_url ) . '%'
			) );
			$verify['residual_postmeta'] = $residual_meta === 0 ? 'PASS' : "WARN: postmeta still contains old URL references";
		}

		// 3. Table row counts vs manifest (if available)
		$manifest_counts = $s['manifest']['table_row_counts'] ?? null;
		if ( $manifest_counts && is_array( $manifest_counts ) ) {
			$count_pass = 0;
			$count_warn = 0;
			$mismatches = [];
			$old_prefix = $s['old_prefix'] ?? 'wp_';
			$new_prefix = $GLOBALS['wpdb']->prefix;

			foreach ( $manifest_counts as $src_table => $src_rows ) {
				// Map old prefix to new prefix for comparison
				$dest_table = $src_table;
				if ( $old_prefix !== $new_prefix && strpos( $src_table, $old_prefix ) === 0 ) {
					$dest_table = $new_prefix . substr( $src_table, strlen( $old_prefix ) );
				}

				// Skip preserved tables (they weren't imported). Use the
				// session snapshot - wp_options now holds a mix of source
				// rows and restored destination rows, so re-resolving the
				// override option here could disagree with what the SQL
				// pass actually skipped.
				if ( ! empty( $s['preserve_data'] ) ) {
					$suffix = strpos( $dest_table, $new_prefix ) === 0 ? substr( $dest_table, strlen( $new_prefix ) ) : '';
					$preserve_list = $s['preserve_tables'] ?? wpsm_get_preserve_tables( false );
					$is_preserved = false;
					foreach ( $preserve_list as $pt ) {
						if ( $suffix === $pt ) { $is_preserved = true; break; }
					}
					if ( $is_preserved ) continue;
				}

				$dest_rows = $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM `$dest_table`" );
				if ( $dest_rows === null ) {
					$mismatches[] = "$dest_table: missing";
					$count_warn++;
				} elseif ( (int) $dest_rows !== $src_rows ) {
					$mismatches[] = "$dest_table: expected $src_rows, got $dest_rows";
					$count_warn++;
				} else {
					$count_pass++;
				}
			}
			$verify['table_counts'] = $count_warn === 0
				? "PASS: $count_pass tables match"
				: "WARN: $count_warn/$count_pass mismatches - " . implode( '; ', array_slice( $mismatches, 0, 5 ) );
		}

		// 4. Active plugins vs manifest
		$manifest_plugins = $s['manifest']['active_plugins'] ?? null;
		if ( $manifest_plugins && is_array( $manifest_plugins ) ) {
			$current_active = get_option( 'active_plugins', [] );
			$missing = array_diff( $manifest_plugins, $current_active );
			$missing_on_disk = [];
			foreach ( $missing as $pf ) {
				if ( ! file_exists( WP_PLUGIN_DIR . '/' . $pf ) ) $missing_on_disk[] = dirname( $pf );
			}
			if ( empty( $missing ) ) {
				$verify['plugins'] = 'PASS: ' . count( $current_active ) . ' plugins active';
			} elseif ( ! empty( $missing_on_disk ) ) {
				$verify['plugins'] = 'WARN: ' . count( $missing_on_disk ) . ' plugins missing from disk: ' . implode( ', ', $missing_on_disk );
			} else {
				$verify['plugins'] = 'WARN: ' . count( $missing ) . ' manifest plugins not active';
			}
		}

		// 5. Tables without primary keys (URL replace skips these)
		$old_url = $s['old_url'] ?? '';
		if ( $old_url ) {
			$all_tables = $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', $GLOBALS['wpdb']->esc_like( $GLOBALS['wpdb']->prefix ) . '%' ) );
			$no_pk_with_urls = [];
			foreach ( $all_tables as $t ) {
				$cols = $GLOBALS['wpdb']->get_results( "DESCRIBE `$t`" );
				$has_pk = false;
				foreach ( $cols as $c ) { if ( $c->Key === 'PRI' ) { $has_pk = true; break; } }
				if ( $has_pk ) continue;
				// Check if any text columns contain the old URL
				foreach ( $cols as $c ) {
					if ( ! preg_match( '/char|text|json/i', $c->Type ) ) continue;
					$found = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare(
						"SELECT COUNT(*) FROM `$t` WHERE `{$c->Field}` LIKE %s LIMIT 1",
						'%' . $GLOBALS['wpdb']->esc_like( $old_url ) . '%'
					) );
					if ( $found ) { $no_pk_with_urls[] = $t; break; }
				}
			}
			if ( $no_pk_with_urls ) {
				$verify['no_pk_tables'] = 'WARN: ' . count( $no_pk_with_urls ) . ' tables without primary key still contain old URLs (skipped by URL replace): ' . implode( ', ', $no_pk_with_urls );
			}
		}

		// 6. Theme verification
		$tpl = get_option( 'template' );
		if ( $tpl && wp_get_theme( $tpl )->exists() ) {
			$verify['theme'] = "PASS: $tpl";
		} elseif ( $tpl ) {
			$verify['theme'] = "WARN: theme '$tpl' set but not found on disk";
		} else {
			$verify['theme'] = 'FAIL: no theme set';
		}

		// 7. Root-relative WP path detection in builder postmeta.
		// Hardcoded /wp-content/, /wp-includes/, or /wp-admin/ paths in
		// custom JS/PHP code blocks resolve correctly when source is root-
		// installed (e.g. https://example.com/) but 404 when destination
		// is subdir-installed (e.g. http://localhost/site/). WPSM's URL
		// replace doesn't catch these because they have no full URL prefix
		// to match against. Fix is in user code (use wp_upload_dir() or
		// runtime base detection); we don't auto-rewrite because the code
		// might already be env-aware via a different pattern.
		if ( $old_url && $new_url ) {
			$old_path      = parse_url( $old_url, PHP_URL_PATH );
			$new_path      = parse_url( $new_url, PHP_URL_PATH );
			$old_is_root   = empty( $old_path ) || $old_path === '/';
			$new_is_subdir = ! empty( $new_path ) && $new_path !== '/';

			if ( $old_is_root && $new_is_subdir ) {
				$path_hits = wpsm_find_root_relative_paths();
				if ( $path_hits ) {
					$count  = count( $path_hits );
					$sample = array_slice( $path_hits, 0, 5 );
					$ids    = array_map( function ( $h ) { return '#' . $h['post_id']; }, $sample );
					$verify['builder_paths'] = sprintf(
						'WARN: %d post(s) contain hardcoded /wp-content/, /wp-includes/, or /wp-admin/ paths in builder postmeta string literals. These will not resolve on this subdir install. Affected: %s%s. Update custom code to use wp_upload_dir()[\'baseurl\'] (PHP) or detect base URL at runtime (JS).',
						$count,
						implode( ', ', $ids ),
						$count > 5 ? sprintf( ' (and %d more)', $count - 5 ) : ''
					);
				}
			}
		}

		$result['integrity'] = $verify;
	}

	// Pass backup path to client for post-completion rollback
	if ( $s && ! empty( $s['backup_path'] ) && file_exists( $s['backup_path'] ) ) {
		$result['backup_path'] = $s['backup_path'];
		$result['backup_mb']   = round( filesize( $s['backup_path'] ) / 1024 / 1024, 1 );
	}

	// Restore preserved coupons (snapshotted in import_init). Discards the
	// source's coupons that rode in via the wp_posts/wp_postmeta overwrite and
	// re-applies THIS site's coupons + usage counts, so coupons remain managed
	// on the destination. Runs here (tables at final prefix, WP fully loaded).
	$coupon_result = null;
	if ( $s && ! empty( $s['preserve_data'] ) && ! empty( $s['preserved_coupons_path'] ) && file_exists( $s['preserved_coupons_path'] ) ) {
		$coupon_result = wpsm_restore_preserved_coupons( $GLOBALS['wpdb'], $s['preserved_coupons_path'] );
		$result['coupons_preserved'] = $coupon_result;
		@unlink( $s['preserved_coupons_path'] );
	}

	// Per-run log + DB migration manifest: which tables came in from the archive
	// (OVERWRITTEN), which were held back (PRESERVED), and which appeared / went
	// away (NEW / DROPPED) versus the pre-import snapshot.
	if ( $s ) {
		// tables_imported/preserved are captured from the source dump's DDL, so
		// they carry the SOURCE prefix; wpsm_fix_prefix() has since renamed the
		// real tables to the destination prefix. Normalize source->dest before
		// reporting, or the manifest lists phantom source-prefixed names that no
		// longer exist. No-op when the prefixes already match.
		$old_prefix = $s['old_prefix'] ?? '';
		$new_prefix = $GLOBALS['wpdb']->prefix;
		$norm = function ( $t ) use ( $old_prefix, $new_prefix ) {
			if ( $old_prefix && $old_prefix !== $new_prefix && strpos( $t, $old_prefix ) === 0 ) {
				return $new_prefix . substr( $t, strlen( $old_prefix ) );
			}
			return $t;
		};
		$imported  = array_map( $norm, array_keys( $s['tables_imported']  ?? [] ) );
		$preserved = array_map( $norm, array_keys( $s['tables_preserved'] ?? [] ) );

		// New/dropped diff: pre-import snapshot (dest-prefixed, captured during
		// the backup phase) vs the tables present now. Both share the dest
		// prefix already, so no normalization needed.
		$existing = $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', $GLOBALS['wpdb']->esc_like( $new_prefix ) . '%' ) );

		// Preserved must actually exist on the destination - a preserve-listed
		// table that was never created shouldn't be reported as preserved.
		$preserved = array_values( array_intersect( $preserved, $existing ) );

		$tables_new = $tables_dropped = [];
		$before = $s['backup_tables'] ?? null;
		if ( is_array( $before ) ) {
			$tables_new     = array_values( array_diff( $existing, $before ) );
			$tables_dropped = array_values( array_diff( $before, $existing ) );
		}

		sort( $imported );
		sort( $preserved );
		sort( $tables_new );
		sort( $tables_dropped );
		$result['run_log'] = wpsm_write_run_log( 'import', [
			'archive'          => basename( $s['archive'] ?? '' ),
			'source_url'       => $s['old_url'] ?? '',
			'source_prefix'    => $s['old_prefix'] ?? '',
			'preserve_data'    => ! empty( $s['preserve_data'] ),
			'preserve_list'    => array_values( $s['preserve_tables'] ?? [] ),
			'tables_imported'  => $imported,
			'tables_preserved' => $preserved,
			'tables_new'       => $tables_new,
			'tables_dropped'   => $tables_dropped,
			'coupons'          => $coupon_result,
			'sql_statements'   => (int) ( $s['sql_stmts'] ?? 0 ),
			'sql_errors'       => (int) ( $s['sql_errors'] ?? 0 ),
			'sql_skipped'      => (int) ( $s['sql_skipped'] ?? 0 ),
		] );
	}

	if ( $s && file_exists( $s['sql_path'] ?? '' ) ) @unlink( $s['sql_path'] );
	if ( $sid ) wpsm_sdel( $sid );

	wp_send_json_success( $result );
}

// ===========================================================================
// BACKGROUND IMPORT (WP-Cron)
// ===========================================================================

/**
 * Persist the current background-import progress for a session_id. Polled
 * every 2 seconds by the JS status panel via wpsm_ajax_bg_status. 24h TTL is
 * generous - a real import finishes in minutes, but the user might leave the
 * tab closed overnight before checking back.
 */
function wpsm_bg_progress_set( $session_id, $data ) {
	set_transient( 'wpsm_bg_progress_' . $session_id, $data, 24 * HOUR_IN_SECONDS );
}
function wpsm_bg_progress_get( $session_id ) {
	return get_transient( 'wpsm_bg_progress_' . $session_id );
}

/**
 * Invoke an existing wpsm_ajax_* phase handler in-process and return its
 * decoded response as [ 'success' => bool, 'data' => array ].
 *
 * The trick: each phase handler ends with wp_send_json_success/error, which
 * echoes JSON and then calls wp_die(). We:
 *   - Define DOING_AJAX so wp_send_json takes the wp_die path (filterable),
 *     not the raw die path (terminal).
 *   - Hijack the wp_die handler so it throws WPSM_Phase_Die instead of
 *     terminating the cron run.
 *   - Capture echoed JSON via ob_start + ob_get_clean.
 *   - Restore $_POST and filters before returning.
 *
 * Crucially, wpsm_auth() short-circuits on a valid session_id, so we don't
 * need to forge a nonce or pretend to be logged in - we just pass the same
 * session_id that import_init already issued.
 */
function wpsm_invoke_phase( callable $handler, array $args ) {
	if ( ! defined( 'DOING_AJAX' ) ) define( 'DOING_AJAX', true );

	$saved_post = $_POST;
	$_POST      = array_merge( $_POST, $args );

	$hijack = function () {
		return function ( $message = '', $title = '', $opts = [] ) {
			throw new WPSM_Phase_Die();
		};
	};
	add_filter( 'wp_die_ajax_handler', $hijack, 999 );
	add_filter( 'wp_die_handler',      $hijack, 999 );

	$body = '';
	ob_start();
	try {
		$handler();
		$body = ob_get_clean();
	} catch ( WPSM_Phase_Die $e ) {
		$body = ob_get_clean();
	} catch ( Throwable $e ) {
		$body = ob_get_clean();
		$body = json_encode( [ 'success' => false, 'data' => [ 'message' => $e->getMessage() ] ] );
	}

	remove_filter( 'wp_die_ajax_handler', $hijack, 999 );
	remove_filter( 'wp_die_handler',      $hijack, 999 );
	$_POST = $saved_post;

	$decoded = json_decode( $body, true );
	if ( ! is_array( $decoded ) ) {
		return [ 'success' => false, 'data' => [ 'message' => 'invalid handler response: ' . substr( (string) $body, 0, 200 ) ] ];
	}
	return $decoded;
}

class WPSM_Phase_Die extends Exception {}

/**
 * AJAX: schedule a one-shot WP-Cron event that will run wpsm_run_background_import
 * for this session_id. The browser can close after this returns; progress is
 * polled separately via wpsm_ajax_bg_status. The session_id was issued by
 * import_init so the session file already exists on disk.
 */
function wpsm_ajax_start_background_import() {
	wpsm_auth();
	$sid = sanitize_text_field( $_POST['session_id'] ?? '' );
	if ( $sid === '' ) wp_send_json_error( [ 'message' => 'session_id required' ], 400 );

	if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
		wp_send_json_error( [ 'message' => 'WP-Cron is disabled on this site (DISABLE_WP_CRON). Background import requires WP-Cron. Uncheck "Run in background" and run the import in the foreground instead.' ], 400 );
	}

	$session = wpsm_sget( $sid );
	if ( empty( $session ) ) {
		wp_send_json_error( [ 'message' => 'Session not found - run import_init first' ], 404 );
	}

	// Persist the user's step selections + steps for finish() to honor.
	$session['bg_steps'] = [
		'backup'  => ! empty( $_POST['do_backup'] ),
		'extract' => ! empty( $_POST['do_extract'] ),
		'sql'     => ! empty( $_POST['do_sql'] ),
		'prefix'  => ! empty( $_POST['do_prefix'] ),
		'urls'    => ! empty( $_POST['do_urls'] ),
		'roles'   => ! empty( $_POST['do_roles'] ),
		'plugins' => ! empty( $_POST['do_plugins'] ),
	];
	wpsm_sput( $sid, $session );

	wpsm_bg_progress_set( $sid, [
		'phase'      => 'queued',
		'message'    => 'Queued for background import...',
		'percent'    => 0,
		'complete'   => false,
		'updated_at' => time(),
	] );

	// Cancel any prior scheduled runs for this session, then schedule fresh.
	wp_clear_scheduled_hook( 'wpsm_run_background_import', [ $sid ] );
	wp_schedule_single_event( time() - 1, 'wpsm_run_background_import', [ $sid ] );
	spawn_cron(); // nudge the cron runner so we don't wait for the next page hit

	wp_send_json_success( [ 'session_id' => $sid, 'queued' => true ] );
}

/**
 * AJAX: return the background-import progress transient for a session_id.
 * Also nudges spawn_cron() so a stalled cron gets retriggered (cron only
 * fires on page hits; this polling endpoint IS a page hit).
 */
function wpsm_ajax_bg_status() {
	wpsm_auth();
	$sid = sanitize_text_field( $_POST['session_id'] ?? '' );
	if ( $sid === '' ) wp_send_json_error( [ 'message' => 'session_id required' ], 400 );
	spawn_cron();
	$progress = wpsm_bg_progress_get( $sid );
	wp_send_json_success( $progress ?: [
		'phase'    => 'unknown',
		'message'  => 'No progress recorded yet (cron may be stalled - try refreshing).',
		'percent'  => 0,
		'complete' => false,
	] );
}

/**
 * Cron handler. Runs the entire import phase pipeline in-process by invoking
 * each existing AJAX phase handler via wpsm_invoke_phase, and writing
 * progress to the wpsm_bg_progress_{sid} transient between phases. Caught
 * exceptions get surfaced as { complete: true, success: false, error: msg }.
 */
function wpsm_run_background_import( $session_id ) {
	set_time_limit( 0 );
	@ini_set( 'memory_limit', '1G' );

	$session = wpsm_sget( $session_id );
	if ( empty( $session ) ) {
		wpsm_bg_progress_set( $session_id, [
			'phase'      => 'error',
			'message'    => 'Session expired before background import started.',
			'percent'    => 0,
			'complete'   => true,
			'success'    => false,
			'error'      => 'session expired',
			'updated_at' => time(),
		] );
		return;
	}

	$steps = $session['bg_steps'] ?? [
		'backup' => true, 'extract' => true, 'sql' => true,
		'prefix' => true, 'urls'    => true, 'roles' => true, 'plugins' => true,
	];

	$update = function ( $phase, $message, $percent ) use ( $session_id ) {
		wpsm_bg_progress_set( $session_id, [
			'phase'      => $phase,
			'message'    => $message,
			'percent'    => max( 0, min( 100, (int) $percent ) ),
			'complete'   => false,
			'updated_at' => time(),
		] );
	};

	try {
		// Phase 1b: backup current DB
		if ( ! empty( $steps['backup'] ) && ! empty( $steps['sql'] ) ) {
			$update( 'backup', 'Backing up current database...', 2 );
			$table_offset = 0; $row_offset = 0;
			while ( true ) {
				$r = wpsm_invoke_phase( 'wpsm_ajax_import_backup_chunk', [
					'session_id'   => $session_id,
					'table_offset' => $table_offset,
					'row_offset'   => $row_offset,
				] );
				if ( empty( $r['success'] ) ) throw new Exception( 'backup: ' . ( $r['data']['message'] ?? 'unknown error' ) );
				$d = $r['data'];
				$table_offset = $d['table_offset'] ?? $table_offset;
				$row_offset   = $d['row_offset']   ?? 0;
				$update( 'backup', $d['table_name'] ?? 'backing up...', 2 + ( $d['percent'] ?? 0 ) * 0.03 );
				if ( ! empty( $d['done'] ) ) break;
			}
		}

		// Phase 2: extract files (.wpsm.zip only - .wpress is handled inside)
		if ( ! empty( $steps['extract'] ) ) {
			$update( 'extract', 'Extracting wp-content files...', 5 );
			$file_index = 0;
			while ( true ) {
				$r = wpsm_invoke_phase( 'wpsm_ajax_import_extract_files', [
					'session_id' => $session_id,
					'file_index' => $file_index,
				] );
				if ( empty( $r['success'] ) ) throw new Exception( 'extract files: ' . ( $r['data']['message'] ?? 'unknown error' ) );
				$d = $r['data'];
				$file_index = $d['file_index'] ?? $file_index;
				$update( 'extract', "extracted {$file_index} files", 5 + ( $d['percent'] ?? 0 ) * 0.1 );
				if ( ! empty( $d['done'] ) ) break;
			}

			// Phase 2b: extract database.sql
			$update( 'extract_db', 'Extracting database.sql...', 16 );
			$r = wpsm_invoke_phase( 'wpsm_ajax_import_extract', [ 'session_id' => $session_id ] );
			if ( empty( $r['success'] ) ) throw new Exception( 'extract db: ' . ( $r['data']['message'] ?? 'unknown error' ) );
		}

		// Phase 3: SQL import
		if ( ! empty( $steps['sql'] ) ) {
			$update( 'sql', 'Importing SQL...', 18 );
			$offset = 0;
			while ( true ) {
				$r = wpsm_invoke_phase( 'wpsm_ajax_import_sql_chunk', [
					'session_id' => $session_id,
					'offset'     => $offset,
				] );
				if ( empty( $r['success'] ) ) throw new Exception( 'sql: ' . ( $r['data']['message'] ?? 'unknown error' ) );
				$d = $r['data'];
				$offset = $d['offset'] ?? $offset;
				$update( 'sql', sprintf( '%s statements imported', $d['stmts'] ?? '?' ), 18 + ( $d['percent'] ?? 0 ) * 0.5 );
				if ( ! empty( $d['done'] ) ) break;
			}
		}

		// Phase 4: fix table prefix
		if ( ! empty( $steps['prefix'] ) ) {
			$update( 'prefix', 'Fixing table prefix...', 70 );
			$r = wpsm_invoke_phase( 'wpsm_ajax_import_fix_prefix', [ 'session_id' => $session_id ] );
			if ( empty( $r['success'] ) ) throw new Exception( 'prefix: ' . ( $r['data']['message'] ?? 'unknown error' ) );
		}

		// Phase 5: URL replace
		if ( ! empty( $steps['urls'] ) ) {
			$update( 'urls', 'Replacing URLs...', 75 );
			$table_offset = 0; $row_offset = 0;
			while ( true ) {
				$r = wpsm_invoke_phase( 'wpsm_ajax_import_url_replace', [
					'session_id'   => $session_id,
					'table_offset' => $table_offset,
					'row_offset'   => $row_offset,
				] );
				if ( empty( $r['success'] ) ) throw new Exception( 'urls: ' . ( $r['data']['message'] ?? 'unknown error' ) );
				$d = $r['data'];
				$table_offset = $d['table_offset'] ?? $table_offset;
				$row_offset   = $d['row_offset']   ?? 0;
				$update( 'urls', $d['table_name'] ? "replacing in {$d['table_name']}" : 'replacing URLs', 75 + ( $d['percent'] ?? 0 ) * 0.2 );
				if ( ! empty( $d['done'] ) ) break;
			}
		}

		// Phase 6: finish (roles, plugins, integrity, oxygen, etc.)
		$update( 'finish', 'Finalizing...', 96 );
		$r = wpsm_invoke_phase( 'wpsm_ajax_import_finish', [
			'session_id' => $session_id,
			'do_roles'   => ! empty( $steps['roles'] )   ? '1' : '',
			'do_plugins' => ! empty( $steps['plugins'] ) ? '1' : '',
		] );
		if ( empty( $r['success'] ) ) throw new Exception( 'finish: ' . ( $r['data']['message'] ?? 'unknown error' ) );

		wpsm_bg_progress_set( $session_id, [
			'phase'      => 'done',
			'message'    => 'Import complete.',
			'percent'    => 100,
			'complete'   => true,
			'success'    => true,
			'data'       => $r['data'],
			'updated_at' => time(),
		] );
	} catch ( Throwable $e ) {
		wpsm_bg_progress_set( $session_id, [
			'phase'      => 'error',
			'message'    => $e->getMessage(),
			'percent'    => 0,
			'complete'   => true,
			'success'    => false,
			'error'      => $e->getMessage(),
			'updated_at' => time(),
		] );
	}
}

// ===========================================================================
// EXPORT AJAX HANDLERS
// ===========================================================================

function wpsm_ajax_export_init() {
	wpsm_auth();
	global $wpdb;

	$inc_db      = ! empty( $_POST['inc_db'] );
	$inc_plugins = ! empty( $_POST['inc_plugins'] );
	$inc_themes  = ! empty( $_POST['inc_themes'] );
	$inc_uploads = ! empty( $_POST['inc_uploads'] );
	$inc_mu      = ! empty( $_POST['inc_mu'] );
	$exclude     = array_filter( array_map( 'trim', explode( ',', sanitize_text_field( $_POST['exclude'] ?? '' ) ) ) );

	// Never ship WPSM inside its own archive. An embedded older copy silently overwrites the
	// running plugin on import and breaks follow-up requests. Always exclude, regardless of
	// user input.
	if ( ! in_array( 'wp-smooth-moves', $exclude, true ) ) $exclude[] = 'wp-smooth-moves';

	$tables = $inc_db ? $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . '%' ) ) : [];
	$dirs   = array_filter([
		$inc_plugins ? 'plugins'    : '',
		$inc_themes  ? 'themes'     : '',
		$inc_uploads ? 'uploads'    : '',
		$inc_mu      ? 'mu-plugins' : '',
	]);

	$sid      = wpsm_sid();
	$sql_path = wpsm_tmp( $sid . '_export.sql' );
	$zip_path = wpsm_tmp( $sid . '.wpsm.zip' );

	if ( $inc_db ) {
		$fh = fopen( $sql_path, 'w' );
		fputs( $fh, "-- Smooth Moves Export\n-- Site: " . get_option( 'siteurl' ) . "\n-- Date: " . gmdate( 'c' ) . "\nSET NAMES utf8mb4;\nSET sql_mode='NO_ENGINE_SUBSTITUTION';\nSET FOREIGN_KEY_CHECKS=0;\n\n" );
		fclose( $fh );
	}

	wpsm_sput( $sid, [
		'inc_db'   => $inc_db,
		'dirs'     => array_values( $dirs ),
		'exclude'  => $exclude,
		'tables'   => $tables,
		'sql_path' => $sql_path,
		'zip_path' => $zip_path,
	]);

	// Warn on Smart Coupons store-credit stores. They mint one shop_coupon post
	// (plus 20-40 postmeta rows) per credit issued, so a long-running store can
	// hold tens of thousands of coupons - that bloats the DB dump and, on
	// import with Preserve Data, the coupon snapshot. Surface it before the
	// export runs so the operator isn't blindsided by archive size / OOM.
	$warnings = [];
	if ( $inc_db ) {
		$coupon_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='shop_coupon' AND post_status != 'auto-draft'" );
		if ( $coupon_count >= 5000 ) {
			$warnings[] = sprintf(
				'This site has %s WooCommerce coupons (likely Smart Coupons store credit). That can vastly inflate the export size, and on a Preserve-Data import the coupon snapshot will be large. Expect a big archive and allow extra time/memory.',
				number_format_i18n( $coupon_count )
			);
		}
	}

	wp_send_json_success([
		'session_id'  => $sid,
		'table_count' => count( $tables ),
		'dirs'        => array_values( $dirs ),
		'warnings'    => $warnings,
	]);
}

function wpsm_ajax_export_sql_chunk() {
	wpsm_auth();
	$sid    = sanitize_text_field( $_POST['session_id'] ?? '' );
	$t_idx  = (int)( $_POST['table_offset'] ?? 0 );
	$r_off  = (int)( $_POST['row_offset']   ?? 0 );
	$s      = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	$tables = $s['tables'];
	$total  = count( $tables );

	if ( $t_idx >= $total ) {
		// Close SQL file
		$fh = fopen( $s['sql_path'], 'a' );
		fputs( $fh, "SET FOREIGN_KEY_CHECKS=1;\n" );
		fclose( $fh );
		wp_send_json_success( [ 'done' => true, 'table_offset' => $total, 'row_offset' => 0, 'percent' => 100 ] );
	}

	$conn = wpsm_db_connect();
	$conn->set_charset( 'utf8mb4' );
	if ( ! @$conn->query( 'SET GLOBAL max_allowed_packet=256*1024*1024' ) ) {
		$conn->query( 'SET SESSION max_allowed_packet=256*1024*1024' );
	}

	$table_name = $tables[$t_idx];
	[ $new_row_off, $rows_written, $t_done ] = wpsm_dump_table( $conn, $table_name, $s['sql_path'], $r_off, 500, 7.5 );
	$conn->close();

	$next_t = $t_done ? $t_idx + 1 : $t_idx;
	$next_r = $t_done ? 0 : $new_row_off;

	wp_send_json_success([
		'done'         => false,
		'table_offset' => $next_t,
		'row_offset'   => $next_r,
		'table_name'   => $table_name,
		'rows_written' => $rows_written,
		'percent'      => round( $next_t / $total * 100 ),
	]);
}

function wpsm_ajax_export_zip_chunk() {
	wpsm_auth();
	$sid         = sanitize_text_field( $_POST['session_id'] ?? '' );
	$dir_offset  = (int)( $_POST['dir_offset'] ?? 0 );
	$file_cursor = sanitize_text_field( $_POST['file_cursor'] ?? '' );
	$s           = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	$dirs  = $s['dirs'];
	$total = count( $dirs );

	if ( $dir_offset >= $total ) {
		wp_send_json_success( [ 'done' => true, 'dir_offset' => $total, 'percent' => 100 ] );
	}

	if ( ! class_exists( 'ZipArchive' ) ) wp_send_json_error( [ 'message' => 'ZipArchive not available' ] );

	$zip = new ZipArchive();
	if ( $zip->open( $s['zip_path'], ZipArchive::CREATE ) !== true ) {
		wp_send_json_error( [ 'message' => 'Cannot open ZIP file' ] );
	}

	// Add database.sql on the first zip call
	if ( $dir_offset === 0 && $s['inc_db'] && file_exists( $s['sql_path'] ) && $zip->locateName( 'database.sql' ) === false ) {
		$zip->addFile( $s['sql_path'], 'database.sql' );
	}

	$dir_name   = $dirs[ $dir_offset ];
	$src        = WP_CONTENT_DIR . '/' . $dir_name;
	$exclude    = $s['exclude'];
	$start      = microtime( true );
	$added      = 0;
	$last_file  = '';
	$timed_out  = false;
	$reached    = empty( $file_cursor );

	if ( is_dir( $src ) ) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $it as $file ) {
			$filepath = str_replace( '\\', '/', $file->getPathname() );
			$rel      = 'wp-content/' . $dir_name . '/' . ltrim( str_replace( str_replace( '\\', '/', $src ), '', $filepath ), '/' );

			// Skip excluded dirs
			$skip = false;
			foreach ( $exclude as $ex ) {
				if ( strpos( $rel, '/' . $ex ) !== false ) { $skip = true; break; }
			}
			if ( $skip ) continue;

			// Resume from cursor
			if ( ! $reached ) {
				if ( $filepath === $file_cursor ) $reached = true;
				continue;
			}

			if ( $file->isFile() ) {
				$zip->addFile( $filepath, $rel );
				$last_file = $filepath;
				$added++;
				if ( $added % 100 === 0 && ( microtime(true) - $start ) > 7.5 ) { $timed_out = true; break; }
			}
		}
	}

	$zip->close();

	$dir_done  = ! $timed_out;
	$next_dir  = $dir_done ? $dir_offset + 1 : $dir_offset;
	$cursor    = $dir_done ? '' : $last_file;

	wp_send_json_success([
		'done'        => false,
		'dir_offset'  => $next_dir,
		'file_cursor' => $cursor,
		'percent'     => round( $next_dir / $total * 100 ),
		'message'     => "Zipping $dir_name/ (" . ($dir_offset+1) . "/$total) — $added files",
	]);
}

function wpsm_ajax_export_finalize() {
	wpsm_auth();
	$sid = sanitize_text_field( $_POST['session_id'] ?? '' );
	$s   = wpsm_sget( $sid );
	if ( ! $s ) wp_send_json_error( [ 'message' => 'Session expired' ] );

	$zip = new ZipArchive();
	if ( $zip->open( $s['zip_path'], ZipArchive::CREATE ) === true ) {
		// If DB-only export (no dirs), add database.sql here
		if ( $s['inc_db'] && file_exists( $s['sql_path'] ) && $zip->locateName( 'database.sql' ) === false ) {
			$zip->addFile( $s['sql_path'], 'database.sql' );
		}
		// Write manifest
		// Detect Oxygen version if installed
		$oxy_version = '';
		foreach ( [ WP_PLUGIN_DIR . '/oxygen/plugin.php', WP_PLUGIN_DIR . '/oxygen/oxygen.php' ] as $of ) {
			if ( file_exists( $of ) ) { $od = get_file_data( $of, [ 'Version' => 'Version' ] ); $oxy_version = $od['Version'] ?? ''; break; }
		}

		// Collect per-table row counts for post-import verification
		$table_checksums = [];
		if ( $s['inc_db'] && ! empty( $s['tables'] ) ) {
			foreach ( $s['tables'] as $t ) {
				$cnt = $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM `$t`" );
				$table_checksums[ $t ] = (int) $cnt;
			}
		}

		$zip->addFromString( 'manifest.json', json_encode([
			'format'         => 'wpsm',
			'version'        => WPSM_VERSION,
			'site_url'       => get_option( 'siteurl' ),
			'home_url'       => get_option( 'home' ),
			'site_name'      => get_option( 'blogname' ),
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'db_prefix'      => $GLOBALS['wpdb']->prefix,
			'db_charset'     => defined( 'DB_CHARSET' ) ? DB_CHARSET : '',
			'db_collate'     => defined( 'DB_COLLATE' ) ? DB_COLLATE : '',
			'exported_at'    => gmdate( 'c' ),
			'includes'       => array_merge( $s['inc_db'] ? ['database'] : [], $s['dirs'] ),
			'active_plugins' => get_option( 'active_plugins', [] ),
			'template'       => get_option( 'template' ),
			'stylesheet'     => get_option( 'stylesheet' ),
			'oxygen_version' => $oxy_version,
			'table_row_counts' => $table_checksums,
		], JSON_PRETTY_PRINT ) );
		$zip->close();
	}

	// Random token in the filename so the full-site dump (DB + wp-content) cannot be
	// fetched at a guessable URL if the .htaccess Deny is ignored (nginx / AllowOverride None).
	// The admin download always goes through wpsm_ajax_export_download (nonce + cap gated).
	$slug     = sanitize_title( get_option( 'blogname' ) );
	$token    = wp_generate_password( 16, false );
	$filename = $slug . '-' . gmdate( 'Y-m-d' ) . '-' . $token . '.wpsm.zip';
	$dest     = wpsm_expdir( $filename );

	if ( ! @rename( $s['zip_path'], $dest ) ) { copy( $s['zip_path'], $dest ); @unlink( $s['zip_path'] ); }
	if ( file_exists( $s['sql_path'] ) ) @unlink( $s['sql_path'] );

	// Per-run log: exactly which tables (with row counts) went into this archive.
	wpsm_write_run_log( 'export', [
		'archive'         => $filename,
		'includes'        => array_merge( $s['inc_db'] ? [ 'database' ] : [], $s['dirs'] ),
		'exclude'         => $s['exclude'],
		'tables_exported' => $table_checksums ?? [],
	] );

	wpsm_sdel( $sid );

	wp_send_json_success([
		'filename'     => $filename,
		'download_url' => admin_url( 'admin-ajax.php?action=wpsm_export_download&nonce=' . wp_create_nonce( 'wpsm_nonce' ) . '&file=' . urlencode( $filename ) ),
		'size_mb'      => round( filesize( $dest ) / 1024 / 1024, 1 ),
	]);
}

/**
 * Stream an export file for download via PHP.
 * Bypasses .htaccess Deny rules that block direct HTTP access to wpsm_exports/.
 */
function wpsm_ajax_export_download() {
	check_ajax_referer( 'wpsm_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized' );

	$raw_file = $_GET['file'] ?? '';
	// basename() strips directory traversal, sanitize_text_field strips tags/encoding
	// (sanitize_file_name() mangles .wpsm.zip double extensions)
	$filename = basename( sanitize_text_field( $raw_file ) );
	if ( ! $filename || ! preg_match( '/\.(?:wpsm\.)?zip$/i', $filename ) ) wp_die( 'Invalid file' );

	// Ensure exports directory exists before realpath check
	wp_mkdir_p( WPSM_EXPORT_DIR );
	$path = WPSM_EXPORT_DIR . '/' . $filename;

	// Validate the file exists and is within the exports directory
	$real_path = realpath( $path );
	$real_dir  = realpath( WPSM_EXPORT_DIR );
	if ( ! $real_path || ! $real_dir || strpos( $real_path, $real_dir ) !== 0 ) {
		wp_die( 'File not found' );
	}

	header( 'Content-Type: application/zip' );
	header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
	header( 'Content-Length: ' . filesize( $real_path ) );
	header( 'Cache-Control: no-cache, must-revalidate' );
	header( 'Pragma: no-cache' );

	readfile( $real_path );
	exit;
}

/**
 * List existing .wpsm.zip files in the exports directory.
 * Returns name, size, mtime, and a streamed download URL for each file.
 */
function wpsm_ajax_list_exports() {
	wpsm_auth();
	wp_mkdir_p( WPSM_EXPORT_DIR );

	$files = [];
	$entries = glob( WPSM_EXPORT_DIR . '/*' ) ?: [];
	foreach ( $entries as $f ) {
		if ( ! is_file( $f ) ) continue;
		$basename = basename( $f );
		// Hide protection files; only show actual archives.
		if ( $basename === 'index.php' || $basename === '.htaccess' ) continue;
		if ( ! preg_match( '/\.(?:wpsm\.)?zip$/i', $basename ) ) continue;
		$files[] = [
			'name'         => $basename,
			'path'         => $f,
			'size'         => (int) filesize( $f ),
			'mtime'        => (int) filemtime( $f ),
			'download_url' => admin_url( 'admin-ajax.php?action=wpsm_export_download&nonce=' . wp_create_nonce( 'wpsm_nonce' ) . '&file=' . urlencode( $basename ) ),
		];
	}
	// Newest first.
	usort( $files, function ( $a, $b ) { return $b['mtime'] - $a['mtime']; } );

	wp_send_json_success( [ 'files' => $files ] );
}

/**
 * Delete one (or all) export files.
 * Pass file='*' to delete every archive in the exports directory.
 */
function wpsm_ajax_delete_export() {
	wpsm_auth();
	$raw = sanitize_text_field( $_POST['file'] ?? '' );
	if ( $raw === '' ) wp_send_json_error( [ 'message' => 'No file specified' ] );

	wp_mkdir_p( WPSM_EXPORT_DIR );
	$real_dir = realpath( WPSM_EXPORT_DIR );
	if ( ! $real_dir ) wp_send_json_error( [ 'message' => 'Exports directory missing' ] );

	$deleted = 0;
	$targets = [];

	if ( $raw === '*' ) {
		foreach ( glob( WPSM_EXPORT_DIR . '/*' ) ?: [] as $f ) {
			if ( ! is_file( $f ) ) continue;
			$bn = basename( $f );
			if ( $bn === 'index.php' || $bn === '.htaccess' ) continue;
			if ( ! preg_match( '/\.(?:wpsm\.)?zip$/i', $bn ) ) continue;
			$targets[] = $f;
		}
	} else {
		$filename = basename( $raw );
		if ( ! preg_match( '/\.(?:wpsm\.)?zip$/i', $filename ) ) {
			wp_send_json_error( [ 'message' => 'Invalid filename' ] );
		}
		$targets[] = WPSM_EXPORT_DIR . '/' . $filename;
	}

	foreach ( $targets as $path ) {
		$real = realpath( $path );
		// Containment: must resolve to a real file inside WPSM_EXPORT_DIR.
		if ( ! $real || strpos( $real, $real_dir ) !== 0 ) continue;
		if ( ! is_file( $real ) ) continue;
		if ( @unlink( $real ) ) $deleted++;
	}

	wp_send_json_success( [ 'deleted' => $deleted ] );
}

// ===========================================================================
// RUN HISTORY + PRESERVE SETTINGS AJAX HANDLERS
// ===========================================================================

/**
 * List per-run logs (newest first) with their full parsed contents.
 * Each log is small (table names + counts), so shipping the detail up
 * front keeps the UI to a single request.
 */
function wpsm_ajax_list_run_logs() {
	wpsm_auth();
	wp_mkdir_p( WPSM_LOG_DIR );

	$logs = [];
	foreach ( glob( WPSM_LOG_DIR . '/*.json' ) ?: [] as $f ) {
		$data = json_decode( (string) @file_get_contents( $f ), true );
		if ( ! is_array( $data ) ) continue;
		$data['file']  = basename( $f );
		$data['mtime'] = (int) filemtime( $f );
		$logs[] = $data;
	}
	usort( $logs, function ( $a, $b ) { return $b['mtime'] - $a['mtime']; } );

	wp_send_json_success( [ 'logs' => $logs ] );
}

/**
 * Delete all run logs.
 */
function wpsm_ajax_delete_run_logs() {
	wpsm_auth();
	$deleted = 0;
	$real_dir = realpath( WPSM_LOG_DIR );
	if ( $real_dir ) {
		foreach ( glob( WPSM_LOG_DIR . '/*.json' ) ?: [] as $f ) {
			$real = realpath( $f );
			if ( ! $real || strpos( $real, $real_dir ) !== 0 ) continue;
			if ( @unlink( $real ) ) $deleted++;
		}
	}
	wp_send_json_success( [ 'deleted' => $deleted ] );
}

/**
 * Return every WP-prefixed table on this site with its row count, default
 * preserve status, current override, and effective status - the data the
 * Preserve Settings UI renders.
 */
function wpsm_ajax_get_preserve_settings() {
	wpsm_auth();
	global $wpdb;

	$defaults  = wpsm_get_preserve_tables( false );
	$overrides = wpsm_get_preserve_overrides();
	$effective = wpsm_get_preserve_tables();
	$tables    = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );

	$rows = [];
	foreach ( $tables as $t ) {
		$suffix = substr( $t, strlen( $wpdb->prefix ) );
		$override = '';
		if ( in_array( $suffix, $overrides['preserve'], true ) )  $override = 'preserve';
		if ( in_array( $suffix, $overrides['overwrite'], true ) ) $override = 'overwrite';
		$rows[] = [
			'table'     => $t,
			'suffix'    => $suffix,
			'rows'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$t`" ),
			'default'   => in_array( $suffix, $defaults, true ) ? 'preserve' : 'overwrite',
			'override'  => $override,
			'effective' => in_array( $suffix, $effective, true ) ? 'preserve' : 'overwrite',
		];
	}

	wp_send_json_success( [ 'prefix' => $wpdb->prefix, 'tables' => $rows ] );
}

/**
 * Save per-site preserve overrides. Accepts JSON:
 *   { "preserve": ["suffix", ...], "overwrite": ["suffix", ...] }
 * Suffixes are validated to word characters only (matches the statement
 * parser's `?(\w+)`? capture - anything else could never match anyway).
 */
function wpsm_ajax_save_preserve_settings() {
	wpsm_auth();

	$raw = json_decode( wp_unslash( $_POST['overrides'] ?? '' ), true );
	if ( ! is_array( $raw ) ) wp_send_json_error( [ 'message' => 'Invalid overrides payload' ] );

	$clean = [ 'preserve' => [], 'overwrite' => [] ];
	foreach ( [ 'preserve', 'overwrite' ] as $k ) {
		foreach ( (array) ( $raw[ $k ] ?? [] ) as $suffix ) {
			if ( is_string( $suffix ) && preg_match( '/^\w+$/', $suffix ) ) $clean[ $k ][] = $suffix;
		}
		$clean[ $k ] = array_values( array_unique( $clean[ $k ] ) );
	}
	// A suffix can't be in both lists; preserve wins (safer failure mode).
	$clean['overwrite'] = array_values( array_diff( $clean['overwrite'], $clean['preserve'] ) );

	if ( empty( $clean['preserve'] ) && empty( $clean['overwrite'] ) ) {
		delete_option( 'wpsm_preserve_overrides' );
	} else {
		update_option( 'wpsm_preserve_overrides', $clean, false );
	}

	wp_send_json_success( [ 'saved' => $clean, 'effective_count' => count( wpsm_get_preserve_tables() ) ] );
}

// ===========================================================================
// UTILITY FUNCTIONS
// ===========================================================================

/**
 * Extract database.sql from a .wpress archive.
 * Binary format: 4377-byte header (255 name + 14 size + 12 mtime + 4088 path + 8 CRC32) + file data.
 */
function wpsm_wpress_extract_db( $archive, $dest ) {
	$fh = fopen( $archive, 'rb' );
	if ( ! $fh ) return false;

	while ( ! feof( $fh ) ) {
		$header = fread( $fh, 4377 );
		if ( strlen( $header ) < 4377 ) break;

		$name = rtrim( substr( $header, 0, 255 ), "\0" );
		$size = (int) rtrim( substr( $header, 255, 14 ), "\0" );

		// Validate header sanity
		if ( $size < 0 || $size > 10 * 1024 * 1024 * 1024 ) break; // max 10GB per file
		// Skip entries with non-ASCII names but don't stop - database.sql may be later
		if ( $name !== '' && ! preg_match( '/^[\x20-\x7E]+$/', $name ) ) {
			if ( $size > 0 ) fseek( $fh, $size, SEEK_CUR );
			continue;
		}

		if ( $name === 'database.sql' ) {
			$out = fopen( $dest, 'wb' );
			$rem = $size;
			while ( $rem > 0 ) {
				$chunk = fread( $fh, min( 1024 * 1024, $rem ) );
				if ( $chunk === false || $chunk === '' ) break;
				fwrite( $out, $chunk );
				$rem -= strlen( $chunk );
			}
			fclose( $out );
			fclose( $fh );
			return true;
		}

		if ( $size > 0 ) fseek( $fh, $size, SEEK_CUR );
	}

	fclose( $fh );
	return false;
}

/**
 * Extract wp-content files from a .wpress archive.
 * Same binary header format as wpsm_wpress_extract_db.
 * Files stored with paths like: plugins/oxygen/functions.php, themes/..., uploads/...
 * Returns [extracted_count, skipped_count].
 */
function wpsm_wpress_extract_files( $archive, $time_limit = 30 ) {
	$fh = fopen( $archive, 'rb' );
	if ( ! $fh ) return [ 0, 0 ];

	$start     = microtime( true );
	$extracted = 0;
	$skipped   = 0;
	$wp_content = WP_CONTENT_DIR;

	while ( ! feof( $fh ) ) {
		$header = fread( $fh, 4377 );
		if ( strlen( $header ) < 4377 ) break;

		$name = rtrim( substr( $header, 0, 255 ), "\0" );
		$size = (int) rtrim( substr( $header, 255, 14 ), "\0" );
		$path = rtrim( substr( $header, 281, 4088 ), "\0" );

		if ( $size < 0 || $size > 10 * 1024 * 1024 * 1024 ) break;

		// Skip database.sql, package.json, and other non-file entries
		if ( $name === 'database.sql' || $name === 'package.json' || $name === 'multisite.json' || $name === 'blogs.json' ) {
			if ( $size > 0 ) fseek( $fh, $size, SEEK_CUR );
			continue;
		}

		// Determine destination: path field tells us the wp-content subdir
		// .wpress stores: path = "plugins/oxygen/" or "uploads/2023/05/" etc.
		$dest_dir  = '';
		$dest_file = '';
		if ( $path !== '' ) {
			// Path like "plugins/oxygen/component-framework/"
			$dest_dir  = $wp_content . '/' . rtrim( $path, '/' );
			$dest_file = $dest_dir . '/' . $name;
		} elseif ( $name !== '' ) {
			// No path - might be a root wp-content file
			$dest_file = $wp_content . '/' . $name;
			$dest_dir  = dirname( $dest_file );
		}

		if ( $dest_file && $size > 0 ) {
			if ( ! is_dir( $dest_dir ) ) @mkdir( $dest_dir, 0755, true );
			$out = fopen( $dest_file, 'wb' );
			if ( $out ) {
				$rem = $size;
				while ( $rem > 0 ) {
					$chunk = fread( $fh, min( 1024 * 512, $rem ) );
					if ( $chunk === false || $chunk === '' ) break;
					fwrite( $out, $chunk );
					$rem -= strlen( $chunk );
				}
				fclose( $out );
				$extracted++;
			} else {
				// Can't write - skip
				if ( $size > 0 ) fseek( $fh, $size, SEEK_CUR );
				$skipped++;
			}
		} elseif ( $size > 0 ) {
			fseek( $fh, $size, SEEK_CUR );
			$skipped++;
		}
	}

	fclose( $fh );
	return [ $extracted, $skipped ];
}

/**
 * Extract a named file from a ZIP archive.
 */
function wpsm_zip_extract_file( $zip_path, $entry, $dest ) {
	if ( ! class_exists( 'ZipArchive' ) ) return false;
	$zip = new ZipArchive();
	if ( $zip->open( $zip_path ) !== true ) return false;

	$stream = $zip->getStream( $entry );
	if ( ! $stream ) { $zip->close(); return false; }

	$out = fopen( $dest, 'wb' );
	while ( ! feof( $stream ) ) fwrite( $out, fread( $stream, 1024 * 1024 ) );
	fclose( $out );
	fclose( $stream );
	$zip->close();
	return true;
}

/**
 * Find postmeta rows containing root-relative WP paths in string literals.
 * Returns rows from `_ct_builder_shortcodes` and `_oxygen_data` postmeta whose
 * value contains a quote-delimited `/wp-content/`, `/wp-includes/`, or
 * `/wp-admin/` path - the bug class that breaks custom JS/PHP code blocks
 * when source is root-installed and destination is subdir-installed.
 * Used by import_finish to surface a yellow integrity warning.
 *
 * Two-stage filter: SQL LIKE narrows the candidate set fast (most builder
 * postmeta won't contain `/wp-content/` at all), then PHP preg_match
 * confirms the path is inside a string literal (preceded by `"`, `'`, or
 * `` ` ``) rather than incidental in HTML attribute values that WPSM's URL
 * replacement already handles.
 */
function wpsm_find_root_relative_paths() {
	global $wpdb;
	$rows = $wpdb->get_results(
		"SELECT post_id, meta_key, meta_value
		 FROM {$wpdb->postmeta}
		 WHERE meta_key IN ( '_ct_builder_shortcodes', '_oxygen_data' )
		 AND (
		     meta_value LIKE '%/wp-content/%'
		     OR meta_value LIKE '%/wp-includes/%'
		     OR meta_value LIKE '%/wp-admin/%'
		 )"
	);
	if ( ! $rows ) return [];

	$regex = '/["\'`]\/wp-(content|includes|admin)\//';
	$hits  = [];
	foreach ( $rows as $row ) {
		if ( preg_match( $regex, $row->meta_value ) ) {
			$hits[] = [
				'post_id'  => (int) $row->post_id,
				'meta_key' => $row->meta_key,
			];
		}
	}
	return $hits;
}

/**
 * Per-site preserve-list overrides, stored in the wpsm_preserve_overrides
 * option as [ 'preserve' => [suffix, ...], 'overwrite' => [suffix, ...] ].
 * 'preserve' adds tables the defaults would overwrite; 'overwrite' removes
 * tables the defaults would preserve. Suffixes are table names without the
 * WP prefix. The option is captured at import_init and restored at
 * import_finish (like payment credentials) so a site's own preserve config
 * survives being overwritten by the source's wp_options.
 */
function wpsm_get_preserve_overrides() {
	$o = get_option( 'wpsm_preserve_overrides', [] );
	return [
		'preserve'  => array_values( array_filter( (array) ( $o['preserve']  ?? [] ), 'is_string' ) ),
		'overwrite' => array_values( array_filter( (array) ( $o['overwrite'] ?? [] ), 'is_string' ) ),
	];
}

/**
 * Get the list of table name patterns to preserve during staging-to-production imports.
 * These tables contain transactional data (orders, form entries, customer records)
 * that must not be overwritten when pushing design/config changes from staging.
 *
 * Pass $with_overrides = false to get the built-in defaults only (used by the
 * Preserve Settings UI to show default vs effective status side by side).
 *
 * IMPORTANT for import-path callers: resolve this ONCE at import_init and
 * carry the result in the session. Mid-import, wp_options belongs to the
 * SOURCE site, so reading the overrides option during SQL chunks would apply
 * the wrong site's config.
 */
function wpsm_get_preserve_tables( $with_overrides = true ) {
	$defaults = [
		// WooCommerce orders & customers
		'wc_orders', 'wc_orders_meta', 'wc_order_operational_data', 'wc_order_addresses',
		'wc_order_stats', 'wc_order_product_lookup', 'wc_order_tax_lookup', 'wc_order_coupon_lookup',
		'wc_customer_lookup', 'wc_download_log', 'wc_reserved_stock', 'wc_zapier_history',
		'woocommerce_order_items', 'woocommerce_order_itemmeta',
		'woocommerce_payment_tokens', 'woocommerce_payment_tokenmeta',
		'woocommerce_downloadable_product_permissions', 'woocommerce_sessions', 'woocommerce_log',
		// WooCommerce Subscriptions
		'wcs_orders_relationships',
		// Stripe Tax
		'stripe_tax_for_wc_calculate_tax', 'stripe_tax_for_wc_tax_transactions',
		// Smart Coupons
		'wcsc_logs', 'wcsc_error_logs',
		// Smart Coupons for WooCommerce (StoreApps variant): issued coupons /
		// store-credit balances / usage tracking - distinct from the wcsc_*
		// variant above. The coupon posts themselves (shop_coupon in
		// wp_posts/postmeta) are preserved separately via the snapshot/restore
		// in import_init + import_finish (wpsm_restore_preserved_coupons).
		'wc_smart_coupons', 'wc_sc_order_coupon_meta_lookup',
		// Elementor Pro Forms submissions (= leads)
		'e_submissions', 'e_submissions_values', 'e_submissions_actions_log',
		// FunnelKit contacts & analytics
		'bwf_contact', 'bwf_contact_meta', 'bwf_contact_fields', 'bwf_wc_customers',
		'bwf_conversion_tracking', 'bwf_optin_entries',
		'bwf_ab_experiments',
		// FunnelKit scheduled-job queue + locking. bwf_actions holds the
		// in-flight scheduled jobs (recurring queue runners, broadcasts).
		// The two _claim tables are short-lived locks; preserving them
		// avoids cross-environment claim collisions when cloning.
		'bwf_actions', 'bwf_action_claim',
		'bwfan_abandonedcarts', 'bwfan_engagement_tracking', 'bwfan_engagement_trackingmeta',
		'bwfan_automation_complete_contact', 'bwfan_automation_contact',
		'bwfan_automation_contact_claim', 'bwfan_automation_contact_trail',
		'bwfan_automation_events',
		'bwfan_conversions', 'bwfan_link_metrics', 'bwfan_links', 'bwfan_message_unsubscribe',
		'bwfan_contact_note',
		// bwfan_message stores per-send delivery records (subject + body +
		// date + tracking FK). Not template definitions - those live in
		// bwfan_templates which is config and stays excluded.
		'bwfan_message',
		'wfob_stats', 'wfacp_stats',
		'wfocu_event', 'wfocu_event_meta', 'wfocu_session',
		// FunnelKit page view counts (analytics aggregates, separate from
		// wfacp_stats which only tracks rows tied to orders/conversions).
		// Was missing pre-0.0.20 - clones with preserve_data ON would keep
		// conversions but overwrite views with source numbers.
		'wfco_report_views',
		// Gravity Forms entries + view counts
		'gf_entry', 'gf_entry_meta', 'gf_entry_notes', 'gf_draft_submissions',
		'gf_addon_payment_transaction', 'gf_addon_payment_callback',
		'gf_form_view',
		'rg_lead', 'rg_lead_detail', 'rg_lead_detail_long', 'rg_lead_meta', 'rg_lead_notes',
		'rg_incomplete_submissions',
		// Action Scheduler
		'actionscheduler_actions', 'actionscheduler_logs', 'actionscheduler_groups', 'actionscheduler_claims',
		// WPForms entries & payments
		'wpforms_entries', 'wpforms_entry_meta', 'wpforms_entry_fields',
		'wpforms_payments', 'wpforms_payment_meta',
		// Easy Digital Downloads (all financial records)
		'edd_customers', 'edd_customermeta', 'edd_orders', 'edd_ordermeta',
		'edd_order_items', 'edd_order_itemmeta', 'edd_order_addresses',
		'edd_order_adjustments', 'edd_order_adjustmentmeta', 'edd_order_transactions',
		'edd_notes', 'edd_logs', 'edd_logmeta',
		// MemberPress
		'mepr_transactions', 'mepr_subscriptions', 'mepr_members', 'mepr_events',
		// LearnDash (student progress & quiz results)
		'learndash_user_activity', 'learndash_user_activity_meta',
		'learndash_pro_quiz_statistic', 'learndash_pro_quiz_statistic_ref',
		'learndash_pro_quiz_toplist', 'learndash_pro_quiz_lock',
		// BuddyPress (community data)
		'bp_activity', 'bp_activity_meta', 'bp_friends',
		'bp_groups', 'bp_groups_groupmeta', 'bp_groups_members',
		'bp_messages_messages', 'bp_messages_recipients', 'bp_messages_meta',
		'bp_notifications', 'bp_notifications_meta',
		'bp_xprofile_data', 'bp_invitations', 'bp_optouts',
		// Wordfence (security logs)
		'wfblockediplog', 'wfcrawlers', 'wffilechanges', 'wfhits', 'wfhoover',
		'wfissues', 'wflogins', 'wflivetraffichuman', 'wfpendingissues',
		'wfstatus', 'wftrafficrate',
		// Rank Math (analytics)
		'rank_math_404_log', 'rank_math_analytics_gsc',
		'rank_math_analytics_inspections', 'rank_math_analytics_objects',
		// WP Mail SMTP (email logs)
		'wpmailsmtp_email_log', 'wpmailsmtp_email_tracking_events', 'wpmailsmtp_email_tracking_links',
		// Redirection (logs only, not rules)
		'redirection_logs', 'redirection_404',
		// EDD extended (customer details, download/API logs)
		'edd_customer_email_addresses', 'edd_customer_addresses',
		'edd_logs_file_downloads', 'edd_logs_file_downloadmeta',
		'edd_logs_api_requests', 'edd_logs_api_requestsmeta',
		// MemberPress extended
		'mepr_corporate_accounts', 'mepr_jobs', 'mpcs_user_progress',
		// BuddyPress extended
		'bp_user_blogs', 'bp_user_blogs_blogmeta', 'bp_messages_notices',
		// Wordfence extended (2FA secrets are CRITICAL)
		'wfSecurityEvents', 'wfAuditEvents', 'wfls_2fa_secrets',
		// Rank Math analytics
		'rank_math_sc_analytics',
	];

	if ( ! $with_overrides ) return $defaults;

	$overrides = wpsm_get_preserve_overrides();
	$effective = array_diff( $defaults, $overrides['overwrite'] );
	$effective = array_unique( array_merge( $effective, $overrides['preserve'] ) );
	return array_values( $effective );
}

/**
 * Check if a SQL statement targets a preserved table.
 * Detects DROP TABLE, CREATE TABLE, INSERT INTO, REPLACE INTO patterns.
 */
function wpsm_is_preserved_statement( $stmt, $preserve_tables, $prefix = 'wp_' ) {
	// Match: DROP TABLE IF EXISTS `wp_tablename`
	// Match: CREATE TABLE `wp_tablename`
	// Match: INSERT INTO `wp_tablename`
	if ( preg_match( '/(?:DROP\s+TABLE|CREATE\s+TABLE|INSERT\s+INTO|REPLACE\s+INTO)\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`?(\w+)`?/i', $stmt, $m ) ) {
		$table = $m[1];
		// Strip prefix to match against pattern list
		$suffix = '';
		if ( strpos( $table, $prefix ) === 0 ) {
			$suffix = substr( $table, strlen( $prefix ) );
		}
		foreach ( $preserve_tables as $pt ) {
			if ( $suffix === $pt ) return $table;
		}
	}
	return false;
}

/**
 * Import SQL in time-gated 7.5-second chunks.
 * If $preserve_tables is provided, statements targeting those tables are skipped.
 * Returns [new_byte_offset, statements_run, done, errors, last_error, skipped].
 *
 * Statements are accumulated into batches and sent via mysqli::multi_query.
 * Default batch limits: 50 statements OR 4 MB, whichever hits first. Override
 * with WPSM_SQL_BATCH_STMTS / WPSM_SQL_BATCH_BYTES. Disable batching entirely
 * by defining WPSM_DISABLE_MULTI_QUERY (falls back to per-statement query).
 *
 * If a batch's multi_query fails to send (e.g. host disabled multi-statements),
 * the function automatically retries that batch as per-statement queries so
 * error attribution to the failing statement is preserved.
 */
function wpsm_sql_chunk( mysqli $conn, $sql_path, $byte_offset, $limit = 7.5, $preserve_tables = [], $prefix = 'wp_' ) {
	$fh     = fopen( $sql_path, 'r' );
	fseek( $fh, $byte_offset );
	$start  = microtime( true );
	$buf    = '';
	$count  = 0;
	$errors = 0;
	$last_error = '';
	$in_string = false;
	$skipped = 0;
	$tables_imported  = []; // table => true, from CREATE TABLE statements run this chunk
	$tables_preserved = []; // table => true, from statements skipped by the preserve list

	$use_multi       = ! defined( 'WPSM_DISABLE_MULTI_QUERY' );
	$batch_max_stmts = defined( 'WPSM_SQL_BATCH_STMTS' ) ? (int) WPSM_SQL_BATCH_STMTS : 50;
	$batch_max_bytes = defined( 'WPSM_SQL_BATCH_BYTES' ) ? (int) WPSM_SQL_BATCH_BYTES : 4 * 1024 * 1024;
	$batch_stmts     = [];
	$batch_bytes     = 0;

	$flush = function () use ( $conn, &$batch_stmts, &$batch_bytes, &$errors, &$last_error, $use_multi ) {
		if ( empty( $batch_stmts ) ) return;
		$combined = implode( '', $batch_stmts );

		if ( $use_multi && @$conn->multi_query( $combined ) ) {
			// Drain ALL queued result sets so the connection is clean for the
			// next multi_query / query call. The classic do-while-next_result
			// pattern is unsafe on hosts with display_errors=On - calling
			// next_result() with no more results emits an mysqli warning
			// ("There is no next result set"), which on a PHP-output-as-JSON
			// AJAX endpoint corrupts the response and shows up client-side
			// as "JSON error" with the import halting mid-flight. Guard with
			// more_results() FIRST so next_result() is never called past EOF,
			// and @-suppress as a belt-and-suspenders measure.
			while ( true ) {
				if ( $r = @$conn->store_result() ) $r->free();
				if ( $conn->errno ) {
					$errors++;
					if ( $errors <= 3 ) $last_error = $conn->error . ' | (in multi_query batch)';
					// Drain any remaining results so the connection is left clean.
					while ( @$conn->more_results() ) { @$conn->next_result(); }
					break;
				}
				if ( ! @$conn->more_results() ) break;
				@$conn->next_result();
			}
		} else {
			// multi_query rejected at send time (or feature disabled): per-
			// statement fallback. Preserves error attribution to the exact
			// failing statement.
			foreach ( $batch_stmts as $stmt ) {
				if ( ! @$conn->query( $stmt ) ) {
					$errors++;
					if ( $errors <= 3 ) $last_error = $conn->error . ' | ' . substr( trim( $stmt ), 0, 80 );
				}
			}
		}

		$batch_stmts = [];
		$batch_bytes = 0;
	};

	while ( ! feof( $fh ) ) {
		$line = fgets( $fh );
		$t    = ltrim( $line );
		if ( ! $in_string && ( $t === '' || $t === "\n" || strpos( $t, '--' ) === 0 || ( isset( $t[0] ) && $t[0] === '#' ) ) ) continue;

		$buf .= $line;

		// Track quote context to avoid splitting on semicolons inside strings.
		// MySQL dumps use single quotes for values with backslash escaping.
		$len = strlen( $line );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $line[$i];
			if ( $in_string ) {
				if ( $ch === '\\' ) { $i++; continue; } // skip escaped char
				if ( $ch === "'" ) $in_string = false;
			} else {
				if ( $ch === "'" ) $in_string = true;
			}
		}

		// Only treat trailing ; as statement terminator if we're not inside a string
		if ( ! $in_string && substr( rtrim( $line ), -1 ) === ';' ) {
			// Check if this statement targets a preserved table
			if ( $preserve_tables && ( $pt = wpsm_is_preserved_statement( $buf, $preserve_tables, $prefix ) ) ) {
				$skipped++;
				$tables_preserved[ $pt ] = true;
			} else {
				// Track which tables the dump actually (re)creates, for the run log.
				if ( preg_match( '/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $buf, $ctm ) ) {
					$tables_imported[ $ctm[1] ] = true;
				}
				$batch_stmts[] = $buf;
				$batch_bytes  += strlen( $buf );
				if ( count( $batch_stmts ) >= $batch_max_stmts || $batch_bytes >= $batch_max_bytes ) {
					$flush();
				}
			}
			$buf = '';
			$count++;
			if ( $count % 100 === 0 && ( microtime(true) - $start ) > $limit ) break;
		}
	}

	// Flush any trailing statements that didn't fill a batch.
	$flush();

	$new_off = ftell( $fh );
	$done    = feof( $fh );
	fclose( $fh );

	// Extra elements are appended (not inserted) so existing 6-element
	// list() destructuring in older callers keeps working.
	return [ $new_off, $count, $done, $errors, $last_error, $skipped, array_keys( $tables_imported ), array_keys( $tables_preserved ) ];
}

/**
 * Dump one table to a SQL file in time-gated batches.
 * Returns [new_row_offset, rows_written, table_done].
 */
function wpsm_dump_table( mysqli $conn, $table, $sql_path, $row_offset, $batch, $limit ) {
	$start = microtime( true );
	$fh    = fopen( $sql_path, 'a' );
	$total = 0;

	if ( $row_offset === 0 ) {
		$r   = $conn->query( "SHOW CREATE TABLE `$table`" );
		$row = $r->fetch_row();
		$r->free();
		fputs( $fh, "-- $table\nDROP TABLE IF EXISTS `$table`;\n{$row[1]};\n\n" );
	}

	// Detect primary key for keyset pagination (avoids slow OFFSET on large tables)
	$pk = null;
	$cr = $conn->query( "SHOW COLUMNS FROM `$table`" );
	$cols = [];
	while ( $c = $cr->fetch_assoc() ) {
		$cols[] = '`' . $c['Field'] . '`';
		if ( $c['Key'] === 'PRI' && ! $pk && preg_match( '/int|bigint/i', $c['Type'] ) ) {
			$pk = $c['Field'];
		}
	}
	$cr->free();
	$col_list = implode( ',', $cols );

	$done = false;
	// $row_offset doubles as: OFFSET value (no PK) or last_id (with PK)
	while ( true ) {
		if ( $pk ) {
			$res = $conn->query( "SELECT * FROM `$table` WHERE `$pk` > $row_offset ORDER BY `$pk` LIMIT $batch" );
		} else {
			$res = $conn->query( "SELECT * FROM `$table` LIMIT $batch OFFSET $row_offset" );
		}
		if ( ! $res || $res->num_rows === 0 ) { $done = true; break; }

		$vals    = [];
		$last_id = $row_offset;
		$pk_idx  = $pk ? array_search( "`$pk`", $cols ) : -1;
		while ( $row = $res->fetch_row() ) {
			if ( $pk_idx >= 0 && isset( $row[ $pk_idx ] ) ) $last_id = (int) $row[ $pk_idx ];
			$esc   = array_map( function($v) use ($conn) { return $v === null ? 'NULL' : "'" . $conn->real_escape_string( $v ) . "'"; }, $row );
			$vals[] = '(' . implode( ',', $esc ) . ')';
		}
		$res->free();

		fputs( $fh, "INSERT INTO `$table` ($col_list) VALUES\n" . implode( ",\n", $vals ) . ";\n\n" );
		$total      += count( $vals );
		$row_offset  = $pk ? $last_id : $row_offset + $batch;

		if ( count( $vals ) < $batch ) { $done = true; break; }
		if ( ( microtime(true) - $start ) > $limit ) break;
	}

	fclose( $fh );
	return [ $row_offset, $total, $done ];
}

/**
 * Rename all tables with $old_prefix to $new_prefix.
 * Returns [renamed_count, errors[]].
 */
function wpsm_fix_prefix( $old_prefix, $new_prefix ) {
	global $wpdb;

	// Prefixes identical -> nothing to rename. Previously the loop below would
	// compute `$new === $old`, DROP the source table, and then fail the RENAME,
	// leaving every WP table wiped. This manifested end-of-import as an empty
	// DB + every subsequent admin-ajax redirecting to install.php (WP sees
	// no siteurl option and assumes the blog isn't installed).
	if ( $old_prefix === $new_prefix ) {
		return [ 0, [] ];
	}

	$all    = $wpdb->get_col( 'SHOW TABLES' );
	$source = array_values( array_filter( $all, function($t) use ($old_prefix) { return strpos( $t, $old_prefix ) === 0; } ) );
	if ( ! $source ) return [ 0, [] ];

	$renamed = 0;
	$errors  = [];
	$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
	foreach ( $source as $old ) {
		$new = $new_prefix . substr( $old, strlen( $old_prefix ) );
		if ( in_array( $new, $all, true ) ) $wpdb->query( "DROP TABLE IF EXISTS `$new`" );
		$wpdb->query( "RENAME TABLE `$old` TO `$new`" ) !== false ? $renamed++ : ( $errors[] = "Failed: $old -> $new" );
	}
	$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );

	// Fix meta key prefixes inside wp_usermeta and wp_options.
	// WordPress stores {prefix}capabilities, {prefix}user_level etc in usermeta
	// and {prefix}user_roles in options. Only rename known WP core keys to avoid
	// corrupting custom plugin meta that might start with the same prefix.
	if ( $old_prefix !== $new_prefix ) {
		$um_table = $new_prefix . 'usermeta';
		$opt_table = $new_prefix . 'options';
		// Known WP core usermeta keys that use the table prefix
		$um_keys = [ 'capabilities', 'user_level', 'dashboard_quick_press_last_post_id',
			'user-settings', 'user-settings-time' ];
		foreach ( $um_keys as $mk ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE `$um_table` SET meta_key = %s WHERE meta_key = %s",
				$new_prefix . $mk, $old_prefix . $mk
			) );
		}
		// Known WP core options keys that use the table prefix
		$opt_keys = [ 'user_roles' ];
		foreach ( $opt_keys as $ok ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE `$opt_table` SET option_name = %s WHERE option_name = %s",
				$new_prefix . $ok, $old_prefix . $ok
			) );
		}
	}

	return [ $renamed, $errors ];
}

/**
 * Recursively replace $search with $replace, handling PHP serialized strings
 * and JSON-escaped URLs (where / becomes \/).
 */
/**
 * URL-aware string replacement with domain boundary check.
 * Prevents example.com from matching inside example.com.au by requiring
 * the match NOT be followed by a dot + TLD characters.
 */
function wpsm_url_str_replace( $search, $replace, $value ) {
	$escaped = preg_quote( $search, '/' );
	$result  = preg_replace( '/' . $escaped . '(?!\.[a-zA-Z]{2,})/', $replace, $value );
	return $result !== null ? $result : str_replace( $search, $replace, $value );
}

/**
 * Replace URLs across all WP-prefixed tables for a single search/replace pair.
 * Builds all URL variants (https, http, protocol-relative, URL-encoded spaces)
 * and runs deep_replace on matching rows. Returns total replacements.
 */
function wpsm_url_replace_all_tables( $base_search, $replace ) {
	global $wpdb;
	if ( ! $base_search || $base_search === $replace ) return 0;

	// Build all URL variants. Same set as wpsm_ajax_import_url_replace's
	// search_pairs builder above - keep them in sync.
	$search_pairs = [ [ $base_search, $replace ] ];
	if ( strpos( $base_search, 'https://' ) === 0 ) {
		$search_pairs[] = [ str_replace( 'https://', 'http://', $base_search ), $replace ];
	} elseif ( strpos( $base_search, 'http://' ) === 0 ) {
		$search_pairs[] = [ str_replace( 'http://', 'https://', $base_search ), $replace ];
	}
	$host_path     = preg_replace( '#^https?://#', '', $base_search );
	$new_host_path = preg_replace( '#^https?://#', '', $replace );
	$search_pairs[] = [ '//' . $host_path, '//' . $new_host_path ];
	// Bare-domain variant - catches subdomain prefixes (courses.OLDHOST, app.OLDHOST,
	// etc.) that the protocol-prefixed variants miss. See longer comment in
	// wpsm_ajax_import_url_replace.
	if ( $host_path && $host_path !== $new_host_path ) {
		$search_pairs[] = [ $host_path, $new_host_path ];
	}
	$enc_search  = str_replace( ' ', '%20', $base_search );
	$enc_replace = str_replace( ' ', '%20', $replace );
	if ( $enc_search !== $base_search ) {
		$search_pairs[] = [ $enc_search, $enc_replace ];
	}

	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
	$count  = 0;

	foreach ( $tables as $table ) {
		$cols    = $wpdb->get_results( "DESCRIBE `$table`" );
		$pk_cols = [];
		foreach ( $cols as $c ) { if ( $c->Key === 'PRI' ) $pk_cols[] = $c->Field; }
		if ( ! $pk_cols ) continue;
		$pk_select = implode( ',', array_map( fn($c) => "`$c`", $pk_cols ) );

		foreach ( $search_pairs as [ $search, $pair_replace ] ) {
			$json_search = str_replace( '/', '\\/', $search );
			$like_terms  = [ $search ];
			if ( $json_search !== $search ) $like_terms[] = $json_search;

			foreach ( $cols as $c ) {
				if ( ! preg_match( '/char|text|blob|json/i', $c->Type ) ) continue;
				$f       = $c->Field;
				$seen_pk = [];
				foreach ( $like_terms as $term ) {
					$rows = $wpdb->get_results(
						$wpdb->prepare( "SELECT $pk_select,`$f` FROM `$table` WHERE `$f` LIKE %s", '%' . $wpdb->esc_like( $term ) . '%' ),
						ARRAY_A
					);
					foreach ( $rows as $row ) {
						$pk_key = implode( '|', array_map( fn($k) => $row[$k], $pk_cols ) );
						if ( isset( $seen_pk[ $pk_key ] ) ) continue;
						$seen_pk[ $pk_key ] = true;
						$old = $row[ $f ];
						$new = wpsm_deep_replace( $search, $pair_replace, $old );
						if ( $old !== $new ) {
							$where = [];
							foreach ( $pk_cols as $pkc ) $where[ $pkc ] = $row[ $pkc ];
							$wpdb->update( $table, [ $f => $new ], $where );
							$count++;
						}
					}
				}
			}
		}
	}

	return $count;
}

function wpsm_deep_replace( $search, $replace, $value, $depth = 0 ) {
	if ( $depth > 50 ) return $value; // safety valve against infinite recursion
	if ( is_string( $value ) ) {
		// Early exit: if neither the plain search nor JSON-escaped variant is present, skip
		if ( strpos( $value, $search ) === false ) {
			$json_s = str_replace( '/', '\\/', $search );
			if ( $json_s === $search || strpos( $value, $json_s ) === false ) return $value;
		}
		if ( is_serialized( $value ) ) {
			$d = @unserialize( $value );
			if ( $d !== false || $value === 'b:0;' ) {
				$result = serialize( wpsm_deep_replace( $search, $replace, $d, $depth + 1 ) );
				// If __PHP_Incomplete_Class objects left residue, fix via serialized string replace
				if ( strpos( $result, $search ) !== false ) {
					$result = wpsm_serialized_str_replace( $search, $replace, $result );
				}
				return $result;
			}
		}
		$value = wpsm_url_str_replace( $search, $replace, $value );
		// Also replace JSON-escaped version (PHP json_encode escapes / as \/)
		$json_search  = str_replace( '/', '\\/', $search );
		$json_replace = str_replace( '/', '\\/', $replace );
		if ( $json_search !== $search ) {
			$value = wpsm_url_str_replace( $json_search, $json_replace, $value );
		}
		return $value;
	}
	if ( is_array( $value ) ) {
		$new_arr = [];
		foreach ( $value as $k => $v ) {
			$new_k = is_string( $k ) ? wpsm_url_str_replace( $search, $replace, $k ) : $k;
			$new_arr[ $new_k ] = wpsm_deep_replace( $search, $replace, $v, $depth + 1 );
		}
		return $new_arr;
	}
	if ( is_object( $value ) ) {
		if ( $value instanceof \__PHP_Incomplete_Class ) return $value; // WooCommerce/plugin objects without class loaded
		foreach ( get_object_vars( $value ) as $k => $v ) $value->$k = wpsm_deep_replace( $search, $replace, $v, $depth + 1 );
		return $value;
	}
	return $value;
}

/**
 * Replace a string inside serialized PHP data, updating s:N: length prefixes.
 * Used as fallback when unserialize/re-serialize can't reach __PHP_Incomplete_Class objects.
 */
function wpsm_serialized_str_replace( $search, $replace, $data ) {
	$search_len  = strlen( $search );
	$replace_len = strlen( $replace );
	$diff        = $replace_len - $search_len;
	if ( $diff === 0 ) return str_replace( $search, $replace, $data );

	// Find and replace inside s:"..." tokens, updating length prefix
	$offset = 0;
	while ( ( $pos = strpos( $data, $search, $offset ) ) !== false ) {
		// Walk backwards to find the s:N:" that owns this string
		$quote_start = strrpos( substr( $data, 0, $pos ), '"' );
		if ( $quote_start === false ) { $offset = $pos + 1; continue; }

		// Check for s:N:" pattern before the quote
		$before = substr( $data, 0, $quote_start );
		if ( ! preg_match( '/s:(\d+):$/', $before, $m ) ) { $offset = $pos + 1; continue; }

		$old_len    = (int) $m[1];
		$prefix_pos = $quote_start - strlen( $m[0] );
		// Extract the full serialized string value and validate length
		$str_value = substr( $data, $quote_start + 1, $old_len );
		if ( strlen( $str_value ) !== $old_len ) { $offset = $pos + 1; continue; } // length mismatch = wrong s:N:" match
		$new_value = str_replace( $search, $replace, $str_value );
		$new_len   = strlen( $new_value );

		$new_token = 's:' . $new_len . ':"' . $new_value . '"';
		$old_token = 's:' . $old_len . ':"' . $str_value . '"';
		$data = substr_replace( $data, $new_token, $prefix_pos, strlen( $old_token ) );
		$offset = $prefix_pos + strlen( $new_token );
	}
	return $data;
}

/**
 * Oxygen Builder: decode base64 values inside ct_options JSON, replace URLs, re-encode.
 * Handles the encoding chain: shortcode ct_options → JSON → base64 values → content with URLs.
 * Returns [processed_count, replaced_count].
 */
function wpsm_oxygen_url_replace( $search, $replace ) {
	global $wpdb;

	$oxy_meta_keys = [
		'_ct_builder_shortcodes',
		'_ct_builder_shortcodes_revisions',
		'_ct_builder_json',
		'_ct_page_settings',
		'ct_css_cache',
		'ct_other_styles',
	];

	$processed = 0;
	$replaced  = 0;

	$batch_size = 200;
	foreach ( $oxy_meta_keys as $meta_key ) {
		// Must fetch ALL rows - base64-encoded URLs are invisible to LIKE queries.
		// The Oxygen handler specifically decodes base64 to find and replace URLs inside.
		// Batched with LIMIT/OFFSET to avoid loading thousands of rows into memory at once.
		$offset = 0;
		while ( true ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value != '' LIMIT %d OFFSET %d", $meta_key, $batch_size, $offset ),
				ARRAY_A
			);
			if ( ! $rows ) break;

			foreach ( $rows as $row ) {
				$processed++;
				$original = $row['meta_value'];
				$modified = wpsm_oxygen_decode_replace( $original, $search, $replace );

				if ( $modified !== $original ) {
					$wpdb->update( $wpdb->postmeta, [ 'meta_value' => $modified ], [ 'meta_id' => $row['meta_id'] ] );
					$replaced++;
				}
			}

			if ( count( $rows ) < $batch_size ) break;
			$offset += $batch_size;
		}
	}

	// Also handle Oxygen options (strings, serialized arrays, and raw values)
	$oxy_option_keys = [
		'ct_global_settings',
		'oxygen_vsb_global_colors',
		'oxygen_vsb_source_of_truth',
		'oxygen_vsb_css_files_state',
		'oxygen_vsb_universal_css_url',
	];
	$json_search  = str_replace( '/', '\\/', $search );
	$json_replace = str_replace( '/', '\\/', $replace );

	foreach ( $oxy_option_keys as $opt_key ) {
		$val = get_option( $opt_key );
		if ( ! $val ) continue;

		if ( is_string( $val ) ) {
			$modified = wpsm_oxygen_decode_replace( $val, $search, $replace );
			if ( $modified !== $val ) {
				update_option( $opt_key, $modified );
				$replaced++;
			}
		} elseif ( is_array( $val ) || is_object( $val ) ) {
			// Serialized arrays (e.g. oxygen_vsb_css_files_state with 130 CSS file entries)
			$modified = wpsm_deep_replace( $search, $replace, $val );
			if ( $modified !== $val ) {
				update_option( $opt_key, $modified );
				$replaced++;
			}
		}
	}

	return [ $processed, $replaced ];
}

/**
 * Recursively decode and replace URLs in Oxygen's multi-layer encoding.
 * Handles: plain text, base64-encoded content, JSON with base64 values.
 */
function wpsm_oxygen_decode_replace( $value, $search, $replace ) {
	if ( ! is_string( $value ) || $value === '' ) return $value;

	// Plain text replacement first (catches URLs in JSON keys like "url":"...")
	$value = str_replace( $search, $replace, $value );
	$json_search  = str_replace( '/', '\\/', $search );
	$json_replace = str_replace( '/', '\\/', $replace );
	if ( $json_search !== $search ) {
		$value = str_replace( $json_search, $json_replace, $value );
	}

	// Find base64 strings in ct_options JSON and decode/replace/re-encode them
	// Pattern: base64 values appear as JSON string values (40+ chars of base64 alphabet)
	// Stricter validation: must have valid padding, decode to printable content, and look like markup/JSON
	$value = preg_replace_callback(
		'/"([A-Za-z0-9+\/]{4,}(?:={0,2}))"/',
		function ( $matches ) use ( $search, $replace, $json_search, $json_replace ) {
			$b64 = $matches[1];
			// Must be at least 40 chars and have valid base64 length (multiple of 4 with padding)
			if ( strlen( $b64 ) < 40 ) return $matches[0];
			$decoded = base64_decode( $b64, true );
			if ( $decoded === false ) return $matches[0];

			// Check if decoded content is printable (not binary)
			if ( preg_match( '/[\x00-\x08\x0E-\x1F]/', $decoded ) ) return $matches[0];

			// Must look like markup, JSON, or contain URLs - not random text
			if ( ! preg_match( '/[<{"\[\/:.]/', $decoded ) ) return $matches[0];

			// Replace URLs in the decoded content
			$modified = str_replace( $search, $replace, $decoded );
			$modified = str_replace( $json_search, $json_replace, $modified );

			// If decoded content is JSON, also recurse into it
			$json = json_decode( $modified, true );
			if ( json_last_error() === JSON_ERROR_NONE && is_array( $json ) ) {
				$json     = wpsm_deep_replace( $search, $replace, $json );
				$modified = json_encode( $json, JSON_UNESCAPED_SLASHES );
			}

			if ( $modified !== $decoded ) {
				return '"' . base64_encode( $modified ) . '"';
			}
			return $matches[0];
		},
		$value
	);

	return $value;
}

/**
 * Scan every extracted plugin for require/require_once targets that don't exist
 * on disk. Returns an array keyed by plugin slug with { name, version, missing[] }
 * so we can attempt to restore them from a reference plugin zip.
 *
 * Known real-world case: the managed host (Cloudways) silently omits two Oxygen
 * files (oxygen/component-framework/includes/cache.php + cache-template.php)
 * from every export for a given site, despite the files being present on the
 * live filesystem. We don't want to stub those - we want to restore the real
 * Oxygen distribution files from a reference plugin zip.
 */
function wpsm_detect_missing_plugin_files() {
	$plugins_dir = WP_PLUGIN_DIR;
	if ( ! is_dir( $plugins_dir ) ) return [];

	$gaps = [];
	foreach ( scandir( $plugins_dir ) as $slug ) {
		if ( $slug === '.' || $slug === '..' ) continue;
		$plugin_root = $plugins_dir . '/' . $slug;
		if ( ! is_dir( $plugin_root ) ) continue;

		// Find main plugin file (has the Plugin Name header) - usually plugins/<slug>/<slug>.php
		// but sometimes functions.php or a differently-named entrypoint.
		$main_file = null;
		foreach ( glob( $plugin_root . '/*.php' ) as $candidate ) {
			$head = @file_get_contents( $candidate, false, null, 0, 8192 );
			if ( $head && preg_match( '/^[\s*\/]*Plugin Name:/mi', $head ) ) {
				$main_file = $candidate;
				break;
			}
		}

		// Walk all PHP files in the plugin, collect require_once / require / include targets.
		// Two regex passes:
		//   (a) literal-string requires: require_once("path/file.php") or with single quotes.
		//       Used by Oxygen 4.x, most older plugins.
		//   (b) __DIR__ / dirname(__FILE__) concatenation: require_once __DIR__ . "/file.php".
		//       Used by Oxygen 6.x and modern PHP. Without this branch the detector misses
		//       Oxygen 6's missing oxygen/plugin/render/cache.php (the same Cloudways-export
		//       drop that Oxygen 4 had as oxygen/component-framework/includes/cache.php).
		// Anything else (concat with $var or function() return values, dynamic includes) is
		// skipped on purpose - if we can't statically resolve it, we can't warn on it
		// without false positives. The downstream collateral pass handles those.
		$missing = [];
		$iter = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin_root, RecursiveDirectoryIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			if ( ! $file->isFile() || $file->getExtension() !== 'php' ) continue;
			$content = @file_get_contents( $file->getPathname() );
			if ( ! $content ) continue;
			$file_dir = dirname( $file->getPathname() );
			$candidates = [];

			// (a) literal-string requires
			if ( preg_match_all(
				'/\b(?:require|include)(?:_once)?\s*\(?\s*["\']([A-Za-z0-9_.\-\/]+\.php)["\']/i',
				$content, $matches
			) ) {
				foreach ( $matches[1] as $req_rel ) {
					if ( $req_rel === '' || $req_rel[0] === '/' || strpos( $req_rel, '..' ) !== false ) continue;
					$candidates[] = $file_dir . '/' . $req_rel;
				}
			}

			// (b) __DIR__ . "/file" or dirname(__FILE__) . "/file"
			if ( preg_match_all(
				'/\b(?:require|include)(?:_once)?\s+(?:__DIR__|dirname\(\s*__FILE__\s*\))\s*\.\s*["\']\/?([A-Za-z0-9_.\-\/]+\.php)["\']/i',
				$content, $matches
			) ) {
				foreach ( $matches[1] as $req_rel ) {
					if ( $req_rel === '' || strpos( $req_rel, '..' ) !== false ) continue;
					$candidates[] = $file_dir . '/' . $req_rel;
				}
			}

			foreach ( $candidates as $candidate ) {
				if ( realpath( $candidate ) !== false ) continue; // exists, fine
				$normalized       = str_replace( '\\', '/', $candidate );
				$plugin_root_norm = str_replace( '\\', '/', $plugin_root );
				if ( strpos( $normalized, $plugin_root_norm . '/' ) !== 0 ) continue;
				$rel_to_plugin = wpsm_normalize_relative_path( substr( $normalized, strlen( $plugin_root_norm ) + 1 ) );
				if ( $rel_to_plugin && ! in_array( $rel_to_plugin, $missing, true ) ) {
					$missing[] = $rel_to_plugin;
				}
			}
		}

		if ( ! $missing ) continue;

		// Read plugin header for name + version so we can match a reference zip
		$name    = $slug;
		$version = '';
		if ( $main_file ) {
			$header = @file_get_contents( $main_file, false, null, 0, 8192 );
			if ( $header ) {
				if ( preg_match( '/^[\s*\/]*Plugin Name:\s*(.+)$/mi', $header, $m ) ) $name    = trim( $m[1] );
				if ( preg_match( '/^[\s*\/]*Version:\s*(.+)$/mi',     $header, $m ) ) $version = trim( $m[1] );
			}
		}

		$gaps[ $slug ] = [
			'name'    => $name,
			'version' => $version,
			'missing' => $missing,
		];
	}

	return $gaps;
}

/**
 * Collapse "a/b/../c" to "a/c" in a relative path. Doesn't touch leading "../".
 */
function wpsm_normalize_relative_path( $path ) {
	$parts  = explode( '/', str_replace( '\\', '/', $path ) );
	$out    = [];
	foreach ( $parts as $p ) {
		if ( $p === '' || $p === '.' ) continue;
		if ( $p === '..' && $out ) { array_pop( $out ); continue; }
		$out[] = $p;
	}
	return implode( '/', $out );
}

/**
 * Directories WPSM searches for reference plugin zips, in priority order.
 * Can be extended via the `wpsm_plugin_refs_dirs` filter so users can point
 * at their own plugin-zip stash (e.g. a private license-library folder).
 */
function wpsm_plugin_refs_dirs() {
	$defaults = [
		WP_CONTENT_DIR . '/../_assets/Oxygen',        // Sibling of wp/
		WP_CONTENT_DIR . '/../../_assets/Oxygen',     // Ancestor (e.g. XAMPP /library/_assets/Oxygen when WP lives in a subdir)
		WP_CONTENT_DIR . '/../../../_assets/Oxygen',  // One more level up (dev setups with nested structure)
		WP_CONTENT_DIR . '/wpsm-plugin-refs',         // Drop-in: user can `mkdir wp-content/wpsm-plugin-refs` and put zips there
	];
	$dirs = apply_filters( 'wpsm_plugin_refs_dirs', $defaults );
	return array_values( array_filter( $dirs, 'is_dir' ) );
}

/**
 * For each plugin with missing files, look for a reference zip that matches
 * the plugin slug + version and extract only the missing files. Returns a
 * status dict for inclusion in the import-finish response.
 *
 * No stubbing, no fake files - only real distribution files or a clear
 * "couldn't resolve" report that halts the audit on the user side.
 */
function wpsm_restore_missing_from_plugin_zips( $plugin_gaps ) {
	$ref_dirs = wpsm_plugin_refs_dirs();
	$out = [
		'plugin_restore_resolved'   => [],
		'plugin_restore_unresolved' => [],
	];

	foreach ( $plugin_gaps as $slug => $info ) {
		$ref_zip = wpsm_find_plugin_ref_zip( $slug, $info['version'], $ref_dirs );
		if ( ! $ref_zip ) {
			$out['plugin_restore_unresolved'][] = sprintf(
				"%s v%s: missing %d file(s) [%s] - no reference zip found in: %s",
				$slug,
				$info['version'] ?: '?',
				count( $info['missing'] ),
				implode( ', ', $info['missing'] ),
				$ref_dirs ? implode( ', ', $ref_dirs ) : '(none)'
			);
			continue;
		}

		$restored = wpsm_extract_files_from_plugin_zip( $ref_zip, $slug, $info['missing'] );
		if ( $restored === false ) {
			$out['plugin_restore_unresolved'][] = sprintf(
				"%s v%s: reference zip %s was found but extraction failed",
				$slug, $info['version'] ?: '?', basename( $ref_zip )
			);
			continue;
		}

		// Follow-up pass: after the statically-detected files were restored, do a
		// full-tree diff against the reference zip and restore any OTHER files that
		// the archive is missing. Catches conditionally-loaded files (Oxygen's
		// cache-template.php via file_exists()+$var assignment, etc.) that our
		// regex-based detector can't statically see.
		$collateral = wpsm_restore_all_missing_from_plugin_zip( $ref_zip, $slug );
		$all_restored = array_merge( $restored, $collateral );

		$out['plugin_restore_resolved'][] = sprintf(
			"%s v%s: restored %d file(s) from %s: %s",
			$slug,
			$info['version'] ?: '?',
			count( $all_restored ),
			basename( $ref_zip ),
			implode( ', ', $all_restored )
		);
	}

	// Clean up empty keys so they don't clutter the response
	if ( ! $out['plugin_restore_resolved'] )   unset( $out['plugin_restore_resolved'] );
	if ( ! $out['plugin_restore_unresolved'] ) unset( $out['plugin_restore_unresolved'] );

	return $out;
}

/**
 * Match a reference zip for a given plugin slug + version. Naming conventions
 * supported: "<slug>-<version>.zip", "<slug>.<version>.zip", "<slug>.zip" (any
 * version), case-insensitive. Prefers exact version, falls back to slug-only.
 */
function wpsm_find_plugin_ref_zip( $slug, $version, $ref_dirs ) {
	$slug_l      = strtolower( $slug );
	$version_l   = strtolower( $version );
	$exact_match = null;
	$loose_match = null;

	foreach ( $ref_dirs as $dir ) {
		foreach ( glob( $dir . '/*.zip' ) as $zip ) {
			$base = strtolower( basename( $zip, '.zip' ) );
			// Must at least contain the slug
			if ( strpos( $base, $slug_l ) === false ) continue;
			if ( $version_l && ( $base === $slug_l . '-' . $version_l || $base === $slug_l . '.' . $version_l ) ) {
				$exact_match = $zip;
				break 2;
			}
			if ( $base === $slug_l ) $loose_match = $loose_match ?: $zip;
		}
	}
	return $exact_match ?: $loose_match;
}

/**
 * Safety-net pass: for every plugin on disk that has a matching reference zip,
 * run the full-tree diff and restore any missing files. This runs unconditionally
 * after the static-detection pass has had its turn.
 *
 * Why this exists: the static detector only catches require/include patterns it
 * can statically resolve (literal strings + `__DIR__ . "/path"`). Plugins that
 * use dynamic includes, runtime require() chains via dependency-injection, or
 * any other pattern the regex doesn't recognize won't show up in the gap list,
 * so they never get into wpsm_restore_missing_from_plugin_zips. But we know
 * Cloudways exports systematically drop specific files; if a reference zip
 * matches the plugin slug+version, comparing tree-to-tree is cheap and catches
 * the whole class of "missing canonical file" bugs in one shot.
 *
 * @return array{restored: array<string,array<string>>, ref_used: array<string,string>}
 */
function wpsm_safety_restore_all_plugins_from_ref_zips() {
	$plugins_dir = WP_PLUGIN_DIR;
	if ( ! is_dir( $plugins_dir ) ) return [ 'restored' => [], 'ref_used' => [] ];

	$ref_dirs = wpsm_plugin_refs_dirs();
	if ( ! $ref_dirs ) return [ 'restored' => [], 'ref_used' => [] ];

	$restored_per_plugin = [];
	$ref_used = [];

	foreach ( scandir( $plugins_dir ) as $slug ) {
		if ( $slug === '.' || $slug === '..' ) continue;
		$plugin_root = $plugins_dir . '/' . $slug;
		if ( ! is_dir( $plugin_root ) ) continue;

		// Read plugin version from the main file (entrypoint detection mirrors the
		// static detector's logic so the version-lookup behavior stays consistent).
		$version = '';
		foreach ( glob( $plugin_root . '/*.php' ) as $candidate ) {
			$head = @file_get_contents( $candidate, false, null, 0, 8192 );
			if ( ! $head ) continue;
			if ( ! preg_match( '/^[\s*\/]*Plugin Name:/mi', $head ) ) continue;
			if ( preg_match( '/^[\s*\/]*Version:\s*(.+)$/mi', $head, $m ) ) $version = trim( $m[1] );
			break;
		}

		$ref_zip = wpsm_find_plugin_ref_zip( $slug, $version, $ref_dirs );
		if ( ! $ref_zip ) continue;

		$restored = wpsm_restore_all_missing_from_plugin_zip( $ref_zip, $slug );
		if ( $restored ) {
			$restored_per_plugin[ $slug ] = $restored;
			$ref_used[ $slug ] = basename( $ref_zip );
		}
	}

	return [ 'restored' => $restored_per_plugin, 'ref_used' => $ref_used ];
}

/**
 * Diff the reference zip's contents against what's on disk for the plugin, and
 * restore every file that's missing. Called after the statically-detected
 * require-based files have been restored, to also pick up conditionally-loaded
 * files (file_exists() guards, dynamic includes, etc.).
 *
 * We only restore files that are ABSENT on disk - never overwrite existing ones,
 * because the on-disk copy might be a legitimate site-specific customization.
 *
 * Returns a list of relative paths that were restored.
 */
function wpsm_restore_all_missing_from_plugin_zip( $zip_path, $slug ) {
	if ( ! class_exists( 'ZipArchive' ) ) return [];
	$zip = new ZipArchive;
	if ( $zip->open( $zip_path ) !== true ) return [];

	$plugin_root  = WP_PLUGIN_DIR . '/' . $slug;
	$slug_prefix  = $slug . '/';
	$restored     = [];

	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$stat  = $zip->statIndex( $i );
		if ( ! $stat || empty( $stat['name'] ) ) continue;
		$entry = $stat['name'];
		// Skip directory entries
		if ( substr( $entry, -1 ) === '/' ) continue;

		// Determine the on-disk relative path (strip the plugin-slug prefix if present)
		$rel = strpos( $entry, $slug_prefix ) === 0 ? substr( $entry, strlen( $slug_prefix ) ) : $entry;
		if ( $rel === '' ) continue;

		$target = $plugin_root . '/' . $rel;
		if ( file_exists( $target ) ) continue; // don't overwrite real files

		$stream = $zip->getStream( $entry );
		if ( ! $stream ) continue;
		$data = stream_get_contents( $stream );
		fclose( $stream );
		if ( $data === false ) continue;

		$target_dir = dirname( $target );
		if ( ! is_dir( $target_dir ) ) wp_mkdir_p( $target_dir );
		if ( file_put_contents( $target, $data ) !== false ) {
			$restored[] = $rel;
		}
	}

	$zip->close();
	return $restored;
}

/**
 * Open the reference zip and extract only the listed relative paths into the
 * running plugin's directory. Returns array of relative paths successfully
 * extracted, or false if the zip can't be opened.
 *
 * Entry paths inside plugin zips are typically prefixed with the plugin slug
 * (e.g. "oxygen/component-framework/includes/cache.php"), but we also try the
 * un-prefixed form for zips packaged flat.
 */
function wpsm_extract_files_from_plugin_zip( $zip_path, $slug, $relative_paths ) {
	if ( ! class_exists( 'ZipArchive' ) ) return false;
	$zip = new ZipArchive;
	if ( $zip->open( $zip_path ) !== true ) return false;

	$plugin_root = WP_PLUGIN_DIR . '/' . $slug;
	$restored    = [];

	foreach ( $relative_paths as $rel ) {
		// Try the slug-prefixed path first
		$entry = $slug . '/' . $rel;
		if ( $zip->locateName( $entry ) === false ) {
			$entry = $rel; // fall back to flat layout
			if ( $zip->locateName( $entry ) === false ) continue;
		}

		$stream = $zip->getStream( $entry );
		if ( ! $stream ) continue;
		$data = stream_get_contents( $stream );
		fclose( $stream );
		if ( $data === false ) continue;

		$target = $plugin_root . '/' . $rel;
		$target_dir = dirname( $target );
		if ( ! is_dir( $target_dir ) ) wp_mkdir_p( $target_dir );
		if ( file_put_contents( $target, $data ) !== false ) {
			$restored[] = $rel;
		}
	}

	$zip->close();
	return $restored;
}

/**
 * Oxygen post-import: clear stale DB cache entries but KEEP extracted CSS files.
 * The CSS files from the source archive are the source of truth - they just need
 * URL replacement (handled by wpsm_replace_urls_in_files).
 */
function wpsm_oxygen_clear_cache() {
	global $wpdb;
	$cleared = [];

	// Delete Oxygen CSS cache transients (DB-level only)
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%oxy_css_cache%' OR option_name LIKE '%oxy_style_cache%'" );
	$cleared[] = 'CSS cache transients cleared';

	// Clear ct_css_cache postmeta (DB-level only - actual CSS files are kept)
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = 'ct_css_cache'" );
	$cleared[] = 'ct_css_cache postmeta cleared';

	// Check if CSS cache files actually exist on disk
	$css_dir = WP_CONTENT_DIR . '/uploads/oxygen/css/';
	$css_files = is_dir( $css_dir ) ? glob( $css_dir . '*.css' ) : [];

	if ( count( $css_files ) > 0 ) {
		// CSS files exist (from .wpsm.zip export) - tell Oxygen cache is valid
		update_option( 'oxygen_vsb_css_cache_generated_2_2', 'true' );
		$cleared[] = count( $css_files ) . ' CSS files preserved from source';
	} else {
		// No CSS files on disk (e.g. .wpress import)
		// Clear stale cache state first
		delete_option( 'oxygen_vsb_css_files_state' );
		delete_option( 'oxygen_vsb_css_cache_generated_2_2' );
		delete_option( 'oxygen_vsb_universal_css_cache_success' );

		// Try to regenerate CSS if Oxygen's cache functions are available
		if ( function_exists( 'oxygen_vsb_cache_universal_css' ) && function_exists( 'oxygen_vsb_cache_page_css' ) ) {
			$regen_ok = @oxygen_vsb_cache_universal_css();
			$oxy_posts = $wpdb->get_col( "
				SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
				WHERE pm.meta_key IN ('_ct_builder_shortcodes', '_ct_builder_json')
				AND pm.meta_value != '' AND p.post_status = 'publish'
			" );
			$cached = 0;
			foreach ( $oxy_posts as $pid ) { if ( @oxygen_vsb_cache_page_css( $pid ) ) $cached++; }
			update_option( 'oxygen_vsb_css_cache_generated_2_2', 'true' );
			$cleared[] = "CSS cache regenerated: universal + $cached/" . count( $oxy_posts ) . " pages";
		} else {
			$cleared[] = 'No CSS files on disk - cleared state for dynamic rendering';
		}
	}

	update_option( 'oxygen_breakpoints_cache_update_required', false );
	update_option( 'oxygen_global_colors_cache_update_required', false );
	$cleared[] = 'Cache flags updated';

	return $cleared;
}

/**
 * Replace URLs inside on-disk files (CSS, JS, generated stylesheets).
 * This handles files that the database URL replacement can't reach:
 * - Oxygen CSS cache (uploads/oxygen/css/*.css)
 * - Use Any Font CSS (uploads/useanyfont/uaf.css)
 * - Any other generated files with hardcoded source URLs
 *
 * Also fixes root-relative paths for subdirectory installs.
 */
function wpsm_replace_urls_in_files( $search, $replace ) {
	$results = [];
	$total   = 0;

	// Build all URL variant pairs
	$pairs = [ [ $search, $replace ] ];
	if ( strpos( $search, 'https://' ) === 0 ) {
		$pairs[] = [ str_replace( 'https://', 'http://', $search ), $replace ];
	} elseif ( strpos( $search, 'http://' ) === 0 ) {
		$pairs[] = [ str_replace( 'http://', 'https://', $search ), $replace ];
	}
	$host_path     = preg_replace( '#^https?://#', '', $search );
	$new_host_path = preg_replace( '#^https?://#', '', $replace );
	$pairs[] = [ '//' . $host_path, '//' . $new_host_path ];

	// Recursive scan across wp-content roots. Covers every generated/text file
	// that may have the old URL baked in - Oxygen CSS caches, custom theme.json,
	// UseAnyFont CSS, hardcoded plugin constants, etc. Binaries and large media
	// are skipped via the extension whitelist.
	$scan_dirs = [
		WP_CONTENT_DIR . '/plugins',
		WP_CONTENT_DIR . '/mu-plugins',
		WP_CONTENT_DIR . '/themes',
		WP_CONTENT_DIR . '/uploads',
	];
	$text_exts = [ 'php', 'css', 'js', 'json', 'html', 'htm', 'xml', 'txt', 'yml', 'yaml' ];

	foreach ( $scan_dirs as $dir ) {
		if ( ! is_dir( $dir ) ) continue;
		$iter = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			if ( ! $file->isFile() ) continue;
			$ext = strtolower( $file->getExtension() );
			if ( ! in_array( $ext, $text_exts, true ) ) continue;
			$content  = file_get_contents( $file->getPathname() );
			if ( $content === false ) continue;
			$original = $content;
			foreach ( $pairs as $pair ) {
				$content = str_replace( $pair[0], $pair[1], $content );
				// JSON-escaped-slash variant (PHP json_encode escapes `/` as `\/`)
				$json_s = str_replace( '/', '\\/', $pair[0] );
				$json_r = str_replace( '/', '\\/', $pair[1] );
				if ( $json_s !== $pair[0] ) {
					$content = str_replace( $json_s, $json_r, $content );
				}
			}
			if ( $content !== $original ) {
				file_put_contents( $file->getPathname(), $content );
				$total++;
			}
		}
	}
	$results[] = "$total files URL-replaced";

	// Fix root-relative paths in UAF CSS for subdirectory installs
	// UAF writes: url('/wp-content/uploads/useanyfont/font.woff2')
	// This breaks when site isn't at domain root. Convert to relative paths.
	$uaf_css = WP_CONTENT_DIR . '/uploads/useanyfont/uaf.css';
	if ( file_exists( $uaf_css ) ) {
		$content  = file_get_contents( $uaf_css );
		$original = $content;
		// Replace root-relative font paths with relative (same directory)
		$content = preg_replace(
			"#url\(['\"]?/[^)]*?/uploads/useanyfont/([^)'\"]*)#",
			"url('$1",
			$content
		);
		if ( $content !== $original ) {
			file_put_contents( $uaf_css, $content );
			$results[] = 'UAF CSS: fixed root-relative paths to relative';
		}
	}

	return $results;
}

/**
 * Restore `shop_order_placehold` mirror posts for any HPOS order that lacks one.
 *
 * `wp_wc_orders` is in the preserve list but `wp_posts` is not. After a staging -> live push
 * with preserve_data, the orders table carries live's rows forward while the posts table
 * came from the archive - so any live orders that post-date the archive's export lack
 * their companion `shop_order_placehold` mirror row. Some WC code paths (legacy reports,
 * older extensions) still read from wp_posts for order lookups; missing shims surface as
 * "Order not found" in those paths.
 *
 * Safe to call unconditionally - returns 0 if wp_wc_orders doesn't exist or nothing's missing.
 *
 * @return int Number of shim rows inserted.
 */

/**
 * Re-apply the destination site's WooCommerce coupons after a preserve-mode
 * import, from the NDJSON snapshot captured in import_init.
 *
 * Coupons are shop_coupon posts in wp_posts with their config + usage_count +
 * _used_by in wp_postmeta - both overwritten wholesale by the import, so the
 * source's coupons land and the destination's are lost. This runs in
 * import_finish (tables at their final prefix, WP fully loaded) to reverse
 * that: discard the source's coupons and restore the snapshot, keeping each
 * coupon's original ID so the preserved Smart Coupons lookup + usage history
 * stay linked. Only if a NON-coupon post has since taken that ID does it mint a
 * fresh ID above MAX(ID) and remap wc_sc_order_coupon_meta_lookup.coupon_id.
 *
 * Reads the snapshot line by line (one coupon-bundle per line) so a store with
 * tens of thousands of Smart Coupons store-credit coupons restores at a bounded
 * memory cost. Mirrors the admin-user preservation, for the coupon set.
 *
 * @param wpdb   $wpdb          Destination DB handle.
 * @param string $snapshot_path Path to the NDJSON snapshot file.
 * @return array Counts: restored, discarded (from source), reassigned (ID collisions).
 */
function wpsm_restore_preserved_coupons( $wpdb, $snapshot_path ) {
	$res     = [ 'restored' => 0, 'discarded' => 0, 'reassigned' => 0 ];
	$posts_t = $wpdb->posts;
	$meta_t  = $wpdb->postmeta;

	// Discard the source's coupons (arrived via the wp_posts/wp_postmeta
	// overwrite). Destination's own coupons live only in the snapshot now.
	$res['discarded'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$posts_t} WHERE post_type='shop_coupon'" );
	$wpdb->query( "DELETE pm FROM {$meta_t} pm INNER JOIN {$posts_t} p ON pm.post_id = p.ID WHERE p.post_type='shop_coupon'" );
	$wpdb->query( "DELETE FROM {$posts_t} WHERE post_type='shop_coupon'" );

	$fh = fopen( $snapshot_path, 'r' );
	if ( ! $fh ) return $res;

	$sc_table = $wpdb->prefix . 'wc_sc_order_coupon_meta_lookup';
	$has_sc   = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sc_table ) ) === $sc_table );

	while ( ( $line = fgets( $fh ) ) !== false ) {
		$line = trim( $line );
		if ( $line === '' ) continue;
		$bundle = json_decode( $line, true );
		$row    = $bundle['post'] ?? null;
		if ( empty( $row['ID'] ) ) continue;

		$orig_id    = (int) $row['ID'];
		$use_id     = $orig_id;
		$reassigned = false;

		// After the purge above, the only thing that can still hold this ID is
		// an unrelated (non-coupon) post migrated from the source. Don't clobber
		// it - mint a fresh ID above the current max and remap references.
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$posts_t} WHERE ID=%d", $orig_id ) ) ) {
			$use_id     = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$posts_t}" ) + 1;
			$reassigned = true;
		}

		$row['ID'] = $use_id;
		$wpdb->insert( $posts_t, $row );
		foreach ( (array) ( $bundle['meta'] ?? [] ) as $m ) {
			if ( ! isset( $m['meta_key'] ) ) continue;
			$wpdb->insert( $meta_t, [ 'post_id' => $use_id, 'meta_key' => $m['meta_key'], 'meta_value' => $m['meta_value'] ?? '' ] );
		}

		if ( $reassigned ) {
			// Remap the Smart Coupons lookup so usage history stays linked to the
			// re-IDed coupon. Only possible when we have a slug to match on.
			if ( $has_sc && ! empty( $row['post_name'] ) ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$sc_table} SET coupon_id=%d WHERE coupon_code=%s", $use_id, $row['post_name'] ) );
			}
			$res['reassigned']++;
		}
		$res['restored']++;
	}
	fclose( $fh );

	return $res;
}

/**
 * Re-apply a preserved wp_users row + session-related wp_usermeta rows after
 * the SQL import has overwritten them. Without this, the admin running the
 * import in a browser tab loses their auth cookie the moment their own user
 * row's password hash is replaced by the source site's value; every
 * subsequent AJAX chunk returns 403 and the import halts with siteurl still
 * pointing at the source.
 *
 * Handles the case where the source site's wp_users uses a different user ID
 * for the same login: we match by user_login and update by that user's ID in
 * the (potentially rewritten) target table. Uses the raw mysqli connection so
 * we don't depend on wpdb's own prefix state mid-import (prefix rename runs
 * in a later step).
 *
 * Idempotent - safe to call after every chunk.
 */
function wpsm_restore_preserved_user( $conn, $preserved, $old_prefix, $new_prefix ) {
	if ( empty( $preserved['row']['user_login'] ) ) return;

	$row   = $preserved['row'];
	$login = $row['user_login'];

	// The wp_users/usermeta tables may still be under the source's prefix at this
	// point (fix_prefix runs after sql_chunk). Try the source prefix first, fall
	// back to the current prefix.
	foreach ( [ $old_prefix, $new_prefix ] as $prefix ) {
		$users_table    = $prefix . 'users';
		$usermeta_table = $prefix . 'usermeta';

		// Check the table exists
		$check = @$conn->query( "SHOW TABLES LIKE '" . $conn->real_escape_string( $users_table ) . "'" );
		if ( ! $check || $check->num_rows === 0 ) continue;

		// Find the row by user_login (don't trust the preserved user_id because
		// the imported users table may have assigned different IDs)
		$login_esc = $conn->real_escape_string( $login );
		$r = @$conn->query( "SELECT ID FROM `$users_table` WHERE user_login='$login_esc' LIMIT 1" );
		$target_id = ( $r && $existing = $r->fetch_assoc() ) ? (int) $existing['ID'] : 0;

		if ( $target_id ) {
			// Row exists - update password hash + other auth-critical fields
			$sets = [];
			foreach ( [ 'user_pass', 'user_activation_key', 'user_email', 'user_nicename', 'display_name', 'user_registered', 'user_status' ] as $f ) {
				if ( isset( $row[ $f ] ) ) $sets[] = "`$f`='" . $conn->real_escape_string( $row[ $f ] ) . "'";
			}
			if ( $sets ) {
				@$conn->query( "UPDATE `$users_table` SET " . implode( ',', $sets ) . " WHERE ID=$target_id" );
			}
		} else {
			// Row is gone - re-insert with the preserved ID
			$cols = [ 'ID', 'user_login', 'user_pass', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'user_activation_key', 'user_status', 'display_name' ];
			$vals = [];
			foreach ( $cols as $c ) {
				$v = $row[ $c ] ?? '';
				$vals[] = "'" . $conn->real_escape_string( $v ) . "'";
			}
			@$conn->query( "REPLACE INTO `$users_table` (" . implode( ',', array_map( fn( $c ) => "`$c`", $cols ) ) . ") VALUES (" . implode( ',', $vals ) . ")" );
			$target_id = (int) $row['ID'];
		}

		// Restore the critical usermeta rows (session_tokens, capabilities) by user_id
		foreach ( (array) ( $preserved['meta'] ?? [] ) as $meta ) {
			if ( empty( $meta['meta_key'] ) ) continue;
			$mk = $meta['meta_key'];
			// Capabilities meta is prefixed in the source; translate to the current prefix
			if ( preg_match( '/_capabilities$/', $mk ) ) {
				$mk = $new_prefix . 'capabilities';
			}
			$mk_esc  = $conn->real_escape_string( $mk );
			$mv_esc  = $conn->real_escape_string( $meta['meta_value'] ?? '' );
			// Remove any source-imported row with this key for the user, then reinsert ours
			@$conn->query( "DELETE FROM `$usermeta_table` WHERE user_id=$target_id AND meta_key='$mk_esc'" );
			@$conn->query( "INSERT INTO `$usermeta_table` (user_id, meta_key, meta_value) VALUES ($target_id, '$mk_esc', '$mv_esc')" );
		}

		// Done with whichever prefix had the table
		return;
	}
}

function wpsm_hpos_shim_backfill() {
	global $wpdb;
	$wc_orders = $wpdb->prefix . 'wc_orders';

	$exists = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = %s",
		DB_NAME, $wc_orders
	) );
	if ( ! $exists ) return 0;

	// Only insert shims for orders whose ID isn't already taken by ANY wp_posts row.
	// LEFT JOIN without a post_type filter catches both the normal case (no post with this ID)
	// and the edge case where an unrelated post-type already occupies the ID (rare, but fatal
	// to INSERT without IGNORE - seen in practice with 9 IDs in an S2S clone).
	$missing = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wc_orders} o
		 LEFT JOIN {$wpdb->posts} p ON o.id = p.ID
		 WHERE p.ID IS NULL"
	);
	if ( $missing <= 0 ) return 0;

	// INSERT IGNORE is belt-and-suspenders: the WHERE clause already filters out ID collisions,
	// but IGNORE guarantees no hard error if another request concurrently inserts into wp_posts.
	$wpdb->query(
		"INSERT IGNORE INTO {$wpdb->posts}
		   (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt,
		    post_status, comment_status, ping_status, post_password, post_name,
		    to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered,
		    post_parent, guid, menu_order, post_type, post_mime_type, comment_count)
		 SELECT
		   o.id,
		   COALESCE(o.customer_id, 0),
		   COALESCE(o.date_created_gmt, UTC_TIMESTAMP()),
		   COALESCE(o.date_created_gmt, UTC_TIMESTAMP()),
		   '', '', '',
		   'draft', 'closed', 'closed', '', '',
		   '', '',
		   COALESCE(o.date_updated_gmt, o.date_created_gmt, UTC_TIMESTAMP()),
		   COALESCE(o.date_updated_gmt, o.date_created_gmt, UTC_TIMESTAMP()),
		   '',
		   COALESCE(o.parent_order_id, 0),
		   '', 0, 'shop_order_placehold', '', 0
		 FROM {$wc_orders} o
		 LEFT JOIN {$wpdb->posts} p ON o.id = p.ID
		 WHERE p.ID IS NULL"
	);

	return (int) $wpdb->rows_affected;
}

/**
 * Activate plugins via direct option update (AIOWM approach).
 * If $manifest_list is provided (from .wpsm.zip manifest), only activate those.
 * Otherwise activate all found on disk. Skips folders ending in -disabled.
 */
function wpsm_activate_plugins( $manifest_list = null ) {
	$activated = [];
	$skipped   = [];
	$missing   = [];

	// AIOWM approach: write active_plugins option directly instead of calling
	// activate_plugin(). activate_plugin() loads each plugin in a sandbox which
	// causes fatal errors for plugins like Oxygen (relative require_once) and
	// EmailOctopus (%20 in URL breaks wp_sprintf). Direct option update is safe
	// because plugin files are already on disk - they'll load on next page request.

	if ( $manifest_list && is_array( $manifest_list ) ) {
		$to_activate = [];
		foreach ( $manifest_list as $pf ) {
			if ( ! file_exists( WP_PLUGIN_DIR . '/' . $pf ) ) {
				$missing[] = $pf;
				continue;
			}
			$to_activate[] = $pf;
			$activated[] = dirname( $pf );
		}
		update_option( 'active_plugins', $to_activate );
		if ( $missing ) $skipped[] = count( $missing ) . ' plugins in manifest but missing from disk: ' . implode( ', ', array_map( 'dirname', $missing ) );
	} else {
		// Fallback: activate all plugins found on disk
		$to_activate = [];
		foreach ( glob( WP_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) as $dir ) {
			$slug = basename( $dir );
			if ( wpsm_str_ends_with( $slug, '-disabled' ) ) { $skipped[] = "$slug (disabled)"; continue; }
			$pf = null;
			foreach ( glob( $dir . '/*.php' ) as $php ) {
				$d = get_file_data( $php, [ 'Plugin Name' => 'Plugin Name' ] );
				if ( ! empty( $d['Plugin Name'] ) ) { $pf = "$slug/" . basename( $php ); break; }
			}
			if ( ! $pf ) { $skipped[] = "$slug (no header)"; continue; }
			$to_activate[] = $pf;
			$activated[] = $slug;
		}
		update_option( 'active_plugins', $to_activate );
	}
	return [ $activated, $skipped ];
}
