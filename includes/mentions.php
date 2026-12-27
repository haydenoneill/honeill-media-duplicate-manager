<?php
/**
 * Where stored content names an image: its number, or one of its files however the address is written (with
 * escaped slashes, percent-encoded, with accented letters as JSON or HTML writes them, on any host). It finds
 * the rows a merge has to look at, and counts the uses a merge can't rewrite, which keep the image.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Mentions
{
    /**
     * A stored value as it is, then as it reads once whatever is encoded in it is decoded, up to three times over
     * (an address inside an address). Most values have nothing encoded in them and are read once.
     *
     * @return string[]
     */
    private static function readings(string $value): array
    {
        static $last = '';
        static $readings = array('');

        // One row is asked about once for each image it may use.
        if ($value !== $last) {
            $last = $value;
            $readings = array($value);
            for ($i = 0; $i < 3; $i++) {
                $decoded = self::decoded($value);
                if ($decoded === $value) {
                    break;
                }
                $readings[] = $value = $decoded;
            }
        }

        return $readings;
    }

    /** One layer of encoding taken off: "%2F", JSON's "\u00e9", an HTML entity in a file name, and the base64 in which WPBakery keeps raw HTML. */
    private static function decoded(string $value): string
    {
        if (strpos($value, '[/vc_raw_') !== false) {
            $value = preg_replace_callback('#\][A-Za-z0-9+/=\s]+(?=\[/vc_raw_)#', static function (array $m): string {
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- content as WPBakery stores it, only looked through.
                return ']' . base64_decode(substr($m[0], 1));
            }, $value) ?? $value;
        }
        if (strpos($value, '%') !== false) {
            $value = rawurldecode($value);
        }
        if (stripos($value, '\\u') !== false) {
            $value = preg_replace_callback('/(?:\\\\+u[0-9a-f]{4})+/i', static function (array $m): string {
                return json_decode('"' . preg_replace('/\\\\+u/i', '\\u', $m[0]) . '"') ?? $m[0];
            }, $value) ?? $value;
        }
        if (strpos($value, '&') !== false && preg_match('/&(?:[a-z][a-z0-9]{1,7}|#\d{2,6}|#x[0-9a-f]{2,5});[^"\'<>]{0,80}\.[a-z0-9]{2,5}/i', $value) !== 0) {
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $value;
    }

    /**
     * The attachments in a batch that a stored value might refer to: those whose ID appears in it as a
     * whole number, and those whose file name starts a file name in it (sizes, "-scaled" and edited copies
     * all add "-something" to the original name), however it is encoded.
     *
     * @param array<int|string,int>  $numbers attachment ID => anything
     * @param array<string,int[]>    $stems   What stem_keys() gives: the start of a file name => attachment IDs.
     * @return int[]
     */
    private static function row_candidates(string $value, array $numbers, array $stems): array
    {
        $found = array();
        foreach (self::readings($value) as $text) {
            $names = $stems ? self::file_names_in($text) : array();
            if ($names === null || preg_match_all('/\d+/', $text, $m) === false) {
                // PCRE couldn't read the value, so it may refer to any of them: each is then looked for properly.
                return array_keys($numbers);
            }

            foreach (array_unique($m[0]) as $n) {
                if (isset($numbers[$n])) {
                    $found[(int) $n] = true;
                }
            }
            foreach ($names as $name) {
                $name = strtolower($name);
                // One ending or "-something" at a time: photo-300x200.jpg.webp, photo-300x200.jpg, photo-300x200, photo.
                for ($i = 0; $i < 6 && $name !== ''; $i++) {
                    $cut = max((int) strrpos($name, '-'), (int) strrpos($name, '.'));
                    if ($cut === 0 && $name[0] !== '-' && $name[0] !== '.') {
                        break;
                    }
                    $name = substr($name, 0, $cut);
                    foreach ($stems[$name] ?? array() as $id) {
                        $found[$id] = true;
                    }
                }
            }
        }

        return array_keys($found);
    }

    /**
     * The file names in a stored value ("photo-300x200.jpg"): in each run of characters a file name can hold,
     * everything up to the last dot that is followed by two to five letters or digits, and that ending. Found
     * in two steps because one pattern for both goes back over a long run again and again.
     *
     * @return string[]|null Null when PCRE couldn't read the value.
     */
    private static function file_names_in(string $value): ?array
    {
        if (preg_match_all('#(?<![^/\\\\\s"\'<>()=,;:?&|*])[^/\\\\\s"\'<>()=,;:?&|*.]*+\.[^/\\\\\s"\'<>()=,;:?&|*]*+#', $value, $m) === false) {
            return null;
        }

        $names = array();
        foreach (array_unique($m[0]) as $run) {
            for ($dot = strrpos($run, '.'); $dot !== false; $dot = $dot ? strrpos($run, '.', $dot - strlen($run) - 1) : false) {
                $ending = strspn($run, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', $dot + 1);
                if ($ending >= 2 && $ending <= 5) {
                    $names[] = substr($run, 0, $dot + 1 + $ending);
                    break;
                }
            }
        }

        return $names;
    }

    /**
     * What row_candidates() looks file names up by. A name with a space or a bracket in it comes apart in content, so
     * its last piece stands for it.
     *
     * @param int[] $ids
     * @return array<string,int[]>
     */
    private static function stem_keys(array $ids): array
    {
        $keys = array();
        foreach ($ids as $id) {
            foreach (self::file_stems($id) as $stem) {
                $pieces = preg_split(self::NAME_BREAK, strtolower($stem)) ?: array('');
                $keys[(string) end($pieces)][] = $id;
            }
        }

        return $keys;
    }

    /**
     * File names (without extension) an attachment's files start with: its own file, the same without
     * "-scaled", its original image, what it was called before it was edited in WordPress, and any size whose
     * name starts some other way.
     *
     * @return string[]
     */
    private static function file_stems(int $id): array
    {
        $stem = static function ($file): string {
            return is_string($file) ? (string) preg_replace('/\.[^.]+$/', '', wp_basename($file)) : '';
        };
        $meta = wp_get_attachment_metadata($id);
        $sizes = is_array($meta) && is_array($meta['sizes'] ?? null) ? $meta['sizes'] : array();
        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        $backups = is_array($backups) ? $backups : array();

        $own = $stem(get_post_meta($id, '_wp_attached_file', true));
        $stems = array($own, (string) preg_replace('/-scaled$/', '', $own), $stem(is_array($meta) ? $meta['original_image'] ?? '' : ''));
        foreach ($backups as $name => $backup) {
            if (strpos((string) $name, 'full') === 0) {
                $stems[] = $stem($backup['file'] ?? '');
            }
        }
        $stems = array_values(array_unique(array_diff($stems, array(''))));
        foreach (array_merge(array_values($sizes), array_values($backups)) as $size) {
            $name = $stem(is_array($size) ? $size['file'] ?? '' : '');
            foreach ($stems as $known) {
                if (strpos($name, $known) === 0 && preg_match('/^' . self::FILE_SUFFIX . '$/', substr($name, strlen($known)))) {
                    continue 2;
                }
            }
            if ($name !== '') {
                $stems[] = $name;
            }
        }

        return $stems;
    }

    /**
     * What the code that reads content needs to know about one image: its address without the ending, how its files
     * are found in a text, and something that every address of theirs has in it. With $ids_only its files stay where
     * they are, so only its number counts.
     *
     * @return array{0:string,1:array{id:int,own:array<string,string>,folder:string,pattern:string}|null,2:string} For self::$seed, self::$files and self::$hint.
     */
    private static function image_target(int $id, bool $ids_only = false): array
    {
        $seed = self::path_seed($id);
        $file = (string) get_post_meta($id, '_wp_attached_file', true);
        $stems = $ids_only ? array() : self::file_stems($id);
        if (!$stems) {
            return array($seed, null, '');
        }
        if (preg_match('#^(?:/|[a-z]:)#i', $file)) { // a full path, as very old uploads have: its folder is in its address
            $file = implode('/', array_slice(explode('/', rawurldecode($seed)), -3, 2)) . '/' . wp_basename($file);
        }
        $folder = strpos($file, '/') === false ? '' : dirname($file) . '/';
        $in_uploads = $folder !== '' ? $folder : wp_basename((string) wp_get_upload_dir()['baseurl']) . '/';
        $names = implode('|', array_map(static function (string $stem): string {
            return preg_quote($stem, '#');
        }, $stems));

        preg_match_all('/[A-Za-z0-9]+/', $stems[0], $runs);
        usort($runs[0], static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });
        $hint = '';
        foreach ($runs[0] as $run) {
            if (!array_filter($stems, static function (string $stem) use ($run): bool {
                return strpos($stem, $run) === false;
            })) {
                $hint = $run;
                break;
            }
        }

        $own = array();
        foreach (self::attachment_files($id) as $path) {
            $own[strtolower(wp_basename($path))] = wp_basename($path);
        }

        return array($seed, array('id' => $id, 'own' => $own, 'folder' => $folder, 'pattern' => '#(?<![\w-])' . preg_quote($in_uploads, '#') . '((?:' . $names . ')' . self::FILE_SUFFIX . '\.[a-z0-9]{2,5})(?![a-z0-9])#i'), $hint);
    }

    /**
     * While counting: whether a text names one of the image's files, or a size of it that its details don't list, on any
     * host. A name they don't list that is another attachment's own file is that one's.
     */
    private static function file_mentioned(string $value): bool
    {
        if (self::$files === null || !self::may_hold($value, self::$hint)) {
            return false;
        }
        foreach (self::readings($value) as $text) {
            // "\/" in JSON, and "\" in a Windows server's paths.
            $text = preg_replace('#[\\\\/]+#', '/', $text);
            if ($text === null || preg_match_all(self::$files['pattern'], $text, $m) === false) {
                return true; // not searched to the end
            }
            foreach (array_unique($m[1]) as $name) {
                if ((self::$files['own'][strtolower($name)] ?? '') === $name || self::other_owner(self::$files['folder'] . $name, self::$files['id']) <= 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * While counting: whether a value kept under a name like "logo", "image_id" or "slides" has the image's number in
     * it: alone, in a list, or inside an array. A width or a speed doesn't count.
     */
    private static function holds_number($value, int $id): bool
    {
        if (is_array($value) || is_object($value)) {
            $value = (array) $value;
            $listed = array_keys($value) === range(0, count($value) - 1);
            foreach ($value as $key => $item) {
                if ((!$listed && (string) $key === (string) $id) || (!preg_match(self::NOT_IMAGE_KEY, (string) $key) && self::holds_number($item, $id))) {
                    return true;
                }
            }
            return false;
        }

        return self::is_id($value, $id) || (is_string($value) && preg_match('/^[\d\s,;|"\[\]]*(?<!\d)' . $id . '(?!\d)[\d\s,;|"\[\]]*$/', $value) === 1);
    }

    /** Whether a shortcode's attribute, or a value inside a field or setting, with this name may hold an image's number. */
    private static function names_image(string $key): bool
    {
        return preg_match(self::MAYBE_IMAGE_KEY, $key) === 1 && preg_match(self::NOT_IMAGE_KEY, $key) !== 1;
    }
}
