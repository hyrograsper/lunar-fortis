<?php

namespace Hyrograsper\LunarFortis\Data;

use Hyrograsper\LunarFortis\Enums\TransactionLookupStatus;

/**
 * The outcome of looking a transaction up by its transaction_api_id.
 *
 * NotFound only means Fortis had no record at the time of the lookup. A terminal
 * charge that is still waiting on the reader has no record yet, so NotFound is
 * not proof that the card was never charged.
 */
final readonly class TransactionLookup
{
    /** @param array<string, mixed>|null $transaction */
    private function __construct(
        public TransactionLookupStatus $status,
        public string $transactionApiId,
        public ?array $transaction = null,
        public ?string $error = null,
    ) {}

    /** @param array<string, mixed> $transaction */
    public static function found(string $transactionApiId, array $transaction): self
    {
        return new self(TransactionLookupStatus::Found, $transactionApiId, $transaction);
    }

    public static function notFound(string $transactionApiId): self
    {
        return new self(TransactionLookupStatus::NotFound, $transactionApiId);
    }

    public static function failed(string $transactionApiId, string $error): self
    {
        return new self(TransactionLookupStatus::Failed, $transactionApiId, error: $error);
    }

    public function wasFound(): bool
    {
        return $this->status === TransactionLookupStatus::Found;
    }

    public function wasNotFound(): bool
    {
        return $this->status === TransactionLookupStatus::NotFound;
    }

    public function lookupFailed(): bool
    {
        return $this->status === TransactionLookupStatus::Failed;
    }

    public function statusCode(): ?int
    {
        $statusCode = $this->transaction['status_code'] ?? null;

        if (! is_numeric($statusCode)) {
            return null;
        }

        return (int) $statusCode;
    }
}
