---
name: motored-module-backup
description: Rules for the Backup module (full and "my content" site backups as .tar.gz with database.sql, built in resumable Action Scheduler batches, protected local folder, authenticated download, Destination interface for a future remote/scheduled backup). Use when touching src/Modules/Backup.
---

# Module Backup
Read `src/Modules/Backup/README.md` first (flows, archive layout, restore guide, data model).

- Loads only in admin, cron and WP-CLI (`should_load()`); `register()` reads no option. Never add storefront,
  wc-ajax or REST hooks.
- Admin section `backup` and every handler require `manage_options` (archives hold the whole database and
  `wp-config.php`). Download only through `admin_post_motored_backup_download` (per-file nonce + name regex
  `LocalDestination::valid_name()`); never print a public URL of an archive.
- One job at a time in `motored_backup_job` (autoload=false). Work only inside `run_batch()` under the Cache lock and
  `Config::time_budget()`. Every work file is appended and its committed size saved with the job (`sql_size`,
  `arch_size`, `scan.json` `list_size`): keep that invariant when adding a phase, or a crashed batch will duplicate data.
- `TarWriter`: one gzip member per open/close; never rewrite earlier bytes. PAX header for names > ustar or non-ASCII
  and for files >= 8 GB.
- `SqlDumper`: escape with `SqlDumper::escape()` (not `$wpdb->_real_escape`, which rewrites `%`); hex for binary;
  identifiers via `%i`; paging by single integer primary key, otherwise OFFSET.
- New exclusions go to `Scope::CONTENT_SKIPS` / `SKIP_NAMES`; the backup folder itself must always be excluded.
- Remote destinations (Drive) implement `Destination` and upload from their own Action Scheduler action triggered by
  `motored_backup_completed`; schedules call `BackupRunner::start( $type, 'schedule' )`.
- Logs: codes and counts only, no paths/URLs/data. Admin UI only through `Admin\Ui` classes.
- Strings: English source + es_AR voseo in `.pot/.po/.mo` (RESTORE.txt is translated too).
- Tests: `tests/Unit/Modules/Backup/`. After changes: `composer check`, `motored-review`, update VERIFY #143,
  STAGING-CHECKLIST "Backups" and PROJECT.md.
