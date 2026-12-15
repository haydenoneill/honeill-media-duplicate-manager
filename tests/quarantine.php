<?php
/**
 * Checks for the quarantine, the clean-up log, undo and the disk clean-up. These need real files and a
 * real database, so the uploads folder is a temporary one and WordPress's tables are stood in for by
 * SQLite: the plugin's own SQL runs as written. Run: php tests/quarantine.php (tests/run.php runs it too).
 */

if (!class_exists('SQLite3')) {
    echo "FAIL the quarantine checks need PHP's sqlite3 extension\n";
    exit(1);
}

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('EMPTY_TRASH_DAYS', 30);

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
    public $insert_id = 0;
    public $fail_inserts_into = '';
    /** @var SQLite3 */
    public $db;

    public function __construct()
    {
        $this->db = new SQLite3(':memory:');
        $this->db->exec('PRAGMA case_sensitive_like = ON');
        $this->db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY AUTOINCREMENT, post_type TEXT DEFAULT 'post', post_status TEXT DEFAULT 'publish', post_title TEXT DEFAULT '', post_content TEXT DEFAULT '', post_excerpt TEXT DEFAULT '')");
        $this->db->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->db->exec('CREATE TABLE wp_termmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, term_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->db->exec('CREATE TABLE wp_usermeta (umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->db->exec('CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT DEFAULT \'yes\')');
    }

    public function get_charset_collate() { return ''; }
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
        $sql = (string) preg_replace('/CAST\(([a-z_]+) AS BINARY\)/', '$1', $sql);
        $sql = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
        // MySQL's LIKE treats a backslash as its escape character without being told.
        return (string) preg_replace("/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql);
    }

    public function get_results($sql)
    {
        if (preg_match("/^SHOW TABLES LIKE '(.+)'$/", $sql, $m)) {
            $name = stripslashes($m[1]);
            $found = $this->db->querySingle("SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $this->quote($name));
            return $found ? array((object) array('name' => $found)) : array();
        }
        $result = $this->db->query($this->translate($sql));
        $rows = array();
        while ($result && $row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = (object) array_map(static function ($v) { return $v === null ? null : (string) $v; }, $row);
        }
        return $rows;
    }

    public function get_row($sql) { return $this->get_results($sql)[0] ?? null; }
    public function get_var($sql) { $row = $this->get_row($sql); return $row ? array_values((array) $row)[0] : null; }
    public function get_col($sql) { return array_map(static function ($row) { return array_values((array) $row)[0]; }, $this->get_results($sql)); }
    public function query($sql) { $this->db->exec($this->translate($sql)); return $this->db->changes(); }

    public function insert($table, $data)
    {
        if ($this->fail_inserts_into === $table) {
            return false;
        }
        $this->db->exec("INSERT INTO {$table} (" . implode(', ', array_keys($data)) . ') VALUES (' . implode(', ', array_map(array($this, 'quote'), $data)) . ')');
        $this->insert_id = $this->db->lastInsertRowID();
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
        $set = array();
        foreach ($data as $column => $value) {
            $set[] = $column . ' = ' . $this->quote($value);
        }
        $this->db->exec("UPDATE {$table} SET " . implode(', ', $set) . ' WHERE ' . $this->where($where));
        return $this->db->changes();
    }

    public function delete($table, $where)
    {
        $this->db->exec("DELETE FROM {$table} WHERE " . $this->where($where));
        return $this->db->changes();
    }
}
$GLOBALS['wpdb'] = $wpdb = new Test_WPDB();
$GLOBALS['stub'] = array('basedir' => $uploads, 'logged' => array(), 'actions' => array(), 'trash_blocked' => false);

// --- WordPress, as far as these parts of the plugin use it ---------------------------------------------
function add_action(...$a) {}
function add_filter(...$a) {}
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
function wp_delete_file($file) { if (!empty($file)) { @unlink($file); } }
function wp_generate_password($length = 12, $special = true, $extra = false) { return substr(str_repeat(md5(uniqid((string) mt_rand(), true)), 2), 0, $length); }
function wp_rand() { return mt_rand(); }
function size_format($bytes, $decimals = 0) { return $bytes > 0 ? round($bytes / 1024, $decimals) . ' KB' : false; }
function number_format_i18n($n) { return (string) $n; }
function wp_check_invalid_utf8($s, $strip = false) { return (string) $s; }
function wp_check_filetype($file) { $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION)); return array('ext' => $ext, 'type' => in_array($ext, array('jpg', 'png', 'webp', 'gif', 'pdf'), true) ? 'x/' . $ext : false); }
function wp_get_registered_image_subsizes() { return array('thumbnail' => array(), 'medium' => array(), 'large' => array()); }
function validate_file($file) { return strpos($file, '..') !== false || strpos($file, '/') === 0 ? 1 : 0; }
function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function is_serialized($data) { return is_string($data) && (bool) preg_match('/^([adObis]):/', trim($data)) && (trim($data) === 'b:0;' || @unserialize(trim($data)) !== false); }
function maybe_serialize($data) { return is_array($data) || is_object($data) ? serialize($data) : $data; }
function maybe_unserialize($data) { return is_serialized($data) ? @unserialize(trim($data)) : $data; }
function wp_json_encode($data, $options = 0, $depth = 512) { return json_encode($data, $options, $depth); }
function get_current_user_id() { return 7; }
function do_action($hook, ...$args) { $GLOBALS['stub']['actions'][] = $hook; }
function update_meta_cache(...$a) { return true; }
function wp_cache_delete(...$a) { return true; }
function clean_post_cache(...$a) {}
function clean_user_cache(...$a) {}
function delete_transient($k) { return true; }
function wp_next_scheduled($hook) { return false; }
function wp_clear_scheduled_hook($hook) { return 0; }
function wp_doing_cron() { return false; }
function user_can($user, $capability) { return (int) $user === 7; }
function wp_set_current_user($user) { $GLOBALS['stub']['acting_as'] = (int) $user; }
function home_url() { return 'https://example.test'; }
function esc_sql($text) { return SQLite3::escapeString((string) $text); }
if (!defined('MB_IN_BYTES')) {
    define('MB_IN_BYTES', 1048576);
}
function wp_schedule_single_event($time, $hook) { $GLOBALS['stub']['scheduled'][] = $hook; }
function _prime_post_caches(...$a) {}

function get_option($name, $default = false)
{
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT option_value FROM wp_options WHERE option_name = %s', $name));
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
function get_post_type($id) { $post = get_post($id); return $post ? $post->post_type : false; }
function get_post_status($id) { $post = get_post($id); return $post ? $post->post_status : false; }
function metadata_exists($type, $id, $key) { global $wpdb; return (bool) $wpdb->get_var($wpdb->prepare('SELECT 1 FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key)); }
function get_post_meta($id, $key = '', $single = false)
{
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC', $id, $key));
    return $row ? maybe_unserialize($row->meta_value) : '';
}
function update_post_meta($id, $key, $value)
{
    global $wpdb;
    $value = maybe_serialize(wp_unslash($value));
    if (metadata_exists('post', $id, $key)) {
        return (bool) $wpdb->update('wp_postmeta', array('meta_value' => $value), array('post_id' => $id, 'meta_key' => $key));
    }
    return (bool) $wpdb->insert('wp_postmeta', array('post_id' => $id, 'meta_key' => $key, 'meta_value' => $value));
}
function delete_post_meta($id, $key) { global $wpdb; return (bool) $wpdb->delete('wp_postmeta', array('post_id' => $id, 'meta_key' => $key)); }
function get_term_meta($id, $key, $single = false) { return ''; }
function get_user_meta($id, $key, $single = false) { return ''; }
function get_attached_file($id)
{
    $relative = (string) get_post_meta($id, '_wp_attached_file', true);
    return $relative === '' ? false : $GLOBALS['stub']['basedir'] . '/' . $relative;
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
    if ($GLOBALS['stub']['trash_blocked'] || get_post_status($id) === 'trash') {
        return false;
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
function wp_update_post($data) { global $wpdb; return $wpdb->update('wp_posts', array('post_status' => $data['post_status']), array('ID' => $data['ID'])); }
/** As WordPress does it: the hook fires, then the files its details list are deleted, then the record. */
function wp_delete_attachment($id, $force = false)
{
    global $wpdb;
    $file = get_attached_file($id);
    $meta = wp_get_attachment_metadata($id);
    Honeill_MDM::on_delete_attachment($id);
    foreach (array_merge(array($file ? basename($file) : ''), array_column((array) ($meta['sizes'] ?? array()), 'file')) as $name) {
        if ($file && $name !== '' && is_file(dirname($file) . '/' . $name)) {
            unlink(dirname($file) . '/' . $name);
        }
    }
    $wpdb->delete('wp_postmeta', array('post_id' => $id));
    return (bool) $wpdb->delete('wp_posts', array('ID' => $id));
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
        $columns = array();
        foreach (explode("\n", trim($m[2])) as $line) {
            if (preg_match('/^\s*([a-z_]+) ([a-z]+)/', $line, $c) && $c[1] !== 'id') {
                $columns[] = $c[1] . (strpos($c[2], 'int') !== false ? ' INTEGER' : ' TEXT') . (preg_match("/DEFAULT (NULL|0|'')/", $line, $d) ? ' DEFAULT ' . $d[1] : (strpos($line, 'NOT NULL') !== false ? ' NOT NULL' : ''));
            }
        }
        $wpdb->db->exec("CREATE TABLE {$m[1]} (id INTEGER PRIMARY KEY AUTOINCREMENT, " . implode(', ', $columns) . ')');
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
/** Make an entry look as if it was written $seconds ago (and, with $expired, as if its time in quarantine is up). */
function age_entry(int $entry, int $seconds, bool $expired = false): void
{
    global $wpdb;
    $wpdb->update('wp_honeill_mdm_cleanups', array('created' => gmdate('Y-m-d H:i:s', time() - $seconds)) + ($expired ? array('expires' => gmdate('Y-m-d H:i:s', time() - 10)) : array()), array('id' => $entry));
}

// --- The log's tables ------------------------------------------------------------------------------------
check('nothing can be logged before the tables exist', call('open_entry', 'merge', 1, 'a.jpg'), 0);
call('install_log');
check('the tables are created and the version recorded', array(call('log_ready'), (bool) $wpdb->get_var("SELECT name FROM sqlite_master WHERE name = 'wp_honeill_mdm_cleanup_parts'")), array(true, true));

// --- What a rewrite replaced with what ---------------------------------------------------------------------
prop('copy', 12);
check('a changed address and class are reported, the old beside the new', call('changed_pieces', '<img class="wp-image-12" src="https://x.test/u/2024/05/photo-1.jpg">', '<img class="wp-image-10" src="https://x.test/u/2024/05/photo.jpg">', 12), array(array('wp-image-12', 'wp-image-10'), array('https://x.test/u/2024/05/photo-1.jpg', 'https://x.test/u/2024/05/photo.jpg')));
check('an ID in a block comment or a list', array(call('changed_pieces', '<!-- wp:image {"id":12,"sizeSlug":"large"} -->', '<!-- wp:image {"id":10,"sizeSlug":"large"} -->', 12), call('changed_pieces', 'ids="3,12,14"', 'ids="3,10,14"', 12)), array(array(array('12', '10')), array(array('12', '10'))));
check('a string length that moved inside serialised data is not reported', call('changed_pieces', 'a:1:{s:3:"url";s:29:"https://x.test/u/photo-1.jpg";}', 'a:1:{s:3:"url";s:27:"https://x.test/u/photo.jpg";}', 12), array(array('https://x.test/u/photo-1.jpg', 'https://x.test/u/photo.jpg')));
check('a value that changed shape shows the stretch that differs', call('changed_pieces', 'ids="10,12"', 'ids="10"', 12), array(array('10,12', '10')));
check('the summary is one line for each piece, slashes unescaped', call('summarise', '{"url":"https:\/\/x.test\/a-1.jpg","id":12}', '{"url":"https:\/\/x.test\/a.jpg","id":10}'), "https://x.test/a-1.jpg → https://x.test/a.jpg\n12 → 10");
prop('copy', 0);

// --- Packing what undo needs ---------------------------------------------------------------------------------
$binary = array('old' => "caf\xC3\xA9 \xFF\xFE\x00 " . str_repeat('lorem ipsum ', 400), 'meta' => array('sizes' => array('a' => array('file' => "it's.jpg"))));
$packed = call('pack_data', $binary);
check('packed data is plain ASCII, smaller than it was, and comes back exactly', array((bool) preg_match('/^[\x20-\x7E]+$/', $packed), strlen($packed) < strlen(serialize($binary)), call('part_data', (object) array('data' => $packed))), array(true, true, $binary));
check('damaged or empty data reads as nothing', array(call('part_data', (object) array('data' => 'zNOT-BASE64!')), call('part_data', (object) array('data' => null))), array(array(), array()));

// --- Quarantine: an attachment out, and back exactly as it was ---------------------------------------------
$keep = make_attachment('2024/05/photo.jpg', 'KEEP');
$copy = make_attachment('2024/05/photo-1.jpg', 'COPY');
$meta_before = get_post_meta($copy, '_wp_attachment_metadata', true);
$entry = call('open_entry', 'merge', $keep, 'photo.jpg');
$files = call('removable_files', $copy);
check('an attachment\'s own files are its main file and its sizes', array_map('basename', $files), array('photo-1.jpg', 'photo-1-300x200.jpg'));
$bytes = call('quarantine_attachment', $entry, $copy, $files);
$dir = call('quarantine_dir', false);
$part = part_rows($entry)[0];
$data = call('part_data', $part);
check('quarantine moves the files and reports their size', array($bytes, file_exists($uploads . '/2024/05/photo-1.jpg'), file_exists($uploads . '/2024/05/photo-1-300x200.jpg'), files_in($dir . '/' . $data['token'])), array(4 + 12, false, false, array('photo-1-300x200.jpg', 'photo-1.jpg')));
check('the folder has a name that can\'t be guessed and files that keep browsers out', array((bool) preg_match('/^honeill-mdm-quarantine-[a-z0-9]{24}$/', basename($dir)), is_file($dir . '/.htaccess'), is_file($dir . '/index.html'), (bool) preg_match('/^[a-z0-9]{20}$/', $data['token'])), array(true, true, true, true));
check('the record is in the bin with its file details off, and off WordPress\'s own emptying of the bin', array(get_post_status($copy), metadata_exists('post', $copy, '_wp_attached_file'), metadata_exists('post', $copy, '_wp_attachment_metadata'), metadata_exists('post', $copy, '_wp_trash_meta_time'), get_post_meta($copy, '_wp_trash_meta_status', true)), array('trash', false, false, false, 'inherit'));
check('the kept image is untouched', array(file_exists($uploads . '/2024/05/photo.jpg'), file_exists($uploads . '/2024/05/photo-300x200.jpg'), get_post_status($keep)), array(true, true, 'inherit'));
check('the log has the part, held, with the files in words', array($part->kind, $part->state, (int) $part->object_id, $part->place, (int) $part->bytes, $part->summary), array('attachment', 'held', $copy, '2024/05/photo-1.jpg', 16, "photo-1.jpg (0 KB)\nphoto-1-300x200.jpg (0 KB)"));

check('it can be put back', call('restore_problem', $part), '');
check('putting it back', call('restore_item', $part), '');
check('the files are home, the folder made for them is gone', array(file_get_contents($uploads . '/2024/05/photo-1.jpg'), file_exists($uploads . '/2024/05/photo-1-300x200.jpg'), is_dir($dir . '/' . $data['token'])), array('COPY', true, false));
check('the record is back in the library with its details exactly as they were', array(get_post_status($copy), get_post_meta($copy, '_wp_attached_file', true), get_post_meta($copy, '_wp_attachment_metadata', true) === $meta_before, get_post_meta($copy, '_wp_attachment_image_alt', true)), array('inherit', '2024/05/photo-1.jpg', true, 'Alt of photo-1'));
check('the part says so and holds nothing more', array(part_rows($entry)[0]->state, part_rows($entry)[0]->data), array('restored', null));

// --- A name taken while the copy was away -------------------------------------------------------------------
$entry = call('open_entry', 'unused', 0, 'photo-1.jpg');
call('quarantine_attachment', $entry, $copy, call('removable_files', $copy));
file_put_contents($uploads . '/2024/05/photo-1.jpg', 'A NEW UPLOAD');
$part = part_rows($entry)[0];
check('it can\'t go back over a new file of the same name, and nothing moves', array(call('restore_problem', $part), call('restore_item', $part), file_get_contents($uploads . '/2024/05/photo-1.jpg'), get_post_status($copy)), array('taken', 'taken', 'A NEW UPLOAD', 'trash'));
check('undo says why and changes nothing', array(call('undo_entry', $entry)['done'], entry_row($entry)->state), array(false, 'active'));
age_entry($entry, 120);
$result = call('purge_entries', (string) $entry, microtime(true) + 5);
check('deleting it for good removes the quarantined files and the record, and leaves the new file alone', array($result['closed'], $result['freed'], get_post($copy), file_get_contents($uploads . '/2024/05/photo-1.jpg'), files_in($dir), entry_row($entry)->state, part_rows($entry)[0]->state), array(1, 16, null, 'A NEW UPLOAD', array('.htaccess', 'index.html'), 'final', 'deleted'));
check('the space is counted as freed only now', (int) get_option('honeill_mdm_space_freed', 0), 16);
unlink($uploads . '/2024/05/photo-1.jpg');

// --- Failures leave everything where it was -------------------------------------------------------------------
$copy = make_attachment('2024/05/photo-2.jpg', 'COPY2');
$entry = call('open_entry', 'merge', $keep, 'photo.jpg');
$GLOBALS['stub']['trash_blocked'] = true;
check('if the record can\'t go to the bin, the files come back and the details stay on', array(call('quarantine_attachment', $entry, $copy, call('removable_files', $copy)), file_exists($uploads . '/2024/05/photo-2.jpg'), get_post_meta($copy, '_wp_attached_file', true), get_post_status($copy), part_rows($entry)), array(-1, true, '2024/05/photo-2.jpg', 'inherit', array()));
$GLOBALS['stub']['trash_blocked'] = false;
$wpdb->fail_inserts_into = 'wp_honeill_mdm_cleanup_parts';
check('if the log can\'t be written, nothing moves', array(call('quarantine_attachment', $entry, $copy, call('removable_files', $copy)), file_exists($uploads . '/2024/05/photo-2.jpg'), get_post_status($copy)), array(-1, true, 'inherit'));
$wpdb->fail_inserts_into = '';
symlink($uploads . '/2024/05/photo.jpg', $uploads . '/2024/05/link.jpg');
check('a link is too unusual to move: the copy is left alone', call('quarantine_attachment', $entry, $copy, array($uploads . '/2024/05/link.jpg')), -1);
unlink($uploads . '/2024/05/link.jpg');
check('a file outside the uploads folder is never moved', array(call('quarantine_attachment', $entry, $copy, array(__FILE__)), is_file(__FILE__)), array(-1, true));
check('a path in the log that climbs out of the uploads folder is refused', call('restore_problem', (object) array('kind' => 'file', 'object_id' => 0, 'data' => call('pack_data', array('dir' => basename($dir), 'token' => str_repeat('a', 20), 'files' => array(array('from' => '../../etc/passwd', 'name' => 'passwd', 'bytes' => 1)))))), 'unreadable');
call('discard_if_empty', $entry);
check('an entry that recorded nothing is dropped', entry_row($entry), null);

// --- Two records, one file: only the record goes ---------------------------------------------------------------
$wpdb->insert('wp_posts', array('post_type' => 'attachment', 'post_status' => 'inherit'));
$twin = (int) $wpdb->insert_id;
update_post_meta($twin, '_wp_attached_file', '2024/05/photo-2.jpg');
update_post_meta($twin, '_wp_attachment_metadata', wp_slash(get_post_meta($copy, '_wp_attachment_metadata', true)));
check('a record that shares its file with another has no files of its own to move', call('removable_files', $twin), array());
$entry = call('open_entry', 'unused', 0, 'photo-2.jpg');
check('so only the record is quarantined, and the file stays for the other', array(call('quarantine_attachment', $entry, $twin, array()), get_post_status($twin), file_exists($uploads . '/2024/05/photo-2.jpg'), part_rows($entry)[0]->summary), array(0, 'trash', true, ''));

// --- The media bin's own buttons -------------------------------------------------------------------------------
$entry = call('open_entry', 'unused', 0, 'photo-2.jpg');
call('quarantine_attachment', $entry, $copy, call('removable_files', $copy));
check('"Restore" in WordPress\'s bin gives a quarantined copy its files and details back first', array((bool) wp_untrash_post($copy), get_post_status($copy), file_exists($uploads . '/2024/05/photo-2.jpg'), get_post_meta($copy, '_wp_attached_file', true), part_rows($entry)[0]->state), array(true, 'inherit', true, '2024/05/photo-2.jpg', 'restored'));
$entry = call('open_entry', 'unused', 0, 'photo-2.jpg');
call('quarantine_attachment', $entry, $copy, call('removable_files', $copy));
file_put_contents($uploads . '/2024/05/photo-2.jpg', 'TAKEN');
check('and is refused when they can\'t go back', array(wp_untrash_post($copy), get_post_status($copy)), array(false, 'trash'));
unlink($uploads . '/2024/05/photo-2.jpg');
$token = call('part_data', part_rows($entry)[0])['token'];
wp_delete_attachment($copy, true);
check('"Delete permanently" there takes the quarantined files with it', array(is_dir($dir . '/' . $token), part_rows($entry)[0]->state, get_post($copy)), array(false, 'deleted', null));
check('after that the clean-up can\'t be undone', call('undo_entry', $entry)['done'], false);

// --- Undo: references back, unless edited since ------------------------------------------------------------------
$copy = make_attachment('2024/05/logo-1.jpg', 'LOGO');
$url_copy = 'https://example.test/wp-content/uploads/2024/05/logo-1.jpg';
$page_a = add_page('<img class="wp-image-' . $copy . '" src="' . $url_copy . '"> and <img src="https://example.test/wp-content/uploads/2024/05/logo-1-300x200.jpg">');
$page_b = add_page('<!-- wp:image {"id":' . $copy . '} --><img src="' . $url_copy . '" class="wp-image-' . $copy . '"/><!-- /wp:image -->');
$wpdb->insert('wp_postmeta', array('post_id' => $page_a, 'meta_key' => '_thumbnail_id', 'meta_value' => (string) $copy));
$thumb_row = (int) $wpdb->insert_id;
$wpdb->insert('wp_options', array('option_name' => 'theme_settings', 'option_value' => serialize(array('header_logo' => $url_copy))));
$before_a = get_post($page_a)->post_content;
$before_b = get_post($page_b)->post_content;

$entry = call('open_entry', 'merge', $keep, 'photo.jpg');
prop('entry', $entry);
prop('copy', $copy);
call('carry_details', $copy, $keep);
$refs = call('replace_attachment_references', $copy, $keep);
prop('entry', 0);
prop('copy', 0);
check('a merge rewrites the pages, the featured image and the setting, each written to the log first', array($refs, strpos(get_post($page_a)->post_content, 'logo-1') === false, get_post_meta($page_a, '_thumbnail_id', true), get_option('theme_settings')['header_logo']), array(4, true, (string) $keep, 'https://example.test/wp-content/uploads/2024/05/photo.jpg'));
check('nothing is rewritten when there is no entry to write it to', array(call('replace_attachment_references', $keep, $copy), get_post_meta($page_a, '_thumbnail_id', true)), array(0, (string) $keep));
$changes = array_values(array_filter(part_rows($entry), static function ($p) { return $p->kind === 'change'; }));
check('each change says where and what', array(array_column($changes, 'place'), $changes[0]->summary), array(array('posts', 'posts', 'postmeta:_thumbnail_id', 'options:theme_settings'), "wp-image-{$copy} → wp-image-{$keep}\n{$url_copy} → https://example.test/wp-content/uploads/2024/05/photo.jpg\nhttps://example.test/wp-content/uploads/2024/05/logo-1-300x200.jpg → https://example.test/wp-content/uploads/2024/05/photo-300x200.jpg"));
call('quarantine_attachment', $entry, $copy, call('removable_files', $copy));
$wpdb->update('wp_posts', array('post_content' => get_post($page_b)->post_content . ' edited by hand'), array('ID' => $page_b));
$result = call('undo_entry', $entry);
check('undo brings the copy back, then puts back each place that hasn\'t been edited since', array($result['done'], $result['type'], get_post_status($copy), file_exists($uploads . '/2024/05/logo-1.jpg'), get_post($page_a)->post_content === $before_a, get_post_meta($page_a, '_thumbnail_id', true), get_option('theme_settings')['header_logo'], substr(get_post($page_b)->post_content, -14)), array(true, 'warning', 'inherit', true, true, (string) $copy, $url_copy, 'edited by hand'));
check('the log says which was which, and can\'t be undone twice', array(array_column(array_values(array_filter(part_rows($entry), static function ($p) { return $p->kind === 'change'; })), 'state'), entry_row($entry)->state, call('undo_entry', $entry)['done']), array(array('undone', 'edited', 'undone', 'undone'), 'undone', false));

// --- Expiry, and a whole run ----------------------------------------------------------------------------------------
prop('run', 'run1');
$run_entries = array();
foreach (array('a', 'b', 'c') as $letter) {
    $id = make_attachment("2024/05/run-{$letter}.jpg", "RUN{$letter}");
    $e = call('open_entry', 'unused', 0, "run-{$letter}.jpg");
    call('quarantine_attachment', $e, $id, call('removable_files', $id));
    $run_entries[$letter] = array($e, $id);
}
prop('run', '');
check('a clean-up made in the last minute is never closed', call('purge_entries', 'all', microtime(true) + 5)['closed'], 0);
age_entry($run_entries['a'][0], 40 * DAY_IN_SECONDS, true);
age_entry($run_entries['b'][0], 300);
age_entry($run_entries['c'][0], 300);
Honeill_MDM::purge_expired();
check('the daily job deletes only what is past its date', array(get_post($run_entries['a'][1]), entry_row($run_entries['a'][0])->state, get_post_status($run_entries['b'][1]), entry_row($run_entries['b'][0])->state), array(null, 'final', 'trash', 'active'));
$step = call('undo_run_step', 'run1', microtime(true) + 5);
check('undoing a run undoes what can still be undone, newest first', array($step['undone'], $step['left'], get_post_status($run_entries['b'][1]), get_post_status($run_entries['c'][1]), file_exists($uploads . '/2024/05/run-c.jpg')), array(2, 0, 'inherit', 'inherit', true));
$before = call('quarantine_totals');
$id = make_attachment('2024/05/held.jpg', 'HELD');
$e = call('open_entry', 'unused', 0, 'held.jpg');
call('bump_entry', $e, 1, 2, 0, call('quarantine_attachment', $e, $id, call('removable_files', $id)));
$totals = call('quarantine_totals');
check('what is in quarantine is counted from the entries still holding something', array($totals['entries'] - $before['entries'], $totals['files'] - $before['files'], $totals['bytes'] - $before['bytes'], $totals['next'] > time()), array(1, 2, 16, true));

// --- Merges kept for undo by earlier versions ----------------------------------------------------------------------
$binned = make_attachment('2024/05/old-1.jpg', 'OLD');
wp_trash_post($binned);
$page_c = add_page('uses ' . $keep);
update_option('honeill_mdm_undo', array(array('time' => time() - 3600, 'user' => 9, 'keep' => $keep, 'merged' => array($binned), 'from' => array($binned), 'mode' => 'exact', 'entries' => array(
    array('post', $page_c, 'uses ' . $binned, md5('uses ' . $keep)),
    array('meta', 'wp_postmeta', 'meta_id', 'meta_value', $thumb_row, $page_a, '_thumbnail_id', 'was-before', md5((string) $copy)),
    array('alt', $keep),
    array('trash', $binned),
))));
call('migrate_undo_records');
$migrated = (int) $wpdb->get_var('SELECT MAX(id) FROM wp_honeill_mdm_cleanups');
check('an earlier version\'s undo record becomes a log entry, and the option goes', array(get_option('honeill_mdm_undo', null), entry_row($migrated)->type, (int) entry_row($migrated)->user_id, (int) entry_row($migrated)->refs, array_column(part_rows($migrated), 'state')), array(null, 'merge', 9, 2, array('binned', 'done', 'done', 'done')));
age_entry($migrated, 300, true);
Honeill_MDM::purge_expired();
check('its copy is in WordPress\'s own bin and is left to WordPress', array(get_post_status($binned), file_exists($uploads . '/2024/05/old-1.jpg'), entry_row($migrated)->state), array('trash', true, 'final'));

// --- Disk clean-up -------------------------------------------------------------------------------------------------
update_option('honeill_mdm_delete_mode', 'delete');
$hero = make_attachment('2024/05/hero.jpg', 'HERO', array('old-theme' => array('file' => 'hero-800x600.jpg', 'width' => 800, 'height' => 600), 'large' => array('file' => 'hero-1024x683.jpg', 'width' => 1024, 'height' => 683)), 'hero-original.jpg');
file_put_contents($uploads . '/2024/05/hero-640x480.jpg', 'a size nothing lists');
file_put_contents($uploads . '/2024/05/stray.jpg', 'no attachment');
file_put_contents($uploads . '/2024/05/stray-linked.jpg', 'no attachment, linked');
$page_d = add_page('<img src="https://example.test/wp-content/uploads/2024/05/hero-640x480.jpg"> <a href="https:\/\/example.test\/wp-content\/uploads\/2024\/05\/stray-linked.jpg">x</a> <img src="/wp-content/uploads/2024/05/hero-800x600.jpg">');
check('files of this image that a clean-up of sizes or originals would remove', array(call('disk_clean_extras', $hero, 'sizes', wp_get_registered_image_subsizes()), call('disk_clean_extras', $hero, 'originals', wp_get_registered_image_subsizes())), array(array('hero-800x600.jpg'), array('hero-original.jpg')));
$pass = array('names' => array('hero-640x480.jpg' => true, 'stray.jpg' => true, 'stray-linked.jpg' => true), 'hits' => array(), 'table' => 0, 'cursor' => 0);
check('one read of the content finds which file names appear at all', array(call_ref('file_pass', $pass, microtime(true) + 5), array_keys($pass['hits'])), array(true, array('hero-640x480.jpg', 'stray-linked.jpg')));
check('a path is looked for however the link is written', array(call('path_mentioned', '2024/05/stray-linked.jpg'), call('path_mentioned', '2024/05/stray.jpg'), call('path_mentioned', '2024/05/hero-640x480.jpg')), array(true, false, true));
check('links to a leftover size go to the nearest size the image keeps, at least as big', array(call('disk_clean_target', $hero, 'hero-640x480.jpg', array()), call('disk_clean_target', $hero, 'hero-800x600.jpg', array('hero-800x600.jpg' => true)), call('disk_clean_target', 0, 'stray.jpg', array())), array('hero-800x600.jpg', 'hero-1024x683.jpg', ''));

update_option('honeill_mdm_folders', array('stack' => array(), 'top' => array(), 'finished' => time(), 'media' => array(), 'dirs' => array('2024/05' => array('copy' => array(1, 20), 'sidecar' => array(0, 0), 'orphan' => array(2, 34)))));
function run_clean(string $kind): array
{
    for ($i = 0; $i < 20; $i++) {
        $result = call('disk_clean_run', $kind, microtime(true) + 5);
        if (!$result || $result['left'] === 0) {
            return (array) $result;
        }
    }
    return array('left' => -1);
}
$result = run_clean('orphan');
$job = get_option('honeill_mdm_disk_clean');
check('a file nothing has on record goes to quarantine, unless something links to it', array($job['moved'], $job['linked'], $job['failed'], file_exists($uploads . '/2024/05/stray.jpg'), file_exists($uploads . '/2024/05/stray-linked.jpg'), $result['left']), array(1, 1, 0, false, true, 0));
$result = run_clean('copy');
$job = get_option('honeill_mdm_disk_clean');
check('a resized copy not on record goes too, and the page that used it now uses a size that is staying', array($job['moved'], $job['linked'], file_exists($uploads . '/2024/05/hero-640x480.jpg'), strpos(get_post($page_d)->post_content, 'uploads/2024/05/hero-800x600.jpg">') !== false, strpos(get_post($page_d)->post_content, 'hero-640x480') === false), array(1, 0, false, true, true));
$copy_entry = (int) $wpdb->get_var("SELECT MAX(id) FROM wp_honeill_mdm_cleanups WHERE type = 'disk'");
check('it is logged as a file of its image, with the change, in a run of its own', array((int) entry_row($copy_entry)->keep_id, (int) entry_row($copy_entry)->files, (int) entry_row($copy_entry)->refs, entry_row($copy_entry)->run !== '', array_column(part_rows($copy_entry), 'kind')), array($hero, 1, 1, true, array('change', 'file')));
$result = run_clean('sizes');
$job = get_option('honeill_mdm_disk_clean');
$meta = wp_get_attachment_metadata($hero);
check('a size no longer registered leaves the disk and the image\'s details, and its link moves to the next size up', array($job['moved'], file_exists($uploads . '/2024/05/hero-800x600.jpg'), isset($meta['sizes']['old-theme']), isset($meta['sizes']['large'], $meta['sizes']['medium']), substr_count(get_post($page_d)->post_content, 'hero-1024x683.jpg')), array(1, false, false, true, 2));
$result = run_clean('originals');
$meta = wp_get_attachment_metadata($hero);
check('an original kept beside a scaled copy goes the same way', array(get_option('honeill_mdm_disk_clean')['moved'], file_exists($uploads . '/2024/05/hero-original.jpg'), isset($meta['original_image']), file_exists($uploads . '/2024/05/hero.jpg')), array(1, false, false, true));
check('the registered sizes and the main file never move', array(file_exists($uploads . '/2024/05/hero-300x200.jpg'), file_exists($uploads . '/2024/05/hero-1024x683.jpg')), array(true, true));

$sizes_entry = (int) $wpdb->get_var("SELECT id FROM wp_honeill_mdm_cleanups WHERE type = 'disk' AND keep_id = {$hero} ORDER BY id DESC LIMIT 1 OFFSET 1");
check('undoing the sizes clean-up puts the file, the image\'s details and the link back', array(($sizes_undo = call('undo_entry', $sizes_entry))['done'], file_exists($uploads . '/2024/05/hero-800x600.jpg'), isset(wp_get_attachment_metadata($hero)['sizes']['old-theme']), strpos(get_post($page_d)->post_content, '/wp-content/uploads/2024/05/hero-800x600.jpg">') !== false), array(true, true, true, true));
check('and the message speaks of a file, not of an attachment or of scans', array(strpos($sizes_undo['text'], 'back where') !== false, strpos($sizes_undo['text'], 'attachment') === false, strpos($sizes_undo['text'], 'scans') === false), array(true, true, true));
check('with Safe mode on, nothing can be cleaned up', array(update_option('honeill_mdm_delete_mode', 'repoint'), call('disk_clean_run', 'orphan', microtime(true) + 5)), array(true, null));

// --- The CSV ----------------------------------------------------------------------------------------------------------
check('a cell a spreadsheet would run as a formula is made harmless, and line breaks are flattened', array(call('csv_cell', '=HYPERLINK("x")'), call('csv_cell', '+1'), call('csv_cell', "a\nb"), call('csv_cell', 'photo.jpg'), call('csv_cell', 12)), array('\'=HYPERLINK("x")', "'+1", 'a | b', 'photo.jpg', '12'));

// --- 0.17.0: what the scans leave out ---------------------------------------------------------------------------
$wpdb->query("ALTER TABLE wp_posts ADD COLUMN post_mime_type TEXT DEFAULT ''");
update_option('honeill_mdm_delete_mode', 'delete');
$in = make_attachment('2024/05/in.jpg', 'in');
$out = make_attachment('2024/05/out.gif', 'out');
$wpdb->update('wp_posts', array('post_mime_type' => 'image/jpeg'), array('ID' => $in));
$wpdb->update('wp_posts', array('post_mime_type' => 'image/gif'), array('ID' => $out));
update_post_meta($out, '_honeill_mdm_sha256', 'abc');
$unscanned = static function (): array { return call('get_unscanned_image_ids', '_honeill_mdm_nothing', 5000); };
$before = call('count_image_attachments');
update_option('honeill_mdm_exclude', array('folders' => array(), 'types' => array('gif'), 'ids' => array()));
prop('exclusions', null);
check('a file type that is left out is not counted or scanned, and the rest still are', array(call('count_image_attachments'), in_array($out, $unscanned(), true), in_array($in, $unscanned(), true), call('is_excluded', $out), call('is_excluded', $in)), array($before - 1, false, true, true, false));
call('forget_excluded');
check('what is newly left out loses its scan results, so it leaves the groups', array(get_post_meta($out, '_honeill_mdm_sha256', true), get_post_meta($in, '_wp_attached_file', true)), array('', '2024/05/in.jpg'));
update_option('honeill_mdm_exclude', array('folders' => array('2024/05'), 'types' => array(), 'ids' => array()));
prop('exclusions', null);
check('a folder that is left out takes everything in it', array(call('is_excluded', $in), in_array($in, $unscanned(), true)), array(true, false));
update_option('honeill_mdm_exclude', array('folders' => array(), 'types' => array(), 'ids' => array($in)));
prop('exclusions', null);
check('and so does a single attachment', array(call('is_excluded', $in), call('is_excluded', $out), in_array($in, $unscanned(), true)), array(true, false, false));
update_option('honeill_mdm_exclude', array());
prop('exclusions', null);
check('what Settings accepts as folders, types and other addresses', array(call('clean_folders', "2019/03/\n../etc\n\\woo commerce\\\n<b>\n/a/../b"), call('clean_types', '.GIF, svg jpg!'), call('clean_hosts', "https://Old.Example.com/path\nexample.test\nbad_host!\nstaging.example.com:8080")), array(array('2019/03', 'woo commerce'), array('gif', 'svg', 'jpg'), array('old.example.com', 'staging.example.com:8080')));

// --- Files that have changed since they were scanned ----------------------------------------------------------------
$fresh = make_attachment('2024/05/fresh.jpg', 'fresh');
$stale = make_attachment('2024/05/stale.jpg', 'stale');
$older = make_attachment('2024/05/older.jpg', 'older');
foreach (array($fresh, $stale, $older) as $id) {
    update_post_meta($id, '_honeill_mdm_filesize', filesize(get_attached_file($id)));
    update_post_meta($id, '_honeill_mdm_sha256', 'h' . $id);
}
foreach (array($fresh, $stale) as $id) {
    update_post_meta($id, '_honeill_mdm_stat', call('file_stat', get_attached_file($id)));
}
file_put_contents(get_attached_file($stale), 'stale, and edited since');
call('start_freshness_pass');
check('the pass over scanned files finishes', call('freshness_step', microtime(true) + 5), true);
check('a file that has changed since it was scanned is forgotten, to be scanned again', array(get_post_meta($stale, '_honeill_mdm_sha256', true), get_post_meta($stale, '_honeill_mdm_stat', true)), array('', ''));
check('one that has not keeps its results', get_post_meta($fresh, '_honeill_mdm_sha256', true), 'h' . $fresh);
check('results from before sizes and times were kept are taken as they are, and given a time', array(get_post_meta($older, '_honeill_mdm_sha256', true), get_post_meta($older, '_honeill_mdm_stat', true) !== ''), array('h' . $older, true));
check('no new pass starts straight after one', array(call('freshness_active'), call('freshness_step', microtime(true) + 5)), array(false, true));

delete_option('honeill_mdm_scanned_on');
call('mark_scanned_here');
check('results made here are this site\'s', call('results_from_elsewhere'), null);
update_option('honeill_mdm_scanned_on', array('url' => 'live.example', 'dir' => '/var/www/live/uploads'));
check('results that came with a copy of another site are noticed', call('results_from_elsewhere')['url'], 'live.example');
delete_option('honeill_mdm_scanned_on');

// --- WebP and AVIF copies other plugins made --------------------------------------------------------------------------
$pic = make_attachment('2024/05/pic.jpg', 'pic');
foreach (array('pic.jpg.webp', 'pic.webp', 'pic-300x200.jpg.avif') as $name) {
    file_put_contents($uploads . '/2024/05/' . $name, 'made by another plugin');
}
$names = array_map('basename', call('removable_files', $pic));
sort($names);
check('they go with the image and its sizes', $names, array('pic-300x200.jpg', 'pic-300x200.jpg.avif', 'pic.jpg', 'pic.jpg.webp', 'pic.webp'));
make_attachment('2024/05/pic.webp', 'an upload of its own');
check('but never a name that is another attachment\'s own file', in_array('pic.webp', array_map('basename', call('removable_files', $pic)), true), false);

// --- Other addresses this site has had --------------------------------------------------------------------------------
update_option('honeill_mdm_other_hosts', array('old.example'));
$map = call('expand_url_pairs', array('https://example.test/wp-content/uploads/2024/05/a.jpg' => 'https://example.test/wp-content/uploads/2024/05/b.jpg'));
check('a link on another address the site has had is repointed, keeping that address', $map['https://old.example/wp-content/uploads/2024/05/a.jpg'] ?? null, 'https://old.example/wp-content/uploads/2024/05/b.jpg');
check('an address that was never the site\'s is not in the map', isset($map['https://elsewhere.example/wp-content/uploads/2024/05/a.jpg']), false);
delete_option('honeill_mdm_other_hosts');
check('with no other address, only this site\'s links are', count(array_filter(array_keys(call('expand_url_pairs', array('https://example.test/wp-content/uploads/a.jpg' => 'https://example.test/wp-content/uploads/b.jpg'))), static function ($url) { return strpos((string) $url, 'old.example') !== false; })), 0);

// --- Background runs ----------------------------------------------------------------------------------------------------
check('a background run starts, and a second one is refused while it runs', array(call('start_job', 'honeill_mdm_scan_exact'), call('start_job', 'merge_all'), call('get_job')['state']), array(true, false, 'running'));
check('only one request at a time can run a step', array(call('job_lock'), call('job_lock')), array(true, false));
call('job_unlock');
check('it can be paused, carried on with and cancelled', array(call('job_control', 'pause')['state'], call('job_control', 'resume')['state'], call('job_control', 'cancel')['state']), array('paused', 'running', 'cancelled'));
check('the page is told what it needs', array(array_keys(call('job_view', call('get_job'))), call('job_view', call('get_job'))['can']), array(array('state', 'label', 'text', 'percent', 'can', 'ran'), array('dismiss')));
check('once over it can be hidden', array(call('job_control', 'dismiss'), call('get_job')), array(null, null));
check('only a scan or "merge all" can be started', call('start_job', 'wp_delete_everything'), false);
call('start_job', 'honeill_mdm_scan_exact');
$steps = 0;
do {
    $more = call('job_run', 2.0);
} while ($more && ++$steps < 40);
$job = call('get_job');
$timings = get_option('honeill_mdm_timings');
check('a background scan runs to the end, step by step', array($job['state'], $job['remaining'], $job['failed'], $job['done'] === $job['total'] && $job['total'] > 0), array('done', 0, 0, true));
check('and how long it took is kept', !empty($timings['honeill_mdm_scan_exact']['finished']), true);
check('a file scanned by it has its size and time noted', get_post_meta($in, '_honeill_mdm_stat', true), call('file_stat', get_attached_file($in)));
call('job_control', 'dismiss');

// --- WP-Cron's turn, and the command line ---------------------------------------------------------------------------
$late = make_attachment('2024/05/late.jpg', 'uploaded after the scan');
$wpdb->update('wp_posts', array('post_mime_type' => 'image/jpeg'), array('ID' => $late));
call('start_job', 'honeill_mdm_scan_exact');
Honeill_MDM::job_cron();
$job = call('get_job');
check('WP-Cron runs a background scan to the end, as the person who started it', array($job['state'], $job['remaining'], $GLOBALS['stub']['acting_as'], get_post_meta($late, '_honeill_mdm_stat', true) !== ''), array('done', 0, 7, true));
$job['state'] = 'running';
$job['user'] = 99;
update_option('honeill_mdm_job', $job);
Honeill_MDM::job_cron();
check('but not for someone who can no longer manage the site', call('get_job')['state'], 'stalled');
call('job_control', 'dismiss');

require __DIR__ . '/wp-cli-stubs.php';
require dirname(__DIR__) . '/includes/cli.php';
$cli = new Honeill_MDM_CLI();
$GLOBALS['stub']['cli'] = array();
$cli->scan(array(), array('exact' => true));
check('wp honeill-mdm scan --exact runs the scan and says so', end($GLOBALS['stub']['cli']), array('success', 'The exact scan is finished.'));
$asked = '';
try {
    $cli->merge(array(), array());
} catch (RuntimeException $e) {
    $asked = $e->getMessage();
}
check('wp honeill-mdm merge refuses without --exact', strpos($asked, '--exact') !== false, true);

// --- Deleting the plugin ----------------------------------------------------------------------------------------------
function wp_unschedule_hook($hook) { return 0; }
function delete_metadata($type, $id, $key, $value = '', $all = false) { return true; }
function is_multisite() { return false; }
define('WP_PLUGIN_DIR', $root . '/plugins');
define('WP_UNINSTALL_PLUGIN', true);

update_option('honeill_mdm_delete_mode', 'delete');
$staying = make_attachment('2024/05/staying.jpg', 'staying');
$going = make_attachment('2024/05/going.jpg', 'going');
$entry = call('open_entry', 'unused', 0, 'going.jpg');
call('quarantine_attachment', $entry, $going, call('removable_files', $going));
$dir = $uploads . '/' . get_option('honeill_mdm_quarantine_dir');
$outside = $root . '/outside';
mkdir($outside);
file_put_contents($outside . '/keep.txt', 'not the plugin\'s');
symlink($outside, $dir . '/way-out');
$lookalike = $uploads . '/honeill-mdm-quarantine-notthisone';
mkdir($lookalike);
file_put_contents($lookalike . '/keep.txt', 'someone else\'s');
$had = array(is_dir($dir), get_post_status($going), file_exists($uploads . '/2024/05/going.jpg'));

require dirname(__DIR__) . '/uninstall.php';

check('before the plugin is deleted, the copy is in quarantine', $had, array(true, 'trash', false));
check('deleting the plugin deletes the quarantine folder, and the record it had put in the bin', array(is_dir($dir), get_post($going)), array(false, null));
check('a link out of the quarantine folder is not followed, and a folder that only looks like it is left', array(file_exists($outside . '/keep.txt'), file_exists($lookalike . '/keep.txt')), array(true, true));
check('media that was never removed is untouched', array(get_post_status($staying), file_exists($uploads . '/2024/05/staying.jpg')), array('inherit', true));
check('the log tables and the new settings are gone', array($wpdb->get_var("SHOW TABLES LIKE 'wp_honeill_mdm_cleanups'"), $wpdb->get_var("SHOW TABLES LIKE 'wp_honeill_mdm_cleanup_parts'"), get_option('honeill_mdm_quarantine_dir', 'gone'), get_option('honeill_mdm_quarantine_days', 'gone'), get_option('honeill_mdm_cleanup_db', 'gone'), get_option('honeill_mdm_disk_clean', 'gone')), array(null, null, 'gone', 'gone', 'gone', 'gone'));

echo $failures ? "\n{$failures} quarantine check(s) failed.\n" : "\nAll quarantine checks passed.\n";
exit($failures ? 1 : 0);
