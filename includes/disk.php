<?php
/**
 * What the Disk Usage tab reports on: a walk through the uploads folder that counts every file once and
 * says what each one is, and what the disk measurement notes besides sizes (files in sizes the site no
 * longer registers, originals kept beside a scaled copy). Read-only: nothing here changes or deletes a
 * file. The tab's screens are in disk-screen.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Disk
{
    /** The folder scan's saved state and results, or null before its first run. */
    private static function folder_scan(): ?array
    {
        $state = get_option(self::OPT_FOLDERS, null);
        return is_array($state) && isset($state['stack'], $state['top'], $state['dirs']) ? $state : null;
    }

    /** A scan about to start: the folders that hold attachments are read from the database once. */
    private static function new_folder_scan(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of the folders attachments are in, at the start of a scan.
        $dirs = $wpdb->get_col("SELECT DISTINCT LEFT(meta_value, CHAR_LENGTH(meta_value) - CHAR_LENGTH(SUBSTRING_INDEX(meta_value, '/', -1)) - 1) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE '%/%'");

        return array(
            'started' => time(),
            'finished' => 0,
            'stack' => array(array('', '')),
            'media' => array_fill_keys(array_map('strval', (array) $dirs), 1),
            'top' => array(),
            'dirs' => array(),
            'folders' => 0,
            'done' => 0,
            'skipped' => array(),
        );
    }

    private static function uploads_basedir(): string
    {
        return untrailingslashit(wp_normalize_path((string) (wp_get_upload_dir()['basedir'] ?? '')));
    }

    /**
     * The names in one folder, sorted so the walk can carry on after any of them. Null when the folder
     * can't be read, or holds more names than can sensibly be sorted in memory.
     *
     * @return string[]|null
     */
    private static function list_folder(string $path): ?array
    {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable folder is reported in the results, not as a PHP warning.
        $handle = is_dir($path) ? @opendir($path) : false;
        if (!$handle) {
            return null;
        }
        $names = array();
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $names[] = $name;
            // ponytail: one folder's names are sorted in memory; beyond this many it is left out and reported. Stream and tally unsorted if such folders turn up.
            if (count($names) > self::FOLDER_MAX_FILES) {
                closedir($handle);
                return null;
            }
        }
        closedir($handle);
        sort($names, SORT_STRING);

        return $names;
    }

    /** Where to carry on in a sorted list of names: the index of the first one after $after. */
    private static function position_after(array $names, string $after): int
    {
        if ($after === '') {
            return 0;
        }
        $low = 0;
        $high = count($names);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if (strcmp((string) $names[$mid], $after) <= 0) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        return $low;
    }

    /** Folders where the media library keeps files: the uploads folder itself, year/month folders, and any folder an attachment is in. */
    private static function is_media_folder(string $dir, array $state): bool
    {
        return $dir === '' || isset($state['media'][$dir]) || preg_match('#^\d{4}/\d{2}$#', $dir) === 1;
    }

    /**
     * Every file name in one uploads folder that an attachment has on record (its main file, generated
     * sizes, the original of a scaled upload, backups from image edits), with the attachment it belongs to.
     *
     * @return array<string,int> file name => attachment ID
     */
    private static function owned_names(string $dir): array
    {
        global $wpdb;

        $prefix = $dir === '' ? '' : $wpdb->esc_like($dir) . '/';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The attachments in one folder, read while that folder is walked.
        $ids = array_map('absint', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s AND meta_value NOT LIKE %s ORDER BY post_id ASC",
            $prefix . '%',
            $prefix . '%/%'
        )));

        $names = array();
        foreach (array_chunk($ids, 500) as $chunk) {
            update_meta_cache('post', $chunk);
            foreach ($chunk as $id) {
                foreach (self::attachment_files($id) as $file) {
                    $name = wp_basename($file);
                    if (!isset($names[$name])) {
                        $names[$name] = $id;
                    }
                }
                wp_cache_delete($id, 'post_meta'); // a folder can hold thousands of attachments: don't keep their details in memory
            }
        }

        return $names;
    }

    /**
     * The image a file name says it was made from, if that image is on record here: "-300x200" (also
     * "@2x"), "-scaled" or "-rotated" before the extension. Returns the owner's attachment ID, or 0.
     *
     * @param array<string,int> $owned
     */
    private static function copy_owner(string $name, array $owned): int
    {
        $bases = self::variant_base_names((string) preg_replace('/@2x(\.[a-z0-9]+)$/i', '$1', $name));
        if (preg_match('/^(.+)-(?:scaled|rotated)(\.[a-z0-9]+)$/i', $name, $m)) {
            $bases[] = $m[1] . $m[2];
        }
        foreach ($bases as $base) {
            if (isset($owned[$base])) {
                return (int) $owned[$base];
            }
        }
        return 0;
    }

    /**
     * What one file in a media folder is, given the names attachments have on record there:
     * 'owned'; 'copy' (a resized, scaled or rotated copy of an image on record, which the image's own
     * details don't list); 'sidecar' (a WebP or AVIF copy another plugin made of either of those);
     * 'orphan' (a media file nothing has on record); or 'other' (not a media file).
     *
     * @param array<string,int> $owned
     * @return array{0:string,1:int} the kind, and the attachment it belongs to (0 when none)
     */
    private static function file_kind(string $name, array $owned): array
    {
        if (isset($owned[$name])) {
            return array('owned', (int) $owned[$name]);
        }

        // photo.jpg.webp beside photo.jpg, or photo.webp beside photo.jpg: an optimisation plugin's copy.
        if (preg_match('/^(.+)\.(?:webp|avif)$/i', $name, $m)) {
            $candidates = array($m[1]);
            foreach (array('jpg', 'jpeg', 'png', 'gif', 'JPG', 'JPEG', 'PNG', 'GIF') as $extension) {
                $candidates[] = $m[1] . '.' . $extension;
            }
            foreach ($candidates as $candidate) {
                $owner = isset($owned[$candidate]) ? (int) $owned[$candidate] : self::copy_owner($candidate, $owned);
                if ($owner) {
                    return array('sidecar', $owner);
                }
            }
        }

        $owner = self::copy_owner($name, $owned);
        if ($owner) {
            return array('copy', $owner);
        }

        return array(wp_check_filetype($name)['type'] ? 'orphan' : 'other', 0);
    }

    /** @return array<string,array{0:int,1:int}> files and bytes for each kind of file */
    private static function empty_tally(): array
    {
        return array('owned' => array(0, 0), 'copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(0, 0), 'other' => array(0, 0));
    }

    /**
     * One time-boxed slice of the walk through the uploads folder. The walk goes through each folder's
     * names in order and remembers the last one it dealt with at every level, so the next slice carries
     * on from exactly there and no file is counted twice or missed.
     */
    private static function folders_step(float $budget): void
    {
        $deadline = microtime(true) + $budget;
        $state = self::folder_scan();
        if ($state === null) {
            $state = self::new_folder_scan();
        } elseif (!empty($state['finished'])) {
            return;
        }

        $base = self::uploads_basedir();
        $lists = array();
        $at = array();
        $owned = array();
        $owned_for = null;
        $turns = 0;

        while ($state['stack']) {
            $level = count($state['stack']) - 1;
            list($dir, $after) = $state['stack'][$level];
            $path = $dir === '' ? $base : $base . '/' . $dir;

            if (!array_key_exists($dir, $lists)) {
                $lists[$dir] = self::list_folder($path);
                $at[$dir] = $lists[$dir] === null ? 0 : self::position_after($lists[$dir], (string) $after);
                if ($lists[$dir] === null) {
                    $state['skipped'][] = $dir;
                } elseif ($dir === '' && $after === '') {
                    $state['folders'] = count(array_filter($lists[$dir], static function ($name) use ($path): bool {
                        return is_dir($path . '/' . $name) && !is_link($path . '/' . $name);
                    }));
                }
            }

            if ($lists[$dir] === null || $at[$dir] >= count($lists[$dir])) {
                unset($lists[$dir], $at[$dir]);
                array_pop($state['stack']);
                if ($level === 1) {
                    $state['done']++;
                }
            } else {
                $name = (string) $lists[$dir][$at[$dir]++];
                $state['stack'][$level][1] = $name;
                $file = $path . '/' . $name;

                if (is_link($file)) {
                    // Links are neither followed nor counted: what they point at is counted where it really is, or isn't in uploads at all.
                    $kind = '';
                } elseif (is_dir($file)) {
                    $state['stack'][] = array($dir === '' ? $name : $dir . '/' . $name, '');
                    $kind = '';
                } elseif (is_file($file)) {
                    $kind = 'other';
                    if (self::is_media_folder($dir, $state)) {
                        if ($owned_for !== $dir) {
                            $owned = self::owned_names($dir);
                            $owned_for = $dir;
                        }
                        $kind = self::file_kind($name, $owned)[0];
                    }
                } else {
                    $kind = '';
                }

                if ($kind !== '') {
                    $bytes = (int) filesize($file);
                    $key = $dir === '' ? '' : explode('/', $dir, 2)[0];
                    if (!isset($state['top'][$key])) {
                        $state['top'][$key] = self::empty_tally();
                    }
                    $state['top'][$key][$kind][0]++;
                    $state['top'][$key][$kind][1] += $bytes;
                    if ($kind === 'copy' || $kind === 'sidecar' || $kind === 'orphan') {
                        if (!isset($state['dirs'][$dir])) {
                            $state['dirs'][$dir] = array('copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(0, 0));
                        }
                        $state['dirs'][$dir][$kind][0]++;
                        $state['dirs'][$dir][$kind][1] += $bytes;
                    }
                }
            }

            if (++$turns % self::$folder_slice === 0 && microtime(true) >= $deadline) {
                break;
            }
        }

        if (!$state['stack']) {
            $state['finished'] = time();
            Honeill_MDM_Logger::info('scan_folders', __('The uploads folder check finished.', 'honeill-media-duplicate-manager'), array('folders' => (int) $state['folders'], 'skipped' => count($state['skipped'])));
        }
        update_option(self::OPT_FOLDERS, $state, false);
    }

    /**
     * How far the folder scan has got, in top-level folders (the only total known before the walk ends).
     *
     * @return array{done:int,total:int,remaining:int}
     */
    private static function folder_progress(?array $state): array
    {
        if ($state === null) {
            $base = self::uploads_basedir();
            $names = (array) self::list_folder($base);
            $total = max(1, count(array_filter($names, static function ($name) use ($base): bool {
                return is_dir($base . '/' . $name) && !is_link($base . '/' . $name);
            })));
            return array('done' => 0, 'total' => $total, 'remaining' => $total);
        }

        $total = max(1, (int) $state['folders']);
        if (!empty($state['finished'])) {
            return array('done' => $total, 'total' => $total, 'remaining' => 0);
        }
        $done = min($total - 1, (int) $state['done']);

        return array('done' => max(0, $done), 'total' => $total, 'remaining' => max(1, $total - $done));
    }

    /** Check the uploads folder (the form's own submit; the background loop uses ajax_scan_step()). */
    public static function scan_folders(): void
    {
        self::verify_action('honeill_mdm_scan_folders');
        self::folders_step(self::SCAN_TIME_BUDGET);

        $progress = self::folder_progress(self::folder_scan());
        $args = array('honeill_mdm_notice' => $progress['remaining'] > 0 ? 'survey_batch' : 'scan_complete');
        if ($progress['remaining'] > 0 && self::post_flag('scan_all')) {
            $args['honeill_mdm_auto'] = 1;
        }
        wp_safe_redirect(self::admin_url('disk', $args));
        exit;
    }

    /**
     * What the disk measurement notes besides each attachment's size: files in sizes the site no longer
     * registers, and the original kept beside a "scaled" upload. A file two sizes share is counted once,
     * and never as unregistered when a registered size uses it too.
     *
     * @param array{originals:array{0:int,1:int},sizes:array<string,array{0:int,1:int}>} $extra
     */
    private static function measure_extras(int $id, array &$extra): void
    {
        $meta = wp_get_attachment_metadata($id);
        $file = (string) get_attached_file($id);
        if (!is_array($meta) || $file === '' || self::shares_file($id)) {
            return;
        }
        $dir = dirname($file);

        if (!empty($meta['original_image'])) {
            $original = $dir . '/' . wp_basename((string) $meta['original_image']);
            if (is_file($original)) {
                $extra['originals'][0]++;
                $extra['originals'][1] += (int) filesize($original);
            }
        }

        $registered = wp_get_registered_image_subsizes();
        $in_use = array(wp_basename($file) => true);
        foreach ((array) ($meta['sizes'] ?? array()) as $size_name => $size) {
            if (isset($registered[$size_name]) && !empty($size['file'])) {
                $in_use[wp_basename((string) $size['file'])] = true;
            }
        }
        foreach ((array) ($meta['sizes'] ?? array()) as $size_name => $size) {
            $name = empty($size['file']) ? '' : wp_basename((string) $size['file']);
            if ($name === '' || isset($in_use[$name]) || !is_file($dir . '/' . $name)) {
                continue;
            }
            $in_use[$name] = true;
            $size_name = (string) $size_name;
            if (!isset($extra['sizes'][$size_name])) {
                $extra['sizes'][$size_name] = array(0, 0);
            }
            $extra['sizes'][$size_name][0]++;
            $extra['sizes'][$size_name][1] += (int) filesize($dir . '/' . $name);
        }
    }

    /** @return array{originals:array{0:int,1:int},sizes:array<string,array{0:int,1:int}>}|null null until a measurement has noted them */
    private static function disk_extra(): ?array
    {
        $extra = get_option(self::OPT_DISK_EXTRA, null);
        return is_array($extra) && isset($extra['originals'], $extra['sizes']) ? $extra : null;
    }

    private static function get_large_video_mb(): int
    {
        return max(1, min(100000, (int) get_option(self::OPT_LARGE_VIDEO, self::DEFAULT_LARGE_VIDEO)));
    }
}
