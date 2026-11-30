<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\LunarFortisServiceProvider;
use Illuminate\Support\Facades\Schema;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Managers\PaymentManager;

it('boots Lunar 2 and its migrations under testbench', function (): void {
    expect(Schema::hasTable('lunar_orders'))->toBeTrue()
        ->and(Schema::hasTable('lunar_transactions'))->toBeTrue()
        ->and(Payments::getFacadeRoot())->toBeInstanceOf(PaymentManager::class);
});

it('registers the package provider', function (): void {
    expect(app()->getProviders(LunarFortisServiceProvider::class))->toHaveCount(1);
});
