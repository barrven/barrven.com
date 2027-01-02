<?php

declare(strict_types=1);

namespace Modules\Account;

use Core\Db;
use Modules\Billing\Store as BillingStore;
use Modules\Quiz\CourseDrafts;
use Modules\Quiz\CourseStore;
use Modules\Quiz\PictureJobs;
use Modules\Quiz\QuestionStore;
use Modules\Quiz\StudyStore;
use Modules\Randomizer\EtudeJobs;
use Modules\Randomizer\EtudeLibrary;
use Modules\Randomizer\EtudeLimiter;
use Modules\Randomizer\StateStore;
use Modules\Tierlist\Store as TierlistStore;

/**
 * Deletes a site account and everything that belongs to it: each module that keeps data for
 * an account has an eraser here, and the account row goes last, so a module that fails leaves
 * the account in place and the deletion can simply be tried again. Visitor statistics are
 * not tied to accounts, and donations are kept (a payment record): neither is touched.
 */
final class AccountDeleter
{
    /** @param list<callable(int): void> $erasers */
    public function __construct(private readonly Store $store, private readonly array $erasers)
    {
    }

    /** The real erasers, one per module that stores something for an account. */
    public static function forSite(Store $store): self
    {
        return new self($store, [
            static fn (int $id) => (new TierlistStore())->deleteAllForUser($id),
            static fn (int $id) => (new StateStore(Db::module('randomizer')))->deleteFor($id),
            static fn (int $id) => (new EtudeLimiter(Db::module('randomizer'), 0, 0))->deleteFor($id),
            static fn (int $id) => (new EtudeJobs(Db::module('randomizer')))->deleteFor($id),
            static fn (int $id) => (new EtudeLibrary(Db::module('randomizer')))->deleteFor($id),
            static fn (int $id) => (new CourseStore(Db::module('quiz')))->deleteAllFor($id),
            static fn (int $id) => (new CourseDrafts(Db::module('quiz')))->deleteFor($id),
            static fn (int $id) => (new PictureJobs(Db::module('quiz')))->deleteFor($id),
            static fn (int $id) => (new StudyStore(Db::module('quiz')))->deleteFor($id),
            static fn (int $id) => (new QuestionStore(Db::module('quiz')))->deleteCommentsBy($id),
            static fn (int $id) => (new BillingStore())->deleteFor($id),
        ]);
    }

    public function delete(int $userId): void
    {
        foreach ($this->erasers as $erase) {
            $erase($userId);
        }
        $this->store->deleteUser($userId);
    }
}
