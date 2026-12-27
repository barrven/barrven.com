<?php
declare(strict_types=1);

/**
 * @var list<array<string, mixed>> $items
 * @var int                        $matches
 * @var array<string, int>         $totals
 * @var array<string, string>      $courses slug => title
 * @var array<string, string>      $filter
 * @var int                        $page
 * @var int                        $pages
 */
$show = ['rated' => 'Rated or flagged', 'up' => 'Thumbs up', 'down' => 'Thumbs down', 'flagged' => 'Flagged for review', 'commented' => 'With comments', 'all' => 'All questions'];
$sort = ['votes' => 'Most rated first', 'best' => 'Best first', 'worst' => 'Worst first', 'new' => 'Newest first'];
$pageUrl = static fn (int $p): string => url('/admin/questions?' . http_build_query($filter + ['page' => $p]));
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Quiz questions</h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'questions']) ?>
    </div>

    <div class="card">
        <form method="get" action="<?= e(url('/admin/questions')) ?>" class="admin-search">
            <label for="q" class="muted">
                <?= e(number_format($totals['questions'])) ?> saved, <?= e(number_format($totals['rated'])) ?> rated or flagged,
                <?= e(number_format($totals['comments'])) ?> comments. Links between them:
                <?= e(number_format($totals['same'])) ?> same question, <?= e(number_format($totals['related'])) ?> related.
            </label>
            <input class="input" type="search" id="q" name="q" value="<?= e($filter['q']) ?>" maxlength="100" placeholder="Search questions and options">
            <select class="input" name="show" aria-label="Show">
                <?php foreach ($show as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= $value === $filter['show'] ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="input" name="course" aria-label="Course">
                <option value="">All courses</option>
                <?php foreach ($courses as $slug => $title): ?>
                    <option value="<?= e($slug) ?>"<?= (string) $slug === $filter['course'] ? ' selected' : '' ?>><?= e($title) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="input" name="sort" aria-label="Order">
                <?php foreach ($sort as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= $value === $filter['sort'] ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary">Filter</button>
        </form>

        <?php if ($items === []): ?>
            <p class="muted">No questions match.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table stats-pages">
                    <thead>
                        <tr>
                            <th>Question</th>
                            <th class="num">👍 Up</th><th class="num">👎 Down</th><th class="num">⚑ Flags</th>
                            <th class="num">Comments</th><th class="num">Rewordings</th><th class="num">Served</th><th>Last served</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $q): ?>
                            <tr>
                                <td class="stats-page">
                                    <a href="<?= e(url('/admin/questions/' . $q['id'])) ?>"><?= e($q['text']) ?></a>
                                    <small><?= e($q['course_title']) ?> · <?= e($q['lesson_title']) ?></small>
                                </td>
                                <?php foreach (['up', 'down', 'flagged', 'comments', 'rewordings', 'times_served'] as $n): ?>
                                    <td class="num"><?= e(number_format($q[$n])) ?></td>
                                <?php endforeach; ?>
                                <td><?= e(date('Y-m-d', $q['last_served_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted admin-pages">
                <?= e(number_format($matches)) ?> <?= $matches === 1 ? 'question' : 'questions' ?><?php if ($pages > 1): ?>, page <?= $page ?> of <?= $pages ?><?php endif; ?>
                <?php if ($page > 1): ?> · <a href="<?= e($pageUrl($page - 1)) ?>">Previous</a><?php endif; ?>
                <?php if ($page < $pages): ?> · <a href="<?= e($pageUrl($page + 1)) ?>">Next</a><?php endif; ?>
            </p>
        <?php endif; ?>
    </div>
</section>
