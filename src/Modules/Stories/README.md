# Stories module (`stories`)

24-hour Instagram-style Stories / Reels for Motored Neumáticos with automatic complete deletion (DB row + media and poster files), lazy video playback, background FFmpeg optimization, dual storefront placement, and moderated uploads for logged-in customers.

## Contexts
- Loaded in: frontend, admin, ajax (`wc-ajax` + Action Scheduler), cron, CLI (`! $context->is_rest()`).
- Zero queries and zero assets on public pages when disabled, on checkout, or when there are no active stories and customer uploads are disabled.

## Storage & 24-hour expiration
- Table: `{$wpdb->prefix}motored_stories` (created by `StoriesMigration` via `Plugin::migrations()`).
- Option: `motored_stories` (`autoload = false`).
- Media directory: `wp-content/uploads/motored-stories/YYYY/MM/` (isolated from Media Library and ERP images, protected by `index.php` and `.htaccess`).
- Expiration: `Purger::run()` runs every 15 minutes via Action Scheduler (`motored_stories_purge_expired`), permanently deleting expired published stories (`expires_at <= UTC_TIMESTAMP()`) and stale pending/rejected stories (>7 days) along with their media and poster files on disk.

## Media optimization
- Photos (JPG/PNG/WebP): resized to max 1080px, EXIF stripped, converted to WebP via `Support\ImageProcessor::process_upload()`, plus a 240px ring thumbnail.
- Videos (MP4/WebM/MOV): validated by MIME and size on upload; poster frame captured client-side via `<canvas>` (or by FFmpeg); background Action Scheduler job (`motored_stories_optimize_video`) transcodes to 720p H.264 CRF 28 `+faststart` when `ffmpeg` is available on the server.
- Storefront playback: rings load only lightweight poster thumbnails; `<video>` elements are created lazily only when a shopper taps a story and destroyed on close.

## Storefront & Admin
- WP sidebar menu: **Stories / Reels** (`page=motored-stories`) — publish stories, moderate customer submissions (`Approve (24h)`, `Reject`, `Delete`), inspect disk usage and FFmpeg status, or trigger manual cleanup.
- Technical settings: **WooCommerce > Settings > Motored > Stories / Reels**.
- Storefront entry points:
  1. Draggable floating button (`.motored-stories-fab`), position persisted in `localStorage`.
  2. Mobile Instagram horizontal bar (`.motored-stories-strip`), mounted by the theme via `do_action( 'motored_stories_bar' )` above the main header and below the top bar, or anywhere via `[motored_stories]`.
- Customer uploads: logged-in customers tap `+ Tu historia` to submit via `wc-ajax=motored_story_upload`. Submissions always start as `pending` and their 24h clock starts only upon admin approval.
