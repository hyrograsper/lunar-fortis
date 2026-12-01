<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\Events\FortisOutcomeUncertain;
use Hyrograsper\LunarFortis\Support\FortisFailure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Currency;

it('treats a confirmation Fortis cannot have sent as an unknown outcome, and logs it', function (): void {
    Event::fake([FortisOutcomeUncertain::class]);
    Log::spy();
    $order = usdOrder();
    $intent = fortisIntent($order);
    fakeFortis([Http::response(['type' => 'Transaction', 'data' => ['status_code' => 101]])]);

    expect(Payments::driver('fortis')->capture($intent, 1000)->message)->toBe(FortisFailure::UNCERTAIN);

    Event::assertDispatched(FortisOutcomeUncertain::class);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'LunarFortis: The outcome of a Fortis capture is unknown'
        && $context['transaction_id'] === '0000000000000000000000a1'
        && $context['order_id'] === $order->id
        && is_string($context['exception']) && $context['exception'] !== '');
});

it('reports an amount Fortis cannot take', function (): void {
    $currency = Currency::factory()->create(['code' => 'USD', 'decimal_places' => 3, 'default' => true]);
    $capture = fortisCapture(usdOrder(['currency_code' => $currency->code]));
    fakeFortis([]);

    $result = Payments::driver('fortis')->refund($capture, 4);

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('The Fortis amount must be at least 1.');
});

it('lets a failure that is not a Fortis failure through', function (): void {
    $intent = fortisIntent(usdOrder());
    Http::fake(fn (Request $request): never => throw new RuntimeException('bug'));

    Payments::driver('fortis')->capture($intent, 1000);
})->throws(RuntimeException::class, 'bug');

it('reports the Fortis detail, or the exception message, when a rejection names no field', function (array $body, string $message): void {
    $intent = fortisIntent(usdOrder());
    fakeFortis([Http::response($body, 422)]);

    expect(Payments::driver('fortis')->capture($intent, 1000)->message)->toBe($message);
})->with([
    'detail' => [['type' => 'Error', 'detail' => 'Location is closed.'], 'Location is closed.'],
    'nothing' => [['type' => 'Error'], 'Fortis API PATCH /v1/transactions/0000000000000000000000a1/auth-complete failed with HTTP 422.'],
]);
