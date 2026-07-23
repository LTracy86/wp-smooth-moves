=== WP Smooth Moves ===
Contributors: ltracy
Donate link: https://buymeacoffee.com/lincolntracy
Tags: migration, clone, backup, export, import
Requires at least: 5.5
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 0.0.30
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Atomic WordPress site cloning. Export any site as a single .wpsm.zip and import on a blank install for a perfect, working clone.

== Description ==

WP Smooth Moves is a one-file site cloning plugin that produces a single archive containing **everything** - database, plugins, themes, mu-plugins, uploads. Activate the plugin on a blank WordPress install, drop in the archive, and the result is a working clone with all URLs rewritten correctly. No manual file copying. No missing plugins. No broken links. No "now go fix the URLs" step.

The plugin is built around a simple principle: **carry everything, replace URLs, done**. Source-site CSS caches, font files, plugin files, even Oxygen Builder's base64-encoded layout data are all carried verbatim and the URL replacement pass walks every text/blob column in every prefixed table (plus on-disk CSS files) to swap source URLs for destination URLs. Serialization-aware, so nested arrays and JSON blobs survive intact.

= Features =

* **One-archive export.** A `.wpsm.zip` is a regular ZIP with `database.sql`, a `manifest.json` (site URL, WP version, prefix, plugin list, table row counts, exported_at timestamp), and the entire `wp-content/` tree. Drop it on any blank WP install and import.
* **Both .wpsm.zip and .wpress import.** Existing AIOWM / All-in-One WP Migration `.wpress` archives import too - WPSM reads the binary header format directly, no separate extraction step.
* **Three upload paths:** browser upload (8 MB chunks, 3 in parallel, with retry + ETA), Remote URL (server downloads from a Google Drive share link or direct URL at server bandwidth), and resumable upload across browser reloads via localStorage.
* **Background-import mode.** Tick the checkbox and the import keeps running on the server via WP-Cron after the upload finishes - close the tab, come back later, status panel resumes.
* **Preserve existing data** option keeps WooCommerce orders, FunnelKit contacts + send history + view counts, Gravity Forms entries, EDD records, MemberPress, LearnDash progress, and 60+ other user-data tables on the destination while everything else gets cloned from the source. Use this when pushing staging changes to a live site with active transactions.
* **Pre-import SQL backup** of the destination DB, with a one-click rollback path if the import surfaces issues.
* **URL replacement** across every WP-prefixed table, every text/char/blob/json column, with a safety-net pass at the end of import to sweep residual references. Includes Oxygen Builder base64 deep replacement for `_ct_builder_shortcodes`, `_ct_builder_json`, `ct_style_sheets`, `ct_components_classes`. Bare-domain variant catches subdomain references (`courses.OLDHOST -> courses.NEWHOST`) that protocol-anchored variants miss.
* **Plugin file restoration.** If the source archive came from a host that systematically drops plugin files (Cloudways is a known offender for Oxygen 4 and Oxygen 6), WPSM detects the gaps and restores the missing files from a reference plugin zip if one is available, then runs a safety-net pass that diffs every plugin tree against its reference zip.
* **Manage Exports panel** lists every `.wpsm.zip` in `wp-content/uploads/wpsm_exports/` with size + mtime, per-row Download / Delete buttons, total-size summary, and a Delete-all button. A 24h cron also sweeps stale exports automatically.
* **Integrity report** at the end of every import: source URL replaced everywhere, table row counts vs manifest, theme verification, missing-plugin detection, residual-URL probe, and tables-without-PK warnings (because those rows are skipped by URL replace).
* **Production-grade defenses.** mysqli with `multi_query` batching for the SQL phase (50 stmts / 4 MB per batch), defensive `display_errors=Off` on the SQL handler so warnings can't corrupt the JSON response, foreign keys disabled during import then re-enabled, max_allowed_packet bumped to 256 MB per session, admin auth preserved across the SQL chunk that overwrites `wp_users`.

= Why "Smooth Moves"? =

Because every site migration tool I've used demands ten manual fix-up steps after the import "finishes" - copy missing plugin files by hand, re-run search-replace because the first one missed half the URLs, regenerate the CSS cache, deactivate the plugin that started fataling, fix the .htaccess. Smooth Moves carries everything, rewrites everything, verifies everything. The move should be smooth.

= Like the plugin? =

It's free and always will be. If it saved you time on a migration, you can [buy me a coffee](https://buymeacoffee.com/lincolntracy) - never required, always appreciated.

== Installation ==

1. Upload the `wp-smooth-moves` folder to your `/wp-content/plugins/` directory, or install through the WordPress plugin screen directly.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Go to **Tools -> Smooth Moves** in the admin sidebar.
4. To export the current site: switch to the **Export** tab and click **Export Site**. The archive lands in `wp-content/uploads/wpsm_exports/` and downloads to your browser.
5. To import an archive on this site: switch to the **Import** tab. Either paste a Remote URL (recommended for files over 100 MB) or upload from your computer. Click **Clone Site**.

= Recommended before first import =

* The destination site is overwritten in place. Take a backup outside the plugin first if the destination has anything you can't recreate.
* The plugin's "Backup current DB first" option (on by default) creates a SQL dump of the destination DB into `wp-content/uploads/wpsm_tmp/` before the import begins. The Rollback button uses that backup to restore the destination if anything goes wrong.

== Frequently Asked Questions ==

= How is this different from All-in-One WP Migration (AIOWM)? =

WPSM was built using AIOWM as the reference implementation; the goal was parity with AIOWM's import quality with three differences: (1) compressed archive format (a `.wpsm.zip` with a manifest is typically 3-5x smaller than the same site's `.wpress` because `.wpress` is uncompressed binary concatenation, where `.wpsm.zip` uses standard ZIP DEFLATE on text-heavy content like SQL dumps and PHP source); (2) no paywall on large sites or large databases; (3) first-class Oxygen Builder support including base64-encoded layout deep replacement.

WPSM also reads `.wpress` files directly, so AIOWM exports work as imports.

= Will the import overwrite my live site? =

Yes - that's what an import does. The destination site is replaced with the archive's contents. Use the "Preserve existing data" option (on the Import form) to keep WooCommerce orders, contacts, payments, and other transactional records on the destination while the rest gets cloned from source. Always take a backup first - the plugin makes one for you, but having a second copy outside the plugin is sound practice.

= My upload is slow. What can I do? =

Switch the Archive source radio to **Remote URL** instead of Upload from your computer. Paste a Google Drive share link or any direct download URL. The server will download the archive at server bandwidth (typically 100-500 Mbps to major cloud hosts) instead of being limited by your home internet's upload speed (typically 5-15 Mbps). On a 450 MB archive that's the difference between 7 minutes and 30 seconds.

For browser uploads, WPSM already chunks at 8 MB and uploads 3 chunks in parallel with per-chunk retry. If a chunk fails permanently, the localStorage-backed resume picks up from the last completed chunk on reload.

= Can I close my browser during the import? =

Yes. Tick the **Run import in the background** checkbox on the Import form. After your upload completes, the import is scheduled as a one-shot WP-Cron event and the browser tab is no longer required. Reopen the plugin page anytime to see current progress. The plugin polls a status transient every 2 seconds and resumes the visual progress automatically.

= What's preserved when I check "Preserve existing data"? =

A curated list of ~70 user-data tables: WooCommerce orders / customers / sessions / payment tokens / subscriptions, FunnelKit contacts / conversion tracking / page-view analytics / send history / scheduled jobs, Gravity Forms entries + form view counts, WPForms entries, EDD orders / customers / logs, MemberPress transactions, LearnDash student progress + quiz results, Action Scheduler tables, and a few more. Configuration tables (funnel definitions, automation step definitions, ESP connector settings, page-builder layouts) get the source's version because that's typically the change you want to push.

= Does this work with Oxygen Builder? =

Yes, including the base64-encoded layout data that breaks most other migration tools. WPSM decodes `_ct_builder_shortcodes`, `_ct_builder_json`, `ct_style_sheets`, and `ct_components_classes` postmeta and option values, runs URL replacement on the decoded content, and re-encodes. It also clears Oxygen's CSS cache after import (preserving any per-page CSS files from the source archive).

= What happens if the import fails partway through? =

The destination DB is restored from the pre-import backup that WPSM made before the SQL phase started. The backup file lives at `wp-content/uploads/wpsm_tmp/{session_id}_backup.sql`. The Rollback button on the import-finish screen handles this automatically. If the page becomes unreachable, you can restore from MySQL CLI directly using that file.

= What gets cleaned up when I uninstall? =

The `wp-content/uploads/wpsm_tmp/` directory (sessions, in-progress uploads, fetched-URL archives, pre-import backups) and all `wpsm_bg_progress_*` transients are removed. Your exported archives in `wp-content/uploads/wpsm_exports/` are NOT touched - those are treated as user data. Use the Manage Exports panel's "Delete all" button before uninstalling if you want them removed.

= Is there a Pro version? =

No. This plugin is free, GPLv2, and intentionally has no premium tier. If it's useful to you, [a coffee](https://buymeacoffee.com/lincolntracy) is a kind way to say thanks.

== Screenshots ==

1. The Export tab with the primary "Export Site" action and the Manage Exports panel listing prior archives.
2. The Import tab with the source-mode radio defaulted to Remote URL and the auto-detected source URL field.
3. A live import in progress, showing the chunked upload's MB/s + ETA log.
4. Background-import status panel with phase-by-phase progress and the close-tab-anytime hint.
5. Post-import integrity report with row-count verification, residual-URL probe, theme verification, and Oxygen cache regeneration.

== Changelog ==

= 0.0.30 - 2026-07-23 =
* Security: import session tokens are now 128-bit CSPRNG values (`random_bytes`) instead of a ~48-bit time-seeded `uniqid`/`md5` value, and the session fast-path rejects any token that isn't exactly 32 lowercase hex characters. Incorporates a coordinated disclosure against 0.0.28/0.0.29 from an external contributor.
* Security: the "import from Remote URL" fetch now uses WordPress's `wp_safe_remote_*` functions, which block requests to private, loopback, and link-local hosts (SSRF protection) on both the URL and any redirects. A per-import, off-by-default "Allow private/local network addresses" checkbox re-permits internal hosts when you are deliberately importing from a trusted LAN staging server.
* Fix: database connections now parse the socket form of `DB_HOST` (e.g. `localhost:/run/mysqld/mysqld.sock` used by Cloudways and similar managed hosts) the way WordPress core does, instead of passing the whole string as a TCP host. Previously this caused a "Connection refused" error and a hard fatal (HTTP 500 / non-JSON response) on the first export or import database chunk.
* New: Preserve Data now keeps the destination site's WooCommerce coupons. Coupon definitions and their real usage counts (`shop_coupon` posts in `wp_posts`/`wp_postmeta`, which the import overwrites wholesale) are snapshotted before the import and restored afterward, keeping each coupon's original ID. The snapshot is streamed to disk in batches so stores with tens of thousands of Smart Coupons store-credit coupons don't exhaust memory. Kept/discarded/re-ID'd counts appear in Run History.
* New: Preserve list now also protects Elementor Pro Forms submissions (`e_submissions*`) and StoreApps Smart Coupons tables (`wc_smart_coupons`, `wc_sc_order_coupon_meta_lookup`).
* New: "Server archive" import source. Import a `.wpsm.zip` already sitting in `wp-content/uploads/wpsm_exports/` with no upload and no remote fetch - ideal for same-server staging-to-production migrations.
* New: Run History now reports NEW and DROPPED tables (a pre-import vs post-import diff) alongside written/preserved, and normalizes source-prefixed names to the destination prefix so cross-prefix imports no longer list phantom table names.
* Warn: exporting a site with a very large number of WooCommerce coupons (Smart Coupons store credit) now surfaces a heads-up that the archive and any preserve snapshot may be large.

= 0.0.29 - 2026-07-12 =
* New: Run History tab. Every export and import now writes a per-run JSON log recording exactly which tables were packed into the archive (with row counts), which tables the import wrote, and which were held back by Preserve Data. Logs live in `wp-content/uploads/wpsm_logs/` (filesystem, not the database - imports overwrite the database) and the newest 20 are kept. View, refresh, and delete them from the new tab.
* New: Preserve Settings. Per-site overrides for the preserve list - mark any table "Always preserve" or "Always overwrite" on top of the built-in defaults, from a filterable table list showing each table's row count, default, and effective status. Overrides are stored in the `wpsm_preserve_overrides` option, applied to Preserve Data imports, and rescued across imports the same way payment gateway credentials are (captured at import start, restored at finish) so the destination site's rules survive the source's wp_options.
* Fix: preserve-list matching during the SQL pass now strips the SOURCE site's table prefix instead of the destination's. Previously, importing an archive whose prefix differed from the destination (e.g. `xyz_` source into `wp_` destination) silently preserved nothing, because `wp_` could not be stripped from `xyz_`-prefixed statements. Same-prefix clones (the common case) were unaffected.
* Fix: the preserve list is now resolved once at import start and carried in the session. Mid-import, wp_options belongs to the source site, so re-reading configuration during SQL chunks would apply the wrong site's settings.
* Uninstall now also removes the `wpsm_preserve_overrides` option and the `wpsm_logs/` directory.
* CLI note: `cli-import.php` keeps its own inlined default preserve list and does not read per-site overrides.

= 0.0.28 - 2026-07-02 =
* Security: the import extractor now rejects archive entries containing directory traversal ("../"), absolute paths, or null bytes, and verifies each destination resolves inside the WordPress root before writing. Previously an entry such as `wp-content/../wp-config.php` passed the `wp-content/` prefix check and could be written outside the intended tree when importing a maliciously crafted `.wpsm.zip`. Import of legitimate archives is unaffected.
* Security: exported `.wpsm.zip` archives now include a random token in the filename (e.g. `site-2026-07-02-a1b2c3d4e5f6g7h8.wpsm.zip`) so a full-site export cannot be downloaded from a guessable URL if the `wp-content/uploads/wpsm_exports/` directory is web-accessible (e.g. nginx, or Apache with AllowOverride disabled). The in-plugin download remains nonce- and capability-gated.

= 0.0.27 - 2026-05-30 =
* Bumped "Tested up to" from 6.4 to 6.9. Plugin activates cleanly and the admin UI renders on a WP 6.9.1 install (tdm-oxy6 testbed). No functional changes; housekeeping release ahead of the v1 self-hosted GitHub release.

= 0.0.26 - 2026-05-06 =
* Integrity report adds a 7th check that flags hardcoded `/wp-content/`, `/wp-includes/`, or `/wp-admin/` paths in `_ct_builder_shortcodes` + `_oxygen_data` postmeta string literals when source is root-installed and destination is subdir-installed. These root-relative paths in custom JS/PHP code blocks resolve correctly on the source but 404 on subdir clones, and WPSM's URL replace can't catch them (no full URL prefix to match). The new warning lists the affected post IDs and points users at `wp_upload_dir()['baseurl']` (PHP) or runtime base detection (JS) as the fix. Detection only - no auto-rewrite, since some user code may already be env-aware.

= 0.0.25 - 2026-04-29 =
* wp.org submission readiness: plugin header completed (Plugin URI, Author URI, Requires at least, Requires PHP, License, License URI, Text Domain, Domain Path). Author byline corrected from "Spooqs" (music identity) to "Lincoln Tracy" (dev identity). Added `load_plugin_textdomain` on init. Added `LICENSE` (GPLv2 full text), `uninstall.php` (cleans `wpsm_bg_progress_*` transients and `wpsm_tmp/` directory; preserves user's exports), `assets/icon.png` (32x32 archive-with-motion-arrows). Build script now bundles all required files into the release zip.

= 0.0.24 - 2026-04-29 =
* Admin-page footer with author / GitHub / Buy Me a Coffee links matching the wp-media-mage pattern.

= 0.0.23 - 2026-04-29 =
* Fix: URL replace pass missed subdomain references. Reports of ~4500 stale Cloudways URLs surviving a staging-to-live migration surfaced that the variant builder anchored on the bare host - subdomain prefixes (`courses.OLDHOST`) sat between the protocol and the searched host so none of the variants matched. Added a bare-domain variant whose substring match preserves any subdomain prefix automatically. Applied in chunked, safety-net, and Oxygen base64 URL-replace sites.

= 0.0.22 - 2026-04-28 =
* HOTFIX: JSON corruption mid-SQL on hosts with display_errors=On. The multi_query drain pattern emitted a warning past EOF, which PHP echoed onto stdout before wp_send_json's response, corrupting the AJAX reply and halting imports mid-write. Drain pattern rewritten to check more_results() first; ini_set('display_errors','0') added defensively to the SQL chunk handler.

= 0.0.21 - 2026-04-28 =
* Extend FunnelKit preserve list to include `bwf_actions` (scheduled-job queue), `bwf_action_claim` and `bwfan_automation_contact_claim` (locking), `bwfan_message` (per-send delivery log).

= 0.0.20 - 2026-04-28 =
* Fix preserve_data losing FunnelKit + Gravity Forms view counts. Added `wfco_report_views` and `gf_form_view` to the preserve list. Fixed wrong table-name typos: `bwf_contact_fields_values -> bwf_contact_fields`, `bwf_ab_variants_stats -> bwf_ab_experiments`. Removed vestigial `wfocu_stats`.

= 0.0.19 - 2026-04-28 =
* Major import speed overhaul:
  * mysqli `multi_query` batching for the SQL phase (50 stmts / 4 MB per batch), 20-40% reduction in SQL phase wall-clock on large dumps.
  * Browser upload chunks bumped 2 MB -> 8 MB with 3-way parallel worker pool, per-chunk retry with exponential backoff, live MB/s + ETA log.
  * Random-position chunk writes (fseek + flock) so chunks can arrive in any order.
  * Resumable upload via localStorage - close tab and re-pick the same file, upload resumes.
  * PHP-limits preflight that auto-caps chunk size to host's post_max_size / upload_max_filesize.
  * Source-mode UI defaults to Remote URL with copy explaining the bandwidth advantage.
  * Background WP-Cron import (checkbox-gated) so the browser tab can close after upload finishes.

= 0.0.18 - 2026-04-28 =
* Add Manage Exports panel listing every `.wpsm.zip` in `wp-content/uploads/wpsm_exports/` with size + mtime, per-row Download/Delete buttons, total-size summary, Delete-all button. Refreshes after a successful export.

= 0.0.17 - 2026-04-26 =
* Fix: inner pages 404 on spaced-path installs after any third-party `flush_rewrite_rules()` call. Registered a `mod_rewrite_rules` filter that quotes-and-decodes spaced paths before .htaccess is written.

= 0.0.16 - 2026-04-26 =
* Default tab swap: Export tab is now the default landing view. Import is the destructive half of the workflow; making Export the path of least resistance avoids near-misses on production.

= 0.0.1 - 2026-04 =
* Initial release.

== Upgrade Notice ==

= 0.0.27 =
Housekeeping: Tested up to WordPress 6.9. No functional changes; safe to upgrade.

= 0.0.26 =
**Recommended for subdir-install workflows.** New integrity warning catches root-relative `/wp-content/` paths in custom JS/PHP code blocks that survive URL replace and break on subdir clones. Detection only; no behavior change for root-to-root or subdir-to-subdir clones.

= 0.0.25 =
wp.org submission readiness pass. Cosmetic + housekeeping; safe to upgrade.

= 0.0.24 =
Cosmetic - adds the Buy Me a Coffee footer.

= 0.0.23 =
**Recommended.** Closes a URL-replace gap that left subdomain references (e.g. `courses.OLDHOST`) on the destination after migration. If you've migrated to a site that uses subdomains (course portals, separate blog domains, app subdomains), this is the version you want.

= 0.0.22 =
**Critical hotfix.** Fixes a JSON-response corruption that could halt imports mid-SQL on hosts with `display_errors=On` (XAMPP default). Strongly recommended over 0.0.19-0.0.21.

= 0.0.19 =
Major import speed overhaul. ~5x faster on large file uploads via parallel chunked upload + Remote URL path. Optional background WP-Cron import lets the browser close mid-import.
