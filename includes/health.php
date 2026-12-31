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
            'label' => __('HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            'test' => array(__CLASS__, 'site_health'),
        );
        return $tests;
    }

    /** @return array<string,mixed> */
    public static function site_health(): array
    {
        $result = array(
            'label' => __('HONeill Media Duplicate Manager can scan your media library', 'honeill-media-duplicate-manager'),
            'status' => 'good',
            'badge' => array('label' => __('HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager'), 'color' => 'blue'),
            /* translators: %s: Imagick or GD. */
            'description' => '<p>' . esc_html(sprintf(__('Exact and similar-image scans both work. Similar images are compared with %s.', 'honeill-media-duplicate-manager'), self::image_library())) . '</p>',
            'actions' => '<p><a href="' . esc_url(self::admin_url('overview')) . '">' . esc_html__('Open HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager') . '</a></p>',
            'test' => 'honeill_mdm',
        );
        if (!self::log_ready()) {
            $result['status'] = 'critical';
            $result['label'] = __('HONeill Media Duplicate Manager can\'t work: its database tables are missing', 'honeill-media-duplicate-manager');
            $result['description'] = '<p>' . esc_html(self::no_tables_text()) . '</p>';
        } elseif (self::image_library() === 'none') {
            $result['status'] = 'recommended';
            $result['label'] = __('HONeill Media Duplicate Manager can\'t find similar images on this server', 'honeill-media-duplicate-manager');
            $result['description'] = '<p>' . esc_html__('Neither the GD nor the Imagick PHP extension is available, so similar-image scans skip every image. Exact-duplicate scans still work. Ask your host to enable GD or Imagick.', 'honeill-media-duplicate-manager') . '</p>';
        }
        return Honeill_MDM_Logger::health($result, self::admin_url('diagnostics'));
    }
}
