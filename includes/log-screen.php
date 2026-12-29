<?php
/**
 * The Clean-up Log tab: what is in quarantine, every clean-up with its details, undo, deleting for good
 * ahead of time, and the CSV export. Also the "last clean-up" panel shown above the other tabs.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Log_Screen
{
    /** @return array<string,string> The kinds of clean-up, as the log and the history name them. */
    private static function log_types(): array
    {
        return array(
            'merge' => __('Duplicates merged', 'honeill-media-duplicate-manager'),
            'repoint' => __('Duplicates repointed (files kept)', 'honeill-media-duplicate-manager'),
            'unused' => __('Unused media removed', 'honeill-media-duplicate-manager'),
            'thumbnails' => __('Imported thumbnails cleaned up', 'honeill-media-duplicate-manager'),
            'disk' => __('Leftover files removed', 'honeill-media-duplicate-manager'),
        );
    }

    /** A time from the log, in the site's own time zone and format. */
    private static function log_date(string $utc, bool $with_time = true): string
    {
        return (string) wp_date(get_option('date_format') . ($with_time ? ' ' . get_option('time_format') : ''), (int) strtotime($utc . ' UTC'));
    }

    /** One clean-up in a sentence. */
    private static function log_entry_text(object $entry): string
    {
        $copies = (int) $entry->copies;
        $label = (string) $entry->label !== '' ? (string) $entry->label : '#' . (int) $entry->keep_id;
        switch ($entry->type) {
            case 'merge':
                /* translators: 1: number of copies, 2: file name of the image kept. */
                return sprintf(_n('%1$d copy merged into %2$s', '%1$d copies merged into %2$s', $copies, 'honeill-media-duplicate-manager'), $copies, $label);
            case 'repoint':
                /* translators: 1: number of copies, 2: file name of the image kept. */
                return sprintf(_n('References for %1$d copy moved to %2$s', 'References for %1$d copies moved to %2$s', $copies, 'honeill-media-duplicate-manager'), $copies, $label);
            case 'unused':
                /* translators: %s: file name. */
                return sprintf(__('%s removed as unused', 'honeill-media-duplicate-manager'), $label);
            case 'thumbnails':
                /* translators: 1: number of records, 2: file name of the original image. */
                return sprintf(_n('%1$d imported thumbnail record of %2$s removed', '%1$d imported thumbnail records of %2$s removed', $copies, 'honeill-media-duplicate-manager'), $copies, $label);
            case 'disk':
                if (!(int) $entry->keep_id) {
                    /* translators: %s: file name. */
                    return sprintf(__('%s removed (a file with no attachment)', 'honeill-media-duplicate-manager'), $label);
                }
                /* translators: 1: number of files, 2: file name of the image they belonged to. */
                return sprintf(_n('%1$d leftover file of %2$s removed', '%1$d leftover files of %2$s removed', (int) $entry->files, 'honeill-media-duplicate-manager'), (int) $entry->files, $label);
        }
        return $label;
    }

    private static function log_state_text(object $entry): string
    {
        $holds = $entry->type !== 'repoint';
        switch ($entry->state) {
            case 'active':
                if (self::kept_image_gone($entry)) {
                    return __('Stays until you undo it or delete it: the image that was kept no longer exists', 'honeill-media-duplicate-manager');
                }
                /* translators: %s: a date. */
                return sprintf($holds ? __('In quarantine until %s', 'honeill-media-duplicate-manager') : __('Can be undone until %s', 'honeill-media-duplicate-manager'), self::log_date((string) $entry->expires, false));
            case 'undone':
                return __('Undone', 'honeill-media-duplicate-manager');
            case 'stuck':
                return __('Needs a look: open its details', 'honeill-media-duplicate-manager');
        }
        return $holds ? __('Deleted for good', 'honeill-media-duplicate-manager') : __('Can no longer be undone', 'honeill-media-duplicate-manager');
    }

    /** The two things that can be done to an entry, as small forms. $tab is where to come back to. */
    private static function render_entry_actions(object $entry, string $tab = 'log'): void
    {
        if ((string) $entry->run !== '' && self::merge_run_busy((string) $entry->run)) {
            echo '<span class="honeill-mdm-muted">' . esc_html__('The run that made it hasn\'t finished.', 'honeill-media-duplicate-manager') . '</span>';
            return;
        }
        if ($entry->state === 'active') {
            echo '<form class="honeill-mdm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Undo this clean-up? What it removed comes back, and the references it moved are put back unless they have been edited since.', 'honeill-media-duplicate-manager') . '">';
            self::nonce_field('honeill_mdm_undo_merge');
            echo '<input type="hidden" name="action" value="honeill_mdm_undo_merge"><input type="hidden" name="entry" value="' . esc_attr((string) (int) $entry->id) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
            /* translators: %s: what the clean-up did, for screen readers. */
            echo '<button type="submit" class="button button-small">' . esc_html__('Undo', 'honeill-media-duplicate-manager') . '<span class="screen-reader-text">: ' . esc_html(self::log_entry_text($entry)) . '</span></button></form> ';
        }
        if ($entry->type !== 'repoint' && in_array($entry->state, array('active', 'stuck'), true)) {
            echo '<form class="honeill-mdm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr(self::purge_question((string) $entry->id)) . '">';
            self::nonce_field('honeill_mdm_purge');
            echo '<input type="hidden" name="action" value="honeill_mdm_purge"><input type="hidden" name="which" value="' . esc_attr((string) (int) $entry->id) . '">';
            echo '<button type="submit" class="button button-small button-link-delete">' . esc_html__('Delete for good now', 'honeill-media-duplicate-manager') . '<span class="screen-reader-text">: ' . esc_html(self::log_entry_text($entry)) . '</span></button></form>';
        }
    }

    /** What is asked before anything in quarantine is deleted for good: by the page's script or, without it, by the server. */
    private static function purge_question(string $which): string
    {
        if ($which === 'ticked') {
            return __('Do this to every ticked clean-up? Deleting for good cannot be undone.', 'honeill-media-duplicate-manager');
        }
        if (!ctype_digit($which)) {
            return __('Delete everything in quarantine for good, now? None of those clean-ups can be undone afterwards.', 'honeill-media-duplicate-manager');
        }
        $entry = self::get_entry((int) $which);

        return $entry && self::kept_image_gone($entry)
            ? __('The image that was kept no longer exists, so what this clean-up put in quarantine may be the last of it. Delete it for good, now? This cannot be undone.', 'honeill-media-duplicate-manager')
            : __('Delete what this clean-up put in quarantine for good, now? This cannot be undone.', 'honeill-media-duplicate-manager');
    }

    /** The newest clean-up, with a button to undo it, for a day after it was made. */
    private static function render_undo_panel(): void
    {
        global $wpdb;

        if (!self::log_ready()) {
            return;
        }
        $table = self::log_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; the value is prepared.
        $entry = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE state = 'active' AND created >= %s ORDER BY id DESC LIMIT 1", self::log_time(time() - DAY_IN_SECONDS)));
        if (!is_object($entry)) {
            return;
        }

        echo '<div class="notice notice-info honeill-mdm-undo"><p>';
        /* translators: 1: what the clean-up did, 2: how long ago. */
        echo esc_html(sprintf(__('Last clean-up: %1$s, %2$s ago.', 'honeill-media-duplicate-manager'), self::log_entry_text($entry), human_time_diff((int) strtotime($entry->created . ' UTC')))) . ' ';
        echo '<a href="' . esc_url(self::admin_url('log', array('entry' => (int) $entry->id))) . '">' . esc_html__('See what it did', 'honeill-media-duplicate-manager') . '</a></p>';
        echo '<div class="honeill-mdm-entry-actions">';
        self::render_entry_actions($entry, self::get_key('tab', 'overview'));
        echo '</div></div>';
    }

    private static function render_log_tab(): void
    {
        global $wpdb;

        if (!self::log_ready()) {
            echo '<section class="honeill-mdm-panel"><h2>' . esc_html__('Clean-up Log', 'honeill-media-duplicate-manager') . '</h2>';
            echo '<p class="honeill-mdm-card__warning">' . esc_html__('The log\'s database tables don\'t exist, so nothing can be merged or removed. They are created when this page loads; if this message stays, the site\'s database user may not be allowed to create tables. The Diagnostics tab has the details.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        if (self::get_int('entry')) {
            self::render_log_entry(self::get_int('entry'));
            return;
        }

        $totals = self::quarantine_totals();
        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('In quarantine', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Copies and unused media that are removed wait here, in a folder inside the uploads folder whose address can\'t be guessed, with their records in the bin. Nothing on the site can show them, so anything that still pointed at one shows up as a missing image while it can still be put right.', 'honeill-media-duplicate-manager') . ' ' . esc_html(self::quarantine_note()) . '</p>';
        if ($totals['entries'] === 0) {
            echo '<p class="honeill-mdm-muted">' . esc_html__('Nothing is in quarantine.', 'honeill-media-duplicate-manager') . '</p>';
        } else {
            echo '<div class="honeill-mdm-stats">';
            self::render_stat(__('Clean-ups held', 'honeill-media-duplicate-manager'), number_format_i18n($totals['entries']), '');
            self::render_stat(__('Files', 'honeill-media-duplicate-manager'), number_format_i18n($totals['files']), '');
            self::render_stat(__('Space', 'honeill-media-duplicate-manager'), size_format($totals['bytes'], 1) ?: '0 B', __('freed when deleted for good', 'honeill-media-duplicate-manager'));
            self::render_stat(__('Next deleted for good', 'honeill-media-duplicate-manager'), $totals['next'] ? (string) wp_date(get_option('date_format'), $totals['next']) : '—', '');
            echo '</div>';
            if ($totals['overdue'] > 0) {
                echo '<p class="honeill-mdm-card__warning">' . esc_html__('Some of this is past its date and should have been deleted by now. WordPress\'s scheduled tasks may not be running on this site. The button below deletes it now.', 'honeill-media-duplicate-manager') . '</p>';
            }
            echo '<form class="honeill-mdm-reset-form honeill-mdm-step-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-ajax-action="honeill_mdm_purge" data-confirm="' . esc_attr(self::purge_question('all')) . '">';
            self::nonce_field('honeill_mdm_purge');
            echo '<input type="hidden" name="action" value="honeill_mdm_purge"><input type="hidden" name="which" value="all">';
            echo '<p class="honeill-mdm-muted">' . esc_html__('Need the space today? This deletes everything in quarantine for good without waiting. Clean-ups made in the last minute are left for now.', 'honeill-media-duplicate-manager') . '</p>';
            submit_button(__('Delete everything in quarantine for good now', 'honeill-media-duplicate-manager'), 'delete', 'submit', false, array('id' => ''));
            echo '<p class="honeill-mdm-scan-status" role="status"></p>';
            echo '</form>';
        }
        echo '</section>';

        $types = self::log_types();
        $states = array(
            'active' => __('Can still be undone', 'honeill-media-duplicate-manager'),
            'undone' => __('Undone', 'honeill-media-duplicate-manager'),
            'final' => __('Can no longer be undone', 'honeill-media-duplicate-manager'),
            'stuck' => __('Needs a look', 'honeill-media-duplicate-manager'),
        );
        $search = self::get_text('s');
        $type = self::get_key('type');
        $state = self::get_key('state');
        $run = substr(self::get_key('run'), 0, 32);

        $table = self::log_table();
        $where = 'id > %d';
        $args = array(0);
        $filters = array();
        if ($search !== '') {
            $where .= ' AND label LIKE %s';
            $args[] = '%' . $wpdb->esc_like($search) . '%';
            $filters['s'] = $search;
        }
        if (isset($types[$type])) {
            $where .= ' AND type = %s';
            $args[] = $type;
            $filters['type'] = $type;
        }
        if (isset($states[$state])) {
            $where .= ' AND state = %s';
            $args[] = $state;
            $filters['state'] = $state;
        }
        if ($run !== '') {
            $where .= ' AND run = %s';
            $args[] = $run;
            $filters['run'] = $run;
        }

        $page = max(1, self::get_int('paged') ?: 1);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; $where is built from the fixed fragments above and every value is a placeholder.
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where}", $args));
        $pages = max(1, (int) ceil($total / self::LOG_ROWS));
        $page = min($page, $pages);
        $entries = (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge($args, array(self::LOG_ROWS, ($page - 1) * self::LOG_ROWS))));
        $run_left = $run !== '' ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE run = %s AND state = 'active'", $run)) : 0;
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Clean-ups', 'honeill-media-duplicate-manager') . '</h2>';

        echo '<form class="honeill-mdm-log-filter" method="get" action="' . esc_url(admin_url('upload.php')) . '" role="search">';
        echo '<input type="hidden" name="page" value="honeill-media-duplicate-manager"><input type="hidden" name="tab" value="log">';
        echo '<label for="honeill-mdm-log-search">' . esc_html__('File name', 'honeill-media-duplicate-manager') . '</label> <input type="search" id="honeill-mdm-log-search" name="s" value="' . esc_attr($search) . '"> ';
        echo '<label for="honeill-mdm-log-type">' . esc_html__('Kind', 'honeill-media-duplicate-manager') . '</label> <select id="honeill-mdm-log-type" name="type"><option value="">' . esc_html__('All', 'honeill-media-duplicate-manager') . '</option>';
        foreach ($types as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($type, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select> ';
        echo '<label for="honeill-mdm-log-state">' . esc_html__('State', 'honeill-media-duplicate-manager') . '</label> <select id="honeill-mdm-log-state" name="state"><option value="">' . esc_html__('All', 'honeill-media-duplicate-manager') . '</option>';
        foreach ($states as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($state, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select> ';
        submit_button(__('Filter', 'honeill-media-duplicate-manager'), 'secondary', '', false, array('id' => ''));
        if ($filters) {
            echo ' <a href="' . esc_url(self::admin_url('log')) . '">' . esc_html__('Show everything', 'honeill-media-duplicate-manager') . '</a>';
        }
        echo '</form>';

        if ($run !== '') {
            echo '<div class="honeill-mdm-run">';
            /* translators: %s: number of clean-ups. */
            echo '<p><strong>' . esc_html(sprintf(_n('Showing one run: %s clean-up made by a single bulk action.', 'Showing one run: %s clean-ups made by a single bulk action.', $total, 'honeill-media-duplicate-manager'), number_format_i18n($total))) . '</strong></p>';
            if ($run_left > 0) {
                echo '<form class="honeill-mdm-step-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-ajax-action="honeill_mdm_undo_run" data-confirm="' . esc_attr__('Undo every clean-up in this run that can still be undone? This can take a while: keep the page open.', 'honeill-media-duplicate-manager') . '">';
                self::nonce_field('honeill_mdm_undo_merge');
                echo '<input type="hidden" name="action" value="honeill_mdm_undo_merge"><input type="hidden" name="run" value="' . esc_attr($run) . '">';
                /* translators: %s: number of clean-ups. */
                submit_button(sprintf(_n('Undo the %s clean-up in this run that can still be undone', 'Undo all %s clean-ups in this run that can still be undone', $run_left, 'honeill-media-duplicate-manager'), number_format_i18n($run_left)), 'secondary', 'submit', false, array('id' => ''));
                echo '<p class="honeill-mdm-scan-status" role="status"></p>';
                echo '</form>';
            }
            echo '</div>';
        }

        if (!$entries) {
            echo '<p class="honeill-mdm-muted">' . esc_html($filters ? __('No clean-ups match.', 'honeill-media-duplicate-manager') : __('Nothing has been cleaned up yet. Every merge and removal will be listed here, and can be undone from here while its files are in quarantine.', 'honeill-media-duplicate-manager')) . '</p></section>';
            return;
        }

        /* translators: %s: number of clean-ups. */
        echo '<p class="honeill-mdm-muted">' . esc_html(sprintf(_n('%s clean-up.', '%s clean-ups.', $total, 'honeill-media-duplicate-manager'), number_format_i18n($total))) . '</p>';
        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Clean-ups', 'honeill-media-duplicate-manager') . '"><table class="widefat striped honeill-mdm-log"><caption class="screen-reader-text">' . esc_html__('Clean-ups, newest first', 'honeill-media-duplicate-manager') . '</caption><thead><tr>';
        $tickable = count(array_filter($entries, static function ($entry): bool {
            return in_array($entry->state, array('active', 'stuck'), true);
        }));
        echo '<td class="check-column">';
        if ($tickable > 0) {
            echo '<input type="checkbox" class="honeill-mdm-log-all" id="honeill-mdm-log-all" form="honeill-mdm-log-bulk"><label for="honeill-mdm-log-all" class="screen-reader-text">' . esc_html__('Tick every clean-up on this page', 'honeill-media-duplicate-manager') . '</label>';
        }
        echo '</td>';
        foreach (array(__('When', 'honeill-media-duplicate-manager'), __('What', 'honeill-media-duplicate-manager'), __('References moved', 'honeill-media-duplicate-manager'), __('Files', 'honeill-media-duplicate-manager'), __('Space', 'honeill-media-duplicate-manager'), __('State', 'honeill-media-duplicate-manager'), __('By', 'honeill-media-duplicate-manager'), __('Actions', 'honeill-media-duplicate-manager')) as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        $users = array();
        foreach ($entries as $entry) {
            $user_id = (int) $entry->user_id;
            if (!isset($users[$user_id])) {
                $user = $user_id ? get_userdata($user_id) : false;
                $users[$user_id] = $user ? $user->display_name : '—';
            }
            echo '<tr><td class="check-column">';
            if (in_array($entry->state, array('active', 'stuck'), true)) {
                /* translators: %s: what the clean-up did. */
                echo '<input type="checkbox" name="entries[]" value="' . esc_attr((string) (int) $entry->id) . '" id="honeill-mdm-log-' . esc_attr((string) (int) $entry->id) . '" form="honeill-mdm-log-bulk"><label class="screen-reader-text" for="honeill-mdm-log-' . esc_attr((string) (int) $entry->id) . '">' . esc_html(sprintf(__('Tick: %s', 'honeill-media-duplicate-manager'), self::log_entry_text($entry))) . '</label>';
            }
            echo '</td><td>' . esc_html(self::log_date((string) $entry->created)) . '</td>';
            echo '<th scope="row"><a href="' . esc_url(self::admin_url('log', array('entry' => (int) $entry->id))) . '">' . esc_html(self::log_entry_text($entry)) . '</a>';
            if ((string) $entry->run !== '' && $run === '') {
                echo '<br><a class="honeill-mdm-muted" href="' . esc_url(self::admin_url('log', array('run' => (string) $entry->run))) . '">' . esc_html__('Part of a bulk action: show its run', 'honeill-media-duplicate-manager') . '</a>';
            }
            echo '</th>';
            echo '<td>' . esc_html(number_format_i18n((int) $entry->refs)) . '</td>';
            echo '<td>' . esc_html(number_format_i18n((int) $entry->files)) . '</td>';
            echo '<td>' . esc_html(size_format((int) $entry->bytes, 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html(self::log_state_text($entry)) . '</td>';
            echo '<td>' . esc_html($users[$user_id]) . '</td>';
            echo '<td class="honeill-mdm-log__actions">';
            self::render_entry_actions($entry);
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($tickable > 0) {
            self::render_log_bulk();
        }
        self::render_pagination('log', $page, $pages, $filters);

        echo '<form class="honeill-mdm-reset-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_export_log');
        echo '<input type="hidden" name="action" value="honeill_mdm_export_log">';
        echo '<p class="honeill-mdm-muted">' . esc_html__('The whole log as a spreadsheet file: one line for every copy removed and every reference changed, with what it was changed from and to.', 'honeill-media-duplicate-manager') . '</p>';
        submit_button(__('Download the log as CSV', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
        echo '</form>';
        echo '</section>';
    }

    /** Where a logged change was made, in words. */
    private static function place_text(string $place, int $object): string
    {
        $parts = explode(':', $place, 2);
        $key = $parts[1] ?? '';
        $title = static function (int $id): string {
            $title = get_the_title($id);
            return $title !== '' ? $title : __('(no title)', 'honeill-media-duplicate-manager');
        };
        switch ($parts[0]) {
            case 'posts':
                /* translators: 1: title of a post or page, 2: its ID. */
                return sprintf(__('Content of "%1$s" (ID %2$d)', 'honeill-media-duplicate-manager'), $title($object), $object);
            case 'excerpt':
                /* translators: 1: title of a post or product, 2: its ID. */
                return sprintf(__('Excerpt or short description of "%1$s" (ID %2$d)', 'honeill-media-duplicate-manager'), $title($object), $object);
            case 'description':
                /* translators: %d: a term's ID. */
                return sprintf(__('Description of term %d', 'honeill-media-duplicate-manager'), $object);
            case 'postmeta':
                /* translators: 1: name of a custom field, 2: title of a post or page, 3: its ID. */
                return sprintf(__('Field %1$s of "%2$s" (ID %3$d)', 'honeill-media-duplicate-manager'), $key, $title($object), $object);
            case 'termmeta':
                /* translators: 1: name of a field, 2: a term's ID. */
                return sprintf(__('Field %1$s of term %2$d', 'honeill-media-duplicate-manager'), $key, $object);
            case 'usermeta':
                /* translators: 1: name of a field, 2: a user's ID. */
                return sprintf(__('Field %1$s of user %2$d', 'honeill-media-duplicate-manager'), $key, $object);
            case 'options':
                /* translators: %s: name of a setting. */
                return sprintf(__('Setting %s', 'honeill-media-duplicate-manager'), $key);
            case 'yoast':
                return __('Yoast SEO\'s record of a page\'s social image', 'honeill-media-duplicate-manager');
            case 'alt':
                return __('Alt text copied to the kept image', 'honeill-media-duplicate-manager');
            case 'fields':
                return __('Caption or description copied to the kept image', 'honeill-media-duplicate-manager');
        }
        return $place;
    }

    private static function part_state_text(object $part): string
    {
        $texts = $part->kind === 'change' ? array(
            'done' => __('Changed', 'honeill-media-duplicate-manager'),
            'undone' => __('Put back', 'honeill-media-duplicate-manager'),
            'edited' => __('Edited since: left as it is', 'honeill-media-duplicate-manager'),
        ) : array(
            'held' => __('In quarantine', 'honeill-media-duplicate-manager'),
            'kept' => __('Left in the library', 'honeill-media-duplicate-manager'),
            'binned' => __('In WordPress\'s media bin', 'honeill-media-duplicate-manager'),
            'restored' => __('Put back', 'honeill-media-duplicate-manager'),
            'deleted' => __('Deleted for good', 'honeill-media-duplicate-manager'),
            'stuck' => __('Taken out of the bin by something else, and its files couldn\'t be put back: they are still in the quarantine folder', 'honeill-media-duplicate-manager'),
        );
        return $texts[$part->state] ?? (string) $part->state;
    }

    /** Lines of stored text, one per line on screen. */
    private static function render_lines(string $text): void
    {
        $lines = array_filter(explode("\n", $text), 'strlen');
        echo $lines ? implode('<br>', array_map('esc_html', $lines)) : '—'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every line is escaped; the only markup is the line break.
    }

    /** One clean-up in full: what it removed and every value it changed. */
    private static function render_log_entry(int $id): void
    {
        $entry = self::get_entry($id);
        echo '<p><a href="' . esc_url(self::admin_url('log')) . '">&larr; ' . esc_html__('Back to the Clean-up Log', 'honeill-media-duplicate-manager') . '</a></p>';
        if (!$entry) {
            echo '<section class="honeill-mdm-empty"><p>' . esc_html__('That clean-up isn\'t in the log.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }

        $user = (int) $entry->user_id ? get_userdata((int) $entry->user_id) : false;
        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html(self::log_entry_text($entry)) . '</h2>';
        echo '<dl class="honeill-mdm-file-kinds">';
        echo '<dt>' . esc_html__('When', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html(self::log_date((string) $entry->created)) . '</dd>';
        echo '<dt>' . esc_html__('By', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($user ? $user->display_name : '—') . '</dd>';
        echo '<dt>' . esc_html__('Kind', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html(self::log_types()[$entry->type] ?? (string) $entry->type) . '</dd>';
        echo '<dt>' . esc_html__('State', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html(self::log_state_text($entry)) . '</dd>';
        if ((int) $entry->keep_id) {
            $edit = get_edit_post_link((int) $entry->keep_id);
            echo '<dt>' . esc_html__('Kept', 'honeill-media-duplicate-manager') . '</dt><dd>' . ($edit ? '<a href="' . esc_url($edit) . '">' . esc_html((string) $entry->label) . '</a>' : esc_html((string) $entry->label)) . ' (' . esc_html__('ID', 'honeill-media-duplicate-manager') . ' ' . esc_html((string) (int) $entry->keep_id) . ')</dd>';
        }
        echo '<dt>' . esc_html__('Moved to quarantine', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html(self::files_and_size((int) $entry->files, (int) $entry->bytes)) . '</dd>';
        echo '</dl>';
        if ((string) $entry->run !== '') {
            echo '<p><a href="' . esc_url(self::admin_url('log', array('run' => (string) $entry->run))) . '">' . esc_html__('Part of a bulk action: show its run', 'honeill-media-duplicate-manager') . '</a></p>';
        }
        echo '<div class="honeill-mdm-entry-actions">';
        self::render_entry_actions($entry);
        echo '</div></section>';

        $copies = array();
        $changes = array();
        $titles = array();
        foreach (self::get_parts($id) as $part) {
            if ($part->kind === 'change') {
                $changes[] = $part;
            } elseif ($part->kind === 'note') {
                $titles[(int) $part->object_id] = (string) $part->summary;
            } else {
                $copies[] = $part;
            }
        }

        echo '<section class="honeill-mdm-panel"><h2>' . esc_html__('Copies', 'honeill-media-duplicate-manager') . '</h2>';
        if (!$copies) {
            echo '<p class="honeill-mdm-muted">' . esc_html__('None recorded.', 'honeill-media-duplicate-manager') . '</p>';
        } else {
            echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Copies', 'honeill-media-duplicate-manager') . '"><table class="widefat striped"><thead><tr>';
            foreach (array(__('ID', 'honeill-media-duplicate-manager'), __('File', 'honeill-media-duplicate-manager'), __('Title', 'honeill-media-duplicate-manager'), __('Files moved to quarantine', 'honeill-media-duplicate-manager'), __('Space', 'honeill-media-duplicate-manager'), __('State', 'honeill-media-duplicate-manager')) as $heading) {
                echo '<th scope="col">' . esc_html($heading) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($copies as $part) {
                echo '<tr><th scope="row">' . esc_html((string) (int) $part->object_id) . '</th>';
                echo '<td><code>' . esc_html((string) $part->place !== '' ? (string) $part->place : '—') . '</code></td>';
                echo '<td>' . esc_html($titles[(int) $part->object_id] ?? '—') . '</td><td>';
                if ((string) $part->summary !== '') {
                    self::render_lines((string) $part->summary);
                } else {
                    echo esc_html($part->state === 'kept' || $part->state === 'binned' ? '—' : __('The record only: no file was moved', 'honeill-media-duplicate-manager'));
                }
                echo '</td><td>' . esc_html(size_format((int) $part->bytes, 1) ?: '0 B') . '</td>';
                echo '<td>' . esc_html(self::part_state_text($part)) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';

        echo '<section class="honeill-mdm-panel"><h2>' . esc_html__('What was changed', 'honeill-media-duplicate-manager') . '</h2>';
        if (!$changes) {
            echo '<p class="honeill-mdm-muted">' . esc_html__('Nothing on the site referred to these copies, so nothing was changed.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        $shown = array_slice($changes, 0, 500);
        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('What was changed', 'honeill-media-duplicate-manager') . '"><table class="widefat striped honeill-mdm-changes"><thead><tr>';
        foreach (array(__('Where', 'honeill-media-duplicate-manager'), __('From, and to', 'honeill-media-duplicate-manager'), __('State', 'honeill-media-duplicate-manager')) as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($shown as $part) {
            echo '<tr><th scope="row">' . esc_html(self::place_text((string) $part->place, (int) $part->object_id)) . '</th><td>';
            self::render_lines((string) $part->summary);
            echo '</td><td>' . esc_html(self::part_state_text($part)) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if (count($changes) > count($shown)) {
            /* translators: 1: number shown, 2: total number. */
            echo '<p class="honeill-mdm-muted">' . esc_html(sprintf(__('The first %1$s of %2$s are shown. The CSV download has them all.', 'honeill-media-duplicate-manager'), number_format_i18n(count($shown)), number_format_i18n(count($changes)))) . '</p>';
        }
        echo '</section>';
    }

    /**
     * Undo the clean-ups of one run, newest first, until the time is up.
     *
     * @return array{left:int,undone:int,failed:int,type:string,text:string}
     */
    private static function undo_run_step(string $run, float $deadline): array
    {
        global $wpdb;

        $table = self::log_table();
        $undone = 0;
        $failed = 0;
        $why = '';
        $before = PHP_INT_MAX;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        do {
            $ids = self::log_ready() ? array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE run = %s AND state = 'active' AND id < %d ORDER BY id DESC LIMIT 25", $run, $before))) : array();
            foreach ($ids as $id) {
                $before = $id;
                $result = self::undo_entry($id);
                if ($result['done']) {
                    $undone++;
                } else {
                    $failed++;
                    $why = $result['text'];
                }
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        } while ($ids);
        $left = self::log_ready() ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE run = %s AND state = 'active' AND id < %d", $run, $before)) : 0;
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        /* translators: %d: number of clean-ups undone. */
        $text = sprintf(_n('%d clean-up was undone.', '%d clean-ups were undone.', $undone, 'honeill-media-duplicate-manager'), $undone);
        $text .= self::not_undone_text($failed, $why);
        if ($left > 0) {
            /* translators: %d: number of clean-ups still to undo. */
            $text .= ' ' . sprintf(_n('%d more to go: press the button again.', '%d more to go: press the button again.', $left, 'honeill-media-duplicate-manager'), $left);
        }

        return array('left' => $left, 'undone' => $undone, 'failed' => $failed, 'type' => $failed ? 'warning' : 'success', 'text' => $text);
    }

    /** What is said of clean-ups that couldn't be undone, with the reason given for the last of them ('' for none). */
    private static function not_undone_text(int $failed, string $why): string
    {
        /* translators: 1: number of clean-ups, 2: the reason given for the last of them. */
        return $failed ? ' ' . sprintf(_n('%1$d couldn\'t be undone: %2$s', '%1$d couldn\'t be undone. The last reason given: %2$s', $failed, 'honeill-media-duplicate-manager'), $failed, $why) : '';
    }

    /** What can be done to the ticked clean-ups: undo them, or delete what they put in quarantine for good. */
    private static function render_log_bulk(): void
    {
        echo '<form id="honeill-mdm-log-bulk" class="honeill-mdm-log-bulk" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr(self::purge_question('ticked')) . '">';
        self::nonce_field('honeill_mdm_log_bulk');
        echo '<input type="hidden" name="action" value="honeill_mdm_log_bulk">';
        echo '<label for="honeill-mdm-log-do" class="screen-reader-text">' . esc_html__('What to do with the ticked clean-ups', 'honeill-media-duplicate-manager') . '</label>';
        echo '<select name="do" id="honeill-mdm-log-do">';
        echo '<option value="undo">' . esc_html__('Undo the ticked clean-ups', 'honeill-media-duplicate-manager') . '</option>';
        echo '<option value="purge">' . esc_html__('Delete what the ticked clean-ups put in quarantine, for good', 'honeill-media-duplicate-manager') . '</option>';
        echo '</select>';
        echo '<button type="submit" class="button">' . esc_html__('Apply', 'honeill-media-duplicate-manager') . '</button>';
        echo '</form>';
    }

    /** The ticked clean-ups, undone newest first or deleted for good, as far as the time allows. */
    public static function log_bulk_action(): void
    {
        self::verify_action('honeill_mdm_log_bulk');

        $ids = array_values(array_unique(array_filter(self::post_int_array('entries'))));
        rsort($ids);
        $purge = self::post_key('do') === 'purge';
        if ($purge && $ids) {
            Honeill_MDM_Logger::ask_first(self::purge_question('ticked'));
        }
        $deadline = microtime(true) + self::SCAN_TIME_BUDGET;
        $done = 0;
        $kept = 0;
        $left = 0;
        $failed = 0;
        $why = '';
        foreach ($ids as $index => $id) {
            if ($index > 0 && microtime(true) >= $deadline) {
                $left = count($ids) - $index;
                break;
            }
            if ($purge) {
                $result = self::purge_entries((string) $id, $deadline, true);
                $done += $result['closed'];
                $kept += $result['kept'];
            } else {
                $result = self::undo_entry($id);
                $done += $result['done'] ? 1 : 0;
                $failed += $result['done'] ? 0 : 1;
                $why = $result['done'] ? $why : $result['text'];
            }
        }
        if (!$ids) {
            self::flash('warning', __('Nothing was ticked.', 'honeill-media-duplicate-manager'));
        } else {
            $text = $purge
                /* translators: %d: number of clean-ups. */
                ? sprintf(_n('What %d clean-up put in quarantine was deleted for good.', 'What %d clean-ups put in quarantine was deleted for good.', $done, 'honeill-media-duplicate-manager'), $done)
                /* translators: %d: number of clean-ups. */
                : sprintf(_n('%d clean-up was undone.', '%d clean-ups were undone.', $done, 'honeill-media-duplicate-manager'), $done) . self::not_undone_text($failed, $why);
            if ($left > 0) {
                /* translators: %d: number of clean-ups not reached. */
                $text .= ' ' . sprintf(_n('%d was not reached in time: tick it and apply again.', '%d were not reached in time: tick them and apply again.', $left, 'honeill-media-duplicate-manager'), $left);
            } elseif ($purge && $done + $kept < count($ids)) {
                $text .= ' ' . __('The others had already been dealt with, or are left alone for now: they were made in the last minute, or a merge or another clean-up was at work.', 'honeill-media-duplicate-manager');
            }
            $text .= self::purge_kept_text($kept);
            self::flash($done > 0 ? 'success' : 'warning', $text);
        }
        wp_safe_redirect(self::admin_url('log', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    /** "Undo" for one clean-up, for a whole run, or (from a page loaded before 0.16.0) for the newest one. */
    public static function undo_merge(): void
    {
        self::verify_action('honeill_mdm_undo_merge');
        global $wpdb;

        $run = substr(self::post_key('run'), 0, 32);
        if ($run !== '') {
            $result = self::undo_run_step($run, microtime(true) + self::SCAN_TIME_BUDGET);
            self::flash($result['type'], $result['text']);
            wp_safe_redirect(self::admin_url('log', array('honeill_mdm_notice' => 'message', 'run' => $run)));
            exit;
        }

        $entry = self::post_int('entry');
        if (!$entry && self::log_ready()) {
            $table = self::log_table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; no input.
            $entry = (int) $wpdb->get_var("SELECT id FROM {$table} WHERE state = 'active' ORDER BY id DESC LIMIT 1");
        }
        $result = self::undo_entry($entry);
        self::flash($result['type'], $result['text']);
        wp_safe_redirect(self::admin_url(self::post_key('tab', 'log'), array('honeill_mdm_notice' => 'message')));
        exit;
    }

    /** One step of undoing a run, for the page to call until nothing is left. */
    public static function ajax_undo_run(): void
    {
        self::verify_ajax('honeill_mdm_undo_merge');

        $run = substr(self::post_key('run'), 0, 32);
        if ($run === '') {
            wp_send_json_error(array('message' => __('Unknown run.', 'honeill-media-duplicate-manager')), 400);
        }
        $result = self::undo_run_step($run, microtime(true) + self::MERGE_TIME_BUDGET);
        wp_send_json_success(array('left' => $result['left'], 'count' => $result['undone'], 'stalled' => $result['undone'] === 0, 'type' => $result['type'], 'message' => $result['text']));
    }

    /** @return string all | expired | an entry's ID, or '' for anything else. */
    private static function purge_which(): string
    {
        $which = self::post_key('which');
        return in_array($which, array('all', 'expired'), true) || ($which !== '' && ctype_digit($which)) ? $which : '';
    }

    /** What is said of clean-ups that "delete for good" left out ('' for none). */
    private static function purge_kept_text(int $kept): string
    {
        /* translators: %d: number of clean-ups. */
        return $kept ? ' ' . sprintf(_n('%d was left out because the image it kept no longer exists, so what it holds may be the last of it: undo it, or delete it by itself.', '%d were left out because the image they kept no longer exists, so what they hold may be the last of it: undo them, or delete them one by one.', $kept, 'honeill-media-duplicate-manager'), $kept) : '';
    }

    /**
     * @param array{left:int,closed:int,freed:int,kept:int} $result
     * @return array{type:string,text:string}
     */
    private static function purge_message(array $result): array
    {
        if ($result['closed'] === 0) {
            return array('type' => 'warning', 'text' => $result['kept'] ? __('Nothing was deleted.', 'honeill-media-duplicate-manager') . self::purge_kept_text($result['kept']) : __('Nothing was deleted. A clean-up made in the last minute, or while a merge or another clean-up is at work, is left alone for now; anything else has already been dealt with.', 'honeill-media-duplicate-manager'));
        }
        /* translators: 1: number of clean-ups, 2: disk space freed. */
        $text = sprintf(_n('What %1$d clean-up put in quarantine was deleted for good, freeing %2$s.', 'What %1$d clean-ups put in quarantine was deleted for good, freeing %2$s.', $result['closed'], 'honeill-media-duplicate-manager'), $result['closed'], size_format($result['freed'], 1) ?: '0 B');
        if ($result['left'] > 0) {
            /* translators: %d: number of clean-ups still to do. */
            $text .= ' ' . sprintf(_n('%d more to go: press the button again.', '%d more to go: press the button again.', $result['left'], 'honeill-media-duplicate-manager'), $result['left']);
        }
        return array('type' => 'success', 'text' => $text . self::purge_kept_text($result['kept']));
    }

    /** "Delete for good now": one clean-up, or everything in quarantine. */
    public static function purge_action(): void
    {
        self::verify_action('honeill_mdm_purge');

        $which = self::purge_which();
        if ($which !== '') {
            Honeill_MDM_Logger::ask_first(self::purge_question($which));
            $message = self::purge_message(self::purge_entries($which, microtime(true) + self::SCAN_TIME_BUDGET));
            self::flash($message['type'], $message['text']);
        }
        wp_safe_redirect(self::admin_url('log', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    /** One step of emptying the quarantine, for the page to call until nothing is left. */
    public static function ajax_purge(): void
    {
        self::verify_ajax('honeill_mdm_purge');

        $which = self::purge_which();
        if ($which === '') {
            wp_send_json_error(array('message' => __('Unknown request.', 'honeill-media-duplicate-manager')), 400);
        }
        $result = self::purge_entries($which, microtime(true) + self::MERGE_TIME_BUDGET);
        $message = self::purge_message($result);
        wp_send_json_success(array('left' => $result['left'], 'count' => $result['closed'], 'stalled' => $result['closed'] === 0, 'type' => $message['type'], 'message' => $message['text']));
    }

    /** A value for a CSV cell. One that a spreadsheet would run as a formula gets a quote in front. */
    private static function csv_cell($value): string
    {
        $value = str_replace(array("\r\n", "\r", "\n"), ' | ', (string) $value);
        return preg_match('/^[=+\-@\t]/', $value) ? "'" . $value : $value;
    }

    /**
     * One line of the CSV. No escape character: spreadsheets only know doubled quotes, and PHP's default (a
     * backslash) leaves some undoubled.
     *
     * @param resource $out
     */
    private static function csv_line($out, array $cells): void
    {
        fputcsv($out, array_map(array(__CLASS__, 'csv_cell'), $cells), ',', '"', '');
    }

    /** The whole log as a CSV file: a line for every copy and every change, in batches so its size doesn't matter. */
    public static function export_log(): void
    {
        self::verify_action('honeill_mdm_export_log');
        global $wpdb;

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="honeill-mdm-clean-up-log-' . gmdate('Y-m-d') . '.csv"');
        header('X-Content-Type-Options: nosniff');

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the response itself, written as a stream.
        $out = fopen('php://output', 'w');
        if (!$out) {
            exit;
        }
        self::csv_line($out, array('Clean-up', 'When (UTC)', 'By', 'Kind', 'State', 'Kept ID', 'File', 'Line', 'ID', 'File or place', 'Bytes', 'Detail', 'Line state'));

        $table = self::log_table();
        $parts_table = self::parts_table();
        $users = array();
        $last = 0;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; values are prepared.
        while (self::log_ready()) {
            $entries = (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 200", $last));
            if (!$entries) {
                break;
            }
            $first = (int) $entries[0]->id;
            $last = (int) $entries[count($entries) - 1]->id;
            $by_entry = array();
            foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT cleanup_id, kind, state, object_id, place, bytes, summary FROM {$parts_table} WHERE cleanup_id >= %d AND cleanup_id <= %d ORDER BY id ASC", $first, $last)) as $part) {
                $by_entry[(int) $part->cleanup_id][] = $part;
            }
            foreach ($entries as $entry) {
                $user_id = (int) $entry->user_id;
                if (!isset($users[$user_id])) {
                    $user = $user_id ? get_userdata($user_id) : false;
                    $users[$user_id] = $user ? $user->user_login : '';
                }
                $head = array((int) $entry->id, (string) $entry->created, $users[$user_id], (string) $entry->type, (string) $entry->state, (int) $entry->keep_id, (string) $entry->label);
                $rows = $by_entry[(int) $entry->id] ?? array();
                if (!$rows) {
                    self::csv_line($out, array_merge($head, array('', '', '', '', '', '')));
                }
                foreach ($rows as $part) {
                    self::csv_line($out, array_merge($head, array($part->kind === 'change' ? 'reference' : ($part->kind === 'note' ? 'title' : 'copy'), (int) $part->object_id, (string) $part->place, (int) $part->bytes, (string) $part->summary, (string) $part->state)));
                }
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        fclose($out);
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }
}
