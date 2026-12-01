<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Actions\Payments;

use Hyrograsper\Fortis\Fortis;
use Hyrograsper\LunarFortis\Actions\Ledger\RecordFortisTransaction;
use Hyrograsper\LunarFortis\Support\FortisAmounts;
use Hyrograsper\LunarFortis\Support\FortisFailure;
use Hyrograsper\LunarFortis\Support\LedgerType;
use Lunar\Core\DataObjects\PaymentCapture;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Throwable;

/**
 * Captures a Fortis authorization. Runs inside Lunar's CaptureOrder
 * transaction, so once Fortis confirms it records the capture and returns;
 * it never throws for a Fortis failure.
 */
final readonly class CaptureFortisPayment
{
    public function __construct(
        private Fortis $fortis,
        private FortisAmounts $amounts,
        private RecordFortisTransaction $record,
        private FortisFailure $failure,
    ) {}

    /**
     * @throws Throwable when the failure is not a Fortis failure
     */
    public function handle(Transaction $intent, int $amount): PaymentCapture
    {
        $order = $intent->order;

        if (! $order instanceof Order) {
            return new PaymentCapture(false, 'The transaction has no order.');
        }

        if ($intent->type !== LedgerType::Intent->value || ! $intent->success) {
            return new PaymentCapture(false, 'Only a successful Fortis authorization can be captured.');
        }

        $currency = $this->amounts->settlementCurrency($order);

        if (! $currency instanceof Currency) {
            return new PaymentCapture(false, "Fortis does not settle in {$order->currency_code}.");
        }

        $amount = $amount > 0 ? $amount : $intent->amount;

        try {
            $captured = $this->fortis->captureTransaction(
                $intent->reference,
                $this->amounts->toFortis($amount, $currency),
                orderNumber: $order->reference,
            );
        } catch (Throwable $exception) {
            return new PaymentCapture(false, $this->failure->describe($exception, 'capture', $intent->reference, $order->id));
        }

        if (! $captured->isCaptured() || $captured->id !== $intent->reference) {
            return new PaymentCapture(false, $this->failure->declined($captured, 'Fortis declined the capture.'));
        }

        $this->record->handle($order, $currency, $captured, LedgerType::Capture, $intent);

        return new PaymentCapture(true, 'Payment captured.');
    }
}
