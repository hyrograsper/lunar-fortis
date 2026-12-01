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

## Lunar 2 facts (checked against 2.0.0-beta.2)
- `Lunar\Core\Managers\PaymentManager` is bound as a plain **singleton** and aliased to
  `Lunar\Core\Contracts\PaymentManager`, which it does not implement. Type against the
  manager class or the `Payments` facade.
- Register payment drivers in **boot**, never register: extending during register resolves
  the manager before other providers can rebind it, and the drivers vanish in queue
  workers ("Driver [...] not supported"; fixed in 2.3.1).
- Payment drivers keep per-call state on a singleton manager's cached instance. Keep that
  state out of the instance or clear it in `finally`; Octane reuses it across requests.
- `CaptureOrder` and `RefundOrder` call the driver inside a DB transaction holding
  `lockForUpdate` on the order, so the Fortis HTTP call runs under that lock. A driver
  exception rolls back everything the driver wrote, including the record of money Fortis
  already moved: once Fortis confirms, return a result and never throw.
- `CaptureOrder` refuses an order that already has a successful capture: one capture per
  order, so a partial capture cannot be followed by another.
- The transaction observer recomputes the order's payment status; never set it by hand.
- `AbstractPayment::terms()` reads `PaymentTerms` from the driver config (`terms` key).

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
