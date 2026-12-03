<?php

declare(strict_types=1);

namespace Modules\Blog;

use Core\HttpException;
use Core\Response;
use Core\View;

final class Controller
{
    private const STYLES = ['blog/blog.css'];

    public function index(array $params = []): Response
    {
        $store = PostStore::default();

        return View::page('blog', 'index', [
            'posts' => $store->all(),
            'tags' => $store->tags(),
            'activeTag' => null,
        ], ['title' => 'Blog', 'styles' => self::STYLES]);
    }

    public function tag(array $params): Response
    {
        $store = PostStore::default();
        $tag = strtolower($params['tag'] ?? '');
        $posts = $store->byTag($tag);
        if ($posts === []) {
            throw new HttpException(404, 'No posts with that tag.');
        }

        return View::page('blog', 'index', [
            'posts' => $posts,
            'tags' => $store->tags(),
            'activeTag' => $tag,
        ], ['title' => "Posts tagged $tag", 'styles' => self::STYLES]);
    }

    public function show(array $params): Response
    {
        $store = PostStore::default();
        $post = $store->find($params['slug'] ?? '');
        if ($post === null) {
            throw new HttpException(404, 'Post not found.');
        }

        return View::page('blog', 'post', [
            'post' => $post,
            'adjacent' => $store->adjacent($post),
        ], [
            'title' => $post->title,
            'styles' => self::STYLES,
            'scripts' => ['blog/blog.js'],
        ]);
    }

    /** RSS 2.0 feed of the latest posts. */
    public function feed(array $params = []): Response
    {
        $base = APP_URL !== '' ? APP_URL : 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $items = '';
        foreach (array_slice(PostStore::default()->all(), 0, 20) as $post) {
            $items .= '<item><title>' . $esc($post->title) . '</title>'
                . '<link>' . $esc($base . $post->url()) . '</link>'
                . '<guid>' . $esc($base . $post->url()) . '</guid>'
                . '<pubDate>' . $post->date->format(DATE_RSS) . '</pubDate>'
                . '<description>' . $esc($post->summary) . '</description></item>' . "\n";
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0"><channel><title>' . $esc(APP_NAME . ' blog') . '</title>'
            . '<link>' . $esc($base . '/blog') . '</link><description>Posts from ' . $esc(APP_NAME) . '</description>'
            . "\n" . $items . '</channel></rss>';

        return new Response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8']);
    }
}
