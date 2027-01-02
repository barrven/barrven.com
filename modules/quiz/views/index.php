<?php
declare(strict_types=1);

use Modules\Account\Auth;

/**
 * @var list<array{slug:string,title:string,description:string,builtin:bool,sections:int,lessons:int}> $courses  public and built-in courses, already filtered by $search
 * @var string $search  the ?q= search text
 * @var array{id:int,username:string}|null $account  the signed-in site account (modules/account)
 * @var list<array{slug:string,title:string,description:string,visibility:string,sections:int,lessons:int}> $owned  the account's own courses
 * @var int $maxOwned
 */
?>
<div class="quiz" id="quiz-home">
    <p class="eyebrow">Study</p>
    <h1>Infini Quiz</h1>
    <p class="lede">Choose a course, then a lesson to read or be quizzed on.</p>

<?php if ($account === null): ?>
    <p class="quiz-account-note">
        You can create your own courses when you're signed in with an account.
        <a href="<?= e(url(Auth::loginUrl('/quiz'))) ?>">Log in</a> or
        <a href="<?= e(url(Auth::registerUrl('/quiz'))) ?>">create an account</a>.
    </p>
<?php else: ?>
    <form class="quiz-account-note" method="post" action="<?= e(url('/account/logout')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="next" value="/quiz">
        Signed in as <strong><?= e($account['username']) ?></strong>.
        <button class="quiz-link-button" type="submit">Log out</button>
    </form>
<?php endif; ?>

<?php if ($account !== null): ?>
    <section class="quiz-owned" aria-labelledby="quiz-owned-title">
        <p><a href="<?= e(url('/quiz/saved')) ?>">Your bookmarks and notes</a></p>
        <h2 id="quiz-owned-title">Your courses</h2>
        <?php if ($owned === []): ?>
            <p class="muted">You haven't made a course yet.</p>
        <?php else: ?>
            <div class="card-grid quiz-courses">
                <?php foreach ($owned as $course): ?>
                    <div class="card">
                        <h3><?= e($course['title']) ?></h3>
                        <p class="quiz-course-count">
                            <span class="quiz-badge"><?= $course['visibility'] === 'public' ? 'Public' : 'Private' ?></span>
                            <?= e($course['sections']) ?> sections &middot; <?= e($course['lessons']) ?> lessons
                        </p>
                        <a href="<?= e(url('/quiz/' . $course['slug'])) ?>" class="card-link">Open course &rarr;</a>
                        <a href="<?= e(url('/quiz/edit/' . $course['slug'])) ?>" class="card-link">Edit</a>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (count($owned) < $maxOwned): ?>
            <p class="btn-row">
                <a class="btn" href="<?= e(url('/quiz/generate')) ?>">Generate a course with AI</a>
                <a class="btn btn-secondary" href="<?= e(url('/quiz/new')) ?>">Use my own text</a>
            </p>
        <?php else: ?>
            <p class="muted">You have <?= e($maxOwned) ?> courses, the most allowed. Delete one to make another.</p>
        <?php endif; ?>
    </section>

<?php endif; ?>

    <section class="quiz-public" aria-labelledby="quiz-public-title">
        <h2 id="quiz-public-title">Public and built-in courses</h2>
        <form class="quiz-search" method="get" action="<?= e(url('/quiz')) ?>" role="search" data-quiz-search>
            <label class="visually-hidden" for="quiz-search-input">Search courses</label>
            <input class="input" type="search" id="quiz-search-input" name="q" value="<?= e($search) ?>"
                   maxlength="<?= e(Modules\Quiz\CourseStore::SEARCH_MAX_LENGTH) ?>" placeholder="Search courses by title or description" autocomplete="off">
            <button class="btn btn-secondary" type="submit">Search</button>
        </form>
        <p class="quiz-search-status muted" data-quiz-search-status aria-live="polite"<?= $search === '' ? ' hidden' : '' ?>>
            <?= $search === '' ? '' : e(count($courses) . (count($courses) === 1 ? ' course matches' : ' courses match') . ' "' . $search . '".') ?>
        </p>

        <?php if ($courses === [] && $search === ''): ?>
            <p class="muted">No courses yet.</p>
        <?php else: ?>
            <div class="card-grid quiz-courses" data-quiz-courses>
                <?php foreach ($courses as $course): ?>
                    <div class="card" data-search="<?= e(mb_strtolower($course['title'] . ' ' . $course['description'])) ?>">
                        <h3><?= e($course['title']) ?></h3>
                        <?php if ($course['description'] !== ''): ?>
                            <p><?= e($course['description']) ?></p>
                        <?php endif; ?>
                        <p class="quiz-course-count">
                            <span class="quiz-badge"><?= $course['builtin'] ? 'Built-in' : 'Community' ?></span>
                            <?= e($course['sections']) ?> sections &middot; <?= e($course['lessons']) ?> lessons
                        </p>
                        <a href="<?= e(url('/quiz/' . $course['slug'])) ?>" class="card-link">Open course &rarr;</a>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>
