# Honeill Media Duplicate Manager: architecture

- **Last updated:** 2026-12-15 (version 0.15.0)
- **Standard:** workspace `docs/wordpress-plugin-standard.md` (naming, layout and help: §8 and workspace ADR 0013)
- **Public API and the list of everything a merge repoints:** [`README.md`](../README.md)

## Overview

```
 Scans (time-boxed steps, resumable)                 What they store per attachment (post meta)
 ───────────────────────────────────                 ──────────────────────────────────────────
 exact      SHA-256 of the file, by size first   ──▶  _honeill_mdm_sha256, _honeill_mdm_filesize
 similar    difference hash + colour signature   ──▶  _honeill_mdm_visual_hash, _visual_info, _visual_skipped
 thumbnails "-300x200" files registered as media ──▶  _honeill_mdm_variant_of
 survey     bytes on disk, and where it is used  ──▶  _honeill_mdm_bytes, _honeill_mdm_usage
 folders    every file in uploads, counted once  ──▶  option honeill_mdm_folders (totals, not file names)

 Groups (exact by hash, similar by fingerprint distance)  ──▶  cards: pick a master, tick copies
                                                                     │
                                                                     ▼
 Merge  ── build every URL a copy appears under (all sizes) ── rewrite posts, meta tables, options,
           blocks, ACF, Elementor, widgets ── check again that nothing still shows the copy ──
           Safe mode: keep the files   |   delete (or bin) the copies ── record history and undo journal
```

Every scan keeps what it found in post meta until it is started again. "Start again" under each scan is one handler, `Honeill_MDM::rescan()` (`includes/scan.php`), driven by the `RESCANS` map in `includes/core.php` (scan → its tab and its meta keys): it clears that scan's meta and lands back on the tab with the background scan already running. Scan results travel with the database, so a site copied from another one starts with the other site's results; that is what the button is for.

## Files

`honeill-media-duplicate-manager.php` holds the header, the version constant, the requires and the boot. `includes/core.php` declares `final class Honeill_MDM` with every constant and static property, `boot()`, the menu and the assets; the rest of its methods are in traits, one area per file:

| File | Trait | Area |
|---|---|---|
| `screen.php` | `Honeill_MDM_Screen` | the page, notices, tabs, Exact, Similar and Settings tabs, scan forms, skipped images |
| `cards.php` | `Honeill_MDM_Cards` | group cards, bulk bar, compare dialog, pagination |
| `scan.php` | `Honeill_MDM_Scan` | exact and similar scan steps |
| `settings.php` | `Honeill_MDM_Settings` | saving settings, dismissing groups |
| `ajax.php` | `Honeill_MDM_Ajax` | background merge and dismiss |
| `merge.php` | `Honeill_MDM_Merge` | merge, carry-over of alt text and captions, undo, history, Yoast |
| `usage.php` | `Honeill_MDM_Usage` | usage passes over the site's content |
| `replace.php` | `Honeill_MDM_Replace` | repointing posts and meta tables, resized files, ACF, Elementor, caches |
| `replace-values.php` | `Honeill_MDM_Replace_Values` | rewriting one value: strings, JSON, serialised data, blocks, ID lists, the URL map |
| `groups.php` | `Honeill_MDM_Groups` | finding exact and similar groups, keep priority |
| `thumbnails.php` | `Honeill_MDM_Thumbnails` | imported thumbnails |
| `overview.php` | `Honeill_MDM_Overview` | disk space, survey scans, the Overview tab, statistics |
| `unused.php` | `Honeill_MDM_Unused` | the Unused Media tab |
| `disk.php` | `Honeill_MDM_Disk` | the walk through the uploads folder, what each file is, and what the disk measurement notes besides sizes |
| `disk-screen.php` | `Honeill_MDM_Disk_Screen` | the Disk Usage tab: the folder check, its results, a folder's files, largest files, sizes no longer registered |
| `visual.php` | `Honeill_MDM_Visual` | fingerprints with GD or Imagick, distances |
| `library.php` | `Honeill_MDM_Library` | counting and listing images |
| `diagnostics.php` | `Honeill_MDM_Diagnostics` | the Diagnostics tab |
| `health.php` | `Honeill_MDM_Health` | Site Health test |
| `helpers.php` | `Honeill_MDM_Helpers` | settings getters, the 0.13 upgrade, nonce and request helpers |
| `privacy.php` | `Honeill_MDM_Privacy` | personal data export and erasure for the clean-up history |

Plus `help.php` (the Help tab), `deprecated.php` (names from before 0.14.0), `cli.php` (`wp honeill-mdm`), and the shared `upgrade.php`, `logger.php` and `telemetry.php`. The screen's CSS and JS are `assets/admin.css` and `assets/admin.js`.

`Honeill_MDM` stays one class because a merge shares state across everything it touches: the undo journal, the map of resized files, whether the run is counting or rewriting, which Elementor pages changed. Traits group its methods so no file is long; constants and static properties stay in the class (PHP 7.4 has no trait constants). The 0.14 split moved code without changing it: every method body was compared before and after.

## What is stored

| Where | Name | Notes |
|---|---|---|
| Post meta | `_honeill_mdm_sha256`, `_filesize`, `_visual_hash`, `_visual_info`, `_visual_skipped`, `_variant_of`, `_bytes`, `_usage` | Scan results, one set per attachment. Removed when an image is binned |
| Option | `honeill_mdm_visual_distance`, `_batch_size`, `_deep_usage`, `_delete_mode` | Settings (autoloaded) |
| Option | `honeill_mdm_ignored_signatures`, `_dismissed_sets` | Groups marked "Keep all" |
| Option | `honeill_mdm_space_freed`, `_cleanup_history`, `_undo`, `_usage_pass` | Totals, the last 100 clean-ups, the last 10 undo journals, the usage pass in progress |
| Option | `honeill_mdm_folders` | The uploads folder walk: where it has got to, the folders attachments are in, and files and bytes per top-level folder and kind. No file names |
| Option | `honeill_mdm_disk_extra`, `honeill_mdm_large_video` | What the disk measurement notes besides sizes (sizes no longer registered, originals beside scaled copies); the size over which a video is pointed out |
| Option | `honeill_mdm_version`, `honeill_mdm_upgraded` | The two upgrade markers (see below) |
| Option | `honeill_mdm_log_level`, `_log_db`, `_telemetry`, `_telemetry_counts`, `_telemetry_counts_list`, `_telemetry_counts_asked`, `_telemetry_forget`, `_install_id` | The shared logger and telemetry (`_counts_list` is which list of feature counts the site agreed to, `_counts_asked` the newest list it has answered about) |
| Table | `{prefix}honeill_mdm_log` | Diagnostics, 30 days and 1,000 rows |
| Transients | `honeill_mdm_overview`, `honeill_mdm_usage_{id}`, `honeill_mdm_message_{user}` | Caches and one-shot notices |
| Cron | `honeill_mdm_prune` (daily), `_telemetry_send`, `_telemetry_forget` | |

Nothing about visitors is stored. The clean-up history and undo records hold the user ID of the administrator who ran each one; WordPress's Export and Erase Personal Data tools cover them (`includes/privacy.php`).

## Safety

- Nothing is deleted without a tick and a confirmation. New installs start in Safe mode, which repoints and keeps every file.
- Counting usage is deliberately cautious (anything that might be a reference counts); rewriting only changes what is certainly a reference. A copy is checked again just before deletion and kept, with the reason shown, if anything may still show it.
- A merge records what it changed, so "Undo the last merge" can put references back while the copies still exist (Safe mode, or a media bin).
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
- **Read-only.** Nothing on the tab changes or deletes a file. A file not on record can still be linked from a page, which is why removing them waits for the quarantine (issue #32).

## Names and upgrades

Every code name uses the `honeill_mdm_` prefix (`Honeill_MDM…` / `HONEILL_MDM_`, `honeill-mdm-`, `honeillMdm`), as workspace ADR 0013 and standard §8.1 set out. It took two steps:

1. **0.13.0, generic `honeill_` names.** `Honeill_MDM::maybe_upgrade()` runs on admin pages, keyed on `honeill_mdm_version`: it moves settings and every attachment's scan meta to the plugin's own names, and gives a site that already used the plugin the old delete-mode default.
2. **0.14.0, long `honeill_media_duplicate_manager_` names.** `honeill_mdm_upgrade()` in `includes/upgrade.php` (the routine shared by all five plugins) runs at the top of the main file on every request, keyed on `honeill_mdm_upgraded`: it moves the diagnostics and usage statistics options, user meta and scheduled events, renames the diagnostics table, and makes sure the log level option exists and is autoloaded. Every step checks before it acts, so a second run changes nothing.

The same release renamed the CSS classes and data attributes from `honeill-…` to `honeill-mdm-…` (in the PHP, the stylesheet and the script together), and the main class from `Honeill_Media_Duplicate_Manager` to `Honeill_MDM`. `includes/deprecated.php` keeps the old class name (`class_alias`) and the old action and filter names working.

## Help

**Media → Honeill Media Duplicate Manager → Help** has six sections: Getting started, Settings explained (with the words the tabs use), Troubleshooting, Privacy and your data, For developers and Get help.

The shared telemetry file keeps its few layout styles and its one-line dismiss script inline, so it stays self-contained and identical across plugins. Everything else is in `assets/`.

## Testing

- `tests/run.php`: hashing and grouping (including 25,000 fingerprints for speed), every kind of reference rewrite, usage counting, merge messages, undo, the 0.13 upgrade, that every form and script action has a handler, and the Public API under both sets of names.
- `tests/upgrade.php`: the shared one-time upgrade, with its own WordPress stand-ins.
- `tests/telemetry.php`: the shared consent steps for usage statistics, with their own WordPress stand-ins: what is shared after each answer, and that a count added later waits for its own yes.
- CI: PHP 7.4 and 8.4 syntax, the tests, PHPCompatibility 7.4+, WordPress Plugin Check on the packaged build.
- Staging (haydeno6.sg-host.com) before each minor release: update over the previous version, scan, merge in Safe mode, undo, and check every handler rejects a missing nonce.
