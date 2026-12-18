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

## Drive-style screen (branch feature/file-hub-drive, 2026-12-17)
Damell asked for File Hub to work like Google Drive, Vortex themed: folders or files at the top level, and choosing who sees something when adding it.
- Server (19cd1e9): documents can sit at the top level (`folder_id` null, admins add them, admins only by default); folders and documents can name people as well as roles; `createFolder`/`upload` take a who-can-see choice, re-checked on the server.
- Screen: the home section is "Files" (key `all`) and shows top-level files plus the folders the person can open whose parent is null or hidden from them (same rule as the sidebar tree). Nothing they can't open is listed.
- "+ New" menu (New folder, File upload) at the top of the sidebar, with a header copy on phones. The old New folder / Upload header buttons are gone.
- `partials/file-hub-picker.blade.php` (props `pickMode`, `pickRoles`, `pickUsers`, `pickAddUser`): Same as {folder} (inside a folder, with a summary), Only admins, or Choose roles and people (a level per role, Add a person rows). Used in New folder (only for people who manage the place; others see a note that it follows the folder), the new Upload dialog and the Access dialog (which replaced the checkbox grid). The drawer's Access tab lists named people.
- Uploads: when the page has `data-ask-access="1"`, the Alpine uploader holds picked/dropped files, calls `startUpload(count)`; `confirmUpload()` dispatches `file-hub-upload-go` with the choice, which the uploader sends with each file; Cancel dispatches `file-hub-upload-cancel` and the files are dropped. Otherwise files go straight up, following the folder.
- Right-click on a card or list row opens its menu (window event `vxfh-menu` with the item key). Admins can move items to "Files (top level)" (`moveTarget` = `FileHub::MOVE_TO_TOP`); the item keeps its current access.
- Tests: `FileHubDrivePageTest` (9) on top of `FileHubDriveTest` (11). File Hub: 59 passing.

## Downloads are plain links (fix/file-hub-download-freeze)
- Every download control (menu and right-click menu, drawer header, Preview tab's no-preview card, each old version in Versions) is an `<a href="route('file-hub.download')" download data-no-spa>`. Never a Livewire action, never inside something with a click handler.
- Why: `resources/js/spa-links.js` turns any plain `/admin/...` link click into `Livewire.navigate()`. For the download URL that fetched the whole file with `fetch()`, read it as text, pushed the URL into history and swapped the file's bytes in as the new page, with the full-screen navigation loader on top: the page froze. `download` (and `data-no-spa`) make both spa-links.js and the navigation loader in app.js leave the click to the browser, which saves the file and leaves the page as it was.
- Tests: `FileHubDownloadLinksTest`.

## Viewer, sharing and previews (feature/file-hub-preview, 2026-12-18)
Builds on PR 687 (paging in batches of 36, batched grants, people checklist) and includes PR 679's download fix.
- Viewer: `partials/file-hub-detail.blade.php` is now a centered window (`.vxfh-viewer`, full screen under 820px) with the preview in the middle. Info (`setDetailTab('details'|'versions'|'activity'|'access')`) opens a side panel; `detailTab = 'preview'` means the panel is closed. The preview is built whatever tab is open (parsed previews are cached per version). On phones Info replaces the preview until closed.
- Access picker (`partials/file-hub-picker.blade.php`): roles on the left (head count, whole-role level), the open role's people on the right (or Everyone) with checkboxes, Select all, a level each, "Set selected to", and a summary of every grant. `pickRoles` and `pickUsers` are entangled (deferred), so Save sends everything at once; `pickedChoice()` and the service re-check it unchanged. `pickAddUser`/`removePickUser` still exist for tests.
- Thumbnails: `file-hub.thumb` (`FileHubThumbnails`, GD only, no package) makes a 480px webp (png if no webp) once per version under `thumbs/` on the `file_hub` disk; images over 24 MP or 30 MB get none and the card keeps its icon. Thumbnails are not backed up (they are rebuilt on demand). PDFs and Office files have no thumbnails: that would need Imagick/Ghostscript or LibreOffice on the server.
- Caching: `file-hub.inline` and `file-hub.thumb` send ETag + Last-Modified with `private, no-cache`, and answer 304 only after the access check. `PerformanceHeaders` keeps that header for private, no-cache responses with an ETag (everything else signed-in stays `no-store`). Downloads stay `no-store`. Viewer URLs carry `?version=`.
- `spa-links.js` also leaves any `/admin` URL with a path segment starting `download` to the browser.
- Tests: `FileHubViewerTest`, `FileHubSharePickerTest`, plus `FileHubDownloadLinksTest`.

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
1. Browser check of every screen (grid/list, detail drawer and previews, access modal, the who-can-see picker, the New menu, right-click menus, uploads, light/dark, mobile), fix UI bugs, take screenshots for Damell. Not done yet: the previous workspace had no browser. The repo already takes screenshots in CI (`payroll-screenshots.yml`, `handbook-screenshots.yml`); a File Hub workflow on the same pattern would work.
2. PR #669 merged into Dev on 2026-12-17 (4eb3bf2). Damell then asked for File Hub to be on for everyone. No deploy.
