<?php

use Hyrograsper\LunarFortis\Data\TransactionPostback;
use Hyrograsper\LunarFortis\Enums\StatusCode;
use Hyrograsper\LunarFortis\Events\TransactionPostbackReceived;
use Hyrograsper\LunarFortis\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

const POSTBACK_PATH = '/lunar-fortis/postbacks/transactions';
const POSTBACK_TRANSACTION_ID = '00000000000000000000bbbb';
const POSTBACK_API_ID = 'pos-attempt-0002';

beforeEach(function () {
    TestCase::$postbackCredentials = ['username' => 'fortis', 'password' => 'postback-secret'];
    $this->refreshApplication();

    config()->set('lunar-fortis.http.retry.attempts', 1);
    Http::preventStrayRequests();
});

afterEach(function () {
    TestCase::$postbackCredentials = null;
});

function postbackData(array $overrides = []): array
{
    return array_merge([
        'id' => POSTBACK_TRANSACTION_ID,
        'transaction_api_id' => POSTBACK_API_ID,
        'status_id' => 102,
        'transaction_amount' => '12.07',
        'auth_amount' => '12.07',
        'modified_ts' => 1700000000,
        'first_six' => '400000',
        'last_four' => '0000',
        'account_holder_name' => 'Test Holder',
    ], $overrides);
}

function postbackForm(array $data = [], string $type = 'CREATE'): array
{
    return [
        'type' => $type,
        'resource' => 'transaction',
        'number_of_attempts' => '1',
        'data' => json_encode(postbackData($data)),
    ];
}

function fakeCurrentTransaction(array $overrides = []): void
{
    Http::fake([
        'api.sandbox.fortis.tech/v1/transactions/*' => Http::response(['type' => 'Transaction', 'data' => array_merge([
            'id' => POSTBACK_TRANSACTION_ID,
            'transaction_api_id' => POSTBACK_API_ID,
            'status_code' => 102,
            'transaction_amount' => 1207,
            'modified_ts' => 1700000000,
        ], $overrides)]),
    ]);
}

function sendPostback(array $form, ?string $username = 'fortis', ?string $password = 'postback-secret')
{
    $headers = ['Content-Type' => 'application/x-www-form-urlencoded'];

    if ($username !== null) {
        $headers['Authorization'] = 'Basic '.base64_encode("{$username}:{$password}");
    }

    return test()->call('POST', POSTBACK_PATH, $form, [], [], test()->transformHeadersToServerVars($headers));
}

it('re-reads the transaction and dispatches the current state', function () {
    Event::fake([TransactionPostbackReceived::class]);
    fakeCurrentTransaction();

    sendPostback(postbackForm())->assertOk();

    Event::assertDispatched(TransactionPostbackReceived::class, function (TransactionPostbackReceived $event) {
        return $event->transactionId() === POSTBACK_TRANSACTION_ID
            && $event->transactionApiId() === POSTBACK_API_ID
            && $event->statusCode() === 102
            && $event->status() === StatusCode::AuthOnly
            && $event->modifiedTs() === 1700000000
            && $event->postback->type === 'CREATE'
            && $event->postback->statusCode === 102
            && $event->postback->transactionAmount === 1207
            && $event->postback->authAmount === 1207;
    });

    Http::assertSent(fn ($request) => $request->url() === 'https://api.sandbox.fortis.tech/v1/transactions/'.POSTBACK_TRANSACTION_ID);
});

it('dispatches the current state for a delivery that arrives after a newer change', function () {
    Event::fake([TransactionPostbackReceived::class]);
    fakeCurrentTransaction(['status_code' => 201, 'modified_ts' => 1700000500]);

    sendPostback(postbackForm(['status_id' => 102]))->assertOk();

    Event::assertDispatched(TransactionPostbackReceived::class, fn (TransactionPostbackReceived $event) => $event->status() === StatusCode::Voided
        && $event->modifiedTs() === 1700000500
        && $event->postback->statusCode === 102);
});

it('dispatches again for a repeated delivery, leaving duplicates to the listener', function () {
    Event::fake([TransactionPostbackReceived::class]);
    fakeCurrentTransaction();

    sendPostback(postbackForm())->assertOk();
    sendPostback(postbackForm())->assertOk();

    Event::assertDispatchedTimes(TransactionPostbackReceived::class, 2);
});

it('keeps a status the package has no case for', function () {
    Event::fake([TransactionPostbackReceived::class]);
    fakeCurrentTransaction(['status_code' => 999]);

    sendPostback(postbackForm(['status_id' => 999]))->assertOk();

    Event::assertDispatched(TransactionPostbackReceived::class, fn (TransactionPostbackReceived $event) => $event->status() === null
        && $event->statusCode() === 999);
});

it('refuses a delivery without the right basic auth', function (?string $username, ?string $password) {
    Event::fake([TransactionPostbackReceived::class]);
    Http::fake();

    sendPostback(postbackForm(), $username, $password)
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate');

    Event::assertNotDispatched(TransactionPostbackReceived::class);
    Http::assertNothingSent();
})->with([
    'no credentials' => [null, null],
    'wrong password' => ['fortis', 'guess'],
    'wrong username' => ['someone', 'postback-secret'],
]);

it('refuses a delivery it cannot read', function (array $form) {
    Event::fake([TransactionPostbackReceived::class]);
    Http::fake();

    sendPostback($form)->assertUnprocessable();

    Event::assertNotDispatched(TransactionPostbackReceived::class);
    Http::assertNothingSent();
})->with([
    'another resource' => [array_merge(postbackForm(), ['resource' => 'contact'])],
    'no data' => [['type' => 'CREATE', 'resource' => 'transaction']],
    'data that is not json' => [array_merge(postbackForm(), ['data' => '{nope'])],
    'no transaction id' => [array_merge(postbackForm(), ['data' => json_encode(['status_id' => 102])])],
    'a transaction id that is a path' => [postbackForm(['id' => '../terminals'])],
]);

it('asks Fortis to retry when the transaction cannot be re-read', function (Closure $fake) {
    Event::fake([TransactionPostbackReceived::class]);
    $fake();

    sendPostback(postbackForm())->assertStatus(503);

    Event::assertNotDispatched(TransactionPostbackReceived::class);
})->with([
    'an API error' => [fn () => Http::fake(['*' => Http::response(['detail' => 'Server error'], 500)])],
    'no connection' => [fn () => Http::fake(fn () => throw new ConnectionException('Connection timed out'))],
    'another transaction' => [fn () => fakeCurrentTransaction(['id' => '00000000000000000000cccc'])],
    'no transaction' => [fn () => Http::fake(['*' => Http::response(['type' => 'Transaction'])])],
]);

it('never logs the card details from a delivery', function () {
    Log::spy();
    Http::fake(['*' => Http::response(['detail' => 'Server error'], 500)]);

    sendPostback(postbackForm())->assertStatus(503);
    sendPostback(postbackForm(['id' => '../x']))->assertUnprocessable();

    Log::shouldNotHaveReceived('warning', [Mockery::on(fn () => true), Mockery::on(fn (array $context) => str_contains(json_encode($context), 'Test Holder') || str_contains(json_encode($context), 'first_six'))]);
    Log::shouldNotHaveReceived('error', [Mockery::on(fn () => true), Mockery::on(fn (array $context) => str_contains(json_encode($context), 'Test Holder'))]);
});

it('converts dollar strings to cents without losing a cent', function (mixed $amount, ?int $cents) {
    expect(TransactionPostback::dollarsToCents($amount))->toBe($cents);
})->with([
    ['12.07', 1207],
    ['0.29', 29],
    ['19.99', 1999],
    ['1.5', 150],
    ['7', 700],
    ['0.00', 0],
    ['-3.10', -310],
    [12, 1200],
    ['12.345', null],
    ['twelve', null],
    [null, null],
]);

it('does not register the postback route without credentials', function () {
    TestCase::$postbackCredentials = null;
    $this->refreshApplication();

    expect(Route::has('lunar-fortis.postbacks.transactions'))->toBeFalse();

    $this->post(POSTBACK_PATH, postbackForm())->assertNotFound();
});

it('registers the postback route without the web middleware group', function () {
    $route = Route::getRoutes()->getByName('lunar-fortis.postbacks.transactions');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe(ltrim(POSTBACK_PATH, '/'))
        ->and($route->gatherMiddleware())->not->toContain('web');
});
