<?php
/**
 * Visual fingerprints: reading an image with GD or Imagick, the difference hash and colour signature
 * made from it, and the distance between two fingerprints.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Visual
{
    /**
     * The file to fingerprint: the smallest generated size with the original's aspect ratio
     * (never a cropped thumbnail, which would hash a different picture), else the full file.
     */
    private static function visual_source_file(int $attachment_id, string &$reason = ''): string
    {
        $file = (string) get_attached_file($attachment_id);
        if ($file === '' || !is_readable($file)) {
            $reason = 'missing';
            return '';
        }

        $meta = wp_get_attachment_metadata($attachment_id);
        if (!empty($meta['width']) && !empty($meta['height']) && !empty($meta['sizes']) && is_array($meta['sizes'])) {
            $ratio = $meta['width'] / $meta['height'];
            $best = null;
            foreach ($meta['sizes'] as $size) {
                if (empty($size['file']) || empty($size['width']) || empty($size['height']) || $size['width'] < 64) {
                    continue;
                }
                if (abs(($size['width'] / $size['height']) - $ratio) > $ratio * 0.02) {
                    continue;
                }
                if ($best === null || $size['width'] < $best['width']) {
                    $best = $size;
                }
            }
            if ($best !== null) {
                $candidate = path_join(dirname($file), wp_basename($best['file']));
                if (is_readable($candidate)) {
                    return $candidate;
                }
            }
        }

        // No usable generated size (often no metadata at all): hash the file itself. Imagick can
        // shrink very large images while decoding, so only GD-only servers have to skip them.
        $dims = @getimagesize($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable/unsupported files simply aren't hashed
        if (is_array($dims) && ((int) $dims[0] * (int) $dims[1]) > self::MAX_VISUAL_PIXELS && !class_exists('Imagick')) {
            $reason = 'toolarge';
            return '';
        }

        return $file;
    }

    /**
     * A visual fingerprint: the dHash (64 bits as hex), plus how much detail the image has and its
     * rough colours, so flat logos and icons that hash alike can be told apart.
     *
     * @return array{hash:string,info:string}|null
     */
    private static function create_visual_fingerprint(string $file, string &$reason = ''): ?array
    {
        $grids = self::read_pixel_grids($file, $reason);
        if ($grids === null) {
            return null;
        }

        return array(
            'hash' => self::dhash_from_grid($grids['dhash']),
            'info' => self::detail_score($grids['stats']) . '|' . self::colour_signature($grids['stats']) . '|' . $grids['ratio'],
        );
    }

    /**
     * Decode the image once, with GD where it can, otherwise Imagick, and return two small RGB grids:
     * 9x8 for the dHash and 16x16 for the detail and colour measures.
     *
     * @return array{dhash:array<int,array<int,int[]>>,stats:array<int,array<int,int[]>>,ratio:int}|null
     */
    private static function read_pixel_grids(string $file, string &$reason = ''): ?array
    {
        $type = wp_check_filetype($file);
        $mime = isset($type['type']) ? (string) $type['type'] : '';
        if ($mime === '' || strpos($mime, 'image/') !== 0 || $mime === 'image/svg+xml') {
            $reason = 'unsupported';
            return null;
        }

        $dims = @getimagesize($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable/unsupported files simply aren't hashed
        $pixels = is_array($dims) ? (int) $dims[0] * (int) $dims[1] : 0;

        if ($pixels <= self::MAX_VISUAL_PIXELS) {
            $source = self::create_image_resource($file, $mime);
            if ($source) {
                return array('dhash' => self::gd_grid($source, 9, 8), 'stats' => self::gd_grid($source, 16, 16), 'ratio' => self::ratio(imagesx($source), imagesy($source)));
            }
        }

        if (class_exists('Imagick')) {
            try {
                $image = new Imagick();
                $image->setOption('jpeg:size', '256x256'); // let libjpeg decode at a fraction of the size
                $image->readImage($file . '[0]');
                $image->setImageColorspace(Imagick::COLORSPACE_SRGB);
                $grids = array('dhash' => self::imagick_grid($image, 9, 8), 'stats' => self::imagick_grid($image, 16, 16), 'ratio' => self::ratio($image->getImageWidth(), $image->getImageHeight()));
                $image->clear();
                return $grids;
            } catch (Exception $e) {
                $reason = $pixels > self::MAX_VISUAL_PIXELS ? 'toolarge' : 'corrupt';
                return null;
            }
        }

        if ($pixels > self::MAX_VISUAL_PIXELS) {
            $reason = 'toolarge';
        } elseif (!function_exists('imagecreatetruecolor') || !self::gd_supports($mime)) {
            $reason = 'unsupported';
        } else {
            $reason = 'corrupt';
        }
        return null;
    }

    /** Width / height x1000. */
    private static function ratio(int $width, int $height): int
    {
        return $height > 0 ? (int) round($width / $height * 1000) : 0;
    }

    private static function gd_supports(string $mime): bool
    {
        $readers = array(
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/gif' => 'imagecreatefromgif',
            'image/webp' => 'imagecreatefromwebp',
            'image/avif' => 'imagecreatefromavif',
            'image/bmp' => 'imagecreatefrombmp',
        );
        return isset($readers[$mime]) && function_exists($readers[$mime]);
    }

    private static function create_image_resource(string $file, string $mime)
    {
        if (!function_exists('imagecreatetruecolor') || !self::gd_supports($mime)) {
            return null;
        }

        // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- corrupt/unsupported files return false; GD's warning adds nothing.
        switch ($mime) {
            case 'image/jpeg':
                return @imagecreatefromjpeg($file);
            case 'image/png':
                return @imagecreatefrompng($file);
            case 'image/gif':
                return @imagecreatefromgif($file);
            case 'image/webp':
                return @imagecreatefromwebp($file);
            case 'image/avif':
                return @imagecreatefromavif($file);
            case 'image/bmp':
                return @imagecreatefrombmp($file);
        }
        // phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged

        return null;
    }

    /** @return array<int,array<int,int[]>> rows of [r, g, b] */
    private static function gd_grid($source, int $width, int $height): array
    {
        $small = imagecreatetruecolor($width, $height);
        // Transparent areas count as white, the way most images with transparency are shown.
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        $grid = array();
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $grid[$y][$x] = array(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
            }
        }

        return $grid;
    }

    /** @return array<int,array<int,int[]>> rows of [r, g, b] */
    private static function imagick_grid(Imagick $image, int $width, int $height): array
    {
        $copy = clone $image;
        $copy->setImageBackgroundColor('white');
        $copy = $copy->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
        $copy->resizeImage($width, $height, Imagick::FILTER_BOX, 1, false); // box averaging, like GD's resample
        $flat = $copy->exportImagePixels(0, 0, $width, $height, 'RGB', Imagick::PIXEL_CHAR);
        $copy->clear();

        $grid = array();
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $i = ($y * $width + $x) * 3;
                $grid[$y][$x] = array((int) $flat[$i], (int) $flat[$i + 1], (int) $flat[$i + 2]);
            }
        }

        return $grid;
    }

    /** @param array<int,array<int,int[]>> $grid 9x8 */
    private static function dhash_from_grid(array $grid): string
    {
        $bits = '';
        foreach ($grid as $row) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= self::brightness($row[$x]) > self::brightness($row[$x + 1]) ? '1' : '0';
            }
        }
        return self::binary_string_to_hex($bits);
    }

    /** @param int[] $rgb */
    private static function brightness(array $rgb): int
    {
        return (int) round(($rgb[0] * 0.299) + ($rgb[1] * 0.587) + ($rgb[2] * 0.114));
    }

    /**
     * Shannon entropy of the greyscale histogram (16 bins), x100. Photos score around 300–400;
     * a logo on a plain background, an icon or a flat illustration scores well under 200.
     *
     * @param array<int,array<int,int[]>> $grid
     */
    private static function detail_score(array $grid): int
    {
        $bins = array_fill(0, 16, 0);
        $total = 0;
        foreach ($grid as $row) {
            foreach ($row as $rgb) {
                $bins[min(15, intdiv(self::brightness($rgb), 16))]++;
                $total++;
            }
        }

        $entropy = 0.0;
        foreach ($bins as $count) {
            if ($count > 0) {
                $p = $count / $total;
                $entropy -= $p * log($p, 2);
            }
        }

        return (int) round($entropy * 100);
    }

    /**
     * Rough colours: the average colour of each quarter of the image, plus the average colour of its
     * foreground (pixels that stand out from the background, judged by the corners). The foreground
     * matters for logos and icons, where a small shape on white barely changes the quarter averages.
     * 15 colour channels, 2 hex digits each.
     *
     * @param array<int,array<int,int[]>> $grid
     */
    private static function colour_signature(array $grid): string
    {
        $height = count($grid);
        $width = count($grid[0]);
        $channels = array();

        foreach (array(array(0, 0), array(1, 0), array(0, 1), array(1, 1)) as $quarter) {
            $pixels = array();
            for ($y = $quarter[1] * intdiv($height, 2), $ye = $y + intdiv($height, 2); $y < $ye; $y++) {
                for ($x = $quarter[0] * intdiv($width, 2), $xe = $x + intdiv($width, 2); $x < $xe; $x++) {
                    $pixels[] = $grid[$y][$x];
                }
            }
            $channels = array_merge($channels, self::average_colour($pixels));
        }

        $corners = array($grid[0][0], $grid[0][$width - 1], $grid[$height - 1][0], $grid[$height - 1][$width - 1]);
        $background = self::brightness(self::average_colour($corners));
        $foreground = array();
        foreach ($grid as $row) {
            foreach ($row as $rgb) {
                if (abs(self::brightness($rgb) - $background) > 32) {
                    $foreground[] = $rgb;
                }
            }
        }
        $channels = array_merge($channels, $foreground ? self::average_colour($foreground) : self::average_colour($corners));

        $signature = '';
        foreach ($channels as $channel) {
            $signature .= sprintf('%02x', $channel);
        }
        return $signature;
    }

    /**
     * @param int[][] $pixels
     * @return int[]
     */
    private static function average_colour(array $pixels): array
    {
        $sum = array(0, 0, 0);
        foreach ($pixels as $rgb) {
            $sum[0] += $rgb[0];
            $sum[1] += $rgb[1];
            $sum[2] += $rgb[2];
        }
        $n = max(1, count($pixels));
        return array((int) round($sum[0] / $n), (int) round($sum[1] / $n), (int) round($sum[2] / $n));
    }

    /** Sum of per-channel differences between two colour signatures (0 = same colours). */
    private static function colour_distance(string $a, string $b): int
    {
        if (strlen($a) !== 30 || strlen($b) !== 30) {
            return 0;
        }
        $distance = 0;
        for ($i = 0; $i < 30; $i += 2) {
            $distance += abs(hexdec(substr($a, $i, 2)) - hexdec(substr($b, $i, 2)));
        }
        return $distance;
    }

    private static function binary_string_to_hex(string $bits): string
    {
        $hex = '';
        foreach (str_split($bits, 4) as $chunk) {
            $hex .= dechex(bindec(str_pad($chunk, 4, '0')));
        }
        return $hex;
    }

    /** @return int[] */
    private static function hash_nibbles(string $hash): array
    {
        $nibbles = array();
        $len = strlen($hash);
        for ($i = 0; $i < $len; $i++) {
            $nibbles[] = hexdec($hash[$i]);
        }
        return $nibbles;
    }

    /** Hamming distance over precomputed nibble arrays, with early exit past the threshold. */
    private static function nibble_distance(array $a, array $b, int $ceiling): int
    {
        static $lookup = array(0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4);

        $len_a = count($a);
        $len_b = count($b);
        $len = min($len_a, $len_b);
        $distance = abs($len_a - $len_b) * 4;

        for ($i = 0; $i < $len; $i++) {
            $distance += $lookup[$a[$i] ^ $b[$i]];
            if ($distance > $ceiling) {
                return $distance;
            }
        }

        return $distance;
    }

    private static function hamming_distance(string $hash_a, string $hash_b): int
    {
        return self::nibble_distance(self::hash_nibbles($hash_a), self::hash_nibbles($hash_b), PHP_INT_MAX);
    }
}
