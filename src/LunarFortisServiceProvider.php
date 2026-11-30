<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis;

use Override;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class LunarFortisServiceProvider extends PackageServiceProvider
{
    #[Override]
    public function configurePackage(Package $package): void
    {
        $package->name('lunar-fortis');
    }
}
