<?php

use Hyrograsper\LunarFortis\Facades\LunarFortis;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const POSTBACK_CONFIG_ID = '0000000000000000000000dd';

beforeEach(function () {
    config()->set('lunar-fortis.http.retry.attempts', 1);
    Http::preventStrayRequests();
});

it('creates a transaction postback config for the terminal product by default', function () {
    Http::fake(['api.sandbox.fortis.tech/v1/webhooks/transaction' => Http::response(['type' => 'PostbackConfig', 'data' => ['id' => POSTBACK_CONFIG_ID]], 201)]);

    $config = LunarFortis::createTransactionPostback('https://shop.test/lunar-fortis/postbacks/transactions', 'fortis', 'postback-secret');

    expect($config['id'])->toBe(POSTBACK_CONFIG_ID);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->data() === [
        'resource' => 'transaction',
        'is_active' => true,
        'on_create' => true,
        'on_update' => true,
        'on_delete' => false,
        'location_id' => 'test-location-id',
        'product_transaction_id' => 'test-terminal-product-id',
        'format' => 'api-default',
        'number_of_attempts' => 3,
        'attempt_interval' => 300,
        'url' => 'https://shop.test/lunar-fortis/postbacks/transactions',
        'basic_auth_username' => 'fortis',
        'basic_auth_password' => 'postback-secret',
    ]);
});

it('lets options override the defaults but not the url or credentials', function () {
    Http::fake(['*' => Http::response(['data' => ['id' => POSTBACK_CONFIG_ID]], 201)]);

    LunarFortis::createTransactionPostback('https://shop.test/hook', 'fortis', 'secret', [
        'product_transaction_id' => 'another-product',
        'url' => 'https://elsewhere.test',
        'basic_auth_password' => 'other',
    ]);

    Http::assertSent(fn (Request $request) => $request['product_transaction_id'] === 'another-product'
        && $request['url'] === 'https://shop.test/hook'
        && $request['basic_auth_password'] === 'secret');
});

it('reads a config by sending an update with no changes', function () {
    Http::fake(['*' => Http::response(['data' => ['id' => POSTBACK_CONFIG_ID, 'is_active' => false]])]);

    expect(LunarFortis::getTransactionPostback(POSTBACK_CONFIG_ID))->toMatchArray(['id' => POSTBACK_CONFIG_ID, 'is_active' => false]);

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && $request->url() === 'https://api.sandbox.fortis.tech/v1/webhooks/'.POSTBACK_CONFIG_ID.'/transaction'
        && $request->body() === '{}');
});

it('returns null for a config Fortis does not know', function () {
    Http::fake(['*' => Http::response(['detail' => 'Not Found'], 404)]);

    expect(LunarFortis::getTransactionPostback(POSTBACK_CONFIG_ID))->toBeNull();
});

it('deletes a config although Fortis replies with an empty body', function () {
    Http::fake(['*' => Http::response('', 200)]);

    expect(LunarFortis::deleteTransactionPostback(POSTBACK_CONFIG_ID))->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && $request->url() === 'https://api.sandbox.fortis.tech/v1/webhooks/'.POSTBACK_CONFIG_ID);
});

it('reports a config that was already gone', function (int $status, string $body) {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(LunarFortis::deleteTransactionPostback(POSTBACK_CONFIG_ID))->toBeFalse();
})->with([
    'not found' => [404, '{"detail":"Not Found"}'],
    'postbackconfig not found' => [412, '{"detail":"postbackconfig not found"}'],
]);

it('throws when Fortis refuses a delete for another reason', function () {
    Http::fake(['*' => Http::response('{"detail":"Server error"}', 500)]);

    expect(fn () => LunarFortis::deleteTransactionPostback(POSTBACK_CONFIG_ID))->toThrow(Exception::class);
});

it('refuses a config id that could change the request path', function (string $postbackId) {
    Http::fake();

    expect(fn () => LunarFortis::deleteTransactionPostback($postbackId))->toThrow(InvalidArgumentException::class)
        ->and(fn () => LunarFortis::getTransactionPostback($postbackId))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
})->with(['', '../transactions', 'abc?x=1']);
