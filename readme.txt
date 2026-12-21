=== Honeill Media Duplicate Manager ===
Contributors: honeill
Tags: media, duplicates, images, media library, cleanup
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.2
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
* **Privacy and terms:** https://plugin-telemetry.haydenoneill.co.uk/privacy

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

= 0.18.0 =
* New, and only with its own yes: one more feature count, whether anything on the site still uses the code names from before 0.14.0 (yes or no only). It tells the author when the old names can safely be retired. Sites that already share feature counts are asked once more and send it only if they agree; nothing changes for anyone else.
* The plugin's page on WordPress.org has new screenshots of the current screens.

= 0.17.0 =
* New: background runs. "Carry on in the background" under each scan, and "Merge all" on the Exact Duplicates tab, are run by the server, so they carry on with the tab closed. A panel on every tab shows how far the run has got, with Pause, Carry on and Cancel, and a running count of the space moved to quarantine. A step that fails is passed over, noted in Diagnostics, and the run carries on.
* New: `wp honeill-mdm scan`, `wp honeill-mdm report` and `wp honeill-mdm merge --exact` (with `--dry-run` and `--yes`).
* New: exclusions in Settings. Folders, file types and attachment IDs that the duplicate scans, Imported Thumbnails and Unused Media leave out, and that are never merged or deleted.
* New: stored results that no longer match the files are noticed. A file whose size or modified time has changed since it was scanned is scanned again, and the screen says when the results look as if they came with a copy of another site.
* New: "Other addresses this site has had" in Settings. A link to the uploads folder on a staging or temporary address is treated as the site's own: counted as a use, and repointed in a merge.
* New: WebP and AVIF copies that optimisation plugins made of an image and its sizes go to quarantine with it, and come back with it.
* New: the Clean-up Log keeps the title of every copy that was merged. The master's own title is never overwritten.
* New: search and filters on duplicate groups, imported thumbnails and unused media: file name, folder, type, used or not, and size.
* New: a short "How it works" panel on the Overview, which stays closed once closed; and how long the last scans took and what a merge takes on average.
* Changed: one word per action everywhere. **Merge** (keep one, repoint, remove the copies), **Delete** (remove files) and **Ignore** (not duplicates), in place of "Remove", "Move to quarantine" and "Keep all".
* Changed: every question is asked in one dialog of the plugin's own, in place of the browser's pop-ups: it is labelled, moves focus in and back, and closes with Escape. A browser that had been told to stop showing pop-ups made every action silently do nothing.
* Changed: each image card says in words whether it is the master, will be merged, or stays as it is, and shows its folder.
* Changed: Settings are grouped as Scanning, Merging and Data. One "back up first" note, at the top of the screen.
* Changed: bulk merges and the "every imported thumbnail" actions have a Stop button.

= 0.16.0 =
* New: quarantine. Copies, unused media and imported thumbnails that are removed are no longer deleted straight away. Their files move to a private folder and wait there (30 days unless you change it in Settings) before they are deleted for good. Sites that used WordPress's media bin for this now use the quarantine instead.
* New: a Clean-up Log tab. It lists every merge and removal: what was kept, what was removed with its files and sizes, every page, field and setting that was changed and what it was changed from and to, who ran it and when. It can be searched and downloaded as a CSV file.
* New: Undo for any clean-up whose files are still in quarantine, not only the last merge. The files go back where they were, the attachment comes back with the same ID, and each reference is put back unless it has been edited since. Everything one bulk action did can be undone as one run.
* New: Preview on every duplicate group. It lists each value a merge would rewrite, old beside new, and each file it would move, without changing anything.
* New: "Remove what was found" on the Disk Usage tab moves leftover files to quarantine: resized copies not on record, media files with no attachment, sizes no longer registered and originals kept beside scaled copies. Each file is looked up in the site's content first; links to an image's leftover file are moved to a size the image still has, and a file with no attachment is left alone if anything links to it.
* New: "Delete for good now", for one clean-up or for everything in quarantine, when the space is needed today.
* New: on a live site the duplicate, thumbnail and unused media tabs say so and suggest trying on a staging copy first. Each person can hide the note.
* Changed: space is counted as freed when files are deleted for good, not when they go to quarantine. The Overview shows what is in quarantine.
* Changed: a file that the kept image itself uses is never moved with a copy.
* Changed: deleting the plugin deletes whatever is still in quarantine, along with the log. Undo anything you want to keep first.
* For developers: after `honeill_mdm_merged` the merged attachments are in the bin (in quarantine), not deleted; `honeill_mdm_cleaned` reports the bytes moved to quarantine and has a new type, `disk`.

= 0.15.0 =
* New: a Disk Usage tab. It goes through the whole uploads folder and counts every file once, so the total can be checked against your host's figure, with a breakdown by folder.
* New: it finds the files the media library has no record of, and says what each is: resized copies an image's details no longer list, WebP and AVIF copies made by optimisation plugins, and media with no attachment. Each folder's files can be listed.
* New: the largest files in the library, with their type, dimensions and where they are used. Videos over a size you choose in Settings are pointed out.
* New: image sizes your site no longer registers, with how many files each has and the space they take, and the originals WordPress keeps beside "scaled" copies.
* The Disk Usage tab only reports: it changes and deletes nothing.
* The Overview shows the uploads folder's real total beside "Disk used by attachments" once the folder has been checked.
* Fixed: the getting-started steps named a button that is called "Measure all".

= 0.14.1 =
* New: every scan can be started again. A "start again" button under the exact scan, the similar scan, the imported thumbnails check, the usage check and the Overview's disk usage measurement clears what was stored and scans everything afresh. Use it after restoring a backup or copying a site, when the stored results describe files that have since changed.
* Fixed: "Start the similar scan again" and "Check usage again from the start" cleared the earlier results but left you to start the scan yourself. They now start it.
* The Overview says what its disk usage figure counts, and why your host's figure for the uploads folder can be higher.
* The "start again" buttons have room around them instead of sitting against the text above.

= 0.14.0 =
* New: a Help tab with getting started, every setting and term explained, troubleshooting, privacy and everything for developers in one place.
* For developers: the last of the long names now start `honeill_mdm_` (the `honeill_mdm_merged` and `honeill_mdm_cleaned` actions, the log filters) and the main class is `Honeill_MDM`. The earlier `honeill_media_duplicate_manager_…` names and the `Honeill_Media_Duplicate_Manager` class keep working and are deprecated.
* Your diagnostics, usage statistics choice and scheduled clean-up move to the new names by themselves the first time the site loads after updating. Settings and scan results are untouched.
* Faster: the diagnostics level setting loads with the site's other settings, saving a database query whenever the plugin writes to its log.
* Privacy: WordPress's Export Personal Data and Erase Personal Data tools now cover the clean-up history, which records which administrator ran each clean-up.
* Accessibility: the two forms on the Diagnostics tab no longer share an element ID.
* The Diagnostics tab now confirms when the logging level is saved or the log is cleared.
* Accessibility: on a phone, wide tables (what could be freed, latest clean-ups, unused media, skipped images) now scroll inside their own box, which keyboard users can reach, instead of making the whole page scroll sideways.
* The message shown when a scan or a disk usage measurement finishes no longer says that images were indexed when it measured or checked something else.
* The plugin's code is split into smaller files by area. Nothing about how scans and merges work has changed.

= 0.13.0 =
* Much faster on big libraries: the usage check reads the site once per thousand images instead of searching it once per image (in testing, 10,000 images took about 10 seconds instead of about two hours), the duplicate lists no longer search the site once per image shown, and searches compare text byte for byte.
* Big merges and thumbnail clean-ups now run in steps of about 10 seconds that carry on by themselves, so they stay inside a 30-second time limit. A merge that took several steps is one entry in the history and one "Undo".
* Fixed: an image that wasn't the first in a gallery (`[gallery ids="10,12"]`, or a gallery block) could be missed, so a copy could be deleted while a gallery still showed it.
* New: Elementor image, gallery and background widgets are moved to the master, and Elementor's generated CSS is rebuilt. Images other builders store as an ID with the image's address move too.
* Resized images keep their size: where the master has no file of the same size, the nearest larger size is used instead of the full image.
* Settings and scan results now use the plugin's own names (`honeill_mdm_…`), so they can't clash with other Honeill plugins. They move over automatically when you update; nothing is lost and nothing needs scanning again.
* Accessibility: each duplicate group's heading and checkbox name its image, IDs are unique on every screen, progress during a long merge is announced, and animations follow "reduce motion".
* The clean-up history shows Safe-mode merges as "Duplicates repointed (files kept)" and no longer counts them as records removed.
* "Move selected to the bin" on the Unused Media tab when your site keeps a media bin.
* Thumbnail records with no original are checked again just before they're removed.
* The usage statistics question's buttons are spaced properly again, and its privacy links say they open in a new tab.

= 0.12.0 =
* Safer merges: images used only by ID in ACF blocks, image and gallery widgets, and captions are now moved to the master, and a copy that anything may still show is kept instead of deleted (including other plugins' custom fields, ACF fields while ACF is switched off, and other blocks).
* Deleting a copy or an unused image no longer removes resized files that belong to another image (common with imported thumbnails).
* Settings saved twice over by some sliders and builders stay readable after a merge.
* Links to the same path on another website are no longer changed.
* A master whose file is missing can't be chosen.
* New: "Undo the last merge", when the copies still exist (Safe mode, or a site with a media bin).
* New: deleted copies go to the bin when your site keeps one (`MEDIA_TRASH`).
* New: the master keeps the copy's alt text, caption and description when it has none.
* New installs start in Safe mode. Sites already using the plugin keep their current setting.
* Accessibility: every control on a group card names its file for screen readers, results are announced, keyboard focus is kept after an action, and the settings radios have a legend.
* Fixed "95%% similar" after changing the master, and the wording on buttons in Safe mode.
* Usage statistics (opt-in only): the question now says plainly that your site address is sent, feature counts are asked as a question of their own, only the web server's name is sent (not its version), the PHP memory limit is reported correctly, and a request to erase your data is retried until the server confirms it.

= 0.11.1 =
* Clearer FAQs, including how long a scan takes.
* The menu item and screen title are now "Honeill Media Duplicate Manager", matching the plugin's name and the other Honeill plugins.

= 0.11.0 =
* New: optional feature counts in usage statistics, with their own separate yes. Sites that already share usage statistics are asked once whether to add them; nothing extra is sent unless they agree. See "External services" for exactly what is counted.
* Changed: turning usage statistics on from the settings screen now turns on the basic statistics only; feature counts have their own button.

= 0.10.0 =
* Faster: "Scan all" now runs in the background with a live progress bar and a Stop button, instead of reloading the whole page between batches.
* Faster: each scan request works for a fixed time slice rather than a fixed number of images, so quick servers get through far more per request.
* Faster: the exact-duplicate scan only reads files that share their size with another file. A file with a unique size can't be a byte-for-byte copy, so most images no longer need to be read at all.
* Faster: image details are loaded once per batch instead of once per image, with fewer database writes per image.

= 0.9.2 =
* Improved: tidier settings screens — code examples scroll instead of being cut off, buttons and fields line up, consistent spacing.
* Improved: "No thanks" to usage statistics in any Honeill plugin now stops all of them asking.

= 0.9.1 =
* New: a Settings link on the Plugins screen.

= 0.9.0 =
* New: clean-up history on the Overview, with the space freed in the last 30 days.
* New: Diagnostics tab with an adjustable log (errors and warnings by default; Debug switches itself off after 24 hours), plus "Copy for support".
* New: Site Health check for image-library support and recent problems.
* New: WP-CLI commands `wp honeill-mdm stats` and `wp honeill-mdm diagnostics [clear]`.
* New: `honeill_media_duplicate_manager_cleaned` and `honeill_media_duplicate_manager_merged` actions for developers.
* Improved: the current tab is announced to screen readers.
* Fixed: duplicate form IDs on the usage statistics notice.

= 0.8.1 =
* Fixed: the similar scan only compared the first 4,000 distinct image fingerprints, so on big libraries most images were never compared. Fingerprints are now grouped into buckets so that only images that could possibly match are compared, which gives exactly the same groups and handles 25,000 fingerprints in a few seconds.
* New: a note for Settings → Privacy → Policy Guide confirming the plugin collects no personal data.
* Changed: the usage statistics notice code is now shared with the author's other plugins.

= 0.8.0 =
* New: Overview page, shown first. It shows how many attachments the site has, how much disk space they use, how much this plugin has freed so far, and how much each category (exact duplicates, similar images, imported thumbnails, unused media) could free.
* New: Unused Media tab. A usage check counts where every attachment is used, with the same checks a merge uses to repoint references, then lists the ones with no references found, largest first, with their total size. Each one is checked again just before it is deleted. Read the notes on the tab first: "no references found" is not the same as safe to delete.
* New: every merge, thumbnail clean-up and deletion reports how much disk space it freed, and the Overview keeps a running total.

= 0.7.0 =
* New: Imported Thumbnails tab. Some imports and migrations add every resized copy of an image to the media library as its own attachment (photo-300x200.jpg next to photo.jpg), often thousands of them. The new check finds attachments named like a resized copy that have no image details of their own and whose original exists, groups them under the original, and shows how many there are and how much space they use.
* New: remove those records in one go, per original or for the whole library. References to them (featured images, ACF fields, blocks) are moved to the original first. Choose to keep the files, or delete the ones nothing needs: a file is never deleted while the original still uses it as one of its own resized copies, or while another attachment uses it.
* New: "Regenerate the original's image details" for originals that have no metadata, so WordPress can make and list their resized copies again. Available per original and for the whole library.
* New: the Similar tab sorts groups into "Same image, different format" (for example WebP and JPEG), "Same image, different size" (for example 1920×1260, 410×270 and 325×215 exports) and "Other similar images", and labels each copy.
* Improved: imported thumbnails are left out of the similar image groups, where they only got in the way.

= 0.6.0 =
* New: bulk actions. Tick groups (or "Select all groups on this page") to merge them using their suggested masters, or to keep them all. The Exact tab also has "Merge all groups using suggested masters", which works through every page.
* New: merging and "Keep all" happen in the background. The group's card disappears instead of the whole page reloading.
* New: each card shows the image's dimensions, file type and how closely it matches the master, and a "Compare with master" button opens both images side by side or overlaid.
* New: the similar scan explains every skipped image (file missing, unsupported type, too large, out of memory, damaged) with a list of each set and a "Retry" button.
* Improved: far fewer images are skipped. When GD can't open an image (for example some WebP or AVIF files, or very large originals), Imagick is used instead, and images without metadata are read from the file itself.
* Improved: logos, icons and flat illustrations are no longer grouped just because they are mostly white. Low-detail images now have to match in colour too, and images of different shapes need a much closer match.
* Improved: the suggested master is the copy that's used on the site, then the highest resolution, then the oldest upload.
* Improved: "Keep all — these are not duplicates" now survives re-scans. The group only comes back if a new image joins it.
* Tip: images scanned by earlier versions don't have the new detail and colour information. Use "Start the similar scan again" on the Similar tab to fingerprint everything with the new method.

= 0.5.2 =
* Fixed: "Used in" counts missed post meta and options unless the deep scan was on, so images used in ACF fields (including inside repeaters, flexible content and options pages) showed as used in 0 places. Post meta and options are now always counted; the deep scan adds term and user meta.
* Fixed: resized copies of an image in post content that aren't listed in its metadata (for example `-1440x945.jpg` from a size the theme no longer registers) are now found and repointed.
* Fixed: after a merge, Yoast SEO kept the deleted copy as the page's social (og:image / Twitter) image. Yoast's stored records and its image ID fields are now repointed too.
* Fixed: similar images could chain into huge groups of unrelated pictures (A looks like B, B looks like C, so A, B and C were grouped). Each image is now compared to the group's first image only, and groups hold at most 12 images.
* Fixed: images made with WordPress's crop tool (site icon, header, `cropped-*`) are no longer flagged as similar to their originals.
* Fixed: a copy whose file is missing on disk (a leftover database record) failed silently with "0 duplicate was merged". It is now labelled on its card, and merging moves its references to the master and removes the record only, without deleting any files.
* Fixed: the merge notice now uses the right singular or plural, says how many references were updated, and explains why any copy was skipped.
* Improved: both tabs show the total number of groups and are paged, instead of stopping at 100 groups.
* Changed: the usage statistics question only appears on the plugin's own page, and can be dismissed.

= 0.5.1 =
* Tested with WordPress 7.2.
* Changed: usage statistics now go to plugin-telemetry.haydenoneill.co.uk (same service and privacy policy, new address).
* Fixed: no PHP 8.5 deprecation notices from the visual duplicate scan.

= 0.5.0 =
* New: optional, opt-in usage statistics (off by default). A one-time notice asks administrators whether to share basic, non-personal site information weekly; it can be changed on the plugin's Settings tab. Opting out or deleting the plugin erases this site's data. See "External services".

= 0.4.1 =
* Fixed (important): merging could overwrite unrelated values that happened to equal the duplicate's ID — prices, counts, settings, user meta, options, and other shortcodes' `ids` (e.g. WooCommerce `[products]`). Plain IDs are now only repointed where they are known to be image references: featured images, WooCommerce product galleries and category images, the site icon/logo, custom logo and header image, and ACF image, gallery and file fields.
* Fixed: repointing `wp-image-12` no longer also changed `wp-image-123`.
* Fixed: block editor image, cover, media & text and gallery blocks now have their attachment IDs updated as well, so they no longer show as invalid in the editor after a merge.
* Fixed: links to the original of a "scaled" upload are repointed before that file is deleted.
* Fixed: when two attachment records point at the same file, deleting the duplicate record no longer deletes the master's file and sizes.
* Safety: exact duplicates are re-hashed at merge time — a file that has changed since the scan is skipped instead of deleted.
* Fixed: an oversized or corrupt image can no longer stall the similar-image scan; fingerprints are taken from a small, uncropped generated size to save memory.
* Improved: "Used in" counts now use exactly the same logic as the merge, so they match what gets repointed. Revisions and transients are no longer rewritten.
* Uninstall now cleans up every site on a multisite network.

= 0.4.0 =
* Added ACF support: image, gallery, repeater and flexible content sub-fields, and options pages are repointed on merge (they were already stored as plain post meta, so this was largely already working — this release fixes the part that wasn't).
* Fixed a caching bug where, after a merge, ACF's `get_field()` (and other cached meta reads) could keep returning the old, deleted attachment ID until the object cache was cleared elsewhere. Post, term, user and options caches are now invalidated immediately after each reference is repointed.
* Deep usage scan setting description now explicitly calls out ACF field coverage.

= 0.3.1 =
* Branded the admin menu label (Media → Honeill Duplicate Manager) and tidied the plugin description.

= 0.3.0 =
* Renamed all option, post meta, transient, CSS class and script-global names to a unique `honeill_` / `honeill-` prefix to avoid any conflict with other plugins or themes.
* Added an explicit backup / use-at-your-own-risk disclaimer to the description and the admin screen.

= 0.2.1 =
* Added GPL licence headers and a WordPress.org readme.
* Added translators comments for all translatable strings with placeholders.
* Hardened and documented dynamic-table SQL with an internal allowlist; centralised request input handling.
* Removed manual text-domain loading (WordPress loads translations automatically for hosted plugins).

= 0.2.0 =
* Repoint all resized image URLs (and scheme/root-relative and escaped-slash forms) on merge.
* New keep/delete UI: choose one master, opt in to deleting individual copies, or keep all.
* Reliable batch scanning with progress that never drifts or stalls, plus "Scan all remaining".
* Transitive (union-find) similar-image clustering and faster distance checks.
* Cached usage counts, optional deep usage scan, confirmation dialogs, safe (repoint-only) mode, and uninstall cleanup.

= 0.1.0 =
* Initial release: exact (SHA-256) and visual-hash duplicate detection with manual review.

== Upgrade Notice ==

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
