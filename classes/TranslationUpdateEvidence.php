<?php

namespace Furui;

/**
 * Hashes the plugin translation files WordPress selected for installation.
 */
final class TranslationUpdateEvidence
{
    private const MAX_BYTES = 16777216;
    private const MAX_FILES = 256;
    private const LIFETIME = 172800;

    private static $pending = [];

    public static function prepare(array $options): array
    {
        $context = $options['hook_extra'] ?? [];
        if (self::packagePrefix($context) !== null && rtrim($options['destination'] ?? '', '/') === self::destination()) {
            self::$pending = [];
            // Language_Pack_Upgrader clears the source-selection filters before running its packages.
            add_filter('upgrader_source_selection', [self::class, 'capture'], PHP_INT_MAX, 4);
        }
        return $options;
    }

    public static function capture($source, $workingDirectory, $upgrader, array $context)
    {
        global $wp_filesystem;

        $prefix = self::packagePrefix($context);
        if (
            $prefix === null ||
            ! ($upgrader instanceof \Language_Pack_Upgrader) ||
            ! ($wp_filesystem instanceof \WP_Filesystem_Direct) ||
            ! is_string($source) ||
            ! is_string($workingDirectory)
        ) {
            return $source;
        }

        $directory = rtrim($source, '/');
        $workingDirectory = rtrim($workingDirectory, '/');
        if (
            realpath($directory) !== $directory ||
            ($directory !== $workingDirectory && strpos($directory, $workingDirectory . '/') !== 0)
        ) {
            return $source;
        }

        $entries = @scandir($directory);
        if ($entries === false || count($entries) > self::MAX_FILES + 2) {
            return $source;
        }

        $hashes = [];
        $bytes = 0;
        $pattern = '/^' . preg_quote($prefix, '/') . '(?:\.(?:l10n\.php|mo|po)|-[a-f0-9]{32}\.json)$/D';
        foreach ($entries as $name) {
            if (! preg_match($pattern, $name)) {
                continue;
            }
            $path = $directory . '/' . $name;
            $size = self::fileSize($path);
            if ($size === null || ($bytes += $size) > self::MAX_BYTES) {
                return $source;
            }
            $hash = @hash_file('sha256', $path);
            if (! is_string($hash)) {
                return $source;
            }
            $hashes[self::destination() . '/' . $name] = $hash;
        }

        self::$pending[$prefix] = $hashes;
        return $source;
    }

    public static function recordResult($result, array $context)
    {
        $prefix = self::packagePrefix($context);
        if ($prefix === null || ! isset(self::$pending[$prefix])) {
            return $result;
        }

        $hashes = self::$pending[$prefix];
        unset(self::$pending[$prefix]);
        if (
            is_array($result) &&
            rtrim($result['destination'] ?? '', '/') === self::destination() &&
            rtrim($result['remote_destination'] ?? '', '/') === self::destination()
        ) {
            $time = microtime(true);
            foreach ($hashes as $path => $hash) {
                set_transient(self::key($path), ['hash' => $hash, 'time' => $time], self::LIFETIME);
            }
        }
        return $result;
    }

    public static function matchesFile(string $path, array $file, int $snapshotTime): bool
    {
        if ($file['type'] !== 'file' || dirname($path) !== self::destination()) {
            return false;
        }

        $evidence = get_transient(self::key($path));
        if (
            ! is_array($evidence) ||
            ! is_string($evidence['hash'] ?? null) ||
            ($evidence['time'] ?? 0) <= $snapshotTime
        ) {
            return false;
        }

        $size = self::fileSize($path);
        if ($size === null || $size > self::MAX_BYTES) {
            return false;
        }

        $hash = $file['hash'] ?? @hash_file('sha256', $path);
        return is_string($hash) && hash_equals($evidence['hash'], $hash);
    }

    private static function packagePrefix(array $context): ?string
    {
        $update = $context['language_update'] ?? null;
        if (
            ($context['language_update_type'] ?? '') !== 'plugin' ||
            ! is_object($update) ||
            ($update->type ?? '') !== 'plugin' ||
            ! is_string($update->slug ?? null) ||
            ! is_string($update->language ?? null) ||
            ! preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $update->slug) ||
            ! preg_match('/^[a-zA-Z0-9_-]+$/D', $update->language)
        ) {
            return null;
        }

        return $update->slug . '-' . $update->language;
    }

    private static function destination(): string
    {
        return trailingslashit(WP_LANG_DIR) . 'plugins';
    }

    private static function fileSize(string $path): ?int
    {
        if (realpath($path) !== $path || ! is_file($path)) {
            return null;
        }
        $size = @filesize($path);
        return $size === false ? null : $size;
    }

    private static function key(string $path): string
    {
        return 'furui_translation_' . hash('sha256', $path);
    }
}
