<?php

declare(strict_types=1);

namespace Core;

/**
 * Reads picture files with GD, safely: a file that would need too much memory to decode
 * (a decompression bomb, or just a huge scan) is refused rather than tried.
 */
final class Image
{
    private const MAX_PIXELS = 80_000_000;

    /** Whether this PHP can decode and scale pictures at all. */
    public static function available(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagecopyresampled');
    }

    /** Decode an image file, right way up; null when it can't be read or is too big to decode here. */
    public static function load(string $source, string $mime): ?\GdImage
    {
        if (!self::available()) {
            return null;
        }
        $info = @getimagesize($source);
        if ($info === false) {
            return null;
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS || !self::fitsInMemory($width, $height)) {
            return null;
        }

        $loader = match ($mime) {
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/gif' => 'imagecreatefromgif',
            'image/webp' => 'imagecreatefromwebp',
            'image/bmp' => 'imagecreatefrombmp',
            'image/avif' => 'imagecreatefromavif',
            default => null,
        };
        if ($loader === null || !function_exists($loader)) {
            return null;
        }
        $image = @$loader($source);
        if ($image === false) {
            return null;
        }

        if ($mime === 'image/jpeg') {
            $image = self::upright($image, $source);
        }

        return $image;
    }

    /** A JPEG as the camera meant it to be seen: browsers apply the EXIF orientation, GD doesn't. */
    private static function upright(\GdImage $image, string $source): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($source);
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated === false ? $image : $rotated;
    }

    /** Whether decoding a width x height image (about 5 bytes a pixel, twice over) fits in this request's memory. */
    private static function fitsInMemory(int $width, int $height): bool
    {
        $limit = self::memoryLimit();
        if ($limit < 0) {
            return true;
        }

        return $width * $height * 10 < $limit - memory_get_usage();
    }

    private static function memoryLimit(): int
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
