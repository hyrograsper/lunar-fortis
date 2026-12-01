<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\Events\FortisOutcomeUncertain;
use Hyrograsper\LunarFortis\Support\FortisFailure;
use Illuminate\Support\Facades\Event;
use Lunar\Core\Actions\Orders\CaptureOrder;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Transaction;
use Lunar\Core\States\Order\Payment\Authorized;
use Lunar\Core\States\Order\Payment\Paid;

function captures(): int
{
    return Transaction::query()->where('type', 'capture')->count();
}

it('captures through Lunar and records the capture against the authorization', function (): void {
    $order = usdOrder(['total' => 1000, 'reference' => 'ORDER-1']);
    $intent = fortisIntent($order, ['amount' => 1800]);
    $requests = fakeFortis([fortisTransaction('capture')]);

    $result = app(CaptureOrder::class)->execute($order, $intent->id, '10.00');

    expect($result->success)->toBeTrue()
        ->and($result->message)->toBe('Payment captured.')
        ->and(fortisRequestLines($requests))->toBe(['PATCH /v1/transactions/0000000000000000000000a1/auth-complete'])
        ->and($requests[0]->data())->toBe([
            'location_id' => 'test-location-id',
            'transaction_amount' => 1000,
            'order_number' => 'ORDER-1',
        ])
        ->and(Transaction::query()->where('type', 'capture')->sole())
        ->parent_transaction_id->toBe($intent->id)
        ->amount->toBe(1000)
        ->and($order->refresh()->payment_status)->toBeInstanceOf(Paid::class);
});

it('captures the whole authorization when no amount is given', function (): void {
    $order = usdOrder(['total' => 1800]);
    $intent = fortisIntent($order, ['amount' => 1800]);
    $requests = fakeFortis([fortisTransaction('capture', ['transaction_amount' => 1800])]);

    expect(Payments::driver('fortis')->capture($intent)->success)->toBeTrue()
        ->and($requests[0]['transaction_amount'])->toBe(1800);
});

it('sends the amount in cents for a currency with other decimal places', function (): void {
    $currency = Currency::factory()->create(['code' => 'USD', 'decimal_places' => 3, 'default' => true]);
    $order = usdOrder(['currency_code' => $currency->code, 'total' => 10000]);
    $intent = fortisIntent($order, ['amount' => 18000]);
    $requests = fakeFortis([fortisTransaction('capture')]);

    Payments::driver('fortis')->capture($intent, 10000);

    expect($requests[0]['transaction_amount'])->toBe(1000)
        ->and(Transaction::query()->where('type', 'capture')->sole()->amount)->toBe(10000);
});

it('returns a declined capture without recording it', function (): void {
    $order = usdOrder(['total' => 1000]);
    $intent = fortisIntent($order);
    fakeFortis([fortisTransaction('capture', ['status_code' => 301, 'verbiage' => 'DECLINED'])]);

    $result = app(CaptureOrder::class)->execute($order, $intent->id, '10.00');

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('DECLINED')
        ->and(captures())->toBe(0)
        ->and($order->refresh()->payment_status)->toBeInstanceOf(Authorized::class);
});

it('uses a fallback message for a decline without verbiage', function (?string $verbiage): void {
    $intent = fortisIntent(usdOrder());
    fakeFortis([fortisTransaction('capture', ['status_code' => 301, 'verbiage' => $verbiage])]);

    expect(Payments::driver('fortis')->capture($intent, 1000)->message)->toBe('Fortis declined the capture.');
})->with(['empty' => [''], 'missing' => [null]]);

it('refuses a capture Fortis answers for another transaction', function (): void {
    $intent = fortisIntent(usdOrder());
    fakeFortis([fortisTransaction('capture', ['id' => '0000000000000000000000a9'])]);

    expect(Payments::driver('fortis')->capture($intent, 1000)->success)->toBeFalse()
        ->and(captures())->toBe(0);
});

it('reports a rejected capture with the Fortis detail', function (): void {
    $intent = fortisIntent(usdOrder());
    fakeFortis([fortisError('capture-not-auth-only')]);

    $result = Payments::driver('fortis')->capture($intent, 1000);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('Cannot Auth complete a non-auth-only transaction')
        ->and(captures())->toBe(0);
});

it('reports an unknown outcome instead of throwing inside Lunar\'s order transaction', function (): void {
    Event::fake([FortisOutcomeUncertain::class]);
    $order = usdOrder(['total' => 1000]);
    $intent = fortisIntent($order);
    fakeFortis([28, 28, 28]);

    $result = app(CaptureOrder::class)->execute($order, $intent->id, '10.00');

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe(FortisFailure::UNCERTAIN)
        ->and(captures())->toBe(0);

    Event::assertDispatched(
        FortisOutcomeUncertain::class,
        fn (FortisOutcomeUncertain $event): bool => $event->operation === 'capture'
            && $event->transactionId === '0000000000000000000000a1'
            && $event->orderId === $order->id,
    );
});

it('says nothing was sent when Fortis could not be reached', function (): void {
    $intent = fortisIntent(usdOrder());
    fakeFortis([7, 7, 7]);

    expect(Payments::driver('fortis')->capture($intent, 1000)->message)
        ->toBe('Fortis could not be reached. Nothing was sent; try again.');
});

it('refuses what is not a successful Fortis authorization', function (array $attributes): void {
    $intent = fortisIntent(usdOrder(), $attributes);
    fakeFortis([]);

    $result = Payments::driver('fortis')->capture($intent, 1000);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('Only a successful Fortis authorization can be captured.');
})->with([
    'a capture' => [['type' => 'capture']],
    'a failed intent' => [['success' => false]],
]);

it('refuses a currency Fortis does not settle in', function (): void {
    $gbp = Currency::factory()->create(['code' => 'GBP', 'default' => false]);
    $intent = fortisIntent(usdOrder(['currency_code' => $gbp->code]));
    fakeFortis([]);

    expect(Payments::driver('fortis')->capture($intent, 1000))
        ->success->toBeFalse()
        ->message->toBe('Fortis does not settle in GBP.');
});

it('refuses a transaction without an order', function (): void {
    $intent = fortisIntent(usdOrder());
    $intent->setRelation('order', null);
    fakeFortis([]);

    expect(Payments::driver('fortis')->capture($intent, 1000))
        ->success->toBeFalse()
        ->message->toBe('The transaction has no order.');
});

it('captures a single cent, and takes an amount Lunar passes as text', function (mixed $amount, int $cents): void {
    $intent = fortisIntent(usdOrder());
    $requests = fakeFortis([fortisTransaction('capture', ['transaction_amount' => $cents])]);

    Payments::driver('fortis')->capture($intent, $amount);

    expect($requests[0]['transaction_amount'])->toBe($cents);
})->with([
    'one cent' => [1, 1],
    'text' => ['1000', 1000],
]);
