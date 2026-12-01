<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\Support\FortisAmounts;
use Lunar\Core\Models\Currency;

function amounts(): FortisAmounts
{
    return app(FortisAmounts::class);
}

it('keeps two-decimal amounts as they are', function (): void {
    $currency = Currency::factory()->make(['decimal_places' => 2]);

    expect(amounts()->toFortis(1999, $currency))->toBe(1999)
        ->and(amounts()->fromFortis(1999, $currency))->toBe(1999);
});

it('rescales currencies with other decimal places', function (int $decimalPlaces, int $lunar, int $cents, int $back): void {
    $currency = Currency::factory()->make(['decimal_places' => $decimalPlaces]);

    expect(amounts()->toFortis($lunar, $currency))->toBe($cents)
        ->and(amounts()->fromFortis($cents, $currency))->toBe($back);
})->with([
    'none' => [0, 15, 1500, 15],
    'three, rounds half up' => [3, 12345, 1235, 12350],
    'three, rounds down' => [3, 12344, 1234, 12340],
    'four' => [4, 1234500, 12345, 1234500],
    'negative treated as none' => [-1, 15, 1500, 15],
]);

it('settles only in the configured currencies, ignoring case', function (): void {
    config()->set('lunar-fortis.currencies', ['usd', 'CAD', 7]);

    expect(amounts()->supports(Currency::factory()->make(['code' => 'USD'])))->toBeTrue()
        ->and(amounts()->supports(Currency::factory()->make(['code' => 'cad'])))->toBeTrue()
        ->and(amounts()->supports(Currency::factory()->make(['code' => 'GBP'])))->toBeFalse();
});

it('settles in USD by default and in nothing when the setting is not a list', function (): void {
    config()->set('lunar-fortis.currencies');

    expect(amounts()->supports(Currency::factory()->make(['code' => 'USD'])))->toBeTrue();

    config()->set('lunar-fortis.currencies', 'USD');

    expect(amounts()->supports(Currency::factory()->make(['code' => 'USD'])))->toBeFalse();
});

it('returns the order currency only when Fortis settles in it', function (): void {
    $order = usdOrder();
    $gbp = Currency::factory()->create(['code' => 'GBP', 'default' => false]);

    expect(amounts()->settlementCurrency($order)?->code)->toBe('USD')
        ->and(amounts()->settlementCurrency(usdOrder(['currency_code' => $gbp->code])))->toBeNull()
        ->and(amounts()->settlementCurrency(usdOrder(['currency_code' => 'XXX'])))->toBeNull();
});

it('ignores entries in the currency list that are not text', function (): void {
    config()->set('lunar-fortis.currencies', [['USD'], 'USD']);

    expect(amounts()->supports(Currency::factory()->make(['code' => 'USD'])))->toBeTrue();
});
