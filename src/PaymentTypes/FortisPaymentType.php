<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\PaymentTypes;

use Hyrograsper\LunarFortis\Actions\Ledger\RecordFortisTransaction;
use Hyrograsper\LunarFortis\Actions\Payments\CaptureFortisPayment;
use Hyrograsper\LunarFortis\Actions\Payments\PlaceElementsPayment;
use Hyrograsper\LunarFortis\Actions\Payments\RefundFortisPayment;
use Lunar\Core\DataObjects\PaymentAuthorize;
use Lunar\Core\DataObjects\PaymentCapture;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\Events\PaymentAttemptEvent;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Transaction;
use Lunar\Core\PaymentTypes\AbstractPayment;
use Override;
use Throwable;

/**
 * Lunar's `fortis` payment driver for Fortis Elements payments. The manager
 * keeps one instance per driver for the life of the process, so every call
 * clears the cart, order and data it was given.
 */
final class FortisPaymentType extends AbstractPayment
{
    public function __construct(
        private readonly PlaceElementsPayment $place,
        private readonly CaptureFortisPayment $capture,
        private readonly RefundFortisPayment $refund,
    ) {}

    /**
     * Expects `withData(['reference' => <Fortis transaction id>])`.
     *
     * @throws Throwable when a failure is not a Fortis or Lunar failure
     */
    #[Override]
    public function authorize(): PaymentAuthorize
    {
        try {
            $cart = $this->cart ?? $this->order?->cart;

            if (! $cart instanceof Cart) {
                return $this->refuse('There is no cart to place.');
            }

            return $this->place->handle($cart, $this->data['reference'] ?? null, $this->allowPartialPayment);
        } finally {
            $this->forget();
        }
    }

    /**
     * @param  int  $amount
     *
     * @throws Throwable when a failure is not a Fortis failure
     */
    #[Override]
    public function capture(Transaction $transaction, $amount = 0): PaymentCapture
    {
        try {
            return $this->capture->handle($transaction, (int) $amount);
        } finally {
            $this->forget();
        }
    }

    /**
     * @param  ?string  $notes
     *
     * @throws Throwable when a failure is not a Fortis failure
     */
    #[Override]
    public function refund(Transaction $transaction, int $amount = 0, $notes = null): PaymentRefund
    {
        try {
            return $this->refund->handle($transaction, $amount, is_string($notes) ? $notes : null);
        } finally {
            $this->forget();
        }
    }

    private function refuse(string $message): PaymentAuthorize
    {
        $result = new PaymentAuthorize(false, $message, null, RecordFortisTransaction::DRIVER);

        PaymentAttemptEvent::dispatch($result);

        return $result;
    }

    private function forget(): void
    {
        $this->cart = null;
        $this->order = null;
        $this->data = [];
        $this->allowPartialPayment = false;
    }
}
