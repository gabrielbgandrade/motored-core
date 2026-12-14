---
name: motored-module-stories
description: Rules for the Stories module (24-hour Instagram-style stories/reels, automatic file deletion, background FFmpeg optimization, draggable floating button, mobile header bar, and moderated customer uploads). Use when touching src/Modules/Stories or assets stories.js / stories.css.
---

# Stories module (`stories`)

Read `src/Modules/Stories/README.md` and `docs/THEME-CONTRACT.md` (section 2, "Stories / Reels") before editing.

## Invariants
- Never store story media in the WordPress Media Library; keep them in `wp-content/uploads/motored-stories/` so `Purger` and `StoryRepository::delete()` delete files completely on expiration or deletion.
- Never run FFmpeg synchronously in a customer or admin HTTP request; always dispatch `MediaProcessor::OPTIMIZE_HOOK` via Action Scheduler.
- Customer uploads (`wc_ajax_motored_story_upload`) must always require `is_user_logged_in()`, a valid nonce, daily rate-limit check, and save with `status = 'pending'`. The 24h TTL starts only when an admin approves the story.
- Never load `<video>` elements in the initial storefront DOM or on checkout pages.
- Admin UI (`StoriesAdmin.php`) must use only `Admin\Ui` helpers and `assets/admin/motored-admin.css` classes (`SharedAdminUiTest`).
- Storefront CSS (`assets/css/stories.css`) must read visual values only through `--motored-*` tokens with no `!important` (`ThemeContractTest`).
- Edits never move a `pending`/`rejected` story out of moderation: route status changes through `StoryRepository::target_status()` (page builders send `draft` for anything unpublished).
- Cut stored text with `StoryRepository::clip()` (UTF-8 safe) and links with `StoryRepository::link()`, never `substr()`.
- External processes: judge success with `MediaProcessor::exit_ok()` on the code from `proc_get_status()`, not `proc_close()` (returns -1 before PHP 8.3).
- Views go through `ViewTracker` (one beacon per viewer session, no nonce by design); store e-mails through `PendingNotifier` (Action Scheduler, never in the customer request).
