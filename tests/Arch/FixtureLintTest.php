<?php

declare(strict_types=1);

use Hyrograsper\LunarFortis\Tests\Support\FixtureLint;

it('keeps every committed fixture free of real ids, keys, emails and card numbers', function (): void {
    $files = glob(__DIR__.'/../Fixtures/*/*.json') ?: [];

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        expect(FixtureLint::violations((string) file_get_contents($file)))
            ->toBe([], basename(dirname($file)).'/'.basename($file));
    }
});
