<?php
declare(strict_types=1);

use Modules\Account\Auth;

/**
 * @var list<array{slug:string,title:string,description:string,sections:int,lessons:int}> $courses
 * @var array{id:int,username:string}|null $account  the signed-in site account (modules/account)
 */
?>
<div class="quiz" id="quiz-home">
    <p class="eyebrow">Study</p>
    <h1>Infini Quiz</h1>
    <p class="lede">Choose a course, then a lesson to be quizzed on it.</p>

<?php if ($account === null): ?>
    <p class="quiz-account-note">
        You can create your own quizzes when you're signed in with an account.
        <a href="<?= e(url(Auth::loginUrl('/quiz'))) ?>">Log in</a> or
        <a href="<?= e(url(Auth::registerUrl('/quiz'))) ?>">create an account</a>.
    </p>
<?php else: ?>
    <form class="quiz-account-note" method="post" action="<?= e(url('/account/logout')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="next" value="/quiz">
        Signed in as <strong><?= e($account['username']) ?></strong>. Making your own quizzes is coming soon.
        <button class="quiz-link-button" type="submit">Log out</button>
    </form>
<?php endif; ?>

    <?php if ($courses === []): ?>
        <p class="muted">No courses yet.</p>
    <?php else: ?>
        <div class="card-grid quiz-courses">
            <?php foreach ($courses as $course): ?>
                <div class="card">
                    <h3><?= e($course['title']) ?></h3>
                    <?php if ($course['description'] !== ''): ?>
                        <p><?= e($course['description']) ?></p>
                    <?php endif; ?>
                    <p class="quiz-course-count"><?= e($course['sections']) ?> sections &middot; <?= e($course['lessons']) ?> lessons</p>
                    <a href="<?= e(url('/quiz/' . $course['slug'])) ?>" class="card-link">Open course &rarr;</a>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
