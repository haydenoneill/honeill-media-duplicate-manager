<?php
/**
 * Showing groups of duplicates: the group cards, the bulk bar, the side-by-side compare dialog, pagination,
 * and the labels that say how alike two images are.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Cards
{
    private static function render_groups(array $groups, string $mode): void
    {
        if (empty($groups)) {
            echo '<section class="honeill-mdm-empty"><p>' . esc_html__('No duplicate groups found. Run the scan above, then come back here.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }

        $total = count($groups);
        $pages = (int) ceil($total / self::GROUPS_PER_PAGE);
        $page = max(1, min($pages, self::get_int('paged') ?: 1));
        $groups = array_slice($groups, ($page - 1) * self::GROUPS_PER_PAGE, self::GROUPS_PER_PAGE, true);

        $first = ($page - 1) * self::GROUPS_PER_PAGE + 1;
        $last = $first + count($groups) - 1;
        echo '<p class="honeill-mdm-summary"><strong>';
        /* translators: %d: total number of duplicate groups found. */
        echo esc_html(sprintf(_n('%d group found.', '%d groups found.', $total, 'honeill-media-duplicate-manager'), $total));
        echo '</strong> ';
        /* translators: 1: first group number shown, 2: last group number shown. */
        echo esc_html(sprintf(__('Showing %1$d–%2$d.', 'honeill-media-duplicate-manager'), $first, $last));
        echo '</p>';
        self::render_pagination($mode, $page, $pages);

        self::render_bulk_bar($mode, $total);

        $page_ids = array();
        foreach ($groups as $ids) {
            $page_ids = array_merge($page_ids, $ids);
        }
        update_meta_cache('post', $page_ids);
        _prime_post_caches($page_ids, false, false);
        self::prime_usage_counts($page_ids);

        foreach ($groups as $signature => $ids) {
            $items = self::build_group_items($ids);

            if (count($items) < 2) {
                continue;
            }

            usort($items, array(__CLASS__, 'sort_items_by_keep_priority'));
            $recommended_master = (int) $items[0]['id'];
            $group_ids = implode(',', wp_list_pluck($items, 'id'));
            $heading_id = 'honeill-mdm-group-' . md5((string) $signature);

            echo '<section class="honeill-mdm-group" aria-labelledby="' . esc_attr($heading_id) . '" data-signature="' . esc_attr((string) $signature) . '" data-ids="' . esc_attr($group_ids) . '" data-suggested="' . esc_attr((string) $recommended_master) . '">';
            echo '<div class="honeill-mdm-group__header"><div>';
            // Every group's heading and checkbox name its suggested master, so each one can be told apart.
            $name = (string) $items[0]['filename'];
            /* translators: %s: file name of the image suggested as master. */
            $heading = sprintf($mode === 'exact' ? __('Exact copies of %s', 'honeill-media-duplicate-manager') : __('Images similar to %s', 'honeill-media-duplicate-manager'), $name);
            /* translators: %s: file name of the image suggested as master. */
            echo '<label class="honeill-mdm-group__select"><input type="checkbox" class="honeill-mdm-bulk-select"> ' . esc_html__('Select', 'honeill-media-duplicate-manager') . '<span class="screen-reader-text"> ' . esc_html(sprintf(__('the group of %s', 'honeill-media-duplicate-manager'), $name)) . '</span></label>';
            echo '<h2 id="' . esc_attr($heading_id) . '">' . esc_html($heading) . '</h2>';
            echo '<p class="honeill-mdm-muted">' . esc_html__('Pick one master to keep. Tick only the copies you want removed — leave the rest and they stay untouched.', 'honeill-media-duplicate-manager') . '</p>';
            echo '</div>';
            /* translators: %d: number of images in this duplicate group. */
            echo '<span class="honeill-mdm-badge">' . esc_html(sprintf(_n('%d image', '%d images', count($items), 'honeill-media-duplicate-manager'), count($items))) . '</span>';
            echo '</div>';

            // Merge form (sent in the background when JavaScript is available).
            echo '<form class="honeill-mdm-merge-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::nonce_field('honeill_mdm_merge_duplicates');
            echo '<input type="hidden" name="action" value="honeill_mdm_merge_duplicates">';
            echo '<input type="hidden" name="mode" value="' . esc_attr($mode) . '">';
            echo '<input type="hidden" name="signature" value="' . esc_attr((string) $signature) . '">';

            $master_hash = (string) $items[0]['hash'];
            echo '<div class="honeill-mdm-grid">';
            foreach ($items as $item) {
                $item['kind'] = $mode === 'similar' && $item['id'] !== $recommended_master ? self::pair_kind($item, $items[0]) : '';
                self::render_group_card($item, $recommended_master, $mode, $master_hash);
            }
            echo '</div>';

            echo '<div class="honeill-mdm-actions">';
            submit_button(self::get_delete_mode() === 'delete' ? __('Remove ticked copies', 'honeill-media-duplicate-manager') : __('Repoint ticked copies', 'honeill-media-duplicate-manager'), 'primary', 'submit', false, array('id' => ''));
            echo '<button type="button" class="button button-link honeill-mdm-select-others">' . esc_html__('Tick all other copies', 'honeill-media-duplicate-manager') . '</button>';
            echo '<button type="button" class="button button-link honeill-mdm-clear">' . esc_html__('Clear ticks', 'honeill-media-duplicate-manager') . '</button>';
            /* translators: %s: file name of the image suggested as master, for screen readers. */
            echo '<button type="button" class="button honeill-mdm-preview-open" hidden>' . esc_html__('Preview', 'honeill-media-duplicate-manager') . '<span class="screen-reader-text"> ' . esc_html(sprintf(__('what merging the ticked copies of %s would do', 'honeill-media-duplicate-manager'), $name)) . '</span></button>';
            echo '<p class="honeill-mdm-merge-status" role="status"></p>';
            echo '</div>';
            echo '<div class="honeill-mdm-preview" tabindex="-1" hidden></div>';
            echo '</form>';

            // Dismiss ("keep all") form — separate so it never carries delete selections.
            echo '<form class="honeill-mdm-dismiss-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::nonce_field('honeill_mdm_dismiss_group');
            echo '<input type="hidden" name="action" value="honeill_mdm_dismiss_group">';
            echo '<input type="hidden" name="mode" value="' . esc_attr($mode) . '">';
            echo '<input type="hidden" name="group_ids" value="' . esc_attr($group_ids) . '">';
            echo '<button type="submit" class="button button-link honeill-mdm-dismiss">' . esc_html__('Keep all — these are not duplicates', 'honeill-media-duplicate-manager') . '</button>';
            echo '</form>';

            echo '</section>';
        }

        self::render_pagination($mode, $page, $pages);
        self::render_compare_dialog();
    }

    private static function render_bulk_bar(string $mode, int $total): void
    {
        echo '<div class="honeill-mdm-bulk" data-mode="' . esc_attr($mode) . '" data-merge-all-nonce="' . esc_attr(wp_create_nonce('honeill_mdm_merge_all')) . '">';
        echo '<label><input type="checkbox" class="honeill-mdm-bulk-all"> ' . esc_html__('Select all groups on this page', 'honeill-media-duplicate-manager') . '</label>';
        if ($mode === 'exact') {
            echo '<button type="button" class="button honeill-mdm-bulk-merge">' . esc_html__('Merge selected using suggested masters', 'honeill-media-duplicate-manager') . '</button>';
        }
        echo '<button type="button" class="button honeill-mdm-bulk-dismiss">' . esc_html__('Keep all in selected groups', 'honeill-media-duplicate-manager') . '</button>';
        if ($mode === 'exact') {
            /* translators: %d: total number of exact duplicate groups on every page. */
            echo '<button type="button" class="button button-primary honeill-mdm-merge-all">' . esc_html(sprintf(_n('Merge all %d group using suggested masters', 'Merge all %d groups using suggested masters', $total, 'honeill-media-duplicate-manager'), $total)) . '</button>';
        }
        echo '<p class="honeill-mdm-bulk__status" role="status" aria-live="polite"></p>';
        echo '</div>';
    }

    /** One shared dialog for comparing a copy with the master at a larger size. */
    private static function render_compare_dialog(): void
    {
        echo '<dialog class="honeill-mdm-compare" aria-labelledby="honeill-mdm-compare-title">';
        echo '<div class="honeill-mdm-compare__header"><h2 id="honeill-mdm-compare-title">' . esc_html__('Compare with the master', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<button type="button" class="button honeill-mdm-compare__close">' . esc_html__('Close', 'honeill-media-duplicate-manager') . '</button></div>';
        echo '<div class="honeill-mdm-compare__modes" role="group" aria-label="' . esc_attr__('Comparison view', 'honeill-media-duplicate-manager') . '">';
        echo '<button type="button" class="button" data-view="side" aria-pressed="true">' . esc_html__('Side by side', 'honeill-media-duplicate-manager') . '</button>';
        echo '<button type="button" class="button" data-view="overlay" aria-pressed="false">' . esc_html__('Overlay', 'honeill-media-duplicate-manager') . '</button>';
        echo '<label class="honeill-mdm-compare__fade" hidden>' . esc_html__('Fade between them', 'honeill-media-duplicate-manager') . ' <input type="range" min="0" max="100" value="50"></label>';
        echo '</div>';
        echo '<div class="honeill-mdm-compare__stage" data-view="side">';
        echo '<figure><img class="honeill-mdm-compare__master" alt=""><figcaption>' . esc_html__('Master', 'honeill-media-duplicate-manager') . ': <span class="honeill-mdm-compare__master-info"></span></figcaption></figure>';
        echo '<figure><img class="honeill-mdm-compare__copy" alt=""><figcaption>' . esc_html__('This copy', 'honeill-media-duplicate-manager') . ': <span class="honeill-mdm-compare__copy-info"></span></figcaption></figure>';
        echo '</div></dialog>';
    }

    private static function render_pagination(string $tab, int $page, int $pages, array $extra = array()): void
    {
        if ($pages < 2) {
            return;
        }

        $extra = $tab === 'similar' && self::get_key('kind') !== '' ? array('kind' => self::get_key('kind')) : $extra;
        $links = paginate_links(array(
            'base' => add_query_arg('paged', '%#%', self::admin_url($tab, $extra)),
            'format' => '',
            'current' => $page,
            'total' => $pages,
            'type' => 'plain',
        ));

        if ($links) {
            echo '<nav class="honeill-mdm-pagination" aria-label="' . esc_attr__('Pages', 'honeill-media-duplicate-manager') . '">' . wp_kses_post($links) . '</nav>';
        }
    }

    private static function render_group_card(array $item, int $recommended_master, string $mode, string $master_hash): void
    {
        $id = (int) $item['id'];
        $is_master = $id === $recommended_master;
        $info = $item['dimensions'] . ' · ' . $item['type'] . ' · ' . $item['size'];

        echo '<article class="honeill-mdm-card' . ($is_master ? ' is-master' : '') . '" data-id="' . esc_attr((string) $id) . '" data-hash="' . esc_attr($item['hash']) . '" data-large="' . esc_url($item['large']) . '" data-info="' . esc_attr($info) . '">';
        echo '<div class="honeill-mdm-card__image">' . wp_get_attachment_image($id, 'medium', false, array('loading' => 'lazy')) . '</div>';
        echo '<div class="honeill-mdm-card__body">';

        // Screen readers hear which file each control is for; every card's labels are otherwise the same.
        $which = '<span class="screen-reader-text">: ' . esc_html($item['filename']) . ' (' . esc_html__('ID', 'honeill-media-duplicate-manager') . ' ' . esc_html((string) $id) . ')</span>';
        $safe_mode = self::get_delete_mode() !== 'delete';

        // A record whose file is missing can't be the master: every page using it would break.
        echo '<label class="honeill-mdm-radio"><input type="radio" name="keep_id" value="' . esc_attr((string) $id) . '"' . checked($is_master, true, false) . disabled(!empty($item['missing']), true, false) . '> ';
        echo '<span class="honeill-mdm-radio__text" data-master-label="' . esc_attr__('Master', 'honeill-media-duplicate-manager') . '">' . esc_html__('Set as master', 'honeill-media-duplicate-manager') . '</span>' . $which . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $which is escaped above.

        if (!empty($item['missing'])) {
            $check_label = __('Remove this record (no file is moved)', 'honeill-media-duplicate-manager');
        } elseif ($safe_mode) {
            $check_label = __('Repoint this copy to the master', 'honeill-media-duplicate-manager');
        } else {
            $check_label = __('Remove this copy', 'honeill-media-duplicate-manager');
        }
        echo '<label class="honeill-mdm-check"><input type="checkbox" name="merge_ids[]" value="' . esc_attr((string) $id) . '"' . disabled($is_master, true, false) . '> ';
        echo esc_html($check_label) . $which . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $which is escaped above.

        if (!empty($item['missing'])) {
            echo '<p class="honeill-mdm-card__warning">' . esc_html__('File missing on disk. This is a leftover database record: merging moves its references to the master and removes the record only, so no file is touched.', 'honeill-media-duplicate-manager') . '</p>';
        }

        echo '<dl>';
        echo '<dt>' . esc_html__('ID', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html((string) $id) . '</dd>';
        echo '<dt>' . esc_html__('File', 'honeill-media-duplicate-manager') . '</dt><dd><code>' . esc_html($item['filename']) . '</code></dd>';
        echo '<dt>' . esc_html__('Dimensions', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($item['dimensions']) . '</dd>';
        echo '<dt>' . esc_html__('Type', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($item['type']) . '</dd>';
        echo '<dt>' . esc_html__('Size', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($item['size']) . '</dd>';
        echo '<dt>' . esc_html__('Uploaded', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($item['date']) . '</dd>';
        /* translators: %d: number of places this image is used. */
        $usage_text = sprintf(_n('%d place', '%d places', $item['usage'], 'honeill-media-duplicate-manager'), $item['usage']);
        echo '<dt>' . esc_html__('Used in', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($usage_text) . '</dd>';
        echo '<dt>' . esc_html__('Match', 'honeill-media-duplicate-manager') . '</dt><dd class="honeill-mdm-card__match">' . esc_html(self::match_label($mode, $is_master, $item['hash'], $master_hash)) . '</dd>';
        echo '</dl>';

        if (!empty($item['kind']) && $item['kind'] !== 'other') {
            echo '<p class="honeill-mdm-kind">' . esc_html($item['kind'] === 'format' ? __('Same image, different format', 'honeill-media-duplicate-manager') : __('Same image, different size', 'honeill-media-duplicate-manager')) . '</p>';
        }

        echo '<p class="honeill-mdm-card__links">';
        echo '<button type="button" class="button button-small honeill-mdm-compare-open"' . ($is_master ? ' hidden' : '') . '>' . esc_html__('Compare with master', 'honeill-media-duplicate-manager') . '</button> ';
        $edit = get_edit_post_link($id);
        if ($edit) {
            echo '<a href="' . esc_url($edit) . '" target="_blank" rel="noopener">' . esc_html__('Edit attachment', 'honeill-media-duplicate-manager') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'honeill-media-duplicate-manager') . '</span></a>';
        }
        echo '</p></div></article>';
    }

    private static function match_label(string $mode, bool $is_master, string $hash, string $master_hash): string
    {
        if ($is_master) {
            return __('Master', 'honeill-media-duplicate-manager');
        }
        if ($mode === 'exact') {
            return __('Identical file', 'honeill-media-duplicate-manager');
        }
        if ($hash === '' || $master_hash === '') {
            return '—';
        }
        /* translators: %d: visual similarity to the master, as a percentage. */
        return sprintf(__('%d%% similar', 'honeill-media-duplicate-manager'), self::similarity_percent($hash, $master_hash));
    }

    /**
     * How a copy relates to the master: the same picture saved in another format, the same picture at
     * another size, or just similar. "Same picture" means a near-identical fingerprint and the same shape.
     *
     * @param array{type:string,width:int,height:int,hash:string} $copy
     * @param array{type:string,width:int,height:int,hash:string} $master
     */
    private static function pair_kind(array $copy, array $master): string
    {
        if ($copy['hash'] === '' || $master['hash'] === '' || !$copy['height'] || !$master['height']) {
            return 'other';
        }
        $ratio_a = $copy['width'] / $copy['height'];
        $ratio_b = $master['width'] / $master['height'];
        if (self::hamming_distance($copy['hash'], $master['hash']) > self::SAME_PICTURE_DISTANCE || abs($ratio_a - $ratio_b) > max($ratio_a, $ratio_b) * 0.02) {
            return 'other';
        }
        if ($copy['type'] !== $master['type']) {
            return 'format';
        }
        if ($copy['width'] !== $master['width'] || $copy['height'] !== $master['height']) {
            return 'size';
        }
        return 'other';
    }

    /**
     * The kind of a whole group, judged against its first image: "format" or "size" when every other
     * image is that, otherwise "other".
     *
     * @param int[] $ids
     */
    private static function group_kind(array $ids): string
    {
        static $memo = array();
        $key = implode(',', $ids);
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        $items = array();
        foreach ($ids as $id) {
            $details = self::image_details($id);
            $items[] = array('type' => $details['type'], 'width' => $details['width'], 'height' => $details['height'], 'hash' => (string) get_post_meta($id, self::VISUAL_META, true));
        }

        $kinds = array();
        for ($i = 1, $n = count($items); $i < $n; $i++) {
            $kinds[self::pair_kind($items[$i], $items[0])] = true;
        }

        return $memo[$key] = count($kinds) === 1 ? (string) key($kinds) : 'other';
    }

    /** @param array<string,int[]> $groups */
    private static function render_kind_filter(array $groups, string $active): void
    {
        if (empty($groups)) {
            return;
        }

        // One query loads the metadata of every image in every group.
        $all_ids = array();
        foreach ($groups as $ids) {
            $all_ids = array_merge($all_ids, $ids);
        }
        update_postmeta_cache(array_unique($all_ids));
        _prime_post_caches(array_unique($all_ids), false, false);

        $counts = array('all' => count($groups), 'format' => 0, 'size' => 0, 'other' => 0);
        foreach ($groups as $ids) {
            $counts[self::group_kind($ids)]++;
        }

        $labels = array(
            'all' => __('All', 'honeill-media-duplicate-manager'),
            'format' => __('Same image, different format', 'honeill-media-duplicate-manager'),
            'size' => __('Same image, different size', 'honeill-media-duplicate-manager'),
            'other' => __('Other similar images', 'honeill-media-duplicate-manager'),
        );

        echo '<ul class="subsubsub honeill-mdm-kinds">';
        $links = array();
        foreach ($labels as $kind => $label) {
            $url = $kind === 'all' ? self::admin_url('similar') : self::admin_url('similar', array('kind' => $kind));
            $links[] = '<li><a href="' . esc_url($url) . '"' . ($kind === $active ? ' class="current" aria-current="page"' : '') . '>' . esc_html($label) . ' <span class="count">(' . esc_html(number_format_i18n($counts[$kind])) . ')</span></a>';
        }
        echo wp_kses_post(implode(' |</li>', $links)) . '</li></ul><div class="clear"></div>';
    }

    /** Share of the 64 fingerprint bits two images have in common. */
    private static function similarity_percent(string $hash_a, string $hash_b): int
    {
        return (int) round((64 - min(64, self::hamming_distance($hash_a, $hash_b))) / 64 * 100);
    }
}
