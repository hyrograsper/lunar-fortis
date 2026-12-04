# Fortis payment gateway integration for Lunar.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/hyrograsper/lunar-fortis.svg?style=flat-square)](https://packagist.org/packages/hyrograsper/lunar-fortis)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/hyrograsper/lunar-fortis/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/hyrograsper/lunar-fortis/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/hyrograsper/lunar-fortis/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/hyrograsper/lunar-fortis/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/hyrograsper/lunar-fortis.svg?style=flat-square)](https://packagist.org/packages/hyrograsper/lunar-fortis)

A comprehensive Fortis payment gateway integration for Lunar, providing both online and in-person terminal payment processing capabilities with a streamlined admin interface for terminal management.

This package includes two payment types (online and terminal), terminal management tools, database synchronization with the Fortis API, and a complete Filament admin interface for managing payment terminals.

## Requirements

- **PHP**: ^8.3
- **Laravel**: ^11.0 || ^12.0
- **Lunar**: ^1.0
- **Livewire**: ^3.0

> **Note**: This package requires Laravel 11+ because it depends on Lunar PHP, which only supports Laravel 11 and 12.

## Support us

[<img src="https://github-ads.s3.eu-central-1.amazonaws.com/lunar-fortis.jpg?t=1" width="419px" />](https://spatie.be/github-ad-click/lunar-fortis)

We invest a lot of resources into creating [best in class open source packages](https://spatie.be/open-source). You can support us by [buying one of our paid products](https://spatie.be/open-source/support-us).

We highly appreciate you sending us a postcard from your hometown, mentioning which of our package(s) you are using. You'll find our address on [our contact page](https://spatie.be/about-us). We publish all received postcards on [our virtual postcard wall](https://spatie.be/open-source/postcards).

## Installation

You can install the package via composer:

```bash
composer require hyrograsper/lunar-fortis
```

You can publish and run the migrations with:

```bash
php artisan vendor:publish --tag="lunar-fortis-migrations"
php artisan migrate
```

**Available Migrations:**
- `create_fortis_terminals_table` - Creates the `fortis_terminals` table for storing terminal information from the Fortis API

You can publish the config file with:

```bash
php artisan vendor:publish --tag="lunar-fortis-config"
```

This is the contents of the published config file:

```php
<?php

// config for Hyrograsper/LunarFortis
return [
    /*
    |--------------------------------------------------------------------------
    | Fortis Environment
    |--------------------------------------------------------------------------
    | Accepted values: 'sandbox', 'production'.
    */
    'environment' => env('FORTIS_ENVIRONMENT', 'sandbox'),

    /*
    |--------------------------------------------------------------------------
    | Payment Policy
    |--------------------------------------------------------------------------
    | 'automatic' will capture the payment immediately.
    */
    'policy' => env('LUNAR_FORTIS_POLICY', 'automatic'),

    /*
    |--------------------------------------------------------------------------
    | Fortis JavaScript SDK URLs
    |--------------------------------------------------------------------------
    */
    'js_url_sandbox' => env('FORTIS_JS_URL_SANDBOX', 'https://js.sandbox.fortis.tech/commercejs-v1.0.0.min.js'),
    'js_url_production' => env('FORTIS_JS_URL_PRODUCTION', 'https://js.fortis.tech/commercejs-v1.0.0.min.js'),

    /*
    |--------------------------------------------------------------------------
    | Status mapping
    |--------------------------------------------------------------------------
    */
    'status_mapping' => [
        'payment-authorized' => 'payment-authorized',
        'payment-received' => 'payment-received',
    ],

    /*
    |--------------------------------------------------------------------------
    | Elements Appearance Settings
    |
    | Settings will be applied separately for dark and light mode.
    | See Fortis Docs for all settings: https://docs.fortis.tech/v/1_0_0#/rest/elements/configuration-options/appearance-option
    |--------------------------------------------------------------------------
    */
    'elements' => [
        'appearance' => [
            'light' => [],
            'dark' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Success Redirect
    |--------------------------------------------------------------------------
    | Where to redirect when successful. Set false to disable.
    | If 'route_name' is set, it will redirect using routes.
    | If you do not want your route to be a signed route set 'use_signed_routes' to false (default: true)
    | If 'route_name' is not set, will try and use 'uri' to redirect. The 'uri' can be a full url or just uri.
    |
    | NOTE: A 'reference' query parameter will be passed along set to the \Lunar\Models\Order $order->reference.
    |
    */
    'success_redirect' => [
        'route_name' => null,
        'use_signed_route' => true,
        'uri' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Success Laravel Event
    |--------------------------------------------------------------------------
    | The Laravel Event Class to be dispatched. \Lunar\Models\Order $order will be passed in.
    | To disable set to null.
    |
    */
    'success_event_class' => null,

    /*
    |--------------------------------------------------------------------------
    | Success Livewire Event
    |--------------------------------------------------------------------------
    | The livewire event to be dispatched. \Lunar\Models\Order $order will be passed in.
    | To disable set to null.
    |
    */
    'success_livewire_event' => null,

    /*
    |--------------------------------------------------------------------------
    | HTTP Configuration
    |--------------------------------------------------------------------------
    | Configure HTTP client behavior for Fortis API requests.
    |
    */
    'http' => [
        /*
         * Request timeout in seconds
         */
        'timeout' => env('FORTIS_HTTP_TIMEOUT', 30),

        /*
         * Retry configuration
         */
        'retry' => [
            /*
             * Number of retry attempts for failed requests
             */
            'attempts' => env('FORTIS_HTTP_RETRY_ATTEMPTS', 3),

            /*
             * Delay between retries in milliseconds
             */
            'delay' => env('FORTIS_HTTP_RETRY_DELAY', 1000),

            /*
             * Whether to retry on connection errors (network issues)
             */
            'on_connection_error' => env('FORTIS_HTTP_RETRY_CONNECTION', true),

            /*
             * HTTP status codes that should trigger a retry
             * Common defaults: 429 (rate limit), 502 (bad gateway), 503 (service unavailable), 504 (gateway timeout)
             */
            'on_status_codes' => array_map('intval', explode(',', env('FORTIS_HTTP_RETRY_STATUS_CODES', '429,502,503,504'))),

            /*
             * Whether to use exponential backoff (multiplies delay by attempt number)
             * If false, uses fixed delay between retries
             */
            'exponential_backoff' => env('FORTIS_HTTP_RETRY_EXPONENTIAL', false),

            /*
             * Maximum delay in milliseconds when using exponential backoff
             */
            'max_delay' => env('FORTIS_HTTP_RETRY_MAX_DELAY', 10000),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Debug Logging
    |--------------------------------------------------------------------------
    | Turn debug logging on to view each step of the payment process.
    | Accepted values: true, false.
    |
    */
    'debug' => env('FORTIS_DEBUG', false),
];
```

Optionally, you can publish the views using

```bash
php artisan vendor:publish --tag="lunar-fortis-views"
```

## Configuration

### Environment Variables

Add the following environment variables to your `.env` file:

```env
# Required Fortis API credentials
FORTIS_USER_ID=your_fortis_user_id
FORTIS_USER_API_KEY=your_fortis_api_key
FORTIS_DEVELOPER_ID=your_fortis_developer_id
FORTIS_LOCATION_ID=your_fortis_location_id
FORTIS_PRODUCT_TRANSACTION_ID=your_product_transaction_id
FORTIS_TERMINAL_PRODUCT_TRANSACTION_ID=your_terminal_product_transaction_id
FORTIS_ENVIRONMENT=sandbox  # or 'production'

# Optional: transaction postbacks (see "Transaction postbacks")
FORTIS_POSTBACK_USERNAME=
FORTIS_POSTBACK_PASSWORD=

# Optional: HTTP Configuration (defaults shown)
FORTIS_HTTP_TIMEOUT=30                      # Request timeout in seconds
FORTIS_HTTP_RETRY_ATTEMPTS=3                # Number of retry attempts
FORTIS_HTTP_RETRY_DELAY=1000                # Delay between retries (ms)
FORTIS_HTTP_RETRY_CONNECTION=true           # Retry on connection errors
FORTIS_HTTP_RETRY_STATUS_CODES="429,502,503,504"  # HTTP status codes to retry on
FORTIS_HTTP_RETRY_EXPONENTIAL=false         # Use exponential backoff
FORTIS_HTTP_RETRY_MAX_DELAY=10000          # Max delay with exponential backoff (ms)

# Optional: Debug logging
FORTIS_DEBUG=false  # Set to true to enable debug logging
```

### Payment Configuration

Configure the payment types in your `config/services.php`:

```php
'fortis' => [
    'userId' => env('FORTIS_USER_ID'),
    'userApiKey' => env('FORTIS_USER_API_KEY'),
    'developerId' => env('FORTIS_DEVELOPER_ID'),
    'locationId' => env('FORTIS_LOCATION_ID'),
    'productTransactionId' => env('FORTIS_PRODUCT_TRANSACTION_ID'),
    'terminalProductTransactionId' => env('FORTIS_TERMINAL_PRODUCT_TRANSACTION_ID'),
],
```

### Binding Elements payments to the cart (opt-in)

Each time the payment form gets a client token, it also gets a random `transaction_api_id` (`lf-` followed by 32 hex characters). The package remembers the ids issued for each cart in the cache for an hour, and the payment form sends the current id to Fortis as a hidden Elements field. A new token always comes with a new id, because Fortis uses up the id on a declined attempt.

When binding is turned on, the package only accepts an Elements payment if the Fortis transaction record carries an id that was issued for the same cart. Any other payment is rejected with "The payment could not be verified." This stops a transaction made for one checkout from paying for another. Binding is off by default, so nothing changes until you turn it on:

```env
LUNAR_FORTIS_REQUIRE_TRANSACTION_BINDING=true
```

If you published the payment-form view, add the hidden field before you turn binding on, or every payment will be rejected. Read the token and id once at the top of the view:

```blade
@php($issuedClientToken = $this->issuedClientToken())
```

Pass them to the Alpine component as data attributes, not inside `x-data`. If the token sat inside `x-data`, every new token would change the attribute, and Livewire's re-render would start a second Alpine component while the first one still held the form:

```blade
<div x-data="{
        token: null,
        transactionApiId: null,
        /* ... */
    }"
    data-token="{{ $issuedClientToken['token'] ?? '' }}"
    data-transaction-api-id="{{ $issuedClientToken['transaction_api_id'] ?? '' }}"
    x-on:token-regenerated.window="tokenRegenerated($event.detail)"
    x-on:payment-error.window="showPaymentError($event.detail)">
```

Read them in `init()`, and take a new token and id from the `token-regenerated` event. Register the listeners with `x-on` as above, not `$wire.on` or `Livewire.on`, so Alpine removes them with the component:

```js
init() {
    this.token = this.$el.dataset.token || null;
    this.transactionApiId = this.$el.dataset.transactionApiId || null;
    // ...
},

tokenRegenerated(event) {
    if (event[0] === this.token) {
        return;
    }

    this.token = event[0];
    this.transactionApiId = event[1] ?? null;
    this.initPaymentForm();
},
```

Then add the field inside `fields` in `elements.create()`:

```js
fields: {
    billing: [ /* ... */ ],
    additional: [{name: 'transaction_api_id', value: this.transactionApiId, hidden: true}],
},
```

Binding needs a cache store that all your web servers share (for example Redis or the database).

### Releasing holds on refused payments

The Elements form authorizes the card first (`auth-only`). If the package then refuses the payment, for example because the cart total changed after the form loaded, the cart can no longer become an order, or the order already has a payment, the authorization would otherwise sit on the shopper's card until it expired. The package voids it straight away, but only when all of these are true:

- Fortis reports the transaction as authorized but not captured (status 102).
- The transaction isn't recorded against any order.
- The transaction carries a `transaction_api_id` that was issued for this cart.

The last check means the package never voids a payment that belongs to another checkout, so it works whether binding is on or off. It does need the hidden `transaction_api_id` field described above. Without that field, refused holds are left to expire as before. It also needs the same shared cache store as binding, even when binding is off. Issued ids expire from the cache after an hour, and after that a refused hold is left to expire. A failed void is logged, and the payment is still refused with the same message.

### Recovering after an Elements error

A client token can only be used once. If Fortis rejects a payment inside the Elements form, for example because of a validation error, Elements emits `error` and never emits `done`.

Since 2.4.1, two things protect against this:
- every full page load issues a fresh token, so a reload always brings back a working form;
- the bundled view shows the error in the payment-error modal, and its Ok button asks for a new token.

If you published the payment-form view, compare it with `resources/views/components/payment-form.blade.php` and bring over:

- the data attributes, `init()` and `tokenRegenerated()` shown above;
- `submitting: false` in the Alpine data, set to `true` in the `submitted` listener and back to `false` in `done`;
- `x-on:close="reset()"` on the `payment-error` modal, and remove `x-on:click="reset()"` from its Ok button. The form then gets a new token however the modal is closed (Ok, the close button or Enter). `reset()` no longer closes the modal itself;
- this `error` listener and its helper:

```js
elements.on('error', (event) => {
    const failedSubmission = this.submitting;

    this.submitting = false;

    this.$nextTick(() => {
        this.loading = false;
    });

    setTimeout(() => {
        Flux.modal('payment-processing').close();
    }, 500);

    if (! failedSubmission) {
        return;
    }

    this.error = this.elementsErrorMessage(event);

    setTimeout(() => {
        Flux.modal('payment-error').show();
    }, 500);
});
```

```js
elementsErrorMessage(event) {
    const fieldMessages = Object.values(event?.data?.meta ?? {})
        .map((field) => field?.message)
        .filter(Boolean);

    if (fieldMessages.length > 0) {
        return fieldMessages.join(' ');
    }

    return event?.data?.detail || 'Your payment could not be processed. Please try again.';
},
```

The modal only opens for an error after a submit. An error at any other time is left to Elements, as before.

## Admin Panel Integration

### Register the Filament Plugin

To enable the terminal management interface in your Lunar admin panel, register the Filament plugin in your `AppServiceProvider` or a dedicated service provider:

```php
use Lunar\Admin\Support\Facades\LunarPanel;
use Hyrograsper\LunarFortis\Filament\LunarFortisPlugin;

public function boot(): void
{
    LunarPanel::panel(function ($panel) {
        return $panel->plugins([
                new LunarFortisPlugin,
            ]);
    })->register();
}
```

This will add "Fortis Terminals" resource to your Lunar admin panel Settings section with terminal management capabilities.

### Admin Features

Once registered, you'll have access to:

- **Terminal Management**: Full CRUD operations for payment terminals
- **Bulk Sync**: Sync all terminals from Fortis API
- **Individual Sync**: Sync specific terminals
- **Capture Payments**: Process transactions directly from admin
- **Status Management**: Activate/deactivate terminals
- **Filtering & Search**: Advanced filtering by status and manufacturer codes
- **Terminal Monitoring**: View terminal status and sync information

## Usage

### Payment Types

This package provides two payment types:

#### 1. Online Payments (`fortis`)
For e-commerce/online transactions using Fortis Elements:

```php
// Configure in Lunar payment settings
'driver' => 'fortis',
'policy' => 'automatic', // or 'manual'
```

#### 2. Terminal Payments (`fortis-terminal`) 
For in-person transactions using physical terminals:

```php
// Configure in Lunar payment settings  
'driver' => 'fortis-terminal',
// Policy is always 'automatic' for terminal payments
```

### Terminal Management

#### Database Operations

```php
use Hyrograsper\LunarFortis\Models\Terminal;
use Hyrograsper\LunarFortis\LunarFortis;

// Sync all terminals from Fortis API
$stats = Terminal::syncFromFortis();
// Returns: ['created' => 3, 'updated' => 2, 'errors' => 0, 'total_processed' => 5]

// Sync a single terminal
$terminal = Terminal::syncSingleFromFortis('terminal_id_123');

// Query terminals
$activeTerminals = Terminal::active()->get();
$locationTerminals = Terminal::forLocation('location_id')->get();
$manufacturerTerminals = Terminal::byManufacturer('1')->get();
$readyTerminals = Terminal::where('active', true)->get();
```

#### API Operations

```php
$fortis = app(LunarFortis::class);

// Create a terminal
$terminal = $fortis->createSimpleTerminal('POS Terminal 1', '1234567890', 'app_id');

// List terminals with filtering
$terminals = $fortis->listTerminals([
    'filterBy' => [
        ['key' => 'active', 'operator' => '=', 'value' => '1']
    ]
]);

// Get specific terminal
$terminal = $fortis->getTerminal('terminal_id_123');

// Update terminal
$updated = $fortis->updateTerminal('terminal_id_123', [
    'title' => 'Updated Terminal Name',
    'active' => false
]);
```

### Terminal Payment Processing

#### Using Terminal Model

```php
use Hyrograsper\LunarFortis\Models\Terminal;

$terminal = Terminal::where('active', true)->first();

// Complete payment (authorize + capture)
$result = $terminal->processCompletePayment(1099, [
    'order_number' => 'ORD-12345',
    'description' => 'Coffee purchase'
]);

// Authorization only
$authResult = $terminal->authorizePayment(1099, [
    'order_number' => 'ORD-12345',
    'description' => 'Payment'
]);

// Capture authorized transaction
if ($authResult['success']) {
    $transactionId = $authResult['transaction_id'];
    $captureResult = $terminal->captureTransaction($transactionId, 1099);
}

// Check terminal readiness
if ($terminal->isReadyForPayments()) {
    $result = $terminal->processCompletePayment(1099, [
        'order_number' => 'ORD-12345',
        'description' => 'Payment'
    ]);
}
```

#### Using LunarFortis Class

```php
$fortis = app(LunarFortis::class);

// Complete authorization processing with automatic monitoring
$result = $fortis->processTerminalCreditCardAuth('terminal_123', 1099, [
    'order_number' => 'ORD-12345',
    'customer_id' => 'CUST-456'
]);

// Manual authorization handling
$response = $fortis->authorizeTerminalCreditCard('terminal_123', 1099, [
    'order_number' => 'ORD-12345'
]);
$statusCode = $response['data']['async']['code'];
$finalStatus = $fortis->waitForTerminalTransaction($statusCode);

// Capture the authorized transaction
if ($finalStatus['data']['progress'] >= 100) {
    $transactionId = $finalStatus['data']['id'];
    $captureResult = $fortis->captureTerminalTransaction($transactionId, 1099, [
        'order_number' => 'ORD-12345'
    ]);
}
```

### Looking up a transaction by `transaction_api_id`

Send your own `transaction_api_id` with a charge (terminal charges accept it as an option), and you can find the charge later even when you never received its Fortis id:

```php
use Hyrograsper\LunarFortis\Facades\LunarFortis;

$lookup = LunarFortis::findTransactionByApiId('pos-attempt-123');

if ($lookup->wasFound()) {
    $lookup->transaction;  // the Fortis transaction
    $lookup->statusCode(); // e.g. 102 for a hold, 101 for a captured sale
}

$lookup->wasNotFound();  // Fortis had no transaction with that id
$lookup->lookupFailed(); // Fortis could not be asked, or the answer was ambiguous ($lookup->error says why)
```

"Not found" only describes that moment. A terminal charge has no Fortis record while the reader is still waiting for the card (up to the terminal timeout), so do not treat "not found" as proof that nobody was charged. Anything the package cannot be sure of (an HTTP or connection error, more than one match, a different id in the reply) is reported as a failed lookup, never as "not found".

### Transaction postbacks (opt-in)

Fortis can POST to your app each time a transaction is created or updated, for example when a terminal hold appears after you stopped polling, or when a hold is voided or captured. The package receives the postback, re-reads the transaction from the API, and dispatches `Hyrograsper\LunarFortis\Events\TransactionPostbackReceived`. It never voids or captures anything itself.

**1. Credentials.** Pick a username and a long random password for Fortis to send, and add them to `.env`:

```env
FORTIS_POSTBACK_USERNAME=fortis
FORTIS_POSTBACK_PASSWORD=a-long-random-secret
```

and to the `fortis` block in `config/services.php`:

```php
'postbackUsername' => env('FORTIS_POSTBACK_USERNAME'),
'postbackPassword' => env('FORTIS_POSTBACK_PASSWORD'),
```

The route `POST /lunar-fortis/postbacks/transactions` (named `lunar-fortis.postbacks.transactions`) is only registered once both are set. It needs no CSRF exemption: it is outside the `web` middleware group. Change the path with `LUNAR_FORTIS_POSTBACK_PATH`, or the middleware with `lunar-fortis.postbacks.middleware`.

**2. Create one config per environment**, pointing at that environment's URL, e.g. in `php artisan tinker`:

```php
$config = LunarFortis::createTransactionPostback(
    route('lunar-fortis.postbacks.transactions'),
    config('services.fortis.postbackUsername'),
    config('services.fortis.postbackPassword'),
);

$config['id']; // keep this to check or delete the config later
```

Terminal charges only post for the product they ran on, so the config defaults to `terminalProductTransactionId`. Pass `['product_transaction_id' => ...]` as the fourth argument for another product. Fortis retries a delivery that gets a non-2xx reply (3 attempts, 5 minutes apart by default).

Fortis has no endpoint to list or read configs. `LunarFortis::getTransactionPostback($id)` returns a config by sending it an update with no changes (null when Fortis no longer has it), so it is still a write call on that account. To remove a config, use `LunarFortis::deleteTransactionPostback($id)` (false when it was already gone).

**3. Listen for the event:**

```php
use Hyrograsper\LunarFortis\Events\TransactionPostbackReceived;

Event::listen(function (TransactionPostbackReceived $event) {
    $event->transactionApiId(); // the id you sent with the charge
    $event->statusCode();       // current status, from the re-read transaction
    $event->status();           // StatusCode case, or null for a status the package has no case for
    $event->modifiedTs();
    $event->transaction;        // the full re-read transaction
    $event->postback;           // what the delivery itself said, amounts in cents
});
```

The same change can be delivered more than once and out of order, so the event can fire repeatedly for one transaction. Because the transaction is re-read, every event carries the current state; use the transaction id and `modifiedTs()` to skip what you have already handled. If the transaction cannot be re-read, the package answers 503 and Fortis tries again later.

### Lunar Integration

#### In Your Order Processing

```php
// Update this section on use.
// Right now I am doing a terminal transaction outside of payment driver
// so that I can get status and show updates in real time.
// Then I pass the transaction id to the payment driver to fetch transaction and store.
```

## Testing

```bash
# Run all tests
composer test

# Run with coverage (requires Xdebug or PCOV)
composer test-coverage

# Generate HTML coverage report
composer test-coverage-html

# Run tests in parallel
composer test-parallel

# Run only unit tests
composer test-unit

# Run only integration tests (requires valid Fortis credentials)
composer test-integration

# Run quality checks (format, analyse, test)
composer quality
```

### Code Coverage Setup

To use code coverage features, you need either Xdebug or PCOV installed:

**Option 1: Install Xdebug**
```bash
# macOS (via Homebrew)
brew install php@8.3-xdebug

# Ubuntu/Debian
sudo apt-get install php8.3-xdebug

# Or via PECL
pecl install xdebug
```

**Option 2: Install PCOV (faster alternative)**
```bash
pecl install pcov
```

After installation, enable the extension in your `php.ini` and restart your web server.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

- [Alec Garcia](https://github.com/alecgarcia)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
