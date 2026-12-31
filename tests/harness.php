<?php
/**
 * WordPress, as far as the plugin's database and file work uses it, for the checks that need a real database
 * and real files: the uploads folder is a temporary one and WordPress's tables are stood in for by SQLite, so
 * the plugin's own SQL runs as written. Required by tests/quarantine.php, tests/batch-merge.php,
 * tests/certain.php, tests/languages.php and tests/meanwhile.php.
 */

if (!class_exists('SQLite3')) {
    echo "FAIL the quarantine checks need PHP's sqlite3 extension\n";
    exit(1);
}

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WEEK_IN_SECONDS', 7 * 86400);
define('YEAR_IN_SECONDS', 365 * 86400);
define('EMPTY_TRASH_DAYS', 30);
define('DB_NAME', 'test');

$root = sys_get_temp_dir() . '/honeill-mdm-q-' . getmypid();
$uploads = $root . '/uploads';
mkdir($uploads . '/2024/05', 0777, true);
register_shutdown_function(static function () use ($root): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($root);
});

/** SQLite behind the few $wpdb methods the plugin uses. MySQL's own syntax is translated where the two differ. */
final class Test_WPDB
{
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $termmeta = 'wp_termmeta';
    public $usermeta = 'wp_usermeta';
    public $options = 'wp_options';
    public $comments = 'wp_comments';
    public $commentmeta = 'wp_commentmeta';
    public $term_taxonomy = 'wp_term_taxonomy';
    public $term_relationships = 'wp_term_relationships';
    public $links = 'wp_links';
    public $insert_id = 0;
    public $fail_inserts_into = '';
    public $fail_updates_to = '';
    /** @var callable|null Run once, just after the clean-up log has been written to: somebody else's save, or the request dying. */
    public $after_log = null;
    /** The tables aren't in UTF-8: the server's MD5() of what they hold isn't PHP's. */
    public $not_utf8 = false;
    /** Another request has the database's named lock. */
    public $locked_by_other = false;
    /** @var callable|null Run once, when the lock is asked for: what the request that has it does before it lets go. */
    public $before_turn = null;
    /** Part of a query whose read fails, as when the connection drops: no rows, and why in last_error. */
    public $fail_reads_of = '';
    public $last_error = '';
    /** @var string[]|null Every query get_results() runs, while this is an array. */
    public $queries = null;
    /** @var SQLite3 */
    public $db;

    public function __construct()
    {
        $this->db = new SQLite3(':memory:');
        $this->db->exec('PRAGMA case_sensitive_like = ON');
        $this->db->createFunction('MD5', function ($text) { return md5($this->not_utf8 ? $text . ' in another character set' : $text); }, 1);
        $this->db->createFunction('GREATEST', 'max', 2);
        $this->db->createFunction('CONCAT', static function (...$parts) { return implode('', $parts); });
        $this->db->createFunction('REGEXP', static function ($pattern, $text) { return preg_match('/' . $pattern . '/', $text); }, 2);
        $this->db->createFunction('GET_LOCK', function () { return $this->locked_by_other ? 0 : 1; }, 2);
        $this->db->createFunction('RELEASE_LOCK', static function () { return 1; }, 1);
        $this->db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY AUTOINCREMENT, post_type TEXT DEFAULT 'post', post_status TEXT DEFAULT 'publish', post_title TEXT DEFAULT '', post_content TEXT DEFAULT '', post_excerpt TEXT DEFAULT '', post_parent INTEGER DEFAULT 0, post_modified_gmt TEXT DEFAULT '0000-00-00 00:00:00', post_date_gmt TEXT DEFAULT '2024-05-01 00:00:00', guid TEXT DEFAULT '')");
        $this->db->exec("CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY AUTOINCREMENT, term_id INTEGER, taxonomy TEXT, description TEXT DEFAULT '')");
        $this->db->exec('CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER)');
        $this->db->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->db->exec('CREATE TABLE wp_termmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, term_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->db->exec("CREATE TABLE wp_links (link_id INTEGER PRIMARY KEY AUTOINCREMENT, link_url TEXT DEFAULT '', link_image TEXT DEFAULT '', link_target TEXT DEFAULT '')");
        $this->db->exec("CREATE TABLE wp_comments (comment_ID INTEGER PRIMARY KEY AUTOINCREMENT, comment_type TEXT DEFAULT 'comment', comment_content TEXT DEFAULT '')");
        $this->db->exec('CREATE TABLE wp_commentmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, comment_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->db->exec('CREATE TABLE wp_usermeta (umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->db->exec('CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT DEFAULT \'yes\')');
    }

    public function get_charset_collate() { return ''; }
    public function hide_errors() { return true; }
    public function show_errors($show = true) {}
    public function suppress_errors($on = true) { return false; }
    public function esc_like($text) { return addcslashes($text, '_%\\'); }

    private function quote($value): string
    {
        return $value === null ? 'NULL' : "'" . SQLite3::escapeString((string) $value) . "'";
    }

    public function prepare($sql, ...$args)
    {
        $args = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
        $i = 0;
        return preg_replace_callback('/%[ds]/', function ($m) use (&$i, $args) {
            $value = $args[$i++];
            return $m[0] === '%d' ? (string) (int) $value : $this->quote($value);
        }, $sql);
    }

    private function translate(string $sql): string
    {
        if (strpos($sql, 'SET SESSION ') === 0) {
            return 'SELECT 1';
        }
        $sql = (string) preg_replace('/CAST\(([a-z_]+) AS BINARY\)/', '$1', $sql);
        $sql = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
        // MySQL's LIKE treats a backslash as its escape character without being told.
        return (string) preg_replace("/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql);
    }

    public function get_results($sql)
    {
        if (is_array($this->queries)) {
            $this->queries[] = $sql;
        }
        if ($this->before_turn && strpos($sql, 'GET_LOCK') !== false) {
            $then = $this->before_turn;
            $this->before_turn = null;
            $then();
        }
        $this->last_error = $this->fail_reads_of !== '' && strpos($sql, $this->fail_reads_of) !== false ? 'Lost connection to server during query' : '';
        if ($this->last_error !== '') {
            return array();
        }
        if (preg_match("/^SHOW TABLES LIKE '(.+)'$/", $sql, $m)) {
            $name = stripslashes($m[1]);
            $found = $this->db->querySingle("SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $this->quote($name) . ' COLLATE NOCASE');
            return $found ? array((object) array('name' => strtolower($found))) : array(); // as a Windows server answers
        }
        $result = $this->db->query($this->translate($sql));
        $rows = array();
        while ($result && $row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = (object) array_map(static function ($v) { return $v === null ? null : (string) $v; }, $row);
        }
        return $rows;
    }

    public function get_row($sql) { return $this->get_results($sql)[0] ?? null; }
    /** As WordPress does it: an empty value comes back as null, like no row at all. */
    public function get_var($sql) { $row = $this->get_row($sql); $value = $row ? array_values((array) $row)[0] : null; return $value === '' ? null : $value; }
    public function get_col($sql) { return array_map(static function ($row) { return array_values((array) $row)[0]; }, $this->get_results($sql)); }
    public $fail_queries_matching = '';

    public function query($sql)
    {
        $this->last_error = '';
        if (($this->fail_queries_matching !== '' && strpos($sql, $this->fail_queries_matching) !== false) || ($this->fail_updates_to !== '' && strpos($sql, "UPDATE {$this->fail_updates_to} ") === 0)) {
            return false;
        }
        $this->db->exec($this->translate($sql));
        return $this->db->changes();
    }

    public function insert($table, $data)
    {
        $this->last_error = '';
        if ($this->fail_inserts_into === $table) {
            return false;
        }
        $this->db->exec("INSERT INTO {$table} (" . implode(', ', array_keys($data)) . ') VALUES (' . implode(', ', array_map(array($this, 'quote'), $data)) . ')');
        $this->insert_id = $id = $this->db->lastInsertRowID();
        if ($this->after_log && $table === 'wp_honeill_mdm_cleanup_parts') {
            $then = $this->after_log;
            $this->after_log = null;
            $then();
            $this->insert_id = $id;
        }
        return 1;
    }

    private function where(array $where): string
    {
        $parts = array();
        foreach ($where as $column => $value) {
            $parts[] = $column . ' = ' . $this->quote($value);
        }
        return implode(' AND ', $parts);
    }

    public function update($table, $data, $where)
    {
        $this->last_error = '';
        if ($this->fail_updates_to === $table) {
            return false;
        }
        $set = array();
        foreach ($data as $column => $value) {
            $set[] = $column . ' = ' . $this->quote($value);
        }
        $this->db->exec("UPDATE {$table} SET " . implode(', ', $set) . ' WHERE ' . $this->where($where));
        return $this->db->changes();
    }

    public function delete($table, $where)
    {
        $this->last_error = '';
        $this->db->exec("DELETE FROM {$table} WHERE " . $this->where($where));
        return $this->db->changes();
    }
}
$GLOBALS['wpdb'] = $wpdb = new Test_WPDB();
$GLOBALS['stub'] = array('basedir' => $uploads, 'logged' => array(), 'actions' => array(), 'trash_blocked' => false, 'acting_as' => array(7));

// --- WordPress, as far as these parts of the plugin use it ---------------------------------------------
function add_action(...$a) {}
function add_filter($hook = '', $callback = null, ...$a)
{
    if ($hook === 'wp_delete_file') {
        $GLOBALS['stub']['keeps'][] = $callback;
    }
}
function __($s) { return $s; }
function _n($single, $plural, $n) { return (int) $n === 1 ? $single : $plural; }
function esc_url_raw($u) { return $u; }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function absint($n) { return abs((int) $n); }
function wp_basename($p) { return basename((string) $p); }
function wp_normalize_path($p) { return str_replace('\\', '/', (string) $p); }
function untrailingslashit($s) { return rtrim((string) $s, '/'); }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function set_url_scheme($u, $s) { return preg_replace('#^\w+://#', $s . '://', $u); }
function wp_make_link_relative($u) { return preg_replace('#^(https?:)?//[^/]+#', '', $u); }
function wp_get_upload_dir() { return array('baseurl' => 'https://example.test/wp-content/uploads', 'basedir' => $GLOBALS['stub']['basedir']); }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function wp_delete_file($file)
{
    foreach ($GLOBALS['stub']['keeps'] ?? array() as $keeps) {
        $file = $keeps($file);
    }
    if (!empty($file)) {
        @unlink($file);
    }
}
function path_is_absolute($path) { return strpos((string) $path, '/') === 0; }
function wp_generate_password($length = 12, $special = true, $extra = false) { return substr(str_repeat(md5(uniqid((string) mt_rand(), true)), 2), 0, $length); }
function wp_rand() { return mt_rand(); }
function size_format($bytes, $decimals = 0) { return $bytes > 0 ? round($bytes / 1024, $decimals) . ' KB' : false; }
function number_format_i18n($n) { return (string) $n; }
function wp_check_invalid_utf8($s, $strip = false) { return (string) $s; }
function wp_check_filetype($file) { $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION)); $types = array('jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf'); return array('ext' => $ext, 'type' => $types[$ext] ?? false); }
function wp_get_registered_image_subsizes() { return array('thumbnail' => array(), 'medium' => array(), 'large' => array()) + ($GLOBALS['stub']['sizes'] ?? array()); }
function validate_file($file) { return strpos($file, '..') !== false || strpos($file, '/') === 0 ? 1 : 0; }
function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
require __DIR__ . '/wp-functions.php';
function wp_json_encode($data, $options = 0, $depth = 512) { return json_encode($data, $options, $depth); }
function get_current_user_id() { return end($GLOBALS['stub']['acting_as']); }
function do_action($hook, ...$args) { $GLOBALS['stub']['actions'][] = $hook; }
function apply_filters($hook, $value, ...$args) { return isset($GLOBALS['stub']['filters'][$hook]) ? $GLOBALS['stub']['filters'][$hook]($value, ...$args) : $value; }
function update_meta_cache(...$a) { return true; }
function wp_cache_delete($key, $group = '') { unset($GLOBALS['stub']['stale'][$key]); return true; }
function clean_post_cache(...$a) {}
function clean_user_cache(...$a) {}
function clean_term_cache(...$a) {}
function get_transient($name) { $v = get_option('_transient_' . $name, null); return $v === null ? false : $v; }
function set_transient($name, $value, $expires = 0) { return update_option('_transient_' . $name, $value); }
function delete_transient($name) { return delete_option('_transient_' . $name); }
function wp_next_scheduled($hook) { return false; }
function wp_clear_scheduled_hook($hook) { return 0; }
function wp_doing_cron() { return false; }
function user_can($user, $capability) { return (int) $user === 7; }
function wp_set_current_user($user) { $GLOBALS['stub']['acting_as'][] = (int) $user; }
function home_url() { return 'https://example.test'; }
function esc_sql($text) { return SQLite3::escapeString((string) $text); }
if (!defined('MB_IN_BYTES')) {
    define('MB_IN_BYTES', 1048576);
}
function wp_schedule_single_event($time, $hook) { $GLOBALS['stub']['scheduled'][] = $hook; }
function _prime_post_caches(...$a) {}

/** One in "stale" isn't there as far as this request's cache knows; one in "after_read" is changed by somebody else right after it was read. */
function get_option($name, $default = false)
{
    global $wpdb;
    if (isset($GLOBALS['stub']['stale'][$name])) {
        return $default;
    }
    $row = $wpdb->get_row($wpdb->prepare('SELECT option_value FROM wp_options WHERE option_name = %s', $name));
    $then = $GLOBALS['stub']['after_read'][$name] ?? null;
    if ($then) {
        unset($GLOBALS['stub']['after_read'][$name]);
        $then();
    }
    return $row ? maybe_unserialize($row->option_value) : $default;
}
function update_option($name, $value, $autoload = null)
{
    global $wpdb;
    $wpdb->db->exec('INSERT OR REPLACE INTO wp_options (option_id, option_name, option_value) VALUES ((SELECT option_id FROM wp_options WHERE option_name = ' . "'" . SQLite3::escapeString($name) . "'), '" . SQLite3::escapeString($name) . "', '" . SQLite3::escapeString((string) maybe_serialize($value)) . "')");
    return true;
}
function add_option($name, $value, $deprecated = '', $autoload = null) { return get_option($name, null) === null ? update_option($name, $value) : false; }
function delete_option($name) { global $wpdb; return (bool) $wpdb->delete('wp_options', array('option_name' => $name)); }

function get_post($id) { global $wpdb; return $wpdb->get_row($wpdb->prepare('SELECT * FROM wp_posts WHERE ID = %d', $id)); }
function wp_get_post_parent_id($id) { return (int) (get_post($id)->post_parent ?? 0); }
function get_post_type($id) { $post = get_post($id); return $post ? $post->post_type : false; }
function get_post_status($id) { $post = get_post($id); return $post ? $post->post_status : false; }
function metadata_exists($type, $id, $key)
{
    global $wpdb;
    $found = (bool) $wpdb->get_var($wpdb->prepare('SELECT 1 FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key));
    neighbour();
    return $found;
}
/** Another plugin with a filter on what WordPress reads: "broken_neighbour" has it fail with a query each time, "thrower" throw for one image. */
function neighbour(int $id = 0): void
{
    if (!empty($GLOBALS['stub']['broken_neighbour'])) {
        $GLOBALS['wpdb']->last_error = 'a query of another plugin\'s, in one of WordPress\'s filters for this';
    }
    if ($id && ($GLOBALS['stub']['thrower'] ?? 0) === $id) {
        throw new RuntimeException('another plugin can\'t cope with this image');
    }
}
function get_post_meta($id, $key = '', $single = false)
{
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC', $id, $key));
    neighbour((int) $id);
    return $row ? maybe_unserialize($row->meta_value) : '';
}
/** Polylang repeats what WordPress's functions do to an image's file details on its records in the other languages: "in_step" has those of each image. */
function in_step($id, $key): array
{
    $with = strpos($key, '_wp_attached_file') === 0 || $key === '_wp_attachment_metadata' || $key === '_wp_attachment_backup_sizes' ? array_filter($GLOBALS['stub']['in_step'] ?? array(), static function (array $ids) use ($id): bool { return in_array((int) $id, $ids, true); }) : array();
    return $with ? array_merge(...$with) : array($id);
}
function update_post_meta($id, $key, $value)
{
    global $wpdb;
    $value = maybe_serialize(wp_unslash($value));
    $done = false;
    foreach (in_step($id, $key) as $each) {
        $done = metadata_exists('post', $each, $key) ? $wpdb->update('wp_postmeta', array('meta_value' => $value), array('post_id' => $each, 'meta_key' => $key)) : $wpdb->insert('wp_postmeta', array('post_id' => $each, 'meta_key' => $key, 'meta_value' => $value));
    }
    return (bool) $done;
}
function delete_post_meta($id, $key) { global $wpdb; $done = 0; foreach (in_step($id, $key) as $each) { $done += $wpdb->delete('wp_postmeta', array('post_id' => $each, 'meta_key' => $key)); } return (bool) $done; }
function get_term_meta($id, $key, $single = false) { return ''; }
function get_user_meta($id, $key, $single = false) { return ''; }
function get_attached_file($id)
{
    $relative = (string) get_post_meta($id, '_wp_attached_file', true);
    return $relative === '' || path_is_absolute($relative) ? $relative : $GLOBALS['stub']['basedir'] . '/' . $relative;
}
function wp_get_attachment_metadata($id) { $meta = get_post_meta($id, '_wp_attachment_metadata', true); return is_array($meta) ? $meta : array(); }
function wp_update_attachment_metadata($id, $meta) { return update_post_meta($id, '_wp_attachment_metadata', wp_slash($meta)); }
function wp_get_attachment_url($id)
{
    $relative = (string) get_post_meta($id, '_wp_attached_file', true);
    return $relative === '' ? false : 'https://example.test/wp-content/uploads/' . $relative;
}
function wp_trash_post($id)
{
    global $wpdb;
    if (!empty($GLOBALS['stub']['dies'])) {
        throw new RuntimeException('The request dies here');
    }
    if ($GLOBALS['stub']['trash_blocked'] || get_post_status($id) === 'trash') {
        return false;
    }
    if (!empty($GLOBALS['stub']['meanwhile'])) {
        $GLOBALS['stub']['meanwhile']($id); // what somebody else does while a clean-up is at work
    }
    update_post_meta($id, '_wp_trash_meta_status', get_post_status($id));
    update_post_meta($id, '_wp_trash_meta_time', time());
    $wpdb->update('wp_posts', array('post_status' => 'trash'), array('ID' => $id));
    Honeill_MDM::forget_trashed($id);
    return get_post($id);
}
function wp_untrash_post($id)
{
    global $wpdb;
    $post = get_post($id);
    if (!$post || $post->post_status !== 'trash' || Honeill_MDM::on_pre_untrash(null, $post) !== null) {
        return false;
    }
    $wpdb->update('wp_posts', array('post_status' => 'inherit'), array('ID' => $id));
    delete_post_meta($id, '_wp_trash_meta_status');
    delete_post_meta($id, '_wp_trash_meta_time');
    return get_post($id);
}
function get_the_title($id) { return (string) (get_post($id)->post_title ?? ''); }
function get_post_field($field, $id, $context = 'display') { $post = get_post($id); return $post ? (string) $post->$field : ''; }
function get_post_mime_type($id) { return get_post_type($id) === 'attachment' ? 'image/jpeg' : false; }
function get_the_date($format = '', $id = 0) { return '2024-05-01'; }
function wp_get_attachment_image_url($id, $size = 'thumbnail') { return wp_get_attachment_url($id); }
function wp_list_pluck($list, $field) { return array_map(static function ($item) use ($field) { return is_array($item) ? $item[$field] : $item->$field; }, $list); }
function wp_update_post($data) { global $wpdb; return $wpdb->update('wp_posts', array('post_status' => $data['post_status']), array('ID' => $data['ID'])); }
/** As WordPress does it: the hook fires, then the record goes, then the files that its details listed. */
function wp_delete_attachment($id, $force = false)
{
    global $wpdb;
    $file = get_attached_file($id);
    $meta = wp_get_attachment_metadata($id);
    $backups = (array) (get_post_meta($id, '_wp_attachment_backup_sizes', true) ?: array());
    Honeill_MDM::on_delete_attachment($id);
    $wpdb->delete('wp_postmeta', array('post_id' => $id));
    $gone = (bool) $wpdb->delete('wp_posts', array('ID' => $id));
    foreach (array_merge(array($file ? basename($file) : ''), array_column((array) ($meta['sizes'] ?? array()), 'file'), array_column($backups, 'file')) as $name) {
        if ($file && $name !== '' && is_file(dirname($file) . '/' . $name)) {
            wp_delete_file(dirname($file) . '/' . $name);
        }
    }
    return $gone;
}

final class Honeill_MDM_Telemetry
{
    public static function boot(...$a) {}
}
final class Honeill_MDM_Logger
{
    public const WARNING = 2;
    public const INFO = 3;
    public static function __callStatic($name, $args) { $GLOBALS['stub']['logged'][] = $args[0]; }
}

$main = dirname(__DIR__) . '/honeill-media-duplicate-manager.php';
define('HONEILL_MDM_VERSION', '0');
define('HONEILL_MDM_FILE', $main);
preg_match_all("#^require_once __DIR__ \\. '(/includes/[a-z-]+\\.php)';#m", (string) file_get_contents($main), $m);
foreach ($m[1] as $file) {
    if (!in_array($file, array('/includes/upgrade.php', '/includes/telemetry.php', '/includes/logger.php', '/includes/deprecated.php', '/includes/help.php', '/includes/cli.php'), true)) {
        require dirname(__DIR__) . $file;
    }
}

function call(string $method, ...$args)
{
    $m = new ReflectionMethod('Honeill_MDM', $method);
    $m->setAccessible(true);
    return $m->invokeArgs(null, $args);
}
function call_ref(string $method, array &$state, ...$args)
{
    $m = new ReflectionMethod('Honeill_MDM', $method);
    $m->setAccessible(true);
    $all = array(&$state);
    foreach ($args as $arg) {
        $all[] = $arg;
    }
    return $m->invokeArgs(null, $all);
}
function prop(string $name, $value): void
{
    $p = new ReflectionProperty('Honeill_MDM', $name);
    $p->setAccessible(true);
    $p->setValue(null, $value);
}
$failures = 0;
function check(string $name, $actual, $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "ok   {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL {$name}\n     expected " . var_export($expected, true) . "\n     actual   " . var_export($actual, true) . "\n";
}

/** dbDelta, near enough: the plugin's own column lists, as SQLite tables. */
function dbDelta($queries)
{
    global $wpdb;
    foreach ((array) $queries as $sql) {
        preg_match('/CREATE TABLE (\S+) \((.+)\)/s', $sql, $m);
        preg_match('/PRIMARY KEY\s+\(([a-z0-9_]+)\)/', $sql, $key);
        $primary = $key[1] ?? 'id';
        $columns = $primary === 'id' ? array('id INTEGER PRIMARY KEY AUTOINCREMENT') : array();
        foreach (explode("\n", trim($m[2])) as $line) {
            if (preg_match('/^\s*([a-z0-9_]+) ([a-z]+)/', $line, $c) && $c[1] !== 'id') {
                $columns[] = $c[1] . (strpos($c[2], 'int') !== false ? ' INTEGER' : ' TEXT') . ($c[1] === $primary ? ' PRIMARY KEY' : '') . (preg_match("/DEFAULT (NULL|0|'[^']*')/", $line, $d) ? ' DEFAULT ' . $d[1] : (strpos($line, 'NOT NULL') !== false ? ' NOT NULL' : ''));
            }
        }
        $wpdb->db->exec("CREATE TABLE IF NOT EXISTS {$m[1]} (" . implode(', ', $columns) . ')');
    }
}

/** An image attachment with real files: the main one and a "medium" size, plus anything in $extra_sizes. */
function make_attachment(string $relative, string $content, array $extra_sizes = array(), string $original = ''): int
{
    global $wpdb, $uploads;
    $wpdb->insert('wp_posts', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => basename($relative)));
    $id = (int) $wpdb->insert_id;
    $dir = dirname($uploads . '/' . $relative);
    $stem = pathinfo($relative, PATHINFO_FILENAME);
    file_put_contents($uploads . '/' . $relative, $content);
    $sizes = array('medium' => array('file' => $stem . '-300x200.jpg', 'width' => 300, 'height' => 200)) + $extra_sizes;
    foreach ($sizes as $size) {
        file_put_contents($dir . '/' . $size['file'], 'size of ' . $content);
    }
    $meta = array('width' => 1200, 'height' => 800, 'file' => $relative, 'sizes' => $sizes, 'image_meta' => array('caption' => "It's \"quoted\" \\ back"));
    if ($original !== '') {
        file_put_contents($dir . '/' . $original, 'the original of ' . $content . str_repeat('.', 500));
        $meta['original_image'] = $original;
    }
    update_post_meta($id, '_wp_attached_file', $relative);
    update_post_meta($id, '_wp_attachment_metadata', wp_slash($meta));
    update_post_meta($id, '_wp_attachment_image_alt', 'Alt of ' . $stem);
    return $id;
}
function add_page(string $content): int
{
    global $wpdb;
    $wpdb->insert('wp_posts', array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'A page', 'post_content' => $content));
    return (int) $wpdb->insert_id;
}
function files_in(string $dir): array
{
    $names = array_values(array_diff(scandir($dir), array('.', '..')));
    sort($names);
    return $names;
}
function part_rows(int $entry): array { global $wpdb; return $wpdb->get_results("SELECT * FROM wp_honeill_mdm_cleanup_parts WHERE cleanup_id = {$entry} ORDER BY id"); }
function entry_row(int $entry) { global $wpdb; return $wpdb->get_row("SELECT * FROM wp_honeill_mdm_cleanups WHERE id = {$entry}"); }
/** Set an image's row in the shared fingerprint table, as a scan would have left it (read now). */
function fp_set(int $id, array $values): void
{
    global $wpdb;
    if (!Honeill_MDM_Fingerprints::row($id)) {
        $file = (string) get_attached_file($id);
        $wpdb->insert('wp_honeill_media_fingerprints', array('attachment_id' => $id, 'file_size' => is_readable($file) ? filesize($file) : 0, 'stat' => Honeill_MDM_Fingerprints::stat($file)));
    }
    $wpdb->update('wp_honeill_media_fingerprints', $values, array('attachment_id' => $id));
}
/** Make an entry look as if it was written $seconds ago (and, with $expired, as if its time in quarantine is up). */
function age_entry(int $entry, int $seconds, bool $expired = false): void
{
    global $wpdb;
    $wpdb->update('wp_honeill_mdm_cleanups', array('created' => gmdate('Y-m-d H:i:s', time() - $seconds)) + ($expired ? array('expires' => gmdate('Y-m-d H:i:s', time() - 10)) : array()), array('id' => $entry));
}

// --- What the checks of merges share ---------------------------------------------------------------------
const UPLOADS = 'https://example.test/wp-content/uploads/';
update_option('honeill_mdm_version', HONEILL_MDM_VERSION); // the update has run

/** An image to keep and a copy of it, as a scan would have found them. */
function pair(string $name, int $copies = 1): array
{
    $ids = array();
    for ($i = 0; $i <= $copies; $i++) {
        $ids[$i] = make_attachment("2024/05/{$name}" . ($i ? "-copy{$i}" : '') . '.jpg', "the {$name} picture");
        delete_post_meta($ids[$i], '_wp_attachment_image_alt');
        fp_set($ids[$i], array('sha256' => hash('sha256', "the {$name} picture")));
    }
    return $ids;
}
function field(int $post, string $key, string $value): int { global $wpdb; $wpdb->insert('wp_postmeta', array('post_id' => $post, 'meta_key' => $key, 'meta_value' => $value)); return (int) $wpdb->insert_id; }
function setting(string $name, string $value): void { global $wpdb; $wpdb->delete('wp_options', array('option_name' => $name)); $wpdb->insert('wp_options', array('option_name' => $name, 'option_value' => $value)); }
function stored(string $name): string { global $wpdb; return (string) $wpdb->get_var("SELECT option_value FROM wp_options WHERE option_name = '{$name}'"); }
function raw_field(int $row): string { global $wpdb; return (string) $wpdb->get_var("SELECT meta_value FROM wp_postmeta WHERE meta_id = {$row}"); }
function merge(int $keep, array $copies, string $mode = 'exact'): array { return call('merge_group', $mode, $keep, $copies); }
function newest(): int { global $wpdb; return (int) $wpdb->get_var('SELECT MAX(id) FROM wp_honeill_mdm_cleanups'); }
/** Whether an attachment is in the library with its file. */
function stands(int $id): bool { return get_post_status($id) === 'inherit' && is_file((string) get_attached_file($id)); }
function page(int $id): string { return (string) get_post($id)->post_content; }
function imported(string $name): array
{
    $parent = make_attachment("2024/05/{$name}.jpg", $name);
    $child = make_attachment("2024/05/{$name}-150x150.jpg", "{$name}, small");
    delete_post_meta($child, '_wp_attachment_metadata');
    update_post_meta($child, '_honeill_mdm_variant_of', (string) $parent);
    return array($parent, $child);
}
