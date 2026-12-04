<?php

use Hyrograsper\LunarFortis\Enums\TransactionLookupStatus;
use Hyrograsper\LunarFortis\Facades\LunarFortis;
use Hyrograsper\LunarFortis\Services\FortisHttpService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const LOOKUP_API_ID = 'pos-attempt-0001';

beforeEach(function () {
    config()->set('lunar-fortis.http.retry.attempts', 1);
});

function lookupTransaction(array $overrides = []): array
{
    return array_merge([
        'id' => '00000000000000000000aaaa',
        'transaction_api_id' => LOOKUP_API_ID,
        'status_code' => 102,
        'transaction_amount' => 1234,
    ], $overrides);
}

function fakeTransactionList(array $list, int $status = 200): void
{
    Http::fake([
        'api.sandbox.fortis.tech/v1/transactions*' => Http::response(['type' => 'TransactionList', 'list' => $list], $status),
    ]);
}

it('finds the single transaction carrying the transaction_api_id', function () {
    fakeTransactionList([lookupTransaction()]);

    $lookup = app(FortisHttpService::class)->findTransactionByApiId(LOOKUP_API_ID);

    expect($lookup->status)->toBe(TransactionLookupStatus::Found)
        ->and($lookup->wasFound())->toBeTrue()
        ->and($lookup->transaction['id'])->toBe('00000000000000000000aaaa')
        ->and($lookup->statusCode())->toBe(102)
        ->and($lookup->transactionApiId)->toBe(LOOKUP_API_ID);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && str_contains(urldecode($request->url()), '/v1/transactions?filter[transaction_api_id]='.LOOKUP_API_ID));
});

it('matches the transaction_api_id without regard to case, like Fortis does', function () {
    fakeTransactionList([lookupTransaction(['transaction_api_id' => strtoupper(LOOKUP_API_ID)])]);

    expect(app(FortisHttpService::class)->findTransactionByApiId(LOOKUP_API_ID)->wasFound())->toBeTrue();
});

it('reports nothing found when Fortis returns an empty list', function () {
    fakeTransactionList([]);

    $lookup = LunarFortis::findTransactionByApiId(LOOKUP_API_ID);

    expect($lookup->status)->toBe(TransactionLookupStatus::NotFound)
        ->and($lookup->wasNotFound())->toBeTrue()
        ->and($lookup->transaction)->toBeNull()
        ->and($lookup->statusCode())->toBeNull();
});

it('reports a failed lookup instead of a result it cannot trust', function (array $body) {
    Http::fake(['api.sandbox.fortis.tech/v1/transactions*' => Http::response($body)]);

    $lookup = app(FortisHttpService::class)->findTransactionByApiId(LOOKUP_API_ID);

    expect($lookup->status)->toBe(TransactionLookupStatus::Failed)
        ->and($lookup->lookupFailed())->toBeTrue()
        ->and($lookup->transaction)->toBeNull()
        ->and($lookup->error)->not->toBeEmpty();
})->with([
    'more than one transaction' => [['list' => [lookupTransaction(), lookupTransaction(['id' => 'other'])]]],
    'a different transaction_api_id' => [['list' => [lookupTransaction(['transaction_api_id' => 'someone-else'])]]],
    'no transaction_api_id' => [['list' => [lookupTransaction(['transaction_api_id' => null])]]],
    'no list' => [['type' => 'TransactionList']],
    'a list that is not a list' => [['list' => 'nope']],
    'a row that is not a transaction' => [['list' => ['nope']]],
]);

it('reports a failed lookup when Fortis answers with an error', function (int $status) {
    fakeTransactionList([], $status);

    expect(app(FortisHttpService::class)->findTransactionByApiId(LOOKUP_API_ID)->status)
        ->toBe(TransactionLookupStatus::Failed);
})->with([412, 500, 503]);

it('reports a failed lookup when Fortis cannot be reached', function () {
    Http::fake(fn () => throw new ConnectionException('Connection timed out'));

    $lookup = app(FortisHttpService::class)->findTransactionByApiId(LOOKUP_API_ID);

    expect($lookup->status)->toBe(TransactionLookupStatus::Failed)
        ->and($lookup->error)->toContain('Connection timed out');
});

it('refuses to look up an empty transaction_api_id', function (string $transactionApiId) {
    Http::fake();

    expect(fn () => app(FortisHttpService::class)->findTransactionByApiId($transactionApiId))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
})->with(['', '   ']);
