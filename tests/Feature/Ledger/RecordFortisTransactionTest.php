<?php

declare(strict_types=1);

use Hyrograsper\Fortis\Data\FortisTransaction;
use Hyrograsper\Fortis\Http\Payload;
use Hyrograsper\LunarFortis\Actions\Ledger\RecordFortisTransaction;
use Hyrograsper\LunarFortis\Support\LedgerType;
use Illuminate\Support\Carbon;
use Lunar\Core\Models\Currency;
use Lunar\Core\States\Order\Payment\Authorized;
use Lunar\Core\States\Order\Payment\Paid;

/**
 * @param  array<string, mixed>  $data
 */
function fortisRecord(string $fixture, array $data = []): FortisTransaction
{
    return FortisTransaction::fromPayload(new Payload(array_replace((array) fortisFixture($fixture)['data'], $data)));
}

it('records an authorization as a successful intent with its card and Fortis details', function (): void {
    Carbon::setTestNow('2026-12-01 12:00:00');
    $order = usdOrder(['total' => 1500]);

    $transaction = app(RecordFortisTransaction::class)->handle($order, usd(), fortisRecord('auth-only'), LedgerType::Intent);

    expect($transaction->refresh())
        ->order_id->toBe($order->id)
        ->type->toBe('intent')
        ->success->toBeTruthy()
        ->driver->toBe('fortis')
        ->amount->toBe(1500)
        ->reference->toBe('0000000000000000000000a1')
        ->status->toBe('auth_only')
        ->card_type->toBe('visa')
        ->last_four->toBe('1111')
        ->parent_transaction_id->toBeNull()
        ->notes->toBeNull()
        ->and($transaction->getAttribute('captured_at'))->toBeNull()
        ->and($transaction->meta?->getArrayCopy())->toMatchArray([
            'status_code' => 102,
            'reason_code_id' => 1000,
            'auth_amount' => 1500,
            'transaction_api_id' => 'test-auth-0001',
        ])
        ->and($transaction->meta?->getArrayCopy())->not->toHaveKeys(['account_holder_name', 'last_four', 'id'])
        ->and($order->refresh()->payment_status)->toBeInstanceOf(Authorized::class);
});

it('records a capture against its authorization, stamped and taking the card from the parent', function (): void {
    Carbon::setTestNow('2026-12-01 12:00:00');
    $order = usdOrder(['total' => 1000]);
    $intent = fortisIntent($order, ['card_type' => 'mc', 'last_four' => '4444']);

    $capture = app(RecordFortisTransaction::class)->handle(
        $order,
        usd(),
        fortisRecord('capture', ['account_type' => null, 'last_four' => null]),
        LedgerType::Capture,
        $intent,
        'Captured by staff',
    );

    expect($capture->refresh())
        ->type->toBe('capture')
        ->parent_transaction_id->toBe($intent->id)
        ->amount->toBe(1000)
        ->status->toBe('approved')
        ->card_type->toBe('mc')
        ->last_four->toBe('4444')
        ->notes->toBe('Captured by staff')
        ->and((string) $capture->getAttribute('captured_at'))->toBe('2026-12-01 12:00:00')
        ->and($order->refresh()->payment_status)->toBeInstanceOf(Paid::class);
});

it('scales the Fortis amount to the currency decimal places and keeps an unknown status', function (): void {
    $currency = Currency::factory()->create(['code' => 'USD', 'decimal_places' => 3, 'default' => true]);
    $order = usdOrder(['total' => 30000]);

    $transaction = app(RecordFortisTransaction::class)->handle($order, $currency, fortisRecord('sale', ['status_code' => 999]), LedgerType::Capture);

    expect($transaction->refresh())->amount->toBe(30000)->status->toBe('unknown');
});

it('records a missing amount as zero and a missing card as unknown', function (): void {
    $order = usdOrder();

    $transaction = app(RecordFortisTransaction::class)->handle(
        $order,
        usd(),
        fortisRecord('sale', ['transaction_amount' => null, 'account_type' => null, 'last_four' => null]),
        LedgerType::Capture,
    );

    expect($transaction->refresh())->amount->toBe(0)->card_type->toBeNull()->last_four->toBeNull();
});
