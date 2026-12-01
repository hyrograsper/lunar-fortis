<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Actions\Ledger;

use Hyrograsper\Fortis\Data\FortisTransaction;
use Hyrograsper\Fortis\Enums\StatusCode;
use Hyrograsper\LunarFortis\Support\FortisAmounts;
use Hyrograsper\LunarFortis\Support\LedgerType;
use Illuminate\Support\Str;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;

/**
 * Writes one Fortis outcome to the Lunar ledger. Only confirmed outcomes are
 * recorded: an approved authorization, capture or refund.
 */
final readonly class RecordFortisTransaction
{
    public const string DRIVER = 'fortis';

    private const array META_FIELDS = [
        'status_code',
        'reason_code_id',
        'auth_code',
        'auth_amount',
        'avs',
        'cvv_response',
        'first_six',
        'payment_method',
        'entry_mode_id',
        'transaction_api_id',
        'transaction_batch_id',
        'verbiage',
    ];

    public function __construct(private FortisAmounts $amounts) {}

    public function handle(
        Order $order,
        Currency $currency,
        FortisTransaction $fortis,
        LedgerType $type,
        ?Transaction $parent = null,
        ?string $notes = null,
    ): Transaction {
        $transaction = new Transaction([
            'order_id' => $order->id,
            'parent_transaction_id' => $parent?->id,
            'success' => true,
            'type' => $type->value,
            'driver' => self::DRIVER,
            'amount' => $this->amounts->fromFortis((int) $fortis->transactionAmount, $currency),
            'reference' => $fortis->id,
            'status' => $this->status($fortis),
            'notes' => $notes,
            'card_type' => $fortis->accountType ?? $parent?->card_type,
            'last_four' => $fortis->lastFour ?? $parent?->last_four,
            'meta' => $this->meta($fortis),
        ]);

        if ($type === LedgerType::Capture) {
            $transaction->setAttribute('captured_at', now());
        }

        $transaction->save();

        return $transaction;
    }

    private function status(FortisTransaction $fortis): string
    {
        $status = $fortis->status();

        if (! $status instanceof StatusCode) {
            return 'unknown';
        }

        return Str::snake($status->name);
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(FortisTransaction $fortis): array
    {
        $meta = [];

        foreach (self::META_FIELDS as $field) {
            $value = $fortis->attributes[$field] ?? null;

            if ($value === null) {
                continue;
            }

            $meta[$field] = $value;
        }

        return $meta;
    }
}
