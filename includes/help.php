<?php
/**
 * The Help tab: getting started, each setting in plain English, troubleshooting, privacy, everything for
 * developers, and where to get help. The other screens stay for site owners; code samples live here.
 *
 * Shared across the HONeill plugins: everything above honeill_mdm_help_sections() is the same in each copy
 * apart from the prefix and text domain; honeill_mdm_help_sections() is this plugin's own content.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** The Help tab's address, optionally at one section: start, settings, troubleshooting, privacy, developers or support. */
function honeill_mdm_help_url($section = '') {
    return Honeill_MDM::admin_url('help') . ($section === '' ? '' : '#honeill-mdm-help-' . $section);
}

function honeill_mdm_help_tab() {
    $sections = honeill_mdm_help_sections();
    echo '<div class="honeill-mdm-help"><nav class="honeill-mdm-help__nav" aria-label="' . esc_attr__('Help topics', 'honeill-media-duplicate-manager') . '"><ul>';
    foreach ($sections as $id => $section) {
        echo '<li><a href="#honeill-mdm-help-' . esc_attr($id) . '">' . esc_html($section['title']) . '</a></li>';
    }
    echo '</ul></nav>';
    foreach ($sections as $id => $section) {
        echo '<section id="honeill-mdm-help-' . esc_attr($id) . '" aria-labelledby="honeill-mdm-help-' . esc_attr($id) . '-title">';
        echo '<h2 id="honeill-mdm-help-' . esc_attr($id) . '-title">' . esc_html($section['title']) . '</h2>';
        echo wp_kses_post($section['html']);
        if (isset($section['after']) && is_callable($section['after'])) {
            call_user_func($section['after']); // a form, which wp_kses_post() would strip
        }
        echo '</section>';
    }
    echo '</div>';
}

/** @param string[] $steps Plain text, in order. */
function honeill_mdm_help_steps(array $steps) {
    return '<ol><li>' . implode('</li><li>', array_map('esc_html', $steps)) . '</li></ol>';
}

/**
 * @param array<string,string> $terms Name => explanation, both plain text.
 * @param bool                 $code  Whether the names are code (hooks, functions, commands).
 */
function honeill_mdm_help_terms(array $terms, $code = false) {
    $html = '<dl>';
    foreach ($terms as $term => $text) {
        $html .= '<dt>' . ($code ? '<code>' . esc_html($term) . '</code>' : esc_html($term)) . '</dt><dd>' . esc_html($text) . '</dd>';
    }
    return $html . '</dl>';
}

function honeill_mdm_help_code($code) {
    return '<pre><code>' . esc_html($code) . '</code></pre>';
}

/** The usage statistics paragraph of "Privacy and your data": the same promise in every HONeill plugin. */
function honeill_mdm_help_statistics() {
    return '<p>' . esc_html__('Usage statistics are off unless an administrator turns them on. When they are on, the plugin sends its author, Hayden O\'Neill, a short technical report once a week: a random ID for the site, the plugin, WordPress, PHP and database versions, language, web server type, memory limit, whether it is a multisite network or a test site, and how many posts and media items it has. Your site\'s address, its content and anything about an individual visitor are not sent. Where the plugin can also send feature counts (a few figures about how it is used), that is a separate question, and they are only sent with their own yes. Turning statistics off, or deleting the plugin, asks for what was sent to be erased.', 'honeill-media-duplicate-manager')
        . ' <a href="' . esc_url(Honeill_MDM_Telemetry::PRIVACY_URL) . '" rel="noreferrer">' . esc_html__('What is sent and why', 'honeill-media-duplicate-manager') . '</a></p>';
}

/** The "Get help" section, the same in every HONeill plugin. */
function honeill_mdm_help_support($diagnostics_url) {
    return '<p>' . esc_html__('If something isn\'t working and Troubleshooting above doesn\'t cover it:', 'honeill-media-duplicate-manager') . '</p><ol>'
        . '<li>' . sprintf(
            /* translators: %s: link to the Diagnostics tab. */
            esc_html__('Open %s and copy the text under "Copy for support". Passwords, keys and IP addresses are already removed from it.', 'honeill-media-duplicate-manager'),
            '<a href="' . esc_url($diagnostics_url) . '">' . esc_html__('Diagnostics', 'honeill-media-duplicate-manager') . '</a>'
        ) . '</li>'
        . '<li>' . sprintf(
            /* translators: %s: link to the support forum. */
            esc_html__('Post it, with what you expected to happen, on the %s. It\'s free, and the plugin\'s author answers there.', 'honeill-media-duplicate-manager'),
            '<a href="https://wordpress.org/support/plugin/honeill-media-duplicate-manager/">' . esc_html__('plugin\'s support forum on WordPress.org', 'honeill-media-duplicate-manager') . '</a>'
        ) . '</li></ol>'
        . '<p>' . sprintf(
            /* translators: %s: link to GitHub. */
            esc_html__('Found a bug, or want to see how something works? The code and its issue list are on %s. Please report security problems privately, through the Security tab there, not on the forum.', 'honeill-media-duplicate-manager'),
            '<a href="https://github.com/haydenoneill/honeill-media-duplicate-manager">GitHub</a>'
        ) . '</p>';
}

/** @return array<string,array{title:string,html:string}> */
function honeill_mdm_help_sections() {
    $sections = array();

    $sections['start'] = array(
        'title' => __('Getting started', 'honeill-media-duplicate-manager'),
        'html' => '<p>' . esc_html__('This plugin finds images in your media library that are copies of each other, lets you choose which one to keep, points every page that used a copy at the one you kept, and then, if you want, deletes the copies. Take a full backup of your database and uploads before your first clean-up.', 'honeill-media-duplicate-manager') . '</p>'
            . honeill_mdm_help_steps(array(
                __('Open the Overview tab and click "Measure all". This measures how much space your images take and how much each kind of clean-up could free.', 'honeill-media-duplicate-manager'),
                __('Open Exact Duplicates and click "Scan all remaining". It works through the library in steps and shows its progress. On a big library, "Carry on in the background" keeps it going with the tab closed.', 'honeill-media-duplicate-manager'),
                __('Look at the first group. The copy suggested as "Master" is the one to keep; choose a different one if you prefer. Tick the copies to merge into it.', 'honeill-media-duplicate-manager'),
                __('Click "Preview" on the group to see every change a merge would make, then the button beside it to go ahead. New installs are in Safe mode, so pages are moved to the master and the copies are kept: nothing is removed, and "Undo" at the top of the page, or on the Clean-up Log tab, puts everything back.', 'honeill-media-duplicate-manager'),
                __('Check your site. When you are happy, choose quarantine under Settings → "When merging duplicates" and merge again. The copies then leave the media library and wait in quarantine for 30 days, during which the Clean-up Log can undo the merge; after that they are deleted for good and the space is freed.', 'honeill-media-duplicate-manager'),
                __('Then try Similar Images (resized or re-saved versions of the same picture; always check these by eye), Imported Thumbnails and Unused Media.', 'honeill-media-duplicate-manager'),
                __('Open Disk Usage and click "Check the whole uploads folder" to see what is really in the folder, folder by folder, including files the media library has no record of. Checking changes nothing; "Delete what was found", lower down the same tab, can then move leftover files to quarantine.', 'honeill-media-duplicate-manager'),
            ))
            . '<p>' . esc_html__('If a group isn\'t really duplicates, click "Ignore": it won\'t be shown again.', 'honeill-media-duplicate-manager') . '</p>'
            . '<p>' . esc_html__('To stop new duplicates getting in, add the companion plugin HONeill Media Duplicate Guard: it checks each image as it is uploaded and offers the copy already in the library. The two share their fingerprints, so nothing is scanned twice.', 'honeill-media-duplicate-manager') . '</p>',
    );

    $sections['settings'] = array(
        'title' => __('Settings explained', 'honeill-media-duplicate-manager'),
        'html' => honeill_mdm_help_terms(array(
            __('Visual match strictness', 'honeill-media-duplicate-manager') => __('How alike two pictures must be to count as "similar". Lower is stricter. Leave it at 6 to begin with; raise it only if obvious look-alikes are being missed, and expect more false matches if you do. After changing it, use "Start the similar scan again".', 'honeill-media-duplicate-manager'),
            __('Scan batch size', 'honeill-media-duplicate-manager') => __('How many images are checked in one step. Leave it at 75 unless scans stop with a time-out, which can happen with very large images or slow hosting; then lower it.', 'honeill-media-duplicate-manager'),
            __('When merging duplicates', 'honeill-media-duplicate-manager') => __('What a merge does with the copies once pages have been moved to the master. Safe mode leaves them in the media library; it is the default on new installs. The other choice moves them to quarantine: a private folder where they wait before they are deleted for good.', 'honeill-media-duplicate-manager'),
            __('Keep removed files in quarantine for', 'honeill-media-duplicate-manager') => __('How many days removed copies, unused media and leftover files wait in quarantine, and how long a clean-up can be undone. 30 unless you change it; a change applies to clean-ups from then on. Space is only freed when the time is up, or when you use "Delete for good now" on the Clean-up Log tab.', 'honeill-media-duplicate-manager'),
            __('Deep usage scan', 'honeill-media-duplicate-manager') => __('When working out where an image is used, also look in category and tag fields and descriptions, user profile fields and comments. Posts, custom fields (including ACF) and site options are always checked. Turn it on if your theme shows images chosen on categories or user profiles, or people send photos with reviews; it is slower on big sites.', 'honeill-media-duplicate-manager'),
            __('Point out videos larger than', 'honeill-media-duplicate-manager') => __('On the Disk Usage tab, a video over this many megabytes gets a note suggesting it is compressed or hosted on a video service. It only adds the note.', 'honeill-media-duplicate-manager'),
            __('Folders, file types and attachments to leave out', 'honeill-media-duplicate-manager') => __('Anything listed here is left out of the duplicate scans, Imported Thumbnails and Unused Media, and is never merged or deleted: a folder another plugin fills, a file type you don\'t want touched, or single images by their ID. Folders are inside the uploads folder, such as 2019/03.', 'honeill-media-duplicate-manager'),
            __('Other addresses this site has had', 'honeill-media-duplicate-manager') => __('If the site was built on a staging or temporary address, some links in the content may still use it. List that address here and those links count as the site\'s own, so a merge moves them. Links to any other address are never changed, but they do keep a copy of the same name from being removed.', 'honeill-media-duplicate-manager'),
            __('Show ignored groups again', 'honeill-media-duplicate-manager') => __('Brings back every group you chose "Ignore" for, so you can look at them afresh.', 'honeill-media-duplicate-manager'),
            __('Usage statistics', 'honeill-media-duplicate-manager') => __('Whether this site sends the plugin\'s author basic technical details once a week. Off unless you turn it on. See Privacy and your data below.', 'honeill-media-duplicate-manager'),
            __('What to record (Diagnostics tab)', 'honeill-media-duplicate-manager') => __('How much the plugin writes to its log. "Errors and warnings" is right for everyday use. Choose "Everything" while you look into a problem; it switches itself off after 24 hours.', 'honeill-media-duplicate-manager'),
        ))
            . '<h3>' . esc_html__('Words used on the tabs', 'honeill-media-duplicate-manager') . '</h3>'
            . honeill_mdm_help_terms(array(
                __('Master', 'honeill-media-duplicate-manager') => __('The copy that is kept. Everything that used the other copies is pointed at it. The suggestion is the copy already used on the site, then the highest resolution, then the oldest.', 'honeill-media-duplicate-manager'),
                __('Merge', 'honeill-media-duplicate-manager') => __('Keep one image and fold the ticked copies into it: every page, post and setting that uses a copy is moved over to the master, then the copies go to quarantine (or stay in the library, in Safe mode).', 'honeill-media-duplicate-manager'),
                __('Delete', 'honeill-media-duplicate-manager') => __('Remove files nothing uses: unused media, imported thumbnail records, leftover files. They go to quarantine first and are deleted for good when their time there is up.', 'honeill-media-duplicate-manager'),
                __('Ignore', 'honeill-media-duplicate-manager') => __('Say that a group is not duplicates. Nothing is changed; the group just stops being shown. Settings can bring ignored groups back.', 'honeill-media-duplicate-manager'),
                __('Background run', 'honeill-media-duplicate-manager') => __('A scan, or "Merge all", that the server carries on with by itself. While its tab is open it runs at full speed; with the tab closed it moves on whenever the site is visited or its scheduled tasks run. Its panel at the top of every tab shows how far it has got, and has Pause and Cancel. Cancel stops it within one step (usually ten seconds, at most about half a minute); what was already merged stays merged, and can be undone from the Clean-up Log.', 'honeill-media-duplicate-manager'),
                __('Quarantine', 'honeill-media-duplicate-manager') => __('Where anything the plugin removes waits before it is deleted for good. The files move to a folder inside the uploads folder whose address can\'t be guessed, and the attachment goes to the bin, so nothing on the site can show it. A page that still pointed at it shows a missing image, which is how you find out while it can still be put back.', 'honeill-media-duplicate-manager'),
                __('Merge all similar images', 'honeill-media-duplicate-manager') => __('On the Similar Images tab: merges every copy that is at least as similar to its group\'s suggested master as the percentage you choose (each copy shows its similarity). It runs in the background like "Merge all" on the Exact Duplicates tab and can be undone the same way. Similar images are not the same file, so check a few groups by eye first. The lowest percentage you can choose follows "Visual match strictness" in Settings.', 'honeill-media-duplicate-manager'),
            __('Ticking clean-ups', 'honeill-media-duplicate-manager') => __('On the Clean-up Log, tick the clean-ups you want and choose "Undo the ticked clean-ups" or "Delete what the ticked clean-ups put in quarantine, for good", then Apply. The box at the top of the list ticks every clean-up on the page.', 'honeill-media-duplicate-manager'),
            __('Clean-up Log', 'honeill-media-duplicate-manager') => __('The tab that lists every merge and removal: what was kept, what was removed, every page or setting that was changed and what it was changed from and to. "Undo" puts a clean-up back; a bulk action can be undone as one run; the whole log downloads as a CSV file.', 'honeill-media-duplicate-manager'),
                __('Preview', 'honeill-media-duplicate-manager') => __('A list of what a merge would do, worked out without changing anything: each page, field and setting it would rewrite, with the old and new value, and each file it would move to quarantine.', 'honeill-media-duplicate-manager'),
                __('Repoint', 'honeill-media-duplicate-manager') => __('The first half of a merge on its own: pages are moved to the master and no file is removed.', 'honeill-media-duplicate-manager'),
                __('Imported thumbnails', 'honeill-media-duplicate-manager') => __('Smaller sizes of a picture that an import or migration added to the media library as items of their own, such as "photo-300x200.jpg" next to "photo.jpg". They can be folded back into the original.', 'honeill-media-duplicate-manager'),
                __('Unused media', 'honeill-media-duplicate-manager') => __('Items the plugin could find no use of anywhere on the site. Always look before deleting: something used only in a theme file or by another plugin can\'t be seen.', 'honeill-media-duplicate-manager'),
                __('On record', 'honeill-media-duplicate-manager') => __('A file the media library knows belongs to an attachment: the original, its resized copies and any backups from image edits.', 'honeill-media-duplicate-manager'),
                __('Resized copies not on record', 'honeill-media-duplicate-manager') => __('Smaller, scaled or rotated copies of an image that are in the folder but that the image\'s own details don\'t list. Usually left behind by image sizes an earlier theme or plugin used.', 'honeill-media-duplicate-manager'),
                __('WebP and AVIF copies', 'honeill-media-duplicate-manager') => __('Copies an optimisation plugin made next to the originals, so browsers that can show them get a smaller file. They are not in the media library.', 'honeill-media-duplicate-manager'),
                __('Media files with no attachment', 'honeill-media-duplicate-manager') => __('Media in the uploads folder that nothing in the media library refers to: left behind when an attachment was removed without its files, or uploaded by FTP.', 'honeill-media-duplicate-manager'),
            )),
    );

    $sections['troubleshooting'] = array(
        'title' => __('Troubleshooting', 'honeill-media-duplicate-manager'),
        'html' => honeill_mdm_help_terms(array(
            __('A scan stops, or the page shows a time-out', 'honeill-media-duplicate-manager') => __('Click the scan button again: it carries on from where it stopped and never starts over. If it keeps stopping, lower "Scan batch size" in Settings.', 'honeill-media-duplicate-manager'),
            __('Do new uploads need scanning?', 'honeill-media-duplicate-manager') => __('No. Since version 1.2.0 every image is fingerprinted as it is uploaded, so the Exact Duplicates tab knows about it straight away. Images uploaded before then are picked up by the exact scan as usual.', 'honeill-media-duplicate-manager'),
            __('A background run isn\'t moving', 'honeill-media-duplicate-manager') => __('With its tab closed, a background run depends on WordPress\'s scheduled tasks, which only run when the site is visited (or when the server is set up to call them). Open the plugin\'s screen and leave it open: the run then moves by itself. If it says it stopped because several steps finished nothing, the Diagnostics tab says what went wrong.', 'honeill-media-duplicate-manager'),
            __('The screen says the results look as if they came with a copy of another site', 'honeill-media-duplicate-manager') => __('Scan results are kept with the site\'s content, so a staging copy or a migrated site arrives with the results of the site it was copied from. They describe that site\'s files. Use "Clear the results and start again"; or, if the site only changed its address and the files are the same, "These results are this site\'s".', 'honeill-media-duplicate-manager'),
            __('The content still has links to an old address', 'honeill-media-duplicate-manager') => __('A link written with a staging, temporary or old address is taken for another website\'s: a merge doesn\'t change it, and keeps the copy it seems to point at. Add the address under Settings → "Other addresses this site has had" before you merge, and those links count as this site\'s own and are moved.', 'honeill-media-duplicate-manager'),
            __('A copy was kept instead of removed', 'honeill-media-duplicate-manager') => __('Just before removing a copy the plugin checks once more whether anything might still show it. If something does that it can\'t safely change, such as a theme or plugin setting that stores only the image\'s number, or a link written in an unusual way, the copy is kept and the message says why. The Diagnostics tab lists where each one is used, under "still_used_in". Replace the image by hand there, then merge again.', 'honeill-media-duplicate-manager'),
            __('An item isn\'t offered as a duplicate, though its file is the same', 'honeill-media-duplicate-manager') => __('Translation plugins such as WPML and Polylang give an image a record of its own for each language, all on one file. Those aren\'t copies: nothing would be saved by merging them, and a translated page may need its own. They are left out of the groups, and a merge leaves them alone. A real copy is only offered with images in its own language, because a gallery may leave out the others.', 'honeill-media-duplicate-manager'),
            __('"Undo", "Delete for good now" or a merge says that something else hasn\'t finished', 'honeill-media-duplicate-manager') => __('Two at once could take the same images, so one waits for the other. A merge by hand, yours or another person\'s, takes a few seconds: try again then. A "Merge all" run has finished when its panel says so, or when you press Cancel there: what it has merged so far stays, and can be undone.', 'honeill-media-duplicate-manager'),
            __('A clean-up stays in quarantine past its date', 'honeill-media-duplicate-manager') => __('The image that was kept no longer exists, so what the clean-up holds may be the last copy of the picture. It isn\'t deleted by itself. "Undo" brings the copy back, with the pages that used it; "Delete for good now" on that clean-up deletes it.', 'honeill-media-duplicate-manager'),
            __('An old image still shows after a merge', 'honeill-media-duplicate-manager') => __('Clear your page cache and your page builder\'s own cache (for example Elementor → Tools → Regenerate Files). Some builders keep a rendered copy of each page that only they can refresh.', 'honeill-media-duplicate-manager'),
            __('"Undo" isn\'t offered for a clean-up', 'honeill-media-duplicate-manager') => __('A clean-up can be undone while what it removed is still in quarantine: 30 days unless you changed it in Settings. After that the files have been deleted for good and only a backup can bring them back. The Clean-up Log shows the date for each one. It is also refused if one of the files it would point pages at is no longer there.', 'honeill-media-duplicate-manager'),
            __('Undo says a place was left as it is', 'honeill-media-duplicate-manager') => __('Undo puts each page, field and setting back exactly as it was before the clean-up, but only if nothing has changed it since. One that somebody has edited is left alone, so the edit isn\'t lost, and so is an alt text or caption that has been rewritten: put the image back by hand there. One that a later clean-up changed goes back if you undo that clean-up first, so undo newest first. The entry\'s details in the Clean-up Log say which places were left.', 'honeill-media-duplicate-manager'),
            __('Undo says the database refused to put a place back', 'honeill-media-duplicate-manager') => __('Nothing is lost: the old value is still in the Clean-up Log. Press Undo again. If it is refused again, the value is probably larger than your database accepts in one go: ask your host to raise max_allowed_packet, then press Undo once more before the clean-up\'s time is up.', 'honeill-media-duplicate-manager'),
            __('Undo says a file can\'t be put back because another file has its name', 'honeill-media-duplicate-manager') => __('Something was uploaded with the same file name while the copy was in quarantine. Rename or remove the newer file, then press Undo again.', 'honeill-media-duplicate-manager'),
            __('An image went missing from a page after a clean-up', 'honeill-media-duplicate-manager') => __('Something used the file in a way the plugin couldn\'t see, such as a theme file or a stylesheet. Open the Clean-up Log, search for the file\'s name and press Undo on that clean-up: the file goes back where it was. If it can no longer be undone and the picture is only missing at one size, that size can be made again from the picture itself, with a plugin such as Regenerate Thumbnails.', 'honeill-media-duplicate-manager'),
            __('A clean-up stopped part-way, and a copy shows as a broken image in the library', 'honeill-media-duplicate-manager') => __('Your server ended the request while the copy was on its way to quarantine. It puts itself right: a quarter of an hour later, as soon as you open this screen, or with the daily task, the copy is back in the library with its files. Then merge again.', 'honeill-media-duplicate-manager'),
            __('The disk didn\'t get any emptier after a clean-up', 'honeill-media-duplicate-manager') => __('Removed files wait in quarantine first, inside the uploads folder, so they still take up space. It is freed when their time is up, or straight away with "Delete everything in quarantine for good now" on the Clean-up Log tab.', 'honeill-media-duplicate-manager'),
            __('Something in quarantine is past its date', 'honeill-media-duplicate-manager') => __('Quarantine is emptied by WordPress\'s scheduled tasks, once a day. If your site\'s scheduled tasks aren\'t running, use the button on the Clean-up Log tab and ask your host about WP-Cron.', 'honeill-media-duplicate-manager'),
            __('WordPress\'s media bin shows items with no picture', 'honeill-media-duplicate-manager') => __('If your site keeps a media bin, copies in quarantine are listed there too, because the bin is where their records wait. "Restore" there puts one back properly, files and all; "Delete permanently" deletes it and its quarantined files. The Clean-up Log is the better place to do either.', 'honeill-media-duplicate-manager'),
            __('Images are listed as skipped on the Similar Images tab', 'honeill-media-duplicate-manager') => __('The reason is shown next to each: the file is missing from the server, is too large to open in the server\'s memory, or is a type that can\'t be compared by eye (such as SVG). Skipped images are still checked for exact copies. Fix the cause and click "Retry these images".', 'honeill-media-duplicate-manager'),
            __('Two different pictures were matched as similar', 'honeill-media-duplicate-manager') => __('Similar matches are a suggestion, never a certainty: click "Keep all" on the group. If it happens a lot, lower "Visual match strictness" and start the similar scan again.', 'honeill-media-duplicate-manager'),
            __('An image I use is listed under Unused Media', 'honeill-media-duplicate-manager') => __('It is used somewhere the plugin can\'t read: hard-coded in a theme file, in another plugin\'s own tables, or in comments, category descriptions and fields, or profile fields with "Deep usage scan" off. Turn that on and click "Check usage again from the start"; leave anything you aren\'t sure about.', 'honeill-media-duplicate-manager'),
            __('The numbers on the Overview tab look out of date', 'honeill-media-duplicate-manager') => __('They are measured when you ask, not continuously. Click "Measure all" to include images added since the last measurement, or "Measure disk usage again" to measure everything afresh.', 'honeill-media-duplicate-manager'),
            __('The disk figure doesn\'t match my host\'s', 'honeill-media-duplicate-manager') => __('The Overview adds up the files that belong to attachments. Your host counts everything in the uploads folder, and usually the rest of the site and the database as well. The Disk Usage tab counts every file in the uploads folder once: compare that with your host\'s figure for the same folder.', 'honeill-media-duplicate-manager'),
            __('Disk Usage lists a file as not on record, but a page uses it', 'honeill-media-duplicate-manager') => __('That can happen: a page can link straight to a file the media library doesn\'t know about. The lists say what the media library has on record, not what your pages use. "Remove what was found" looks each file up in the site\'s content first: a link to an image\'s leftover size is moved to a size the image still has, and a file with no image behind it is left alone if anything links to it.', 'honeill-media-duplicate-manager'),
            __('A disk clean-up left some files where they were', 'honeill-media-duplicate-manager') => __('Either something on the site still links to them, or they had changed between being listed and being moved. Check the uploads folder again to see what is left.', 'honeill-media-duplicate-manager'),
            __('The results look wrong after restoring a backup or copying the site', 'honeill-media-duplicate-manager') => __('Scan results are stored with the site\'s content, so a restored or copied site still has the results from before, even though its files may differ. Every scan has a "start again" button under it (on the Overview, Exact Duplicates, Similar Images, Imported Thumbnails, Unused Media and Disk Usage tabs): it clears what was stored and scans everything afresh.', 'honeill-media-duplicate-manager'),
            __('Site Health says the plugin can\'t find similar images on this server', 'honeill-media-duplicate-manager') => __('Comparing pictures by eye needs PHP\'s GD or Imagick extension. Ask your host to enable one. Exact duplicates don\'t need either.', 'honeill-media-duplicate-manager'),
            __('"The plugin\'s database tables don\'t exist"', 'honeill-media-duplicate-manager') => __('The site\'s database user isn\'t allowed to create tables. Ask your host to allow it: the plugin makes them the next time an admin page opens. Nothing is scanned or removed until then.', 'honeill-media-duplicate-manager'),
        )),
    );

    $sections['privacy'] = array(
        'title' => __('Privacy and your data', 'honeill-media-duplicate-manager'),
        'html' => '<p>' . esc_html__('Everything happens on your own server. Your images are never uploaded or sent anywhere to be compared, and nothing about your visitors is involved at all.', 'honeill-media-duplicate-manager') . '</p>'
            . '<p>' . esc_html__('The plugin stores a fingerprint and a file size for each image it has scanned, your settings, a history and a log of clean-ups (when, who ran it, what was removed and what was changed) and, while a clean-up can still be undone, the earlier contents of the pages and settings it changed. Both name the administrator who ran each clean-up, and WordPress\'s Export Personal Data and Erase Personal Data tools include them.', 'honeill-media-duplicate-manager') . '</p>'
            . honeill_mdm_help_statistics()
            . '<p>' . esc_html__('Deleting the plugin removes all of that from this site, and deletes for good whatever is still in quarantine. The fingerprint table stays while HONeill Media Duplicate Guard is installed, as it uses it too. Undo anything you want to keep before you delete the plugin.', 'honeill-media-duplicate-manager') . '</p>',
    );

    $sections['developers'] = array(
        'title' => __('For developers', 'honeill-media-duplicate-manager'),
        'html' => '<h3>' . esc_html__('Hooks', 'honeill-media-duplicate-manager') . '</h3>'
            . honeill_mdm_help_terms(array(
                'honeill_mdm_merged' => __('Action: after copies are merged into an image. Arguments: the kept attachment ID, the merged IDs, the references that were changed. Unless Safe mode is on, the merged attachments are then in quarantine: their records are in the bin until they are deleted for good.', 'honeill-media-duplicate-manager'),
                'honeill_mdm_cleaned' => __('Action: after any clean-up. Arguments: its type (merge, repoint, unused, thumbnails or disk), how many items, and how many bytes went to quarantine.', 'honeill-media-duplicate-manager'),
                'honeill_mdm_log_days, honeill_mdm_log_max_rows' => __('Filters: how long diagnostics are kept (30 days) and how many (1,000).', 'honeill-media-duplicate-manager'),
            ), true)
            . honeill_mdm_help_code("add_action( 'honeill_mdm_merged', function ( \$keep_id, \$merged_ids, \$references ) {\n    // purge your CDN, or clear a cache keyed on attachment IDs\n}, 10, 3 );")
            . '<h3>' . esc_html__('Reading the figures', 'honeill-media-duplicate-manager') . '</h3>'
            . honeill_mdm_help_code("\$stats = Honeill_MDM::stats();\n\$history = Honeill_MDM::cleanup_history(); // latest 100 clean-ups, newest first\n\$totals = Honeill_MDM::cleanup_totals( strtotime( '-30 days' ) ); // count, bytes, runs")
            . '<p>' . esc_html__('The names used before version 0.14.0 (the Honeill_Media_Duplicate_Manager class and the honeill_media_duplicate_manager_merged and _cleaned actions) still work, but are deprecated: move to the new names when you next touch the code.', 'honeill-media-duplicate-manager') . '</p>'
            . '<h3>WP-CLI</h3>'
            . honeill_mdm_help_code("wp honeill-mdm report\nwp honeill-mdm scan\nwp honeill-mdm scan --exact --restart\nwp honeill-mdm merge --exact --dry-run\nwp honeill-mdm merge --exact --yes\nwp honeill-mdm stats --format=json\nwp honeill-mdm diagnostics\nwp honeill-mdm diagnostics clear")
            . '<p>' . esc_html__('"scan" runs the exact and similar scans to the end (or the ones you name: --exact, --similar, --thumbnails, --disk, --usage, --folders). "merge --exact" merges every exact duplicate group into its suggested master and asks first unless you add --yes; what happens to the copies follows the setting (quarantine, or nothing in Safe mode), and every merge is in the Clean-up Log, where it can be undone. Similar images are only ever merged by hand.', 'honeill-media-duplicate-manager') . '</p>'
            . '<p>' . sprintf(
                /* translators: %s: link to the developer documentation. */
                esc_html__('What gets repointed, and how the plugin is put together, is in the %s.', 'honeill-media-duplicate-manager'),
                '<a href="https://github.com/haydenoneill/honeill-media-duplicate-manager#readme">' . esc_html__('developer documentation on GitHub', 'honeill-media-duplicate-manager') . '</a>'
            ) . '</p>',
    );

    $sections['support'] = array(
        'title' => __('Get help', 'honeill-media-duplicate-manager'),
        'html' => honeill_mdm_help_support(Honeill_MDM::admin_url('diagnostics')),
    );

    return $sections;
}
