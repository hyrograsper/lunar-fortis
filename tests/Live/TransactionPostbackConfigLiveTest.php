<?php

use Hyrograsper\LunarFortis\Facades\LunarFortis;
use Hyrograsper\LunarFortis\Tests\Live\LiveFortis;

uses()->group('live');

beforeEach(function () {
    if (! LiveFortis::enabled()) {
        $this->markTestSkipped(LiveFortis::skipReason());
    }

    if (! getenv('FORTIS_TERMINAL_PRODUCT_TRANSACTION_ID')) {
        $this->markTestSkipped('No terminal product transaction id configured.');
    }

    LiveFortis::configure();
});

/*
 * The config points at 127.0.0.1, so no sandbox transaction is delivered anywhere,
 * and it is deleted again whatever the assertions do.
 */
it('creates, reads and deletes a sandbox transaction postback config', function () {
    $config = LunarFortis::createTransactionPostback('https://127.0.0.1/lunar-fortis-live-test', 'live-test', bin2hex(random_bytes(12)));

    try {
        expect($config['id'] ?? null)->toBeString()
            ->and($config['resource'] ?? null)->toBe('transaction');

        expect(LunarFortis::getTransactionPostback($config['id']))->toMatchArray([
            'id' => $config['id'],
            'url' => 'https://127.0.0.1/lunar-fortis-live-test',
        ]);
    } finally {
        $deleted = LunarFortis::deleteTransactionPostback($config['id']);
    }

    expect($deleted)->toBeTrue()
        ->and(LunarFortis::deleteTransactionPostback($config['id']))->toBeFalse()
        ->and(LunarFortis::getTransactionPostback($config['id']))->toBeNull();
});
