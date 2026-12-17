# File Hub: hand-off notes

Kept up to date on `feature/file-hub` (draft PR #669 into `Dev`). Read this first if you're picking the work up.

## Rules (from the owner, Damell)
- Every permission check runs on the server. A route or Livewire action the user isn't allowed returns 404, and restricted files never appear in search, favorites, recent, shared or direct URLs.
- File Hub stays behind the owner-gated module `files` in `AdminModules`, which is not enabled by default, until Damell says it's ready.
- Don't merge into Dev and don't deploy without Damell's yes.
- Don't touch the separate redesign or accounting-export work. Payroll, accounting, inventory and fulfillment must keep working.
- No new packages without checking Laravel 13 / Filament 5 support, license and maintenance, and getting Damell's yes. None are needed so far.
- Files live on the private disk `file_hub` (`storage/app/private/file-hub`).
- Accounting-role access is waiting on Damell's decision. Don't change `RestrictAccountingAccess` for it.

## What's built
- `config/filehub.php`, the `file_hub` disk in `config/filesystems.php`
- Migration `2026_12_18_090000_create_file_hub_tables.php`: folders, documents, versions, folder/document permissions, favorites, recent views, shares
- `app/Models/FileHub*.php`
- `app/FileHub/`: `FileHubAccess` (permission resolution), `FileHubService` (all writes, activity log `file_hub`, permission matrix), `FileHubUploadValidator`, `FileHubPreview`, `FileHubNotifier`, `FileTypes`, `Abilities`, `FileHubRoles`
- `app/Http/Controllers/FileHubController.php` + routes `file-hub.*` under `admin/file-hub` in `routes/web.php`
- `app/Filament/Pages/FileHub.php` (single Livewire page) and views in `resources/views/filament/pages/file-hub.blade.php` + `partials/file-hub-*.blade.php`
- `resources/css/file-hub.css`, `resources/js/file-hub-viewer.js`, Alpine `fileHubUploader` / `fileHubPdf` in `resources/js/app.js`
- "Files" nav link (hidden for accounting users), `files` module entry, Files notification group
- `database/seeders/FileHubDemoSeeder.php` (local/testing only, password `file-hub-demo`)
- `storage:trim` keeps `file_hub` activity history (test in `StorageRetentionTest`)

## Run locally
```
cp .env.example .env; set DB_CONNECTION=sqlite; php artisan key:generate
php artisan migrate && php artisan db:seed --class=FileHubDemoSeeder
npm ci && npm run build      # tests need public/build/manifest.json
php artisan serve            # owner email from config app.owner_email, password file-hub-demo
php artisan test --compact
```

## CI note
`php-checks` fails the same `FulfillmentCenterWorkflowTest`, `FulfillmentCenterTest` and `CustomRoleGrantsAreObeyedTest` cases on Dev itself. Those failures are not from File Hub.

## What's left, in order
1. PHPUnit tests: inheritance and overrides, owner control, archived restrictions; search/favorites/recent/shared hiding; direct URL 404s on every route and Livewire action; upload validation; versions and restore; move with keep-access; copy, zip; notifications not leaking; module gating.
2. `file-hub:backup` and `file-hub:verify` (files plus metadata), scheduled.
3. Browser check of every screen (grid/list, previews, access modal, uploads, light/dark, mobile), fix UI bugs, take screenshots for Damell.
4. Full suite with assets built, compare to Dev, update the PR description, mark ready for review. Merging waits for Damell.
