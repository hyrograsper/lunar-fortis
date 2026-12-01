<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Actions\Payments;

use Hyrograsper\Fortis\Data\FortisTransaction;
use Hyrograsper\Fortis\Exceptions\FortisOutcomeUnknown;
use Hyrograsper\Fortis\Exceptions\InvalidFortisResponse;
use Hyrograsper\Fortis\Fortis;
use Hyrograsper\LunarFortis\Actions\Ledger\RecordFortisTransaction;
use Hyrograsper\LunarFortis\Support\FortisAmounts;
use Hyrograsper\LunarFortis\Support\FortisFailure;
use Hyrograsper\LunarFortis\Support\LedgerType;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Throwable;

/**
 * Refunds a Fortis capture. Each deliberate attempt gets its own
 * transaction_api_id, built from the capture's Fortis id and an attempt count
 * kept on the capture, so a resend after an unknown outcome reuses the id and
 * Fortis reports the earlier refund instead of taking a second one. The Fortis
 * id keeps it unique across every store that shares the Fortis location.
 */
final readonly class RefundFortisPayment
{
    public const string ATTEMPTS = 'fortis_refund_attempts';

    public function __construct(
        private Fortis $fortis,
        private FortisAmounts $amounts,
        private RecordFortisTransaction $record,
        private FortisFailure $failure,
    ) {}

    /**
     * @throws Throwable when the failure is not a Fortis failure
     */
    public function handle(Transaction $capture, int $amount, ?string $notes = null): PaymentRefund
    {
        $order = $capture->order;

        if (! $order instanceof Order) {
            return new PaymentRefund(false, 'The transaction has no order.');
        }

        if ($capture->type !== LedgerType::Capture->value || ! $capture->success) {
            return new PaymentRefund(false, 'Only a successful Fortis capture can be refunded.');
        }

        if ($amount <= 0) {
            return new PaymentRefund(false, 'The refund amount must be greater than zero.');
        }

        $currency = $this->amounts->settlementCurrency($order);

        if (! $currency instanceof Currency) {
            return new PaymentRefund(false, "Fortis does not settle in {$order->currency_code}.");
        }

        $attempt = $this->attempts($capture) + 1;

        try {
            $refund = $this->fortis->refundTransaction(
                $capture->reference,
                $this->amounts->toFortis($amount, $currency),
                "lf-rf-{$capture->reference}-{$attempt}",
            );
        } catch (FortisOutcomeUnknown|InvalidFortisResponse $exception) {
            return new PaymentRefund(false, $this->failure->describe($exception, 'refund', $capture->reference, $order->id));
        } catch (Throwable $exception) {
            $message = $this->failure->describe($exception, 'refund', $capture->reference, $order->id);

            $this->countAttempt($capture, $attempt);

            return new PaymentRefund(false, $message);
        }

        $this->countAttempt($capture, $attempt);

        return $this->settle($order, $currency, $capture, $refund, $notes);
    }

    private function settle(Order $order, Currency $currency, Transaction $capture, FortisTransaction $refund, ?string $notes): PaymentRefund
    {
        if (! $refund->isRefunded()) {
            return new PaymentRefund(false, $this->failure->declined($refund, 'Fortis declined the refund.'), reference: $refund->id);
        }

        $transaction = $this->record->handle($order, $currency, $refund, LedgerType::Refund, $capture, $notes);

        return new PaymentRefund(true, transaction: $transaction, reference: $refund->id);
    }

    private function attempts(Transaction $capture): int
    {
        $attempts = $capture->meta[self::ATTEMPTS] ?? 0;

        return is_int($attempts) ? $attempts : 0;
    }

    private function countAttempt(Transaction $capture, int $attempt): void
    {
        $meta = $capture->meta ?? [];
        $meta[self::ATTEMPTS] = $attempt;

        $capture->meta = $meta;
        $capture->save();
    }
}
