<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Hyrograsper\LunarFortis\Events\FortisOutcomeUncertain;
use Hyrograsper\LunarFortis\Models\FortisPaymentIntent;
use Hyrograsper\LunarFortis\Support\FortisFailure;
use Hyrograsper\LunarFortis\Support\PaymentLock;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Lunar\Core\DataObjects\PaymentAuthorize;
use Lunar\Core\Events\PaymentAttemptEvent;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\CartAddress;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Lunar\Core\States\Order\Payment\Authorized;
use Lunar\Core\States\Order\Payment\Paid;
use Lunar\Core\States\Order\Payment\PartiallyPaid;

const SALE = '0000000000000000000000a4';
const AUTH = '0000000000000000000000a1';

function place(Cart $cart, mixed $reference, bool $partial = false): PaymentAuthorize
{
    return Payments::driver('fortis')
        ->cart($cart)
        ->withData(['reference' => $reference])
        ->allowPartialPayment($partial)
        ->authorize();
}

/**
 * The Fortis transaction for a cart: its total, and an id issued to it.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function paidFor(Cart $cart, array $data = []): array
{
    return array_replace([
        'transaction_amount' => cartTotal($cart),
        'transaction_api_id' => issueTransactionApiId($cart),
    ], $data);
}

function voidResponse(): mixed
{
    return fortisTransaction('void');
}

function placedOrder(Cart $cart): ?Order
{
    return Order::query()->whereBelongsTo($cart)->whereNotNull('placed_at')->first();
}

function ledger(): array
{
    return Transaction::query()->orderBy('id')->get()
        ->map(fn (Transaction $transaction): string => "{$transaction->type}:{$transaction->reference}:".($transaction->success ? 'ok' : 'failed'))
        ->all();
}

it('places a captured Elements sale on the cart\'s order', function (): void {
    Event::fake([PaymentAttemptEvent::class]);
    $cart = orderableCart();
    $sale = paidFor($cart);
    $requests = fakeFortis([fortisTransaction('sale', $sale)]);

    $result = place($cart, SALE);
    $order = placedOrder($cart);

    expect($result)
        ->success->toBeTrue()
        ->message->toBe('Payment captured.')
        ->orderId->toBe($order?->id)
        ->paymentType->toBe('fortis')
        ->and(fortisRequestLines($requests))->toBe(['GET /v1/transactions/'.SALE])
        ->and($requests[0]->url())->toContain('expand=transaction_references')
        ->and(ledger())->toBe(['capture:'.SALE.':ok'])
        ->and($order?->payment_status)->toBeInstanceOf(Paid::class)
        ->and(FortisPaymentIntent::query()->sole())
        ->transaction_api_id->toBe($sale['transaction_api_id'])
        ->transaction_id->toBe(SALE)
        ->order_id->toBe($order?->id);

    Event::assertDispatched(PaymentAttemptEvent::class, fn (PaymentAttemptEvent $event): bool => $event->paymentAuthorize === $result);
});

it('records the payment before it stamps the order placed', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart))]);
    $placedWhenRecorded = null;

    Transaction::created(function (Transaction $transaction) use (&$placedWhenRecorded): void {
        $placedWhenRecorded = Order::query()->find($transaction->order_id)?->placed_at;
    });

    place($cart, SALE);

    expect($placedWhenRecorded)->toBeNull()
        ->and(placedOrder($cart))->not->toBeNull();
});

it('captures an authorization before placing the order', function (): void {
    $cart = orderableCart();
    $total = cartTotal($cart);
    $requests = fakeFortis([
        fortisTransaction('auth-only', paidFor($cart)),
        fortisTransaction('capture', ['transaction_amount' => $total]),
    ]);

    $result = place($cart, AUTH);
    $order = placedOrder($cart);

    expect($result->success)->toBeTrue()
        ->and($result->message)->toBe('Payment captured.')
        ->and(fortisRequestLines($requests))->toBe([
            'GET /v1/transactions/'.AUTH,
            'PATCH /v1/transactions/'.AUTH.'/auth-complete',
        ])
        ->and($requests[1]['transaction_amount'])->toBe($total)
        ->and($requests[1]['order_number'])->toBe($order?->reference)
        ->and(ledger())->toBe(['intent:'.AUTH.':ok', 'capture:'.AUTH.':ok'])
        ->and($order?->payment_status)->toBeInstanceOf(Paid::class);
});

it('places the order on the authorization under the manual policy', function (): void {
    config()->set('lunar-fortis.policy', 'manual');
    $cart = orderableCart();
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart))]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeTrue()
        ->and($result->message)->toBe('Payment authorized.')
        ->and($requests)->toHaveCount(1)
        ->and(ledger())->toBe(['intent:'.AUTH.':ok'])
        ->and(placedOrder($cart)?->payment_status)->toBeInstanceOf(Authorized::class);
});

it('refuses a malformed reference without asking Fortis', function (mixed $reference): void {
    $cart = orderableCart();
    $requests = fakeFortis([]);

    $result = place($cart, $reference);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('The payment reference is not valid.')
        ->and($requests)->toHaveCount(0)
        ->and(Order::query()->count())->toBe(0);
})->with([
    'missing' => [null],
    'not a string' => [12345],
    'too short' => ['0000000000000000000000a'],
    'too long' => ['0000000000000000000000a10'],
    'not hex' => ['000000000000000000000zz1'],
    'with a path' => ['0000000000000000000000a1/void'],
]);

it('refuses a payment that was not issued to this cart, and leaves it alone', function (): void {
    $cart = orderableCart();
    $other = orderableCart();
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart, ['transaction_api_id' => issueTransactionApiId($other)]))]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('The payment could not be verified with Fortis.')
        ->and($requests)->toHaveCount(1)
        ->and(ledger())->toBe([]);
});

it('refuses a payment without a transaction_api_id', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart, ['transaction_api_id' => null]))]);

    expect(place($cart, SALE)->success)->toBeFalse();
});

it('refuses an id already claimed by another Fortis transaction', function (): void {
    $cart = orderableCart();
    $sale = paidFor($cart);
    FortisPaymentIntent::query()->update(['transaction_id' => '0000000000000000000000b1']);
    fakeFortis([fortisTransaction('sale', $sale)]);

    expect(place($cart, SALE)->success)->toBeFalse();
});

it('accepts an unbound payment when binding is turned off', function (): void {
    config()->set('lunar-fortis.elements.require_transaction_binding', false);
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', ['transaction_amount' => cartTotal($cart), 'transaction_api_id' => null])]);

    expect(place($cart, SALE)->success)->toBeTrue()
        ->and(FortisPaymentIntent::query()->count())->toBe(0);
});

it('refuses what Fortis reports for another id, declined, or not payable', function (array $data, string $message): void {
    $cart = orderableCart();
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart, $data))]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe($message)
        ->and($requests)->toHaveCount(1)
        ->and(Order::query()->count())->toBe(0);
})->with([
    'another id' => [['id' => '0000000000000000000000a9'], 'The payment could not be verified with Fortis.'],
    'declined' => [['status_code' => 301, 'verbiage' => 'INSUFFICIENT FUNDS'], 'INSUFFICIENT FUNDS'],
    'declined without verbiage' => [['status_code' => 301, 'verbiage' => null], 'The payment was declined.'],
    'voided' => [['status_code' => 201], 'The payment is not in a state that can be accepted.'],
    'refunded' => [['status_code' => 111], 'The payment is not in a state that can be accepted.'],
    'unknown status' => [['status_code' => null], 'The payment is not in a state that can be accepted.'],
]);

it('refuses a payment it cannot read from Fortis', function (mixed $failure): void {
    $cart = orderableCart();
    fakeFortis([$failure, $failure, $failure]);

    $result = place($cart, SALE);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('The payment could not be verified with Fortis.');
})->with([
    'not found' => [fn (): PromiseInterface => fortisError('not-voidable', 404)],
    'unreachable' => [7],
]);

it('refuses and voids an authorization for the wrong amount', function (int $offset): void {
    $cart = orderableCart();
    $requests = fakeFortis([
        fortisTransaction('auth-only', paidFor($cart, ['transaction_amount' => cartTotal($cart) + $offset])),
        voidResponse(),
    ]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('The payment amount does not match the order total.')
        ->and($result->orderId)->not->toBeNull()
        ->and(fortisRequestLines($requests))->toBe(['GET /v1/transactions/'.AUTH, 'PUT /v1/transactions/'.AUTH.'/void'])
        ->and(ledger())->toBe([])
        ->and(placedOrder($cart))->toBeNull();
})->with(['less' => [-1], 'more' => [1]]);

it('refuses a captured sale for the wrong amount without trying to void it', function (): void {
    $cart = orderableCart();
    $requests = fakeFortis([fortisTransaction('sale', paidFor($cart, ['transaction_amount' => 1])), voidResponse()]);

    expect(place($cart, SALE)->success)->toBeFalse()
        ->and($requests)->toHaveCount(1);
});

it('refuses a payment without an amount', function (?int $amount): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart, ['transaction_amount' => $amount]))]);

    expect(place($cart, SALE)->message)->toBe('The payment amount could not be verified.');
})->with(['missing' => [null], 'zero' => [0]]);

it('accepts a partial payment up to the total when partial payments are allowed', function (): void {
    $cart = orderableCart();
    $total = cartTotal($cart);
    fakeFortis([fortisTransaction('sale', paidFor($cart, ['transaction_amount' => $total - 100]))]);

    expect(place($cart, SALE, partial: true)->success)->toBeTrue()
        ->and(placedOrder($cart)?->payment_status)->toBeInstanceOf(PartiallyPaid::class);
});

it('refuses more than the total even when partial payments are allowed', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart, ['transaction_amount' => cartTotal($cart) + 1]))]);

    expect(place($cart, SALE, partial: true)->success)->toBeFalse();
});

it('refuses a sale Fortis shows a refund against', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale-expanded', paidFor($cart))]);

    expect(place($cart, SALE)->message)->toBe('This payment has been refunded.');
});

it('ignores references that are not refunds of this sale', function (): void {
    $cart = orderableCart();
    $references = fortisFixture('sale-expanded')['data']['transaction_references'];
    $references[0]['reference_type'] = 'void';
    $references[1]['previous_transaction_id'] = '0000000000000000000000b9';
    fakeFortis([fortisTransaction('sale-expanded', paidFor($cart, ['transaction_references' => $references]))]);

    expect(place($cart, SALE)->success)->toBeTrue();
});

it('refuses and voids an authorization in a currency Fortis does not settle in', function (): void {
    $gbp = Currency::factory()->create(['code' => 'GBP', 'default' => false, 'decimal_places' => 2]);
    $cart = orderableCart($gbp);
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart)), voidResponse()]);

    expect(place($cart, AUTH)->message)->toBe('Fortis does not settle in GBP.')
        ->and($requests)->toHaveCount(2);
});

it('allows one payment per order: a second authorization is refused and voided', function (): void {
    $cart = orderableCart();
    $order = $cart->createOrder();
    fortisIntent($order, ['reference' => '0000000000000000000000b1']);
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart)), voidResponse()]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('This order already has a payment.')
        ->and(fortisRequestLines($requests))->toContain('PUT /v1/transactions/'.AUTH.'/void');
});

it('refuses and voids a payment for a cart that already has a placed order', function (): void {
    $cart = orderableCart();
    $cart->createOrder()->update(['placed_at' => now()]);
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart)), voidResponse()]);

    expect(place($cart, AUTH)->message)->toBe('This cart already has a placed order.')
        ->and($requests)->toHaveCount(2);
});

it('refuses and voids when Lunar cannot create the order', function (): void {
    $cart = orderableCart();
    CartAddress::query()->where('type', 'billing')->delete();
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart->refresh())), voidResponse()]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeFalse()
        ->and($result->message)->not->toBe('')
        ->and($requests)->toHaveCount(2);
});

it('refuses and voids when Lunar cannot update the cart\'s draft order', function (): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    CartAddress::query()->where('type', 'billing')->delete();
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart->refresh())), voidResponse()]);

    expect(place($cart, AUTH)->success)->toBeFalse()
        ->and($requests)->toHaveCount(2)
        ->and($draft->refresh()->placed_at)->toBeNull();
});

it('places on the cart\'s existing draft order, brought up to date', function (): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    $draft->update(['total' => 1]);
    fakeFortis([fortisTransaction('sale', paidFor($cart))]);

    expect(place($cart, SALE)->orderId)->toBe($draft->id)
        ->and(Order::query()->count())->toBe(1)
        ->and($draft->refresh()->total)->toBe(cartTotal($cart));
});

it('keeps a refused authorization when Fortis does not confirm the void', function (): void {
    $cart = orderableCart();
    fakeFortis([
        fortisTransaction('auth-only', paidFor($cart, ['transaction_amount' => 1])),
        fortisError('not-voidable'),
    ]);

    expect(place($cart, AUTH)->message)->toBe('The payment amount does not match the order total.');
});

it('returns the placed order again for a repeat call, without asking Fortis', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart))]);
    $first = place($cart, SALE);
    $requests = fakeFortis([]);

    $repeat = place($cart, SALE);

    expect($repeat->success)->toBeTrue()
        ->and($repeat->message)->toBe('Payment already placed.')
        ->and($repeat->orderId)->toBe($first->orderId)
        ->and($requests)->toHaveCount(0)
        ->and(ledger())->toBe(['capture:'.SALE.':ok']);
});

it('refuses a payment another cart already used', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart))]);
    place($cart, SALE);
    $requests = fakeFortis([]);

    $result = place(orderableCart(), SALE);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('This payment has already been used.')
        ->and($requests)->toHaveCount(0);
});

it('finishes a placement that stopped after the capture was recorded', function (): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    fortisIntent($draft, ['reference' => AUTH]);
    fortisIntent($draft, ['reference' => AUTH, 'type' => 'capture']);
    $requests = fakeFortis([]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeTrue()
        ->and($result->orderId)->toBe($draft->id)
        ->and($requests)->toHaveCount(0)
        ->and($draft->refresh()->placed_at)->not->toBeNull();
});

it('captures a recorded authorization that was never captured, then places', function (): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    fortisIntent($draft, ['reference' => AUTH, 'amount' => $draft->total]);
    $requests = fakeFortis([fortisTransaction('capture', ['transaction_amount' => $draft->total])]);

    expect(place($cart, AUTH)->success)->toBeTrue()
        ->and(fortisRequestLines($requests))->toBe(['PATCH /v1/transactions/'.AUTH.'/auth-complete'])
        ->and($draft->refresh()->placed_at)->not->toBeNull();
});

it('releases the hold when the automatic capture is declined, so the customer can pay again', function (): void {
    $cart = orderableCart();
    $sale = paidFor($cart);
    $requests = fakeFortis([
        fortisTransaction('auth-only', $sale),
        fortisTransaction('capture', ['status_code' => 301, 'verbiage' => 'DECLINED']),
        fortisTransaction('auth-only', $sale),
        voidResponse(),
        fortisTransaction('void', $sale),
    ]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('DECLINED')
        ->and($result->orderId)->not->toBeNull()
        ->and(fortisRequestLines($requests))->toBe([
            'GET /v1/transactions/'.AUTH,
            'PATCH /v1/transactions/'.AUTH.'/auth-complete',
            'GET /v1/transactions/'.AUTH,
            'PUT /v1/transactions/'.AUTH.'/void',
            'GET /v1/transactions/'.AUTH,
        ])
        ->and(ledger())->toBe(['intent:'.AUTH.':failed'])
        ->and(Transaction::query()->sole()->status)->toBe('voided');

    fakeFortis([fortisTransaction('sale', paidFor($cart))]);

    expect(place($cart, SALE)->success)->toBeTrue();
});

it('keeps the authorization while Fortis still holds it after a refused void', function (): void {
    $cart = orderableCart();
    $sale = paidFor($cart);
    fakeFortis([
        fortisTransaction('auth-only', $sale),
        fortisTransaction('capture', ['status_code' => 301]),
        fortisTransaction('auth-only', $sale),
        fortisError('not-voidable'),
        fortisTransaction('auth-only', $sale),
    ]);

    place($cart, AUTH);

    expect(ledger())->toBe(['intent:'.AUTH.':ok']);
});

it('records a capture that already went through when Fortis rejects the resend', function (): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    fortisIntent($draft, ['reference' => AUTH, 'amount' => $draft->total]);
    $requests = fakeFortis([
        fortisError('capture-not-auth-only'),
        fortisTransaction('capture', ['transaction_amount' => $draft->total]),
    ]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeTrue()
        ->and($result->message)->toBe('Payment captured.')
        ->and(fortisRequestLines($requests))->not->toContain('PUT /v1/transactions/'.AUTH.'/void')
        ->and(ledger())->toBe(['intent:'.AUTH.':ok', 'capture:'.AUTH.':ok'])
        ->and($draft->refresh()->placed_at)->not->toBeNull();
});

it('records but does not place an earlier capture for the wrong amount', function (): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    fortisIntent($draft, ['reference' => AUTH, 'amount' => $draft->total]);
    fakeFortis([fortisError('capture-not-auth-only'), fortisTransaction('capture', ['transaction_amount' => 1])]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('Fortis captured an amount that does not match the order total.')
        ->and(ledger())->toBe(['intent:'.AUTH.':ok', 'capture:'.AUTH.':ok'])
        ->and($draft->refresh()->placed_at)->toBeNull();
});

it('releases the authorization when Fortis shows it voided or declined', function (int $status, string $recorded): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    fortisIntent($draft, ['reference' => AUTH, 'amount' => $draft->total]);
    $requests = fakeFortis([fortisError('capture-not-auth-only'), fortisTransaction('auth-only', ['status_code' => $status])]);

    expect(place($cart, AUTH)->message)->toBe('Cannot Auth complete a non-auth-only transaction')
        ->and($requests)->toHaveCount(2)
        ->and(Transaction::query()->sole())->success->toBeFalsy()->status->toBe($recorded);
})->with([
    'voided' => [201, 'voided'],
    'declined' => [301, 'declined'],
]);

it('leaves the authorization alone when Fortis cannot say what happened', function (array $steps): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    fortisIntent($draft, ['reference' => AUTH, 'amount' => $draft->total]);
    fakeFortis([fortisError('capture-not-auth-only'), ...$steps]);

    expect(place($cart, AUTH)->success)->toBeFalse()
        ->and(ledger())->toBe(['intent:'.AUTH.':ok'])
        ->and(Transaction::query()->sole()->status)->toBe('auth_only');
})->with([
    'unreachable' => [[7, 7, 7]],
    'another transaction' => [[fn (): PromiseInterface => fortisTransaction('auth-only', ['id' => '0000000000000000000000a9', 'status_code' => 201])]],
    'refunded' => [[fn (): PromiseInterface => fortisTransaction('auth-only', ['status_code' => 111])]],
]);

it('refuses an earlier capture in a currency Fortis does not settle in', function (): void {
    $gbp = Currency::factory()->create(['code' => 'GBP', 'default' => false]);
    $draft = orderableCart()->createOrder();
    $draft->update(['currency_code' => $gbp->code]);
    $intent = fortisIntent($draft, ['reference' => AUTH, 'amount' => $draft->total]);
    fakeFortis([fortisTransaction('capture')]);

    expect(place(Cart::query()->findOrFail($draft->cart_id), AUTH)->message)->toBe('Fortis does not settle in GBP.')
        ->and($intent->refresh()->success)->toBeTruthy();
});

it('keeps the authorization and reports an unknown capture without voiding', function (): void {
    Event::fake([FortisOutcomeUncertain::class]);
    $cart = orderableCart();
    $requests = fakeFortis([fortisTransaction('auth-only', paidFor($cart)), 28, 28, 28]);

    $result = place($cart, AUTH);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe(FortisFailure::UNCERTAIN)
        ->and($requests)->toHaveCount(4)
        ->and(ledger())->toBe(['intent:'.AUTH.':ok']);

    Event::assertDispatched(FortisOutcomeUncertain::class);
});

it('refuses while another placement holds the cart', function (): void {
    $cart = orderableCart();
    $lock = app(PaymentLock::class)->forCart($cart);
    $lock->get();
    $requests = fakeFortis([]);

    $result = place($cart, SALE);
    $lock->release();

    expect($result->message)->toBe('This payment is already being processed.')
        ->and($requests)->toHaveCount(0);
});

it('releases the cart lock when placement fails unexpectedly', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart))]);
    Transaction::creating(fn (): never => throw new RuntimeException('database down'));

    expect(fn (): PaymentAuthorize => place($cart, SALE))->toThrow(RuntimeException::class, 'database down')
        ->and(app(PaymentLock::class)->forCart($cart)->get())->toBeTrue();
});

it('accepts a partial payment of exactly the total', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart))]);

    expect(place($cart, SALE, partial: true)->success)->toBeTrue();
});

it('refuses a second payment on an order that already has a capture', function (): void {
    $cart = orderableCart();
    fortisCapture($cart->createOrder(), ['reference' => '0000000000000000000000b1']);
    fakeFortis([fortisTransaction('sale', paidFor($cart))]);

    expect(place($cart, SALE)->message)->toBe('This order already has a payment.');
});

it('requires the binding when the setting is missing, and honours it switched off as text', function (): void {
    $cart = orderableCart();
    config()->set('lunar-fortis.elements', []);
    fakeFortis([fortisTransaction('sale', ['transaction_amount' => cartTotal($cart), 'transaction_api_id' => null])]);

    expect(place($cart, SALE)->success)->toBeFalse();

    config()->set('lunar-fortis.elements.require_transaction_binding', 'false');
    fakeFortis([fortisTransaction('sale', ['transaction_amount' => cartTotal($cart), 'transaction_api_id' => null])]);

    expect(place($cart, SALE)->success)->toBeTrue();
});

it('logs what it refuses and what it voids', function (): void {
    Log::spy();
    $cart = orderableCart();
    $other = orderableCart();
    fakeFortis([fortisTransaction('sale', paidFor($cart, ['transaction_api_id' => issueTransactionApiId($other)]))]);

    place($cart, SALE);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'LunarFortis: Refused an Elements transaction that was not issued for this cart'
        && $context === ['transaction_id' => SALE, 'cart_id' => $cart->id]);

    fakeFortis([fortisTransaction('auth-only', paidFor($cart, ['transaction_amount' => 1])), voidResponse()]);
    place($cart, AUTH);

    Log::shouldHaveReceived('info')->with('LunarFortis: Voided a refused Fortis hold', ['transaction_id' => AUTH]);

    fakeFortis([fortisTransaction('auth-only', paidFor($cart, ['transaction_amount' => 1])), fortisError('not-voidable')]);
    place($cart, AUTH);

    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'LunarFortis: Unable to void a refused Fortis hold: ')
        && $context === ['transaction_id' => AUTH]);

    fakeFortis([7, 7, 7]);
    place($cart, SALE);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'LunarFortis: Unable to read an Elements transaction: ')
        && $context === ['transaction_id' => SALE]);
});
