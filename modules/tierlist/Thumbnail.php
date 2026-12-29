<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\Upload;

/**
 * Small preview images of a user's uploads, so the editor's grids don't load every
 * full-size file. A thumbnail lives in `<user upload dir>/thumbs/<stored name without
 * extension>.webp` (or `.jpg` when GD has no WebP, and for video frames).
 *
 * Images are scaled with GD, videos get one frame from `ffmpeg` when it is installed.
 * Everything here is best effort: with no GD, no ffmpeg or a file that can't be read,
 * make() answers null and the page shows the original instead. A thumbnail is made at
 * upload time (within a time budget) and, for anything without one, the first time it
 * is asked for (Controller::thumb), so older uploads get theirs too.
 */
final class Thumbnail
{
    public const SIZE = 360;               // longest side, in pixels
    public const PREVIEW_SIZE = [1200, 630]; // the shape link previews use
    private const MAX_PIXELS = 80_000_000; // refuse to decode anything bigger (decompression bombs)
    private const FFMPEG_SECONDS = 20;

    public static function dir(int $userId): string
    {
        return Store::uploadDir($userId) . '/thumbs';
    }

    /** The existing thumbnail of a stored file, or null. */
    public static function find(int $userId, string $stored): ?string
    {
        foreach (['webp', 'jpg'] as $ext) {
            $path = self::dir($userId) . '/' . self::base($stored) . '.' . $ext;
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Remove a stored file's thumbnail and link preview, if it has them. */
    public static function delete(int $userId, string $stored): void
    {
        foreach (['webp', 'jpg'] as $ext) {
            $path = self::dir($userId) . '/' . self::base($stored) . '.' . $ext;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @unlink(self::previewPath($userId, $stored));
    }

    /** Make (or return) the thumbnail of a stored file. Null when it can't be made. */
    public static function make(int $userId, string $stored): ?string
    {
        $existing = self::find($userId, $stored);
        if ($existing !== null) {
            return $existing;
        }

        $source = Store::uploadDir($userId) . '/' . basename($stored);
        $mime = is_file($source) ? Upload::detectType($source) : null;
        if ($mime === null) {
            return null;
        }

        $dir = self::dir($userId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            return null;
        }

        try {
            if (str_starts_with($mime, 'image/')) {
                return self::fromImage($source, $mime, $dir . '/' . self::base($stored));
            }
            if (str_starts_with($mime, 'video/')) {
                return self::fromVideo($source, $dir . '/' . self::base($stored));
            }
        } catch (\Throwable $e) {
            // A thumbnail is a convenience: never let it break an upload or a page
            AuditLog::info('Thumbnail failed for ' . basename($stored) . ': ' . $e->getMessage());
        }

        return null;
    }

    public static function mime(string $thumbPath): string
    {
        return str_ends_with($thumbPath, '.webp') ? 'image/webp' : 'image/jpeg';
    }

    public static function canMakeImages(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagecopyresampled');
    }

    /** Path of the ffmpeg program, or null when it isn't installed or can't be run from here. */
    public static function ffmpeg(): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/opt/homebrew/bin/ffmpeg'] as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    // ---- Images ----

    private static function fromImage(string $source, string $mime, string $base): ?string
    {
        $image = self::load($source, $mime);
        if ($image === null) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, self::SIZE / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $thumb = imagecreatetruecolor($newWidth, $newHeight);
        $webp = function_exists('imagewebp');
        if ($webp) {
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            imagefill($thumb, 0, 0, (int) imagecolorallocatealpha($thumb, 0, 0, 0, 127));
        } else {
            imagefill($thumb, 0, 0, (int) imagecolorallocate($thumb, 255, 255, 255));
        }
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $path = $base . ($webp ? '.webp' : '.jpg');
        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok = $webp ? imagewebp($thumb, $temp, 80) : imagejpeg($thumb, $temp, 82);

        return self::publish($ok, $temp, $path);
    }

    /** Decode an image file, right way up; null when it can't be read or is too big to decode here. */
    private static function load(string $source, string $mime): ?\GdImage
    {
        if (!self::canMakeImages()) {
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

    /**
     * The picture chat apps show for a shared list: the whole item on a wide JPEG, over a dimmed,
     * blurred copy of itself. A video uses its thumbnail's frame. Kept next to the thumbnails.
     * Null when it can't be made.
     */
    public static function preview(int $userId, string $stored): ?string
    {
        $path = self::previewPath($userId, $stored);
        if (is_file($path)) {
            return $path;
        }
        $thumb = self::make($userId, $stored);   // also makes the folder
        if ($thumb === null) {
            return null;
        }
        $source = Store::isVideo($stored) ? $thumb : Store::uploadDir($userId) . '/' . basename($stored);
        $mime = Upload::detectType($source);
        $image = $mime === null ? null : self::load($source, $mime);
        if ($image === null) {
            return null;
        }

        [$w, $h] = [imagesx($image), imagesy($image)];
        [$outW, $outH] = self::PREVIEW_SIZE;
        $out = imagecreatetruecolor($outW, $outH);

        // Backdrop: the middle of the item shrunk to a few pixels and stretched to fill the frame
        $crop = min($w / $outW, $h / $outH);
        [$cropW, $cropH] = [max(1, (int) ($outW * $crop)), max(1, (int) ($outH * $crop))];
        $tiny = imagecreatetruecolor(24, 13);
        imagecopyresampled($tiny, $image, 0, 0, intdiv($w - $cropW, 2), intdiv($h - $cropH, 2), 24, 13, $cropW, $cropH);
        // imagescale() smooths when enlarging; imagecopyresampled() leaves blocks
        $backdrop = imagescale($tiny, $outW, $outH, IMG_BILINEAR_FIXED);
        if ($backdrop !== false) {
            imagecopy($out, $backdrop, 0, 0, 0, 0, $outW, $outH);
        }
        imagefilledrectangle($out, 0, 0, $outW, $outH, (int) imagecolorallocatealpha($out, 0, 0, 0, 50));

        $scale = min($outW / $w, $outH / $h);
        [$fitW, $fitH] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        if ($scale > 1 && ($larger = imagescale($image, $fitW, $fitH, IMG_BILINEAR_FIXED)) !== false) {
            [$image, $w, $h] = [$larger, $fitW, $fitH];
        }
        imagecopyresampled($out, $image, intdiv($outW - $fitW, 2), intdiv($outH - $fitH, 2), 0, 0, $fitW, $fitH, $w, $h);

        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        return self::publish(imagejpeg($out, $temp, 82), $temp, $path);
    }

    private static function previewPath(int $userId, string $stored): string
    {
        return self::dir($userId) . '/' . self::base($stored) . '-preview.jpg';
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

    // ---- Videos ----

    private static function fromVideo(string $source, string $base): ?string
    {
        $ffmpeg = self::ffmpeg();
        if ($ffmpeg === null) {
            return null;
        }

        $path = $base . '.jpg';
        // One second in, because the first frame is often black; very short clips fall back to the start
        foreach (['1', '0'] as $seek) {
            $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $command = [
                $ffmpeg, '-nostdin', '-v', 'error', '-y', '-ss', $seek, '-i', $source, '-frames:v', '1',
                '-vf', 'scale=w=' . self::SIZE . ':h=' . self::SIZE . ':force_original_aspect_ratio=decrease',
                '-q:v', '4', '-f', 'image2', $temp,
            ];
            if (self::run($command) && is_file($temp) && filesize($temp) > 0) {
                return self::publish(true, $temp, $path);
            }
            @unlink($temp);
        }

        return null;
    }

    /** Run a program without a shell; false when it fails or runs longer than FFMPEG_SECONDS. @param list<string> $command */
    private static function run(array $command): bool
    {
        $process = @proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return false;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + self::FFMPEG_SECONDS;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                break;
            }
            stream_get_contents($pipes[1]);   // drain, so a full pipe can't stall the program
            stream_get_contents($pipes[2]);
            usleep(50_000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        // proc_get_status reports the real exit code once, and proc_close then answers -1
        return ($status['running'] ?? false) === false && (($status['exitcode'] ?? $exit) === 0 || $exit === 0);
    }

    // ---- Helpers ----

    private static function publish(bool $written, string $temp, string $path): ?string
    {
        if (!$written || !is_file($temp)) {
            @unlink($temp);

            return null;
        }
        chmod($temp, 0640);
        if (!rename($temp, $path)) {
            @unlink($temp);

            return null;
        }

        return $path;
    }

    /** A stored name without its extension; the stored names are random hex, so this is safe in a path. */
    private static function base(string $stored): string
    {
        return pathinfo(basename($stored), PATHINFO_FILENAME);
    }
}
