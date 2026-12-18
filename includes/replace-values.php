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
        if ($mode === 'maybe' && self::$counting) {
            $mode = 'id';
        }
        if ($mode === 'id') {
            if (self::is_id($value, $old_id)) {
                return is_int($value) ? $new_id : (string) $new_id;
            }
            if (is_array($value) && self::is_id_list($value)) {
                $list = array();
                foreach ($value as $item) {
                    $item = self::is_id($item, $old_id) ? (is_int($item) ? $new_id : (string) $new_id) : $item;
                    if (!in_array($item, $list, false)) { // phpcs:ignore WordPress.PHP.StrictInArray.FoundNonStrictFalse -- an ID stored as 12 and as "12" is the same image.
                        $list[] = $item; // a gallery holding both copies keeps the master once
                    }
                }
                return $list;
            }
        } elseif ($mode === 'csv' && is_string($value)) {
            return self::replace_csv_id_string($value, $old_id, $new_id);
        } elseif ($mode === 'json' && is_string($value)) {
            return self::replace_in_json($value, $url_map, $old_id, $new_id);
        } elseif ($mode === 'theme_mods' && is_array($value)) {
            if (isset($value['custom_logo']) && self::is_id($value['custom_logo'], $old_id)) {
                $value['custom_logo'] = is_int($value['custom_logo']) ? $new_id : (string) $new_id;
            }
            if (isset($value['header_image_data'])) {
                $header = $value['header_image_data'];
                if (is_object($header) && isset($header->attachment_id) && self::is_id($header->attachment_id, $old_id)) {
                    $header->attachment_id = $new_id;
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

    /** Recursively rewrite URLs and image markup in every string inside $value. Never touches bare numbers. */
    private static function replace_urls_in_value($value, array $url_map, int $old_id, int $new_id)
    {
        if (is_array($value)) {
            if (self::is_image_object($value, $old_id)) {
                $value['id'] = is_int($value['id']) ? $new_id : (string) $new_id;
            }
            foreach ($value as $key => $item) {
                $value[$key] = self::replace_urls_in_value($item, $url_map, $old_id, $new_id);
            }
            return $value;
        }

        if (is_object($value)) {
            if ($value instanceof __PHP_Incomplete_Class) {
                return $value; // class not loaded — leave it exactly as stored
            }
            if (self::is_image_object(get_object_vars($value), $old_id)) {
                $value->id = is_int($value->id) ? $new_id : (string) $new_id;
            }
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = self::replace_urls_in_value($item, $url_map, $old_id, $new_id);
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
     * An image stored as {"id": 12, "url": ".../photo.jpg"} (Elementor image, gallery and background
     * controls, page settings, many other builders and fields). The URL must be this image's own file, so a
     * post or menu item that happens to share the ID is never touched.
     *
     * @param array<string|int,mixed> $value
     */
    private static function is_image_object(array $value, int $old_id): bool
    {
        return isset($value['id'], $value['url']) && self::$seed !== '' && self::is_id($value['id'], $old_id)
            && is_string($value['url']) && strpos(str_replace('\\/', '/', $value['url']), self::$seed) !== false;
    }

    /**
     * A JSON document such as Elementor's page data: repoint image objects and URLs inside it, and write it
     * back in the same form (wp_json_encode, as Elementor saves it) only if something changed.
     */
    private static function replace_in_json(string $json, array $url_map, int $old_id, int $new_id): string
    {
        $data = json_decode($json);
        if ($data === null || !(is_array($data) || is_object($data))) {
            return self::replace_in_string($json, $url_map, $old_id, $new_id);
        }
        $before = (string) wp_json_encode($data);
        $after = (string) wp_json_encode(self::replace_urls_in_value($data, $url_map, $old_id, $new_id));

        return $after === $before ? $json : $after;
    }

    /**
     * A string that is itself serialised (some sliders and builders serialise twice): rewrite inside it and
     * serialise it again, so string lengths stay right. Left alone if it can't be read back.
     */
    private static function replace_in_serialized_string(string $value, array $url_map, int $old_id, int $new_id): string
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- reading a value WordPress already stored (classes are never instantiated); a damaged value is skipped quietly.
        $inner = @unserialize(trim($value), array('allowed_classes' => false));
        if ($inner === false && trim($value) !== 'b:0;') {
            return $value;
        }
        $updated = self::replace_urls_in_value($inner, $url_map, $old_id, $new_id);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- written back in the same form it was stored in.
        return serialize($updated) === serialize($inner) ? $value : serialize($updated);
    }

    private static function is_id($value, int $id): bool
    {
        return (is_int($value) && $value === $id) || (is_string($value) && $value === (string) $id);
    }

    private static function is_id_list(array $value): bool
    {
        foreach ($value as $item) {
            if (!is_int($item) && !(is_string($item) && ctype_digit($item))) {
                return false;
            }
        }
        return $value !== array() && array_keys($value) === range(0, count($value) - 1);
    }

    private static function replace_in_string(string $value, array $url_map, int $old_id, int $new_id): string
    {
        if (!empty($url_map)) {
            $plain = array();
            $site_relative = array();
            foreach ($url_map as $from => $to) {
                if ($from[0] === "\x01") {
                    $site_relative[substr($from, 1)] = $to;
                } else {
                    $plain[$from] = $to;
                }
            }
            // strtr replaces longest keys first and never re-touches its own output,
            // so sized URLs (-WxH) are handled before the base URL.
            $value = strtr($value, $plain);
            // "/wp-content/uploads/..." links only count when they aren't part of a link to another site.
            foreach ($site_relative as $from => $to) {
                if (strpos($value, $from) !== false) {
                    $value = (string) preg_replace('#(?<![A-Za-z0-9.\-_~%:\]])' . preg_quote($from, '#') . '#', addcslashes($to, '\\$'), $value);
                }
            }
        }

        $value = self::replace_resized_urls($value);

        // Exact class only: "wp-image-12" must never match inside "wp-image-123".
        $value = (string) preg_replace('/\bwp-image-' . $old_id . '(?!\d)/', 'wp-image-' . $new_id, $value);

        // [caption id="attachment_12"] keeps its link to the image.
        $value = (string) preg_replace('/(\[caption\b[^\]]*\bid=(["\']))attachment_' . $old_id . '(?!\d)/i', '${1}attachment_' . $new_id, $value);

        // [gallery ids="..."] only — other shortcodes' "ids" (e.g. WooCommerce products) are not images.
        $value = (string) preg_replace_callback('/\[gallery\b[^\]]*\]/i', static function (array $m) use ($old_id, $new_id): string {
            return (string) preg_replace_callback('/\bids=(["\'])([^"\']*)\1/', self::replace_gallery_ids_callback($old_id, $new_id), $m[0]);
        }, $value);

        // Block editor attributes, so the block still validates against its new wp-image-{id} markup.
        $value = (string) preg_replace_callback('/<!--\s+wp:(?:core\/)?(image|cover|media-text|gallery)\s+(\{.*?\})\s+(\/)?-->/s', static function (array $m) use ($old_id, $new_id): string {
            $json = (string) preg_replace('/"(id|mediaId)":' . $old_id . '(?!\d)/', '"$1":' . $new_id, $m[2]);
            $json = (string) preg_replace_callback('/"ids":\[([0-9,\s]*)\]/', static function (array $ids) use ($old_id, $new_id): string {
                $list = array_map('trim', explode(',', $ids[1]));
                $list = array_map(static function (string $id) use ($old_id, $new_id): string {
                    return $id === (string) $old_id ? (string) $new_id : $id;
                }, $list);
                return '"ids":[' . implode(',', array_values(array_unique($list))) . ']';
            }, $json);
            return str_replace($m[2], $json, $m[0]);
        }, $value);

        // Other blocks: ACF blocks keep image fields as bare IDs in their "data"; anything else is only counted.
        $value = (string) preg_replace_callback('/<!--\s+wp:([a-z0-9-]+\/)?([a-z0-9-]+)\s+(\{.*?\})\s+(\/)?-->/s', static function (array $m) use ($old_id, $new_id): string {
            if ($m[1] === '' || $m[1] === 'core/') {
                if (in_array($m[2], array('image', 'cover', 'media-text', 'gallery'), true)) {
                    return $m[0];
                }
            }
            $json = $m[1] === 'acf/' ? self::replace_in_acf_block_json($m[3], $old_id, $new_id) : $m[3];
            if ($json === $m[3] && self::$counting && self::block_json_mentions_id($m[3], $old_id)) {
                $json .= "\0"; // counted as a reference; never written
            }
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
            if (!$certain && !(self::$counting && !function_exists('acf_get_field'))) {
                continue;
            }
            $json = (string) preg_replace_callback('/("' . preg_quote($ref[1], '/') . '":)(\d+|"\d+"|\[[\d,\s"]*\])/', static function (array $v) use ($old_id, $new_id): string {
                $raw = $v[2];
                if ($raw[0] === '[') {
                    $items = array_map('trim', explode(',', trim($raw, '[]')));
                    $out = array();
                    foreach ($items as $item) {
                        $plain = trim($item, '"');
                        $item = $plain === (string) $old_id ? str_replace($plain, (string) $new_id, $item) : $item;
                        if ($item !== '' && !in_array($item, $out, true)) {
                            $out[] = $item;
                        }
                    }
                    return $v[1] . '[' . implode(',', $out) . ']';
                }
                return trim($raw, '"') === (string) $old_id ? $v[1] . str_replace((string) $old_id, (string) $new_id, $raw) : $v[0];
            }, $json);
        }

        return $json;
    }

    /** Whether a block's attributes may hold $id as an image (keys like id, mediaId, imageId, ids, image). */
    private static function block_json_mentions_id(string $json, int $id): bool
    {
        return (bool) preg_match('/"[A-Za-z0-9_]*(?:[Ii]ds?|[Ii]mage|[Mm]edia|[Pp]hoto|[Ll]ogo|[Ii]con|[Pp]oster|[Bb]ackground)[A-Za-z0-9_]*":\s*(?:"?' . $id . '"?(?![\d"])|\[[^\]]*?(?<![\d"])"?' . $id . '"?(?![\d"])[^\]]*\])/', $json);
    }

    private static function replace_csv_id_string(string $value, int $old_id, int $new_id): string
    {
        $ids = array_map('trim', explode(',', $value));
        $changed = false;

        foreach ($ids as $index => $id) {
            if ($id === (string) $old_id) {
                $ids[$index] = (string) $new_id;
                $changed = true;
            }
        }

        return $changed ? implode(',', array_values(array_unique($ids))) : $value;
    }

    private static function replace_gallery_ids_callback(int $old_id, int $new_id): callable
    {
        return static function (array $matches) use ($old_id, $new_id): string {
            $ids = array_map('trim', explode(',', $matches[2]));
            $ids = array_map(
                static function (string $id) use ($old_id, $new_id): string {
                    return $id === (string) $old_id ? (string) $new_id : $id;
                },
                $ids
            );

            return 'ids=' . $matches[1] . implode(',', array_values(array_unique($ids))) . $matches[1];
        };
    }

    /**
     * Build a strtr map covering every URL form WordPress and page builders store:
     * the full file plus all generated sizes (-WxH), in absolute, scheme-relative,
     * root-relative and JSON escaped-slash variants.
     *
     * @return array<string,string>
     */
    private static function build_url_map(int $old_id, int $new_id): array
    {
        $old_full = wp_get_attachment_url($old_id);
        // Counting only (no target yet): map every old URL to a sentinel so a change is detectable.
        $new_full = $new_id ? wp_get_attachment_url($new_id) : "\0";

        if (!$old_full || !$new_full) {
            return array();
        }

        $pairs = array();
        $pairs[$old_full] = $new_full;

        $old_meta = wp_get_attachment_metadata($old_id);
        $new_meta = $new_id ? wp_get_attachment_metadata($new_id) : array();
        $old_dir = self::url_dirname($old_full);
        $new_dir = $new_id ? self::url_dirname($new_full) : '';

        if (!empty($old_meta['sizes']) && is_array($old_meta['sizes'])) {
            foreach ($old_meta['sizes'] as $size_name => $size_data) {
                if (empty($size_data['file'])) {
                    continue;
                }
                $old_size_url = $old_dir . '/' . $size_data['file'];

                // The master's size of the same name, else the nearest size at least as big, else its full file.
                if ($new_id && !empty($new_meta['sizes'][$size_name]['file'])) {
                    $new_size_url = $new_dir . '/' . $new_meta['sizes'][$size_name]['file'];
                } elseif ($new_id) {
                    $nearest = self::nearest_size_file($new_meta, (int) ($size_data['width'] ?? 0), (int) ($size_data['height'] ?? 0));
                    $new_size_url = $nearest !== '' ? $new_dir . '/' . $nearest : $new_full;
                } else {
                    $new_size_url = $new_full;
                }

                $pairs[$old_size_url] = $new_size_url;
            }
        }

        // Large uploads are stored as "-scaled" copies; the untouched original is deleted with
        // the attachment too, so links to it must move as well.
        if (!empty($old_meta['original_image']) && is_string($old_meta['original_image'])) {
            $old_original = $old_dir . '/' . $old_meta['original_image'];
            if (!isset($pairs[$old_original])) {
                $new_original = ($new_id && !empty($new_meta['original_image']) && is_string($new_meta['original_image'])) ? $new_dir . '/' . $new_meta['original_image'] : $new_full;
                $pairs[$old_original] = $new_original;
            }
        }

        return self::expand_url_pairs($pairs, (bool) $new_id);
    }

    /**
     * Old => new URL pairs as a strtr map of every form they are stored in. With no target ($has_target
     * false, while counting) every old form maps to a sentinel, so a change is detectable.
     *
     * @param array<string,string> $pairs
     * @return array<string,string>
     */
    private static function expand_url_pairs(array $pairs, bool $has_target = true): array
    {
        // The same uploads path on another address this site has had is this site's own link.
        foreach (self::get_other_hosts() as $host) {
            foreach ($pairs as $old_url => $new_url) {
                $old_there = self::url_on_host((string) $old_url, $host);
                $new_there = $has_target ? self::url_on_host((string) $new_url, $host) : (string) $new_url;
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
                $new_variant = $has_target ? self::url_variant($new_url, $variant) : "\0";
                if ($old_variant === '' || $new_variant === '' || $old_variant === $new_variant) {
                    continue;
                }
                // Site-relative paths are marked so they're only replaced where they aren't part of another site's URL.
                $map[($variant === 'root_relative' ? "\x01" : '') . $old_variant] = $new_variant;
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

        return is_array($hosts) ? array_values(array_filter(array_map('strval', $hosts), 'strlen')) : array();
    }

    /** @return array<string,string> variant-name => url */
    private static function url_variants(string $url): array
    {
        $variants = array();
        foreach (array('as_is', 'http', 'https', 'scheme_relative', 'root_relative', 'escaped', 'esc_url') as $name) {
            $v = self::url_variant($url, $name);
            if ($v !== '') {
                $variants[$name] = $v;
            }
        }
        return $variants;
    }

    private static function url_variant(string $url, string $variant): string
    {
        switch ($variant) {
            case 'as_is':
                return $url;
            case 'http':
                return set_url_scheme($url, 'http');
            case 'https':
                return set_url_scheme($url, 'https');
            case 'scheme_relative':
                return (string) preg_replace('#^https?://#i', '//', $url);
            case 'root_relative':
                return (string) wp_make_link_relative($url);
            case 'escaped':
                return str_replace('/', '\\/', $url);
            case 'esc_url':
                return esc_url_raw($url);
        }
        return '';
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
