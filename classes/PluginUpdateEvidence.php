<?php

namespace Furui;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * File hashes from the package WordPress actually passed to its installer.
 */
final class PluginUpdateEvidence
{
    private const OPTION_PREFIX = 'furui_update_evidence_';
    private const MAX_AGE = 172800;
    private const MAX_FILES = 5000;
    private const MAX_BYTES = 134217728;

    private static $pending = [];

    public static function capture($source, $workingDirectory, $upgrader, array $context)
    {
        global $wp_filesystem;

        $plugin = $context['plugin'] ?? '';
        if (
            ! ($upgrader instanceof \Plugin_Upgrader) ||
            ($context['action'] ?? 'update') !== 'update' ||
            ! is_string($source) ||
            ! is_string($plugin) ||
            ! preg_match('~^([^/\\\\]+)/(?:[^/\\\\]+/)*[^/\\\\]+\.php$~D', $plugin, $matches) ||
            in_array($matches[1], ['.', '..'], true)
        ) {
            return $source;
        }

        unset(self::$pending[$plugin]);

        $slug = $matches[1];
        $option = self::optionName($slug);
        // A failed or unverified replacement invalidates an earlier update's evidence.
        delete_option($option);
        delete_transient($option);

        $destination = trailingslashit(WP_PLUGIN_DIR) . $slug;
        if (
            ! ($wp_filesystem instanceof \WP_Filesystem_Direct) ||
            ! is_string($workingDirectory) ||
            strpos($source, trailingslashit($workingDirectory)) !== 0 ||
            basename(rtrim($source, '/')) !== $slug ||
            ! is_file(trailingslashit(WP_PLUGIN_DIR) . $plugin)
        ) {
            return $source;
        }

        $before = self::manifest($destination);
        $after = self::manifest(rtrim($source, '/'));
        $entry = substr($plugin, strlen($slug) + 1);
        if ($before === null || $after === null || ! isset($after[$entry])) {
            return $source;
        }

        self::$pending[$plugin] = [
            'destination' => $destination,
            'after' => $after,
            'removed' => array_diff_key($before, $after),
        ];
        return $source;
    }

    public static function recordResult($result, array $context)
    {
        $plugin = $context['plugin'] ?? '';
        if (! is_string($plugin) || ! isset(self::$pending[$plugin])) {
            return $result;
        }

        $evidence = self::$pending[$plugin];
        unset(self::$pending[$plugin]);
        if (! is_array($result) || rtrim($result['destination'] ?? '', '/') !== $evidence['destination']) {
            return $result;
        }

        $evidence['time'] = time();
        set_transient(self::optionName(basename($evidence['destination'])), $evidence, self::MAX_AGE);
        return $result;
    }

    public static function forChange(string $path, ?array $before, ?array $after, int $snapshotTime): bool
    {
        $root = trailingslashit(WP_PLUGIN_DIR);
        if (strpos($path, $root) !== 0) {
            return false;
        }

        $parts = explode('/', substr($path, strlen($root)), 2);
        if (count($parts) !== 2 || $parts[1] === '' || substr($path, -1) === '/') {
            return false;
        }

        [$slug, $relative] = $parts;
        $option = self::optionName($slug);
        $evidence = get_transient($option);
        if (! is_array($evidence)) {
            return false;
        }
        if (($evidence['time'] ?? 0) < time() - self::MAX_AGE) {
            delete_transient($option);
            return false;
        }
        if ($evidence['time'] <= $snapshotTime || $evidence['destination'] !== $root . $slug) {
            return false;
        }

        if ($after === null) {
            return ($before['type'] ?? '') === 'file'
                && ! file_exists($path)
                && ! is_link($path)
                && isset($before['hash'], $evidence['removed'][$relative])
                && hash_equals($evidence['removed'][$relative], $before['hash']);
        }

        if (
            ($after['type'] ?? '') !== 'file' ||
            ($before !== null && ($before['type'] ?? '') !== 'file') ||
            ! isset($evidence['after'][$relative]) ||
            realpath($path) !== $path
        ) {
            return false;
        }

        if (! isset($after['hash']) && ($after['size'] ?? PHP_INT_MAX) > self::MAX_BYTES) {
            return false;
        }
        $hash = $after['hash'] ?? @hash_file('sha256', $path);
        return is_string($hash) && hash_equals($evidence['after'][$relative], $hash);
    }

    public static function migrateLegacyEvidence(): void
    {
        global $wpdb;

        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(self::OPTION_PREFIX) . '%'
        ));
        foreach ($names as $name) {
            if (!preg_match('/^' . self::OPTION_PREFIX . '[a-f0-9]{64}$/D', $name)) continue;
            $evidence = get_option($name);
            $remaining = is_array($evidence) ? (int) ($evidence['time'] ?? 0) + self::MAX_AGE - time() : 0;
            if ($remaining <= 0 || get_transient($name) !== false || set_transient($name, $evidence, $remaining)) {
                delete_option($name);
            }
        }
    }

    private static function optionName(string $slug): string
    {
        return self::OPTION_PREFIX . hash('sha256', $slug);
    }

    private static function manifest(string $directory): ?array
    {
        if (realpath($directory) !== $directory || ! is_dir($directory)) {
            return null;
        }

        $files = [];
        $bytes = 0;
        $entries = 0;
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $file) {
                if (++$entries > self::MAX_FILES || $file->isLink()) {
                    return null;
                }
                if ($file->isDir()) {
                    continue;
                }
                if (! $file->isFile() || ($bytes += $file->getSize()) > self::MAX_BYTES) {
                    return null;
                }
                $path = $file->getPathname();
                $hash = @hash_file('sha256', $path);
                if (! is_string($hash)) {
                    return null;
                }
                $files[substr($path, strlen($directory) + 1)] = $hash;
            }
        } catch (RuntimeException $exception) {
            return null;
        }
        return $files;
    }
}
