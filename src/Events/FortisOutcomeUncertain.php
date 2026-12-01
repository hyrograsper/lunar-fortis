<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Throwable;

/**
 * Fortis may or may not have moved money: a write was sent and no answer came
 * back. Check the transaction in Fortis before acting on it again.
 */
final readonly class FortisOutcomeUncertain
{
    use Dispatchable;

    public function __construct(
        public string $operation,
        public string $transactionId,
        public ?int $orderId,
        public Throwable $exception,
    ) {}
}
