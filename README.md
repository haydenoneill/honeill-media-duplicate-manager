# HONeill Media Duplicate Manager

Find exact and visually similar duplicate images in your WordPress media library, choose which copy to keep, repoint every reference to it, and then (optionally) delete the copies.

[![WordPress.org](https://img.shields.io/wordpress/plugin/v/honeill-media-duplicate-manager?label=WordPress.org)](https://wordpress.org/plugins/honeill-media-duplicate-manager/)
![Requires WordPress 5.6+](https://img.shields.io/badge/WordPress-5.6%2B-21759b)
![Requires PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License GPLv2+](https://img.shields.io/badge/license-GPLv2%2B-blue)

**Install it from WordPress.org:** <https://wordpress.org/plugins/honeill-media-duplicate-manager/>

This file is for developers. Site owners: the WordPress.org description and FAQs are in [`readme.txt`](readme.txt), and the plugin has a **Help** tab under **Media → HONeill Media Duplicate Manager**. How the plugin is put together is in [`docs/architecture.md`](docs/architecture.md).

## What it does

- **Exact duplicates** are found by SHA-256 hash, so matches are byte-for-byte identical. Files are hashed again at merge time, and anything that has changed since the scan is skipped.
- **Similar images** are found with a perceptual visual hash (dHash), which catches compressed, resized or re-exported copies. Always review these by eye.
- **Its companion, [HONeill Media Duplicate Guard](https://github.com/haydenoneill/honeill-media-duplicate-guard),** stops new duplicates at upload. Both read and write one shared fingerprint table, so each image is fingerprinted once; neither needs the other.
- **You choose** one master per group and tick only the copies to merge. You can also **Ignore** the whole group, or use **Safe mode** to repoint references without removing anything. New installs start in Safe mode.
- **Nothing still in use is removed.** Just before a copy is removed it's checked again, and if anything may still show it (an ID in a theme's or another plugin's settings, an ACF field while ACF is off, another block, a comment or a photo sent with a review, an address written in a way that can't be moved), it's kept and the reason is shown.
- **Nothing is deleted at once.** Whatever the plugin removes goes to a **quarantine**: the files move to a private folder and wait there (30 days unless changed in Settings) before they are deleted for good.
- **The Clean-up Log** lists every merge and removal: what was kept, what was removed with its files and sizes, and every value that was rewritten, old beside new. Any clean-up, or a whole bulk run, can be **undone** while its files are in quarantine: files back where they were, the attachment back with the same ID, and each reference (and any alt text or caption the master took over) put back unless it has been changed since. It works when the master itself has been deleted meanwhile, and a copy whose master has gone is never deleted for good by itself. The log downloads as a CSV file.
- **Preview** shows what a merge would rewrite and which files it would move, without changing anything. On a live site the screen says so and suggests a staging copy.
- **The master keeps the copy's alt text, caption and description** when it has none of its own. A master whose file is missing can't be chosen.
- **Bulk actions** merge or keep many groups at once, using the suggested master (the copy used on the site, then the highest resolution, then the oldest). Merges run in the background.
- **Imported thumbnails** (resized copies that an import registered as attachments of their own, such as `photo-300x200.jpg` with no metadata next to `photo.jpg`) are grouped under the original. Their records can be removed, keeping the files or moving the ones nothing needs to quarantine, and originals without metadata can have it regenerated.
- **Unused media** are found with the same checks a merge uses, listed largest first, and checked again just before they go to quarantine.
- **The Overview** shows disk usage, a running total of space freed, and what each category could free.
- **Disk Usage** walks the whole uploads folder and counts every file once: a total to check against the host's figure, a breakdown by folder, and the files the media library has no record of (resized copies an image's details don't list, WebP and AVIF copies made by other plugins, media with no attachment). It also lists the largest files, the sizes the site no longer registers and the originals kept beside scaled copies. Checking is read-only. **Remove what was found** then moves one kind of leftover file to quarantine, after looking each file up in the site's content: links to an image's leftover file are moved to a size the image still has, and a file with no attachment is left alone if anything links to it.
- **Background runs.** A scan, or "Merge all", can be handed to the server: it carries on with the tab closed (on WP-Cron), can be paused or cancelled, and passes over a step that fails. **Exclusions** in Settings leave folders, file types and attachment IDs out of everything.
- **Out-of-date results are noticed.** A file whose size or modified time has changed since it was scanned is scanned again, and the screen says when the stored results came with a copy of another site.
- **Other addresses, and other plugins' copies.** Links written with a staging or temporary address can be treated as the site's own, and the WebP and AVIF copies optimisation plugins make go to quarantine with their image.
- **Search and filters** on every list of results, one dialog for every question, and one word per action: Merge, Delete, Ignore.
- **Low-detail images** (logos, icons, flat illustrations) must match in colour as well as shape, and every skipped image is listed with the reason.
- Scans run in batches. **Scan all remaining** keeps going on its own, and progress never drifts or stalls. Every scan, and the Overview's disk usage measurement, has a **start again** button for when its stored results are out of date (a restored backup, or a site copied from another one).
- **Built for big libraries.** The usage check reads every table once per 1,000 attachments and checks only the rows that mention one of them, instead of searching the site once per image. On a test library of 10,000 images and 5,000 posts it takes about 8 seconds (about two hours before 0.13), and the duplicate groups page opens in under a second (55 seconds before). Merges and thumbnail clean-ups run in 10-second steps that resume themselves.

## Using it

1. Go to **Media → HONeill Media Duplicate Manager** and measure disk usage on the Overview.
2. Run the Exact Duplicate scan to completion, then merge groups one at a time or in bulk.
3. Run the Similar Image scan and review matches manually.
4. Check Imported Thumbnails and Unused Media.
5. Check the whole uploads folder on Disk Usage, and remove what it found.
6. Check the site. Anything wrong: **Undo** on the Clean-up Log. The quarantine empties itself when its time is up.

From code, listen for a finished merge or read the figures (the full list is under Public API):

```php
add_action( 'honeill_mdm_merged', function ( $keep_id, $merged_ids, $references ) {
    // purge your CDN, or clear a cache keyed on attachment IDs
}, 10, 3 );

$stats = Honeill_MDM::stats();
```

## References it repoints

Every generated size (`-300x200`, etc.) and the original of a "scaled" upload are covered, in absolute, scheme-relative, root-relative and JSON-escaped URL forms:

- Image URLs and `wp-image-{ID}` classes in post content, excerpts (WooCommerce's short descriptions), category and tag descriptions, and in post, term and user meta and options. This includes page-builder data that stores URLs.
- Block editor image, cover, media & text and gallery blocks (their `id`, `mediaId` and `ids` attributes), and image IDs inside ACF blocks
- `[caption id="attachment_N"]` captions, and the Image and Gallery widgets
- `[gallery]` shortcodes (`ids`, `include` and `exclude`). In any list only the copy's number changes: order, spaces, quotes and repeats stay
- Featured images, WooCommerce product galleries and category images
- Site icon, site logo, custom logo and header image
- ACF image, gallery and file fields, including repeater and flexible content sub-fields and options pages
- Resized URLs that the image's metadata doesn't list (for example `-1440x945.jpg` from a size the theme no longer registers)
- Yoast SEO's stored social images (og:image and Twitter image)
- Elementor image, gallery and background widgets (`_elementor_data`), after which Elementor's generated CSS is cleared so it rebuilds
- Any stored `{"id": …, "url": …}` image object whose URL is the copy's own file (Elementor page settings and many other builders)
- Each resized copy goes to the master's same-named size, else its smallest size at least as big (same shape first), else its full image

An address is moved in every form it is commonly stored in: with or without a scheme or host, with JSON's escaped slashes, percent-encoded (in capitals or small letters), or encoded whole inside another link; on this site's own host names and those listed in Settings. What only starts or ends with one is left alone and keeps the copy: a longer file name (`photo.jpg.zip`, `photo.jpg.webp`), a page in a web archive (`…/web/2019/https://example.com/…`).

Attachments that share one file (WPML and Polylang make one per language) are not duplicates of each other: they are left out of the groups and a merge refuses to remove one, whichever way it is asked for. Nor is a copy ever merged into an image in another language.

Plain numbers are only changed where they are known to be image references. Prices, counts, settings and other shortcodes' `ids` are never touched.

Values that were serialised twice over (some sliders and builders do this) stay readable, and links to the same path on another website are left alone.

**Known limits:** an image that something refers to only by its number is not moved. Where the number can be recognised (a block, a shortcode's image attribute, or a field, setting or widget with a name like `image`, `logo` or `gallery`, at any depth) the copy is kept rather than deleted; under a name that says nothing (`item`, `src` on its own) it can't be, so check pages made with such a builder. A value that can't be read, searched to its end or written back exactly (damaged serialised data, serialised data inside other text, some plugins' objects, a very large block) is left as it is, and its copies are kept. A `[gallery]` that names no images shows those attached to its post, so a copy attached there is kept. Links with another address (an old domain, or with and without `www.`) are not moved until it is listed in Settings, and keep the copy. Comments and their fields are looked at but never changed, so an image used there keeps its copy. A link to a copy's attachment page (not its file) is neither moved nor counted. Files used only by a theme's code, a stylesheet, a plugin's own tables or a setting that holds a file's name without its folder can't be seen. Some builders also cache rendered output that needs regenerating. Test on staging, with a full backup, before merging on production.

## Public API

These are stable and covered by `tests/run.php`. Anything not listed is internal.

| Name | Type | Notes |
| --- | --- | --- |
| `honeill_mdm_cleaned` | action | `($type, $count, $bytes)` after a clean-up; `$type` is `merge`, `repoint` (Safe mode), `unused`, `thumbnails` or `disk` (since 0.16.0). `$bytes` is what went to quarantine: the space is freed when the quarantine is emptied |
| `honeill_mdm_merged` | action | `($keep_id, $merged_ids, $references)` after copies are merged into `$keep_id`. Since 0.16.0 a merged attachment is in quarantine (status `trash`, files moved away), not deleted, and may come back if the merge is undone |
| `honeill_mdm_log_days` | filter | Days to keep diagnostics (default 30) |
| `honeill_mdm_log_max_rows` | filter | Most diagnostic rows to keep (default 1,000) |
| `honeill_mdm_telemetry_metrics` | filter | The feature counts sent with usage statistics, when shared |
| `Honeill_MDM::cleanup_history()` | method | Latest 100 clean-ups, newest first |
| `Honeill_MDM::cleanup_totals( $since )` | method | `count` (records removed), `bytes`, `runs` since a timestamp, from the Clean-up Log (undone clean-ups left out; a Merge all or bulk action is one run) |
| `Honeill_MDM::stats()` | method | Library and clean-up figures |
| `Honeill_MDM::admin_url( $tab )` | method | The plugin screen's address at one of its tabs |
| `Honeill_MDM::find_duplicates( $bytes, $sha256 )` | method | Attachment IDs of images in the library (not in the bin or quarantine) whose file, or the original WordPress kept beside a scaled-down image, has this size and SHA-256 hash. Used by HONeill Media Duplicate Guard (since 1.2.0). Since 1.3.0 it reads the fingerprint table the two plugins share, and returns nothing until the scan results from before 1.3.0 have moved into it |
| `Honeill_MDM::fingerprint_step( $seconds )` | method | Fingerprints images that have no fingerprint yet for up to `$seconds` (moving the scan results from before 1.3.0 first); returns `done` and `left`. Run it until `left` is 0 (since 1.2.0) |
| `HONEILL_MDM_VERSION` | constant | The running version (also `Honeill_MDM::VERSION`) |
| `wp honeill-mdm stats` | WP-CLI | `--format=table\|json\|yaml` |
| `wp honeill-mdm report` | WP-CLI | What the scans found and what could be merged. `--format` |
| `wp honeill-mdm scan` | WP-CLI | Runs scans to the end: `--exact`, `--similar`, `--thumbnails`, `--disk`, `--usage`, `--folders` (default exact and similar), `--restart` |
| `wp honeill-mdm merge --exact` | WP-CLI | Merges every exact group into its suggested master, following the plugin's setting. `--dry-run`, `--yes` |
| `wp honeill-mdm diagnostics [clear]` | WP-CLI | `--limit`, `--format` |

### Names from before 0.14.0

| Was | Now | While the old name is in use |
| --- | --- | --- |
| `Honeill_Media_Duplicate_Manager::stats()`, `::cleanup_history()`, `::cleanup_totals()` | `Honeill_MDM::…` | The old class name is an alias of the new one |
| `add_action( 'honeill_media_duplicate_manager_merged', … )`, `…_cleaned` | `honeill_mdm_merged`, `honeill_mdm_cleaned` | Still run; WordPress logs a deprecation notice when `WP_DEBUG` is on |
| `add_filter( 'honeill_media_duplicate_manager_log_days', … )`, `…_log_max_rows`, `…_telemetry_metrics` | the same name with `honeill_mdm_` | Still run, with the same notice |

These are **deprecated**: use the new names in new code. They will only be removed in a major release. Unchanged, because they are addresses or stored content: the screen (`upload.php?page=honeill-media-duplicate-manager`), the text domain and `wp honeill-mdm`.

## Naming and layout

Every HONeill plugin follows the same standard (workspace `docs/wordpress-plugin-standard.md` §8):

- **One prefix:** `honeill_mdm_` for options, transients, hooks, cron, `admin-post`/AJAX actions and nonces (`_honeill_mdm_` for post meta). The fingerprint table and its option are named `honeill_media_` because HONeill Media Duplicate Guard shares them; `Honeill_MDM…` / `HONEILL_MDM_` for classes and constants; `honeill-mdm-` for CSS classes, HTML ids, data attributes and handles; `honeillMdm` for the script's localised object.
- **Two upgrades got it there.** 0.13 moved settings and scan results away from generic `honeill_` names, once, on the first admin page load or with the daily task (`Honeill_MDM::maybe_upgrade()`). 0.14 moved the diagnostics table, usage statistics choice and scheduled clean-up from `honeill_media_duplicate_manager_` names, once per site, on the first request (`includes/upgrade.php`, the routine shared by every HONeill plugin). `uninstall.php` removes every generation of names.
- **Layout:** a short main file; `includes/core.php` is the `Honeill_MDM` class, and its methods live in one trait per area. Admin CSS and JS are in `assets/`.

The file-by-file map is in [`docs/architecture.md`](docs/architecture.md).

## Diagnostics

The Diagnostics tab keeps the plugin's own log in `{prefix}honeill_mdm_log`: Errors and Warnings by default, Info adds every scan batch and clean-up, Debug adds per-image detail and switches itself off after 24 hours. Entries are kept for 30 days (at most 1,000). Site Health reports missing image libraries and errors from the last 24 hours.

The `cli_…` methods on `Honeill_MDM` are for the plugin's own WP-CLI commands and are not part of the Public API.

## Privacy

Nothing about visitors is stored, and nothing leaves the site apart from the opt-in usage statistics below. The clean-up history, the Clean-up Log and the record of the last background run hold the user ID of the administrator who ran each one, so the plugin works with WordPress's privacy tools: suggested policy text, personal data export and erasure (`includes/privacy.php`; the entry is kept and the ID removed). A year after a clean-up that can no longer be undone, the ID and the pieces of text it changed go by themselves.

## Usage statistics (opt-in)

Off by default, and nothing is sent until an administrator says yes. Then, once a week, the plugin sends its author a short technical report: the plugin version, a random ID for the site, WordPress/PHP/database versions, language, whether it's a multisite or a test site, post and media counts, the web server's name (without its version) and the PHP memory limit. Neither the report nor the request's headers say which site it is. Counts of what the plugin itself has done are a separate question with their own yes, and never include content. When a version adds to those counts, a site that already agreed is asked again, with the addition named, and sends it only after a yes. Opting out asks for what was sent to be erased, retrying for up to a day; deleting the plugin asks once. Anything left is deleted after 12 months without a report. Full details: the External services section of `readme.txt`, the [privacy policy](https://plugin-telemetry.haydenoneill.co.uk/privacy?utm_source=honeill-media-duplicate-manager&utm_medium=github&utm_campaign=usage-statistics) and [terms](https://plugin-telemetry.haydenoneill.co.uk/terms?utm_source=honeill-media-duplicate-manager&utm_medium=github&utm_campaign=usage-statistics). The code is in `includes/telemetry.php`.

## Development

`tests/check.sh` runs every check CI runs except WordPress's Plugin Check, in one command, and stops at the first that fails:

- PHP syntax, and the logic, Public API and upgrade checks that don't need WordPress (`php tests/run.php`).
- PHPCompatibility from PHP 7.4 up, WordPress's security, database, translation and API checks (`.phpcs.xml.dist`) and PHPStan (`phpstan.neon.dist`), with the tools pinned in `tests/tools`.
- Guards on what this repository holds and what the plugin ships: the package has to be exactly the files in `tests/ships.txt`, and the version the same everywhere (`tests/guards.sh`).
- Browser tests of the plugin as it ships, on a real WordPress (`tests/e2e`): activation, the main journeys, accessibility and keyboard use of every screen, also in a window 320 pixels wide, who may do what, and a clean uninstall. The journeys upload real images, and compare everything the site stores and every file in its uploads folder before and after each merge, removal and undo.

`tests/check.sh --quick` leaves the browser tests out, and `tests/check.sh --help` lists the checks. It needs Git, PHP 7.4 or newer and Composer; the browser tests also need PHP's GD or Imagick extension (WordPress makes the smaller sizes of each upload with it), Node 22.12 or newer with pnpm, and a MySQL or MariaDB server that is running. They look for it at `127.0.0.1:3306` and sign in as `root` with no password unless `WP_DB_HOST`, `WP_DB_USER` and `WP_DB_PASSWORD` say otherwise, build a throwaway WordPress in `~/.cache/honeill-e2e`, and use a database of their own. The first run installs the pinned tools into `tests/tools/vendor` and `tests/e2e/node_modules`. None of this ships.

Git is the source of truth. Releasing: bump `Version:` in the plugin header, `Stable tag:` and the changelog in `readme.txt`, push to `main`, then run `wp-release`. It pushes a signed tag, and the release workflow verifies it, runs the same checks as CI and deploys to [WordPress.org](https://plugins.svn.wordpress.org/honeill-media-duplicate-manager/). There is no build step: the plugin is plain PHP, CSS and JS.

`Honeill_MDM` is one class because a merge shares state across everything it touches (the log entry being written, the URL map, which Elementor pages changed). The 0.14 split moved its methods into traits without changing them.

## Security

Please report a vulnerability privately: see [SECURITY.md](SECURITY.md).

## Licence

GPLv2 or later. See [LICENSE](LICENSE).

You're free to change it and pass it on. If you publish a changed copy, please give it a name of its own, and take out the usage statistics (`includes/telemetry.php`) or point them at a service and a privacy policy of your own: as they are, they come to me.

**Disclaimer:** provided as is, with no warranty (see the licence). It removes files, so back up your database and uploads first and try it on a staging site.
