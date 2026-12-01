<?php

declare(strict_types=1);

arch()->preset()->php();

arch()->preset()->security();

arch('env is only read in config files')
    ->expect('env')
    ->not->toBeUsed();

arch('classes are final')
    ->expect('Hyrograsper\LunarFortis')
    ->classes()
    ->toBeFinal();

arch('actions are final readonly classes with a handle method')
    ->expect('Hyrograsper\LunarFortis\Actions')
    ->classes()
    ->toBeFinal()
    ->toBeReadonly()
    ->toHaveMethod('handle');

arch('the adapter has no user interface dependencies')
    ->expect('Hyrograsper\LunarFortis')
    ->not->toUse(['Livewire', 'Filament', 'Inertia']);
