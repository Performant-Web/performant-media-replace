# Rolling back Performant Media Replace

This page is for site owners and developers who need to undo an install, an upgrade or a replace.

## Before you change anything

- **Keep the zip** of the version you are running, so you can install it again.
- **Check for an interrupted replace.** Open the replace screen of any attachment you replaced recently. If it says "The last replace did not finish. The original was put back.", the original is back at its address. If a replace stopped and has not moved on, the original is put back when its replace screen is opened after 10 minutes, or by the daily scheduled task after an hour.
- **Decide whether to keep the previous files.** Deleting the plugin removes them unless you tick "Keep previous files and records when the plugin is deleted" at the foot of the replace screen first.

## Going back to a previous zip

Version 0.1.0 is the first release, so there is no earlier zip to go back to. For later releases:

1. Deactivate the plugin on the Plugins screen. This stops the daily scheduled task and changes no files or records.
2. Upload the previous zip under Plugins → Add New → Upload Plugin, and choose to replace the current version.
3. Activate it. Its activation keeps the existing records, previous files and options.

If you only want the plugin off, deactivate it. Nothing is removed and the replace screen stays reachable from the Media links once it is active again.

## What the plugin leaves behind

| Where | What | Set by | Removed on delete (unless "Keep" is ticked) |
| --- | --- | --- | --- |
| Folder `uploads/performant-media-replace/` | Previous files (one folder per attachment, with a random part in its name), staged uploads, and an `index.php` and `.htaccess` that deny web access | Replace, staging | Yes: the whole folder |
| Attachment meta `_perfreplace_previous` | The record of the previous file | Replace | Yes |
| Attachment meta `_perfreplace_old_names` | The records of the old thumbnail names | Replace (for smaller images) | Yes (the old-name files themselves stay) |
| Attachment meta `_perfreplace_journal` | The journal of a replace in progress | Replace; removed when it finishes | Yes |
| Attachment meta `_perfreplace_recovered` | The flag that shows "The original was put back" once | Recovery | Yes |
| Option `perfreplace_version` | The installed version | Activation | Yes |
| Option `perfreplace_keep_data` | Whether to keep data on delete | Replace screen | Yes |
| Scheduled event `perfreplace_daily` | The daily recovery and clean-up | Activation and admin load | Yes |

There is no custom database table. Nothing is stored against a user ID.

Files that are not ours are never changed. The current file of each attachment, its sizes and the old thumbnail names that pages use stay on the site when the plugin is deleted.

## What deactivating does

Deactivation only stops the daily scheduled task. Every file, record and option stays in place, and the plugin's admin screens and links disappear with it.

## What deleting the plugin does

Deleting the plugin, on each site where "Keep previous files and records" is not ticked:

1. Puts back every replace that did not finish, whatever its age. If one cannot be put back, the site keeps everything, so no original is lost.
2. Removes the `uploads/performant-media-replace/` folder with its previous files and staged uploads.
3. Removes the meta keys in the table above, the two options, and the daily event.

After this, the previous files cannot be restored. The current file stays and works at the same address. On a multisite network this runs for each site on its own, with that site's own choice.

## Restoring a previous file instead of rolling back

If you only want the old image back, use "Restore previous file" on the replace screen of that attachment, before deleting the plugin. Restoring keeps the replaced file as the new previous file.

## Checking the state with WP-CLI

```sh
bin/dev wp post meta list <attachment-id> --keys=_perfreplace_previous,_perfreplace_journal
bin/dev wp option get perfreplace_keep_data
bin/dev wp cron event list
```

A `_perfreplace_journal` value that is still there after a replace has finished means that replace did not complete. Open the attachment's replace screen to put it back.

## Sources

- `uninstall.php` and `src/Lifecycle.php` (`uninstall_site()`, `deactivate()`, `META_KEYS`).
- `src/Replace/Journal.php` (recovery timings: 10 minutes for a screen, an hour for the daily event).
- `src/Versions/Store.php`, `src/Sizes/OldNames.php`, `src/Replace/Staging.php` (storage).
