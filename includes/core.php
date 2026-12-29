<?php
/**
 * The plugin's main class: its constants and the state shared within a request, the boot that attaches
 * every hook, the menu and the screen's assets. The methods for each area are in the trait files next
 * to this one.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_MDM
{
    use Honeill_MDM_Screen;
    use Honeill_MDM_Cards;
    use Honeill_MDM_Scan;
    use Honeill_MDM_Settings;
    use Honeill_MDM_Ajax;
    use Honeill_MDM_Merge;
    use Honeill_MDM_Usage;
    use Honeill_MDM_Mentions;
    use Honeill_MDM_Replace;
    use Honeill_MDM_Replace_Values;
    use Honeill_MDM_Groups;
    use Honeill_MDM_Thumbnails;
    use Honeill_MDM_Overview;
    use Honeill_MDM_Diagnostics;
    use Honeill_MDM_Health;
    use Honeill_MDM_Unused;
    use Honeill_MDM_Disk;
    use Honeill_MDM_Disk_Screen;
    use Honeill_MDM_Disk_Clean;
    use Honeill_MDM_Quarantine;
    use Honeill_MDM_Log;
    use Honeill_MDM_Log_Screen;
    use Honeill_MDM_Preview;
    use Honeill_MDM_Jobs;
    use Honeill_MDM_Merge_All;
    use Honeill_MDM_Visual;
    use Honeill_MDM_Library;
    use Honeill_MDM_Helpers;
    use Honeill_MDM_Privacy;
    use Honeill_MDM_Fingerprint;

    public const VERSION = HONEILL_MDM_VERSION;

    /*
     * Fingerprint post meta from before 1.3.0, when they moved into the shared table (includes/fingerprints.php).
     * Kept to move them and for the renames of much older versions; nothing reads or writes them otherwise.
     */
    private const SHA_META = '_honeill_mdm_sha256';
    /** The main file's size in bytes (0 = unreadable). Only files that share a size are hashed. */
    private const FSIZE_META = '_honeill_mdm_filesize';
    /** The full-size original's size in bytes, when WordPress kept a scaled-down copy as the image's file (0 = none). */
    private const ORIGINAL_SIZE_META = '_honeill_mdm_original_size';
    /** The original's SHA-256 hash, once a lookup or an upload needed it. */
    private const ORIGINAL_SHA_META = '_honeill_mdm_original_sha256';
    private const VISUAL_META = '_honeill_mdm_visual_hash';
    private const VISUAL_SKIP_META = '_honeill_mdm_visual_skipped';
    /** "{detail}|{colour}|{ratio}": greyscale entropy x100, colour signature (30 hex digits), width/height x1000. */
    private const VISUAL_INFO_META = '_honeill_mdm_visual_info';
    /** Imported thumbnails: the original's attachment ID, "file:{path}" if only its file exists, or "none". */
    private const VARIANT_META = '_honeill_mdm_variant_of';
    /** How far moving the fingerprints from post meta into the shared table has got (1.3.0). */
    private const OPT_FINGERPRINTS_MOVED = 'honeill_mdm_fingerprints_moved';
    /** Bytes on disk used by an attachment's files. */
    private const BYTES_META = '_honeill_mdm_bytes';
    /** How many places the usage check found an attachment in. */
    private const USAGE_META = '_honeill_mdm_usage';

    private const OPT_DISTANCE = 'honeill_mdm_visual_distance';
    private const OPT_BATCH = 'honeill_mdm_batch_size';
    private const OPT_DEEP_USAGE = 'honeill_mdm_deep_usage';
    private const OPT_DELETE_MODE = 'honeill_mdm_delete_mode';
    private const OPT_IGNORED = 'honeill_mdm_ignored_signatures';
    /** Sets of attachment IDs marked "not duplicates of each other" (kept across re-scans). */
    private const OPT_DISMISSED = 'honeill_mdm_dismissed_sets';
    /** Running total of disk space freed, in bytes. */
    private const OPT_FREED = 'honeill_mdm_space_freed';
    /** The most recent clean-ups (merges, unused deletions, thumbnail clean-ups), newest first. */
    private const OPT_HISTORY = 'honeill_mdm_cleanup_history';
    private const HISTORY_SIZE = 100;
    /** Where the last merges were kept before 0.16.0. They move into the clean-up log on upgrade. */
    private const OPT_UNDO = 'honeill_mdm_undo';
    private const OPT_VERSION = 'honeill_mdm_version';
    /** Days a removed copy stays in quarantine, and a clean-up can be undone, before it is deleted for good. */
    private const OPT_QUARANTINE_DAYS = 'honeill_mdm_quarantine_days';
    private const DEFAULT_QUARANTINE_DAYS = 30;
    /** The quarantine folder's name inside the uploads folder. It ends in a random string, so its address can't be guessed. */
    private const OPT_QUARANTINE_DIR = 'honeill_mdm_quarantine_dir';
    /** Which version of the clean-up log's two tables this site has. */
    private const OPT_LOG_DB = 'honeill_mdm_cleanup_db';
    private const LOG_DB_VERSION = '2';
    /** Rows on each page of the Clean-up Log. */
    private const LOG_ROWS = 50;
    /** The disk clean-up in progress: which kind of file, where it has got to and what it has done. */
    private const OPT_DISK_CLEAN = 'honeill_mdm_disk_clean';
    /** Files a disk clean-up lists, checks for links and deals with at a time. */
    private const DISK_CLEAN_BATCH = 500;
    /** On a user: they have hidden the note shown on live sites. */
    private const LIVE_NOTE_META = 'honeill_mdm_live_note_hidden';
    /** A file's size and modified time when a scan read it ("size:mtime"), so a changed file is noticed. */
    private const STAT_META = '_honeill_mdm_stat';
    /** The pass that compares scanned files with what the scans saw, and when it last finished. */
    private const OPT_FRESH = 'honeill_mdm_fresh';
    /** Seconds before a scan step starts another such pass by itself. */
    private const FRESH_EVERY = 900;
    /** The site (address and uploads folder) the stored scan results were made on. */
    private const OPT_SCANNED_ON = 'honeill_mdm_scanned_on';
    /** Folders, file types and attachments the scans leave alone. */
    private const OPT_EXCLUDE = 'honeill_mdm_exclude';
    /** Other addresses this site has had, whose links to the uploads folder count as its own. */
    private const OPT_OTHER_HOSTS = 'honeill_mdm_other_hosts';
    /** The background run (a scan or "merge all"), running or finished. */
    private const OPT_JOB = 'honeill_mdm_job';
    private const JOB_HOOK = 'honeill_mdm_job_step';
    private const JOB_LOCK = 'honeill_mdm_job_lock';
    /** A background run stops itself after this many steps in a row that finish nothing. */
    private const JOB_MAX_STALLS = 5;
    /** How long the scans and merges take. */
    private const OPT_TIMINGS = 'honeill_mdm_timings';
    private const HOW_META = 'honeill_mdm_how_closed';
    /** The usage check in progress: the attachments being counted, where the read has got to and the counts so far. */
    private const OPT_USAGE_PASS = 'honeill_mdm_usage_pass';
    /** Attachments counted by one usage pass (one read of every table). */
    private const USAGE_PASS_SIZE = 1000;
    /** Rows read per query by a usage pass. */
    private const PASS_ROWS = 2000;
    /** Seconds per merge request: well inside a 30-second PHP limit. A bigger group carries on in the next request. */
    private const MERGE_TIME_BUDGET = 10;
    /** Copies in "Merge all"'s first batch. Each later batch is sized from how long the last one took. */
    private const MERGE_BATCH_START = 100;
    /** The fewest and the most copies in one "Merge all" batch: one read of the site finds them all, one more checks them all. */
    private const MERGE_BATCH_MIN = 20;
    private const MERGE_BATCH_COPIES = 1000;
    /** Seconds of work a "Merge all" batch is sized to take, so its groups count as done often. */
    private const MERGE_BATCH_SECONDS = 45;
    /** A running background run with no step from WP-Cron for this long is said to be moving only while a page is open. */
    private const JOB_CRON_QUIET = 300;
    /** More rows than this that might refer to one copy, and its merge searches the whole site as before. */
    private const FIND_ROWS_MAX = 5000;
    /** The same for all copies of a batch together: kept between steps in one setting, which has to stay well under a megabyte. */
    private const FIND_ROWS_ALL = 40000;
    /** Names used before 0.13, moved to the ones above on upgrade. */
    private const LEGACY_OPTIONS = array(
        'honeill_visual_distance' => self::OPT_DISTANCE,
        'honeill_batch_size' => self::OPT_BATCH,
        'honeill_deep_usage' => self::OPT_DEEP_USAGE,
        'honeill_delete_mode' => self::OPT_DELETE_MODE,
        'honeill_ignored_signatures' => self::OPT_IGNORED,
        'honeill_dismissed_sets' => self::OPT_DISMISSED,
        'honeill_space_freed' => self::OPT_FREED,
        'honeill_cleanup_history' => self::OPT_HISTORY,
    );
    private const LEGACY_META = array(
        '_honeill_sha256' => self::SHA_META,
        '_honeill_filesize' => self::FSIZE_META,
        '_honeill_visual_hash' => self::VISUAL_META,
        '_honeill_visual_skipped' => self::VISUAL_SKIP_META,
        '_honeill_visual_info' => self::VISUAL_INFO_META,
        '_honeill_variant_of' => self::VARIANT_META,
        '_honeill_bytes' => self::BYTES_META,
        '_honeill_usage' => self::USAGE_META,
    );

    /** The walk through the uploads folder: where it has got to, and what it has counted (the Disk Usage tab). */
    private const OPT_FOLDERS = 'honeill_mdm_folders';
    /** What the disk measurement notes besides sizes: files in sizes no longer registered, and originals beside a scaled copy. */
    private const OPT_DISK_EXTRA = 'honeill_mdm_disk_extra';
    /** Videos larger than this many megabytes are pointed out in the largest files list. */
    private const OPT_LARGE_VIDEO = 'honeill_mdm_large_video';
    private const DEFAULT_LARGE_VIDEO = 50;
    /** Most names one folder can hold and still be checked file by file (they are sorted in memory). */
    private const FOLDER_MAX_FILES = 400000;
    /** Rows in each of the Disk Usage tab's lists. */
    private const DISK_ROWS = 50;

    private const DEFAULT_BATCH_SIZE = 75;
    private const DEFAULT_VISUAL_DISTANCE = 6;

    /** Hard cap on distinct visual hashes compared per render (keeps the O(n^2) pass bounded). */
    /** Safety limit on distinct fingerprints grouped in one pass (bucketing keeps this fast well beyond it). */
    private const MAX_DISTINCT_HASHES = 100000;
    private const TABS = array('overview', 'exact', 'similar', 'thumbnails', 'unused', 'disk', 'log', 'settings', 'diagnostics', 'help');

    /** Groups shown per page. */
    private const GROUPS_PER_PAGE = 20;
    /** Most images a similar group can hold, so one bad match can't sweep up hundreds. */
    private const MAX_GROUP_SIZE = 12;
    /** Fingerprint distance at or below which two images of the same shape count as the same picture. */
    private const SAME_PICTURE_DISTANCE = 4;
    /** Soft time budget (seconds) for a single scan request. */
    private const SCAN_TIME_BUDGET = 20;
    /** Seconds per background scan request: short enough for any host's timeout and a lively progress bar. */
    private const STEP_TIME_BUDGET = 5;
    /** Scans the background loop can drive, by their form action. */
    private const STEP_SCANS = array('honeill_mdm_scan_exact', 'honeill_mdm_scan_visual', 'honeill_mdm_scan_thumbnails', 'honeill_mdm_scan_bytes', 'honeill_mdm_scan_usage', 'honeill_mdm_scan_folders');
    /** "Start again" for each of those scans: the tab it is on, and the post meta and options that hold what it stored (the exact and similar scans' results are in the fingerprint table: forget_scan()). */
    private const RESCANS = array(
        'honeill_mdm_scan_exact' => array('exact', array(), array()),
        'honeill_mdm_scan_visual' => array('similar', array(), array()),
        'honeill_mdm_scan_thumbnails' => array('thumbnails', array(self::VARIANT_META), array()),
        'honeill_mdm_scan_bytes' => array('overview', array(self::BYTES_META), array(self::OPT_DISK_EXTRA)),
        'honeill_mdm_scan_usage' => array('unused', array(self::USAGE_META), array(self::OPT_USAGE_PASS)),
        'honeill_mdm_scan_folders' => array('disk', array(), array(self::OPT_FOLDERS)),
    );

    /** How many names the folder walk deals with between looks at the clock. */
    private static $folder_slice = 200;

    /** @var array<int,int> Per-request usage memo. */
    private static $usage_memo = array();
    /** @var array<int,int>|null What file_twins() read. */
    private static $twins = null;
    /** @var array{folders:string[],types:string[],ids:int[]}|null What the scans leave alone, read once per request. */
    private static $exclusions = null;

    /** @var array{id:int,old:string,ext:string,new_noext:string,new_ext:string,new_full:string,new_dir:string,new_meta:mixed,uploads:string,hosts:string[]}|null Resized-URL context for the merge in progress. */
    private static $resized = null;

    /**
     * True while counting usage (a dry run with no master). Counting is deliberately cautious: anything
     * that might be a reference to the image counts, so a copy is never deleted while something may still
     * show it. Rewriting only changes what is certainly a reference.
     */
    private static $counting = false;

    /** @var array{counts:array<int,int>,where:array<int,string[]>,again:float} What uses_now() last found, and when it may look again. */
    private static $fresh = array('counts' => array(), 'where' => array(), 'again' => 0.0);

    /** @var bool PCRE gave up part-way through the string being rewritten, so the string is left as it was. */
    private static $pcre_failed = false;

    /** @var bool The value being counted names the image inside something that can only be read as text (note_hidden_use()). */
    private static $hidden_use = false;

    /** @var array{id:int,own:array<string,string>,folder:string,pattern:string}|null How the files of the image being repointed or counted are found in a text (null when they stay where they are, so only its number counts). */
    private static $files = null;

    /** @var string Something every address of those files has in it ('' when there is no such thing). */
    private static $hint = '';

    /** @var int The clean-up log entry that the clean-up in progress writes each change to (0 when none is running). */
    private static $entry = 0;

    /** @var int The attachment whose references are being moved, noted beside each change. */
    private static $copy = 0;

    /** @var array<string,int[]|false>|null The only rows the copy being merged can be in, by table (false: search the whole table; null: no limit). */
    private static $only_rows = null;

    /** @var string Entries made by one bulk action share this, so the whole run can be undone together. */
    private static $run = '';

    /** @var string What this request wrote into the background run's lock row, so it only ever removes its own lock. */
    private static $lock = '';

    /** @var int How many parts of this request are inside a turn (take_turn()): the lock is asked for and let go of once. */
    private static $turns = 0;

    /** @var string Why the last attempt to hold files in quarantine failed, for the log. */
    private static $hold_problem = '';

    /** @var array<int,array>|null What a preview has found so far (null when not previewing). */
    private static $preview = null;

    /** @var int An attachment the plugin is itself restoring or deleting, so its own hooks on the media bin leave it alone. */
    private static $handling = 0;

    /** Upload path (without extension) of the image being repointed or counted, for stored {id, url} image objects. */
    private static $seed = '';

    /** @var array<int,true> Posts whose Elementor data changed, so their generated CSS is rebuilt. */
    private static $elementor_posts = array();

    /** Meta keys whose bare-number values may be an image ID (custom fields from plugins other than ACF). */
    private const MAYBE_IMAGE_KEY = '/(image|img|photo|picture|logo|icon|thumb|banner|background|avatar|media|gallery|attachment|poster|cover|hero|slide)/i';
    /** Names that have one of those in them and hold a measurement. */
    private const NOT_IMAGE_KEY = '/(?<!full)(?<!full[_-])(?:width|height|size|speed|columns?)$|[_-]per[_-][a-z]+$/i';

    /** Kinds of ACF field in which a number is never an image's. Its icons and post fields, and what other plugins add, aren't here. */
    private const ACF_NO_IMAGE = array('text', 'textarea', 'number', 'range', 'email', 'url', 'password', 'wysiwyg', 'oembed', 'select', 'checkbox', 'radio', 'button_group', 'true_false', 'link', 'taxonomy', 'user', 'google_map', 'date_picker', 'date_time_picker', 'time_picker', 'color_picker', 'message', 'accordion', 'tab', 'group', 'repeater', 'flexible_content', 'clone');

    /** What can't be in a file name as it is found in content, so a name that has one comes apart there (PCRE). */
    private const NAME_BREAK = '#[/\\\\\s"\'<>()=,;:?&|*]#';

    /** Before an address that has no host of its own: not the end of another site's address (PCRE). */
    private const NO_HOST = '(?<![A-Za-z0-9.\-_~%:\]])';

    /** After an address: another ending, so it is another file's name that goes on, "photo.jpg.zip" (PCRE). */
    private const MORE_NAME = '\.[A-Za-z0-9]{2,5}(?![A-Za-z0-9])';

    /** What WordPress and retina plugins add to an image's file name for the versions of it they make (PCRE). */
    private const FILE_SUFFIX = '(?:-\d+x\d+|-scaled|-rotated|-e\d{6,})*(?:@\dx)?';
    /** The same after an image's own name, also where WordPress made it a picture of another kind: "report-pdf.jpg". */
    private const NAME_ADDED = '(?:-(?:pdf|jpe?g|png|gif|webp|avif|heic))?' . self::FILE_SUFFIX;

    /** Filename ending "-{W}x{H}.{ext}" (MySQL REGEXP form, for the candidate query). */
    private const SIZE_SUFFIX_REGEXP = '-[0-9]+x[0-9]+[.][A-Za-z0-9]+$';


    public static function boot(): void
    {
        add_action('admin_menu', array(__CLASS__, 'register_menu'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_assets'));
        add_action('admin_post_honeill_mdm_scan_exact', array(__CLASS__, 'scan_exact'));
        add_action('admin_post_honeill_mdm_scan_visual', array(__CLASS__, 'scan_visual'));
        add_action('admin_post_honeill_mdm_merge_duplicates', array(__CLASS__, 'merge_duplicates'));
        add_action('admin_post_honeill_mdm_dismiss_group', array(__CLASS__, 'dismiss_group'));
        add_action('admin_post_honeill_mdm_reset_ignored', array(__CLASS__, 'reset_ignored'));
        add_action('admin_post_honeill_mdm_save_settings', array(__CLASS__, 'save_settings'));
        add_action('admin_init', array(__CLASS__, 'privacy_policy_content'));
        add_filter('wp_privacy_personal_data_exporters', array(__CLASS__, 'register_exporter'));
        add_filter('wp_privacy_personal_data_erasers', array(__CLASS__, 'register_eraser'));
        add_action('admin_post_honeill_mdm_retry_skipped', array(__CLASS__, 'retry_skipped'));
        add_action('wp_ajax_honeill_mdm_merge', array(__CLASS__, 'ajax_merge'));
        add_action('wp_ajax_honeill_mdm_dismiss', array(__CLASS__, 'ajax_dismiss'));
        add_action('admin_post_honeill_mdm_job_start', array(__CLASS__, 'job_start_action'));
        add_action('admin_post_honeill_mdm_job_control', array(__CLASS__, 'job_control_action'));
        add_action('wp_ajax_honeill_mdm_job', array(__CLASS__, 'ajax_job'));
        add_action('wp_ajax_honeill_mdm_how', array(__CLASS__, 'ajax_how'));
        add_action(self::JOB_HOOK, array(__CLASS__, 'job_cron'));
        add_action('honeill_mdm_prune', array(__CLASS__, 'job_nudge'));
        add_action('admin_post_honeill_mdm_recheck', array(__CLASS__, 'recheck_action'));
        add_action('admin_post_honeill_mdm_keep_results', array(__CLASS__, 'keep_results_action'));
        add_action('admin_post_honeill_mdm_rescan', array(__CLASS__, 'rescan'));
        add_action('admin_post_honeill_mdm_scan_thumbnails', array(__CLASS__, 'scan_thumbnails'));
        add_action('admin_post_honeill_mdm_thumbnails', array(__CLASS__, 'thumbnails_action'));
        add_action('wp_ajax_honeill_mdm_thumbnails', array(__CLASS__, 'ajax_thumbnails'));
        add_action('wp_ajax_honeill_mdm_thumbnails_next', array(__CLASS__, 'ajax_thumbnails_next'));
        add_action('admin_post_honeill_mdm_scan_bytes', array(__CLASS__, 'scan_bytes'));
        add_action('admin_post_honeill_mdm_scan_usage', array(__CLASS__, 'scan_usage'));
        add_action('admin_post_honeill_mdm_scan_folders', array(__CLASS__, 'scan_folders'));
        add_action('admin_post_honeill_mdm_delete_unused', array(__CLASS__, 'delete_unused_action'));
        add_action('wp_ajax_honeill_mdm_delete_unused', array(__CLASS__, 'ajax_delete_unused'));
        add_action('admin_post_honeill_mdm_diagnostics', array(__CLASS__, 'save_diagnostics'));
        add_action('admin_post_honeill_mdm_undo_merge', array(__CLASS__, 'undo_merge'));
        add_action('wp_ajax_honeill_mdm_undo_run', array(__CLASS__, 'ajax_undo_run'));
        add_action('admin_post_honeill_mdm_purge', array(__CLASS__, 'purge_action'));
        add_action('admin_post_honeill_mdm_log_bulk', array(__CLASS__, 'log_bulk_action'));
        add_action('wp_ajax_honeill_mdm_purge', array(__CLASS__, 'ajax_purge'));
        add_action('admin_post_honeill_mdm_export_log', array(__CLASS__, 'export_log'));
        add_action('wp_ajax_honeill_mdm_preview', array(__CLASS__, 'ajax_preview'));
        add_action('admin_post_honeill_mdm_hide_live_note', array(__CLASS__, 'hide_live_note'));
        add_action('admin_post_honeill_mdm_disk_clean', array(__CLASS__, 'disk_clean_action'));
        add_action('wp_ajax_honeill_mdm_disk_clean', array(__CLASS__, 'ajax_disk_clean'));
        add_action('delete_attachment', array(__CLASS__, 'on_delete_attachment'));
        add_filter('pre_untrash_post', array(__CLASS__, 'on_pre_untrash'), 10, 2);
        add_action('honeill_mdm_prune', array(__CLASS__, 'purge_expired'));
        add_action('honeill_mdm_purge', array(__CLASS__, 'purge_expired'));
        add_action('admin_init', array(__CLASS__, 'maybe_upgrade'));
        add_filter('removable_query_args', array(__CLASS__, 'forget_notice'));
        add_action('trashed_post', array(__CLASS__, 'forget_trashed'));
        add_filter('wp_generate_attachment_metadata', array('Honeill_MDM_Fingerprints', 'on_upload'), 20, 2);
        add_action('delete_attachment', array('Honeill_MDM_Fingerprints', 'forget'));
        add_action('init', array('Honeill_MDM_Fingerprints', 'install'));
        add_action('admin_init', array(__CLASS__, 'move_fingerprints_soon'));
        add_action('honeill_mdm_prune', array(__CLASS__, 'move_fingerprints_soon'));
        add_action('wp_ajax_honeill_mdm_scan_step', array(__CLASS__, 'ajax_scan_step'));
        add_filter('site_status_tests', array(__CLASS__, 'site_health_tests'));
        add_action('honeill_mdm_prune', array('Honeill_MDM_Logger', 'prune'));
        add_action('admin_init', array(__CLASS__, 'schedule_prune'));
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('honeill-mdm', 'Honeill_MDM_CLI');
        }
    }

    /** "Settings" on the Plugins screen. */
    public static function action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::admin_url('settings')) . '">' . esc_html__('Settings', 'honeill-media-duplicate-manager') . '</a>');
        return $links;
    }

    public static function register_menu(): void
    {
        add_media_page(
            __('HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            __('HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            'manage_options',
            'honeill-media-duplicate-manager',
            array(__CLASS__, 'render_page')
        );
    }

    public static function enqueue_assets(string $hook): void
    {
        if ($hook !== 'media_page_honeill-media-duplicate-manager') {
            return;
        }

        wp_enqueue_style(
            'honeill-mdm-admin',
            plugins_url('assets/admin.css', HONEILL_MDM_FILE),
            array(),
            self::VERSION
        );

        wp_enqueue_script(
            'honeill-mdm-admin',
            plugins_url('assets/admin.js', HONEILL_MDM_FILE),
            array('wp-a11y'),
            self::VERSION,
            true
        );

        $days = self::get_quarantine_days();
        wp_enqueue_script(
            'honeill-mdm-admin-runs',
            plugins_url('assets/admin-runs.js', HONEILL_MDM_FILE),
            array('honeill-mdm-admin'),
            self::VERSION,
            true
        );

        wp_localize_script(
            'honeill-mdm-admin',
            'honeillMdm',
            array(
                /* translators: 1: number of copies ticked, 2: number of days. */
                'confirmDelete' => __('Merge %1$d ticked copy or copies into the master? References are repointed to the master first, then the copies go to quarantine. They are deleted for good after %2$d days; until then the merge can be undone from the Clean-up Log.', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of files whose references will be repointed. */
                'confirmRepoint' => __('Merge %d ticked copy or copies into the master? Safe mode is on: references are repointed and no file is removed. The merge can be undone from the Clean-up Log.', 'honeill-media-duplicate-manager'),
                'quarantineDays' => $days,
                'confirmDismiss' => __('Ignore this group? It is marked "not duplicates" and stops appearing. Nothing is changed or removed.', 'honeill-media-duplicate-manager'),
                'nothingPicked' => __('Tick at least one copy to merge, or use "Ignore".', 'honeill-media-duplicate-manager'),
                'deleteMode' => self::get_delete_mode(),
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'masterText' => __('Master', 'honeill-media-duplicate-manager'),
                'copyText' => __('This copy', 'honeill-media-duplicate-manager'),
                'identicalText' => __('Identical file', 'honeill-media-duplicate-manager'),
                /* translators: %d: visual similarity to the master, as a percentage. */
                'similarText' => __('%d%% similar', 'honeill-media-duplicate-manager'),
                'dismissNotice' => __('Dismiss this notice.', 'honeill-media-duplicate-manager'),
                'cancelling' => __('Cancelling… the step in progress finishes first, which can take up to half a minute.', 'honeill-media-duplicate-manager'),
                'scanRunning' => __('Scanning in the background. You can leave this tab open; it reloads with the results when it finishes.', 'honeill-media-duplicate-manager'),
                'scanStop' => __('Stop', 'honeill-media-duplicate-manager'),
                'scanStopped' => __('Stopped. Progress so far is saved; carry on any time.', 'honeill-media-duplicate-manager'),
                'scanDone' => __('Finished. Loading the results…', 'honeill-media-duplicate-manager'),
                'requestFailed' => __('The request failed. Reload the page and try again.', 'honeill-media-duplicate-manager'),
                'selectGroups' => __('Select at least one group first.', 'honeill-media-duplicate-manager'),
                'selectUnused' => __('Tick at least one attachment first.', 'honeill-media-duplicate-manager'),
                /* translators: 1: number of selected groups, 2: number of days. */
                'confirmBulkMerge' => __('Merge %1$d selected group(s)? In each one the suggested master is kept, and every other copy is repointed to it and moved to quarantine, where it is deleted for good after %2$d days. Until then the whole run can be undone from the Clean-up Log.', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of selected groups. */
                'confirmBulkRepoint' => __('Merge %d selected group(s)? Safe mode is on: in each one every copy is repointed to the suggested master, and no file is removed.', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of selected groups. */
                'confirmBulkDismiss' => __('Ignore %d selected group(s)? They are marked "not duplicates" and stop appearing.', 'honeill-media-duplicate-manager'),
                /* translators: 1: group being processed, 2: number of groups. */
                'mergingGroup' => __('Merging group %1$d of %2$d…', 'honeill-media-duplicate-manager'),
                /* translators: 1: group being processed, 2: number of groups. */
                'keepingGroup' => __('Ignoring group %1$d of %2$d…', 'honeill-media-duplicate-manager'),
                /* translators: 1: groups merged, 2: groups that could not be merged. */
                'bulkMerged' => __('%1$d group(s) merged. %2$d could not be merged: their cards are still shown.', 'honeill-media-duplicate-manager'),
                /* translators: 1: groups updated, 2: groups that failed. */
                'bulkKept' => __('%1$d group(s) ignored. %2$d failed.', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of copies still to merge. */
                'mergingMore' => __('Merging… %d more to go. Keep this page open.', 'honeill-media-duplicate-manager'),
                /* translators: 1: copies merged, 2: groups with problems. */
                'confirmThumbsRegenerate' => __('Regenerate the image details and resized copies of every original that has none? This can take a while on a big library. Keep this page open.', 'honeill-media-duplicate-manager'),
                'confirmThumbsKeep' => __('Delete every imported thumbnail record? References are moved to the original first, and the files stay on disk. The records go to quarantine, so this can be undone from the Clean-up Log.', 'honeill-media-duplicate-manager'),
                'confirmThumbsDelete' => __('Delete every imported thumbnail record, and the files the originals don\'t need? References are moved to the originals first. Records and files go to quarantine, so this can be undone from the Clean-up Log until they are deleted for good.', 'honeill-media-duplicate-manager'),
                /* translators: 1: originals handled so far, 2: originals still to go. */
                'thumbsProgress' => __('%1$d original(s) handled, about %2$d to go… Keep this page open.', 'honeill-media-duplicate-manager'),
                /* translators: %d: originals handled. */
                'thumbsDone' => __('Finished: %d original(s) handled. Reloading…', 'honeill-media-duplicate-manager'),
                /* translators: 1: number of attachments selected, 2: number of days. */
                'confirmUnused' => __('Delete %1$d selected attachment(s)? Each is checked for references again first. They and their files go to quarantine and are deleted for good after %2$d days; until then this can be undone from the Clean-up Log.', 'honeill-media-duplicate-manager'),
                'previewWait' => __('Working out what this would do…', 'honeill-media-duplicate-manager'),
                'previewReady' => __('Preview ready, below the buttons.', 'honeill-media-duplicate-manager'),
                'stepWorking' => __('Working… keep this page open.', 'honeill-media-duplicate-manager'),
                /* translators: 1: number dealt with so far, 2: number still to go. */
                'stepProgress' => __('%1$d done, %2$d to go… Keep this page open.', 'honeill-media-duplicate-manager'),
                'stepDone' => __('Finished. Reloading…', 'honeill-media-duplicate-manager'),
                /* translators: %s: disk space. */
                'freedSoFar' => __('Moved to quarantine so far: %s.', 'honeill-media-duplicate-manager'),
                'roleMaster' => __('Master: this one is kept', 'honeill-media-duplicate-manager'),
                'roleMerge' => __('Will be merged into the master', 'honeill-media-duplicate-manager'),
                'roleStay' => __('Not ticked: stays as it is', 'honeill-media-duplicate-manager'),
            )
        );
    }
}
