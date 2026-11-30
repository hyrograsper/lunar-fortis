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
