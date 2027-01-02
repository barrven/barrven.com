<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\Db;
use Core\HttpException;
use Core\Response;
use Modules\Account\Auth;

/**
 * Pictures in lessons (decisions.md D30): the owner adds, changes and deletes them from the
 * course's edit page (JSON answers), and whoever can read the course can see them.
 */
final class ImageController
{
    private readonly \PDO $db;
    /** @var \Closure(): ?array{id:int,username:string} */
    private readonly \Closure $account;

    public function __construct(?\PDO $db = null, ?\Closure $account = null)
    {
        $this->db = $db ?? Db::module('quiz');
        $this->account = $account ?? static fn (): ?array => Auth::user();
    }

    /** GET /quiz/{course}/images/{image} */
    public function show(array $params): Response
    {
        $slug = (string) ($params['course'] ?? '');
        $course = (new CourseStore($this->db))->course($slug, ($this->account)()['id'] ?? null);
        $image = $course === null || !$course['readable'] ? null : ((new CourseImages($this->db))->forCourse($slug)[(string) ($params['image'] ?? '')] ?? null);
        $path = $image === null ? '' : CourseImages::dir() . '/' . basename($image['file']);
        if ($image === null || !is_file($path)) {
            throw new HttpException(404, 'That picture does not exist.');
        }

        // A replaced picture gets a new address (CourseImages::url). "private": a shared cache must not keep a private course's picture.
        return Response::file($path, str_ends_with($path, '.webp') ? 'image/webp' : 'image/jpeg', ['Cache-Control' => 'private, max-age=86400']);
    }

    /** POST /quiz/edit/{course}/images: multipart, `picture` plus alt, caption, credit, source. */
    public function add(array $params): Response
    {
        $owner = $this->ownerId();
        $slug = (string) ($params['course'] ?? '');
        $path = self::uploaded();

        return $this->answer($slug, fn (CourseImages $images): ?array => $images->add($owner, $slug, $path, $_POST, time()));
    }

    /** POST /quiz/edit/{course}/images/{image}: alt, caption, credit, source. */
    public function update(array $params): Response
    {
        $owner = $this->ownerId();
        $slug = (string) ($params['course'] ?? '');

        return $this->answer($slug, fn (CourseImages $images): ?array => $images->update($owner, $slug, (string) ($params['image'] ?? ''), $_POST));
    }

    /** POST /quiz/edit/{course}/images/{image}/delete */
    public function delete(array $params): Response
    {
        if (!(new CourseImages($this->db))->delete($this->ownerId(), (string) ($params['course'] ?? ''), (string) ($params['image'] ?? ''))) {
            throw new HttpException(404, 'That picture does not exist.');
        }

        return Response::json(['deleted' => true]);
    }

    /** Where PHP put the uploaded `picture`. @throws HttpException when there is none to use */
    public static function uploaded(): string
    {
        $file = $_FILES['picture'] ?? null;
        $error = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($error === UPLOAD_ERR_OK && $file['size'] > CourseImages::MAX_BYTES)) {
            throw new HttpException(422, 'That picture is too large: at most ' . CourseImages::MAX_BYTES / 1_000_000 . ' MB.');
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new HttpException(422, 'Choose a picture.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new HttpException(422, 'The picture didn\'t arrive. Try again.');
        }

        return (string) $file['tmp_name'];
    }

    private function ownerId(): int
    {
        return ($this->account)()['id'] ?? throw new HttpException(401, 'You have been signed out. Sign in again in another tab, then try again.');
    }

    /** @param \Closure(CourseImages): ?array<string,mixed> $do */
    private function answer(string $slug, \Closure $do): Response
    {
        try {
            $image = $do(new CourseImages($this->db));
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(422, $e->getMessage());
        }
        if ($image === null) {
            throw new HttpException(404, 'That course or picture does not exist.');
        }

        return Response::json(['image' => CourseImages::forPage($image, $slug)]);
    }
}
