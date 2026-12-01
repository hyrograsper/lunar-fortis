<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\Support\PaymentLock;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheContract;
use Illuminate\Contracts\Cache\Store;
use Lunar\Core\Models\Cart;

it('outlives four Fortis calls at the HTTP settings, plus a margin', function (array $fortis, int $seconds): void {
    config()->set('fortis', $fortis);

    expect(app(PaymentLock::class)->seconds())->toBe($seconds);
})->with([
    'defaults' => [[], 4 * (3 * 30 + 2) + 30],
    'configured, delay rounded up' => [['timeout' => 10, 'retry' => ['attempts' => 2, 'delay' => 1200]], 4 * (2 * 10 + 2) + 30],
    'numeric strings' => [['timeout' => '5', 'retry' => ['attempts' => '4', 'delay' => '0']], 4 * (4 * 5) + 30],
    'exponential backoff waits up to the max delay' => [['timeout' => 5, 'retry' => ['attempts' => 3, 'delay' => 0, 'exponential_backoff' => true, 'max_delay' => 2500]], 4 * (3 * 5 + 5) + 30],
    'exponential backoff defaults to ten seconds' => [['timeout' => 5, 'retry' => ['attempts' => 2, 'exponential_backoff' => 'true']], 4 * (2 * 5 + 10) + 30],
    'nonsense falls back to defaults' => [['timeout' => 'soon', 'retry' => ['attempts' => 'many', 'delay' => 'later']], 4 * (3 * 30 + 2) + 30],
    'at least one attempt of one second, never a negative delay' => [['timeout' => 0, 'retry' => ['attempts' => 0, 'delay' => -5000]], 4 + 30],
]);

it('locks per cart for that long', function (): void {
    $first = Cart::factory()->create();
    $second = Cart::factory()->create();

    $lock = app(PaymentLock::class)->forCart($first);

    expect($lock->get())->toBeTrue()
        ->and(app(PaymentLock::class)->forCart($first)->get())->toBeFalse()
        ->and(app(PaymentLock::class)->forCart($second)->get())->toBeTrue();
});

it('needs a cache store that supports locks', function (): void {
    app()->instance(CacheContract::class, new Repository(Mockery::mock(Store::class)));

    app(PaymentLock::class)->forCart(Cart::factory()->create());
})->throws(LogicException::class, 'Lunar Fortis needs a cache store that supports locks.');
