=== Performant Media Replace ===
Tags: replace media, replace image, media library, update file, thumbnails
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Replace a file in the Media Library and keep its address. Thumbnails are rebuilt, caches are cleared, and the old file can be restored.

== Description ==

Performant Media Replace is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* "Copy diagnostics" at the foot of the replace screen, and a Performant Media Replace section in Site Health → Info: versions, image editor, big-image threshold, page caches found and the previous-file count and size. No file names; nothing is sent anywhere.
* Deleting the plugin removes its previous files, staged uploads, records, options and daily event on every site, after putting back any replace that did not finish. The current files, their sizes and the old thumbnail names pages use stay. Tick "Keep previous files and records when the plugin is deleted" at the foot of the replace screen to keep them.
* A "Replace file" link in the Media list, the grid's details and the attachment edit screen, for users who may replace that file.
* Discarding the previous file says so, and keeps its record, when a file in it cannot be deleted, so the owner can try again.
* The replace screen opens from those links: it shows the current file, and says so when the file is not stored on this server, a replace is running, or the last one did not finish and the original was put back.
* A replace with a smaller image keeps the old thumbnail addresses: they are cropped from the new image to the old size, so they no longer fail and roll the replace back.
