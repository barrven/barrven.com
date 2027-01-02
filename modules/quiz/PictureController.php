<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\Db;
use Core\HttpException;
use Core\Log;
use Core\Request;
use Core\Response;
use Core\View;
use Modules\Account\Auth;
use Modules\Quiz\Llm\Factory;

/**
 * A course's Pictures page (decisions.md D32): has pictures found on Wikimedia Commons, one lesson per
 * request (pictures.js makes them one after another), and lets the owner replace or remove any picture.
 * Everything here is the owner's only; anyone else gets the 404 of a missing course.
 */
final class PictureController
{
    /** Session key: the slug of a just-generated course whose page should start looking by itself. */
    public const START = 'quiz_pictures_start';
    /** Seconds one request may spend on Commons, and on each model call: together well under Cloudflare's 100. */
    private const SEARCH_SECONDS = 25;
    private const MODEL_SECONDS = 25;

    private readonly \PDO $db;
    /** @var \Closure(): ?array{id:int,username:string} */
    private readonly \Closure $account;
    private ?PictureFinder $finder;
    private readonly Commons $commons;

    /** Tests pass a database, the signed-in account, and a Commons and finder that call nobody. */
    public function __construct(?\PDO $db = null, ?\Closure $account = null, ?Commons $commons = null, ?PictureFinder $finder = null)
    {
        $this->db = $db ?? Db::module('quiz');
        $this->account = $account ?? static fn (): ?array => Auth::user();
        $this->commons = $commons ?? (self::testMode() ? self::cannedCommons() : new Commons());
        $this->finder = $finder;
    }

    /** GET /quiz/edit/{course}/pictures */
    public function page(array $params): Response
    {
        $slug = (string) ($params['course'] ?? '');
        $account = ($this->account)();
        if ($account === null) {
            return Response::redirect(Auth::loginUrl("/quiz/edit/$slug/pictures"));
        }
        $images = new CourseImages($this->db);
        $courseId = $images->ownedCourse($account['id'], $slug);
        $course = $courseId === null ? null : (new CourseStore($this->db))->course($slug, $account['id']);
        if ($course === null) {
            throw new HttpException(404, 'That course does not exist.');
        }
        $start = ($_SESSION[self::START] ?? null) === $slug;
        unset($_SESSION[self::START]);

        $lessonOf = $images->lessonsOf($courseId);
        $done = (new PictureJobs($this->db))->done($courseId);
        $lessons = [];
        foreach (array_merge(...array_column($course['sections'], 'lessons')) as $lesson) {
            $lessons[] = ['slug' => $lesson['slug'], 'title' => $lesson['position'] . '. ' . $lesson['title'], 'done' => in_array($lesson['slug'], $done, true)];
        }

        return View::page('quiz', 'pictures', [
            'course' => $course,
            'available' => $this->finder() !== null,
            'data' => [
                'lessons' => $lessons,
                'images' => array_map(static fn (array $i): array => CourseImages::forPage($i, $slug) + ['lesson' => $lessonOf[$i['id']] ?? null], array_values($images->forCourse($slug))),
                'start' => $start,
            ],
        ], [
            'title' => 'Pictures: ' . $course['title'] . ' · Infini Quiz',
            'robots' => 'noindex, nofollow',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/pictures.js'],
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /quiz/edit/{course}/pictures/{lesson}/find: look for pictures for one lesson.
     * `status` is done, busy (Commons turned us away: ask again later) or failed.
     */
    public function find(array $params): Response
    {
        $owner = $this->ownerId();
        $slug = (string) ($params['course'] ?? '');
        $images = new CourseImages($this->db);
        $courseId = $images->ownedCourse($owner, $slug);
        $lesson = $courseId === null ? null : (new CourseStore($this->db))->lesson($slug, (string) ($params['lesson'] ?? ''), $owner);
        $finder = $this->finder();
        if ($lesson === null || $finder === null) {
            throw new HttpException(404, $lesson === null ? 'That lesson does not exist.' : 'Automatic pictures are not set up on this site.');
        }
        self::longRequest();

        $pay = function () use ($owner): void {
            $blocked = self::testMode() ? null : (new PictureJobs($this->db))->reserve($owner, 'lesson',
                self::limit('QUIZ_PICTURE_LESSONS_PER_ACCOUNT', 100), self::limit('QUIZ_PICTURE_LESSONS_PER_DAY', 300));
            if ($blocked !== null) {
                throw new CourseWriterException($blocked);
            }
        };
        $answer = ['status' => 'done'];
        try {
            $finder->addTo($owner, $lesson, $pay, microtime(true) + self::SEARCH_SECONDS);
        } catch (CommonsBusyException) {
            $answer = ['status' => 'busy'];
        } catch (CourseWriterException $e) {
            $answer = ['status' => 'failed', 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            Log::error('Finding pictures failed: ' . $e->getMessage(), 'quiz');
            $answer = ['status' => 'failed', 'error' => 'Something went wrong. Please try again.'];
        }
        $lessonOf = $images->lessonsOf($courseId);

        return Response::json($answer + ['images' => array_values(array_map(
            static fn (array $i): array => CourseImages::forPage($i, $slug) + ['lesson' => $lesson['lesson']],
            array_filter($images->forCourse($slug), static fn (array $i): bool => ($lessonOf[$i['id']] ?? null) === $lesson['lesson']),
        ))]);
    }

    /** POST /quiz/edit/{course}/pictures/search  `q`: pictures to choose from, with small previews. */
    public function search(array $params): Response
    {
        $owner = $this->ownerId();
        if ((new CourseImages($this->db))->ownedCourse($owner, (string) ($params['course'] ?? '')) === null) {
            throw new HttpException(404, 'That course does not exist.');
        }
        $query = CourseWriter::line($_POST['q'] ?? '', Commons::MAX_QUERY);
        if ($query === '') {
            throw new HttpException(422, 'Type what to search for.');
        }
        $blocked = (new PictureJobs($this->db))->reserve($owner, 'search', 200, 1000);
        if ($blocked !== null) {
            throw new HttpException(429, $blocked);
        }
        self::longRequest();
        $files = $this->commons(fn (float $until): array => $this->commons->search($query, $until));

        return Response::json(['results' => array_map(fn (array $f): array => [
            'page_id' => $f['page_id'], 'title' => $f['title'], 'author' => $f['author'], 'license' => $f['license'], 'source' => $f['source'],
            'thumb' => $this->commons->thumbnail($f['thumb']),
        ], $files)]);
    }

    /**
     * POST /quiz/edit/{course}/images/{image}/replace: another picture in the same place, either `page_id`
     * (from search()) or an uploaded `picture` with its `alt`.
     */
    public function replace(array $params): Response
    {
        $owner = $this->ownerId();
        $slug = (string) ($params['course'] ?? '');
        $id = (string) ($params['image'] ?? '');
        $images = new CourseImages($this->db);
        if ($images->ownedCourse($owner, $slug) === null || !isset($images->forCourse($slug)[$id])) {
            throw new HttpException(404, 'That picture does not exist.');
        }

        $pageId = Request::post('page_id');
        $path = null;
        try {
            if (ctype_digit($pageId) && strlen($pageId) < 16) {
                self::longRequest();
                $file = $this->commons(fn (float $until): ?array => $this->commons->file((int) $pageId, $until));
                if ($file === null) {
                    throw new HttpException(422, 'That picture can\'t be used. Choose another one.');
                }
                $path = (string) tempnam(sys_get_temp_dir(), 'pic');
                $this->commons(fn () => $this->commons->download($file['url'], $path));
                // The old description and caption were about the old picture.
                $details = ['alt' => $file['description'] !== '' ? $file['description'] : $file['title'], 'credit' => $file['author'], 'source' => $file['source']];
                $image = $images->replace($owner, $slug, $id, $path, $details, PictureFinder::origin($file, Request::post('q')));
            } else {
                $image = $images->replace($owner, $slug, $id, ImageController::uploaded(), ['alt' => $_POST['alt'] ?? '']);
            }
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(422, $e->getMessage());
        } finally {
            if ($path !== null) {
                @unlink($path);
            }
        }
        if ($image === null) {
            throw new HttpException(404, 'That picture does not exist.');
        }

        return Response::json(['image' => CourseImages::forPage($image, $slug)]);
    }

    /**
     * @template T
     * @param \Closure(float): T $do
     * @return T
     */
    private function commons(\Closure $do): mixed
    {
        try {
            return $do(microtime(true) + self::SEARCH_SECONDS);
        } catch (CommonsBusyException) {
            throw new HttpException(503, 'Wikimedia Commons is too busy right now. Try again in a moment.');
        }
    }

    private function ownerId(): int
    {
        return ($this->account)()['id'] ?? throw new HttpException(401, 'You have been signed out. Sign in again in another tab, then try again.');
    }

    /** Finish even if the browser has gone, and let go of the session, which would hold up the visitor's other requests. */
    private static function longRequest(): void
    {
        ignore_user_abort(true);
        @set_time_limit(150);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /** Null when no model key is set. The model is the one that writes courses. */
    private function finder(): ?PictureFinder
    {
        if ($this->finder === null && self::testMode()) {
            $this->finder = new PictureFinder($this->db, null, $this->commons, true);
        } elseif ($this->finder === null) {
            $config = DraftController::config();
            if ($config['key'] !== '') {
                $client = Factory::create($config['provider'], $config['key'], $config['model'], null, APP_DEBUG,
                    static fn (string $line) => Log::error($line, 'quiz'), self::MODEL_SECONDS, 'low');
                $this->finder = new PictureFinder($this->db, $client, $this->commons);
            }
        }

        return $this->finder;
    }

    private static function testMode(): bool
    {
        return getenv('QUIZ_MODE') === 'test';
    }

    private static function limit(string $name, int $default): int
    {
        $value = getenv($name);

        return is_string($value) && ctype_digit(trim($value)) ? (int) trim($value) : $default;
    }

    /** QUIZ_MODE=test: two drawn pictures for any search, and nothing leaves this machine. */
    private static function cannedCommons(): Commons
    {
        return new Commons(static function (string $url): array {
            if (!str_contains($url, '/w/api.php')) {
                $n = str_contains($url, 'Two') ? 2 : 1;
                $image = imagecreatetruecolor(1280, 800);
                imagefill($image, 0, 0, (int) imagecolorallocate($image, 60 * $n, 110, 150));
                imagefilledellipse($image, 640, 400, 300 * $n, 400, (int) imagecolorallocate($image, 230, 220, 190));
                ob_start();
                imagepng($image);

                return ['status' => 200, 'body' => (string) ob_get_clean()];
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $pages = [];
            foreach ([1 => 'One', 2 => 'Two'] as $n => $name) {
                $meta = ['License' => 'cc-by-sa-4.0', 'LicenseShortName' => 'CC BY-SA 4.0', 'LicenseUrl' => 'https://creativecommons.org/licenses/by-sa/4.0',
                    'Artist' => "Test artist $n", 'ImageDescription' => "Test picture $n"];
                if (!isset($query['pageids']) || (int) $query['pageids'] === $n) {
                    $pages[] = ['pageid' => $n, 'index' => $n, 'title' => "File:$name.png", 'imageinfo' => [['mime' => 'image/png', 'width' => 1280,
                        'thumburl' => "https://upload.wikimedia.org/$name.png", 'extmetadata' => array_map(static fn (string $v): array => ['value' => $v], $meta)]]];
                }
            }

            return ['status' => 200, 'body' => (string) json_encode(['query' => ['pages' => $pages]])];
        });
    }
}
