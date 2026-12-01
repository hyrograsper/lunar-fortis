<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\Actions\Payments\RefundFortisPayment;
use Hyrograsper\LunarFortis\Events\FortisOutcomeUncertain;
use Hyrograsper\LunarFortis\Support\FortisFailure;
use Illuminate\Support\Facades\Event;
use Lunar\Core\Actions\Orders\RefundOrder;
use Lunar\Core\DataObjects\RefundRequest;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Transaction;
use Lunar\Core\States\Order\Payment\PartiallyRefunded;

function refunds(): int
{
    return Transaction::query()->where('type', 'refund')->count();
}

function refundAttempts(Transaction $capture): mixed
{
    return $capture->refresh()->meta[RefundFortisPayment::ATTEMPTS] ?? null;
}

it('refunds a capture and records the refund', function (): void {
    $order = usdOrder(['total' => 3000]);
    $capture = fortisCapture($order);
    $requests = fakeFortis([fortisTransaction('refund-approved')]);

    $result = $capture->refund(700, 'Damaged');

    expect($result->success)->toBeTrue()
        ->and($result->reference)->toBe('0000000000000000000000a2')
        ->and($result->transaction?->id)->toBe(Transaction::query()->where('type', 'refund')->sole()->id)
        ->and(fortisRequestLines($requests))->toBe(['PATCH /v1/transactions/0000000000000000000000a4/refund'])
        ->and($requests[0]->data())->toBe([
            'transaction_amount' => 700,
            'location_id' => 'test-location-id',
            'transaction_api_id' => 'lf-rf-0000000000000000000000a4-1',
        ])
        ->and(Transaction::query()->where('type', 'refund')->sole())
        ->parent_transaction_id->toBe($capture->id)
        ->amount->toBe(700)
        ->notes->toBe('Damaged')
        ->status->toBe('refunded')
        ->and(refundAttempts($capture))->toBe(1)
        ->and($order->refresh()->payment_status)->toBeInstanceOf(PartiallyRefunded::class);
});

it('returns a declined refund without recording it, and gives the next attempt a new id', function (): void {
    $capture = fortisCapture(usdOrder(['total' => 3000]));
    $requests = fakeFortis([
        fortisTransaction('refund-declined', ['verbiage' => 'NOT ALLOWED']),
        fortisTransaction('refund-approved'),
    ]);

    $declined = Payments::driver('fortis')->refund($capture, 500);
    $approved = Payments::driver('fortis')->refund($capture->refresh(), 700);

    expect($declined->success)->toBeFalse()
        ->and($declined->message)->toBe('NOT ALLOWED')
        ->and($declined->reference)->toBe('0000000000000000000000a3')
        ->and($approved->success)->toBeTrue()
        ->and($requests[0]['transaction_api_id'])->toBe('lf-rf-0000000000000000000000a4-1')
        ->and($requests[1]['transaction_api_id'])->toBe('lf-rf-0000000000000000000000a4-2')
        ->and(refunds())->toBe(1);
});

it('uses a fallback message for a declined refund without verbiage', function (): void {
    $capture = fortisCapture(usdOrder());
    fakeFortis([fortisTransaction('refund-declined', ['verbiage' => null])]);

    expect(Payments::driver('fortis')->refund($capture, 500)->message)->toBe('Fortis declined the refund.');
});

it('keeps the id after an unknown outcome so a resend cannot refund twice', function (): void {
    Event::fake([FortisOutcomeUncertain::class]);
    $order = usdOrder(['total' => 3000]);
    $capture = fortisCapture($order);
    $requests = fakeFortis([28, 28, 28, fortisTransaction('refund-approved')]);

    $unknown = Payments::driver('fortis')->refund($capture, 700);
    $resend = Payments::driver('fortis')->refund($capture->refresh(), 700);

    expect($unknown->success)->toBeFalse()
        ->and($unknown->message)->toBe(FortisFailure::UNCERTAIN)
        ->and($resend->success)->toBeTrue()
        ->and($requests[3]['transaction_api_id'])->toBe('lf-rf-0000000000000000000000a4-1')
        ->and(refundAttempts($capture))->toBe(1);

    Event::assertDispatched(
        FortisOutcomeUncertain::class,
        fn (FortisOutcomeUncertain $event): bool => $event->operation === 'refund' && $event->orderId === $order->id,
    );
});

it('counts a rejected refund as an attempt', function (): void {
    $capture = fortisCapture(usdOrder());
    fakeFortis([fortisError('over-refund')]);

    $result = Payments::driver('fortis')->refund($capture, 99999);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('Cannot refund more than the original amount')
        ->and(refundAttempts($capture))->toBe(1)
        ->and(refunds())->toBe(0);
});

it('counts a refund that never reached Fortis as an attempt', function (): void {
    $capture = fortisCapture(usdOrder());
    fakeFortis([7, 7, 7]);

    expect(Payments::driver('fortis')->refund($capture, 500)->success)->toBeFalse()
        ->and(refundAttempts($capture))->toBe(1);
});

it('continues from a corrupt attempt count', function (): void {
    $capture = fortisCapture(usdOrder(), ['meta' => [RefundFortisPayment::ATTEMPTS => 'x', 'kept' => true]]);
    $requests = fakeFortis([fortisTransaction('refund-approved')]);

    Payments::driver('fortis')->refund($capture, 700);

    expect($requests[0]['transaction_api_id'])->toBe('lf-rf-0000000000000000000000a4-1')
        ->and($capture->refresh()->meta['kept'])->toBeTrue();
});

it('sends the amount in cents for a currency with other decimal places', function (): void {
    $currency = Currency::factory()->create(['code' => 'USD', 'decimal_places' => 3, 'default' => true]);
    $capture = fortisCapture(usdOrder(['currency_code' => $currency->code, 'total' => 30000]), ['amount' => 30000]);
    $requests = fakeFortis([fortisTransaction('refund-approved')]);

    Payments::driver('fortis')->refund($capture, 7000);

    expect($requests[0]['transaction_amount'])->toBe(700)
        ->and(Transaction::query()->where('type', 'refund')->sole()->amount)->toBe(7000);
});

it('refuses what cannot be refunded', function (array $attributes, int $amount, string $message): void {
    $capture = fortisCapture(usdOrder(), $attributes);
    fakeFortis([]);

    $result = Payments::driver('fortis')->refund($capture, $amount);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe($message)
        ->and(refundAttempts($capture))->toBeNull();
})->with([
    'an intent' => [['type' => 'intent'], 500, 'Only a successful Fortis capture can be refunded.'],
    'a failed capture' => [['success' => false], 500, 'Only a successful Fortis capture can be refunded.'],
    'nothing' => [[], 0, 'The refund amount must be greater than zero.'],
]);

it('refuses a currency Fortis does not settle in', function (): void {
    $gbp = Currency::factory()->create(['code' => 'GBP', 'default' => false]);
    $capture = fortisCapture(usdOrder(['currency_code' => $gbp->code]));
    fakeFortis([]);

    expect(Payments::driver('fortis')->refund($capture, 500))
        ->success->toBeFalse()
        ->message->toBe('Fortis does not settle in GBP.');
});

it('refuses a transaction without an order', function (): void {
    $capture = fortisCapture(usdOrder());
    $capture->setRelation('order', null);
    fakeFortis([]);

    expect(Payments::driver('fortis')->refund($capture, 500))
        ->success->toBeFalse()
        ->message->toBe('The transaction has no order.');
});

it('refunds a single cent', function (): void {
    $capture = fortisCapture(usdOrder());
    $requests = fakeFortis([fortisTransaction('refund-approved', ['transaction_amount' => 1])]);

    expect(Payments::driver('fortis')->refund($capture, 1)->success)->toBeTrue()
        ->and($requests[0]['transaction_amount'])->toBe(1);
});

it('refunds through Lunar\'s RefundOrder, which keeps the refund transaction', function (): void {
    $order = usdOrder(['total' => 3000]);
    $capture = fortisCapture($order);
    fakeFortis([fortisTransaction('refund-approved')]);

    $result = app(RefundOrder::class)->execute($order, new RefundRequest($capture->id, adjustment: '7.00', notes: 'Goodwill'));

    expect($result->success)->toBeTrue()
        ->and($result->transaction?->type)->toBe('refund')
        ->and($result->transaction?->notes)->toBe('Goodwill')
        ->and($order->refresh()->payment_status)->toBeInstanceOf(PartiallyRefunded::class);
});
