<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\PaymentTypes\FortisPaymentType;
use Illuminate\Support\Facades\Event;
use Lunar\Core\Events\PaymentAttemptEvent;
use Lunar\Core\Facades\Payments;

it('is registered with Lunar as the fortis driver, one instance per process', function (): void {
    expect(Payments::driver('fortis'))->toBeInstanceOf(FortisPaymentType::class)
        ->and(Payments::driver('fortis'))->toBe(Payments::driver('fortis'));
});

it('refuses to authorize without a cart', function (): void {
    Event::fake([PaymentAttemptEvent::class]);

    $result = Payments::driver('fortis')->withData(['reference' => '0000000000000000000000a4'])->authorize();

    expect($result)
        ->success->toBeFalse()
        ->message->toBe('There is no cart to place.')
        ->paymentType->toBe('fortis');

    Event::assertDispatched(PaymentAttemptEvent::class, fn (PaymentAttemptEvent $event): bool => $event->paymentAuthorize === $result);
});

it('places an order given through order() on that order\'s cart', function (): void {
    $cart = orderableCart();
    $draft = $cart->createOrder();
    fakeFortis([fortisTransaction('sale', ['transaction_amount' => cartTotal($cart), 'transaction_api_id' => issueTransactionApiId($cart)])]);

    $result = Payments::driver('fortis')->order($draft)->withData(['reference' => '0000000000000000000000a4'])->authorize();

    expect($result->success)->toBeTrue()
        ->and($result->orderId)->toBe($draft->id);
});

it('forgets the cart, data and partial payment after authorizing', function (): void {
    $cart = orderableCart();
    fakeFortis([fortisTransaction('sale', [
        'transaction_amount' => cartTotal($cart) - 100,
        'transaction_api_id' => issueTransactionApiId($cart),
    ])]);

    expect(Payments::driver('fortis')->cart($cart)->withData(['reference' => '0000000000000000000000a4'])->allowPartialPayment()->authorize()->success)->toBeTrue();

    $next = Payments::driver('fortis')->authorize();

    expect($next->message)->toBe('There is no cart to place.');

    $other = orderableCart();
    fakeFortis([fortisTransaction('sale', [
        'id' => '0000000000000000000000a5',
        'transaction_amount' => cartTotal($other) - 100,
        'transaction_api_id' => issueTransactionApiId($other),
    ])]);

    expect(Payments::driver('fortis')->cart($other)->withData(['reference' => '0000000000000000000000a5'])->authorize()->message)
        ->toBe('The payment amount does not match the order total.');
});

it('forgets its state after capturing and refunding', function (string $method): void {
    $order = usdOrder();
    $transaction = $method === 'capture' ? fortisIntent($order, ['type' => 'capture']) : fortisCapture($order, ['type' => 'intent']);
    fakeFortis([]);

    $driver = Payments::driver('fortis')->cart(orderableCart())->withData(['reference' => 'x']);
    $driver->{$method}($transaction, 100);

    expect($driver->authorize()->message)->toBe('There is no cart to place.');
})->with(['capture', 'refund']);

it('passes refund notes through and ignores notes that are not text', function (): void {
    $capture = fortisCapture(usdOrder(['total' => 3000]));
    fakeFortis([fortisTransaction('refund-approved'), fortisTransaction('refund-approved', ['id' => '0000000000000000000000a5'])]);

    $first = Payments::driver('fortis')->refund($capture, 700, 'Damaged');
    $second = Payments::driver('fortis')->refund($capture->refresh(), 700, ['not', 'text']);

    expect($first->transaction?->notes)->toBe('Damaged')
        ->and($second->transaction?->notes)->toBeNull();
});
