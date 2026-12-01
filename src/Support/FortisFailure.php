<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Support;

use Hyrograsper\Fortis\Data\FortisTransaction;
use Hyrograsper\Fortis\Exceptions\FortisApiException;
use Hyrograsper\Fortis\Exceptions\FortisConnectionException;
use Hyrograsper\Fortis\Exceptions\FortisOutcomeUnknown;
use Hyrograsper\Fortis\Exceptions\InvalidFortisResponse;
use Hyrograsper\LunarFortis\Events\FortisOutcomeUncertain;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Turns a failed Fortis write into a message for the admin, and reports a
 * write whose outcome is unknown instead of letting it throw: a driver call
 * runs inside Lunar's order transaction, and an exception would roll back the
 * only local trace of money Fortis may have moved.
 */
final readonly class FortisFailure
{
    public const string UNCERTAIN = 'Fortis did not confirm the outcome. Check the transaction in Fortis before trying again.';

    /**
     * @throws Throwable when the failure is not a Fortis or argument failure
     */
    public function describe(Throwable $exception, string $operation, string $transactionId, ?int $orderId): string
    {
        if ($exception instanceof FortisOutcomeUnknown || $exception instanceof InvalidFortisResponse) {
            Log::error("LunarFortis: The outcome of a Fortis {$operation} is unknown", [
                'transaction_id' => $transactionId,
                'order_id' => $orderId,
                'exception' => $exception->getMessage(),
            ]);

            FortisOutcomeUncertain::dispatch($operation, $transactionId, $orderId, $exception);

            return self::UNCERTAIN;
        }

        if ($exception instanceof FortisApiException) {
            return $this->rejection($exception);
        }

        if ($exception instanceof FortisConnectionException) {
            return 'Fortis could not be reached. Nothing was sent; try again.';
        }

        if ($exception instanceof InvalidArgumentException) {
            return $exception->getMessage();
        }

        throw $exception;
    }

    private function rejection(FortisApiException $exception): string
    {
        $messages = array_merge(...array_values($exception->fieldErrors()));

        if ($messages !== []) {
            return implode(' ', $messages);
        }

        return $exception->detail ?? $exception->getMessage();
    }

    public function declined(FortisTransaction $transaction, string $fallback): string
    {
        return $transaction->verbiage ?? $fallback;
    }
}
