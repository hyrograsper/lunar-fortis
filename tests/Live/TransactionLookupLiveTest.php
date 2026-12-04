<?php

use Hyrograsper\LunarFortis\Enums\TransactionLookupStatus;
use Hyrograsper\LunarFortis\Facades\LunarFortis;
use Hyrograsper\LunarFortis\Tests\Live\LiveFortis;

uses()->group('live');

beforeEach(function () {
    if (! LiveFortis::enabled()) {
        $this->markTestSkipped(LiveFortis::skipReason());
    }

    LiveFortis::configure();
});

it('finds a sandbox hold by its transaction_api_id and voids it afterwards', function () {
    $transactionApiId = LiveFortis::newApiId();
    $hold = LiveFortis::keyedAuthOnly(1100, $transactionApiId);

    try {
        $lookup = LunarFortis::findTransactionByApiId($transactionApiId);

        expect($lookup->status)->toBe(TransactionLookupStatus::Found)
            ->and($lookup->transaction['id'])->toBe($hold['id'])
            ->and($lookup->statusCode())->toBe(102);
    } finally {
        LiveFortis::void($hold['id']);
    }
});

it('reports nothing found for a transaction_api_id Fortis has never seen', function () {
    expect(LunarFortis::findTransactionByApiId(LiveFortis::newApiId())->status)
        ->toBe(TransactionLookupStatus::NotFound);
});
