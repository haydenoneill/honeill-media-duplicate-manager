<?php
/**
 * Repointing the site to the image being kept: posts, every meta table, resized files, ACF fields and
 * Elementor data, with the caches that have to be cleared afterwards.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Replace
{
    /**
     * Repoint (or, with $dry_run, just count) every reference to $old_id.
     * Pass $new_id = 0 with $dry_run to count references without a target.
     *
     * @return int Number of rows (posts and meta/option rows) that reference $old_id.
     */
    private static function replace_attachment_references(int $old_id, int $new_id, bool $dry_run = false, bool $skip_user_and_term_meta = false, bool $ids_only = false): int
    {
        global $wpdb;

        $was_counting = self::$counting;
        self::$counting = $dry_run && $new_id === 0;

        // $ids_only: the old file stays on disk, so its URLs keep working and only IDs need moving.
        $url_map = $ids_only ? array() : self::build_url_map($old_id, $new_id);
        $path_seed = $ids_only ? '' : self::path_seed($old_id);
        self::$resized = $ids_only ? null : self::build_resized_context($old_id, $new_id);
        $was_seed = self::$seed;
        self::$seed = self::path_seed($old_id);

        $count = self::replace_in_posts($old_id, $new_id, $url_map, $path_seed, $dry_run);

        foreach (self::meta_tables() as $t) {
            if ($skip_user_and_term_meta && ($t[0] === $wpdb->termmeta || $t[0] === $wpdb->usermeta)) {
                continue;
            }
            $count += self::replace_in_meta_table($t[0], $t[1], $t[2], $t[3], $t[4], $old_id, $new_id, $url_map, $path_seed, $dry_run);
        }

        self::$resized = null;
        self::$seed = $was_seed;
        self::$counting = $was_counting;

        return $count;
    }

    /**
     * Before an attachment is deleted, drop any of its generated sizes, original or backup files that are
     * another attachment's own file (common with imported thumbnails, or after regenerating), so WordPress
     * deletes only files that belong to this attachment alone.
     */
    private static function release_shared_files(int $id): void
    {
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        if ($relative === '') {
            return;
        }
        $dir = dirname($relative);
        $prefix = ($dir === '.' || $dir === '') ? '' : $dir . '/';
        $shared = static function (string $file) use ($prefix, $id): bool {
            return $file !== '' && self::attachment_id_for_file($prefix . wp_basename($file), $id) > 0;
        };

        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta)) {
            $changed = false;
            foreach ((array) ($meta['sizes'] ?? array()) as $name => $size) {
                if (is_array($size) && $shared((string) ($size['file'] ?? ''))) {
                    unset($meta['sizes'][$name]);
                    $changed = true;
                }
            }
            if (!empty($meta['original_image']) && $shared((string) $meta['original_image'])) {
                unset($meta['original_image']);
                $changed = true;
            }
            if ($changed) {
                wp_update_attachment_metadata($id, $meta);
            }
        }

        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        if (is_array($backups)) {
            $kept = array_filter($backups, static function ($backup) use ($shared): bool {
                return !(is_array($backup) && $shared((string) ($backup['file'] ?? '')));
            });
            if (count($kept) !== count($backups)) {
                update_post_meta($id, '_wp_attachment_backup_sizes', $kept);
            }
        }
    }

    /**
     * What's needed to repoint resized copies of the old image that its metadata doesn't list
     * (a size since removed from the theme, or one made by a plugin or an import), e.g. "photo-1440x945.jpg".
     *
     * @return array{old:string,ext:string,new_noext:string,new_ext:string,new_full:string,new_dir:string,new_meta:mixed,uploads:string}|null
     */
    private static function build_resized_context(int $old_id, int $new_id): ?array
    {
        $old_url = wp_get_attachment_url($old_id);
        $old_path = $old_url ? (string) wp_parse_url($old_url, PHP_URL_PATH) : '';
        if (!preg_match('/^(.+)\.([a-z0-9]+)$/i', $old_path, $old)) {
            return null;
        }

        $context = array(
            'old' => $old[1],
            'ext' => $old[2],
            'new_noext' => '',
            'new_ext' => '',
            'new_full' => "\0",
            'new_dir' => '',
            'new_meta' => array(),
            'uploads' => (string) wp_parse_url((string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH),
        );

        if ($new_id) {
            $new_url = wp_get_attachment_url($new_id);
            $new_path = $new_url ? (string) wp_parse_url($new_url, PHP_URL_PATH) : '';
            if (!preg_match('/^(.+)\.([a-z0-9]+)$/i', $new_path, $new)) {
                return null;
            }
            $context['new_noext'] = $new[1];
            $context['new_ext'] = $new[2];
            $context['new_full'] = $new_path;
            $context['new_dir'] = dirname((string) get_attached_file($new_id));
            $context['new_meta'] = wp_get_attachment_metadata($new_id);
        }

        return $context;
    }

    /**
     * The master's generated size to show where a copy was shown at $width x $height and the master has no
     * file of that exact size: the smallest one at least that big with the same shape, else the smallest one
     * at least that big. '' means none is big enough, so the full image is used.
     *
     * @param mixed $meta The master's attachment metadata.
     */
    private static function nearest_size_file($meta, int $width, int $height): string
    {
        if (!is_array($meta) || empty($meta['sizes']) || !is_array($meta['sizes']) || $width < 1 || $height < 1) {
            return '';
        }

        $ratio = $width / $height;
        $best = array('', '');
        $best_width = array(PHP_INT_MAX, PHP_INT_MAX);
        foreach ($meta['sizes'] as $size) {
            $w = (int) ($size['width'] ?? 0);
            $h = (int) ($size['height'] ?? 0);
            if (empty($size['file']) || $w < $width || $h < $height) {
                continue;
            }
            $shape = abs($w / $h - $ratio) <= $ratio * 0.02 ? 0 : 1;
            if ($w < $best_width[$shape]) {
                $best_width[$shape] = $w;
                $best[$shape] = wp_basename((string) $size['file']);
            }
        }

        return $best[0] !== '' ? $best[0] : $best[1];
    }

    /**
     * Repoint "-{W}x{H}" URLs of the old image to the same size of the master when that file exists,
     * otherwise to its nearest size at least as big, otherwise to its full image. A match that is itself another attachment's own file is left alone.
     */
    private static function replace_resized_urls(string $value): string
    {
        $c = self::$resized;
        if ($c === null || strpos($value, wp_basename($c['old'])) === false) {
            return $value;
        }

        foreach (array(false, true) as $escaped) {
            $old = $escaped ? str_replace('/', '\\/', $c['old']) : $c['old'];
            $pattern = '#' . preg_quote($old, '#') . '-(\d+)x(\d+)\.' . preg_quote($c['ext'], '#') . '(?![\w-])#i';

            $value = (string) preg_replace_callback($pattern, static function (array $m) use ($c, $escaped): string {
                $relative = ltrim(substr($c['old'], strlen($c['uploads'])), '/') . '-' . $m[1] . 'x' . $m[2] . '.' . $c['ext'];
                if (self::is_attachment_file($relative)) {
                    return $m[0];
                }
                if ($c['new_dir'] === '') {
                    return "\0"; // counting only
                }
                $sized = wp_basename($c['new_noext']) . '-' . $m[1] . 'x' . $m[2] . '.' . $c['new_ext'];
                if (file_exists($c['new_dir'] . '/' . $sized)) {
                    $target = $c['new_noext'] . '-' . $m[1] . 'x' . $m[2] . '.' . $c['new_ext'];
                } else {
                    $nearest = self::nearest_size_file($c['new_meta'], (int) $m[1], (int) $m[2]);
                    $target = $nearest !== '' ? dirname($c['new_full']) . '/' . $nearest : $c['new_full'];
                }
                return $escaped ? str_replace('/', '\\/', $target) : $target;
            }, $value);
        }

        return $value;
    }

    /** Whether an upload path (relative to the uploads folder) is the main file of an attachment. */
    private static function is_attachment_file(string $relative): bool
    {
        static $memo = array();

        if (!isset($memo[$relative])) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup per distinct resized URL during a merge; memoised per request.
            $memo[$relative] = (bool) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative));
        }

        return $memo[$relative];
    }

    /**
     * Fixed allowlist of core tables this plugin rewrites, with their id/key/value columns
     * plus the "owner id" column (the post/term/user this row's cache is keyed on; empty
     * string for options, which cache by option name instead).
     * All dynamic identifiers used in SQL below originate ONLY from this list, never from input.
     *
     * @return array<int,array{0:string,1:string,2:string,3:string,4:string}>
     */
    private static function meta_tables(): array
    {
        global $wpdb;

        return array(
            array($wpdb->postmeta, 'meta_id', 'meta_key', 'meta_value', 'post_id'),
            array($wpdb->termmeta, 'meta_id', 'meta_key', 'meta_value', 'term_id'),
            array($wpdb->usermeta, 'umeta_id', 'meta_key', 'meta_value', 'user_id'),
            array($wpdb->options, 'option_id', 'option_name', 'option_value', ''),
        );
    }

    private static function is_allowed_meta_table(string $table, string $id_column, string $key_column, string $value_column, string $owner_column): bool
    {
        foreach (self::meta_tables() as $t) {
            if ($t[0] === $table && $t[1] === $id_column && $t[2] === $key_column && $t[3] === $value_column && $t[4] === $owner_column) {
                return true;
            }
        }
        return false;
    }

    /**
     * Direct SQL updates to meta tables bypass update_post_meta()/update_option() etc.,
     * so WordPress's object cache is never told the value changed. Without this, ACF's
     * get_field() (and similar cached reads) can keep returning the old, now-deleted
     * attachment ID after a merge until something else happens to clear the cache.
     */
    private static function invalidate_meta_cache(string $table, ?int $owner_id, string $row_key): void
    {
        global $wpdb;

        if ($table === $wpdb->postmeta) {
            if ($owner_id) {
                clean_post_cache($owner_id);
            }
        } elseif ($table === $wpdb->termmeta) {
            if ($owner_id) {
                wp_cache_delete($owner_id, 'term_meta');
            }
        } elseif ($table === $wpdb->usermeta) {
            if ($owner_id) {
                clean_user_cache($owner_id);
            }
        } elseif ($table === $wpdb->options) {
            wp_cache_delete($row_key, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    /** Remember a post whose Elementor data was rewritten (or put back). */
    private static function note_elementor_change(string $table, string $key, ?int $owner_id): void
    {
        global $wpdb;

        if ($table === $wpdb->postmeta && $owner_id && ($key === '_elementor_data' || $key === '_elementor_page_settings')) {
            self::$elementor_posts[$owner_id] = true;
        }
    }

    /**
     * Elementor writes image URLs into generated CSS files (background images) and caches rendered
     * elements, so after its data changes those are cleared and rebuilt on the next visit.
     */
    private static function flush_elementor_css(): void
    {
        if (!self::$elementor_posts) {
            return;
        }
        foreach (array_keys(self::$elementor_posts) as $post_id) {
            delete_post_meta($post_id, '_elementor_css');
            delete_post_meta($post_id, '_elementor_element_cache');
        }
        self::$elementor_posts = array();

        if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->files_manager) && method_exists(\Elementor\Plugin::$instance->files_manager, 'clear_cache')) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }
    }

    /**
     * Inside a batch merge: the SQL that limits a search to the rows the batch read found for this copy, ''
     * when the whole table is searched, or null when the copy can't be in this table at all.
     */
    private static function only_rows(string $table, string $id_column): ?string
    {
        if (self::$only_rows === null) {
            return '';
        }
        $rows = self::$only_rows[$table] ?? array();
        if ($rows === false) {
            return '';
        }
        if (!$rows) {
            return null;
        }
        return " AND {$id_column} IN (" . implode(',', array_map('intval', (array) $rows)) . ')';
    }

    private static function replace_in_posts(int $old_id, int $new_id, array $url_map, string $path_seed, bool $dry_run = false): int
    {
        global $wpdb;

        $only = self::only_rows($wpdb->posts, 'ID');
        if ($only === null) {
            return 0;
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk content rewrite during a one-off merge; values are prepared, $only is whole numbers only, and post caches are cleared.
        $like_path = $path_seed !== '' ? '%' . $wpdb->esc_like($path_seed) . '%' : '\0never\0';
        $like_path_esc = $path_seed !== '' ? '%' . $wpdb->esc_like(str_replace('/', '\\/', $path_seed)) . '%' : '\0never\0';
        $like_class = '%' . $wpdb->esc_like('wp-image-' . $old_id) . '%';
        $like_caption = '%' . $wpdb->esc_like('attachment_' . $old_id) . '%';
        // In blocks and [gallery] shortcodes the ID can be anywhere in a list: "ids":[10,12], ids="10, 12".
        $in_list = array();
        foreach (array(':', ':"', '[', ',', ', ', '"', "'") as $before) {
            $in_list[] = '%' . $wpdb->esc_like($before . $old_id) . '%';
        }

        // Revisions are history, not live content — leave them untouched. Compared as bytes: paths, classes and
        // block markup are case-sensitive, and a byte comparison is many times faster than the column's collation.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_content FROM {$wpdb->posts}
                WHERE post_type <> 'revision'
                    AND (CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s
                        OR ((CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s)
                            AND (CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s))){$only}",
                $like_path,
                $like_path_esc,
                $like_class,
                $like_caption,
                '%' . $wpdb->esc_like('<!-- wp:') . '%',
                '%' . $wpdb->esc_like('[gallery') . '%',
                $in_list[0],
                $in_list[1],
                $in_list[2],
                $in_list[3],
                $in_list[4],
                $in_list[5],
                $in_list[6]
            )
        );

        $count = 0;
        foreach ($rows as $row) {
            $content = self::replace_in_string((string) $row->post_content, $url_map, $old_id, $new_id);

            if ($content === $row->post_content) {
                continue;
            }

            // Written to the clean-up log before it is changed; left alone if that can't be done.
            if (!self::note_change('posts', (int) $row->ID, '', null, (string) $row->post_content, $content, $dry_run)) {
                continue;
            }
            $count++;
            if (!$dry_run) {
                $wpdb->update($wpdb->posts, array('post_content' => $content), array('ID' => (int) $row->ID));
                clean_post_cache((int) $row->ID);
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return $count;
    }

    private static function replace_in_meta_table(string $table, string $id_column, string $key_column, string $value_column, string $owner_column, int $old_id, int $new_id, array $url_map, string $path_seed, bool $dry_run = false): int
    {
        global $wpdb;

        // Defence in depth: only ever operate on the fixed allowlist of core tables/columns.
        if (!self::is_allowed_meta_table($table, $id_column, $key_column, $value_column, $owner_column)) {
            return 0;
        }

        $only = self::only_rows($table, $id_column);
        if ($only === null) {
            return 0;
        }
        $like_path = $path_seed !== '' ? '%' . $wpdb->esc_like($path_seed) . '%' : '\0never\0';
        $like_path_esc = $path_seed !== '' ? '%' . $wpdb->esc_like(str_replace('/', '\\/', $path_seed)) . '%' : '\0never\0';
        $owner_select = $owner_column !== '' ? "{$owner_column} AS owner_id" : 'NULL AS owner_id';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table/$id_column/$key_column/$value_column/$owner_select come only from the is_allowed_meta_table() allowlist above (not user input); all values use prepared placeholders.
        // Candidate rows only: whether a bare ID is really an attachment reference is decided per row below.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT {$id_column} AS row_id, {$key_column} AS row_key, {$value_column} AS row_value, {$owner_select}
                FROM {$table}
                WHERE {$key_column} NOT LIKE %s
                    AND (
                        {$value_column} = %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR ({$key_column} = '_product_image_gallery' AND {$value_column} LIKE %s)
                    ){$only}",
                $wpdb->esc_like('_honeill_') . '%',
                (string) $old_id,
                '%i:' . $old_id . ';%',
                '%:"' . $old_id . '";%',
                $like_path,
                $like_path_esc,
                '%' . $wpdb->esc_like('wp-image-' . $old_id) . '%',
                '%' . $wpdb->esc_like((string) $old_id) . '%'
            )
        );

        $count = 0;
        foreach ($rows as $row) {
            $key = (string) $row->row_key;
            $owner_id = $row->owner_id !== null ? (int) $row->owner_id : null;
            $original = (string) $row->row_value;
            $stored = self::meta_row_rewrite($table, $key, $owner_id, $original, $url_map, $old_id, $new_id);
            if ($stored === null) {
                continue;
            }

            if (!self::note_change(self::place_of_table($table), (int) $row->row_id, $key, $owner_id, $original, $stored, $dry_run)) {
                continue;
            }
            $count++;
            if (!$dry_run) {
                $wpdb->update($table, array($value_column => $stored), array($id_column => (int) $row->row_id));
                self::invalidate_meta_cache($table, $owner_id, $key);
                self::note_elementor_change($table, $key, $owner_id);
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return $count;
    }

    /**
     * What one meta or option row would be rewritten to so it points at $new_id instead of $old_id, or null
     * when it doesn't refer to $old_id. With $new_id = 0 while counting, any change means "this row uses it".
     */
    private static function meta_row_rewrite(string $table, string $key, ?int $owner_id, string $original, array $url_map, int $old_id, int $new_id): ?string
    {
        global $wpdb;

        // Transients are disposable caches — rewriting them is pointless. The plugin's own records
        // are history, not uses of the image.
        if ($table === $wpdb->options && (strpos($key, '_transient_') === 0 || strpos($key, '_site_transient_') === 0 || strpos($key, 'honeill_mdm_') === 0 || strpos($key, 'honeill_media_') === 0 || in_array($key, array(self::OPT_UNDO, self::OPT_HISTORY, self::OPT_USAGE_PASS), true))) {
            return null;
        }

        $value = maybe_unserialize($original);
        $mode = self::id_reference_mode($table, $key, $owner_id);
        $new_value = self::replace_in_value($value, $url_map, $old_id, $new_id, $mode);

        // Compare the final stored form against the raw DB value. This is correct even
        // for object-valued meta, where replace_in_value mutates in place (=== would miss it).
        $stored = is_serialized($original) ? maybe_serialize($new_value) : (is_scalar($new_value) ? (string) $new_value : maybe_serialize($new_value));

        return $stored === $original ? null : $stored;
    }

    /**
     * Whether a meta/option row stores attachment IDs (and how). Bare numbers are only ever
     * rewritten for these known keys — anywhere else "42" may be a price, a count or a user ID.
     *
     * @return string 'none' | 'id' (single ID, or a list of IDs for ACF galleries) | 'csv' | 'theme_mods' | 'widget' | 'json'
     *                | 'maybe' (possibly an image ID: counted, so the image is never deleted, but not rewritten)
     */
    private static function id_reference_mode(string $table, string $key, ?int $owner_id): string
    {
        global $wpdb;

        if ($table === $wpdb->postmeta) {
            if ($key === '_thumbnail_id' || $key === '_yoast_wpseo_opengraph-image-id' || $key === '_yoast_wpseo_twitter-image-id') {
                return 'id';
            }
            if ($key === '_product_image_gallery') {
                return 'csv';
            }
            if ($key === '_elementor_data') {
                return 'json'; // Elementor's page data: image controls are {"url": ..., "id": ...} objects.
            }
            $reference = $owner_id ? get_post_meta($owner_id, '_' . $key, true) : '';
        } elseif ($table === $wpdb->termmeta) {
            if ($key === 'thumbnail_id') {
                return 'id'; // WooCommerce category images.
            }
            $reference = $owner_id ? get_term_meta($owner_id, '_' . $key, true) : '';
        } elseif ($table === $wpdb->usermeta) {
            $reference = $owner_id ? get_user_meta($owner_id, '_' . $key, true) : '';
        } elseif ($table === $wpdb->options) {
            if ($key === 'site_icon' || $key === 'site_logo') {
                return 'id';
            }
            if (strpos($key, 'theme_mods_') === 0) {
                return 'theme_mods';
            }
            if ($key === 'widget_media_image' || $key === 'widget_media_gallery') {
                return 'widget';
            }
            $reference = get_option('_' . $key, '');
        } else {
            return 'none';
        }

        if (self::is_acf_attachment_field($reference)) {
            return 'id';
        }
        if (is_string($reference) && strpos($reference, 'field_') === 0) {
            // An ACF field: with ACF running its type is known; without it, it may be an image.
            return function_exists('acf_get_field') ? 'none' : 'maybe';
        }

        return preg_match(self::MAYBE_IMAGE_KEY, $key) ? 'maybe' : 'none';
    }

    /** True when $reference is the key of an ACF image, gallery or file field (ACF stores it in the "_{name}" row). */
    private static function is_acf_attachment_field($reference): bool
    {
        static $memo = array();

        if (!is_string($reference) || strpos($reference, 'field_') !== 0 || !function_exists('acf_get_field')) {
            return false;
        }

        if (!isset($memo[$reference])) {
            $field = acf_get_field($reference);
            // Seamless clone fields store "field_{clone}_field_{original}"; the original decides the type.
            if (!is_array($field) && strrpos($reference, '_field_') !== false) {
                $field = acf_get_field(substr($reference, strrpos($reference, '_field_') + 1));
            }
            $memo[$reference] = is_array($field) && isset($field['type']) && in_array($field['type'], array('image', 'gallery', 'file'), true);
        }

        return $memo[$reference];
    }
}
