<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\Models\FortisPaymentIntent;
use Lunar\Core\Models\Cart;

it('issues a fresh, Fortis-valid transaction_api_id for the cart and records it', function (): void {
    $cart = Cart::factory()->create();

    $first = issueTransactionApiId($cart);
    $second = issueTransactionApiId($cart);

    expect($first)->toMatch('/\Alf-[0-9a-f]{32}\z/')
        ->and($second)->not->toBe($first)
        ->and(FortisPaymentIntent::query()->where('cart_id', $cart->id)->pluck('transaction_api_id')->all())->toBe([$first, $second]);
});
