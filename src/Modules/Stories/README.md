# Stories module (`stories`)

24-hour Instagram-style Stories / Reels for Motored Neumáticos with automatic complete deletion (DB row + media and poster files), lazy video playback, background FFmpeg optimization, dual storefront placement, and moderated uploads for logged-in customers.

## Contexts
- Loaded in: frontend, admin, ajax (`wc-ajax` + Action Scheduler), cron, CLI (`! $context->is_rest()`).
- Zero queries and zero assets on public pages when disabled, on checkout, or when there are no active stories and customer uploads are disabled.

## Storage & expiration
- Table: `{$wpdb->prefix}motored_stories` (created/updated by `StoriesMigration` via `Plugin::migrations()`, including `is_pinned`, `sort_order`, `never_expires`).
- Internal CPT: `motored_story` (`StoryPostType`, non-public, excluded from sitemaps and blocked to non-editors) — lets visual page builders edit each story natively without creating reusable UX Blocks.
- Option: `motored_stories` (`autoload = false`).
- Media directory: `wp-content/uploads/motored-stories/YYYY/MM/` (isolated from Media Library and ERP images, protected by `index.php` and `.htaccess`).
- Expiration & permanent stories: timed stories (`never_expires = 0`) expire after the configured TTL (default 24h) and `Purger::run()` runs every 15 minutes via Action Scheduler (`motored_stories_purge_expired`), permanently deleting DB rows, media/poster files on disk, owned `motored_story` posts (including revisions & postmeta), and any orphaned canvas posts. Stories with `never_expires = 1` stay active indefinitely until deleted manually.
- Pinning & ordering: pinned stories (`is_pinned = 1`) appear first with a pin badge on both the bubble strip (`.motored-stories-strip__pin`) and viewer header (`.motored-stories-viewer__pin`). Admins can reorder stories via drag-and-drop or arrow buttons (`sort_order`).

## Media optimization
- Photos (JPG/PNG/WebP): resized to max 1080px, EXIF stripped, converted to lossy WebP (including lossless WebP inputs) via `Support\ImageProcessor::process_upload()`, plus a 9:16 portrait 450×800 WebP card thumbnail (`crop => true`, `crop_width => 450`, `crop_height => 800`, quality 88).
- Videos (MP4/WebM/MOV): validated by MIME and size on upload; poster frame captured client-side via `<canvas>` (450×800 9:16 cover crop) or by FFmpeg; background Action Scheduler job (`motored_stories_optimize_video`) transcodes to 720p H.264 Main L4.0 CRF 28 (`-preset faster -maxrate 1800k -bufsize 3600k -g 60 -threads 2 +faststart`) when `ffmpeg` is available on the server. Note: `ImageOptimizer` covers Media Library image attachments only; direct story video uploads are compressed by `Stories\MediaProcessor` (videos picked from the Media Library are reused as-is).
- Cover regeneration: admins can click **Regenerate HD covers** in **Stories / Reels** (`admin_post_motored_stories_admin_poster`) to rebuild crisp 450×800 WebP posters for existing stories, or upload a custom 9:16 portrait cover from the Edit Story form.
- Storefront playback: cards load lightweight 450×800 WebP thumbnails with `?v=<filemtime>` cache busting (first 6 eager above the fold, rest lazy); `<video>` elements are created lazily only when a shopper taps a story and destroyed on close; progress bars animate on GPU via `transform: scaleX()`.
- Card labels: hidden by default (`[motored_stories labels="no"]`, `.motored-stories-strip--no-labels`) for clean vertical cards; configurable to `labels="yes"` in the shortcode or UX Builder.

## Storefront & Admin
- WP sidebar menu: **Stories / Reels** (`page=motored-stories`) — publish stories, moderate customer submissions (`Approve (24h)`, `Reject`, `Delete`), inspect disk usage and FFmpeg status, or trigger manual cleanup.
- Technical settings: **WooCommerce > Settings > Motored > Stories / Reels**.
- Storefront entry points:
  1. Draggable floating button (`.motored-stories-fab`), position persisted in `localStorage`.
  2. Horizontal vertical-card carousel (`.motored-stories-strip`, compact Facebook-sized 9:16 portrait rounded cards with `28×52px` overflow prev/next arrows), mounted by the theme via `do_action( 'motored_stories_bar' )` or anywhere via `[motored_stories]`.
- Customer uploads: frontend upload triggers (`+ Tu historia`, viewer `+` button, `#motored-stories-upload` dialog) are temporarily removed while backend moderation (`wc-ajax=motored_story_upload`, `CustomerUpload`, `PendingNotifier`, admin queue) remains ready for a future flow. Submissions always start as `pending` and their 24h clock starts only upon admin approval.
- Moderation flow: an edit (admin form or page builder save) never moves a `pending`/`rejected` story out of the queue (`StoryRepository::target_status()`); only Approve / Save & Publish does. New customer stories schedule one unique Action Scheduler job (`motored_stories_notify_pending`, `PendingNotifier`) that e-mails the store a minute later (setting "E-mail on new customer stories", optional address); nothing is mailed inside the customer request. Pending/rejected stories are purged after 7 days.
- Upload limits: the storefront refuses files above `min(setting, wp_max_upload_size())`; a body dropped by PHP for exceeding `post_max_size` answers "too large" (413), not "session expired". The upload shows real progress (XHR).
- Views: the viewer counts each story once per browser and sends the new IDs in one `navigator.sendBeacon()` to `wc-ajax=motored_story_views` (`ViewTracker`, no nonce on purpose so it works with the page cache; published rows only, max 50 IDs, one UPDATE, 20 beacons/min per IP with Redis). Counts show in the admin list (Stories / Reels > "Views" column per story, and "Views of active stories" in the status box).
- Umami: with the Analytics module on (Custom events + Modules), `stories.js` dispatches `motored-analytics` events `story_open`, `story_view`, `story_close`, `story_cta_click` and `story_upload` (allowlisted in `Analytics\Events`; IDs, types and counts only). Without Analytics the events are ignored.
- Viewer UX: hold a tap zone to pause (release resumes without skipping), a video that does not start within 12 s skips to the next story, `prefers-reduced-motion` disables the animations.
- FFmpeg runs through `proc_open` with an argv array; success is the exit code read from `proc_get_status()` (before PHP 8.3 `proc_close()` returns -1 after it, which made FFmpeg look missing). Transcodes may run 300 s (`TRANSCODE_TIMEOUT`, `wc_set_time_limit`).
