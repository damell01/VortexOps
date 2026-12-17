# File Hub: hand-off notes

Kept up to date on `feature/file-hub` (draft PR #669 into `Dev`). Read this first if you're picking the work up.

## Rules (from the owner, Damell)
- Every permission check runs on the server. A route or Livewire action the user isn't allowed returns 404, and restricted files never appear in search, favorites, recent, shared or direct URLs.
- File Hub is on for everyone (Damell, 2026-12-17). People see only what their roles can open; the owner can switch the `files` module off under Modules.
- Don't merge into Dev and don't deploy without Damell's yes.
- Don't touch the separate redesign or accounting-export work. Payroll, accounting, inventory and fulfillment must keep working.
- No new packages without checking Laravel 13 / Filament 5 support, license and maintenance, and getting Damell's yes. None are needed so far.
- Files live on the private disk `file_hub` (`storage/app/private/file-hub`).
- Accounting users may use File Hub (Damell, 2026-12-17). `RestrictAccountingAccess` lets them reach only the File Hub page, `file-hub.*` routes and Livewire updates whose components are all the File Hub page or Filament's toast component; everything else stays closed (`FileHubAccountingAccessTest`).

## What's built
- `config/filehub.php`, the `file_hub` disk in `config/filesystems.php`
- Migration `2026_12_18_090000_create_file_hub_tables.php`: folders, documents, versions, folder/document permissions, favorites, recent views, shares
- `app/Models/FileHub*.php`
- `app/FileHub/`: `FileHubAccess` (permission resolution), `FileHubService` (all writes, activity log `file_hub`, permission matrix), `FileHubUploadValidator`, `FileHubPreview`, `FileHubNotifier`, `FileTypes`, `Abilities`, `FileHubRoles`
- `app/Http/Controllers/FileHubController.php` + routes `file-hub.*` under `admin/file-hub` in `routes/web.php`
- `app/Filament/Pages/FileHub.php` (single Livewire page) and views in `resources/views/filament/pages/file-hub.blade.php` + `partials/file-hub-*.blade.php`
- `resources/css/file-hub.css`, `resources/js/file-hub-viewer.js`, Alpine `fileHubUploader` / `fileHubPdf` in `resources/js/app.js`
- The `files` module is on by default (migration `2026_12_18_100000_turn_on_file_hub.php` adds it once to a saved module list; the owner can switch it off under Modules)
- "Files" nav link (shown to everyone who can open File Hub, accounting users included), `files` module entry, Files notification group
- `database/seeders/FileHubDemoSeeder.php` (local/testing only, password `file-hub-demo`)
- `storage:trim` keeps `file_hub` activity history (test in `StorageRetentionTest`)
- `file-hub:backup` (copies new stored files + a gzipped JSON snapshot of the File Hub tables to `filehub.backup_path`, prunes snapshots after 30 days) and `file-hub:verify [--backup]` (checks every version against its sha256), scheduled in `routes/console.php`
- Archive and version restore ask in the page's own dialog (`startArchive`/`confirmArchive`, `startRestoreVersion`/`confirmRestoreVersion`), never the browser's confirm box
- Tests in `tests/Feature/FileHub/` (access, routes, backup, page render, accounting, confirm dialogs): 39 passing
- Version replace (`file-hub.replace`) answers 404 without access, like the other file routes

## Run locally
```
cp .env.example .env; set DB_CONNECTION=sqlite; php artisan key:generate
php artisan migrate && php artisan db:seed --class=FileHubDemoSeeder
npm ci && npm run build      # tests need public/build/manifest.json
php artisan serve            # owner email from config app.owner_email, password file-hub-demo
php artisan test --compact
```

## Test status
Full suite on this branch: every failure also fails on Dev (`FulfillmentCenterWorkflowTest`, `FulfillmentCenterTest`, `CustomRoleGrantsAreObeyedTest`, `FulfillmentDemoCommandTest`, `FulfillmentHeadsUpTest`, `NoBrowserDialogsTest` for `shows.blade.php`). None are from File Hub.

## What's left, in order
1. Browser check of every screen (grid/list, detail drawer and previews, access modal, uploads, light/dark, mobile), fix UI bugs, take screenshots for Damell. Not done yet: the previous workspace had no browser. The repo already takes screenshots in CI (`payroll-screenshots.yml`, `handbook-screenshots.yml`); a File Hub workflow on the same pattern would work.
2. PR #669 merged into Dev on 2026-12-17 (4eb3bf2). Damell then asked for File Hub to be on for everyone. No deploy.
