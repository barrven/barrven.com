<?php

declare(strict_types=1);

namespace Modules\Blog;

use Core\HttpException;
use Core\Request;
use Core\Response;
use Core\Seo;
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
        ], [
            'title' => 'Blog: notes and write-ups',
            'description' => 'Notes and write-ups on building small web apps, PHP, and practising music, from barrven.',
            'styles' => self::STYLES,
        ]);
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
        ], [
            'title' => "Posts tagged $tag",
            // Thin, near-duplicate lists: let the posts themselves rank.
            'robots' => 'noindex, follow',
            'styles' => self::STYLES,
        ]);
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
            'description' => $post->summary,
            'type' => 'article',
            'article' => ['published' => $post->date, 'modified' => $post->updated, 'tags' => $post->tags],
            'jsonld' => [[
                '@type' => 'BlogPosting',
                'headline' => $post->title,
                'description' => $post->summary,
                'datePublished' => $post->date->format(DATE_ATOM),
                'dateModified' => ($post->updated ?? $post->date)->format(DATE_ATOM),
                'keywords' => $post->tags,
                'url' => Seo::origin() . $post->url(),
                'mainEntityOfPage' => Seo::origin() . $post->url(),
                'author' => Seo::person(),
            ]],
            'styles' => self::STYLES,
            'scripts' => ['blog/blog.js'],
        ]);
    }

    /** RSS 2.0 feed of the latest posts. */
    public function feed(array $params = []): Response
    {
        $base = Request::baseUrl();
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
