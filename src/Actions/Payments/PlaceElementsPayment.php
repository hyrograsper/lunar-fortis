<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Actions\Payments;

use Hyrograsper\Fortis\Data\FortisTransaction;
use Hyrograsper\Fortis\Data\TransactionReference;
use Hyrograsper\Fortis\Enums\StatusCode;
use Hyrograsper\Fortis\Enums\TransactionExpand;
use Hyrograsper\Fortis\Exceptions\FortisApiException;
use Hyrograsper\Fortis\Exceptions\FortisConnectionException;
use Hyrograsper\Fortis\Exceptions\FortisOutcomeUnknown;
use Hyrograsper\Fortis\Exceptions\InvalidFortisResponse;
use Hyrograsper\Fortis\Fortis;
use Hyrograsper\LunarFortis\Actions\Ledger\RecordFortisTransaction;
use Hyrograsper\LunarFortis\Models\FortisPaymentIntent;
use Hyrograsper\LunarFortis\Support\FortisAmounts;
use Hyrograsper\LunarFortis\Support\FortisFailure;
use Hyrograsper\LunarFortis\Support\LedgerType;
use Hyrograsper\LunarFortis\Support\PaymentLock;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Lunar\Core\DataObjects\PaymentAuthorize;
use Lunar\Core\Events\PaymentAttemptEvent;
use Lunar\Core\Exceptions\LunarException;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Throwable;

/**
 * Places a cart's order on a payment the browser took with Fortis Elements.
 *
 * Nothing the browser reports is trusted: the transaction is read from Fortis
 * and must carry a transaction_api_id issued to this cart, match the order's
 * total, and not be refunded. The payment is recorded before the order is
 * placed. A repeat call for a placed order returns it, and a call after an
 * interrupted placement continues it.
 */
final readonly class PlaceElementsPayment
{
    private const string TRANSACTION_ID = '/\A[0-9a-f]{24}\z/i';

    public function __construct(
        private Fortis $fortis,
        private FortisAmounts $amounts,
        private RecordFortisTransaction $record,
        private CaptureFortisPayment $capture,
        private FortisFailure $failure,
        private PaymentLock $lock,
        private Repository $config,
    ) {}

    /**
     * @throws Throwable when a failure is not a Fortis or Lunar failure
     */
    public function handle(Cart $cart, mixed $reference, bool $allowPartialPayment = false): PaymentAuthorize
    {
        if (! is_string($reference) || preg_match(self::TRANSACTION_ID, $reference) !== 1) {
            return $this->refuse('The payment reference is not valid.');
        }

        $lock = $this->lock->forCart($cart);

        if ($lock->get() !== true) {
            return $this->refuse('This payment is already being processed.');
        }

        try {
            return $this->place($cart, $reference, $allowPartialPayment);
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws Throwable
     */
    private function place(Cart $cart, string $reference, bool $allowPartialPayment): PaymentAuthorize
    {
        $recorded = $this->recorded($reference);

        if ($recorded instanceof Transaction) {
            return $this->resume($cart, $recorded);
        }

        $fortis = $this->lookUp($reference);

        if (! $fortis instanceof FortisTransaction) {
            return $this->refuse('The payment could not be verified with Fortis.');
        }

        $rejection = $this->rejection($cart, $fortis, $reference);

        if ($rejection !== null) {
            return $this->refuse($rejection);
        }

        $order = $this->draftOrder($cart);

        if (is_string($order)) {
            $this->voidRefusedHold($cart, $fortis);

            return $this->refuse($order);
        }

        $currency = $this->amounts->settlementCurrency($order);

        if (! $currency instanceof Currency) {
            $this->voidRefusedHold($cart, $fortis);

            return $this->refuse("Fortis does not settle in {$order->currency_code}.", $order);
        }

        $mismatch = $this->mismatch($order, $currency, $fortis, $allowPartialPayment);

        if ($mismatch !== null) {
            $this->voidRefusedHold($cart, $fortis);

            return $this->refuse($mismatch, $order);
        }

        $this->claim($cart, $fortis, $order);

        if ($fortis->status() === StatusCode::AuthOnly) {
            return $this->settleAuthorization($order, $this->record->handle($order, $currency, $fortis, LedgerType::Intent));
        }

        $this->record->handle($order, $currency, $fortis, LedgerType::Capture);

        return $this->placeOrder($order, 'Payment captured.');
    }

    /**
     * @throws Throwable
     */
    private function resume(Cart $cart, Transaction $recorded): PaymentAuthorize
    {
        $order = Order::query()
            ->whereKey($recorded->order_id)
            ->whereBelongsTo($cart)
            ->first();

        if (! $order instanceof Order) {
            return $this->refuse('This payment has already been used.');
        }

        if ($order->isPlaced()) {
            return $this->succeed($order, 'Payment already placed.');
        }

        if ($recorded->type === LedgerType::Capture->value) {
            return $this->placeOrder($order, 'Payment captured.');
        }

        return $this->settleAuthorization($order, $recorded);
    }

    /**
     * @throws Throwable
     */
    private function settleAuthorization(Order $order, Transaction $intent): PaymentAuthorize
    {
        if (! $this->capturesAutomatically()) {
            return $this->placeOrder($order, 'Payment authorized.');
        }

        $capture = $this->capture->handle($intent, $intent->amount);

        if ($capture->success) {
            return $this->placeOrder($order, 'Payment captured.');
        }

        if ($capture->message === FortisFailure::UNCERTAIN) {
            return $this->refuse($capture->message, $order);
        }

        return $this->reconcile($order, $intent, $capture->message);
    }

    /**
     * A capture failed with a definite answer. Fortis's own record decides what
     * happened: an earlier capture may have gone through, or the hold is still
     * open and is released so the customer can pay again.
     */
    private function reconcile(Order $order, Transaction $intent, string $message): PaymentAuthorize
    {
        $fortis = $this->lookUp($intent->reference);

        if ($fortis?->status() === StatusCode::AuthOnly) {
            $this->void($intent->reference);

            $fortis = $this->lookUp($intent->reference);
        }

        if (! $fortis instanceof FortisTransaction || $fortis->id !== $intent->reference) {
            return $this->refuse($message, $order);
        }

        if ($fortis->isCaptured()) {
            return $this->recordEarlierCapture($order, $intent, $fortis);
        }

        if ($fortis->status() === StatusCode::Voided || $fortis->isDeclined()) {
            $intent->update(['success' => false, 'status' => $fortis->isDeclined() ? 'declined' : 'voided']);
        }

        return $this->refuse($message, $order);
    }

    private function recordEarlierCapture(Order $order, Transaction $intent, FortisTransaction $fortis): PaymentAuthorize
    {
        $currency = $this->amounts->settlementCurrency($order);

        if (! $currency instanceof Currency) {
            return $this->refuse("Fortis does not settle in {$order->currency_code}.", $order);
        }

        $this->record->handle($order, $currency, $fortis, LedgerType::Capture, $intent);

        if ($fortis->transactionAmount !== $this->amounts->toFortis($order->total, $currency)) {
            return $this->refuse('Fortis captured an amount that does not match the order total.', $order);
        }

        return $this->placeOrder($order, 'Payment captured.');
    }

    private function recorded(string $reference): ?Transaction
    {
        return Transaction::query()
            ->useWritePdo()
            ->where('driver', RecordFortisTransaction::DRIVER)
            ->where('reference', $reference)
            ->where('success', true)
            ->whereIn('type', [LedgerType::Intent->value, LedgerType::Capture->value])
            ->orderByRaw("case when type = 'capture' then 0 else 1 end")
            ->first();
    }

    private function lookUp(string $reference): ?FortisTransaction
    {
        try {
            return $this->fortis->getTransaction($reference, TransactionExpand::TransactionReferences);
        } catch (FortisApiException|FortisConnectionException|FortisOutcomeUnknown|InvalidFortisResponse $exception) {
            Log::warning("LunarFortis: Unable to read an Elements transaction: {$exception->getMessage()}", [
                'transaction_id' => $reference,
            ]);

            return null;
        }
    }

    private function rejection(Cart $cart, FortisTransaction $fortis, string $reference): ?string
    {
        if ($fortis->id !== $reference) {
            return 'The payment could not be verified with Fortis.';
        }

        if ($fortis->isDeclined()) {
            return $this->failure->declined($fortis, 'The payment was declined.');
        }

        if ($fortis->status() !== StatusCode::AuthOnly && ! $fortis->isCaptured()) {
            return 'The payment is not in a state that can be accepted.';
        }

        if ($this->bindingRequired() && ! $this->issuedTo($cart, $fortis)) {
            Log::warning('LunarFortis: Refused an Elements transaction that was not issued for this cart', [
                'transaction_id' => $reference,
                'cart_id' => $cart->id,
            ]);

            return 'The payment could not be verified with Fortis.';
        }

        return null;
    }

    private function draftOrder(Cart $cart): Order|string
    {
        if ($cart->hasCompletedOrders()) {
            return 'This cart already has a placed order.';
        }

        $draft = Order::query()
            ->whereBelongsTo($cart)
            ->whereNull('placed_at')
            ->first();

        if ($draft instanceof Order && $this->hasPayment($draft)) {
            return 'This order already has a payment.';
        }

        try {
            return $cart->createOrder(orderIdToUpdate: $draft?->id);
        } catch (LunarException $exception) {
            return $exception->getMessage();
        }
    }

    private function mismatch(Order $order, Currency $currency, FortisTransaction $fortis, bool $allowPartialPayment): ?string
    {
        if ($this->hasRefund($fortis)) {
            return 'This payment has been refunded.';
        }

        $amount = $fortis->transactionAmount;
        $total = $this->amounts->toFortis($order->total, $currency);

        if ($amount === null || $amount <= 0) {
            return 'The payment amount could not be verified.';
        }

        if ($allowPartialPayment && $amount <= $total) {
            return null;
        }

        if ($amount !== $total) {
            return 'The payment amount does not match the order total.';
        }

        return null;
    }

    private function hasRefund(FortisTransaction $fortis): bool
    {
        return array_any($fortis->transactionReferences, fn (TransactionReference $reference): bool => $reference->referenceType === 'refund' && $this->refersTo($reference, $fortis));
    }

    private function refersTo(TransactionReference $reference, FortisTransaction $fortis): bool
    {
        return $reference->previousTransactionId === $fortis->id;
    }

    private function hasPayment(Order $order): bool
    {
        return Transaction::query()
            ->useWritePdo()
            ->where('order_id', $order->id)
            ->whereIn('type', [LedgerType::Intent->value, LedgerType::Capture->value])
            ->where('success', true)
            ->exists();
    }

    private function issuedTo(Cart $cart, FortisTransaction $fortis): bool
    {
        if ($fortis->transactionApiId === null) {
            return false;
        }

        return FortisPaymentIntent::query()
            ->useWritePdo()
            ->where('cart_id', $cart->id)
            ->where('transaction_api_id', $fortis->transactionApiId)
            ->where(fn (Builder $query): Builder => $query->whereNull('transaction_id')->orWhere('transaction_id', $fortis->id))
            ->exists();
    }

    private function claim(Cart $cart, FortisTransaction $fortis, Order $order): void
    {
        FortisPaymentIntent::query()
            ->where('cart_id', $cart->id)
            ->where('transaction_api_id', $fortis->transactionApiId)
            ->update(['transaction_id' => $fortis->id, 'order_id' => $order->id]);
    }

    /**
     * Releases a hold this cart was issued and that no order records, so a
     * refused payment does not keep the customer's funds on hold.
     */
    private function voidRefusedHold(Cart $cart, FortisTransaction $fortis): void
    {
        if ($fortis->status() !== StatusCode::AuthOnly) {
            return;
        }

        if (! $this->issuedTo($cart, $fortis)) {
            return;
        }

        $this->void($fortis->id);
    }

    private function void(string $transactionId): void
    {
        try {
            $this->fortis->voidTransaction($transactionId);
        } catch (Throwable $exception) {
            Log::error("LunarFortis: Unable to void a refused Fortis hold: {$exception->getMessage()}", [
                'transaction_id' => $transactionId,
            ]);

            return;
        }

        Log::info('LunarFortis: Voided a refused Fortis hold', ['transaction_id' => $transactionId]);
    }

    private function placeOrder(Order $order, string $message): PaymentAuthorize
    {
        $order->placed_at = now();
        $order->save();

        return $this->succeed($order, $message);
    }

    private function succeed(Order $order, string $message): PaymentAuthorize
    {
        return $this->dispatch(new PaymentAuthorize(true, $message, $order->id, RecordFortisTransaction::DRIVER));
    }

    private function refuse(string $message, ?Order $order = null): PaymentAuthorize
    {
        return $this->dispatch(new PaymentAuthorize(false, $message, $order?->id, RecordFortisTransaction::DRIVER));
    }

    private function dispatch(PaymentAuthorize $result): PaymentAuthorize
    {
        PaymentAttemptEvent::dispatch($result);

        return $result;
    }

    private function capturesAutomatically(): bool
    {
        return $this->config->get('lunar-fortis.policy', 'automatic') !== 'manual';
    }

    private function bindingRequired(): bool
    {
        return filter_var($this->config->get('lunar-fortis.elements.require_transaction_binding') ?? true, FILTER_VALIDATE_BOOLEAN);
    }
}
