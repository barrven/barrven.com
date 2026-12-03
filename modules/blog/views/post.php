<?php

declare(strict_types=1);

/** @var Modules\Blog\Post $post */
/** @var array{newer: ?Modules\Blog\Post, older: ?Modules\Blog\Post} $adjacent */
$headings = $post->headings();
?>
<article class="blog-post">
    <p class="eyebrow"><a href="<?= e(url('/blog')) ?>">&larr; Blog</a></p>
    <header class="post-header">
        <h1 class="page-title"><?= e($post->title) ?></h1>
        <p class="post-meta">
            <time datetime="<?= e($post->date->format('Y-m-d')) ?>"><?= e($post->date->format('F j, Y')) ?></time>
            · <?= $post->readingMinutes() ?> min read
            <?php if ($post->updated !== null) : ?>
                · updated <time datetime="<?= e($post->updated->format('Y-m-d')) ?>"><?= e($post->updated->format('M j, Y')) ?></time>
            <?php endif; ?>
            <?= $post->draft ? ' <span class="badge-draft">Draft</span>' : '' ?>
        </p>
        <?php if ($post->tags !== []) : ?>
            <p class="post-tags">
                <?php foreach ($post->tags as $tag) : ?>
                    <a class="tag" href="<?= e(url('/blog/tag/' . $tag)) ?>"><?= e($tag) ?></a>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
    </header>

    <?php if (count($headings) >= 3) : ?>
        <nav class="post-toc card" aria-label="Contents">
            <p class="post-toc-title">Contents</p>
            <ol>
                <?php foreach ($headings as $h) : ?>
                    <li class="toc-l<?= $h['level'] ?>"><a href="#<?= e($h['id']) ?>"><?= e($h['text']) ?></a></li>
                <?php endforeach; ?>
            </ol>
        </nav>
    <?php endif; ?>

    <div class="prose"><?= $post->html() /* Core\Markdown escapes all source text */ ?></div>

    <nav class="post-nav" aria-label="More posts">
        <?php if ($adjacent['newer'] !== null) : ?>
            <a class="card" href="<?= e(url($adjacent['newer']->url())) ?>"><span class="muted">Newer</span><br><?= e($adjacent['newer']->title) ?></a>
        <?php endif; ?>
        <?php if ($adjacent['older'] !== null) : ?>
            <a class="card post-nav-older" href="<?= e(url($adjacent['older']->url())) ?>"><span class="muted">Older</span><br><?= e($adjacent['older']->title) ?></a>
        <?php endif; ?>
    </nav>
</article>
