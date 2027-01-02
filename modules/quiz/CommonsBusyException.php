<?php

declare(strict_types=1);

namespace Modules\Quiz;

/** Wikimedia Commons turned a request away for now; the same request may work a little later. */
final class CommonsBusyException extends \RuntimeException
{
}
