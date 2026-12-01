# lunar-fortis 3.x

Public package `hyrograsper/lunar-fortis`, namespace `Hyrograsper\LunarFortis\`.
Fortis payments for **Lunar 2** (`lunarphp/core` 2.x, namespace `Lunar\Core\`) on PHP 8.4+
and Laravel 12/13. The Fortis API itself lives in `hyrograsper/laravel-fortis-client`.

## Versions
- This branch is the 3.x line: prereleases `v3.1.0-alpha.N`, first stable `v3.1.0`.
- **Never tag 3.0.0.** It was a withdrawn, unsupported build; caches may still hold it.
- 2.x (Lunar 1) gets security fixes only.

## Repo rules
- Public repo: no real Fortis ids, API keys, emails, names or card numbers anywhere,
  including fixtures and commit messages.
- Never read `.env*`. All HTTP in tests is faked (`Http::preventStrayRequests()`).
- Code style: Spatie Laravel guidelines, Pint strict rules, imports over FQCNs,
  early returns, no else. Logic lives in actions (`src/Actions/<Domain>/<VerbNoun>.php`,
  `final readonly`, one public `handle()`, constructor injection, no ambient state);
  drivers, Livewire, controllers, jobs and commands are thin shells that call actions.

## Lunar 2 facts (read in vendor/ at 2.0.0-beta.2)
- `PaymentManager` (a Laravel `Manager`) is bound as a plain **singleton** and aliased to
  `Contracts\PaymentManager`, which it does not implement. Type against the manager or the
  `Payments` facade.
- The manager caches **one driver instance per name** for the life of the process. `cart()`
  and `order()` clear each other, but `withData()` and `allowPartialPayment()` carry into the
  next call. Every driver method clears its state in `finally` (Octane, queue workers).
- Register payment drivers in **boot**, never register: extending during register resolves
  the manager before other providers can rebind it ("Driver [...] not supported"; 2.3.1).
- `CaptureOrder` and `RefundOrder` call the driver inside a DB transaction holding
  `lockForUpdate` on the order. A driver exception rolls back everything the driver wrote,
  including the record of money Fortis already moved: once Fortis confirms, record and
  return. An unknown outcome returns a failure and dispatches `FortisOutcomeUncertain`.
- `CaptureOrder` refuses an order that already has a successful capture.
- A declined capture or refund returns `success: false` and writes **no** transaction
  (Lunar docs). Refund attempts are counted in the capture's `meta` instead, so each
  deliberate attempt gets a new `transaction_api_id` and a resend reuses it.
- The transaction observer recomputes `payment_status` from the ledger: successful
  captures and refunds by sum, a successful `intent` makes it Authorized, any other row
  makes it Voided. Never set it by hand. Orders have no `status` column in Lunar 2.
- Record payment transactions **before** stamping `placed_at` (one notification email).
- `Order::total` is a plain integer; `Cart::total` is a `Price`. `Currency::decimal_places`
  is independent of Fortis cents: convert through `FortisAmounts`.
- `Cart::createOrder()` refreshes and recalculates the cart, reuses the draft order passed
  as `orderIdToUpdate`, and throws `LunarException` subclasses (`CartException`,
  `DisallowMultipleCartOrdersException`).
- Lunar's model docblocks miss `Order::$cart_id` and `Transaction::$captured_at`: use
  `whereBelongsTo($cart)` and `setAttribute('captured_at', ...)`.
- Spec 0077 adds `@experimental` intent capabilities (`CreatesPaymentIntents`,
  `ReconcilesPaymentIntents`, `SyncsPaymentIntents`, `SupportsPaymentHolds`). Not
  implemented yet; `authorize()` already follows its Placement rule (`reference` in
  `withData`, places on the cart's draft, idempotent for a placed order).
- `AbstractPayment::terms()` reads `PaymentTerms` from the driver config (`terms` key).

## Dependencies
- The client is required as `dev-main@dev` from its GitHub repository (`repositories`
  in composer.json). Replace it with a tagged release before `v3.1.0-alpha.1`.

## Carried over from 2.x (each was a production bug or a review finding)
- Verify every browser-reported payment server-side against the Fortis record: same id,
  amount, currency, status, and a `transaction_api_id` issued for this cart.
- Transaction binding is **on by default** in 3.x, with an opt-out.
- A full page load always gets a fresh client token; recover from an Elements `error`
  (not only `done`), because a rejected attempt uses up its token and its id.
- Void a refused authorization only when all hold: Fortis returns the same id with status
  102, no Lunar transaction records it (checked on the write connection, any driver), and
  its `transaction_api_id` was issued to this cart. Confirm the void (same id, status 201).
- Size the transaction lock from the HTTP settings (attempts, timeout, backoff), not a
  fixed number.
- Best-effort cleanup catches `Throwable`; it never turns a refusal into a 500.
- Handle a refused **update** of a cart's existing order like a refused create (CC-66), and
  allow one authorized payment per order under concurrent submits (CC-67).

## Commands
- `composer check` is the one gate: `composer validate --strict`, Pint `--test`, PHPStan
  level max (no baseline), Rector dry-run, Pest, type coverage 100, mutation testing
  (min 95). Under Laravel Herd, run mutation as
  `herd coverage vendor/bin/pest --mutate --everything --covered-only --parallel --min=95`.
- Tests boot Lunar through package discovery (`composer dump-autoload` runs
  `testbench package:discover`). SQLite by default; set `DB_CONNECTION=pgsql` and the
  `DB_*` variables to run on Postgres, as CI does.
