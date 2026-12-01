<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Hyrograsper\LunarFortis\Actions\Payments\IssueTransactionApiId;
use Hyrograsper\LunarFortis\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\CartAddress;
use Lunar\Core\Models\CartLine;
use Lunar\Core\Models\Channel;
use Lunar\Core\Models\Country;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\CustomerGroup;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Price;
use Lunar\Core\Models\ProductVariant;
use Lunar\Core\Models\TaxClass;
use Lunar\Core\Models\TaxZone;
use Lunar\Core\Models\Transaction;

pest()->extend(TestCase::class)->in('Feature', 'Arch');

/**
 * @return array<string, mixed>
 */
function fortisTestConfig(): array
{
    return [
        'environment' => 'sandbox',
        'user_id' => 'test-user-id',
        'api_key' => 'test-api-key-not-real',
        'developer_id' => 'test-developer-id',
        'location_id' => 'test-location-id',
        'product_transaction_id' => 'test-product-transaction-id',
        'terminal_product_transaction_id' => null,
        'timeout' => 30,
        'connect_timeout' => 10,
        'retry' => [
            'attempts' => 3,
            'delay' => 0,
            'exponential_backoff' => false,
            'max_delay' => 0,
            'on_connection_error' => true,
            'on_status_codes' => [429, 502, 503, 504],
            'writes' => 'safe',
        ],
        'debug' => false,
    ];
}

/**
 * @return array<string, mixed>
 */
function fortisFixture(string $name): array
{
    $contents = file_get_contents(__DIR__."/Fixtures/fortis/{$name}.json");

    if ($contents === false) {
        throw new RuntimeException("Fixture {$name} not found.");
    }

    $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException("Fixture {$name} is not a JSON object.");
    }

    return $decoded;
}

/**
 * A Fortis transaction response from a scrubbed fixture, with fields replaced.
 *
 * @param  array<string, mixed>  $data
 */
function fortisTransaction(string $fixture, array $data = [], int $status = 200): PromiseInterface
{
    $body = fortisFixture($fixture);
    $body['data'] = array_replace((array) $body['data'], $data);

    return Http::response($body, $status);
}

function fortisError(string $fixture, int $status = 422): PromiseInterface
{
    return Http::response(fortisFixture($fixture), $status);
}

function fortisConnectionFailure(int $errno): ConnectionException
{
    $message = "cURL error {$errno}: test failure (see https://curl.se/libcurl/c/libcurl-errors.html)";

    return new ConnectionException($message, 0, new ConnectException($message, new PsrRequest('PATCH', '/v1/test')));
}

/**
 * Fakes Fortis with one step per request, in order. An int step fails the
 * request with that cURL errno; any other step is the response. Once the steps
 * run out the next fake answers, and with none left the request is a stray.
 *
 * @param  list<mixed>  $steps
 * @return ArrayObject<int, Request>
 */
function fakeFortis(array $steps): ArrayObject
{
    /** @var ArrayObject<int, Request> $requests */
    $requests = new ArrayObject;

    Http::fake(function (Request $request) use (&$steps, $requests): mixed {
        if ($steps === []) {
            return null;
        }

        $requests[] = $request;

        $step = array_shift($steps);

        if (is_int($step)) {
            throw fortisConnectionFailure($step);
        }

        return $step;
    });

    return $requests;
}

/**
 * @param  ArrayObject<int, Request>  $requests
 * @return list<string>
 */
function fortisRequestLines(ArrayObject $requests): array
{
    return array_map(
        static fn (Request $request): string => $request->method().' '.parse_url($request->url(), PHP_URL_PATH),
        array_values($requests->getArrayCopy()),
    );
}

function usd(int $decimalPlaces = 2): Currency
{
    return Currency::query()->where('code', 'USD')->first() ?? Currency::factory()->create([
        'code' => 'USD',
        'decimal_places' => $decimalPlaces,
        'exchange_rate' => 1,
        'default' => true,
    ]);
}

/**
 * A cart Lunar can turn into an order: one line, both addresses, nothing to ship.
 */
function orderableCart(?Currency $currency = null, int $unitPrice = 1500): Cart
{
    Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English', 'default' => true]);
    CustomerGroup::query()->firstOrCreate(['handle' => 'retail'], ['name' => 'Retail', 'default' => true]);
    TaxClass::query()->firstOrCreate(['name' => 'Default'], ['default' => true]);

    if (! TaxZone::query()->where('default', true)->exists()) {
        TaxZone::factory()->create(['default' => true]);
    }

    $currency ??= usd();
    $channel = Channel::query()->first() ?? Channel::factory()->create(['default' => true]);

    $variant = ProductVariant::factory()->create([
        'shippable' => false,
        'tax_class_id' => TaxClass::getDefault()?->id,
    ]);

    Price::factory()->create([
        'price' => $unitPrice,
        'currency_id' => $currency->id,
        'priceable_type' => $variant->getMorphClass(),
        'priceable_id' => $variant->id,
    ]);

    $cart = Cart::factory()->create(['currency_id' => $currency->id, 'channel_id' => $channel->id]);

    CartLine::factory()->create([
        'cart_id' => $cart->id,
        'purchasable_type' => $variant->getMorphClass(),
        'purchasable_id' => $variant->id,
        'quantity' => 1,
    ]);

    foreach (['billing', 'shipping'] as $type) {
        CartAddress::factory()->create([
            'cart_id' => $cart->id,
            'type' => $type,
            'country_id' => Country::factory(),
            'first_name' => 'Test',
            'line_one' => '1 Test Street',
            'city' => 'Testville',
            'postcode' => '12345',
        ]);
    }

    return $cart->refresh();
}

function cartTotal(Cart $cart): int
{
    return (int) $cart->recalculate()->total?->value;
}

function issueTransactionApiId(Cart $cart): string
{
    return app(IssueTransactionApiId::class)->handle($cart);
}

function usdOrder(array $attributes = []): Order
{
    return Order::factory()->create(array_replace(['currency_code' => usd()->code, 'total' => 1500], $attributes));
}

function fortisIntent(Order $order, array $attributes = []): Transaction
{
    return Transaction::factory()->create(array_replace([
        'order_id' => $order->id,
        'type' => 'intent',
        'success' => true,
        'driver' => 'fortis',
        'amount' => 1500,
        'reference' => '0000000000000000000000a1',
        'status' => 'auth_only',
        'card_type' => 'visa',
        'last_four' => '1111',
    ], $attributes));
}

function fortisCapture(Order $order, array $attributes = []): Transaction
{
    return fortisIntent($order, array_replace([
        'type' => 'capture',
        'reference' => '0000000000000000000000a4',
        'status' => 'approved',
        'amount' => 3000,
    ], $attributes));
}
