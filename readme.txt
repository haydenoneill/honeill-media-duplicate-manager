=== HONeill Media Duplicate Manager ===
Contributors: honeill
Tags: media, duplicates, images, media library, cleanup
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.7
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

Before removing a copy, the plugin repoints common references, including every generated image size (`-300x200`, etc., each moved to the master's same size, or its nearest larger one) and the original of a "scaled" upload: image URLs and `wp-image-{ID}` classes in post content, excerpts, category descriptions and in post/term/user meta and options, block editor image, cover, media & text and gallery blocks, image IDs in ACF blocks, captions, the Image and Gallery widgets, gallery shortcodes, featured images, WooCommerce product galleries and category images, the site icon, site logo, custom logo and header image, ACF image, gallery and file fields (including repeater and flexible content sub-fields, and options pages), and Elementor image, gallery and background widgets (Elementor's generated CSS is rebuilt afterwards). Plain numbers are only ever changed where they are known to be image references, so prices, counts and other settings are never touched.

It is built for big libraries: the usage check reads your site once for every thousand images rather than once per image, and long merges and clean-ups run in short steps that carry on by themselves, so they stay inside your server's time limits.

**Stop new duplicates too.** Its companion plugin, [HONeill Media Duplicate Guard](https://wordpress.org/plugins/honeill-media-duplicate-guard/), checks each image you upload and offers the one already in the media library instead. With both installed they share one set of fingerprints, so no image is fingerprinted twice. Each works on its own.

**Always test on a staging site with a full database and uploads backup before removing anything on a live site.** Reference replacement is best-effort. Some page builders store only an image's number: where the plugin recognises it the copy is kept rather than removed, but it can't recognise every builder's, so check pages made with one after a merge. Some also cache their own rendered output and may need a manual refresh.

**Disclaimer:** This plugin is free software, provided as is and with no warranty, as its GPL licence says. It removes files, so take a current backup of your database and uploads first, try it on a staging site, and check your site before and after merging. To the extent the law allows, the author accepts no liability for any loss or damage from using it.

**An example**

A photographer's site has 9,000 images after three redesigns and two imports, and backups have become slow. The Overview tab shows 2.1 GB of exact copies. One scan and one "merge every group" later, in Safe mode, every page shows the same pictures from one copy each; after checking the site, the copies go to quarantine, and a month later, with nothing missing, they are deleted and the space comes back.

== How to use it ==

1. Take a full backup of your database and uploads.
2. Go to **Media → HONeill Media Duplicate Manager**. On the **Overview** tab, click **Measure all** to see how much space your images use and what could be freed.
3. On **Exact Duplicates**, click **Scan all remaining** (or **Carry on in the background** on a big library). In each group, check the suggested master (the copy to keep), tick the copies to merge, click **Preview** to see what would change, then **Merge ticked copies**.
4. New installs are in **Safe mode**: pages are moved to the master and no file is removed. When you're happy, choose quarantine in **Settings** and merge again: the copies leave the library and are deleted for good 30 days later. Until then, **Undo** on the **Clean-up Log** tab puts everything back.
5. Then try **Similar Images** (always check these by eye), **Imported Thumbnails** and **Unused Media**.
6. On **Disk Usage**, click **Check the whole uploads folder** to see what is really in the folder, including files the media library doesn't know about. **Delete what was found** then moves leftover files to quarantine.

Every setting is explained on the plugin's **Help** tab, along with fixes for the common problems.

== For developers ==

Two actions run after a merge and after any clean-up (`honeill_mdm_merged`, `honeill_mdm_cleaned`), the clean-up history and totals can be read from PHP, and `wp honeill-mdm` can scan, report, merge every exact group and show diagnostics from WP-CLI. The Help tab has the list.

Names from before version 0.14.0 (`honeill_media_duplicate_manager_…` and the `Honeill_Media_Duplicate_Manager` class) still work and are deprecated.

== External services ==

* **Service:** HONeill plugin usage statistics (`https://plugin-telemetry.haydenoneill.co.uk/api/v1/report` and `/api/v1/forget`), run by the plugin's author, Hayden O'Neill.
* **Only if you opt in.** HONeill Media Duplicate Manager sends nothing until an administrator clicks "Allow" on the one-time notice (or turns it on in the plugin settings). It is off by default and can be turned off at any time.
* **When it connects:** shortly after you opt in, again about an hour later, then once a week, and when you change what you share. When you opt out, it asks for what it sent about your site to be erased, and keeps asking for up to a day if the request fails; when you delete the plugin, it asks once. Anything not erased that way is deleted automatically after 12 months without a report.
* **What is sent:** the plugin name and version, a random ID created for your site, WordPress/PHP/database versions, site language, whether it is a multisite, whether it is a test site (a staging or local copy), the number of published posts and media items, the web server type (for example Apache or nginx, without its version) and the PHP memory limit. Your site's address is not sent, and neither is any content, password or information about your users or visitors. Like every request, it comes from your server's IP address, which is not stored with the report; the company that hosts the service may keep it in its request logs.
* **Feature counts, only with a separate yes (asked as its own question after you allow usage statistics):** how many images were scanned, how many clean-ups ran, how many media items were removed and how much space was freed in the past 30 days and in total, the delete mode and the server's image library. Never file names, image addresses or who ran a clean-up. From 0.18.0 there is one more: whether anything on the site still uses the names this plugin's actions and filters had before 0.14.0 (yes or no, never which or how often), so the old names are only retired once nobody relies on them. Sites that agreed to usage statistics before feature counts existed are asked again, and send none unless they agree. Whenever a count is added, sites that already share feature counts are asked again with the new one named, and send it only if they agree.
* **Privacy policy:** https://plugin-telemetry.haydenoneill.co.uk/privacy?utm_source=honeill-media-duplicate-manager&utm_medium=wordpress-org&utm_campaign=usage-statistics
* **Terms of use:** https://plugin-telemetry.haydenoneill.co.uk/terms?utm_source=honeill-media-duplicate-manager&utm_medium=wordpress-org&utm_campaign=usage-statistics

== Installation ==

1. In your WordPress dashboard, go to **Plugins → Add New**, search for "HONeill Media Duplicate Manager", then click **Install Now** and **Activate**.
2. Go to **Media → HONeill Media Duplicate Manager** and follow "How to use it" above, or the Getting started steps on the plugin's Help tab.

== Frequently Asked Questions ==

= Will removing a duplicate break images on my pages? =

It shouldn't. Before removing a copy, the plugin points everything it can find that used it at the copy you keep: images in posts and blocks (including ACF blocks), featured images, galleries, image and gallery widgets, WooCommerce, ACF fields, captions, the site logo and icon, and every resized version. If something may still show the copy that it can't move automatically, such as another plugin's setting, a comment or an ACF field while ACF is switched off, the copy is kept and the merge tells you. Some page builders keep their own copy of a page and may need refreshing, so try it on a staging site and take a backup first.

= Can I undo a merge? =

Yes. Every merge and removal is listed on the Clean-up Log tab with an Undo button. Undo brings back what was removed, with the same attachment ID and files in the same place, and puts back every reference that was moved; anything changed since, by somebody or by a later clean-up, is left as it is, and the log says which. So undo several clean-ups newest first. If the image that was kept has been deleted since, Undo still brings the copy back. It works while what was removed is still in quarantine: 30 days unless you change it in Settings. After that the files have been deleted for good and only a backup can bring them back.

= What happens to alt text and captions? =

If the image you keep has no alt text, caption or description, it takes them from the copy, so pages that showed the copy don't lose them. Undo takes them off again, unless somebody has changed them since.

= Does it work with WPML and Polylang? =

Yes. They give an image a record of its own for each language, all on one file. Those aren't duplicates, so they are never offered or merged, and the file stays as long as any of them does. A real copy of the image can still be merged, into the record of its own language: a gallery may leave out an image in another one.

= Does it delete anything automatically? =

No. Nothing is removed unless you tick it and confirm, and new installs start in Safe mode, which never removes files. What you do remove waits in quarantine, and is only deleted for good when its time there is up. A copy whose kept image no longer exists isn't deleted even then: it may be the last one, so it waits for you to decide. You can keep every version in a group, or just some.

= Which images can it compare visually? =

JPEG, PNG, GIF and WebP, plus AVIF and BMP where your server supports them. SVGs and other files are still checked for exact copies, but not compared visually; the Similar Images tab lists anything it skipped and why.

= How long does a scan take? =

Usually seconds to a few minutes, even for thousands of images. In testing, a library of 10,000 images and 5,000 posts took under a minute for each scan and about 10 seconds for the usage check. The first scan reads every image; after that, only new images are checked. The page shows progress as it goes, and you can stop it at any time.

= Will a big merge time out? =

No. Merges and thumbnail clean-ups work in steps of about 10 seconds and carry on by themselves until they're done, so they stay well inside a 30-second server time limit. Keep the page open while it runs. A merge that took several steps is still undone in one go.

= Does it work with Elementor? =

Yes. Images used in Elementor's image, gallery and background widgets are moved to the image you keep, at the same size, and Elementor's stored CSS is cleared so it's rebuilt with the new image on the next visit. Other page builders that store an image's address are covered too. A number on its own can't safely be changed: where the plugin recognises it as an image (in a shortcode, a block, or a field or setting named like one) the copy is kept rather than removed, and the merge tells you. It can't recognise every builder's, so check those pages after a merge. Undo puts everything back.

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

= My content still has links to an old address =

If links in your content are written with a staging, temporary or old address, add that address under Settings → "Other addresses this site has had" before you merge. Those links then count as the site's own, and a merge repoints them. Until then they are taken for another website's: a merge doesn't change them, and keeps the copy they seem to point at.

= Can it stop duplicates being uploaded in the first place? =

Not by itself: this plugin cleans up what is already there. Its companion, HONeill Media Duplicate Guard, checks each image as it is uploaded and offers the existing copy instead. They share their fingerprints, so installing both costs no extra scanning.

= Can I use it from the command line? =

Yes: `wp honeill-mdm scan`, `wp honeill-mdm report` and `wp honeill-mdm merge --exact --yes` (add `--dry-run` to see what it would do). A merge from the command line follows the same setting as one from the screen, and is in the Clean-up Log, where it can be undone.

= Where do removed files go? =

To quarantine: a folder inside your uploads folder with a name that can't be guessed, closed to browsers where the server allows it. The attachment itself goes to WordPress's bin, so its ID and details are kept. Nothing on your site can show a quarantined file, so anything that still pointed at one shows up as a missing image while it can still be put back.

If an image came from a folder that only some people may open, a members' area for example, that folder's protection doesn't come with it. Servers that ignore `.htaccess` files, such as nginx, keep a quarantined file private only by the two random names in its address.

= Why hasn't my disk got any emptier? =

Files in quarantine still take up space. It is freed when their time is up (a daily task does this), or straight away with "Delete everything in quarantine for good now" on the Clean-up Log tab.

= What happens to the quarantine if I delete the plugin? =

Deleting the plugin deletes whatever is still in quarantine for good, along with the log. Undo anything you want to keep first.

= Can I see what's been cleaned up? =

Yes. The Clean-up Log tab lists every one: when it happened, who ran it, what was kept and removed, and every page, field and setting that was changed. It can be searched by file name and downloaded as a CSV file. The Overview tab has the totals. A year after a clean-up, who ran it and the text it changed are forgotten; the rest stays.

= Where can I see what went wrong? =

The Diagnostics tab. It records problems by default, such as images that couldn't be read or copies WordPress refused to delete, and you can switch on more detail for 24 hours while you look into it. "Copy for support" gives you everything as plain text. Site Health also flags problems from the last 24 hours.

= Where do I find help? =

On the Help tab under Media → HONeill Media Duplicate Manager: getting started, every setting explained, and fixes for common problems. If you're still stuck, ask on the plugin's support forum on WordPress.org.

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

= 1.3.7 =
* Fixed: if the site's database refused to create the table for the Diagnostics tab, the plugin took it for made and never tried again. It now tries again after an hour, and the Diagnostics tab says so meanwhile.
* Fixed: on a Windows server, a database table prefix with capital letters made the plugin think that its tables were missing, so nothing could be merged or removed.
* Fixed: where the database had refused the plugin's tables, only the Clean-up Log tab said so, and Site Health said that scans work. Every tab and Site Health now say what is wrong and whom to ask.

= 1.3.6 =
* Fixed: "Next deleted for good" on the Clean-up Log could show a date when nothing was going to be deleted. A clean-up whose kept image has gone waits until you undo or delete it, so it no longer counts for that date.

= 1.3.5 =
* Fixed: on a site that translates its media with Polylang, deleting an image's record in one language from Unused Media or Imported Thumbnails also took the file off its records in the other languages, and pages in those lost the picture. Only the record you delete is touched now, and the file stays for as long as one of the image's records uses it or can still be put back. The update gives the others their file back wherever it is still on the server or in quarantine.
* Fixed: an import can add a resized copy of an image, or its original, to the library as an item of its own. Deleting that item from Unused Media, or merging it into a copy, took the file away from the image too, and pages that show the image at that size lost the picture. The image now keeps its file, and one that you bring back alone brings it back too. The same goes for a second record of an image where one of the two has been cropped. The update gives an image back what an earlier version took from it, for as long as that is in quarantine; after that, the size can be made again with a plugin such as Regenerate Thumbnails.
* Fixed: on a site that translates its media with Polylang or WPML, a copy in another language could be merged into an image that galleries on its pages don't show. A copy is now only merged into an image in its own language, and the same goes for imported thumbnails and their originals. An image that only has a record in each language no longer slows the screens down either.
* Fixed: an image could go missing from pages when somebody deleted it from Unused Media at the very moment a merge was moving references to it, or cleaned up imported thumbnails or undid an earlier clean-up between two steps of a "Merge all". Each now waits for the other, or says what it is waiting for. Undoing the clean-ups put such pages right.
* Fixed: a disk clean-up that was carried on later went by links it had looked up before, so a file that a page had started to use since could go to quarantine, and so could a size that had been made again, or belonged to a theme that was back on. It now looks again. Carried on in a second tab, it could also say that files couldn't be moved when the first had moved them.
* Fixed: a page saved while a "Merge all" was at work could lose a picture that it had only just started to show, until the clean-up was undone. Right before a copy goes, everything saved since the check is now looked at again, and the copy is kept if something shows it. Merges by hand, Unused Media and Imported Thumbnails do the same.
* Fixed: if the server stopped a clean-up in the middle of a copy, that copy stayed in the library as a broken image. It now goes back by itself after a quarter of an hour, once the plugin's screen is opened or with the daily task, and the clean-up can still be undone.
* Fixed: on a site that still has links from WordPress's old Links screen, an image that only a link shows could be merged away or listed as unused. It now counts as used.
* Fixed: `wp honeill-mdm merge` kept every copy on a site where nobody had opened an admin page since the plugin was installed.
* Fixed: a database table of the plugin's that a restored backup had lost was never made again. It now is, within a day or when you open the plugin's screen.
* Fixed: when a clean-up can't be undone because a later one has one of its images, or its file, in quarantine, the message now says which to undo first, instead of that it was deleted for good.
* Fixed: beside another plugin that makes a certain mistake with WordPress's lists, every page of the admin stopped with a critical error in this one.
* Fixed: ticked clean-ups that can't be undone now say why, such as a "Merge all" run that hasn't finished.
* Fixed: "Merge all" counted copies that stayed in the library as moved to quarantine, when Safe mode was switched on after it had started.
* Fixed: pressed before the page had finished loading, or with JavaScript off, "Delete for good now" and "Clear diagnostics" went ahead without asking. The question now comes whatever happens.
* Fixed: right after a merge or a deletion, "Last clean-up" at the top of the page still named the one before it, and its Undo button undid that one. The other numbers on the page now keep up as well.
* Fixed: until the disk use had been measured on the Overview tab, Unused Media said that the files it listed used 0 B.
* Fixed: refreshing the page after a clean-up no longer repeats its message.
* Accessibility: in a low window, what a button did is said right above it, where you are looking. The number of groups goes down as you merge them.
* Privacy: a year after a clean-up that can no longer be undone, the Clean-up Log forgets who ran it and the text it changed. WordPress's Erase Personal Data tool now also covers the record of the last background run.
* The plugin's name is now written HONeill. Nothing else about it changes: its address, settings and code names stay as they were.

= 1.3.4 =
* Fixed: updating from version 0.13.0 or earlier stopped the whole site with a critical error if an administrator had ever closed the usage statistics question with the X. The update now goes through, and a site it stopped works again as soon as this version is in place.
* Fixed: in rare cases (a block holding a very large amount of data, or a stored value that was already damaged) a merge could save an empty value in its place. A merge now leaves a value like that exactly as it was and keeps the copy.
* Fixed: Undo couldn't put back a value that a merge had emptied: it took it for one edited since, and let go of the original. If an earlier merge emptied something on your site, update first, then press Undo on that clean-up (Clean-up Log tab) while it can still be undone. If Undo has already been pressed on it, the page's revisions or a backup are the way back.
* Fixed: if the database refuses a value that Undo is putting back, the original now stays in the Clean-up Log and Undo can be pressed again.
* Fixed: if the database can't be read for a moment (a dropped connection, for example), that is no longer taken for "not used" or "deleted": copies are kept, and the Clean-up Log lets go of nothing.
* Fixed: a merge could leave data that some plugins keep in a post's content, such as ACF field settings, unreadable. It is now rewritten safely.
* Fixed: a link inside another plugin's stored data that a merge can't rewrite didn't always count as a use, so the copy it shows could go to quarantine. It counts now, and that copy is kept.
* Fixed: an image that a page builder's shortcode refers to only by its number (WPBakery's image elements and Divi's gallery, for example), or that a field lists by number (WooCommerce's Additional Variation Images), didn't count as used. It does now, and its copy is kept.
* Fixed: links written for JSON with http on an https site, or the other way round, were left behind by a merge. They are moved like the rest.
* Fixed: an image whose file is kept outside the uploads folder could go to quarantine and then not be put back by Undo. Files like that are now left where they are.
* Fixed: a "Merge all" carried on after Pause, or from a page opened an hour or more after it last moved, went by a check made before the break. It now checks again that nothing uses the copies, and switching Safe mode on part-way stops it moving any more of them. One that an earlier version left part-way is checked again too. A run started in Safe mode stays in it to the end, and a disk clean-up under way stops while Safe mode is on.
* Fixed: if working out what a new image looks like went wrong in PHP, WordPress reported the whole upload as failed. The image is now skipped by the visual comparison, and the upload finishes.
* Fixed: in the Clean-up Log's CSV file, a title with both quotes and backslashes in it could spill into the next column.
* Changed: when the plugin can't be certain, the image stays. An address it can't move exactly (percent-encoded inside another link, on another host name, a WebP copy's, a path on the server) and an image's number in a theme's or another plugin's settings, widgets and fields now count as uses. So do images in comments, photos sent with reviews, ACF fields of a kind that another plugin adds, and the images attached to a post whose `[gallery]` names none. More addresses are moved too: escaped ones without a host, encoded ones, and `[gallery include=…]`. So a merge may keep copies that an earlier version removed; it says how many, and the Diagnostics tab says where they are used.
* Changed: records that share one file, as WPML and Polylang make for each language, are no longer offered or merged as duplicates of each other.
* Changed: Imported Thumbnails and disk clean-ups check for uses exactly as a merge does.
* Fixed: a gallery or list on the same page that didn't hold the copy could lose its repeated images. Only the copy's own number changes now.
* Fixed: Undo took an alt text, caption or description off the kept image even if somebody had written a new one there. It now leaves what has changed, and says so.
* Fixed: Undo works when the image that was kept has since been deleted, and copies whose kept image has gone are no longer deleted for good by themselves: they wait in the Clean-up Log until you decide.
* Fixed: if the kept image goes missing, or is replaced, while a merge is running, its copies stay and the references go back.
* Fixed: a page or setting that somebody saved while a merge was changing it could lose what they had just saved.
* Fixed: images in excerpts (WooCommerce's short product descriptions) and in category and tag descriptions weren't looked at. A merge now moves them, Undo puts them back, and they count as uses everywhere.
* Fixed: a merge could change a link to a file with a longer name (`photo.jpg.zip`), a link to a page in a web archive, or serialised data inside other text, which could then no longer be read. They are left alone now, and keep the copy.
* Fixed: merges, "Undo" and "Delete for good now" now wait for each other, whoever starts them and also with WP-CLI, and nobody can undo or merge what a "Merge all" run is still working on. Pressed at the wrong moment they could leave images missing from pages.
* Fixed: Undo gives an image's own file details back exactly, even damaged ones, and is refused if a file it would point pages at is no longer there.
* Fixed: some plugins' stored data (PHP enums and read-only objects) could stop a merge. It is now left alone, and its images are kept.
* Fixed: `wp honeill-mdm merge --exact` stopped with "unknown --exact parameter" before it did anything. It now merges, as the Help tab says.
* Accessibility: the screens no longer scroll sideways on a small phone or zoomed in to 400%, and the message about what an action did stays in view. For screen readers and voice control, links to a list of files on the Disk Usage tab are named by the words they show, and the buttons on Imported Thumbnails name their file. The links in the Clean-up Log are easier to press on a touch screen.
* Better: a very long stretch of unbroken text no longer slows the usage check down on some servers, or hides a link that comes after it.
* Usage statistics (only if you allowed them) hold less: your site's address, the theme's name and the numbers of users and pages are no longer sent, and those already stored have been deleted. Instead of the address they say whether it is a test site. The question names the plugin's author, and opening "What is sent and why" no longer tells that page which site you came from.
* The plugin's text in WordPress's privacy policy guide now suggests mentioning the record of clean-ups.
* The Diagnostics tab is now the same in every HONeill plugin: entries can be filtered by level, and "Copy for support" is there before anything has been recorded.
* After you turn usage statistics on or off, the page says at the top what holds now, and screen readers hear it.

= 1.3.3 =
* The External services section now links to the terms of use as well as the privacy policy. Links to the usage statistics pages say which plugin they came from. No other changes.

= 1.3.2 =
* The description, FAQ and Help tab now point to HONeill Media Duplicate Guard, the companion plugin that stops duplicates being uploaded. No code changes.

= 1.3.1 =
* Fixed: a finished "Merge all" was described by today's Safe mode setting rather than the one it ran with, so a Safe mode run could say copies had gone to quarantine after the setting was changed. Nothing was moved; only the wording was wrong.
* Fixed: undoing a merge no longer asks you to run the scans again; the restored copy is back in its groups straight away. Undoing an unused media or imported thumbnails clean-up says which check to run again.
* Settings now says where scan results are kept since 1.3.0.

= 1.3.0 =
* Changed: fingerprints (file sizes, hashes and visual fingerprints) now live in their own database table, which HONeill Media Duplicate Guard shares, instead of thousands of post meta rows. The first admin page load after updating moves them across (a couple of seconds on a site with 25,000 images); the scans don't need running again.
* Fixed: which copies show in a similar group with very many copies could change from one page load to the next; the oldest now always show first.
* If you go back to 1.2, run the exact and similar scans again.

= 1.2.0 =
* New: every image is fingerprinted as it is uploaded (its size and SHA-256 hash, and its original's when WordPress scaled it down), so new uploads need no scan and a new copy of an image shows on the Exact Duplicates tab straight away.
* New for developers: `Honeill_MDM::find_duplicates()` says whether a file is already in the library, and `Honeill_MDM::fingerprint_step()` fingerprints images uploaded before. HONeill Media Duplicate Guard uses them to warn before a duplicate is uploaded.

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

= 1.3.7 =
For sites whose database refused the plugin a table, or that run on a Windows server with capital letters in the table prefix. Nothing changes for others.

= 1.3.6 =
Coming from 1.3.4 or older, update soon if Polylang translates your media or an import added resized copies to your library: deleting one from Unused Media could take a file that pages still show. The update brings back what it can. From 1.3.5, only a date in the Clean-up Log changes.

= 1.3.5 =
Update soon if Polylang translates your media, or an import added resized copies to your library as items: deleting one from Unused Media could take a file that pages still show. The update gives translations their file back where it is still there. Recommended for every site.

= 1.3.4 =
Fixes rare cases where a merge could empty a page or setting, and lets Undo put it back: update before you press Undo on one. A copy that anything may still use is now kept, so a merge can keep more than before. Undo never touches what somebody wrote since. Recommended for every site.

= 1.3.3 =
Readme and link updates only. Nothing else changes.

= 1.3.2 =
Points to the companion plugin, HONeill Media Duplicate Guard. No code changes.

= 1.3.1 =
Wording fixes: a finished Merge all is described by the setting it ran with.

= 1.3.0 =
Fingerprints move into their own table, shared with HONeill Media Duplicate Guard. Nothing to scan again.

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
Tidier settings screen; one "No thanks" now covers every HONeill plugin.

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
