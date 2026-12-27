<?php
/**
 * Rewriting one stored value: plain strings, JSON, serialised data, block markup, galleries and ID lists,
 * and the map of every URL an image can appear under.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Replace_Values
{
    private static function replace_in_value($value, array $url_map, int $old_id, int $new_id, string $mode = 'none')
    {
        if ($mode === 'id' || ($mode === 'maybe' && self::$counting)) {
            if (self::is_id($value, $old_id)) {
                return is_int($value) ? $new_id : (string) $new_id;
            }
            if (self::$counting && self::holds_number($value, $old_id)) {
                return ''; // a list in one string ("12,15"), or somewhere in an array
            }
            if (is_array($value) && self::is_id_list($value)) {
                return array_map(static function ($item) use ($old_id, $new_id) {
                    return self::is_id($item, $old_id) ? (is_int($item) ? $new_id : (string) $new_id) : $item;
                }, $value);
            }
        } elseif ($mode === 'csv' && is_string($value)) {
            return self::replace_id_in_list($value, $old_id, $new_id);
        } elseif ($mode === 'json' && is_string($value) && !self::$counting) {
            return self::replace_in_json($value, $url_map, $old_id, $new_id, true) ?? self::replace_in_string($value, $url_map, $old_id, $new_id);
        } elseif ($mode === 'theme_mods' && is_array($value)) {
            if (isset($value['custom_logo']) && self::is_id($value['custom_logo'], $old_id)) {
                $value['custom_logo'] = is_int($value['custom_logo']) ? $new_id : (string) $new_id;
            }
            if (isset($value['header_image_data'])) {
                $header = $value['header_image_data'];
                if (is_object($header) && isset($header->attachment_id) && self::is_id($header->attachment_id, $old_id)) {
                    $value['header_image_data'] = clone $header;
                    $value['header_image_data']->attachment_id = $new_id;
                } elseif (is_array($header) && isset($header['attachment_id']) && self::is_id($header['attachment_id'], $old_id)) {
                    $value['header_image_data']['attachment_id'] = $new_id;
                }
            }
            // URLs inside theme mods (header image, background) are handled below.
        } elseif ($mode === 'widget' && is_array($value)) {
            // Image and Gallery widgets: each instance holds an attachment_id or a list of ids.
            foreach ($value as $n => $instance) {
                if (!is_array($instance)) {
                    continue;
                }
                if (isset($instance['attachment_id']) && self::is_id($instance['attachment_id'], $old_id)) {
                    $value[$n]['attachment_id'] = is_int($instance['attachment_id']) ? $new_id : (string) $new_id;
                }
                if (isset($instance['ids']) && is_array($instance['ids']) && self::is_id_list($instance['ids'])) {
                    $value[$n]['ids'] = self::replace_in_value($instance['ids'], array(), $old_id, $new_id, 'id');
                }
            }
        }

        return self::replace_urls_in_value($value, $url_map, $old_id, $new_id);
    }

    /**
     * Recursively rewrite URLs and image markup in every string inside $value. Never touches bare numbers, but an
     * image object's own. While counting nothing inside is changed: a value that uses the image comes back as ''.
     */
    private static function replace_urls_in_value($value, array $url_map, int $old_id, int $new_id)
    {
        if (is_object($value) && !$value instanceof stdClass) {
            // Some plugin's own kind of object (read_stored() doesn't make them): it stays exactly as it was stored.
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- only looked through, never stored.
            self::note_hidden_use(serialize($value), $old_id);
            return $value;
        }

        if (is_array($value) || is_object($value)) {
            $items = (array) $value;
            if (self::$counting) {
                return self::used_inside($items, $old_id) ? '' : $value;
            }
            $moved = array();
            foreach ($items as $key => $item) {
                $new = self::replace_urls_in_value($item, $url_map, $old_id, $new_id);
                if ($new !== $item) {
                    $moved[$key] = $new;
                }
            }
            // An image object's number goes with its address, unless the file stays where it is.
            if (self::is_image_object($items, $old_id) && (isset($moved['url']) || !$url_map)) {
                $moved['id'] = is_int($items['id']) ? $new_id : (string) $new_id;
            }
            foreach ($moved as $key => $new) {
                if (is_array($value)) {
                    $value[$key] = $new;
                } elseif (strpos((string) $key, "\0") !== 0) { // PHP can't write to such a name: that one stays, and keeps the copy
                    $value->{$key} = $new;
                }
            }
            return $value;
        }

        if (is_string($value)) {
            if (is_serialized($value)) {
                return self::replace_in_serialized_string($value, $url_map, $old_id, $new_id);
            }
            return self::replace_in_string($value, $url_map, $old_id, $new_id);
        }

        return $value;
    }

    /**
     * While counting: whether an array or object uses the image anywhere: in a value, in the name of one, or by its
     * number under a name like "logo" or "image_id", as a theme's settings and other plugins' keep it.
     */
    private static function used_inside(array $items, int $old_id): bool
    {
        if (self::is_image_object($items, $old_id)) {
            return true;
        }
        foreach ($items as $key => $item) {
            if (self::replace_urls_in_value($item, array(), $old_id, 0) !== $item || self::file_mentioned((string) $key) || (self::holds_number($item, $old_id) && self::names_image((string) $key))) {
                return true;
            }
        }

        return false;
    }

    /**
     * An image stored as {"id": 12, "url": ".../photo.jpg"} (Elementor image, gallery and background
     * controls, page settings, many other builders and fields). The URL must be this image's own file, so a
     * post or menu item that happens to share the ID is never touched. While counting, any file in the uploads
     * folder will do: the two may have come apart.
     *
     * @param array<string|int,mixed> $value
     */
    private static function is_image_object(array $value, int $old_id): bool
    {
        if (!isset($value['id'], $value['url']) || self::$seed === '' || !self::is_id($value['id'], $old_id) || !is_string($value['url'])) {
            return false;
        }
        $path = self::$counting ? (string) wp_parse_url((string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH) . '/' : rawurldecode(self::$seed);

        return strpos(rawurldecode(str_replace('\\/', '/', $value['url'])), $path) !== false;
    }

    /**
     * A JSON document: repoint image objects and URLs inside it, and write it back in the form it was in (which
     * slashes and accented letters are escaped). Null when it isn't one, or can't be written back as it was.
     *
     * @param bool $any_form Elementor's page data, which Elementor writes with wp_json_encode() each time: that form will do.
     */
    private static function replace_in_json(string $json, array $url_map, int $old_id, int $new_id, bool $any_form = false): ?string
    {
        $data = self::json_document($json);
        if ($data === null) {
            return null;
        }
        foreach (array(0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) as $flags) {
            if (wp_json_encode($data, $flags) === $json) {
                return (string) wp_json_encode(self::replace_urls_in_value($data, $url_map, $old_id, $new_id), $flags);
            }
        }
        if (!$any_form) {
            return null;
        }
        $before = (string) wp_json_encode($data);
        $after = (string) wp_json_encode(self::replace_urls_in_value($data, $url_map, $old_id, $new_id));

        return $after === $before ? $json : $after;
    }

    /** @return array|object|null What a JSON document holds. Null for anything else, and for one with a number too long for PHP to keep. */
    private static function json_document(string $text)
    {
        if (!in_array(trim($text)[0] ?? '', array('{', '['), true) || preg_match('/[\[:,]\s*-?\d{19}/', $text) === 1) {
            return null;
        }
        $data = json_decode($text);

        return is_array($data) || is_object($data) ? $data : null;
    }

    /**
     * Serialised data, on its own or as a string inside other data (some sliders and builders serialise twice):
     * rewritten inside and serialised again, so string lengths stay right. What can't be read back stays as it is.
     *
     * @param string $mode What the value is known to hold, as for replace_in_value().
     */
    private static function replace_in_serialized_string(string $value, array $url_map, int $old_id, int $new_id, string $mode = 'none'): string
    {
        $inner = self::read_stored($value);
        if ($inner === null) {
            self::note_hidden_use($value, $old_id);
            return $value;
        }
        if (self::$counting) {
            return self::replace_in_value($inner, array(), $old_id, 0, $mode) !== $inner ? $value . "\0" : $value;
        }
        // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- written back in the same form it was stored in.
        $before = serialize($inner);
        $after = serialize(self::replace_in_value($inner, $url_map, $old_id, $new_id, $mode));
        // phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

        return $after === $before ? $value : str_replace(trim($value), $after, $value);
    }

    /**
     * Stored serialised data, read without making any other plugin's objects: those stay as text, so none of their code
     * runs and nothing they keep to themselves is lost. Null when it can't be read, or wouldn't be written back as it
     * was (a find-and-replace on a database dump leaves string lengths wrong). How a decimal number is written may
     * differ: PHP before 7.1 stored 0.1 as 0.10000000000000001.
     *
     * @return mixed
     */
    private static function read_stored(string $value)
    {
        $value = trim($value);
        // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- reading a value WordPress already stored; a damaged one is skipped quietly.
        $read = @unserialize($value, array('allowed_classes' => array('stdClass')));
        $again = $read === false && $value !== 'b:0;' ? '' : serialize($read);
        // phpcs:enable WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors.Discouraged

        return $again === $value || preg_replace('/\bd:[^;]+;/', '', $again) === preg_replace('/\bd:[^;]+;/', '', $value) ? $read : null;
    }

    /**
     * While counting: whether data that can only be looked at as text (it can't be read back, or it is some plugin's own
     * object) has this image's number or the name of one of its files in it. There is no telling what they mean there,
     * so either is a use, except the numbers that say how long the next string or list is.
     */
    private static function note_hidden_use(string $data, int $old_id): void
    {
        if (!self::$counting || self::$hidden_use) {
            return;
        }
        $data = preg_replace('/\b[aCEOs]:\d+:/', '', $data) ?? $data;
        self::$hidden_use = self::row_candidates($data, array($old_id => 1), self::$files ? self::stem_keys(array($old_id)) : array()) !== array();
    }

    /** Whether note_hidden_use() has noted one since this was last asked. */
    private static function hidden_use_seen(): bool
    {
        $seen = self::$hidden_use;
        self::$hidden_use = false;

        return $seen;
    }

    private static function is_id($value, int $id): bool
    {
        return (is_int($value) && $value === $id) || (is_string($value) && $value === (string) $id);
    }

    /** Whether an array holds nothing but IDs. */
    private static function is_id_list(array $value): bool
    {
        foreach ($value as $item) {
            if (!is_int($item) && !(is_string($item) && ctype_digit($item))) {
                return false;
            }
        }
        return $value !== array();
    }

    /**
     * preg_replace(), or preg_replace_callback() when given a function, on stored content. Both return null when
     * PCRE gives up, as it can on a very large block: the text then comes back as it was, and
     * replace_in_string() is told the search didn't reach the end.
     *
     * @param string|Closure $replacement
     */
    private static function pcre_replace(string $pattern, $replacement, string $text): string
    {
        $result = $replacement instanceof Closure ? preg_replace_callback($pattern, $replacement, $text) : preg_replace($pattern, $replacement, $text);
        if (!is_string($result)) {
            self::$pcre_failed = true;
            return $text;
        }

        return $result;
    }

    /** Whether PCRE has given up on a text since this was last asked. */
    private static function pcre_gave_up(): bool
    {
        $failed = self::$pcre_failed;
        self::$pcre_failed = false;

        return $failed;
    }

    private static function replace_in_string(string $value, array $url_map, int $old_id, int $new_id): string
    {
        if (self::$counting) {
            return self::text_uses($value, $old_id) ? $value . "\0" : $value;
        }
        if (!self::may_hold($value, self::$hint) && !self::may_hold($value, (string) $old_id)) {
            return $value;
        }
        $json = self::replace_in_json($value, $url_map, $old_id, $new_id);
        if ($json !== null) {
            return $json;
        }
        if (preg_match('/(?:[{;]|%7B|%3B)s(?::|%3A)\d+(?::|%3A)(?:\\\\*"|&quot;|\\\\+u0022|%22)/i', $value) !== 0) {
            return $value; // serialised data inside other text: its lengths would no longer be right
        }
        self::pcre_gave_up(); // forget an earlier text's
        $new = self::replace_numbers(self::replace_resized_urls(self::replace_addresses($value, $url_map)), $old_id, $new_id);

        return self::pcre_gave_up() ? $value : $new; // not searched to the end, so none of it is rewritten
    }

    /**
     * While counting: whether a text uses the image: by the address of one of its files, or by its number where a
     * number may be an image's. One that can't be searched to its end does.
     */
    private static function text_uses(string $value, int $old_id): bool
    {
        if (self::file_mentioned($value)) {
            return true;
        }
        if (!self::may_hold($value, (string) $old_id)) {
            return false;
        }
        foreach (self::readings($value) as $text) {
            self::pcre_gave_up();
            if (self::replace_numbers($text, $old_id, 0) !== $text || self::pcre_gave_up() || self::json_mentions_id($text, $old_id) || self::shortcode_mentions_id($text, $old_id)) {
                return true;
            }
            $data = self::json_document($text);
            if ($data !== null && self::used_inside((array) $data, $old_id)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a text can have this in it, encoded or not: nothing encodes letters and digits but WPBakery's base64. */
    private static function may_hold(string $text, string $needle): bool
    {
        return $needle === '' || stripos($text, $needle) !== false || strpos($text, '[/vc_raw_') !== false;
    }

    /** Move every address in a text that is in the map. */
    private static function replace_addresses(string $value, array $url_map): string
    {
        if (!$url_map || !self::may_hold($value, self::$hint)) {
            return $value;
        }
        $plain = array();
        $site_relative = array();
        foreach ($url_map as $from => $to) {
            if ($from[0] === "\x01") {
                $site_relative[substr($from, 1)] = $to;
            } else {
                $plain[$from] = $to;
            }
        }
        // Other things that only have the address in them stay as they are: "photo.jpg.webp" or "photo.jpg.zip" beside it (the
        // master may have none), and a link that goes on with it, as an archive's does: "/web/2019/https://example.com/...".
        if (preg_match_all('/\.[a-z0-9]{2,5}(?=(' . self::MORE_NAME . '))/i', $value, $more) === false) {
            self::$pcre_failed = true;
            return $value;
        }
        $starts = array_filter(array('/http:', '/https:', '%2Fhttp%3A', '%2Fhttps%3A', '%2fhttp%3a', '%2fhttps%3a'), static function (string $start) use ($value): bool {
            return strpos($value, $start) !== false;
        });
        $other = array();
        foreach (array_keys($plain) as $from) {
            foreach (array_unique($more[1]) as $ending) {
                $other[$from . $ending] = $from . $ending;
            }
            foreach ($starts as $start) {
                $other[$start . $from] = $start . $from;
            }
        }
        // strtr replaces longest keys first and never re-touches its own output,
        // so sized URLs (-WxH) are handled before the base URL.
        $value = strtr($value, $plain + $other);
        // "/wp-content/uploads/..." links only count when they aren't part of a link to another site.
        foreach ($site_relative as $from => $to) {
            if (strpos($value, $from) !== false) {
                $value = self::pcre_replace('#' . self::NO_HOST . preg_quote($from, '#') . '(?!' . self::MORE_NAME . ')#', addcslashes($to, '\\$'), $value);
            }
        }

        return $value;
    }

    /** Move the image's number wherever a text has it as an image's: classes, captions, galleries and blocks. */
    private static function replace_numbers(string $value, int $old_id, int $new_id): string
    {
        // Exact class only: "wp-image-12" must never match inside "wp-image-123".
        $value = self::pcre_replace('/\bwp-image-' . $old_id . '(?!\d)/', 'wp-image-' . $new_id, $value);

        // [caption id="attachment_12"] keeps its link to the image.
        $value = self::pcre_replace('/(\[caption\b[^\]]*\bid=(["\']))attachment_' . $old_id . '(?!\d)/i', '${1}attachment_' . $new_id, $value);

        // [gallery ids="..."] only — other shortcodes' "ids" (e.g. WooCommerce products, or [gallery-something]) may not be images.
        $value = self::pcre_replace('/\[gallery(?![\w-])[^\]]*\]/i', static function (array $m) use ($old_id, $new_id): string {
            return self::pcre_replace('/(?<![\w-])(?:ids|include|exclude)\s*=\s*(?:\\\\*"[^"]*"|\\\\*\'[^\']*\'|[^\s"\'\]]+)/i', static function (array $list) use ($old_id, $new_id): string {
                return self::replace_id_in_list($list[0], $old_id, $new_id);
            }, $m[0]);
        }, $value);

        // Block editor attributes, so the block still validates against its new wp-image-{id} markup.
        $value = self::pcre_replace('/<!--\s+wp:(?:core\/)?(image|cover|media-text|gallery)\s+(\{.*?\})\s+(\/)?-->/s', static function (array $m) use ($old_id, $new_id): string {
            $json = self::pcre_replace('/"(id|mediaId)":' . $old_id . '(?!\d)/', '"$1":' . $new_id, $m[2]);
            $json = self::pcre_replace('/"ids":\[[0-9,\s]*\]/', static function (array $ids) use ($old_id, $new_id): string {
                return self::replace_id_in_list($ids[0], $old_id, $new_id);
            }, $json);
            return str_replace($m[2], $json, $m[0]);
        }, $value);

        // ACF blocks keep image fields as bare IDs in their "data". Any other block's are only counted (json_mentions_id()).
        $value = self::pcre_replace('/<!--\s+wp:([a-z0-9-]+\/)?([a-z0-9-]+)\s+(\{.*?\})\s+(\/)?-->/s', static function (array $m) use ($old_id, $new_id): string {
            if ($m[1] === '' || $m[1] === 'core/') {
                if (in_array($m[2], array('image', 'cover', 'media-text', 'gallery'), true)) {
                    return $m[0];
                }
            }
            $json = $m[1] === 'acf/' ? self::replace_in_acf_block_json($m[3], $old_id, $new_id) : $m[3];
            return $json === $m[3] ? $m[0] : str_replace($m[3], $json, $m[0]);
        }, $value);

        return $value;
    }

    /**
     * ACF blocks store each field as "name": value next to "_name": "field_key". Image, gallery and file
     * fields hold bare attachment IDs; the field key says which fields those are. Without ACF running, a
     * field that holds the ID is still counted, but nothing is rewritten.
     */
    private static function replace_in_acf_block_json(string $json, int $old_id, int $new_id): string
    {
        if (!preg_match_all('/"_([^"\\\\]+)":"(field_[A-Za-z0-9_]+)"/', $json, $refs, PREG_SET_ORDER)) {
            return $json;
        }

        foreach ($refs as $ref) {
            $certain = self::is_acf_attachment_field($ref[2]);
            if (!$certain && (!self::$counting || in_array(self::acf_type($ref[2]), self::ACF_NO_IMAGE, true))) {
                continue;
            }
            $json = self::pcre_replace('/("' . preg_quote($ref[1], '/') . '":)(\d+|"\d+"|\[[\d,\s"]*\])/', static function (array $v) use ($old_id, $new_id): string {
                return $v[1] . self::replace_id_in_list($v[2], $old_id, $new_id);
            }, $json);
        }

        return $json;
    }

    /**
     * Whether a block's attributes, or JSON anywhere else in a text, may hold $id as an image (keys like id, mediaId,
     * imageId, ids, image). Only asked while counting, so when PCRE gives up on a large text the answer is yes.
     */
    private static function json_mentions_id(string $text, int $id): bool
    {
        return preg_match('/"[A-Za-z0-9_-]{0,60}(?:[Ii]ds?|ID|[Ii]mage|[Mm]edia|[Pp]hoto|[Ll]ogo|[Ii]con|[Pp]oster|[Bb]ackground)[A-Za-z0-9_-]{0,60}\\\\*"\s*:\s*(?:\\\\*"[\d\s,]*(?<!\d)' . $id . '(?!\d)[\d\s,]*\\\\*"|' . $id . '(?![\w.])|\[[^\]]*?(?<![\w"])"?' . $id . '"?(?![\w"])[^\]]*\])/', $text) !== 0;
    }

    /**
     * Whether a shortcode may hold $id as an image: nothing but numbers in an attribute named like one, as in
     * [vc_single_image image="12"] or [et_pb_gallery gallery_ids="12,15"], or in the plain id of a shortcode named like
     * one, as in [av_slide id="12"]. Only asked while counting. Not for one image in Avada's ([fusion_...]): they keep
     * its address beside its number, and a merge moves that.
     */
    private static function shortcode_mentions_id(string $text, int $id): bool
    {
        if (strpos($text, '[') === false || strpos($text, (string) $id) === false) {
            return false;
        }
        $found = preg_match_all('/=\s*\\\\*["\']?[\d\s,]*(?<!\d)' . $id . '(?![\w.%|])/', $text, $m, PREG_OFFSET_CAPTURE);
        foreach ($found ? $m[0] : array() as list(, $at)) {
            preg_match('/\s([\w-]+)\s*$/', substr($text, max(0, $at - 100), min($at, 100)), $name);
            $name = $name[1] ?? '';
            $list = preg_match('/(^|_)ids$/i', $name) === 1;
            $plain = strtolower($name) === 'id';
            if (!$list && !$plain && !self::names_image($name)) {
                continue;
            }
            $open = strrpos($text, '[', $at - strlen($text));
            $close = strrpos($text, ']', $at - strlen($text));
            if ($open !== false && ($close === false || $close < $open) && preg_match($list ? '/\G\[([a-z][\w-]*)/i' : '/\G\[(?!fusion_)([a-z][\w-]*)/i', $text, $tag, 0, $open) && (!$plain || self::names_image($tag[1]))) {
                return true;
            }
        }

        return $found === false;
    }

    /**
     * The number in a list written as text: 12,15 or ids="12, 15" or ["12","15"]. Only the number changes: the order,
     * the spaces, the quotes and any repeats stay as somebody wrote them.
     */
    private static function replace_id_in_list(string $list, int $old_id, int $new_id): string
    {
        return self::pcre_replace('/(?<![^\s,=:"\'\[\\\\])' . $old_id . '(?![^\s,"\'\]\\\\])/', (string) $new_id, $list);
    }

    /**
     * Build a strtr map covering every URL form WordPress and page builders store: the full file plus all
     * generated sizes (-WxH), with and without a scheme or host, with JSON's escaped slashes, and percent-encoded.
     *
     * @return array<string,string>
     */
    private static function build_url_map(int $old_id, int $new_id): array
    {
        $old_full = (string) wp_get_attachment_url($old_id);
        $new_full = (string) wp_get_attachment_url($new_id);

        if ($old_full === '' || $new_full === '') {
            return array();
        }

        $old_meta = wp_get_attachment_metadata($old_id);
        $new_meta = wp_get_attachment_metadata($new_id);
        $main = wp_basename($new_full);
        $names = array(wp_basename($old_full) => $main);

        if (!empty($old_meta['sizes']) && is_array($old_meta['sizes'])) {
            foreach ($old_meta['sizes'] as $size_name => $size_data) {
                if (empty($size_data['file'])) {
                    continue;
                }
                // The master's size of the same name, else the nearest size at least as big, else its full file.
                if (!empty($new_meta['sizes'][$size_name]['file'])) {
                    $names[$size_data['file']] = $new_meta['sizes'][$size_name]['file'];
                } else {
                    $names[$size_data['file']] = self::nearest_size_file($new_meta, (int) ($size_data['width'] ?? 0), (int) ($size_data['height'] ?? 0)) ?: $main;
                }
            }
        }

        // Large uploads are stored as "-scaled" copies; the untouched original is deleted with
        // the attachment too, so links to it must move as well.
        if (!empty($old_meta['original_image']) && is_string($old_meta['original_image'])) {
            $names += array($old_meta['original_image'] => !empty($new_meta['original_image']) && is_string($new_meta['original_image']) ? $new_meta['original_image'] : $main);
        }

        // Where another plugin serves the uploads from an address of its own, content can hold that one or this site's.
        $pairs = array();
        foreach (array(array(self::url_dirname($old_full), self::url_dirname($new_full)), array(self::uploads_url($old_id), self::uploads_url($new_id))) as list($from, $to)) {
            foreach ($from !== '' && $to !== '' ? $names : array() as $old => $new) {
                $pairs += array($from . '/' . $old => $to . '/' . $new);
            }
        }

        return self::expand_url_pairs($pairs);
    }

    /** The address in the uploads folder of the folder an attachment's file is in ('' when its record doesn't say). */
    private static function uploads_url(int $id): string
    {
        $file = (string) get_post_meta($id, '_wp_attached_file', true);
        if ($file === '' || preg_match('#^(?:/|[a-z]:)#i', $file)) {
            return '';
        }

        return untrailingslashit((string) wp_get_upload_dir()['baseurl']) . (strpos($file, '/') === false ? '' : '/' . dirname($file));
    }

    /**
     * Old => new URL pairs as a strtr map of every form they are stored in.
     *
     * @param array<string,string> $pairs
     * @return array<string,string>
     */
    private static function expand_url_pairs(array $pairs): array
    {
        // The same uploads path on another address this site has, or has had, is this site's own link.
        foreach (self::own_hosts() as $host) {
            foreach ($pairs as $old_url => $new_url) {
                $old_there = self::url_on_host((string) $old_url, $host);
                $new_there = self::url_on_host((string) $new_url, $host);
                if ($old_there !== '' && $new_there !== '' && !isset($pairs[$old_there])) {
                    $pairs[$old_there] = $new_there;
                }
            }
        }

        $map = array();
        foreach ($pairs as $old_url => $new_url) {
            if ($old_url === $new_url) {
                continue;
            }
            foreach (self::url_variants($old_url) as $variant => $old_variant) {
                $new_variant = self::url_variant($new_url, $variant);
                if ($new_variant === '' || $old_variant === $new_variant) {
                    continue;
                }
                // Site-relative paths are marked so they're only replaced where they aren't part of another site's URL.
                $map += array((strpos($variant, 'path') === 0 ? "\x01" : '') . $old_variant => $new_variant);
            }
        }

        // Longest keys first so sized URLs win over the base URL.
        uksort($map, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });

        return $map;
    }

    /** The same URL on another host ("" when $url has no host to swap). */
    private static function url_on_host(string $url, string $host): string
    {
        $count = 0;
        $swapped = (string) preg_replace('#^(https?:)?//[^/]+#i', '$1//' . $host, $url, 1, $count);

        return $count ? $swapped : '';
    }

    /** @return string[] Other addresses (host names) this site has had, from Settings. */
    private static function get_other_hosts(): array
    {
        $hosts = get_option(self::OPT_OTHER_HOSTS, array());

        return is_array($hosts) ? array_values(array_diff(array_map('strval', $hosts), array(''))) : array();
    }

    /** @return string[] The host names of this site's own links: those in its addresses, and the others Settings lists. */
    private static function own_hosts(): array
    {
        $hosts = self::get_other_hosts();
        foreach (array(home_url(), (string) wp_get_upload_dir()['baseurl']) as $url) {
            $hosts[] = preg_match('#^(?:https?:)?//([^/]+)#i', $url, $m) ? $m[1] : '';
        }

        return array_values(array_unique(array_diff($hosts, array(''))));
    }

    /**
     * The forms an address is stored in. "host" is everything after the scheme, which stays as it is; "path" has no
     * host either. A name with a space or an accented letter in it is written in several ways.
     *
     * @return array<string,string> variant-name => url
     */
    private static function url_variants(string $url): array
    {
        $odd = preg_match('#[^\w./:~-]#', $url) === 1;
        $variants = array();
        foreach ($odd ? array('', ' cleaned', ' browser', ' browser lower', ' strict', ' strict lower', ' json') : array('') as $spelling) {
            foreach (array('host', 'path') as $part) {
                $variants[$part . $spelling] = '';
                $variants[$part . $spelling . ' escaped'] = '';
            }
        }
        foreach (array_keys($variants + array('host whole' => '', 'host whole lower' => '')) as $name) {
            $variants[$name] = self::url_variant($url, $name);
        }

        return array_diff($variants, array(''));
    }

    private static function url_variant(string $url, string $variant): string
    {
        $form = explode(' ', $variant);
        $url = $form[0] === 'path' ? (string) wp_make_link_relative($url) : (string) preg_replace('#^https?:(?=//)#i', '', $url);
        if ($url === '' || ($form[0] === 'host' && strpos($url, '//') !== 0)) {
            return '';
        }
        $host = preg_match('#^//[^/]+#', $url, $m) ? $m[0] : '';
        $path = substr($url, strlen($host));
        switch ($form[1] ?? '') {
            case 'cleaned': // as esc_url() leaves it
                $url = $host . esc_url_raw($path);
                break;
            case 'browser': // an address copied from the address bar
                $url = $host . preg_replace_callback('/[^\x21-\x7e]|["<>\\\\^`{|}]/', static function (array $m): string {
                    return rawurlencode($m[0]);
                }, $path);
                break;
            case 'strict':
                $url = $host . implode('/', array_map('rawurlencode', explode('/', $path)));
                break;
            case 'json':
                $url = substr((string) wp_json_encode($url, JSON_UNESCAPED_SLASHES), 1, -1);
                break;
            case 'whole': // inside another address, as in a share link
                $url = rawurlencode($url);
                break;
        }
        if (in_array('lower', $form, true)) {
            $url = (string) preg_replace_callback('/%[0-9A-F]{2}/', static function (array $m): string {
                return strtolower($m[0]);
            }, $url);
        }

        return in_array('escaped', $form, true) ? str_replace('/', '\\/', $url) : $url;
    }

    private static function url_dirname(string $url): string
    {
        $pos = strrpos($url, '/');
        return $pos === false ? $url : substr($url, 0, $pos);
    }

    /** Upload path without extension — matches the file and all of its sizes. */
    private static function path_seed(int $attachment_id): string
    {
        $url = wp_get_attachment_url($attachment_id);
        if (!$url) {
            return '';
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ($path === '') {
            return '';
        }
        return (string) preg_replace('/\.[^.\/]+$/', '', $path);
    }
}
