<?php
/**
 * Site Health: which image library is available, and whether scans can run.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Health
{
    /** "Imagick", "GD" or "none": what similar-image scans can use. */
    public static function image_library(): string
    {
        if (extension_loaded('imagick') && class_exists('Imagick')) {
            return 'Imagick';
        }
        return function_exists('imagecreatefromstring') ? 'GD' : 'none';
    }

    public static function site_health_tests(array $tests): array
    {
        $tests['direct']['honeill_mdm'] = array(
            'label' => __('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            'test' => array(__CLASS__, 'site_health'),
        );
        return $tests;
    }

    /** @return array<string,mixed> */
    public static function site_health(): array
    {
        $result = array(
            'label' => __('Honeill Media Duplicate Manager can scan your media library', 'honeill-media-duplicate-manager'),
            'status' => 'good',
            'badge' => array('label' => __('Media', 'honeill-media-duplicate-manager'), 'color' => 'blue'),
            /* translators: %s: Imagick or GD. */
            'description' => '<p>' . esc_html(sprintf(__('Exact and similar-image scans both work. Similar images are compared with %s.', 'honeill-media-duplicate-manager'), self::image_library())) . '</p>',
            'actions' => '<p><a href="' . esc_url(self::admin_url('overview')) . '">' . esc_html__('Open Media Duplicate Manager', 'honeill-media-duplicate-manager') . '</a></p>',
            'test' => 'honeill_mdm',
        );
        $errors = Honeill_MDM_Logger::count_since(Honeill_MDM_Logger::ERROR, time() - DAY_IN_SECONDS);
        if (self::image_library() === 'none') {
            $result['status'] = 'recommended';
            $result['label'] = __('Honeill Media Duplicate Manager can\'t find similar images on this server', 'honeill-media-duplicate-manager');
            $result['description'] = '<p>' . esc_html__('Neither the GD nor the Imagick PHP extension is available, so similar-image scans skip every image. Exact-duplicate scans still work. Ask your host to enable GD or Imagick.', 'honeill-media-duplicate-manager') . '</p>';
        } elseif ($errors > 0) {
            $result['status'] = 'recommended';
            /* translators: %d: number of errors. */
            $result['label'] = sprintf(_n('Media Duplicate Manager hit %d problem in the last 24 hours', 'Media Duplicate Manager hit %d problems in the last 24 hours', $errors, 'honeill-media-duplicate-manager'), $errors);
            $result['description'] = '<p>' . esc_html__('The Diagnostics tab explains what happened and what to do.', 'honeill-media-duplicate-manager') . '</p>';
            $result['actions'] = '<p><a href="' . esc_url(self::admin_url('diagnostics')) . '">' . esc_html__('Open Diagnostics', 'honeill-media-duplicate-manager') . '</a></p>';
        }
        return $result;
    }
}
