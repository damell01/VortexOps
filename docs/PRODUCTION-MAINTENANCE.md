# VortexOps production maintenance runbook

## Operating policy
Maintenance mode here means normal live service with limited development, not Laravel's artisan down mode. Preserve current on-hand weighted-average costing, saved cost references for sold-out products, historical report snapshots and existing payroll formulas. No automatic historical repricing or ledger deduplication.

## Routine checks
- Daily: health:check, whatnot:sync-health, backup freshness and checksum; check failed queue jobs and disk space.
- Weekly: inventory:preview-fifo (legacy name, read-only cost coverage check), review overdue API resources and retention preview, review disk growth.
- Monthly: isolated regression suite, dependency/security review, recovery drill and access review.
- Alerts: investigate fresh sync overdue after 10 minutes, catchup/recent after 30, analytics after 60, finance after 180; finance retries every 10 minutes when due (one-hour success gate). Busy locks are not proof of failure. Never clear shared cache or force-release active locks.

## Release
Use the [Deploy workflow](https://github.com/damell01/VortexOps/actions/workflows/deploy.yml) for normal Production releases. Validation runs against SQLite and MySQL. If either fails, the workflow skips the VPS deployment. Compare the intended commit, the deploy job result, and the deployed revision before assuming a change is live.

For an approved manual release, run `bash scripts/pull-and-optimize.sh Production` from `/var/www/vortexops`. The script performs its own fast-forward pull. Keep shared cache state and sync locks intact. Avoid general cache clearing on the live application. Review a diverged checkout before taking any action that discards its changes.

Smoke-test inventory cards, table, stock history, edit/save and receiving, then show reports, payroll preview and fulfillment. Use an isolated environment for actions that create records or dispatch messages. To roll back compatible code, prepare a revert through the release workflow. Handle schema and financial recovery separately.

### Email verification

The shared redesign and its regression test are on Production at `ed5f6b8`. Its automatic deployment was blocked in validation. Check the latest successful deployment before checking live templates.

1. Run `bash scripts/maintenance-regression.sh WeeklyOwnerSummaryTest` from a checkout with development dependencies and compiled Vite assets. It runs a temporary copy with isolated settings. The command checks the rendered HTML, summary calculations, and recipient routing.
2. Use the rendered sample from the isolated test environment. A Chromium check passed at 320, 390, 768 and 1280 pixels and confirmed the Outlook fallback markup is present. In a test environment, deliver it to controlled mailboxes and review Apple Mail on iPhone, Gmail on web and mobile, and classic Outlook on Windows. Check layout at narrow widths, headings and column values, the dashboard button, the notification-settings link, and the plain-text version. Record client, version, and result.
3. For missing live email, verify the published audience and Email selection, `NOTIFICATION_EMAILS_ENABLED`, **Admin → Notifications → Manage Email**, the recipient's email preference, and the mailer and queue status. Check Email Log and the mail provider before trying again.

## Regression isolation
Run in a separate checkout, without production .env or cached configuration. Use SQLite :memory:, array cache/session/mail, fake external requests, and no production credentials. Confirm effective DB connection before running RefreshDatabase tests. Do not run tests against the live deployment database.

## Backups and recovery
Run `php artisan db:verify-backup` for the newest local file in `storage/app/backups`. Use `--verify-mirror` when a mirror is configured, then independently confirm it is encrypted and off-server. A second path on the same server does not verify off-server recovery. Test restore into an isolated database/server with no production credentials, jobs, webhooks or scheduler. Never use db:restore against production as a test. Retain MySQL binary logs for recovery; do not delete manually. Do not prune active Docker volumes.

## Acceptance gates
- No PHP or Blade compile errors; core pages render for authorized roles.
- Sold-out average displays as unavailable; price reference remains editable; no quantity or reason required for price edits.
- Blank intake uses saved cost where available; unknown cost gets validation; explicit zero remains free stock.
- Stock movements, weighted average, report submit/reject/resubmit and payroll regressions pass.
- Inventory quantity/lot and valuation checks reconcile; external finance differences are documented and signed off, not guessed or auto-deleted.
- All active sync resources healthy through a normal operating cycle.
- Verified off-server backup and successful isolated restoration.
- Help center, security/accessibility and owner handover reviewed.

Status: acceptance gates are not yet all verified. Record test results, restore date, deployment commit and approved exceptions before declaring maintenance readiness.

## Release evidence checklist

Run after deploying the intended commit:

```bash
php artisan maintenance:readiness --strict --verify-backup
composer audit --locked --no-dev
npm audit --omit=dev
bash scripts/maintenance-regression.sh
```

Record the commit, date, exit status and private regression log location. Automated readiness is not equivalent to business sign-off. SQLite tests do not establish MySQL-specific behavior or browser performance.

### Manual acceptance checks
Use an isolated demonstration environment for actions that change data.

| Workflow | Acceptance check |
| --- | --- |
| Inventory | Sold-out averages hidden; saved pricing persists; receiving and quantity correction reconcile |
| Shows | Imported orders and analytics display; report submission, rejection and resubmission preserve costing |
| Payroll | Compare known expected wages and profit share; existing historical pay runs unchanged |
| Fulfillment | Assign, start, verify, flag issue, complete and review |
| Messaging | Open composer on heavy pages; search contacts; send, reopen and load older messages |
| Accessibility | Keyboard navigation, visible focus, modal focus return, labels, contrast and responsive reflow |
| Security | Role restrictions, unauthenticated access, cookie configuration and dependency findings |
| Recovery | Latest verified dump restored on an isolated host or database with restricted credentials |

### Release decision
Do not mark critical tests, isolated recovery or financial reconciliation as passed without evidence. Document unresolved exceptions and owner approval. Keep sensitive logs and database dumps outside public storage. Do not use artisan down as part of routine maintenance.

## Maintenance review findings

- Local dependency audits of the `ed5f6b8` lockfiles reported 130 Composer advisories across 23 packages and 14 affected npm packages in the production dependency graph. Review applicability and upgrade on a separate branch with regression coverage for sign-in, Livewire forms, spreadsheets and scanning. Keep the full audit output private where required. A scan is evidence of dependency status, not a production penetration test.
- Before signing off, run `php artisan maintenance:readiness --strict --verify-mirror --database` from the production checkout when the mirror is configured. Review debug and session-cookie settings, live sync health, failed jobs and the read-only database diagnostics. Keep query plans and restores confined to environments authorized for the data.
- Production deployment, native email-client renders, off-server storage, isolated restore and live workload measurements need their own evidence. Duplicate-show and financial reconciliation remain deferred.

### Workflow audit and mobile stock reset

- In All Inventory cards, the stock table, or the inventory spreadsheet, select products, open **Reset selected stock**, enter a reason, and confirm **Reset selected stock to 0**. The confirmation preserves the selection from when it opened. Reset all stock still has its typed confirmation.
- In the isolated Chromium fixture, Dashboard, All Inventory, Scanner, Shows, Payroll, and Fulfillment opened at 1440 px and 390 px. All Inventory had 308 px of horizontal overflow on desktop before correcting the warehouse selector's screen-reader note. The repeat check measured zero overflow. Help & Guides opened on mobile, but a desktop navigation timed out.
- The isolated reset submitted successfully and a simulated keyboard viewport verified the shared modal geometry. Validate the same interaction on an actual iPhone before marking mobile acceptance complete.
- The public production health and sign-in URLs returned HTTP 200. This only verifies reachability. Full action coverage, signed-in production smoke checks, and remaining CI failures are tracked on the maintenance pull request.
