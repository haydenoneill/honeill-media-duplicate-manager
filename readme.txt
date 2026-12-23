=== Honeill Media Duplicate Manager ===
Contributors: honeill
Tags: media, duplicates, images, media library, cleanup
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find exact and visually similar duplicate images, repoint references to the copy you keep, then move the rest to a quarantine you can undo from.

== Description ==

Media Duplicate Manager helps you clean up large WordPress media libraries. It finds duplicate images, lets you choose which copy to keep, repoints the references it can find to that image, and then (optionally) moves the duplicates to a quarantine, where they wait 30 days before they are deleted for good.

It works in four ways:

* **Exact duplicates** are detected with a SHA-256 hash, so matches are byte-for-byte identical files.
* **Similar images** are detected with a lightweight perceptual visual hash — useful for compressed, resized, or re-exported versions of the same picture, sorted into "different format", "different size" and other similar images.
* **Imported thumbnails** are resized copies that an import added to the media library as attachments of their own. They are grouped under their original and can be removed in one go.
* **Unused media** lists attachments with no references found, so you can review them before removing them.

An **Overview** page shows the library's disk usage and how much each of these could free.

A **Disk Usage** page goes through the whole uploads folder and counts every file once. It gives a total you can check against your host's figure, a breakdown by folder, and the files the media library has no record of: leftover resized copies, WebP and AVIF copies made by optimisation plugins, and media with no attachment. It also lists your largest files and the image sizes your site no longer uses. Checking changes nothing. From the same page you can then remove what it found: leftover resized copies, files of sizes no longer registered, originals kept beside scaled copies and media with no attachment. Each file is looked up in your site's content first, and links to an image's leftover file are moved to a size the image still has.

A **Clean-up Log** page lists every merge and removal: what was kept, what was removed, and every page, field and setting that was changed, with what it was changed from and to. Anything removed waits in **quarantine** first (a private folder, 30 days unless you change it), and until its time is up the log can **undo** the clean-up: the files go back where they were, the attachment comes back with the same ID, and each reference is put back unless it has been edited since. A whole bulk run can be undone at once, and the log downloads as a CSV file.

On a big library a scan, or **Merge all**, can **carry on in the background** with the tab closed, and be paused or cancelled; its panel shows how far it has got and how much space it has moved. **Settings** can leave folders, file types and single attachments out of everything. Results can be **searched and filtered** by file name, folder, type, use and size. And `wp honeill-mdm` can scan, report and merge exact duplicates from the command line.

Three words mean the same thing on every screen: **Merge** (keep one image, repoint references to it, remove the copies), **Delete** (remove files nothing uses) and **Ignore** (not duplicates: stop showing the group).

You stay in control of every deletion:

* Pick one **master** to keep per group (the suggested master is the copy used on the site, then the highest resolution, then the oldest).
* Tick only the copies you want merged — leave the rest and they are kept untouched.
* **Preview** a merge first: every value it would rewrite, old beside new, and every file it would move.
* "Ignore" hides a group you have decided are not duplicates, and it stays hidden through re-scans.
* Merge one group at a time, tick several, or merge every exact group using the suggested masters.
* A confirmation dialog shows how many files will be affected before anything is removed.
* **Safe mode** (the default on new installs) repoints references without removing anything.
* Just before a copy is removed it is checked again; if anything may still show it, it is kept and the reason is shown.
* Nothing is deleted straight away. Removed copies go to **quarantine**, and any clean-up can be **undone** from the Clean-up Log until they are deleted for good.
* On a live site the screen says so, and suggests trying on a staging copy first.
* The master keeps the copy's alt text, caption and description when it has none of its own.

Before removing a copy, the plugin repoints common references, including every generated image size (`-300x200`, etc., each moved to the master's same size, or its nearest larger one) and the original of a "scaled" upload: image URLs and `wp-image-{ID}` classes in post content and in post/term/user meta and options, block editor image, cover, media & text and gallery blocks, image IDs in ACF blocks, captions, the Image and Gallery widgets, gallery shortcodes, featured images, WooCommerce product galleries and category images, the site icon, site logo, custom logo and header image, ACF image, gallery and file fields (including repeater and flexible content sub-fields, and options pages), and Elementor image, gallery and background widgets (Elementor's generated CSS is rebuilt afterwards). Plain numbers are only ever changed where they are known to be image references, so prices, counts and other settings are never touched.

It is built for big libraries: the usage check reads your site once for every thousand images rather than once per image, and long merges and clean-ups run in short steps that carry on by themselves, so they stay inside your server's time limits.

**Stop new duplicates too.** Its companion plugin, [Honeill Media Duplicate Guard](https://wordpress.org/plugins/honeill-media-duplicate-guard/), checks every image as it is uploaded and offers the one already in the media library instead. With both installed they share one set of fingerprints, so no image is fingerprinted twice. Each works on its own.

**Always test on a staging site with a full database and uploads backup before removing anything on a live site.** Reference replacement is best-effort; some page builders store image IDs as plain numbers inside their own data, so copies they use are kept rather than removed, and some cache their own rendered output and may need a manual refresh.

**Disclaimer:** You use this plugin entirely at your own risk. Always keep a current backup of your database and uploads, and double-check your site before and after merging. The author accepts no responsibility or liability for any data loss or site issues.

**An example**

A photographer's site has 9,000 images after three redesigns and two imports, and backups have become slow. The Overview tab shows 2.1 GB of exact copies. One scan and one "merge every group" later, in Safe mode, every page shows the same pictures from one copy each; after checking the site, the copies go to quarantine, and a month later, with nothing missing, they are deleted and the space comes back.

== How to use it ==

1. Take a full backup of your database and uploads.
2. Go to **Media → Honeill Media Duplicate Manager**. On the **Overview** tab, click **Measure all** to see how much space your images use and what could be freed.
3. On **Exact Duplicates**, click **Scan all remaining** (or **Carry on in the background** on a big library). In each group, check the suggested master (the copy to keep), tick the copies to merge, click **Preview** to see what would change, then **Merge ticked copies**.
4. New installs are in **Safe mode**: pages are moved to the master and no file is removed. When you're happy, choose quarantine in **Settings** and merge again: the copies leave the library and are deleted for good 30 days later. Until then, **Undo** on the **Clean-up Log** tab puts everything back.
5. Then try **Similar Images** (always check these by eye), **Imported Thumbnails** and **Unused Media**.
6. On **Disk Usage**, click **Check the whole uploads folder** to see what is really in the folder, including files the media library doesn't know about. **Delete what was found** then moves leftover files to quarantine.

Every setting is explained on the plugin's **Help** tab, along with fixes for the common problems.

== For developers ==

Two actions run after a merge and after any clean-up (`honeill_mdm_merged`, `honeill_mdm_cleaned`), the clean-up history and totals can be read from PHP, and `wp honeill-mdm` can scan, report, merge every exact group and show diagnostics from WP-CLI. The Help tab has the list.

Names from before version 0.14.0 (`honeill_media_duplicate_manager_…` and the `Honeill_Media_Duplicate_Manager` class) still work and are deprecated.

== External services ==

* **Service:** Honeill plugin usage statistics (`https://plugin-telemetry.haydenoneill.co.uk/api/v1/report` and `/api/v1/forget`), run by the plugin's author.
* **Only if you opt in.** Honeill Media Duplicate Manager sends nothing until an administrator clicks "Allow" on the one-time notice (or turns it on in the plugin settings). It is off by default and can be turned off at any time.
* **When it connects:** once shortly after you opt in, then once a week. When you opt out or delete the plugin, it asks for your site's data to be erased, and keeps asking for up to a day if the request fails; anything not erased that way is deleted automatically after 12 months without a report.
* **What is sent:** the plugin name and version, a random ID created for your site, your site address, WordPress/PHP/database versions, site language, whether it is a multisite, the number of users, published posts, published pages and media items, the web server type (for example Apache or nginx, without its version), the active theme's name and the PHP memory limit. Your site address can identify you or your business, so it is treated as personal data; no content, passwords or anything about your visitors is sent.
* **Feature counts, only with a separate yes (asked as its own question after you allow usage statistics):** how many images were scanned, how many clean-ups ran, how many media items were removed and how much space was freed in the past 30 days and in total, the delete mode and the server's image library. Never file names, image addresses or who ran a clean-up. From 0.18.0 there is one more: whether anything on the site still uses the names this plugin's actions and filters had before 0.14.0 (yes or no, never which or how often), so the old names are only retired once nobody relies on them. Sites that agreed to usage statistics before feature counts existed are asked again, and send none unless they agree. Whenever a count is added, sites that already share feature counts are asked again with the new one named, and send it only if they agree.
* **Privacy policy:** https://plugin-telemetry.haydenoneill.co.uk/privacy?utm_source=honeill-media-duplicate-manager&utm_medium=wordpress-org&utm_campaign=usage-statistics
* **Terms of use:** https://plugin-telemetry.haydenoneill.co.uk/terms?utm_source=honeill-media-duplicate-manager&utm_medium=wordpress-org&utm_campaign=usage-statistics

== Installation ==

1. In your WordPress dashboard, go to **Plugins → Add New**, search for "Honeill Media Duplicate Manager", then click **Install Now** and **Activate**.
2. Go to **Media → Honeill Media Duplicate Manager** and follow "How to use it" above, or the Getting started steps on the plugin's Help tab.

== Frequently Asked Questions ==

= Will removing a duplicate break images on my pages? =

It shouldn't. Before removing a copy, the plugin points everything it can find that used it at the copy you keep: images in posts and blocks (including ACF blocks), featured images, galleries, image and gallery widgets, WooCommerce, ACF fields, captions, the site logo and icon, and every resized version. If something may still show the copy that it can't move automatically, such as another plugin's custom field or an ACF field while ACF is switched off, the copy is kept and the merge tells you. Some page builders keep their own copy of a page and may need refreshing, so try it on a staging site and take a backup first.

= Can I undo a merge? =

Yes. Every merge and removal is listed on the Clean-up Log tab with an Undo button. Undo brings back what was removed, with the same attachment ID and files in the same place, and puts back every reference that was moved; anything edited since is left as it is, and the log says which. It works while what was removed is still in quarantine: 30 days unless you change it in Settings. After that the files have been deleted for good and only a backup can bring them back.

= What happens to alt text and captions? =

If the image you keep has no alt text, caption or description, it takes them from the copy, so pages that showed the copy don't lose them.

= Does it delete anything automatically? =

No. Nothing is removed unless you tick it and confirm, and new installs start in Safe mode, which never removes files. What you do remove waits in quarantine, and is only deleted for good when its time there is up. You can keep every version in a group, or just some.

= Which images can it compare visually? =

JPEG, PNG, GIF and WebP, plus AVIF and BMP where your server supports them. SVGs and other files are still checked for exact copies, but not compared visually; the Similar Images tab lists anything it skipped and why.

= How long does a scan take? =

Usually seconds to a few minutes, even for thousands of images. In testing, a library of 10,000 images and 5,000 posts took under a minute for each scan and about 10 seconds for the usage check. The first scan reads every image; after that, only new images are checked. The page shows progress as it goes, and you can stop it at any time.

= Will a big merge time out? =

No. Merges and thumbnail clean-ups work in steps of about 10 seconds and carry on by themselves until they're done, so they stay well inside a 30-second server time limit. Keep the page open while it runs. A merge that took several steps is still undone in one go.

= Does it work with Elementor? =

Yes. Images used in Elementor's image, gallery and background widgets are moved to the image you keep, at the same size, and Elementor's stored CSS is cleared so it's rebuilt with the new image on the next visit. Other page builders that store an image's address are covered too; if one stores only a number the plugin can't safely change, the copy is kept rather than deleted, and the merge tells you.

= I ignored a group by mistake. How do I get it back? =

Open the Settings tab and choose "Show ignored groups again".

= Why doesn't the plugin's disk figure match my host's? =

The Overview adds up the files that belong to your attachments. Your host counts everything in the uploads folder, and usually the rest of the site and the database too. The Disk Usage tab counts every file in the uploads folder once, so compare that with your host's figure for the same folder. It also shows what the difference is made of: resized copies left behind by old image sizes, WebP and AVIF copies made by optimisation plugins, media with no attachment, and other plugins' folders.

= Does the Disk Usage tab remove anything? =

Not unless you ask. Checking the folder only reads and reports. "Delete what was found" then moves the kind of leftover file you choose to quarantine, after looking each one up in your site's content: a link to an image's leftover file is moved to a size the image still has, and a file with no attachment is left alone if anything links to it. A theme file or stylesheet can also use a file, and the plugin can't see that, so check your site afterwards. The Clean-up Log can put any of it back.

= Do I have to keep the tab open? =

No. "Carry on in the background" under a scan, and "Merge all" on the Exact Duplicates tab, are run by the server. With the tab open they run at full speed; with it closed they move on whenever your site is visited or its scheduled tasks run, so on a quiet site they are slower. A panel at the top of every tab shows where the run has got to, with Pause and Cancel.

= Can I make it leave some files alone? =

Yes. Settings has three lists: folders inside the uploads folder, file types, and attachment IDs. Anything on them is left out of the duplicate scans, Imported Thumbnails and Unused Media, and is never merged or deleted.

= I copied my site to staging and the results look wrong =

Scan results are stored with the site's content, so a copy brings them along, describing the other site's files. The plugin notices when the address or uploads folder is not the one the results were made on, says so, and offers to clear them and start again. A file whose size or date has changed since it was scanned is scanned again by itself.

= Some copies are kept because of links to an old address =

If your content still has links written with a staging or temporary address, add that address under Settings → "Other addresses this site has had". Those links then count as the site's own, and a merge repoints them. Links to any other website are never changed.

= Can it stop duplicates being uploaded in the first place? =

Not by itself: this plugin cleans up what is already there. Its companion, Honeill Media Duplicate Guard, checks each image as it is uploaded and offers the existing copy instead. They share their fingerprints, so installing both costs no extra scanning.

= Can I use it from the command line? =

Yes: `wp honeill-mdm scan`, `wp honeill-mdm report` and `wp honeill-mdm merge --exact --yes` (add `--dry-run` to see what it would do). A merge from the command line follows the same setting as one from the screen, and is in the Clean-up Log, where it can be undone.

= Where do removed files go? =

To quarantine: a folder inside your uploads folder with a name that can't be guessed, closed to browsers where the server allows it. The attachment itself goes to WordPress's bin, so its ID and details are kept. Nothing on your site can show a quarantined file, so anything that still pointed at one shows up as a missing image while it can still be put back.

= Why hasn't my disk got any emptier? =

Files in quarantine still take up space. It is freed when their time is up (a daily task does this), or straight away with "Delete everything in quarantine for good now" on the Clean-up Log tab.

= What happens to the quarantine if I delete the plugin? =

Deleting the plugin deletes whatever is still in quarantine for good, along with the log. Undo anything you want to keep first.

= Can I see what's been cleaned up? =

Yes. The Clean-up Log tab lists every one: when it happened, who ran it, what was kept and removed, and every page, field and setting that was changed. It can be searched by file name and downloaded as a CSV file. The Overview tab has the totals.

= Something didn't work. Where do I look? =

The Diagnostics tab. It records problems by default, such as images that couldn't be read or copies WordPress refused to delete, and you can switch on more detail for 24 hours while you look into it. "Copy for support" gives you everything as plain text. Site Health also flags problems from the last 24 hours.

= Where do I find help? =

On the Help tab under Media → Honeill Media Duplicate Manager: getting started, every setting explained, and fixes for common problems. If you're still stuck, ask on the plugin's support forum on WordPress.org.

== Screenshots ==

1. The Overview: how the plugin works, how much space your attachments take and what each kind of clean-up could free.
2. Exact Duplicates: groups of identical files with a suggested master, a tick box for each copy and "Merge all".
3. Similar Images: resized and re-saved versions of the same picture, grouped so you can check them by eye.
4. Imported Thumbnails: resized copies that an import added to the media library as attachments of their own, grouped under their original.
5. Unused Media: attachments nothing on the site refers to, with search and filters.
6. Disk Usage: what is really in the uploads folder, folder by folder, including files the media library has no record of.
7. Clean-up Log: everything that was merged or removed, held in quarantine with Undo until it is deleted for good.
8. Settings: scanning, the folders and file types to leave out, what a merge does with the copies, and your data.
9. Help: getting started, every setting explained, troubleshooting, privacy and notes for developers.

== Changelog ==

= 1.3.3 =
* The External services section now links to the terms of use as well as the privacy policy. Links to the usage statistics pages say which plugin they came from. No other changes.

= 1.3.2 =
* The description, FAQ and Help tab now point to Honeill Media Duplicate Guard, the companion plugin that stops duplicates being uploaded. No code changes.

= 1.3.1 =
* Fixed: a finished "Merge all" was described by today's Safe mode setting rather than the one it ran with, so a Safe mode run could say copies had gone to quarantine after the setting was changed. Nothing was moved; only the wording was wrong.
* Fixed: undoing a merge no longer asks you to run the scans again; the restored copy is back in its groups straight away. Undoing an unused media or imported thumbnails clean-up says which check to run again.
* Settings now says where scan results are kept since 1.3.0.

= 1.3.0 =
* Changed: fingerprints (file sizes, hashes and visual fingerprints) now live in their own database table, which Honeill Media Duplicate Guard shares, instead of thousands of post meta rows. The first admin page load after updating moves them across (a couple of seconds on a site with 25,000 images); the scans don't need running again.
* Fixed: which copies show in a similar group with very many copies could change from one page load to the next; the oldest now always show first.
* If you go back to 1.2, run the exact and similar scans again.

= 1.2.0 =
* New: every image is fingerprinted as it is uploaded (its size and SHA-256 hash, and its original's when WordPress scaled it down), so new uploads need no scan and a new copy of an image shows on the Exact Duplicates tab straight away.
* New for developers: `Honeill_MDM::find_duplicates()` says whether a file is already in the library, and `Honeill_MDM::fingerprint_step()` fingerprints images uploaded before. Honeill Media Duplicate Guard uses them to warn before a duplicate is uploaded.

= 1.1.3 =
* Fixed: after a big "Merge all", the Overview's "Cleaned up in the last 30 days" showed only the last hundred groups (34 MB where 1.3 GB went to quarantine). The totals now come from the Clean-up Log, which has every clean-up, and leave out undone ones; a Merge all or bulk action is one line in the history and counts as one clean-up.
* Fixed: the "Working…" line under a button (such as "Delete everything in quarantine for good now") sat right against it.
* The changelog for versions before 1.0.0 moved to changelog.txt in the plugin's folder: WordPress.org shows at most 5,000 words.

= 1.1.2 =
* Fixed: on a big site, "Merge all" moved copies to quarantine at about one every two seconds, so its bar barely moved for hours. Finding whether another image shares a copy's file now reads only the attachments, not the whole table: about fifteen times faster.
* Fixed: a "Merge all" step could still run well past its time limit (20 seconds or more) when a batch held many small groups or a long post: it now stops between copies and between rows. Steps also no longer search the plugin's own run state (which lists thousands of IDs) as if it were content.
* Fixed: a step the server stopped part-way locked the run for two minutes (the bar froze) and, picked up again, reported copies already in quarantine as ones it "couldn't quarantine". The run now unlocks at once, carries on with a smaller batch, counts those copies as done and doesn't log anything twice.
* Better: Cancel says "Cancelling…" straight away, and the run stops within one step (usually 10 seconds, at most about half a minute).
* Better: the run's panel says why copies were left where they are (still used, couldn't be moved…), not just how many.

= 1.1.1 =
* Fixed: on a very big site, the first step of each "Merge all" batch (working out which image to keep in each group) could run far past its time limit, so the server could stop it part-way, every time. It now stops on time and carries on in the next step, with its own line in the progress ("Working out which image to keep…").
* Fixed: "Merge all similar" said "Finished" too early when a whole batch had nothing close enough to merge; it now carries on with the next groups.
* Better: each "Merge all" step works out the list of groups once instead of twice.

= 1.1.0 =
* Fixed: cancelling "Merge all" part-way left empty "0 copies merged" entries in the Clean-up Log, with Undo and Delete buttons that did nothing. Entries with nothing in them are now removed when a run is cancelled or stops; an entry that already moved references stays, and can be undone.
* Better: "Merge all" shows what it is doing ("Finding where this batch's copies are used (table 2 of 5)", "Checking nothing still uses the copies…") and its bar moves within each batch, instead of sitting at 0% for minutes on a big site.
* Better: batches size themselves to take under a minute each, starting at 100 copies, so groups count as done often.
* Better: the run says when its last step finished, and if the site's scheduled tasks (WP-Cron) haven't run it for five minutes, that it only moves while the page is open.
* Better: Cancel on "Merge all" asks first and says what it drops; Pause keeps everything to carry on later. A cancelled run is noted in Diagnostics.
* Better: when a copy can't go to quarantine, Diagnostics says why (for example, two of its files share a name, a file couldn't be moved, or the bin refused it).
* Better: when a copy is kept because something still uses it, Diagnostics says where (the post or field). A copy whose file is the master's own file is now checked by its ID alone, so links to the master no longer keep it.

= 1.0.1 =
* Fixed: buttons that should be hidden were showing: Pause, Carry on and Cancel beside a finished background run, "Compare with master" on the master image itself, and "Yes, go ahead" beside OK on the message that nothing was picked.

= 1.0.0 =
* Faster: "Merge all" now works through about 1,000 copies at a time. One read of the site finds where every copy in the batch is used, and one more checks that nothing still uses them before they go to quarantine, where before each copy took two reads of its own. On a big site that is minutes where it was hours. Merging one group from its own card works the same way, so a group of many copies no longer takes a read per copy.
* Nothing about what a merge changes is different: each copy is still checked just before it is merged, every change is written to the Clean-up Log first, a copy anything may still show is kept, and Undo works as before.
* New: "Merge all similar images" on the Similar Images tab, as a background run. Choose how alike a copy must be to its group's suggested master (each copy already shows its similarity as a percentage, and 90% is suggested); copies at least that similar are merged, the rest are left alone. Similar images are not the same file, so check a few groups by eye first.
* New: tick boxes on the Clean-up Log, with "Undo the ticked clean-ups" and "Delete what the ticked clean-ups put in quarantine, for good", beside the existing buttons for one clean-up or everything.
* Tidier screens: text beside a button now sits level with it, buttons have room under the text above them, sections have room above their headings, and boxes have the same space inside at the top and the bottom.
* 1.0.0: the plugin is now stable. The code names from before 0.14.0 still work; they will only go in a later major release, once the usage statistics show nothing uses them.

Versions before 1.0.0 are in changelog.txt, in the plugin's folder.

== Upgrade Notice ==

= 1.3.3 =
Readme and link updates only. Nothing else changes.

= 1.3.2 =
Points to the companion plugin, Honeill Media Duplicate Guard. No code changes.

= 1.3.1 =
Wording fixes: a finished Merge all is described by the setting it ran with.

= 1.3.0 =
Fingerprints move into their own table, shared with Honeill Media Duplicate Guard. Nothing to scan again.

= 1.2.0 =
New uploads are fingerprinted as they arrive, so they need no scan.

= 1.1.3 =
The Overview's clean-up totals now match the Clean-up Log after a big Merge all.

= 1.1.2 =
"Merge all" on big sites: much faster quarantining, no step past its time limit, quick Cancel, and a step stopped by the server no longer freezes the run. Recommended.

= 1.1.1 =
Makes "Merge all" safe on very large libraries: no step runs past its time limit. Recommended.

= 1.1.0 =
"Merge all" shows real progress, cancels cleanly and says why a copy was kept. Recommended for large libraries.

= 1.0.1 =
Hides buttons that were showing when they shouldn't.

= 1.0.0 =
"Merge all" is much faster on big sites: copies are merged in batches, with the same checks and the same Undo. Screens are tidier.

= 0.18.0 =
One optional addition to the usage statistics, asked as its own question: whether code names from before 0.14.0 are still in use. Nothing changes unless you say yes.

= 0.17.0 =
Scans and "Merge all" can now run in the background, Settings can leave folders and file types out, and results can be searched. Buttons are renamed: Merge, Delete and Ignore.

= 0.16.0 =
Removed copies now wait in a quarantine for 30 days instead of being deleted at once, and a new Clean-up Log can undo any clean-up until then. Disk space is freed when the quarantine is emptied.

= 0.15.0 =
Adds a Disk Usage tab: the uploads folder's real size, folder by folder, and the files the media library has no record of. It only reports; nothing is deleted.

= 0.14.1 =
Every scan, and the Overview's disk usage measurement, can now be started again from the beginning. Nothing needs doing.

= 0.14.0 =
Adds a Help tab. For developers, the remaining long names now start honeill_mdm_; the old names keep working, and nothing needs doing.

= 0.13.0 =
Much faster on big libraries, Elementor support, and a fix for galleries that list several images. Settings move to their new names automatically.

= 0.11.1 =
Clearer help text and consistent naming. No changes to how the plugin works.

= 0.11.0 =
Adds optional feature counts to usage statistics, with their own separate consent.

= 0.10.0 =
Much faster scans on large media libraries, with a live progress bar.

= 0.9.2 =
Tidier settings screen; one "No thanks" now covers every Honeill plugin.

= 0.9.1 =
Adds a Settings link on the Plugins screen.

= 0.9.0 =
Adds a clean-up history, a Diagnostics tab, a Site Health check and WP-CLI commands.

= 0.8.1 =
The similar scan now compares every image, not just the first 4,000 fingerprints.

= 0.8.0 =
New Overview page with disk usage and potential savings, an Unused Media view, and space-freed reporting.

= 0.7.0 =
New Imported Thumbnails tab for libraries where every resized copy became its own attachment, and format/size categories for similar images.

= 0.6.0 =
Bulk and background merging, image details and side-by-side compare, far fewer skipped images, and better similar matching for logos and icons.

= 0.5.2 =
Fixes "Used in 0 places" for images in ACF fields, stale Yoast social images after merging, and huge mixed similar-image groups.

= 0.5.1 =
WordPress 7.2 compatibility and a new address for the optional usage statistics.

= 0.5.0 =
Adds optional, opt-in usage statistics. Nothing is sent unless an administrator chooses to allow it.

= 0.4.1 =
Important fix: merging could overwrite unrelated values equal to the duplicate's ID (prices, counts, settings). Update before merging again.

= 0.4.0 =
Fixes stale ACF field values immediately after a merge (a caching issue, not a data issue — recommended for anyone using ACF).

= 0.3.0 =
Naming/compliance release. No change to how duplicates are detected or merged.

= 0.2.1 =
Compliance and hardening release recommended for everyone; no changes to how duplicates are detected or merged.
