# SPEC: Performant Media Replace

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-media-replace` (free on WordPress.org: yes, the plugin URL redirected to search, checked 2026-12-25) |
| Status | draft |
| Category | site-health-performance |
| Last updated | 2026-12-30 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-media-replace.md` (figures of 2026-12-25) |
| Prefix | `perfreplace_` (options, hooks, meta; meta keys `_perfreplace_*`); REST `performant-media-replace/v1`; namespace `Performant\MediaReplace`; folder `uploads/performant-media-replace/` |

## 1. One-liner

Replace a file in the Media Library and keep its address. Thumbnails are rebuilt, caches are cleared, and the old file can be restored.

(135 characters.)

## 2. The problem and who has it

A product photo, a spec sheet or a price list changes, and the file is used on many pages, in a product gallery or in a link customers already hold. Uploading a new file gives it a new address, so the owner must find and edit every place that used the old one, or leave the old one showing. The tools that swap the file in place are trusted with the original, so a failed swap that loses it is the worst outcome.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site or store owner | Swap a photo or a PDF everywhere it is used, without editing pages | Every page shows the new file at the same address; nothing breaks; the old file comes back if they change their mind |
| Shop manager | Update product images after a design change | Product gallery and thumbnails show the new image at every size |
| Agency or developer | Fix a client's file without touching content or the database by hand | Nothing in page content is rewritten; an action tells their other plugins what changed |

## 3. Evidence: the pains we fix

Titles from the 1★ and 2★ review lists of the closest competitor, read 2026-12-25 (examples, not counts of themes: 40 of its 304 ratings are 1–2★).

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | The original is lost: "Causing data loss!!!" | [reviews, 1★](https://wordpress.org/support/plugin/enable-media-replace/reviews/?filter=1), [2★](https://wordpress.org/support/plugin/enable-media-replace/reviews/?filter=2) | The original is moved aside inside a journalled swap, never removed or overwritten (§9 steps 3 to 5); an interrupted replace is rolled back; the previous file stays restorable (F3, F4, F5; Must never 1, 2) |
| P2 | Weight nobody asked for: "Uninstalling this plugin due to new AI features", "Lightweight idea got turned into bloat", "Stop Adding Process Time" | same lists | No AI, no outside service, nothing on the front end; one job (§6, §10, §13) |
| P3 | Notices in the dashboard: "PUTS SPAM IN YOUR DASHBOARD – BEWARE" | same lists | No notice, banner or widget outside our own screen (Must never 7); the one exception is the requirements notice on the Plugins screen, shown only while the site is below the minimum versions |
| P4 | It breaks with themes and builders: "Has major Bricks Builder integration issue", "Warning: Do not use this plugin with Themeco's X or X Pro", "Crashes Website" | same lists | The address does not change, so no page content is read or rewritten; builders keep working with the same URL (Must never 4) |
| P5 | The new file does not show: browsers, page caches and CDNs keep the old one at the same address; thumbnails stay old | Reasoning from how caching works, not a quoted review (research, "What it takes") | Sizes rebuilt; known page caches cleared through their documented functions; the result screen says plainly that a CDN needs its own purge (F3, F6) |
| P6 | A large file times out midway | Reasoning, not a quoted review (research, "What could go wrong") | The swap is journalled; an interrupted one is rolled back on the next request (F5) |

## 4. Competitors and our angle

Read on 2026-12-25 from the WordPress.org plugin API; no plugin was installed.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Enable Media Replace](https://wordpress.org/plugins/enable-media-replace/) | 600,000+ | 2026-12-10 | 88/100 (304) | The core replace is free: same name, or a new name with links updated | 40 of 304 ratings (13%) are 1–2★; its page also lists AI background removal and upscaling, which send the image to an outside service; reviews name data loss, crashes, builder conflicts and dashboard notices |
| [Media File Renamer](https://wordpress.org/plugins/media-file-renamer/) | 40,000+ | 2026-12-12 | 92/100 (449) | Renames files and updates references | A related job (renaming), not replacing |
| [Media Library Assistant](https://wordpress.org/plugins/media-library-assistant/) | 70,000+ | 2026-12-17 | 96/100 (202) | A large media manager | Replace is one feature among many |
| [Media Library Organizer](https://wordpress.org/plugins/media-library-organizer/) | 20,000+ | 2026-12-15 | 94/100 (150) | Organises the library | Not a replace tool first |

**Our angle in one sentence:** the replace and nothing else, with the original always recoverable, no outside service and no notices while the site can run it.

**Parity with the closest competitor's free version** (Enable Media Replace 5.0.1, read on 2026-12-27 from its WordPress.org package, installed in the dev stack and not activated; §15 item 1). Its paid tier was not read, so no row says what is paid. Rows marked **decide** are for the planner to file.

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Replace a file and keep its name and address | v0.1, same file type only | F1 to F3 |
| Replace with a new file name and update links to it in content | not doing in v0.1: rewriting content is what breaks with builders (P4) | §7 |
| Thumbnails regenerated after a replace | v0.1 | F3 |
| AI background removal and upscaling (outside service) | not doing: no AI and no outside service | §6 |
| Replace shows the server's maximum upload size and refuses a larger file | **v0.1** | F2 |
| Preview of the new file next to the current one before the replace | **v0.1** | F2 |
| "Replace" links in the media list row, the grid modal and the edit screen | **v0.1** | F1 |
| Offloaded media, or one without a local copy: refused with the reason | **v0.1** | F2 (Must never 6) |
| A different file type is accepted with a warning that it "can lead to unexpected issues" | **not doing**: the address carries the extension | §6 (Must never 3), §7 |
| Choose the date of the replace: now, keep the original, or a custom date | **not doing**: one date rule and no choice on the screen (design-guidance 13). The post date stays the upload date, which names the `YYYY/MM` folder the address depends on | §7 |
| The modified date of the attachment (not offered as a choice) | **v0.3**, banked: a successful replace or restore sets `post_modified` and `post_modified_gmt` to the time of the swap, so the Media Library, sitemaps and caches see the change (§9 step 7); the post date is not changed | §9 |
| Upsell box on the replace screen offering to install and activate other ShortPixel plugins | **not doing**: promotes and installs other plugins from our screen; no ads in the admin | §6 (Must never 7, 8), design-guidance 6 |
| Remote notices from the ShortPixel API, shown as admin notices on the media screens | **not doing**: an outside call and notices outside our screen | §6 (Must never 7, 8), §13 |
| "Replaced thumbnails" box and "replaced on" date on the attachment edit screen | **not doing**: shows things outside our screen | §6 (Must never 7) |
| Bulk Enhance page, and the Media Library filter for it: AI actions on many images | **not doing**: no AI and no outside service | §6 |
| ShortPixel account and AI credits page | **not doing**: no AI and no outside service | §6 |
| More than one previous version (not in the free version's read list; the free plugin keeps one) | **Pro candidate**, not free: history and storage at scale; nothing built in v0.1 or v0.3 | §7 |
| Bulk replace from a zip (not in the free version's read list) | **Pro candidate**, not free: scale work; nothing built in v0.1 or v0.3 | §7 |
| Replace from a URL (not in the free version's read list) | **not doing**: the site would fetch an outside address | §7, §13 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Media Replace |
| Tags (up to 5) | replace media, replace image, media library, update file, thumbnails |
| Other phrases for the readme | replace image wordpress same url; replace pdf in media library; enable media replace alternative; update product image woocommerce |

How these were chosen: from the research's name section ("replace image", "replace media") and the competitors' names. Search volumes were not measured (factory `research/METHOD.md`, known limits).

## 6. Must never

On top of STANDARDS §1. The category's norm is a replace that also offers a new name with links updated; ours does less on purpose (§7), and nothing here limits the replace itself.

1. **Remove or overwrite the original before the new file is stored and its metadata generated.** The original moves to the previous-file folder only inside the journalled swap (F3, F5).
2. **Delete a previous file without a confirmation that names it.** Only "Discard previous file" (F4) and uninstall (§14) delete one; a later replace moves the older previous file into the discard confirmation first (F3).
3. **Accept a different file type, or an SVG.** The new file's MIME type, as found by `wp_check_filetype_and_ext`, must equal the attachment's; SVG is refused even when the site allows it (F2).
4. **Change the file's address, rename it, or edit any post content, meta or option outside the attachment's own** (F3).
5. **Touch files we did not make:** other plugins' WebP or AVIF copies, offloaded copies, or anything outside the attachment's folder and ours. They are listed, not changed (F2, F6; STANDARDS N9).
6. **Replace a file whose local copy is missing** (offloaded media): refused with the cause (F2).
7. **Show anything outside our own screen and the three links to it:** no notice, banner, dashboard widget or admin-bar item. The one exception is the requirements notice on the Plugins screen, shown only when the site is below the minimum versions in the header table (WordPress and PHP), so the user learns why the plugin is inactive.
8. **Load on a normal page, or call outside the site** (§10, §13).

## 7. Scope

What v0.1 does, all of it free.

| Capability | In v0.1 |
| --- | --- |
| "Replace file" links in the Media list view, the attachment details (grid modal) and the attachment edit screen | yes (F1) |
| Upload the new file; checks for type, SVG, permission, local copy, upload size | yes (F2) |
| Preview old and new side by side: dimensions, file size, aspect ratio warning, other plugins' copies found | yes (F2) |
| The swap: same address, sizes and the `-scaled` copy rebuilt, journalled and rolled back on failure | yes (F3, F5) |
| Keep the previous file; restore it (one level); discard it with a confirmation | yes (F4) |
| Clear core caches for the attachment and known page caches; an action for other plugins | yes (F6) |
| Copy diagnostics | yes (F7) |

**Not doing (v1), and why:**
- **A new file name with links updated in content:** rewriting content is where the others break on builders (P4).
- **A different file type** (JPEG to PNG, PDF to DOCX): the address carries the extension, so it would change.
- **A choice of the replace date** (now, keep the original, or custom): one rule is enough; the post date stays the upload date (§4).
- **SVG:** an SVG can carry scripts; until sanitising is settled, never.
- **Replace from a URL: not doing.** It makes the site fetch an outside address (STANDARDS N4; Must never 8, §13 "External requests: none").
- **More than one previous version: Pro candidate, not free v0.2.** It is history and storage at scale (design-guidance 3), and the one-level restore in F4 already answers P1. Building it would need a `Versions\Store` keyed list in place of the single `_perfreplace_previous` record, and a migration of that meta (a data migration, so the keep list). Nothing is built in v0.1 or v0.3; it waits for first-user feedback.
- **Bulk replace from a zip: Pro candidate, not free v0.2.** It is scale work (design-guidance 3, 5); the single-file replace ships first. Nothing is built in v0.1 or v0.3.
- **Purging a CDN or changing other plugins' copies:** we fire `perfreplace_replaced` for them (§9) and say so on the result screen.
- **A settings page:** none needed (design-guidance 13).

## 8. User flows and acceptance criteria

1. **F1 Find the replace.** Media → Library (list view) row action "Replace file"; the attachment details in the grid modal; a "Replace file" button on the attachment edit screen. Each opens our replace screen for that attachment.
   - [ ] Given a user with `upload_files` and `edit_post` on the attachment, when they view the Media list, then each row shows "Replace file", and the link carries the attachment ID and a nonce.
   - [ ] Given a user without `edit_post` on the attachment (an author viewing another user's file), then no link is shown and opening the screen's URL directly shows "You can't replace this file" with HTTP 403.
   - [ ] Given the Media list of 50 rows, then the links add no query and no script or style to the list screen (§10).
2. **F2 Upload and preview.** The screen shows the current file → the owner picks a new file → it is uploaded to staging → the preview shows old and new side by side.
   - [ ] Given a JPEG attachment, when the owner uploads a JPEG, then the preview shows both images, their dimensions and file sizes, and a "Replace" button.
   - [ ] Given the new image's aspect ratio differs from the old one by more than 1%, then the preview warns "The shape is different. Pages that show a fixed-size copy will crop it." and still allows the replace.
   - [ ] Given a JPEG attachment, when the owner uploads a PNG, then it is refused with "Choose a JPEG file. A different file type would change the address." and the staged file is deleted.
   - [ ] Given any attachment, when the owner uploads an SVG (even on a site that allows SVG uploads), then it is refused with "SVG files can't be used to replace."
   - [ ] Given a file larger than the site's upload limit (`wp_max_upload_size`), then it is refused with the limit shown.
   - [ ] Given an attachment whose local file is missing (offloaded media), then the screen shows "This file is not stored on this server. Replace it where it is stored." and no upload control.
   - [ ] Given files next to the original that our metadata does not list but share its name (`photo.jpg.webp`, `photo.avif`), then the preview lists them under "Other copies we don't change".
   - [ ] Given the owner leaves after staging, then the staged file is deleted within 24 hours (F7's daily clean-up) and the attachment is unchanged.
3. **F3 Replace.** "Replace" → a confirmation → the swap → the result screen.
   - [ ] Given a staged JPEG for `2026/03/photo.jpg` with sizes `photo-300x200.jpg` and `photo-1024x683.jpg`, when the owner confirms, then `photo.jpg` holds the new image at the same URL, the sizes are regenerated from it, and the attachment's metadata matches the new dimensions.
   - [ ] Given the old image had a `-scaled` copy and the new one is also over the big-image threshold, then `photo-scaled.jpg` holds the scaled new image at the same URL.
   - [ ] Given the old image had a `-scaled` copy and the new one is under the threshold, then a copy of the new image is still written at `photo-scaled.jpg` so the old address keeps working, and it is recorded so it is deleted with the attachment.
   - [ ] Given the new aspect ratio makes a size's file name change (`photo-300x200.jpg` becomes `photo-300x225.jpg`), then the old name is also written from the new image, cropped to the old dimensions, and recorded so it is deleted with the attachment; no old size address returns 404 or the old picture.
   - [ ] Given the attachment had been edited in the core image editor (`_wp_attachment_backup_sizes` present), then the replace removes that record and moves the files it names into the previous-file folder, so core's "Restore original image" cannot bring back the pre-replace image.
   - [ ] Given a PDF attachment, when a PDF replaces it, then the file at the same URL is the new PDF and its preview images are regenerated where the server can make them.
   - [ ] Given the attachment already has a previous file, then the confirmation says "This replaces the file you can restore now. The older one (name, size) will be deleted." and the replace waits for that confirmation.
   - [ ] Given the swap succeeds, then the result screen shows "Replaced", the new file, the caches cleared (F6), and "Restore previous file".
   - [ ] Given a second replace of the same attachment starts while one is running, then it is refused with "A replace of this file is already running."
4. **F4 Restore or discard the previous file.**
   - [ ] Given an attachment with a previous file, when the owner chooses "Restore previous file" and confirms, then the previous file and its metadata are back at the same address, the sizes regenerated, and the replaced file becomes the previous file (so the restore can itself be undone).
   - [ ] Given an attachment with a previous file, when the owner chooses "Discard previous file", then the confirmation names the file and its size, and only after it is the folder deleted and the meta removed. If a file in the folder cannot be deleted, the meta stays, `bytes` counts what is left, and the screen says the file could not be deleted (status 500) so the owner can try again.
   - [ ] Given an attachment with a previous file is deleted with `wp_delete_attachment`, then its previous-file folder and the extra files recorded in F3 are deleted too.
   - [ ] Given a user without `edit_post` on the attachment, then the restore and discard routes refuse the request.
5. **F5 An interrupted replace never loses the original.**
   - [ ] Given a replace stops after the original was moved to the previous-file folder and before the new metadata was saved (simulated by a fatal error between steps), when that attachment's replace screen is opened and the replace has made no progress for 10 minutes, or when the daily event runs and it has made none for an hour, then the original and its metadata are put back, the journal is removed, and the attachment's screen says "The last replace did not finish. The original was put back."
   - [ ] Given any step of the swap fails (a file cannot be moved, metadata generation returns an error), then the swap rolls back at once, the original is unchanged at its address, and the screen shows the step and the cause.
   - [ ] Given the uploads folder is not writable, then the replace is refused before any file is moved.
6. **F6 Caches and other plugins are told.**
   - [ ] Given a replace or a restore succeeds, then `clean_attachment_cache()` and `clean_post_cache()` run for the attachment and the action `perfreplace_replaced` fires with the attachment ID, the old metadata and the new metadata.
   - [ ] Given a page cache plugin on the supported list (§9) is active and the "Clear page caches" box is ticked (the default), then that plugin's documented purge function is called once, and the result screen names it.
   - [ ] Given no supported page cache is active, then the result screen says "Browsers and any CDN may show the old file until their copy expires. Purge your CDN if you use one." and nothing else is called.
   - [ ] Given a code hook returns a `WP_Error` from the filter `perfreplace_can_replace`, then the replace is refused with that error's message, before staging.
7. **F7 Housekeeping and diagnostics.**
   - [ ] Given staged files older than 24 hours and journals older than 1 hour, when the daily event runs, then the staged files are deleted and each journal is recovered as in F5.
   - [ ] Given "Copy diagnostics" on our screen or Site Health → Info, then the block holds the plugin, WordPress and PHP versions, the image editor in use (GD or Imagick), the big-image threshold, the supported page caches found, the count of attachments with a previous file and their total size, and no file names.

## 9. Design

**Components** (one job each; the shared core is outside this list):

| # | Component | Responsibility | Depends on |
| --- | --- | --- | --- |
| 1 | `Admin\Links` | Adds the three "Replace file" links where the user may replace | WordPress |
| 2 | `Admin\ReplaceScreen` | The screen: current file, upload, preview, confirmations, result, restore and discard | 3, 5, 6, 12, 13 |
| 3 | `Replace\Validator` | Type, SVG, capability, local copy, size, the `perfreplace_can_replace` filter, writable folder | WordPress |
| 4 | `Replace\Staging` | Receives the upload into the staging folder through `wp_handle_upload`; deletes stale staged files | 3 |
| 5 | `Replace\Preview` | Compares old and new: dimensions, size, aspect ratio, other plugins' copies found | 4 |
| 6 | `Versions\Store` | The previous-file folder per attachment: save, read, size, discard | WordPress |
| 7 | `Replace\Journal` | Records each swap step in post meta; finds and recovers interrupted swaps | 6 |
| 8 | `Replace\Swapper` | The swap as one journalled transaction, with rollback | 6, 7, 9, 10 |
| 9 | `Sizes\Regenerator` | Deletes the old generated sizes and runs `wp_generate_attachment_metadata` and `wp_update_attachment_metadata` | WordPress |
| 10 | `Sizes\OldNames` | Writes old size names and the old `-scaled` name from the new image; records and deletes them with the attachment | 9 |
| 11 | `Cache\Notifier` | Core cache clean-up, supported page cache purges, the `perfreplace_replaced` action | WordPress |
| 12 | `Versions\Restorer` | Restore by swapping the previous and current files through the Swapper | 6, 8 |
| 13 | `Api` | The REST routes | 3 to 8, 11, 12 |
| 14 | `Lifecycle` | Activation checks, the daily event, attachment deletion clean-up, uninstall, diagnostics | 4, 6, 7, 10 |

**The swap, in order** (each step is written to the journal before it runs; any failure rolls back the completed steps in reverse):
1. Lock the attachment (post meta `_perfreplace_journal` with a start time; a second swap is refused while it exists).
2. Copy the old metadata, `_wp_attached_file`, MIME type and `_wp_attachment_backup_sizes` into the journal.
3. Move the old original (the `original_image` when a `-scaled` copy exists, else the attached file), the `-scaled` copy, the old generated sizes and the files named by `_wp_attachment_backup_sizes` into a new previous-file folder.
4. Move the staged file to the original's path.
5. Generate and save the new metadata (step 9's component). Keep the attachment's `_wp_attached_file` the same path as before (the `-scaled` name when it had one).
6. Write old names (component 10) where the new metadata does not reuse them.
7. Save the previous-file record; delete the older previous folder if the owner confirmed it (F3); remove the journal. In v0.3 (§4), this step also sets `post_modified` and `post_modified_gmt` on the attachment, for a replace and for a restore; `post_date` is never changed.
8. Clear caches and fire the action (component 11).

**Data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Previous file and its sizes | folder `uploads/performant-media-replace/<attachment ID>-<16 random characters>/`, with an empty `index.php` and a `.htaccess` that denies access | none | Yes, unless "Keep data" is ticked |
| Previous-file record: folder name, old metadata, old attached file, MIME type, replaced time, total bytes | post meta `_perfreplace_previous` on the attachment | absent | Yes, unless "Keep data" is ticked |
| Old names written in F3 | post meta `_perfreplace_old_names` (list of relative paths) | absent | The meta yes; the files stay, because pages use their addresses |
| Swap journal (only while a swap runs) | post meta `_perfreplace_journal` | absent | Yes |
| Last replace did not finish (set by a recovery, shown once, then deleted) | post meta `_perfreplace_recovered` (Unix time) | absent | Yes |
| Staged uploads | folder `uploads/performant-media-replace/staging/`, deleted after 24 hours | empty | Yes |
| Daily housekeeping | scheduled event `perfreplace_daily` | scheduled on activation | Yes (also unscheduled on deactivation) |
| Plugin version, keep data | options `perfreplace_version`, `perfreplace_keep_data` (autoload off) | current, off | Yes |

With "Keep data" ticked on a site, uninstall removes nothing of ours on that site; the "Yes" rows above apply when it is not ticked.

No custom table. No personal data (no user ID is stored).

**Hooks and REST:** routes under `performant-media-replace/v1`, each with a nonce, `upload_files` and `edit_post` on the attachment (C4): `POST /attachments/<id>/stage` (multipart upload; returns a staging token and the preview), `DELETE /attachments/<id>/stage` (drop the staged file), `POST /attachments/<id>/replace` (`token`, `clear_page_caches`, `discard_older`), `POST /attachments/<id>/restore`, `POST /attachments/<id>/discard` (`confirm` must equal the previous file's name), `GET /attachments/<id>/status`. One admin-post action, `perfreplace_keep_data` (nonce `perfreplace_keep_data`, `delete_plugins`), saves the "Keep data" choice (§14). Developer API: action `perfreplace_replaced( $attachment_id, $old_metadata, $new_metadata, $context )` where `$context` is `replace` or `restore`; filter `perfreplace_can_replace( true|WP_Error, $attachment_id )`; filter `perfreplace_page_caches` (the supported list: a name and a callable each); filter `perfreplace_other_copies` (add file paths to list in the preview).

**Supported page caches (v0.1):** each entry calls only a function or action that the cache plugin documents for purging, and only when it exists. The list is settled by the developer from each plugin's own documentation (§15 item 2); until an entry has a test, it is not on the list.

**Headless (DECISIONS row 133):** not applicable; admin-only, and a headless frontend fetching the file by URL gets the new file at the same address.

**Admin UI:** no menu item. The screen lives under Media (hidden submenu `upload.php?page=performant-media-replace&attachment=<id>`), reached from the three links. States: no file chosen, uploading (progress), preview, refused (cause and fix), replacing, replaced, interrupted-and-recovered, failed (step and cause). Native WordPress components (C3). The "Learn more" links go to the matching guide on performantweb.com (design-guidance 14).

**Component → flows map** (QUALITY.md §8, item 6):

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Admin/Links` | F1 | administrator, editor, author |
| `src/Admin/ReplaceScreen` | F2, F3, F4 | administrator, shop_manager |
| `src/Replace/Validator` | F1, F2, F6 | administrator, author |
| `src/Replace/Staging` | F2, F7 | administrator |
| `src/Replace/Preview` | F2 | administrator |
| `src/Versions/Store` | F3, F4 | administrator |
| `src/Replace/Journal` | F5, F7 | administrator |
| `src/Replace/Swapper` | F3, F5 | administrator, shop_manager |
| `src/Sizes/Regenerator` | F3 | administrator |
| `src/Sizes/OldNames` | F3, F4 | administrator |
| `src/Cache/Notifier` | F6 | administrator, developer |
| `src/Versions/Restorer` | F4 | administrator |
| `src/Api` | F2 to F4, F6 | administrator, author |
| `src/Lifecycle` | F4, F7, §14 | administrator |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| Media list and grid screens | +0 queries; no script or style of ours (the links are built from data the screen already has) | a test on the list screen |
| Our replace screen | ≤ 10 queries; our script and style load only here | a test |
| One replace (the request where the product does its job) | ≤ 30 queries of ours, beyond what `wp_generate_attachment_metadata` makes; time recorded for a 6000×4000 JPEG with the default sizes, judged nightly | a test on that request; nightly run |
| Daily event | ≤ 100 staged files and 20 journals per run, then stops | a test |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: WooCommerce (product gallery images are ordinary attachments), Elementor and a block theme (content untouched, same URLs), the supported page caches, image converters that write WebP or AVIF copies (listed, not changed), offload plugins (refused, F2). Core's own image output format filter (`image_editor_output_format`) is respected because sizes come from core.
- Image editors: GD and Imagick, whichever core picks.
- Multisite: supported per site; each site's own uploads folder. Network activation behaves as activation on each site.
- Block editor, classic editor, widgets, shortcodes: none of ours; they keep the same URLs.
- WooCommerce: HPOS and block checkout declared compatible; orders are not read.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F3 | PHPUnit `SwapperTest` | The file at the old path is the new one; sizes and metadata match; the previous folder holds the old original and sizes |
| P1, F5 | PHPUnit `RecoveryTest` (a failure injected after each step) | After every injected failure, the original's bytes (a hash) and metadata are back at the old path |
| P1, F4 | PHPUnit `RestorerTest`; Playwright `restore.spec` | Restore brings the old bytes back and keeps the replaced file as previous; discard needs the name |
| P2, Must never 8 | The `bin/check` query-budget step (§10); the outbound-request logger (C14) | No asset or query on a front-end page; no outside request during any flow |
| P3, Must never 7 | Playwright `tests/e2e/org/no-nags.spec.ts` | Dashboard, Plugins and Media screens show nothing of ours except the links |
| P4, Must never 4 | PHPUnit `ContentUntouchedTest` | Every post, meta and option outside the attachment is byte-identical before and after a replace |
| P5, F3 | PHPUnit `SizesTest` | `-scaled` and old size names still resolve to the new image when the threshold or shape changes |
| P5, F6 | PHPUnit `NotifierTest` | Core caches cleared; a fake supported cache's purge called once; the action fired with both metadata |
| P6, F5 | PHPUnit `JournalTest` | An old journal is recovered when its attachment's replace screen is opened after 10 minutes without progress, and by the daily event after an hour |
| F1 | PHPUnit `LinksTest`; Playwright `replace.spec` | Links only for users who may replace; the direct URL refused otherwise |
| F2, Must never 3, 5, 6 | PHPUnit `ValidatorTest` | Different type, SVG, too large, missing local file and the veto filter are refused with their messages; others' copies are listed, never changed |
| F2 | Playwright `preview.spec` | Side by side preview, aspect warning |
| F7 | PHPUnit `DiagnosticsTest`, `DailyTest` | The block has the fields and no file names; stale staging removed within limits |
| §14 | PHPUnit `LifecycleTest`, `UninstallTest` | Deactivate keeps everything; uninstall removes our folder, meta, options and event, or keeps them when ticked; old-name files stay |

Edge cases to test: an attachment with no metadata (imported without sizes); a 1×1 image; an image just under and just over the big-image threshold; an EXIF-rotated JPEG; a file name with spaces and non-Latin characters; an attachment edited in the core editor; a PDF on a server without Imagick; an audio file; two replaces of the same file in a row (the older previous file needs the confirmation); a replace then attachment deletion; the uploads folder not writable; the previous-file folder deleted by hand; a user with `upload_files` but not `edit_post` on another user's file; multisite subsite; a WebP original on a server that can't edit WebP.

## 13. Privacy, security and outside connections

- **External requests:** none. No telemetry. Page cache purges are local function calls; a cache plugin that then contacts its own CDN does so under its own settings.
- **Personal data:** none stored.
- **Security:** every route needs a nonce, `upload_files` and `edit_post` on the attachment (C4). Uploads go through `wp_handle_upload` with the site's allowed types for that user; the type is checked from the file's content (`wp_check_filetype_and_ext`), never from the name alone; SVG is always refused. Paths are built from the attachment ID and its stored metadata, never from a request. The previous-file folder has a random part in its name, an empty `index.php` and a `.htaccess` deny; on servers that ignore `.htaccess` (nginx) the random name is the only protection, which the readme says.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** checks the uploads folder is writable and creates `uploads/performant-media-replace/` with its `index.php` and `.htaccess`; a failure shows on our screen, not as a fatal error. Schedules `perfreplace_daily`.
- **Upgrade:** migrations versioned and idempotent; a later version never renames the meta keys or the folder. None needed from 0.1.
- **Deactivate:** unschedules the daily event; keeps every previous file and record. Replaced files stay replaced.
- **Uninstall:** removes our folder (previous files and staging), meta, options and event unless "Keep data" is ticked. It never touches the current file, its sizes, or the old-name files pages use. On multisite it runs per site, and each site's own "Keep data" choice applies. Before deleting, it rolls back every swap journal on the site (any age), so an interrupted swap's original is back at its address first (Must never 1); if one cannot be rolled back, that site keeps everything.
- **"Keep data":** a "Plugin data" section at the foot of our replace screen with one checkbox, "Keep previous files and records when the plugin is deleted", and a "Save" button, shown only to users who can delete plugins (on multisite, super admins). It saves `perfreplace_keep_data` (`'1'` or `'0'`, autoload off) and shows "Saved.".

## 15. Open questions

1. The developer reads the free Enable Media Replace plugin to complete the parity table in §4 (its free and paid split, and any options such as the file date, were not read). Resolved (#68): the free plugin, version 5.0.1, was read on 2026-12-27 and its rows are in §4. Its paid tier was not read. A row that moves something between free and later goes back to the planner.
2. Which page cache plugins go on the supported list, and the documented purge function of each. The developer reads each plugin's own documentation, adds a test per entry, and records the list in the issue's Decisions block.
3. Whether writing old size names cropped to the old dimensions (F3) looks acceptable for product images with a very different shape. The developer checks on the WooCommerce fixture and reports on the issue; the planner decides.
4. Where the "Keep data on uninstall" box lives with no settings page. Resolved (provisional, #42): at the foot of our replace screen (§14), not on the Plugins screen (Must never 7).
5. How core's media modal exposes a link in attachment details on the current WordPress release (`attachment_fields_to_edit` or another hook). The developer verifies on a test site.

## 16. Sources

- Factory `research/performant-media-replace.md`: the WordPress.org plugin API (`plugin_information`, `query_plugins`), 2026-12-25.
- [Enable Media Replace reviews, 1★](https://wordpress.org/support/plugin/enable-media-replace/reviews/?filter=1) and [2★](https://wordpress.org/support/plugin/enable-media-replace/reviews/?filter=2), titles read 2026-12-25.
- [Enable Media Replace](https://wordpress.org/plugins/enable-media-replace/), [Media File Renamer](https://wordpress.org/plugins/media-file-renamer/), [Media Library Assistant](https://wordpress.org/plugins/media-library-assistant/), [Media Library Organizer](https://wordpress.org/plugins/media-library-organizer/): plugin pages and API fields, 2026-12-25.
- WordPress developer documentation: [`wp_handle_upload`](https://developer.wordpress.org/reference/functions/wp_handle_upload/), [`wp_check_filetype_and_ext`](https://developer.wordpress.org/reference/functions/wp_check_filetype_and_ext/), [`wp_generate_attachment_metadata`](https://developer.wordpress.org/reference/functions/wp_generate_attachment_metadata/), [`wp_update_attachment_metadata`](https://developer.wordpress.org/reference/functions/wp_update_attachment_metadata/), [`clean_attachment_cache`](https://developer.wordpress.org/reference/functions/clean_attachment_cache/), named 2026-12-25 from the research; not re-read for this spec.
