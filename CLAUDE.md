# VortexOps — Claude Code Reference

Internal operations platform for Vortex Breaks (Whatnot sports card break business).  
Stack: **Laravel 13 + Filament v5 + PHP 8.3 + MySQL 8.4** (SQLite `:memory:` for tests).

---

## Quick start

```bash
cp .env.example .env          # set APP_KEY, DB_*, WHATNOT_* at minimum
php artisan key:generate
php artisan migrate --seed
php artisan serve
php artisan queue:work         # separate terminal — needed for notifications
```

Docker (production-like):
```bash
cp .env.example .env.docker    # fill in values
docker compose up -d
```

---

## Email Configuration (Resend)

VortexOps uses **Resend** for email delivery in production. Get your API key from [resend.com/api-keys](https://resend.com/api-keys).

### Setup

```bash
# .env
MAIL_MAILER=resend
RESEND_API_KEY=re_xxxxxxxxxxxxxxxx
```

### Development

For local development, use `log` driver (emails logged to storage/logs):
```bash
MAIL_MAILER=log  # default — emails go to laravel.log
```

Or use `array` for testing:
```bash
MAIL_MAILER=array  # in-memory queue for tests
```

### Sending emails

```php
use Illuminate\Support\Facades\Mail;

Mail::to('user@example.com')
    ->send(new YourMailable($data));
```

Resend is configured in `config/services.php` and `config/mail.php`.

---

## Running tests

```bash
php artisan test               # uses SQLite :memory: (phpunit.xml)
php artisan test --filter ReceivingService
```

Tests use `RefreshDatabase`. Spatie roles are **not** seeded between tests — never rely on `assignRole()` in tests; use `isOwner()` (email check only) or direct model factories.

---

## Key patterns

### Filament v5 custom pages
Use `getView(): string` — **not** `protected static string $view`. The static property conflicts with the parent class and causes a PHP fatal.

```php
public function getView(): string
{
    return 'filament.pages.my-page';
}
```

### Module gating (`AdminModules`)
Every resource declares `protected static string $moduleSlug = 'streams'` and uses `HasModuleAccess`. Disabling a module fully hides it from navigation and blocks its routes — no extra route protection needed.

Only the owner (`dbellcreations@gmail.com`) can see the module toggle UI and enable/disable modules.

```php
AdminModules::isEnabled('inventory');  // memoized per request
AdminModules::flushMemo();             // call after saving settings
```

### Owner vs Admin
- `User::isOwner()` — email check, single super-user (module toggles, streamer balances widget)
- `User::isAdmin()` — Spatie role `admin` (most admin pages)
- `User::isShowSupervisor()` — role `streamer_supervisor`, held **on top of** `streamer`. Sees, creates and edits every show and works the whole Shows menu (`canManageShows()`), reads every show report with its product cost (read-only for others'), and opens any streamer from the Streamer Directory (its own top-nav link) for their schedule and past shows with gross, net and product cost, but never sees pay, rates or profit (`canSeeShowMoney()` is admin-only; `ShowResource::supervisorWithoutMoney()`, `StreamerLogResource::supervisorViewingOthers()`). Also runs products and the warehouse: creates, edits (incl. average cost) and deletes products, and adds, counts, moves and corrects stock at Main and the other shared locations plus their own shelf — never another streamer's shelf (`StockGate::runsWarehouseStock()`; `InventoryVisibility::isReadOnlyStreamer()` excludes supervisors). Owner-only to grant. `php artisan roles:show-supervisor {email?} [--remove]`.

### Filament schemas (v5)
Use `Schema` and `Filament\Schemas\Components\*` — **not** `Form` / `Filament\Forms\Components\*`. The namespace changed in v5.

### Lazy loading disabled
`AppServiceProvider` disables lazy loading in non-production. Always eager-load in service methods:
```php
$case->load('palletLine.inventoryItem');
```
Or pass already-loaded relations explicitly (see `ReceivingService::creditStock()`).

---

## Domain map

| Area | Models | Service | Filament |
|------|--------|---------|---------|
| Shows / streams | `Show`, `ShowStreamer` | — | `ShowResource` |
| Payouts | `Payout`, `WeeklyPayoutBatch` | `PayoutService` | `PayoutResource` |
| Inventory | `InventoryItem`, `InventoryLocation`, `InventoryStock` | `ReceivingService` | `InventoryItemResource` |
| Receiving | `Pallet`, `PalletLine`, `InventoryCase` | `ReceivingService` | `PalletResource`, `ReceivePallet` page |
| Vendors | `Vendor` | — | `VendorResource` |
| Streamers | `Streamer` | `PayoutService` | `StreamerResource` |
| Whatnot scrape | `WhatnotChannel` | `WhatnotScraper` | Settings page |
| Sheet import | `Product` | `ProductSheetImporter` | `ImportInventorySheet` page, `inventory:import-cost-sheet` |
| Handbook | — | `InventoryManual` (content) | `Handbook` page, `ExportController@inventoryManualPdf` |
| Show performance | `Show` | `ShowPerformanceReport` (on `ProfitLossReport` rows) | `ShowPerformance` page — day/time heatmap, leaderboard, champion |

---

## Whatnot scraper

No public API exists. `App\Services\WhatnotScraper` shells out to
`scripts/whatnot-runner.cjs`, which routes every real data mode (`shows`,
`analytics`, `orders-batch`, `shipments-batch`, `ledger`, etc.) to the
**Scrapling** Python backend by default — `scripts/whatnot-scrapling-stealthy.py`
(a `StealthySession` wrapper around `scripts/whatnot-scrapling.py`'s
`DynamicSession`-based logic), run under `.venv/bin/python` if present, else
`python3`. `WHATNOT_BROWSER_BACKEND=local` (the config default) is a legacy
alias that still resolves to Scrapling, so this is the path every channel runs
through unless it's explicitly overridden.

The old Playwright/Node script (`scripts/whatnot-scraper.cjs`) is kept only as
an **opt-in emergency fallback** — reached solely when `WHATNOT_SCRAPER_FALLBACK=1`
(default `0`, i.e. off) and Scrapling fails with an exit code outside
{3, 4, 5}, or when `WHATNOT_BROWSER_BACKEND=attached` (CDP) is set. Don't add
new scraping logic there; it is not what runs day to day.

```bash
php artisan whatnot:import              # uses WHATNOT_LIMIT (default 50)
php artisan whatnot:import --debug      # saves screenshots to /tmp/whatnot-debug-*.png
php artisan whatnot:import --channel=1
```

| Exit | Meaning | What to do |
|------|---------|-----------|
| `0` | Success — JSON on stdout | — |
| `1` | General/nav error | Read stderr |
| `2` | Selector miss | Update the extraction logic in `scripts/whatnot-scrapling.py` |
| `3` | Bot challenge or signed-out page | `php artisan whatnot:login` — the session lapsed |
| `4` | Rate limited | Wait; running more often makes it worse |

Exit 3 matters most: Whatnot sits behind Cloudflare, which answers an automated
browser with a challenge rather than the login form, so **the scraper cannot sign
itself in**. It reuses a session a human established. Before this code existed a
challenge surfaced as exit 2, sending you hunting for a form that was never served.

### Authentication

Cookie-based, never credential-based in practice:

```bash
php artisan whatnot:login                  # setup guide + status
php artisan whatnot:login --test           # is the stored session still good?
php artisan whatnot:login --cookie-file=…  # import a Cookie-Editor / storageState export
php artisan whatnot:login --paste          # paste the JSON straight in
```

Cookies land in `storage/whatnot-cookies.json` (override with `WHATNOT_COOKIES_FILE`)
and typically last 30–90 days. The persistent browser profile refreshes its own
session, so the bootstrap file is only re-read when the profile has no cookies or
the file's mtime is newer than the last load.

`WHATNOT_EMAIL` / `WHATNOT_PASSWORD` are optional and only used by the form-login
fallback, which Cloudflare generally blocks.

---

## Payout types

| Type | Key fields |
|------|-----------|
| `profit_share` | `profit_share_pct` |
| `pwe_labels` | `pwe_rate`, `label_rate`, `hourly_rate` |
| `hybrid` | hourly + profit_share + tips + `burden_rate_type/value` |
| `hourly` | `hourly_rate` × hours |
| `package` | flat `package_rate` |
| `flat_rate` | fixed `flat_rate` |
| `custom_formula` | expression string, Shunting Yard eval |
| `sales_split` | `house_cut_percentage` (business keeps it; a show's `house_cut_override` wins for that show) |
| `shift_share` | Estill hourly: `hourly_rate` × hours + `pwe_rate` × envelopes + `label_rate` × packages + `payout_percentage` × (Whatnot net − product cost − burden − hourly − shipment pay), share floored at 0; burden = `burden_rate_value` flat $/show or % of net |

Tips: a business with `tips_monthly` takes tips off the main line onto a `show_tips` line that only a `tips` pay run pays (`PayRunSchedules::scopeToKind`). `App\Support\BusinessTransfer` gives each run's separate-account transfer: product cost + (Whatnot net − payouts on the run).

Ledger chargebacks: an Estill streamer's approved ledger charges (shipping, refunds, adjustments — `LedgerChargeReport`) flow into their draft pay run as `PayRunLedgerCharge` rows (`PayRunLedgerChargeService::sync`, on draft build and when the run is opened; lines before the `payroll_ledger_charges_since` setting — Payment Structures → Draft calculation options — are ignored). On the draft each can be edited or removed (waived, kept with its note) with a reason; finalizing withholds them after loans, oldest first, never past the person's pay — what doesn't fit is marked `carried` and the next draft picks it up. A pay run type's `ledger_charges` switch (on by default, off for tips/one-off) decides whether its runs carry them. Streamers see each line's status on My Charges. Other businesses' (VCX) chargebacks are never taken from pay: tied to a show, they come off that channel's net (`BusinessChannelNet`, the VCX streams card) and the business transfer (`BusinessTransfer::chargebacksForShows`). Every pay change and action on a run shows in its History card (`ViewWeeklyPayoutBatch::history()`, from the activity log).

Channel routing: streamer's `channel_routing_rules` JSON array `[{channel, bank_label}]` — case-insensitive match against show's channel name → populates `routing_bank_label` on payout.

---

## Receiving workflow

1. Create `Pallet` (vendor, PO number)
2. Add `PalletLine`s (item, location, expected cases/units, unit cost)
3. Map lines (`mapLine`) — sets FK on PalletLine
4. Receive via barcode scanner OR "Receive All" per line  
   - `receiveCaseByBarcode(string)` — lookup by barcode field
   - `receiveAllCasesForLine(PalletLine)` — auto-generates stubs if none exist
5. `receivePallet(Pallet)` — validates all lines mapped, receives all

`products.average_cost` is a **live weighted average of what's currently on hand**,
not a lifetime average of everything ever bought. Every costed receipt opens
an `InventoryLot` (`quantity`, `unit_cost`, `remaining_quantity`); every real
depletion (a sale, a giveaway, damage, a physical-count shrinkage — not a
transfer between locations, which doesn't change the total) consumes the
oldest active lots first. `average_cost` is recomputed as
`SUM(remaining_quantity × unit_cost) / SUM(remaining_quantity)` across a
product's active lots, and holds at the last known value once every lot is
depleted rather than resetting to 0. `App\Services\InventoryLotService` is
the single place this lives — `open()`, `consume()`, `recompute()`,
`releaseForPalletLine()` — used by `ReceivingService`, `InventoryService`,
`ContainerBreakdownService`, `PalletCorrectionService` (cost corrections
rewrite the specific lot a line opened, not the item's whole history), and
`PalletArchiveService` (archiving a pallet releases its lots; restoring it
reopens them). `total_units_received` is a separate, untouched lifetime-volume
counter — it no longer feeds cost.

Locations have an audience: everyone (no businesses, no streamer), certain businesses (the `business_inventory_location` pivot, `InventoryLocation::businesses()` — one business or several sharing it), or one streamer (`streamer_id`; `business_id` is then just their business, for listing). `Streamer::inventoryLocations()` is a streamer's own locations plus their business's storage; a business with no active storage of its own (`InventoryLocation::businessHasPool()`) falls back to the shared Main Storage and the receiving warehouse.

Stock received before this shipped (or through a path that still doesn't
lot-cost it) can leave a gap between on-hand quantity and lot coverage; run
`php artisan inventory:backfill-lots --apply` to cover it with a synthetic
lot priced at each item's current cost.

---

## Product sheet import

`ProductSheetImporter` reads a workbook into the catalogue and is shared by two
callers — deliberately, so the preview cannot describe different behaviour from
the write:

| Caller | What it does |
|--------|--------------|
| `ImportInventorySheet` page | Upload → `plan()` renders every row → `apply()` on confirm |
| `inventory:import-cost-sheet` | Same, with `--dry-run` for the plan and `--overwrite-prices` |

- Headers are found **by name, wherever they sit** (`PRODUCT NAME`, `SKU`, `Type`,
  `Auction or BIN?`, `Cost`, `Sale price / Target`). Only `PRODUCT NAME` is required.
- Matching is by SKU, then by trimmed lowercase name — so a re-import updates
  rather than duplicating.
- A price cell holding a formula uses the **result saved in the file** (Sheets/Excel store it); with no saved result (or a saved 0) it is **skipped and reported**, never cast to 0.00.
- Costs, targets and `sold_as` already set are left alone unless `overwrite` is
  passed; `average_cost` is never written here — it belongs to receiving.

### `sold_as` (Auction / BIN / Both)

Free-text column on `products`, normalised on import (`buy it now` → `BIN`,
`either` → `Both`) but never rejected — an unrecognised value is stored as typed.
Pickers offer `Product::soldAsOptions()` plus whatever is in the data, so a
hand-typed value stays selectable and filterable.

---

## The handbook

`App\Support\InventoryManual` holds the content — sections, steps, field tables,
troubleshooting, screen index — and **both** the on-screen `Handbook` page and the
printed PDF render from it, so they cannot drift.

- Screenshots live in `public/guide/manual/` and are tracked in git.
- A step may carry `more` for a long form captured in parts.
- Tests enforce the standard: every step has a screenshot on disk, every step has
  a field table, every named field has an explanation, and no screenshot sits in
  the folder unreferenced. See `InventoryManualPdfTest`.
- Other modules get a handbook by adding a class of the same shape and a row in
  `Handbook::modules()`.

---

## Settings storage

All settings live in the `settings` table (key/value). Use `Setting::get($key, $default)` / `Setting::set($key, $value)`.

JSON arrays (notification users) are stored encoded: `json_encode([1, 2, 3])`.

---

## Cache (Redis)

The cache moves from the database to Redis on its own: each bare-metal deploy
checks for a Redis server (`REDIS_HOST`/`REDIS_PORT`, default 127.0.0.1:6379)
and, if one answers, sets `CACHE_STORE=redis_failover` (Redis, falling back to the MySQL cache table — locks included, via `App\Cache\LockFailoverStore` — whenever Redis stops answering; a `.env` still on plain `redis` is moved to it on the next deploy), `REDIS_CLIENT` (phpredis if the
extension is loaded, else predis) and a per-environment `CACHE_PREFIX` (Prod and
Dev share the server), then runs `php artisan cache:probe redis --locks-free`.
A failed probe, or a database cache lock still held by a Whatnot run, puts
`.env` back. Sessions and queues are untouched. `VORTEX_REDIS_CACHE=off` opts out.

## Fulfillment demo (Dev / staging)

`php artisan fulfillment:demo` builds a believable Fulfillment Center (shows
packing, on hold, paused, ready, waiting for sign-off, signed off; a week of
shifts) plus two sign-ins: `fulfillment-admin@vortexops.test` (manager) and
`fulfillment-worker@vortexops.test` (packer). Every non-Production deploy
(`scripts/baremetal-deploy.sh`, `deploy-optimize.sh`, `pull-and-optimize.sh`)
runs it with `--refresh`. `--logins` prints the sign-ins, `--remove` deletes
the demo, and it refuses to run when `APP_ENV=production`.

## Data retention

`php artisan storage:trim` (nightly, dry run without `--apply`; Sundays it also
runs `--optimize` to hand freed space back to MySQL) keeps the database lean.
It never removes business records or anything a person entered. It trims:
old raw API copies, import/sync logs and failed jobs (30 days), handled
webhook deliveries (30 days; failed ones 90), read notifications (60 days),
the activity log (90 days), automatic show changes from the sync (180 days;
people's edits stay), Whatnot value history (180 days, newest per field
kept), label print jobs (90 days), scanner logs (1 year), finished job
batches (7 days), expired database-cache rows and sessions idle 7+ days.
Add a rule there, with a case in `StorageRetentionTest`, rather than a new
command.

## Scheduler / queue

- Queue worker: `php artisan queue:work --sleep=3 --tries=3 --timeout=120`
- Scheduler: `php artisan schedule:run` every minute (docker compose `scheduler` service)
- DB backup runs daily at 02:00 via `Schedule::command('db:backup')`

---

## Docker

```
app         → Apache + PHP, port 8080
worker      → queue:work
scheduler   → schedule:run loop (every 60 s)
mysql       → MySQL 8.4, health-checked
ollama      → profile: ai (opt-in)
```

Image tagged as `ghcr.io/damell01/vortexops:latest`.

`docker/php-entrypoint.sh` waits for MySQL (`WAIT_FOR_DB=true`), runs migrations if `RUN_MIGRATIONS=true`, creates `storage:link`.

---

## CI / CD (GitHub Actions)

| Workflow | Trigger | What it does |
|----------|---------|-------------|
| `.github/workflows/ci.yml` | push / PR to `main` or `develop` | Composer install, PHPUnit (SQLite :memory:) |
| `.github/workflows/deploy.yml` | push to `main` (manual dispatch too) | Build Docker image → GHCR → SSH pull+restart on VPS |

Required GitHub secrets for deploy:
- `GHCR_PAT` — personal access token with `write:packages`
- `VPS_HOST`, `VPS_USER`, `VPS_SSH_KEY` — SSH access to production server

---

## Gotchas

- `inventoryLocations_count` (not snake_case) — Filament `->counts('inventoryLocations')` keeps the relation name as-is.
- `storage/app/public` symlink — run `php artisan storage:link` once after first deploy; the entrypoint script does this automatically.
- Module memo is per-request; after `Setting::set('enabled_admin_modules', ...)` call `AdminModules::flushMemo()` or the old value persists for the rest of that request.
- Filament v5 form fields live in `Filament\Schemas\Components\*`; the old `Filament\Forms\Components\*` namespace alias may or may not be present — check before using.
