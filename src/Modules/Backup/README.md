# Module: Backup

## Purpose
Light, self-contained site backups without third-party plugins. Two types, both started by a button in
WooCommerce > Settings > Motored > Backups and built in Action Scheduler batches:

- **Full** (`full`): the whole WordPress folder under `wordpress/` + `database.sql`. Restores the site anywhere
  (XAMPP, another host).
- **My content** (`mine`): only `wp-content/` (plugins, themes, uploads, mu-plugins, languages) + `database.sql`,
  for a host that already installs a clean WordPress (EasyPanel's WordPress template).

Archives are `.tar.gz` (plain `.tar` when zlib is missing), stored in a protected folder on this server and
downloaded through an authenticated handler. Manual today; designed to run on a schedule and to push to a remote
destination (e.g. Google Drive) later without changing the job.

## Public contracts
- `BackupRunner::start( 'full'|'mine', 'manual'|'schedule' )`, `resume()`, `cancel()`, `status()`: one job at a
  time. A future schedule only has to call `start( $type, 'schedule' )` from its own Action Scheduler action.
- `Destination` interface (`id()`, `store()`, `all()`, `delete()`); `LocalDestination` is the only one today.
- Action `motored_backup_completed( string $name, string $type )`: fires when an archive is stored locally
  (`LocalDestination::path( $name )` gives its path). A remote destination listens here and uploads from its own
  Action Scheduler action (chunked, resumable), never inside a customer request.
- Constant `MOTORED_BACKUP_DIR` (optional, `wp-config.php`): absolute folder for the archives, ideally outside the
  public web folder.

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|---|---|---|---|
| `motored_backup_batch` (Action Scheduler action, arg `run_id`) | admin (async runner), cron, cli | One batch of the job; queues the next | partial -> VERIFY #143 |
| `woocommerce_admin_field_motored_backup_tools` | admin | Status, buttons and archive list inside the section | own |
| `admin_post_motored_backup_{full,mine,resume,cancel,delete}` | admin | Form handlers (`manage_options` + nonce `motored_backup_tools`) | own |
| `admin_post_motored_backup_download` | admin | Streams one archive (`manage_options` + per-file nonce) | own |
| `motored_status_rows` (filter) | admin | "Backups" row in Motored > Status | own |

## Data model
- Option `motored_backup` (`autoload=false`): settings.
- Option `motored_backup_job` (`autoload=false`): job state (`status`, `run_id`, `type`, `trigger`, `phase`
  scan|dump|archive|finalize|done, `gzip`, `work`, totals, table cursor, committed sizes `sql_size` / `arch_size`,
  file list position `list_pos`, current file `cur`, `archive`, `error`).
- Option `motored_backup_dir` (`autoload=false`): 16-hex token of the default folder
  `wp-content/motored-backups-<token>/` (`.htaccess`, `web.config`, `index.php` deny files).
- Work folder `<backup folder>/work-<run_id>/`: `scan.json` (pending folders + committed list size), `files.txt`
  ("archive name<TAB>absolute path" per line), `database.sql`, `motored-backup.json`, `RESTORE.txt`,
  `archive.part`. Removed when the job ends; stale ones are swept by the next start.
- Archive name `{host}-{full|mine}-{Ymd}-{His}-{8 hex}.tar.gz`; layout: `database.sql`, `motored-backup.json`
  (home, siteurl, table prefix, versions), `RESTORE.txt` (translated steps), `wordpress/…` or `wp-content/…`.
- Cache (`Support\Cache`): lock `backup:run_<id>` (300 s) and one-time admin notices (`backup_admin`, 120 s).
- No tables, no post meta. Uninstall with "Delete data" also deletes the default backup folder.

## Configuration keys
Section `backup` (priority 90, capability `manage_options`):
- `keep` (`3`, 1-20): archives kept per type; older ones are deleted after a new one finishes.
- `excludes` (empty): extra paths to skip, one per line, relative to the WordPress folder.

Always skipped: the backup folder, `node_modules`, `.git`, `.svn`, `.hg`, `.DS_Store`, `Thumbs.db` at any depth, and
under wp-content `cache`, `upgrade`, `upgrade-temp-backup`, other backup tools (`updraft`, `ai1wm-backups`,
`backups-dup-*`, `wpvividbackups`), `wflogs`, `et-cache`, `litespeed`, `database` (SQLite data, dumped as SQL),
`debug.log`, `uploads/wc-logs`, `uploads/cache`, and the server drop-ins `object-cache.php`, `advanced-cache.php`,
`db.php` (their plugins recreate them on the new server).

## Main flows
1. **Start** (`admin_post_motored_backup_full|mine`): refuses a second active job, creates the protected folder and
   `work-<run_id>/`, writes `scan.json`, stores the job, queues `motored_backup_batch` (without Action Scheduler it
   runs one batch and the admin clicks Resume).
2. **Batch** (`run_batch`): takes the Cache lock, works until `Config::time_budget()` (half of
   `max_execution_time`, 5-20 s), saves the job, queues the next batch 1 s later. Phases:
   - `scan`: depth-first walk, appends to `files.txt`; resumes inside a huge folder by entry index. At the end
     checks free disk space (files + 64 MB) and lists the tables with the site prefix (`SHOW TABLES LIKE`).
   - `dump`: per table `DROP TABLE IF EXISTS` + `SHOW CREATE TABLE`, then multi-row `INSERT`s of up to 200 rows (shrunk to a quarter when a slice passes 4 MB, flushed at
     512 KB). A single integer primary key pages by key (`WHERE pk > last`), other tables by `OFFSET`. Values:
     NULL, bare numbers, `0x…` hex for blob/binary/bit, everything else escaped like `mysql_real_escape_string`
     (not `$wpdb->_real_escape`, which rewrites `%`). Header sets `utf8mb4`, `FOREIGN_KEY_CHECKS=0`,
     `SQL_MODE='NO_AUTO_VALUE_ON_ZERO'` (so `0000-00-00` defaults import on MySQL 8). Then the manifest and
     restore notes are written and added to the list.
   - `archive`: streams every listed file into `archive.part` in 1 MB chunks (a big file continues in the next
     batch). Each batch appends one gzip member (multi-member gzip, RFC 1952). A file that shrank is padded, one
     that grew is cut at its header size, so the tar stays valid.
   - `finalize`: end-of-archive blocks, move to the folder under its final name, delete the work folder, prune to
     `keep`, log, fire `motored_backup_completed`.
3. **Crash safety**: every work file is appended and its committed size saved with the job (`scan.json` is
   replaced atomically). A batch killed halfway is redone after truncating to the committed size, so nothing is
   doubled (the file list is cut back to the scanned size before the extras are appended again). A batch takes the
   lock before it reads the job, checks for a cancel before every step (so a cancelled job never stores or prunes),
   and never recreates a removed work folder. A job without progress for 10 minutes shows Resume / Cancel; the lock expires after 5 minutes.
4. **Cancel**: unschedules, marks `cancelled`, removes the work folder (or the running batch does when it notices).
5. **Download**: `admin-post.php?action=motored_backup_download&file=…&_wpnonce=…` streams in 1 MB chunks with
   `Content-Disposition: attachment`, after checking `manage_options`, the per-file nonce and the name pattern.

## Restore guide
The same steps are inside every archive (`RESTORE.txt`, in the site language).

**Full backup on XAMPP (Windows)**
1. Extract the archive (Windows Explorer, 7-Zip, or `tar -xzf archivo.tar.gz`). Copy the contents of `wordpress/`
   to `C:\xampp\htdocs\motored\`.
2. phpMyAdmin > New database (`utf8mb4_unicode_ci`) > Import `database.sql`. XAMPP's phpMyAdmin accepts up to
   40 MB by default; for bigger dumps use `C:\xampp\mysql\bin\mysql -u root DATABASE < database.sql`.
3. Edit `wp-config.php`: `DB_NAME`, `DB_USER` (`root`), `DB_PASSWORD` (empty), `DB_HOST` (`localhost`). Keep
   `$table_prefix` as in `motored-backup.json`.
4. Change the URL keeping serialized data valid. With WP-CLI:
   `wp search-replace "https://motored.com.ar" "http://localhost/motored" --all-tables --precise`. Without WP-CLI,
   first `UPDATE wp_options SET option_value='http://localhost/motored' WHERE option_name IN ('home','siteurl');`
   and then run a serialization-aware search-replace for the rest (never a plain SQL `REPLACE()` on the whole dump).
5. Log in, save Settings > Permalinks once (rewrites `.htaccess`). Redis object cache stays off (its drop-in is
   not in the archive).

**"My content" on a fresh host (EasyPanel WordPress template)**
1. Create the WordPress service from the template and let it finish its first install. Note its database
   credentials and its table prefix (`WORDPRESS_TABLE_PREFIX`, `wp_` by default); it must match
   `table_prefix` of `motored-backup.json` (change the service variable, or `$table_prefix` in `wp-config.php`).
2. Replace the service's `wp-content` with the archive's `wp-content/` (EasyPanel file manager / SFTP on the volume,
   or `docker cp wp-content/. <container>:/var/www/html/wp-content/`), then fix ownership
   (`chown -R www-data:www-data /var/www/html/wp-content`).
3. Import `database.sql` into the service database (phpMyAdmin/Adminer service, or
   `docker exec -i <db-container> mysql -u USER -p DATABASE < database.sql`). It drops and recreates every table
   with the prefix, replacing the template's empty install.
4. If the domain changes, run the search-replace of step 4 above (WP-CLI from a shell in the WordPress container
   or a WP-CLI container on the same volume).
5. Log in with the old site's users, save Permalinks, re-enable Redis Object Cache, and check WooCommerce > Status.

## Performance and security notes
- Loads only in admin (incl. admin-ajax for Action Scheduler's async runner), cron and WP-CLI: 0 hooks, 0 queries,
  0 assets on storefront and wc-ajax/REST requests. `register()` reads no option.
- Work happens in background batches with a time budget; memory stays bounded (1 MB file chunks, row slices that
  shrink on heavy tables). The first slice of a table can still hold 200 big rows, so keep `memory_limit` >= 256 MB.
- Section, handlers and download require `manage_options` (administrators): an archive holds every user hash,
  order and `wp-config.php`, more than a shop manager (`manage_woocommerce`) may read.
- Folder protection: random 64-bit name + deny files (Apache/IIS) + random 32-bit token per archive. nginx and the
  PHP built-in server (WordPress Studio) ignore `.htaccess`, so there the random names are the only barrier: define
  `MOTORED_BACKUP_DIR` outside the web root on production.
- Logs carry codes and counts only (type, files, tables, size, error code); no paths, URLs or data.
- The database copy is not a point-in-time snapshot (tables are read one after another across batches): run it
  when the store is quiet.

## How to test
- Unit: `tests/Unit/Modules/Backup/` (context loading, admin-only section, config parsing, tar format incl. PAX and
  multi-member gzip resume, SQL escaping and paging, scanner truncation, end-to-end runner over a temp wp-content
  with retention, cancel and failure cleanup, archive-name validation).
- Manual: `docs/STAGING-CHECKLIST.md` > Backups.

## Known limitations
- No restore button (restore is a manual, documented operation) and no schedule or remote destination yet.
- Not point-in-time; very busy tables may change between batches.
- Views, triggers, stored procedures and tables without the site prefix are not dumped; tables with generated
  columns would need a column list (WordPress and WooCommerce have none).
- Tables without a single integer primary key page by `OFFSET`: rows written meanwhile can be duplicated or missed
  (run it when the store is quiet).
- Files whose name contains a tab or newline, unreadable files and symlinked folders are skipped (counted).
- Empty folders are not stored (WordPress recreates the ones it needs).

## Changelog
- 0.1.0 — 2026-12-04 — first version: full and "my content" backups, protected local folder, authenticated
  download, retention.
- 0.1.1 — 2026-12-04 — review fixes: cancel checked before every step, lock before reading the job, extras listed
  once after a redo, adaptive row slices, no recreated work folder, strict name regex, retention by name timestamp.
