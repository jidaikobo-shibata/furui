<?php

namespace Furui;

/**
 * Evidence for new image files recorded by the WordPress media pipeline.
 */
final class MediaUploadEvidence
{
    private const MAX_BYTES = 33554432;
    private const LIFETIME = 172800;
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];

    private static $uploads = [];
    private static $metadata = [];

    public static function captureUpload($result)
    {
        if (is_array($result) && isset($result['file']) && is_string($result['file'])) {
            $hash = self::imageHash($result['file']);
            if ($hash !== null) {
                self::$uploads[$result['file']] = $hash;
            }
        }

        return $result;
    }

    public static function recordAttachment(int $attachmentId): void
    {
        $path = get_attached_file($attachmentId, true);
        if (is_string($path) && isset(self::$uploads[$path]) && wp_attachment_is_image($attachmentId)) {
            self::save($path, self::$uploads[$path]);
            unset(self::$uploads[$path]);
        }
    }

    public static function captureMetadata($metadata, int $attachmentId)
    {
        unset(self::$metadata[$attachmentId]);
        if (! is_array($metadata) || ! wp_attachment_is_image($attachmentId)) {
            return $metadata;
        }

        $base = self::uploadBase();
        $file = $metadata['file'] ?? null;
        if ($base === null || ! is_string($file) || get_attached_file($attachmentId, true) !== $base . $file) {
            return $metadata;
        }

        $previous = wp_get_attachment_metadata($attachmentId, true);
        $paths = array_diff_key(self::derivedPaths($metadata), self::derivedPaths((array) $previous));
        $hashes = [];
        foreach (array_keys($paths) as $relative) {
            $path = $base . $relative;
            $hash = self::imageHash($path);
            if ($hash !== null) {
                $hashes[$path] = $hash;
            }
        }
        if ($hashes) {
            self::$metadata[$attachmentId] = ['value' => $metadata, 'hashes' => $hashes];
        }

        return $metadata;
    }

    public static function recordMetadata(int $metaId, int $attachmentId, string $key, $value): void
    {
        if ($key !== '_wp_attachment_metadata' || ! isset(self::$metadata[$attachmentId])) {
            return;
        }

        $entry = self::$metadata[$attachmentId];
        unset(self::$metadata[$attachmentId]);
        if ($value === $entry['value']) {
            foreach ($entry['hashes'] as $path => $hash) {
                self::save($path, $hash);
            }
        }
    }

    public static function matchesAddition(string $path, array $file, int $snapshotTime): bool
    {
        $base = self::uploadBase();
        if (
            $base === null ||
            strpos($path, $base) !== 0 ||
            ($file['type'] ?? '') !== 'file' ||
            self::expectedType($path) === null
        ) {
            return false;
        }

        $evidence = get_transient(self::key($path));
        if (! is_array($evidence) || ! is_string($evidence['hash'] ?? null) || ($evidence['time'] ?? 0) <= $snapshotTime) {
            return false;
        }

        $actual = self::imageHash($path);
        return $actual !== null && hash_equals($evidence['hash'], $actual);
    }

    private static function derivedPaths(array $metadata): array
    {
        $file = $metadata['file'] ?? null;
        if (! is_string($file) || $file === '' || validate_file($file) !== 0 || $file[0] === '/') {
            return [];
        }

        $directory = dirname($file);
        $prefix = $directory === '.' ? '' : $directory . '/';
        $paths = [];
        foreach ((array) ($metadata['sizes'] ?? []) as $size) {
            $name = $size['file'] ?? null;
            if (is_string($name) && $name !== '' && $name !== wp_basename($file) && wp_basename($name) === $name) {
                $paths[$prefix . $name] = true;
            }
        }

        // A scaled original is a separate file, recorded alongside the original name.
        $original = $metadata['original_image'] ?? null;
        if (is_string($original) && $original !== '' && wp_basename($original) === $original && $original !== wp_basename($file)) {
            $paths[$file] = true;
        }
        return $paths;
    }

    private static function uploadBase(): ?string
    {
        $upload = wp_get_upload_dir();
        return empty($upload['error']) && ! empty($upload['basedir']) ? trailingslashit($upload['basedir']) : null;
    }

    private static function expectedType(string $path): ?string
    {
        if (preg_match('/\.(?:php[0-9]*|phtml|phar|cgi|pl|asp[x]?|shtml)(?:\.|$)/i', wp_basename($path))) {
            return null;
        }

        $type = wp_check_filetype($path)['type'];
        return in_array($type, self::IMAGE_TYPES, true) ? $type : null;
    }

    private static function imageHash(string $path): ?string
    {
        $base = self::uploadBase();
        $expected = self::expectedType($path);
        if ($base === null || strpos($path, $base) !== 0 || $expected === null || realpath($path) !== $path || ! is_file($path)) {
            return null;
        }

        $size = @filesize($path);
        if ($size === false || $size > self::MAX_BYTES || wp_get_image_mime($path) !== $expected) {
            return null;
        }

        $hash = @hash_file('sha256', $path);
        return is_string($hash) ? $hash : null;
    }

    private static function key(string $path): string
    {
        return 'furui_media_' . hash('sha256', $path);
    }

    private static function save(string $path, string $hash): void
    {
        set_transient(self::key($path), ['time' => microtime(true), 'hash' => $hash], self::LIFETIME);
    }
}
