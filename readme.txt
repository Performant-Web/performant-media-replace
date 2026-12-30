=== Performant Media Replace ===
Contributors: performantweb
Tags: replace media, replace image, media library, update file, thumbnails
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Replace a file in the Media Library and keep its address. Thumbnails are rebuilt, caches are cleared, and the old file can be restored.

== Description ==

Replace a file in the Media Library and keep its address. Thumbnails are rebuilt, caches are cleared, and the old file can be restored.

Links, embeds and product images keep working, because the file stays at the same address. The old file is moved into a private folder first. The new file is then put in its place and its thumbnails are made. If a replace stops part way, the original is put back.

When a replace finishes, the same address now holds the new image. The thumbnails and the scaled copy are made again from it, and the old thumbnail names keep working. The previous file is kept, so you can restore it from the replace screen. The supported page caches that are active are cleared too. Each one clears its whole cache, not only this file.

What it does not do:

* It does not give the file a new name or change links to it in your content.
* It does not replace a file with one of a different type. A JPEG cannot become a PNG, and a PDF cannot become a Word file.
* It does not accept SVG files.
* It keeps one previous file, not a history of versions.
* It does not replace files in bulk.
* It does not clear a CDN for you.

It has no AI features and uses no outside service. Nothing is loaded on the front of your site. Its admin additions are the replace screen, the links to that screen, and a section in Site Health → Info. On a server below the requirements, it also shows one notice on the Plugins screen.

== Frequently Asked Questions ==

= Why does my CDN still show the old file? =

Browsers and any CDN may keep showing the old file until their copy expires. Purge your CDN if you use one. The plugin cannot purge a CDN for you.

= Is the previous file private? =

The previous file is kept in a folder whose name has a random part, inside uploads/performant-media-replace/. That folder has an empty index.php. The uploads/performant-media-replace/ folder has a .htaccess file that denies web access. On servers that ignore .htaccess, such as most nginx setups, the random name is the only protection.

= Why can't I replace a JPEG with a PNG? =

A different file type would change the file's address, so the replace is refused. The screen says: "Choose a JPEG file. A different file type would change the address."

= Why can't I use an SVG? =

The replace is refused with: "SVG files can't be used to replace." An SVG file can contain scripts, so it is never accepted, even on a site that allows SVG uploads.

= My file is offloaded. Why can't I replace it here? =

If the file is not stored on this server, the replace screen shows: "This file is not stored on this server. Replace it where it is stored."

= What happens if a replace is interrupted? =

The original is put back at its address when the attachment's replace screen is opened, if the replace has not moved on for 10 minutes. The daily scheduled task also puts back any replace that has not moved on for an hour. The attachment's replace screen then says: "The last replace did not finish. The original was put back."

= What is removed on uninstall? =

Deleting the plugin first puts back any replace that did not finish. If one cannot be put back, that site keeps everything. Otherwise, on every site, deleting the plugin removes its previous files, its staged uploads, its records, its options and its daily scheduled task. The current files, their sizes and the old thumbnail names that pages use stay. To keep the previous files and records as well, tick "Keep previous files and records when the plugin is deleted" at the foot of the replace screen before you delete the plugin.

= Does it use any outside services? =

None. It makes no requests to other sites, sends no telemetry, and stores no personal data.

== Changelog ==

= 0.1.0 =
* Initial release.
* A replace or a restore now sets the file's modified date; its upload date and address stay the same.
* "Copy diagnostics" at the foot of the replace screen, and a Performant Media Replace section in Site Health → Info: versions, image editor, big-image threshold, page caches found and the previous-file count and size. No file names; nothing is sent anywhere.
* Deleting the plugin removes its previous files, staged uploads, records, options and daily scheduled task on every site, after putting back any replace that did not finish. The current files, their sizes and the old thumbnail names pages use stay. Tick "Keep previous files and records when the plugin is deleted" at the foot of the replace screen to keep them.
* A "Replace file" link in the Media list, the grid's details and the attachment edit screen, for users who may replace that file.
* Discarding the previous file says so, and keeps its record, when a file in it cannot be deleted, so the owner can try again.
* The replace screen opens from those links: it shows the current file, and says so when the file is not stored on this server, a replace is running, or the last one did not finish and the original was put back.
* A replace with a smaller image keeps the old thumbnail addresses: they are cropped from the new image to the old size, so they no longer fail and roll the replace back.
