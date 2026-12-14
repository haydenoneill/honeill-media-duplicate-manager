# Honeill Media Duplicate Manager

Find exact and visually similar duplicate images in your WordPress media library, choose which copy to keep, repoint every reference to it, and then (optionally) delete the copies.

[![WordPress.org](https://img.shields.io/wordpress/plugin/v/honeill-media-duplicate-manager?label=WordPress.org)](https://wordpress.org/plugins/honeill-media-duplicate-manager/)
![Requires WordPress 5.6+](https://img.shields.io/badge/WordPress-5.6%2B-21759b)
![Requires PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License GPLv2+](https://img.shields.io/badge/license-GPLv2%2B-blue)

**Install it from WordPress.org:** <https://wordpress.org/plugins/honeill-media-duplicate-manager/>

## What it does

- **Exact duplicates** are found by SHA-256 hash, so matches are byte-for-byte identical. Files are hashed again at merge time, and anything that has changed since the scan is skipped.
- **Similar images** are found with a perceptual visual hash (dHash), which catches compressed, resized or re-exported copies. Always review these by eye.
- **You choose** one master per group and tick only the copies to delete. You can also keep the whole group, or use **Safe mode** to repoint references without deleting anything. New installs start in Safe mode.
- **Nothing still in use is deleted.** Just before a copy is deleted it's checked again, and if anything may still show it (an ID in another plugin's field, an ACF field while ACF is off, another block), it's kept and the reason is shown.
- **Undo the last merge** while the copies still exist (Safe mode, or a site that keeps a media bin). With `MEDIA_TRASH` on, deleted copies go to the bin.
- **The master keeps the copy's alt text, caption and description** when it has none of its own. A master whose file is missing can't be chosen.
- **Bulk actions** merge or keep many groups at once, using the suggested master (the copy used on the site, then the highest resolution, then the oldest). Merges run in the background.
- **Imported thumbnails** (resized copies that an import registered as attachments of their own, such as `photo-300x200.jpg` with no metadata next to `photo.jpg`) are grouped under the original. Their records can be removed, keeping the files or deleting the ones nothing needs, and originals without metadata can have it regenerated.
- **Unused media** are found with the same checks a merge uses, listed largest first, and checked again just before deletion.
- **The Overview** shows disk usage, a running total of space freed, and what each category could free.
- **Low-detail images** (logos, icons, flat illustrations) must match in colour as well as shape, and every skipped image is listed with the reason.
- Scans run in batches. **Scan all remaining** keeps going on its own, and progress never drifts or stalls.
- **Built for big libraries.** The usage check reads every table once per 1,000 attachments and checks only the rows that mention one of them, instead of searching the site once per image. On a test library of 10,000 images and 5,000 posts it takes about 8 seconds (about two hours before 0.13), and the duplicate groups page opens in under a second (55 seconds before). Merges and thumbnail clean-ups run in 10-second steps that resume themselves.

## References it repoints

Every generated size (`-300x200`, etc.) and the original of a "scaled" upload are covered, in absolute, scheme-relative, root-relative and JSON-escaped URL forms:

- Image URLs and `wp-image-{ID}` classes in post content and in post, term and user meta and options. This includes page-builder data that stores URLs.
- Block editor image, cover, media & text and gallery blocks (their `id`, `mediaId` and `ids` attributes), and image IDs inside ACF blocks
- `[caption id="attachment_N"]` captions, and the Image and Gallery widgets
- `[gallery ids="…"]` shortcodes
- Featured images, WooCommerce product galleries and category images
- Site icon, site logo, custom logo and header image
- ACF image, gallery and file fields, including repeater and flexible content sub-fields and options pages
- Resized URLs that the image's metadata doesn't list (for example `-1440x945.jpg` from a size the theme no longer registers)
- Yoast SEO's stored social images (og:image and Twitter image)
- Elementor image, gallery and background widgets (`_elementor_data`), after which Elementor's generated CSS is cleared so it rebuilds
- Any stored `{"id": …, "url": …}` image object whose URL is the copy's own file (Elementor page settings and many other builders)
- Each resized copy goes to the master's same-named size, else its smallest size at least as big (same shape first), else its full image

Plain numbers are only changed where they are known to be image references. Prices, counts, settings and other shortcodes' `ids` are never touched.

Values that were serialised twice over (some sliders and builders do this) stay readable, and links to the same path on another website are left alone.

**Known limits:** IDs stored only as bare numbers inside other page builders' data are not rewritten, so those copies are kept rather than deleted; some builders also cache rendered output that needs regenerating. Test on staging, with a full backup, before merging on production.

## Usage

1. Go to **Media → Honeill Media Duplicate Manager** and measure disk usage on the Overview.
2. Run the Exact Duplicate scan to completion, then merge groups one at a time or in bulk.
3. Run the Similar Image scan and review matches manually.
4. Check Imported Thumbnails and Unused Media.

## Diagnostics

The Diagnostics tab keeps the plugin's own log in `{prefix}honeill_media_duplicate_manager_log`: Errors and Warnings by default, Info adds every scan batch and clean-up, Debug adds per-image detail and switches itself off after 24 hours. Entries are kept for 30 days (at most 1,000). Site Health reports missing image libraries and errors from the last 24 hours.

## Public API

These are stable and covered by `tests/run.php`. Anything not listed is internal.

| Name | Type | Notes |
| --- | --- | --- |
| `honeill_media_duplicate_manager_cleaned` | action | `($type, $count, $bytes)` after a clean-up; `$type` is `merge`, `repoint` (Safe mode), `unused` or `thumbnails` |
| `honeill_media_duplicate_manager_merged` | action | `($keep_id, $merged_ids, $references)` after copies are merged into `$keep_id` |
| `honeill_media_duplicate_manager_log_days` | filter | Days to keep diagnostics (default 30) |
| `honeill_media_duplicate_manager_log_max_rows` | filter | Most diagnostic rows to keep (default 1,000) |
| `Honeill_Media_Duplicate_Manager::cleanup_history()` | method | Latest 100 clean-ups, newest first |
| `Honeill_Media_Duplicate_Manager::cleanup_totals( $since )` | method | `count` (records removed), `bytes`, `runs` since a timestamp |
| `Honeill_Media_Duplicate_Manager::stats()` | method | Library and clean-up figures |
| `wp honeill-mdm stats` | WP-CLI | `--format=table\|json\|yaml` |
| `wp honeill-mdm diagnostics [clear]` | WP-CLI | `--limit`, `--format` |

## Naming

Since 0.13 every option, transient, post meta key, `admin-post`/AJAX action, nonce and HTML ID uses the plugin's own prefix (`honeill_mdm_`, `_honeill_mdm_`, `honeill-mdm-`), so nothing clashes with the other Honeill plugins. Sites upgrading from 0.12 or earlier have their settings and scan results moved over once, on the first admin page load; `uninstall.php` removes both the old and the new names. The script's localised object is `honeillMdm`.

## Usage statistics (opt-in)

Off by default, and nothing is sent until an administrator says yes. Then, once a week, the plugin sends its author basic site information: the plugin version, a random ID for the site, the site address, WordPress/PHP/database versions, language, whether it's a multisite, user/post/page/media counts, the web server's name (without its version), the theme name and the PHP memory limit. The site address can identify a person or business, so it's treated as personal data. Counts of what the plugin itself has done are a separate question with their own yes, and never include content. Opting out or deleting the plugin asks for the site's data to be erased, retrying for up to a day; anything left is deleted after 12 months without a report. Full details: the External services section of `readme.txt` and <https://plugin-telemetry.haydenoneill.co.uk/privacy>. The code is in `includes/telemetry.php`.

## Development

Logic checks that don't need WordPress run with `php tests/run.php` (CI runs them too). Git is the source of truth. Releasing: bump `Version:` in the plugin header, `Stable tag:` and the changelog in `readme.txt`, push to `main`, then run `wp-release`. It pushes a signed tag, and the release workflow verifies it, runs Plugin Check and deploys to [WordPress.org](https://plugins.svn.wordpress.org/honeill-media-duplicate-manager/). There is no build step: the plugin is plain PHP, CSS and JS.

```
honeill-media-duplicate-manager.php   main plugin file
includes/telemetry.php                opt-in usage statistics
includes/logger.php                   diagnostics log (shared design across the suite)
uninstall.php                         cleanup when the plugin is deleted
assets/admin.css, assets/admin.js     admin screen
readme.txt                            WordPress.org readme (changelog lives here)
tests/run.php                         logic checks (not shipped)
```

## Licence

GPLv2 or later. See [LICENSE](LICENSE).

**Disclaimer:** use at your own risk. Always keep a current backup of your database and uploads.
