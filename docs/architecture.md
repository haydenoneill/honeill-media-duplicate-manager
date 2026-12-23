# Honeill Media Duplicate Manager: architecture

- **Last updated:** 2026-12-15 (version 0.15.0)
- **Standard:** workspace `docs/wordpress-plugin-standard.md` (naming, layout and help: §8 and workspace ADR 0013)
- **Public API and the list of everything a merge repoints:** [`README.md`](../README.md)

## Overview

```
 Scans (time-boxed steps, resumable)                 What they store per attachment
 ───────────────────────────────────                 ──────────────────────────────────────────
 exact      SHA-256 of the file, by size first   ──▶  table honeill_media_fingerprints (shared with
 upload     the same, at once (and the original) ──▶    Media Duplicate Guard): sizes, hashes, stat
 similar    difference hash + colour signature   ──▶    + visual_hash, visual_info, visual_skipped
 thumbnails "-300x200" files registered as media ──▶  _honeill_mdm_variant_of
 survey     bytes on disk, and where it is used  ──▶  _honeill_mdm_bytes, _honeill_mdm_usage
 folders    every file in uploads, counted once  ──▶  option honeill_mdm_folders (totals, not file names)

 Groups (exact by hash, similar by fingerprint distance)  ──▶  cards: pick a master, tick copies
                                                                     │
                                                                     ▼
 Merge  ── build every URL a copy appears under (all sizes) ── rewrite posts, meta tables, options,
           blocks, ACF, Elementor, widgets ── check again that nothing still shows the copy ──
           Safe mode: keep the files   |   move the copies to quarantine ── every change written to the
           Clean-up Log before it is made ── Undo while quarantined ── deleted for good when time is up
```

Every scan keeps what it found (in post meta, or in the fingerprint table for the exact and similar scans) until it is started again. "Start again" under each scan is one handler, `Honeill_MDM::rescan()` (`includes/scan.php`), driven by the `RESCANS` map in `includes/core.php` (scan → its tab and its meta keys): it clears that scan's meta (for exact and similar, `forget_scan()` blanks their columns in the table instead) and lands back on the tab with the background scan already running. Scan results travel with the database, so a site copied from another one starts with the other site's results; that is what the button is for.

## Files

`honeill-media-duplicate-manager.php` holds the header, the version constant, the requires and the boot. `includes/core.php` declares `final class Honeill_MDM` with every constant and static property, `boot()`, the menu and the assets; the rest of its methods are in traits, one area per file:

| File | Trait | Area |
|---|---|---|
| `screen.php` | `Honeill_MDM_Screen` | the page, notices, tabs, Exact, Similar and Settings tabs, scan forms, skipped images |
| `cards.php` | `Honeill_MDM_Cards` | group cards, bulk bar, compare dialog, pagination |
| `scan.php` | `Honeill_MDM_Scan` | exact and similar scan steps |
| `fingerprint.php` | `Honeill_MDM_Fingerprint` | `find_duplicates()`, `fingerprint_step()` and the one-off move of fingerprints out of post meta |
| `fingerprints.php` | class `Honeill_MDM_Fingerprints` | the fingerprint table shared with Honeill Media Duplicate Guard: reading, writing, fingerprinting uploads, the visual algorithm, lookups |
| `settings.php` | `Honeill_MDM_Settings` | saving settings, dismissing groups |
| `ajax.php` | `Honeill_MDM_Ajax` | merging one group and ignoring one, without a page reload |
| `jobs.php` | `Honeill_MDM_Jobs` | background runs: the run's state, its WP-Cron steps and lock, the panel, and what WP-CLI calls |
| `merge-all.php` | `Honeill_MDM_Merge_All` | "Merge all" (exact or similar): batches sized from the last one's time, their phases and progress, and closing a batch when a run ends |
| `merge.php` | `Honeill_MDM_Merge` | merge, carry-over of alt text and captions, history, Yoast |
| `preview.php` | `Honeill_MDM_Preview` | what a merge would change, worked out with dry runs |
| `quarantine.php` | `Honeill_MDM_Quarantine` | the quarantine folder, moving files in and back, deleting for good, WordPress's bin hooks |
| `log.php` | `Honeill_MDM_Log` | the two log tables, writing entries and changes, undo, moving pre-0.16 undo records across |
| `log-screen.php` | `Honeill_MDM_Log_Screen` | the Clean-up Log tab, an entry's details, the undo and delete-for-good handlers, CSV export |
| `disk-clean.php` | `Honeill_MDM_Disk_Clean` | removing what the Disk Usage tab found |
| `usage.php` | `Honeill_MDM_Usage` | usage passes over the site's content |
| `replace.php` | `Honeill_MDM_Replace` | repointing posts and meta tables, resized files, ACF, Elementor, caches |
| `replace-values.php` | `Honeill_MDM_Replace_Values` | rewriting one value: strings, JSON, serialised data, blocks, ID lists, the URL map |
| `groups.php` | `Honeill_MDM_Groups` | finding exact and similar groups, keep priority |
| `thumbnails.php` | `Honeill_MDM_Thumbnails` | imported thumbnails |
| `overview.php` | `Honeill_MDM_Overview` | disk space, survey scans, the Overview tab, statistics |
| `unused.php` | `Honeill_MDM_Unused` | the Unused Media tab |
| `disk.php` | `Honeill_MDM_Disk` | the walk through the uploads folder, what each file is, and what the disk measurement notes besides sizes |
| `disk-screen.php` | `Honeill_MDM_Disk_Screen` | the Disk Usage tab: the folder check, its results, a folder's files, largest files, sizes no longer registered |
| `visual.php` | `Honeill_MDM_Visual` | distances between visual hashes |
| `library.php` | `Honeill_MDM_Library` | counting and listing images, exclusions, the pass that notices changed files, which site the results were made on, timings |
| `diagnostics.php` | `Honeill_MDM_Diagnostics` | the Diagnostics tab |
| `health.php` | `Honeill_MDM_Health` | Site Health test |
| `helpers.php` | `Honeill_MDM_Helpers` | settings getters, the 0.13 upgrade, nonce and request helpers |
| `privacy.php` | `Honeill_MDM_Privacy` | personal data export and erasure for the clean-up history |

Plus `help.php` (the Help tab), `deprecated.php` (names from before 0.14.0), `cli.php` (`wp honeill-mdm`), and the shared `upgrade.php`, `logger.php` and `telemetry.php`. The screen's CSS is `assets/admin.css`; its JS is `assets/admin.js` (group cards, merging, the one dialog, shared helpers) and `assets/admin-runs.js` (scans, background runs, step-by-step jobs, imported thumbnails, unused media), which gets its helpers from `window.honeillMdmUi`.

`Honeill_MDM` stays one class because a merge shares state across everything it touches: the log entry being written, the map of resized files, whether the run is counting or rewriting, which Elementor pages changed. Traits group its methods so no file is long; constants and static properties stay in the class (PHP 7.4 has no trait constants). The 0.14 split moved code without changing it: every method body was compared before and after.

## What is stored

| Where | Name | Notes |
|---|---|---|
| Table | `{prefix}honeill_media_fingerprints` | One row per image: `file_size`, `sha256`, `original_size`, `original_sha256`, `visual_hash`, `visual_info`, `visual_skipped`, `stat`, `updated`. Shared with Honeill Media Duplicate Guard; schema version in option `honeill_media_fingerprints_db`. Dropped on uninstall only when the Guard isn't installed. Row removed when an attachment is deleted |
| Post meta | `_honeill_mdm_variant_of`, `_bytes`, `_usage` | Scan results, one set per attachment. Removed when an image is binned. Before 1.3.0 the fingerprints were post meta too (`_sha256`, `_filesize`, `_original_size`, `_original_sha256`, `_visual_hash`, `_visual_info`, `_visual_skipped`, `_stat`); 1.3.0 moves them into the table and deletes them |
| Option | `honeill_mdm_fingerprints_moved` | How far that move has got, and when it finished |
| Option | `honeill_mdm_visual_distance`, `_batch_size`, `_deep_usage`, `_delete_mode` | Settings (autoloaded) |
| Option | `honeill_mdm_ignored_signatures`, `_dismissed_sets` | Groups that were ignored ("not duplicates") |
| Option | `honeill_mdm_space_freed`, `_cleanup_history`, `_usage_pass` | Space freed (counted when files are deleted for good), the last 100 clean-ups (a run's groups share one line; the Overview's totals come from the Clean-up Log, not from this), the usage pass in progress. `_undo` held undo records before 0.16.0; the upgrade moves them into the log and deletes it |
| Option | `honeill_mdm_quarantine_days`, `_quarantine_dir`, `_cleanup_db`, `_disk_clean` | Days in quarantine (1 to 365, default 30), the quarantine folder's name, the log tables' schema version, a disk clean-up in progress |
| Table | `{prefix}honeill_mdm_cleanups`, `{prefix}honeill_mdm_cleanup_parts` | The Clean-up Log: one row per clean-up, and one per attachment, file or changed value in it |
| Folder | `uploads/honeill-mdm-quarantine-{24 random characters}/` | Quarantined files, one folder per removed item. `.htaccess` and `index.html` inside; the name is random because not every server reads `.htaccess` |
| User meta | `honeill_mdm_live_note_hidden` | Set when someone hides the live-site note |
| Option | `honeill_mdm_folders` | The uploads folder walk: where it has got to, the folders attachments are in, and files and bytes per top-level folder and kind. No file names |
| Option | `honeill_mdm_disk_extra`, `honeill_mdm_large_video` | What the disk measurement notes besides sizes (sizes no longer registered, originals beside scaled copies); the size over which a video is pointed out |
| Option | `honeill_mdm_version`, `honeill_mdm_upgraded` | The two upgrade markers (see below) |
| Option | `honeill_mdm_log_level`, `_log_db`, `_telemetry`, `_telemetry_counts`, `_telemetry_counts_list`, `_telemetry_counts_asked`, `_telemetry_forget`, `_install_id` | The shared logger and telemetry (`_counts_list` is which list of feature counts the site agreed to, `_counts_asked` the newest list it has answered about) |
| Option | `honeill_mdm_old_names_day` | The day (a date, nothing else) an action or filter under a name from before 0.14.0 last ran with something attached to it. Written only on a site that shares that feature count |
| Table | `{prefix}honeill_mdm_log` | Diagnostics, 30 days and 1,000 rows |
| Transients | `honeill_mdm_overview`, `honeill_mdm_usage_{id}`, `honeill_mdm_message_{user}` | Caches and one-shot notices |
| Cron | `honeill_mdm_prune` (daily: diagnostics, and quarantine whose time is up), `honeill_mdm_purge` (single), `_telemetry_send`, `_telemetry_forget` | |

Nothing about visitors is stored. The clean-up history and the Clean-up Log hold the user ID of the administrator who ran each one; WordPress's Export and Erase Personal Data tools cover them (`includes/privacy.php`).

## Safety

- Nothing is deleted without a tick and a confirmation. New installs start in Safe mode, which repoints and keeps every file.
- Counting usage is deliberately cautious (anything that might be a reference counts); rewriting only changes what is certainly a reference. A copy is checked again just before deletion and kept, with the reason shown, if anything may still show it.
- Nothing is deleted at once. What is removed goes to quarantine, and every value a clean-up rewrites is written to the log before it is changed, so any clean-up can be undone until its files are deleted for good. What can't be logged is left alone.
- Scans, merges and clean-ups run in steps of a few seconds that carry on by themselves, so they stay inside the server's time limit on any size of library.
- Every handler goes through `verify_action()` (capability and nonce) before reading request data.

## Disk usage (0.15.0)

The Overview's figure is a sum over attachments, so it misses files no attachment owns and counts a file twice when two attachments share it. The Disk Usage tab answers a different question: what is in the folder.

- **The walk** (`folders_step()` in `includes/disk.php`) goes depth-first through the uploads folder. Each folder's names are sorted, and the state keeps one `(folder, last name dealt with)` pair per level, so a slice can stop after any name and the next one carries on from exactly there: no file is counted twice or missed, and the saved state stays a few entries long however big the folder is. Links are neither followed nor counted.
- **Media folders** are the uploads folder itself, `YYYY/MM` folders and any folder an attachment's main file is in (read from the database once, when a walk starts). Only there is each file sorted into a kind. Every other folder (another plugin's, or WordPress's own) is totalled and never judged file by file.
- **Kinds** (`file_kind()`): *owned*, a name an attachment in that folder has on record (`attachment_files()`: main file, sizes, the original of a scaled upload, edit backups); *copy*, a name that says it was made from an owned image (`-300x200`, `@2x`, `-scaled`, `-rotated`) that the image's details don't list; *sidecar*, a `.webp` or `.avif` of either (`photo.jpg.webp` or `photo.webp`); *orphan*, a media type nothing has on record; *other*, anything else.
- **What is kept:** files and bytes per kind for each top-level folder, and for each media folder that has files not on record. File names are not stored: a folder's list is read from the folder when it is opened, so it always shows the folder as it is now.
- **Limits:** a folder's names are sorted in memory, so one holding more than 400,000 is left out and reported. Opening a list re-reads and sorts that whole folder for each page.
- **Timed for 0.15.0** (container, stand-in database, empty files): one folder with 120,000 files belonging to 12,000 attachments was walked in 0.5 seconds with about 15 MB of memory. On a real site the attachments' details come from the database, which adds to that.
- **From the measurement, not the walk:** while disk usage is measured, `measure_extras()` notes the files in sizes the site no longer registers (never a file a registered size also uses) and the originals beside scaled copies. They are totals for the whole library, so they are only kept by a measurement that started from nothing ("Measure disk usage again").
- **Checking is read-only.** Removing what it found is a separate, confirmed step: see the next section.

## Quarantine and the Clean-up Log (0.16.0)

Decision record: workspace ADR 0016.

- **What a removal is.** The attachment's post row stays, so its ID, its meta and other plugins' data survive. Its files are `rename()`d into `{quarantine folder}/{20-character token}/` under their path relative to uploads; `_wp_attached_file`, `_wp_attachment_metadata` and `_wp_attachment_backup_sizes` are saved in the log and then removed from the post; the post goes to status `trash` and `_wp_trash_meta_time` is deleted, so WordPress's own bin emptying leaves it to the plugin. With no file on record, deleting that post can never delete a file that has since taken the same name. A custom post status was not possible: `wp_insert_post()` only lets an attachment be `inherit`, `private` or `trash`.
- **Shared files.** Files the kept image also uses are never moved (`array_diff( removable_files(), attachment_files( $keep_id ) )`), and a file another attachment has on record stays where it is.
- **The log** is two tables. `honeill_mdm_cleanups` has one row per clean-up: type (`merge`, `repoint`, `unused`, `thumbnails`, `disk`), state (`active`, `undone`, `final`, `stuck`), who and when, when it expires, the run it belongs to and its totals. `honeill_mdm_cleanup_parts` has one row per attachment, file or changed value: its state (`held`, `kept`, `binned`, `restored`, `deleted`, `stuck`; a change is `done`, `undone` or `edited`), a readable summary, and the data undo needs. A table and not an option because a bulk run can change tens of thousands of values, the tab filters and pages through them, and an option that size would be loaded and rewritten whole for every one.
- **Written first.** `replace_in_posts()` and `replace_in_meta_table()` call `note_change()` before each update, and anything else goes through `note_other()`. If the row can't be written the value is not changed (skip reasons `nolog`, `noquarantine`). So the log is never behind what was done.
- **Undo data** is the whole old value, packed as `'z' + base64( gzdeflate( serialize() ) )`: plain ASCII, because `wpdb` refuses text that is not valid in the column's character set. `ponytail:` whole values, not patches; the data is dropped when the entry closes.
- **Undo** (`undo_entry()`) first checks every item can go back (the files are there, and no name has been taken), restores the items, then puts values back newest first, and only where the value is still exactly what the clean-up left (`md5`). A value changed since is marked `edited` and left. The exception is an image's details changed by disk clean-up: the sizes it removed are added back even if the row has changed again. Everything a bulk action did shares a `run` key and can be undone in steps (`undo_run_step()`). `ponytail:` one entry is undone in one request.
- **Deleting for good** (`purge_entries()`): daily on `honeill_mdm_prune`, a single event after a clean-up, and on demand from the log tab, time-boxed like every other step. Space counts as freed here, not when files are quarantined. An entry less than a minute old is never closed, so a clean-up still running is not cut off.
- **WordPress's bin.** A quarantined attachment is in the bin, where WordPress offers Restore and Delete permanently. `pre_untrash_post` puts the files and details back first, or refuses if it can't; `delete_attachment` deletes that item's quarantined files and marks it in the log.
- **Disk clean-up** (`includes/disk-clean.php`) takes one kind at a time: resized copies not on record, media files with no attachment, sizes no longer registered, originals beside scaled copies. It lists candidates 500 at a time, makes one pass over posts and the meta tables for their names (`file_pass()`), then for each mentioned file checks for its exact path. A link to an image's leftover file is rewritten to the nearest remaining size that is at least as big, or the main file (`disk_clean_target()`); a file with no attachment that is linked is left where it is. An image's details lose the line for a removed size as a logged change. Then the file goes through `quarantine_file()`. It only reads the database: a file used from a theme file or a stylesheet can't be seen, which the screen says before the step is confirmed.
- **Limits.** Moves are `rename()` only (`ponytail:` no copy across filesystems; the quarantine is inside uploads, so it is the same one). A file that is not on local disk (offloaded media) is not moved, and its attachment is skipped. A restored attachment has no scan results until the next scan. Quarantine needs the log tables: if they can't be made, the plugin says so and removes nothing.
- **Uninstall** deletes the quarantined attachments' records, the quarantine folder, both tables and the settings. Deleting the plugin is therefore the end of anything still in quarantine, which the readme and the Help tab say.
- **Before 0.16.0.** Sites that deleted at once, or used `MEDIA_TRASH`, now use the quarantine. Undo records from before the upgrade are moved into the log (`migrate_undo_records()`); copies those merges put in WordPress's bin are left to the bin (`binned`).

## Background runs, exclusions and out-of-date results (0.17.0)

- **One step function.** `scan_step_progress()` (`includes/overview.php`) runs one time-boxed slice of any of the six scans and says where it has got to. The page's "Scan all" loop, a background run and `wp honeill-mdm scan` all call it, so they cannot drift apart.
- **A background run** (`includes/jobs.php`) is one option, `honeill_mdm_job`: what it is (a scan, or "merge every exact group"), its state (`running`, `paused`, `done`, `cancelled`, `stalled`), who started it and its totals. One at a time.
- **Who runs the steps.** WP-Cron (`honeill_mdm_job_step`, a single event re-booked before each step starts, so a step that dies does not end the run) and the open page: the panel's status check runs a step itself, so an open tab keeps a run moving at full speed and nothing waits for WP-Cron. In WP-Cron a run works for up to about 20 seconds per visit, as the person who started it (their right to manage the site is checked each time). `ponytail:` WP-Cron only runs when the site gets a request and starts at most once a minute, so a run with the tab closed moves in bursts; a loopback chain is the upgrade if that proves too slow. Action Scheduler was decided against in ADR 0015.
- **One step at a time.** A lock row in the options table that only one request can insert (`INSERT IGNORE`), taken over after two minutes if a step died holding it without running its shutdown (a host's own time-out). The row holds `time:token`, and a request only ever removes its own token, so a step whose lock was taken over can't unlock the step that took it. A step PHP itself stops (out of time or memory) unlocks at once from a shutdown function, `job_died()`: it counts a failure, makes the next batch smaller (halves `size` and counts the lost step as a minute of the batch's time) and logs the fatal error (1.1.2). Steps ignore a closed tab (`ignore_user_abort`). A status check that finds a run cancelled or stalled with its batch still open closes the batch then.
- **A step that fails** is caught, counted and logged, and the run carries on; in a merge run the group that threw is not picked again. Five steps in a row that finish nothing stop the run (`stalled`) instead of looping for ever.
- **Pause, cancel.** The page writes the new state; a step that is running at that moment sees it when it finishes and leaves it standing. A cancelled merge run keeps what it merged, which the Clean-up Log can undo as one run.
- **A run's summary** is worded by the Safe mode setting it started with (`delete_mode` in the run, since 1.3.1), not today's.
- **"Merge all"** is `merge_all_step()`, in batches since 1.0.0 (next section), with the groups already dealt with remembered (as short hashes) so that one which could not be fully merged, or any group in Safe mode, is never picked twice.
- **Exclusions** (`honeill_mdm_exclude`: folders, file types, attachment IDs) are applied in SQL to the scans' candidate and count queries (`exclusion_sql()`), in the Unused Media list, and again in PHP just before anything is merged or deleted (`is_excluded()`). Saving them clears the scan results of what is newly left out, which is what takes it out of the groups.
- **Changed files.** Each scan notes a file's size and modified time (the table's `stat`). `freshness_step()` goes through the scanned images in slices, compares, and forgets the results of any that differ, so the scan reads them again. A pass runs at the head of the exact and similar scans, at most every 15 minutes, or when "Check for new or changed files" asks for one.
- **A copied site.** `honeill_mdm_scanned_on` holds the address and uploads folder the results were made on. When they are not this site's, the screen says so and offers to clear everything, or to keep the results if only the address changed.
- **Other addresses** (`honeill_mdm_other_hosts`): `expand_url_pairs()` adds, for each one, the same old and new URL on that host, so such a link is counted and repointed with its host kept. Nothing else about another host is ever rewritten.
- **Companion files.** `companion_files()` adds `photo.jpg.webp`-style and `photo.webp`-style copies to what leaves with an image. A swapped-extension name is only taken when no attachment's own file could be that name.
- **WP-CLI** (`includes/cli.php`) calls `cli_…` methods on the class; they are internal.

## Names and upgrades

Every code name uses the `honeill_mdm_` prefix (`Honeill_MDM…` / `HONEILL_MDM_`, `honeill-mdm-`, `honeillMdm`), as workspace ADR 0013 and standard §8.1 set out. It took two steps:

1. **0.13.0, generic `honeill_` names.** `Honeill_MDM::maybe_upgrade()` runs on admin pages, keyed on `honeill_mdm_version`: it moves settings and every attachment's scan meta to the plugin's own names, and gives a site that already used the plugin the old delete-mode default.
2. **0.14.0, long `honeill_media_duplicate_manager_` names.** `honeill_mdm_upgrade()` in `includes/upgrade.php` (the routine shared by every Honeill plugin) runs at the top of the main file on every request, keyed on `honeill_mdm_upgraded`: it moves the diagnostics and usage statistics options, user meta and scheduled events, renames the diagnostics table, and makes sure the log level option and the day an old name was last used (`honeill_mdm_old_names_day`) exist and are autoloaded. Every step checks before it acts, so a second run changes nothing.

The same release renamed the CSS classes and data attributes from `honeill-…` to `honeill-mdm-…` (in the PHP, the stylesheet and the script together), and the main class from `Honeill_Media_Duplicate_Manager` to `Honeill_MDM`. `includes/deprecated.php` keeps the old class name (`class_alias`) and the old action and filter names working.

## Feature counts

Sent with the weekly report only when the site shares feature counts (`Honeill_MDM_Telemetry::shares_counts()`). The counts are numbered lists in the main file's `boot()` call, in the order they were added. A site's yes covers the lists it was shown: when a version adds one, the site is asked once more and `shares_list( n )` stays false for the new list until it agrees (standard §8.1).

| List | Count | How it is worked out |
|---|---|---|
| 1 | `images_indexed`, `cleanups_30d`, `records_removed_30d`, `bytes_freed_30d`, `bytes_freed_total`, `delete_mode`, `image_library` | `Honeill_MDM::telemetry_metrics()` in `includes/overview.php` |
| 2 (0.18.0) | `old_names` | Yes when an action or filter under a name from before 0.14.0 ran in the last 30 days with a callback attached (`honeill_mdm_old_names_day`, a date) |

Nothing is written for a count the site hasn't agreed to. `includes/deprecated.php` notes old names without touching how they are answered: WordPress's `deprecated_hook_run` action fires each time an old action or filter is run for a callback still attached to it, and the count is added to the report by a filter on `honeill_mdm_telemetry_metrics`.

**Known limit:** the class's earlier name, `Honeill_Media_Duplicate_Manager`, is a `class_alias`, and a call through an alias leaves no trace, so `old_names` says nothing about it. Keep the alias until a major release whatever the count says.

## Help

**Media → Honeill Media Duplicate Manager → Help** has six sections: Getting started, Settings explained (with the words the tabs use), Troubleshooting, Privacy and your data, For developers and Get help.

The shared telemetry file keeps its few layout styles and its one-line dismiss script inline, so it stays self-contained and identical across plugins. Everything else is in `assets/`.

## Merging in batches (1.0.0)

Before 1.0.0 every copy cost two searches of the whole site: one to find and rewrite its references (`replace_attachment_references()`), and one to check that nothing still used it before it went to quarantine (`still_used()`). On a big site that is about ten seconds a search, so 1,600 copies took most of a day. Workspace ADR 0017 has the decision.

- **The steps.** A merge is `merge_plan()` (the checks that only true copies of a usable master are merged), `merge_repoint()` (each copy's references moved and logged, in turn), `merge_left()` (how many places still use each copy), `merge_finish()` (quarantine, or kept and noted) and `merge_end()` (tidy up, log, the `honeill_mdm_merged` action). The page's merge of one group (`merge_group()`) and "Merge all" both go through them, so they can't drift apart.
- **One read finds them all.** `run_find_pass()` (`includes/usage.php`) reads every table a merge searches once and keeps, for each copy, the rows whose numbers or file names point at it: `row_candidates()`, the same test the usage count relies on. `merge_repoint()` sets `$only_rows` for the copy, and `replace_in_posts()` and `replace_in_meta_table()` add `AND <id> IN (…)` to their own search, so they change exactly the rows a search of the whole site would have changed and log the same changes. A copy with more than `FIND_ROWS_MAX` candidate rows in a table searches that table in full, as before. Yoast's table is still searched for each copy, as before.
- **One more read checks them all.** `merge_check_pass()` sets up one usage pass over every repointed copy of the batch (`merge_left()` runs it for one group), which counts with the rules a merge uses, so a copy is kept exactly when `still_used()` would have kept it. Since 1.1.0 it also notes the first five places each copy is still used (`usage_place()`: "post 12", "post 12, field hero_image", "option site_logo"), which go into the `merge_skipped` diagnostic as `still_used_in`; and a copy whose file is the master's own file is looked for by ID alone (`ids_only`), because every link to that file is a link to the master.
- **"Merge all"** takes groups, in order, until about the run's `size` copies, and then runs the phases `prime`, `find`, `repoint`, `check` and `finish`. `prime` (1.1.1) is the one usage count for the whole batch that picks each group's master; it is a usage pass like the others, so it stops at the deadline too (before 1.1.1 it ran in full in the step that started the batch, which on 100,000 posts ran several times past the step's budget). `plan_merge_batch()` then plans the groups; a batch where no group has anything to merge marks them all done and the run carries on, rather than finishing. Each phase stops at the step's deadline and carries on next step: the batch (its groups, where each phase has got to, the rows found and the counts) is kept in the run's `batch` field. A group's totals and action come when the group is finished. A step that throws passes over every group in the batch, as before for one group.
- **Batch size (1.1.0).** The first batch is `MERGE_BATCH_START` (100) copies; each later one is sized from the seconds of work the last took (`batch.seconds`, summed over its steps) so it takes about `MERGE_BATCH_SECONDS` (45), within `MERGE_BATCH_MIN` (20) and `MERGE_BATCH_COPIES` (1,000). Batches of 1,000 took many minutes on a 25,000-image site, with the bar still at 0%.
- **Progress (1.1.0).** `merge_batch_progress()` turns the batch's phase and the table and row its read has reached into a line ("Finding where this batch's copies are used (table 2 of 5)") and a fraction of the batch (prime 0–10%, find 10–40%, repoint 40–60%, check 60–90%, finish 90–100%). `job_slice()` stores them as the run's `phase`, `part` and `batch_groups`, and `job_view()` counts the batch for as much of it as is done. The panel also says when the last step finished (`last_step`) and, when no step has come from WP-Cron for `JOB_CRON_QUIET` (5 minutes, `last_cron`), that the run only moves while the page is open.
- **Steps can be done again (1.1.2).** A step only saves its state when it ends, so a step stopped part-way leaves its changes but not its record of them; the next step starts from the last saved state and redoes that work, so each part copes with that. The step's deadline counts across groups and rows: `merge_repoint()` and `merge_finish()` take a `$worked` flag shared through the step, so a batch of many one-copy groups stops after one copy, not one per group; the usage and find passes stop between rows, not between chunks of 2,000. A copy already in quarantine under the group's entry (`copy_part()`, its newest part) counts as done; one held but not yet in the bin (stopped half-way) is put back with `restore_item()` and moved again; one already noted as kept, and its title note, aren't noted twice. A group whose entry was opened by a stopped step joins that entry (`continuing_entry(…, true)`: active, recent, same master, same run, no copies in it yet) instead of opening another. A copy held and binned by a stopped step before it was counted is counted then (`entry_short()`). Known small gaps, none affecting what undo puts back (that comes from the parts): an entry's displayed totals can be a copy or a few references out after a stopped step (references moved by the stopped step aren't found again, so they aren't counted), and a step stopped after a group's `merge_end()` but before its state was saved finishes that group again, so its history counts and `honeill_mdm_merged` action come twice. With one step in four killed at random on a 25,600-image test site, every copy still reached quarantine with one held part each, every change was logged, and no entry was empty. The passes skip the plugin's own options (`honeill_mdm_%`): the run state lists every ID in the batch, and searching it cost as much as a step. `attachment_id_for_file()` asks for `MIN(post_id)` rather than sorting, which lets MySQL read only the `_wp_attached_file` rows instead of walking the post_id index over the whole table (about 0.4 s a lookup on a 500,000-row postmeta, several lookups per copy).
- **Ending a run (1.1.0).** A group's log entry is opened when its first copy is repointed. When a merge run ends other than by finishing (cancelled, stopped itself, or a step that throws), `merge_job_close()` / `merge_batch_drop()` run `discard_if_empty()` on every entry in the batch, so no empty "0 copies merged" entries are left; an entry that already holds moved references stays, and can be undone. Cancel does this at once if no step is running (it takes the run's lock); otherwise the running step does it when it sees the cancel. A cancel is logged (`job_cancelled`, with groups merged and the groups dropped), and the Cancel button asks first, suggesting Pause, which keeps the batch.
- **Similar images.** "Merge all similar images" is the same run with `mode` `similar` and `min`, the lowest similarity asked for: the groups come from `get_similar_groups()`, and each group's copies are kept to those whose `similarity_percent()` to the suggested master is at least `min` (never lower than `lowest_similarity()`, what Visual match strictness lets into a group). `merge_plan('similar', …)` checks the distance again, and the identical-file check is skipped, as for a similar group merged from its card.
- **Ticking clean-ups** (1.0.0): the Clean-up Log's tick boxes belong to one form (`honeill_mdm_log_bulk`, `log_bulk_action()`), which undoes the ticked entries newest first with `undo_entry()` or deletes them for good with `purge_entries()`, until the request's time is up.
- **Why a copy isn't moved to quarantine (1.1.0).** `hold_files()` and `quarantine_attachment()` set `$hold_problem` (a link, a file outside uploads, two files with one name, a folder or move that failed, the bin refused, the log couldn't be written); it is logged with `quarantine_failed` and as `not_moved` in the `merge_skipped` diagnostic.
- **What it does not change.** Each copy still has its own checks just before anything happens (still an attachment, not excluded, files still identical), every change is written to the log first, and a copy is kept if anything may still show it. One entry per group, as before, so undo is the same.
- **Speed.** On an SQLite stand-in with 600 copies and 60,000 pages, the old way took about 0.9 s a copy (9 minutes) and batches about 4 s in all. On MySQL the reads cost more than on SQLite, but the number of reads goes from two per copy to about three per 1,000 copies.

## Testing

- `tests/run.php`: hashing and grouping (including 25,000 fingerprints for speed), every kind of reference rewrite, usage counting, merge messages, the 0.13 upgrade, that every form and script action has a handler, and the Public API under both sets of names.
- `tests/harness.php`: WordPress as far as the plugin's database and file work uses it, with SQLite for its tables and a temporary uploads folder. `tests/quarantine.php` and `tests/batch-merge.php` use it.
- `tests/quarantine.php` (run by `tests/run.php`): the log and the quarantine against a real folder and an SQLite stand-in for the database: move and exact restore, a name taken meanwhile, every failure rolled back (log can't be written, bin refused, symlink, path outside uploads), WordPress's own Restore and Delete permanently, undo with a row edited since, expiry, undo of a run, the move of pre-0.16 undo records, disk clean-up of all four kinds and its undo, CSV cells.
- `tests/batch-merge.php` (run by `tests/run.php`): a site with four groups of copies used in pages, blocks, a gallery shared by two groups, featured images, a setting, a revision, a field the merge can't be sure of and a file changed since the scan. "Merge all" in batches, in one request and spread over every step it can be, in deleting and Safe mode, must leave the posts, fields, setting, files, log entries and log parts exactly as merging each group with each copy searched for on its own does, with no search of every post; undoing every entry must put it all back.
- `tests/upgrade.php`: the shared one-time upgrade, with its own WordPress stand-ins.
- `tests/telemetry.php`: the shared consent steps for usage statistics, with their own WordPress stand-ins: what is shared after each answer, and that a count added later waits for its own yes.
- `tests/old-names.php`: the old-names feature count, with hooks that behave as WordPress's do: nothing is noted or sent before the site agrees, an old action or filter with a callback attached notes the day (and only the day), and a name nothing is attached to notes nothing.
- CI: PHP 7.4 and 8.4 syntax, the tests, PHPCompatibility 7.4+, WordPress Plugin Check on the packaged build.
- Staging (haydeno6.sg-host.com) before each minor release: update over the previous version, scan, merge in Safe mode and to quarantine, undo, delete for good, and check every handler rejects a missing nonce.

## Fingerprints (since 1.2.0; a shared table since 1.3.0)

An image is fingerprinted as WordPress makes its sizes (`wp_generate_attachment_metadata`, priority 20): its file's size and modified time, its visual hash, and, when WordPress kept a scaled-down `-scaled` copy as the attached file, the original's size. SHA-256 hashes are made only for files that share a size with another (a file can only be a copy of one the same size), so a new upload the same size as an older image hashes both, and the pair shows as a group straight away.

The fingerprints live in `{prefix}honeill_media_fingerprints`, which Honeill Media Duplicate Guard also reads and writes through its own copy of `includes/fingerprints.php` (the same file apart from the `Honeill_MDM_` / `Honeill_MDG_` prefix; `tests/fingerprints-contract.php` and `tests/fixtures/fingerprints/` are identical in both plugins and pin the format). Rules both plugins keep:

- A row's states: no row, never seen; `stat` '' must be read again; `sha256` '' not hashed yet; `visual_hash` and `visual_skipped` both '', no visual fingerprint yet. A column's meaning never changes: a new method gets a new column, and the schema version (`SCHEMA`) only goes up.
- Writes are conditional (`UPDATE … WHERE stat = <what was read>`), so two requests or the two plugins can't overwrite a newer reading with an older one.
- Rows are a cache, never a licence to delete. Every read joins to attachments with `post_status = 'inherit'`; this plugin's own reads (groups, scans, counts) also apply its exclusions, while the shared lookups (`find_exact()`, `find_similar()`) don't, since the Guard has none. Before a copy goes to quarantine both files are hashed again (`files_still_identical()`), and a stored hash that turns out wrong is put right (`confirm_hash()`).
- Coming back from an earlier version (stored version below 1.3.0 after a move was done): rows for images that version wrote post meta for are deleted and the move runs again, so its newer results win.

`find_duplicates( $bytes, $sha256 )` reads the images with that size (file or original), hashes any that need it, and returns those that match. The size lookups have no `ORDER BY`, for the same reason as `attachment_id_for_file()`. `find_similar()` compares the file's visual hash with every stored one in PHP (about a third of a second for 25,000 images).

The move from post meta (1.3.0) runs in `move_fingerprints()` from `admin_init` (not AJAX) and the daily prune, and at the head of the scans, once an admin page has run `maybe_upgrade()` (so the 0.13 rename is done first): per 2,000 attachment IDs, one `INSERT IGNORE … SELECT` copies the range's meta into the table, then the range's old meta is deleted, and the cursor moves on. If the copy fails nothing is deleted and the range is tried again. An old size without a modified time becomes `stat` '' (read again). Until the move is done, `find_duplicates()` returns nothing. On the 25,600-image test site it takes about two seconds, and the exact and similar groups are the same before and after. Going back to 1.2 after the move means scanning again, never stale results.
