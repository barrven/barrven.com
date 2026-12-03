<?php

declare(strict_types=1);

/** @var list<Modules\Blog\Post> $posts */
/** @var array<string,int> $tags */
/** @var ?string $activeTag */
?>
<section class="blog">
    <p class="eyebrow">Blog</p>
    <h1 class="page-title"><?= $activeTag !== null ? 'Tagged “' . e($activeTag) . '”' : 'Notes and write-ups' ?></h1>

    <?php if ($tags !== []) : ?>
        <nav class="tag-list" aria-label="Filter by tag">
            <a class="tag<?= $activeTag === null ? ' is-active' : '' ?>" href="<?= e(url('/blog')) ?>">All</a>
            <?php foreach ($tags as $tag => $count) : ?>
                <a class="tag<?= $activeTag === $tag ? ' is-active' : '' ?>" href="<?= e(url('/blog/tag/' . $tag)) ?>"><?= e($tag) ?> <span class="tag-count"><?= $count ?></span></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php if ($posts === []) : ?>
        <p class="muted">No posts yet.</p>
    <?php endif; ?>

    <div class="post-list">
        <?php foreach ($posts as $post) : ?>
            <article class="card post-card">
                <h2 class="post-card-title"><a href="<?= e(url($post->url())) ?>"><?= e($post->title) ?></a><?= $post->draft ? ' <span class="badge-draft">Draft</span>' : '' ?></h2>
                <p class="post-meta">
                    <time datetime="<?= e($post->date->format('Y-m-d')) ?>"><?= e($post->date->format('M j, Y')) ?></time>
                    · <?= $post->readingMinutes() ?> min read
                </p>
                <p class="post-summary"><?= e($post->summary) ?></p>
                <?php if ($post->tags !== []) : ?>
                    <p class="post-tags">
                        <?php foreach ($post->tags as $tag) : ?>
                            <a class="tag" href="<?= e(url('/blog/tag/' . $tag)) ?>"><?= e($tag) ?></a>
                        <?php endforeach; ?>
                    </p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>

    <p class="muted post-feed"><a href="<?= e(url('/blog/feed.xml')) ?>">RSS feed</a></p>
</section>
