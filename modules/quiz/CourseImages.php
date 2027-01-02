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
 * Pictures found on Wikimedia Commons (D32) are kept the same way, with their `page_id` there, licence and search words.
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
     * @param array<string,mixed> $origin for one from Commons: PictureFinder::origin()
     * @return array<string,mixed>|null
     * @throws \InvalidArgumentException with a message for the user
     */
    public function add(int $ownerId, string $slug, string $path, array $details, int $now, array $origin = []): ?array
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
                    'INSERT INTO lesson_images (id, course_id, file, width, height, alt, caption, credit, source_url, created_at, page_id, license, license_url, query)
                     VALUES (:id, :course, :file, :width, :height, :alt, :caption, :credit, :source, :now, :page, :license, :license_url, :query)'
                );
                foreach (['course' => $courseId, 'width' => $width, 'height' => $height, 'now' => $now] as $key => $value) {
                    $stmt->bindValue($key, $value, PDO::PARAM_INT);
                }
                foreach (['id' => $id, 'file' => $file] + $details as $key => $value) {
                    $stmt->bindValue($key, $value);
                }
                self::bindOrigin($stmt, $origin);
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

    /**
     * Put another file in a picture's place. It keeps its id, so the lesson text doesn't change. Null when the
     * account has no such picture.
     *
     * @param array<string,mixed> $details as for add()
     * @param array<string,mixed> $origin as for add()
     * @return array<string,mixed>|null
     * @throws \InvalidArgumentException with a message for the user
     */
    public function replace(int $ownerId, string $slug, string $id, string $path, array $details, array $origin = []): ?array
    {
        $courseId = $this->ownedCourse($ownerId, $slug);
        $old = $courseId === null ? null : ($this->forCourse($slug)[$id] ?? null);
        if ($old === null) {
            return null;
        }
        $details = self::details($details);
        // A name of its own: browsers keep the old file under the old address.
        [$file, $width, $height] = self::write($path, $id . '-' . bin2hex(random_bytes(3)));
        $stmt = $this->db->prepare(
            'UPDATE lesson_images SET file = :file, width = :width, height = :height, alt = :alt, caption = :caption, credit = :credit,
                source_url = :source, page_id = :page, license = :license, license_url = :license_url, query = :query
             WHERE id = :id AND course_id = :course'
        );
        foreach (['course' => $courseId, 'width' => $width, 'height' => $height] as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        }
        foreach (['id' => $id, 'file' => $file] + $details as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        self::bindOrigin($stmt, $origin);
        $stmt->execute();
        $this->reject($courseId, $old['page_id'], $origin['page_id'] ?? null);
        $this->unlink([$old['file']]);

        return $this->forCourse($slug)[$id] ?? null;
    }

    /**
     * Delete a picture, its file and its tags in the lessons. One from Commons is not added automatically again,
     * unless `$reject` is false.
     */
    public function delete(int $ownerId, string $slug, string $id, bool $reject = true): bool
    {
        $courseId = $this->ownedCourse($ownerId, $slug);
        $image = $courseId === null ? null : ($this->forCourse($slug)[$id] ?? null);
        if ($image === null) {
            return false;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->db->prepare('DELETE FROM lesson_images WHERE id = :id AND course_id = :course');
            $stmt->bindValue('id', $id);
            $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
            $stmt->execute();
            if ($reject) {
                $this->reject($courseId, $image['page_id'], null);
            }
            $this->untag($courseId, $id);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        $this->unlink([$image['file']]);

        return true;
    }

    /** The tag that shows a picture in a lesson's text. @param array<string,mixed> $image */
    public static function tag(array $image): string
    {
        return '![' . trim((string) preg_replace('/[\[\]\\\\\s]+/u', ' ', (string) $image['alt'])) . '](image/' . $image['id'] . ')';
    }

    /** Save a lesson's text with tags put in, if it is still the text with `$hash` and there is room. */
    public function place(int $courseId, string $lesson, string $hash, string $content): bool
    {
        if (mb_strlen($content) > CourseBuilder::MAX_LESSON_CHARS) {
            return false;
        }
        // The whole course must still fit the edit form; 10,000 is left for its headings.
        $stmt = $this->db->prepare(
            'UPDATE lessons SET content = :content, content_hash = :new WHERE course_id = :course AND slug = :lesson AND content_hash = :hash
                AND (SELECT SUM(LENGTH(content)) FROM lessons WHERE course_id = :course2) - LENGTH(content) + LENGTH(:content2) <= :max'
        );
        foreach (['course' => $courseId, 'course2' => $courseId, 'max' => CourseBuilder::MAX_TOTAL_CHARS - 10000] as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        }
        foreach (['content' => $content, 'content2' => $content, 'new' => hash('sha256', $content), 'lesson' => $lesson, 'hash' => $hash] as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /** Which lesson, by slug, shows each picture (the first one that does). @return array<string,string> by picture id */
    public function lessonsOf(int $courseId): array
    {
        $stmt = $this->db->prepare("SELECT slug, content FROM lessons WHERE course_id = :course AND content LIKE '%](image/%' ORDER BY position");
        $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
        $stmt->execute();
        $where = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            preg_match_all('/!\[[^\]]*\]\(image\/([0-9a-f]+)\)/', (string) $row['content'], $m);
            foreach ($m[1] as $id) {
                $where[$id] ??= (string) $row['slug'];
            }
        }

        return $where;
    }

    private function untag(int $courseId, string $id): void
    {
        $stmt = $this->db->prepare('SELECT lesson_id, content FROM lessons WHERE course_id = :course AND content LIKE :tag');
        $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
        $stmt->bindValue('tag', "%](image/$id)%");
        $stmt->execute();
        $update = $this->db->prepare('UPDATE lessons SET content = :content, content_hash = :hash WHERE lesson_id = :id');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $content = (string) preg_replace('/\n*!\[[^\]]*\]\(image\/' . $id . '\)[ \t]*(?=\n|$)|!\[[^\]]*\]\(image\/' . $id . '\)/', '', (string) $row['content']);
            $content = trim($content, "\n");
            if (trim($content) === '') {
                continue;   // a lesson can't be empty: it shows the description instead
            }
            $update->bindValue('content', $content);
            $update->bindValue('hash', hash('sha256', $content));
            $update->bindValue('id', (int) $row['lesson_id'], PDO::PARAM_INT);
            $update->execute();
        }
    }

    private function reject(int $courseId, ?int $pageId, ?int $now): void
    {
        if ($pageId === null || $pageId === $now) {
            return;
        }
        $stmt = $this->db->prepare('INSERT OR IGNORE INTO picture_rejects (course_id, page_id) VALUES (:course, :page)');
        $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
        $stmt->bindValue('page', $pageId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** @param array<string,mixed> $origin */
    private static function bindOrigin(\PDOStatement $stmt, array $origin): void
    {
        $stmt->bindValue('page', $origin['page_id'] ?? null, isset($origin['page_id']) ? PDO::PARAM_INT : PDO::PARAM_NULL);
        foreach (['license', 'license_url', 'query'] as $key) {
            $stmt->bindValue($key, (string) ($origin[$key] ?? ''));
        }
    }

    /**
     * A course's pictures by id, oldest first. Check that the viewer may open the course before showing them.
     *
     * @return array<string,array{id:string,file:string,width:int,height:int,alt:string,caption:string,credit:string,source:string,page_id:?int,license:string,license_url:string,query:string}>
     */
    public function forCourse(string $slug): array
    {
        $stmt = $this->db->prepare(
            'SELECT i.id, i.file, i.width, i.height, i.alt, i.caption, i.credit, i.source_url AS source,
                    i.page_id, i.license, i.license_url, i.query
             FROM lesson_images i JOIN courses c ON c.course_id = i.course_id WHERE c.slug = :slug ORDER BY i.created_at, i.rowid'
        );
        $stmt->bindValue('slug', $slug);
        $stmt->execute();
        $images = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $images[(string) $row['id']] = ['width' => (int) $row['width'], 'height' => (int) $row['height'],
                'page_id' => $row['page_id'] === null ? null : (int) $row['page_id']] + $row;
        }

        return $images;
    }

    /** What the edit page gets for one picture. @param array<string,mixed> $image @return array<string,mixed> */
    public static function forPage(array $image, string $slug): array
    {
        return array_intersect_key($image, array_flip(['id', 'alt', 'caption', 'credit', 'source', 'license', 'query']))
            + ['url' => self::url($slug, $image), 'commons' => $image['page_id'] !== null];
    }

    /** `v` changes when the picture is replaced, so browsers fetch the new one. @param array<string,mixed> $image */
    public static function url(string $slug, array $image): string
    {
        return url('/quiz/' . $slug . '/images/' . $image['id'] . '?v=' . substr(hash('sha256', (string) $image['file']), 0, 6));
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

    public function ownedCourse(int $ownerId, string $slug): ?int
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
