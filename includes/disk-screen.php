<?php
/**
 * The Disk Usage tab's screens: the folder check and its results, the files of one kind in one folder,
 * and the lists made from the disk measurement. What they show is worked out in disk.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Disk_Screen
{
    /** "12 files · 3.4 MB", or a dash for none. */
    private static function files_and_size(int $files, int $bytes): string
    {
        if ($files === 0) {
            return '—';
        }
        /* translators: 1: number of files, 2: their size (e.g. "3.4 MB"). */
        return sprintf(_n('%1$s file · %2$s', '%1$s files · %2$s', $files, 'honeill-media-duplicate-manager'), number_format_i18n($files), size_format($bytes, 1) ?: '0 B');
    }

    /** @return array<string,string> kind => what the screen calls it */
    private static function disk_kinds(): array
    {
        return array(
            'copy' => __('Resized copies not on record', 'honeill-media-duplicate-manager'),
            'sidecar' => __('WebP and AVIF copies', 'honeill-media-duplicate-manager'),
            'orphan' => __('Media files with no attachment', 'honeill-media-duplicate-manager'),
        );
    }

    private static function render_disk_tab(): void
    {
        $state = self::folder_scan();
        $folder = self::get_text('folder');
        if ($state && $folder !== '') {
            $folder = $folder === '.' ? '' : $folder;
            if (isset($state['dirs'][$folder])) {
                self::render_folder_files($folder, self::get_key('kind'));
                return;
            }
        }

        $progress = self::folder_progress($state);
        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Disk usage', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Goes through everything in the uploads folder and counts each file once, so the total can be checked against your host\'s figure. It also finds files that the media library has no record of. This only reads: nothing is changed or deleted.', 'honeill-media-duplicate-manager') . '</p>';
        self::render_progress_form(
            'honeill_mdm_scan_folders',
            $progress['done'],
            $progress['total'],
            $progress['remaining'] > 0,
            /* translators: 1: top-level folders checked so far, 2: top-level folders in the uploads folder. */
            __('Checked %1$s of %2$s top-level folders', 'honeill-media-duplicate-manager'),
            __('Check the next folders', 'honeill-media-duplicate-manager'),
            __('Check the whole uploads folder', 'honeill-media-duplicate-manager')
        );
        if ($state) {
            self::render_rescan_form(
                'honeill_mdm_scan_folders',
                __('The figures are kept until you check again. Check again after uploading, deleting or optimising a lot of media, restoring a backup or copying this site from another one.', 'honeill-media-duplicate-manager'),
                __('Check the uploads folder again', 'honeill-media-duplicate-manager'),
                __('Clear these figures and check the whole uploads folder again?', 'honeill-media-duplicate-manager')
            );
        }
        echo '</section>';

        if ($state && $state['top']) {
            self::render_folder_report($state);
            self::render_disk_clean($state);
        }
        self::render_measured_reports();
    }

    /** The folder scan's results: totals, a row per top-level folder, and where the files not on record are. */
    private static function render_folder_report(array $state): void
    {
        $finished = !empty($state['finished']);
        $all = self::empty_tally();
        $rows = array();
        foreach ($state['top'] as $key => $tally) {
            $files = 0;
            $bytes = 0;
            foreach ($tally as $kind => $pair) {
                $all[$kind][0] += (int) $pair[0];
                $all[$kind][1] += (int) $pair[1];
                $files += (int) $pair[0];
                $bytes += (int) $pair[1];
            }
            $rows[(string) $key] = array('files' => $files, 'bytes' => $bytes, 'tally' => $tally);
        }
        uasort($rows, static function (array $a, array $b): int {
            return $b['bytes'] <=> $a['bytes'];
        });
        $total_files = array_sum(array_column($all, 0));
        $total_bytes = array_sum(array_column($all, 1));
        $loose_files = $all['copy'][0] + $all['sidecar'][0] + $all['orphan'][0];
        $loose_bytes = $all['copy'][1] + $all['sidecar'][1] + $all['orphan'][1];
        $so_far = $finished ? '' : __('so far: the check isn\'t finished', 'honeill-media-duplicate-manager');

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('What is in the uploads folder', 'honeill-media-duplicate-manager') . '</h2>';
        if ($finished) {
            /* translators: %s: date and time the check finished. */
            echo '<p class="honeill-mdm-muted">' . esc_html(sprintf(__('As it was on %s.', 'honeill-media-duplicate-manager'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $state['finished']))) . '</p>';
        }
        echo '<div class="honeill-mdm-stats">';
        $files_note = static function (int $files) use ($so_far): string {
            /* translators: %s: number of files. */
            $note = sprintf(_n('%s file', '%s files', $files, 'honeill-media-duplicate-manager'), number_format_i18n($files));
            return $so_far === '' ? $note : $note . ' (' . $so_far . ')';
        };
        self::render_stat(__('Uploads folder', 'honeill-media-duplicate-manager'), size_format($total_bytes, 1) ?: '0 B', $files_note($total_files));
        self::render_stat(__('On record in the media library', 'honeill-media-duplicate-manager'), size_format($all['owned'][1], 1) ?: '0 B', $files_note($all['owned'][0]));
        self::render_stat(__('In media folders, not on record', 'honeill-media-duplicate-manager'), size_format($loose_bytes, 1) ?: '0 B', $files_note($loose_files));
        self::render_stat(__('Everything else', 'honeill-media-duplicate-manager'), size_format($all['other'][1], 1) ?: '0 B', $files_note($all['other'][0]));
        echo '</div>';

        if ($state['skipped']) {
            $names = array_map(static function ($dir): string {
                return $dir === '' ? '/' : (string) $dir;
            }, array_slice($state['skipped'], 0, 5));
            /* translators: 1: number of folders, 2: the first few of their names. */
            echo '<p class="honeill-mdm-card__warning">' . esc_html(sprintf(_n('%1$s folder could not be read or holds too many files to check, so it is not in these figures: %2$s', '%1$s folders could not be read or hold too many files to check, so they are not in these figures: %2$s', count($state['skipped']), 'honeill-media-duplicate-manager'), number_format_i18n(count($state['skipped'])), implode(', ', $names))) . '</p>';
        }

        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('The uploads folder, by folder', 'honeill-media-duplicate-manager') . '"><table class="widefat striped honeill-mdm-overview"><caption class="screen-reader-text">' . esc_html__('The uploads folder, by folder, largest first', 'honeill-media-duplicate-manager') . '</caption><thead><tr>';
        foreach (array(__('Folder', 'honeill-media-duplicate-manager'), __('Files', 'honeill-media-duplicate-manager'), __('Size', 'honeill-media-duplicate-manager'), __('On record', 'honeill-media-duplicate-manager'), __('Not on record', 'honeill-media-duplicate-manager'), __('Everything else', 'honeill-media-duplicate-manager')) as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $key => $row) {
            $tally = $row['tally'];
            $is_media = $tally['owned'][0] + $tally['copy'][0] + $tally['sidecar'][0] + $tally['orphan'][0] > 0;
            $quarantine = self::is_quarantine_name((string) $key);
            echo '<tr><th scope="row">' . esc_html($key === '' ? __('(files directly in the uploads folder)', 'honeill-media-duplicate-manager') : ($quarantine ? __('This plugin\'s quarantine', 'honeill-media-duplicate-manager') : $key));
            if ($quarantine) {
                echo '<br><span class="honeill-mdm-muted">' . esc_html__('Removed copies waiting to be deleted for good: see the Clean-up Log', 'honeill-media-duplicate-manager') . '</span>';
            } elseif (!$is_media && $key !== '') {
                echo '<br><span class="honeill-mdm-muted">' . esc_html__('Not part of the media library', 'honeill-media-duplicate-manager') . '</span>';
            }
            echo '</th>';
            echo '<td>' . esc_html(number_format_i18n($row['files'])) . '</td>';
            echo '<td>' . esc_html(size_format($row['bytes'], 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html($is_media ? self::files_and_size((int) $tally['owned'][0], (int) $tally['owned'][1]) : '—') . '</td>';
            echo '<td>' . esc_html($is_media ? self::files_and_size($tally['copy'][0] + $tally['sidecar'][0] + $tally['orphan'][0], $tally['copy'][1] + $tally['sidecar'][1] + $tally['orphan'][1]) : '—') . '</td>';
            echo '<td>' . esc_html(self::files_and_size((int) $tally['other'][0], (int) $tally['other'][1])) . '</td></tr>';
        }
        echo '</tbody></table></div></section>';

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Files the media library has no record of', 'honeill-media-duplicate-manager') . '</h2>';
        if ($loose_files === 0) {
            echo '<p class="honeill-mdm-muted">' . esc_html($finished ? __('None found: every media file in the media folders belongs to an attachment.', 'honeill-media-duplicate-manager') : __('None found so far.', 'honeill-media-duplicate-manager')) . '</p></section>';
            return;
        }
        $explained = array(
            'copy' => __('Smaller, scaled or rotated copies of an image that the image\'s own details don\'t list. Usually left behind by image sizes an earlier theme or plugin used.', 'honeill-media-duplicate-manager'),
            'sidecar' => __('Copies an optimisation plugin made beside the originals. They are served in place of the originals and are not in the media library.', 'honeill-media-duplicate-manager'),
            'orphan' => __('Media files that nothing in the media library refers to. Usually left behind when an attachment was removed without its files, or uploaded by FTP.', 'honeill-media-duplicate-manager'),
        );
        echo '<dl class="honeill-mdm-file-kinds">';
        foreach (self::disk_kinds() as $kind => $label) {
            echo '<dt>' . esc_html($label) . ': ' . esc_html(self::files_and_size((int) $all[$kind][0], (int) $all[$kind][1])) . '</dt><dd>' . esc_html($explained[$kind]) . '</dd>';
        }
        echo '</dl>';
        echo '<p class="honeill-mdm-muted">' . esc_html__('A page can still link to one of these files directly, so none of them is safe to delete just because it is listed here.', 'honeill-media-duplicate-manager') . '</p>';

        $dirs = $state['dirs'];
        uasort($dirs, static function (array $a, array $b): int {
            return ($b['copy'][1] + $b['sidecar'][1] + $b['orphan'][1]) <=> ($a['copy'][1] + $a['sidecar'][1] + $a['orphan'][1]);
        });
        $shown = array_slice($dirs, 0, self::DISK_ROWS, true);
        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Folders with files not on record', 'honeill-media-duplicate-manager') . '"><table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Folders with files not on record, largest first', 'honeill-media-duplicate-manager') . '</caption><thead><tr>';
        echo '<th scope="col">' . esc_html__('Folder', 'honeill-media-duplicate-manager') . '</th>';
        foreach (self::disk_kinds() as $label) {
            echo '<th scope="col">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($shown as $dir => $tally) {
            $dir = (string) $dir;
            $shown_as = $dir === '' ? __('(the uploads folder itself)', 'honeill-media-duplicate-manager') : $dir;
            echo '<tr><th scope="row">' . esc_html($shown_as) . '</th>';
            foreach (self::disk_kinds() as $kind => $label) {
                if (empty($tally[$kind][0])) {
                    echo '<td>—</td>';
                    continue;
                }
                $url = self::admin_url('disk', array('folder' => $dir === '' ? '.' : $dir, 'kind' => $kind));
                /* translators: 1: kind of file (e.g. "Resized copies not on record"), 2: folder name. */
                echo '<td><a href="' . esc_url($url) . '">' . esc_html(self::files_and_size((int) $tally[$kind][0], (int) $tally[$kind][1])) . '<span class="screen-reader-text">: ' . esc_html(sprintf(__('%1$s in %2$s: list them', 'honeill-media-duplicate-manager'), $label, $shown_as)) . '</span></a></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if (count($dirs) > count($shown)) {
            /* translators: 1: folders shown, 2: folders with files not on record. */
            echo '<p class="honeill-mdm-muted">' . esc_html(sprintf(__('The %1$s largest of %2$s folders are shown.', 'honeill-media-duplicate-manager'), number_format_i18n(count($shown)), number_format_i18n(count($dirs)))) . '</p>';
        }
        echo '</section>';
    }

    /**
     * The files of one kind in one folder, read from the folder as it is now (the scan keeps totals, not
     * names), largest first.
     */
    private static function render_folder_files(string $dir, string $kind): void
    {
        $kinds = self::disk_kinds();
        if (!isset($kinds[$kind])) {
            $kind = 'orphan';
        }
        $path = $dir === '' ? self::uploads_basedir() : self::uploads_basedir() . '/' . $dir;
        $shown_as = $dir === '' ? __('the uploads folder itself', 'honeill-media-duplicate-manager') : $dir;

        // ponytail: reads and sorts the whole folder for every page shown; fine for a month's uploads, a few seconds for 100,000 files. Keep the list between pages if that grates.
        $owned = self::owned_names($dir);
        $files = array();
        foreach ((array) self::list_folder($path) as $name) {
            $file = $path . '/' . $name;
            if (is_link($file) || !is_file($file)) {
                continue;
            }
            list($found, $owner) = self::file_kind((string) $name, $owned);
            if ($found === $kind) {
                $files[] = array((string) $name, (int) filesize($file), (int) filemtime($file), $owner);
            }
        }
        usort($files, static function (array $a, array $b): int {
            return $b[1] <=> $a[1] ?: strcmp($a[0], $b[0]);
        });

        $per_page = 50;
        $pages = max(1, (int) ceil(count($files) / $per_page));
        $page = max(1, min($pages, self::get_int('paged') ?: 1));
        $base_url = trailingslashit((string) (wp_get_upload_dir()['baseurl'] ?? '')) . ($dir === '' ? '' : $dir . '/');

        echo '<section class="honeill-mdm-panel">';
        echo '<p><a href="' . esc_url(self::admin_url('disk')) . '">&larr; ' . esc_html__('Back to disk usage', 'honeill-media-duplicate-manager') . '</a></p>';
        /* translators: 1: kind of file (e.g. "Media files with no attachment"), 2: folder name. */
        echo '<h2>' . esc_html(sprintf(__('%1$s in %2$s', 'honeill-media-duplicate-manager'), $kinds[$kind], $shown_as)) . '</h2>';
        if (!$files) {
            echo '<p class="honeill-mdm-muted">' . esc_html__('None there now. The folder has changed since it was checked: check the uploads folder again to bring the figures up to date.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        echo '<p class="honeill-mdm-muted">' . esc_html(self::files_and_size(count($files), (int) array_sum(array_column($files, 1)))) . '. ' . esc_html__('Read from the folder as it is now. Nothing here can be deleted from this screen.', 'honeill-media-duplicate-manager') . '</p>';

        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr($kinds[$kind]) . '"><table class="widefat striped"><thead><tr>';
        echo '<th scope="col">' . esc_html__('File', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Size', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Last changed', 'honeill-media-duplicate-manager') . '</th>';
        if ($kind !== 'orphan') {
            echo '<th scope="col">' . esc_html__('Made from', 'honeill-media-duplicate-manager') . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach (array_slice($files, ($page - 1) * $per_page, $per_page) as $row) {
            list($name, $bytes, $changed, $owner) = $row;
            echo '<tr><th scope="row"><a href="' . esc_url($base_url . rawurlencode($name)) . '" target="_blank" rel="noopener">' . esc_html($name) . ' <span class="screen-reader-text">' . esc_html__('(opens in a new tab)', 'honeill-media-duplicate-manager') . '</span></a></th>';
            echo '<td>' . esc_html(size_format($bytes, 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html(wp_date(get_option('date_format'), $changed)) . '</td>';
            if ($kind !== 'orphan') {
                $edit = $owner ? get_edit_post_link($owner) : '';
                $title = $owner ? wp_basename((string) get_attached_file($owner)) : '';
                echo '<td>' . ($edit ? '<a href="' . esc_url($edit) . '">' . esc_html($title) . '</a>' : esc_html($title !== '' ? $title : '—')) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        self::render_pagination('disk', $page, $pages, array('folder' => $dir === '' ? '.' : $dir, 'kind' => $kind));
        echo '</section>';
    }

    /** The reports made from the Overview's disk measurement: largest files, sizes no longer registered, originals beside a scaled copy. */
    private static function render_measured_reports(): void
    {
        global $wpdb;

        $measured = self::count_meta_rows(self::BYTES_META);
        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Largest files', 'honeill-media-duplicate-manager') . '</h2>';
        if ($measured === 0) {
            /* translators: %s: link to the Overview tab. */
            echo '<p class="honeill-mdm-muted">' . wp_kses_post(sprintf(__('Measure disk usage on the %s first: this list and the two below it come from that measurement.', 'honeill-media-duplicate-manager'), '<a href="' . esc_url(self::admin_url('overview')) . '">' . esc_html__('Overview tab', 'honeill-media-duplicate-manager') . '</a>')) . '</p></section>';
            return;
        }

        $types = array('all' => __('All', 'honeill-media-duplicate-manager'), 'image' => __('Images', 'honeill-media-duplicate-manager'), 'video' => __('Video', 'honeill-media-duplicate-manager'), 'other' => __('Everything else', 'honeill-media-duplicate-manager'));
        $type = self::get_key('type', 'all');
        $type = isset($types[$type]) ? $type : 'all';
        $where = array('all' => '', 'image' => "AND p.post_mime_type LIKE 'image/%'", 'video' => "AND p.post_mime_type LIKE 'video/%'", 'other' => "AND p.post_mime_type NOT LIKE 'image/%' AND p.post_mime_type NOT LIKE 'video/%'");

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Admin listing over this plugin's measurements; the interpolated clause is one of four fixed strings.
        $largest = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_mime_type, CAST(b.meta_value AS UNSIGNED) AS bytes
            FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = %s
            WHERE p.post_type = 'attachment' {$where[$type]}
            ORDER BY bytes DESC, p.ID ASC LIMIT %d",
            self::BYTES_META,
            self::DISK_ROWS
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        echo '<p class="honeill-mdm-muted">' . esc_html__('The attachments that take the most room, counting every file each one has: the original, its resized copies and any backups.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<ul class="subsubsub honeill-mdm-kinds">';
        $links = array();
        foreach ($types as $slug => $label) {
            $links[] = '<li><a href="' . esc_url(self::admin_url('disk', $slug === 'all' ? array() : array('type' => $slug))) . '"' . ($slug === $type ? ' class="current" aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo wp_kses_post(implode(' |</li>', $links)) . '</li></ul><div class="clear"></div>';

        if (!$largest) {
            echo '<p class="honeill-mdm-muted">' . esc_html__('Nothing of this kind has been measured.', 'honeill-media-duplicate-manager') . '</p></section>';
        } else {
            $limit = self::get_large_video_mb() * MB_IN_BYTES;
            echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Largest files', 'honeill-media-duplicate-manager') . '"><table class="widefat striped"><thead><tr>';
            foreach (array(__('Image', 'honeill-media-duplicate-manager'), __('File', 'honeill-media-duplicate-manager'), __('Type', 'honeill-media-duplicate-manager'), __('Dimensions', 'honeill-media-duplicate-manager'), __('Space', 'honeill-media-duplicate-manager'), __('Used in', 'honeill-media-duplicate-manager')) as $heading) {
                echo '<th scope="col">' . esc_html($heading) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($largest as $row) {
                $id = (int) $row->ID;
                $meta = wp_get_attachment_metadata($id);
                $edit = get_edit_post_link($id);
                $name = wp_basename((string) get_attached_file($id));
                $usage = get_post_meta($id, self::USAGE_META, true);
                echo '<tr><td class="honeill-mdm-unused__thumb">' . wp_get_attachment_image($id, array(60, 60), true, array('loading' => 'lazy')) . '</td>';
                echo '<th scope="row">' . ($edit ? '<a href="' . esc_url($edit) . '">' . esc_html($name) . '</a>' : esc_html($name));
                if (strpos((string) $row->post_mime_type, 'video/') === 0 && (int) $row->bytes > $limit) {
                    echo '<br><span class="honeill-mdm-muted">' . esc_html__('A large video. Compressing it, or hosting it on a video service and embedding it, would save this space.', 'honeill-media-duplicate-manager') . '</span>';
                }
                echo '</th>';
                echo '<td>' . esc_html((string) $row->post_mime_type) . '</td>';
                echo '<td>' . esc_html(is_array($meta) && !empty($meta['width']) && !empty($meta['height']) ? (int) $meta['width'] . ' × ' . (int) $meta['height'] : '—') . '</td>';
                echo '<td>' . esc_html(size_format((int) $row->bytes, 1) ?: '0 B') . '</td>';
                /* translators: %d: number of places this file is used. */
                $used_in = sprintf(_n('%d place', '%d places', (int) $usage, 'honeill-media-duplicate-manager'), (int) $usage);
                echo '<td>' . esc_html($usage === '' ? __('Not checked', 'honeill-media-duplicate-manager') : $used_in) . '</td></tr>';
            }
            echo '</tbody></table></div></section>';
        }

        $extra = self::disk_extra();
        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Sizes this site no longer registers', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p class="honeill-mdm-muted">' . esc_html__('Resized copies that images still have on record, in sizes that no theme or plugin on this site asks for now. WordPress keeps them until the image is deleted.', 'honeill-media-duplicate-manager') . '</p>';
        if ($extra === null) {
            /* translators: %s: link to the Overview tab. */
            echo '<p class="honeill-mdm-muted">' . wp_kses_post(sprintf(__('Not worked out yet: use "Measure disk usage again" on the %s.', 'honeill-media-duplicate-manager'), '<a href="' . esc_url(self::admin_url('overview')) . '">' . esc_html__('Overview tab', 'honeill-media-duplicate-manager') . '</a>')) . '</p></section>';
            return;
        }
        if (!$extra['sizes']) {
            echo '<p>' . esc_html__('None: every size on record is one this site still registers.', 'honeill-media-duplicate-manager') . '</p>';
        } else {
            $sizes = $extra['sizes'];
            uasort($sizes, static function (array $a, array $b): int {
                return $b[1] <=> $a[1];
            });
            echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Sizes this site no longer registers', 'honeill-media-duplicate-manager') . '"><table class="widefat striped honeill-mdm-overview"><thead><tr><th scope="col">' . esc_html__('Size name', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Files', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Space', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
            foreach (array_slice($sizes, 0, self::DISK_ROWS, true) as $size_name => $pair) {
                echo '<tr><th scope="row">' . esc_html((string) $size_name) . '</th><td>' . esc_html(number_format_i18n((int) $pair[0])) . '</td><td>' . esc_html(size_format((int) $pair[1], 1) ?: '0 B') . '</td></tr>';
            }
            echo '</tbody><tfoot><tr><th scope="row">' . esc_html__('Total', 'honeill-media-duplicate-manager') . '</th><td>' . esc_html(number_format_i18n((int) array_sum(array_column($sizes, 0)))) . '</td><td>' . esc_html(size_format((int) array_sum(array_column($sizes, 1)), 1) ?: '0 B') . '</td></tr></tfoot></table></div>';
        }
        echo '</section>';

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Originals kept beside a scaled copy', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p class="honeill-mdm-muted">' . esc_html__('When a very large image is uploaded, WordPress makes a smaller "scaled" copy to use on the site and keeps the full-size original next to it.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<p>' . esc_html($extra['originals'][0] ? self::files_and_size((int) $extra['originals'][0], (int) $extra['originals'][1]) : __('None.', 'honeill-media-duplicate-manager')) . '</p>';
        echo '</section>';
    }
}
