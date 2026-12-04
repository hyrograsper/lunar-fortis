<?php

namespace Hyrograsper\LunarFortis\Events;

use Hyrograsper\LunarFortis\Data\TransactionPostback;
use Hyrograsper\LunarFortis\Enums\StatusCode;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched for every accepted Fortis transaction postback, after the package
 * has re-read the transaction from the API.
 *
 * Fortis may deliver the same change more than once and in any order, so this
 * can fire repeatedly for one transaction. $transaction is the current record,
 * so an older delivery still carries the newest state; use the transaction id
 * and modified_ts to skip changes you have already handled.
 */
class TransactionPostbackReceived
{
    use Dispatchable;

    /** @param array<string, mixed> $transaction the transaction as re-read from Fortis */
    public function __construct(
        public readonly TransactionPostback $postback,
        public readonly array $transaction,
    ) {}

    public function transactionId(): string
    {
        return $this->postback->transactionId;
    }

    public function transactionApiId(): ?string
    {
        $transactionApiId = $this->transaction['transaction_api_id'] ?? null;

        if (! is_string($transactionApiId)) {
            return $this->postback->transactionApiId;
        }

        if ($transactionApiId === '') {
            return $this->postback->transactionApiId;
        }

        return $transactionApiId;
    }

    public function statusCode(): ?int
    {
        $statusCode = $this->transaction['status_code'] ?? null;

        if (! is_numeric($statusCode)) {
            return null;
        }

        return (int) $statusCode;
    }

    /** Null for a status the package has no case for; statusCode() still has the raw value. */
    public function status(): ?StatusCode
    {
        $statusCode = $this->statusCode();

        if ($statusCode === null) {
            return null;
        }

        return StatusCode::tryFrom($statusCode);
    }

    public function modifiedTs(): ?int
    {
        $modifiedTs = $this->transaction['modified_ts'] ?? null;

        if (! is_numeric($modifiedTs)) {
            return null;
        }

        return (int) $modifiedTs;
    }
}
