<?php

declare(strict_types=1);

namespace Modules\Donate;

/** Stripe could not be reached or is overloaded: the same request may be retried. */
final class StripeUnavailable extends \RuntimeException
{
}
