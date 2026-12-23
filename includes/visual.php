<?php
/**
 * The distance between two visual fingerprints, for grouping similar images. Making the fingerprints moved
 * to the shared fingerprint code in 1.3.0 (includes/fingerprints.php).
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Visual
{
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
