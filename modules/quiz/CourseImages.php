<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\Image;
use Core\Upload;
use PDO;

/**
 * The pictures in a course's lessons (decisions.md D30). The lesson text holds only a
 * tag, `![description](image/<id>)` (LessonText shows it); the description, caption,
 * credit and file are kept here. An id only works inside its own course.
 *
 * A file is never stored as uploaded: it is decoded, scaled to MAX_SIDE and written again,
 * which drops camera data (such as where a photo was taken) and anything hidden in it.
 */
final class CourseImages
{
    public const MAX_BYTES = 15_000_000;
    public const MAX_PER_COURSE = 100;
    public const MAX_SIDE = 1600;
    public const MAX_ALT = 300;
    public const MAX_CAPTION = 300;
    public const MAX_CREDIT = 200;
    public const MAX_SOURCE = 500;

    private const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];

    public function __construct(private readonly PDO $db)
    {
    }

    public static function dir(): string
    {
        return STORAGE_ROOT . '/uploads/quiz';
    }

    /**
     * Store the picture at `$path` in the owner's course. Null when the account has no such course.
     *
     * @param array<string,mixed> $details alt, caption, credit, source
     * @return array<string,mixed>|null
     * @throws \InvalidArgumentException with a message for the user
     */
    public function add(int $ownerId, string $slug, string $path, array $details, int $now): ?array
    {
        $courseId = $this->ownedCourse($ownerId, $slug);
        if ($courseId === null) {
            return null;
        }
        $details = self::details($details);
        $this->checkRoom($courseId);

        $id = bin2hex(random_bytes(6));
        [$file, $width, $height] = self::write($path, $id);
        try {
            // Counted again under the write lock, so uploads at the same moment can't pass the limit together.
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                $this->checkRoom($courseId);
                $stmt = $this->db->prepare(
                    'INSERT INTO lesson_images (id, course_id, file, width, height, alt, caption, credit, source_url, created_at)
                     VALUES (:id, :course, :file, :width, :height, :alt, :caption, :credit, :source, :now)'
                );
                foreach (['course' => $courseId, 'width' => $width, 'height' => $height, 'now' => $now] as $key => $value) {
                    $stmt->bindValue($key, $value, PDO::PARAM_INT);
                }
                foreach (['id' => $id, 'file' => $file] + $details as $key => $value) {
                    $stmt->bindValue($key, $value);
                }
                $stmt->execute();
                $this->db->exec('COMMIT');
            } catch (\Throwable $e) {
                $this->db->exec('ROLLBACK');
                throw $e;
            }
        } catch (\Throwable $e) {
            $this->unlink([$file]);
            throw $e;
        }

        return $this->forCourse($slug)[$id] ?? null;
    }

    /**
     * Change a picture's description, caption and credit. Null when the account has no such picture.
     *
     * @param array<string,mixed> $details as for add()
     * @return array<string,mixed>|null
     * @throws \InvalidArgumentException with a message for the user
     */
    public function update(int $ownerId, string $slug, string $id, array $details): ?array
    {
        $courseId = $this->ownedCourse($ownerId, $slug);
        if ($courseId === null || !isset($this->forCourse($slug)[$id])) {
            return null;
        }
        $stmt = $this->db->prepare(
            'UPDATE lesson_images SET alt = :alt, caption = :caption, credit = :credit, source_url = :source WHERE id = :id AND course_id = :course'
        );
        foreach (['id' => $id] + self::details($details) as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
        $stmt->execute();

        return $this->forCourse($slug)[$id] ?? null;
    }

    /** Delete a picture and its file. A tag left in the text then shows as its description. */
    public function delete(int $ownerId, string $slug, string $id): bool
    {
        $courseId = $this->ownedCourse($ownerId, $slug);
        $image = $courseId === null ? null : ($this->forCourse($slug)[$id] ?? null);
        if ($image === null) {
            return false;
        }
        $stmt = $this->db->prepare('DELETE FROM lesson_images WHERE id = :id AND course_id = :course');
        $stmt->bindValue('id', $id);
        $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
        $stmt->execute();
        $this->unlink([$image['file']]);

        return true;
    }

    /**
     * A course's pictures by id, oldest first. Check that the viewer may open the course before showing them.
     *
     * @return array<string,array{id:string,file:string,width:int,height:int,alt:string,caption:string,credit:string,source:string}>
     */
    public function forCourse(string $slug): array
    {
        $stmt = $this->db->prepare(
            'SELECT i.id, i.file, i.width, i.height, i.alt, i.caption, i.credit, i.source_url AS source
             FROM lesson_images i JOIN courses c ON c.course_id = i.course_id WHERE c.slug = :slug ORDER BY i.created_at, i.rowid'
        );
        $stmt->bindValue('slug', $slug);
        $stmt->execute();
        $images = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $images[(string) $row['id']] = ['width' => (int) $row['width'], 'height' => (int) $row['height']] + $row;
        }

        return $images;
    }

    /** What the edit page gets for one picture. @param array<string,mixed> $image @return array<string,mixed> */
    public static function forPage(array $image, string $slug): array
    {
        return array_intersect_key($image, array_flip(['id', 'alt', 'caption', 'credit', 'source'])) + ['url' => self::url($slug, (string) $image['id'])];
    }

    public static function url(string $slug, string $id): string
    {
        return url('/quiz/' . $slug . '/images/' . $id);
    }

    /** The file names of an account's pictures, in one course or in all. @return list<string> */
    public function filesOf(int $ownerId, ?string $slug = null): array
    {
        $stmt = $this->db->prepare(
            'SELECT i.file FROM lesson_images i JOIN courses c ON c.course_id = i.course_id WHERE c.owner_id = :owner'
            . ($slug === null ? '' : ' AND c.slug = :slug')
        );
        $stmt->bindValue('owner', $ownerId, PDO::PARAM_INT);
        if ($slug !== null) {
            $stmt->bindValue('slug', $slug);
        }
        $stmt->execute();

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<string> $files names from filesOf() */
    public function unlink(array $files): void
    {
        foreach ($files as $file) {
            @unlink(self::dir() . '/' . basename($file));
        }
    }

    private function ownedCourse(int $ownerId, string $slug): ?int
    {
        $stmt = $this->db->prepare('SELECT course_id FROM courses WHERE slug = :slug AND owner_id = :owner');
        $stmt->bindValue('slug', $slug);
        $stmt->bindValue('owner', $ownerId, PDO::PARAM_INT);
        $stmt->execute();
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function checkRoom(int $courseId): void
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM lesson_images WHERE course_id = :course');
        $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() >= self::MAX_PER_COURSE) {
            throw new \InvalidArgumentException('A course can have at most ' . self::MAX_PER_COURSE . ' pictures. Delete one first.');
        }
    }

    /**
     * @param array<string,mixed> $in
     * @return array{alt:string,caption:string,credit:string,source:string}
     */
    private static function details(array $in): array
    {
        $out = [];
        foreach (['alt' => self::MAX_ALT, 'caption' => self::MAX_CAPTION, 'credit' => self::MAX_CREDIT, 'source' => self::MAX_SOURCE] as $key => $max) {
            $text = is_string($in[$key] ?? null) ? mb_convert_encoding($in[$key], 'UTF-8', 'UTF-8') : '';
            // One line, with no control, zero-width or text-direction characters.
            $text = (string) preg_replace('/[\x{200B}\x{2060}\x{FEFF}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
            $out[$key] = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $text));
            if (mb_strlen($out[$key]) > $max) {
                throw new \InvalidArgumentException("The $key is too long: at most $max characters.");
            }
        }
        if ($out['alt'] === '') {
            throw new \InvalidArgumentException('Describe the picture, for people who can\'t see it.');
        }
        if ($out['source'] !== '' && (preg_match('~^https?://[^\s/]+~i', $out['source']) !== 1 || filter_var($out['source'], FILTER_VALIDATE_URL) === false)) {
            throw new \InvalidArgumentException('The link to the source must be a web address starting with https://.');
        }

        return $out;
    }

    /** @return array{string,int,int} file name, width, height */
    private static function write(string $path, string $id): array
    {
        if (!Image::available()) {
            throw new \InvalidArgumentException('Pictures can\'t be added on this server right now.');
        }
        $mime = Upload::detectType($path);
        if ($mime === null || !in_array($mime, self::TYPES, true)) {
            throw new \InvalidArgumentException('That file isn\'t a picture this page can read. Use JPEG, PNG, WebP, GIF or AVIF.');
        }
        $image = Image::load($path, $mime);
        if ($image === null) {
            throw new \InvalidArgumentException('That picture couldn\'t be read. It may be damaged or too large: try a smaller copy.');
        }

        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1.0, self::MAX_SIDE / max($w, $h));
        [$width, $height] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $out = imagecreatetruecolor($width, $height);
        // On white: black lines on a transparent background would vanish on a dark theme.
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $width, $height, $w, $h);

        $dir = self::dir();
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Could not create upload directory $dir");
        }
        $webp = function_exists('imagewebp');
        $file = $id . ($webp ? '.webp' : '.jpg');
        if (!($webp ? imagewebp($out, "$dir/$file", 85) : imagejpeg($out, "$dir/$file", 88))) {
            @unlink("$dir/$file");
            throw new \RuntimeException('Could not write a lesson picture.');
        }
        chmod("$dir/$file", 0640);

        return [$file, $width, $height];
    }
}
