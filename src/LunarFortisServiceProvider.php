<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis;

use Hyrograsper\LunarFortis\Actions\Ledger\RecordFortisTransaction;
use Hyrograsper\LunarFortis\PaymentTypes\FortisPaymentType;
use Illuminate\Contracts\Foundation\Application;
use Lunar\Core\Facades\Payments;
use Override;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class LunarFortisServiceProvider extends PackageServiceProvider
{
    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name('lunar-fortis')
            ->hasConfigFile()
            ->hasMigration('create_lunar_fortis_payment_intents_table')
            ->runsMigrations();
    }

    /**
     * Drivers are registered in boot: extending the manager during register
     * resolves it before other providers can rebind it.
     */
    #[Override]
    public function packageBooted(): void
    {
        Payments::extend(
            RecordFortisTransaction::DRIVER,
            static fn (Application $app): FortisPaymentType => $app->make(FortisPaymentType::class),
        );
    }
}
