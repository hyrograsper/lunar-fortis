<?php

use Hyrograsper\LunarFortis\Facades\LunarFortis;
use Hyrograsper\LunarFortis\Models\Terminal;
use Hyrograsper\LunarFortis\Services\FortisHttpService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const FAILED_STATUS_CODE = '00000000-0000-4000-8000-000000000412';

beforeEach(function () {
    config()->set('lunar-fortis.http.retry.attempts', 1);
});

function terminalFailureBody(mixed $error, string $code = FAILED_STATUS_CODE): array
{
    return [
        'type' => 'Error',
        'id' => '00000000-0000-4000-8000-0000000000e1',
        'statusCode' => 412,
        'title' => 'Precondition Failed',
        'detail' => [
            'code' => $code,
            'error' => $error,
            'id' => null,
            'progress' => 0,
            'tte' => 1700000000,
            'ttl' => 1700003600,
            'type' => 'Transaction',
        ],
    ];
}

function fakeAsyncStatus(array $body, int $status): void
{
    Http::fake([
        'api.sandbox.fortis.tech/v1/async/status/*' => Http::response($body, $status),
    ]);
}

it('returns a terminal failure from a 412 as a status with a readable error', function (string $message) {
    fakeAsyncStatus(terminalFailureBody(['terminal_id' => [$message]]), 412);

    $status = app(FortisHttpService::class)->checkAsyncStatus(FAILED_STATUS_CODE);

    expect($status['data'])->toMatchArray([
        'code' => FAILED_STATUS_CODE,
        'error' => $message,
        'id' => null,
        'progress' => 0,
        'ttl' => 1700003600,
        'type' => 'Transaction',
    ]);
})->with([
    'Card Read Error, Please Try Again',
    'Cardholder Canceled Transaction',
]);

it('joins several terminal error messages and accepts a plain string', function (mixed $error, string $expected) {
    fakeAsyncStatus(terminalFailureBody($error), 412);

    expect(app(FortisHttpService::class)->checkAsyncStatus(FAILED_STATUS_CODE)['data']['error'])->toBe($expected);
})->with([
    'several fields' => [['terminal_id' => ['First'], 'other' => ['Second', 'First']], 'First; Second'],
    'plain string' => ['Card Read Error, Please Try Again', 'Card Read Error, Please Try Again'],
]);

it('still throws for a 412 that is not a terminal failure', function (array $body) {
    fakeAsyncStatus($body, 412);

    expect(fn () => app(FortisHttpService::class)->checkAsyncStatus(FAILED_STATUS_CODE))
        ->toThrow(Exception::class, 'Failed to check async status');
})->with([
    'no detail' => [['type' => 'Error', 'statusCode' => 412, 'detail' => 'Precondition Failed']],
    'no error' => [terminalFailureBody(null)],
    'blank error' => [terminalFailureBody(['terminal_id' => ['  ']])],
    'another status code' => [terminalFailureBody(['terminal_id' => ['Card Read Error, Please Try Again']], 'another-code')],
]);

it('still throws for other HTTP errors that carry a terminal error', function () {
    fakeAsyncStatus(terminalFailureBody(['terminal_id' => ['Card Read Error, Please Try Again']]), 422);

    expect(fn () => app(FortisHttpService::class)->checkAsyncStatus(FAILED_STATUS_CODE))
        ->toThrow(Exception::class, 'Failed to check async status');
});

it('does not log a terminal failure as a failed status check', function () {
    Log::spy();
    fakeAsyncStatus(terminalFailureBody(['terminal_id' => ['Card Read Error, Please Try Again']]), 412);

    app(FortisHttpService::class)->checkAsyncStatus(FAILED_STATUS_CODE);

    Log::shouldNotHaveReceived('error');
    Log::shouldHaveReceived('info')->with('LunarFortis: Terminal reported a failed transaction', Mockery::any())->once();
});

it('reports the terminal failure from a status check on the terminal', function () {
    fakeAsyncStatus(terminalFailureBody(['terminal_id' => ['Cardholder Canceled Transaction']]), 412);

    $terminal = Terminal::create(['fortis_id' => 'terminal-123', 'title' => 'Register', 'active' => true]);

    expect($terminal->checkAuthorizationStatus(FAILED_STATUS_CODE))->toMatchArray([
        'progress' => 0,
        'completed' => false,
        'success' => false,
        'error' => 'Cardholder Canceled Transaction',
        'transaction_id' => null,
    ]);
});

it('ends a terminal authorization with the terminal failure instead of throwing or timing out', function () {
    Log::spy();

    Http::fake([
        'api.sandbox.fortis.tech/v1/transactions/cc/auth-only/terminal' => Http::response([
            'type' => 'TransactionProcessing',
            'data' => ['async' => ['code' => FAILED_STATUS_CODE, 'link' => '/v1/async/status/'.FAILED_STATUS_CODE]],
        ], 202),
        'api.sandbox.fortis.tech/v1/async/status/*' => Http::response(
            terminalFailureBody(['terminal_id' => ['Card Read Error, Please Try Again']]),
            412,
        ),
    ]);

    $result = LunarFortis::processTerminalCreditCardAuth('terminal-123', 500, ['poll_interval_seconds' => 0]);

    expect($result)->toMatchArray([
        'success' => false,
        'status_code' => FAILED_STATUS_CODE,
        'progress' => 0,
        'transaction_id' => null,
        'error' => 'Card Read Error, Please Try Again',
        'completed' => false,
        'timed_out' => false,
    ]);

    Http::assertSentCount(2);

    Log::shouldNotHaveReceived('error');
    Log::shouldHaveReceived('warning')->with('LunarFortis: Terminal transaction failed', Mockery::any())->once();
});
