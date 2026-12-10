# VortexOps production maintenance runbook

## Operating policy
Maintenance mode here means normal live service with limited development, not Laravel's artisan down mode. Preserve current on-hand weighted-average costing, saved cost references for sold-out products, historical report snapshots and existing payroll formulas. No automatic historical repricing or ledger deduplication.

## Routine checks
- Daily: health:check, whatnot:sync-health, backup freshness and checksum; check failed queue jobs and disk space.
- Weekly: inventory:preview-fifo (legacy name, read-only cost coverage check), review overdue API resources and retention preview, review disk growth.
- Monthly: isolated regression suite, dependency/security review, recovery drill and access review.
- Alerts: investigate fresh sync overdue after 10 minutes, catchup/recent after 30, analytics after 60, finance after 180; finance retries every 10 minutes when due (one-hour success gate). Busy locks are not proof of failure. Never clear shared cache or force-release active locks.

## Release
Deploy from Production via scripts/pull-and-optimize.sh Production; do not clean untracked runtime data or force-reset tracked local edits. Validate PHP source and compiled Blade views; smoke-test inventory cards, table, edit/save, add stock, show report, payroll preview and fulfillment. Keep deployment rollback commit available. Never revert schema or financial data merely to revert application code.

## Regression isolation
Run in a separate checkout, without production .env or cached configuration. Use SQLite :memory:, array cache/session/mail, fake external requests, and no production credentials. Confirm effective DB connection before running RefreshDatabase tests. Do not run tests against the live deployment database.

## Backups and recovery
Local backups: storage/app/backups. Verify checksum and compression integrity; confirm off-server encrypted copy separately. Test restore into an isolated database/server with no production credentials, jobs, webhooks or scheduler. Never use db:restore against production as a test. Retain MySQL binary logs for recovery; do not delete manually. Do not prune active Docker volumes.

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

### Read-only role smoke check

Start on staging with approved Admin, Streamer and Streamer Supervisor test accounts in separate browser profiles. The Supervisor should also have Streamer, but not Admin or Owner. Use only records the account is meant to see. After an approved release, repeat navigation-only checks with an approved role session. Never seed fixtures or try write actions in production.

- [ ] **Admin:** Open Help & Guides (`/admin/help-guides`). Find the Receiving article, load its screenshot and find the stock quantity or average cost article by searching. Open an existing inventory item and a show; verify item and show pages render without editing them.
- [ ] **Streamer:** Open My Dashboard, My Reports and Help & Guides. Verify the assigned show and report status, and that payroll administration, private inventory and Admin guides are unavailable.
- [ ] **Streamer Supervisor:** Open a different streamer's existing report on staging. Verify show-level sales, item cost, calculation breakdown, profit share and Estimated Pay are visible on a fixture that has those values. Check warehouse stock without exposing other streamers' private shelves. Confirm Business Profitability and Payroll Overview are not in navigation and ordinary direct navigation to `/admin/profit-loss`, `/admin/reports-overview` and `/admin/payroll-overview` displays no restricted content. A rejection or redirect is acceptable; inspect the resulting page. Do not open a create-report route, approve, send back, change stock or export.
- [ ] **Keyboard and mobile:** Verify Help & Guides search and contents have visible focus, meaningful headings, working screenshots and no page-wide overflow at a phone viewport.

Record role, release SHA, environment, date, expected/actual result and a private evidence reference. Do not record credentials or customer data.

### Staging-only write acceptance

Use synthetic shows, reports, stock and payroll records on an isolated environment with no live integrations or email. Exercise the Supervisor's edit, approval and edit-request acceptance on another streamer's eligible show; check that transitions persist and stay scoped to the selected show. Do not exercise these workflow writes in production as a smoke test. The report workflow grants no company-wide profitability or payroll administration access.

Verify that a synthetic streamer set to **Track only** keeps attributed charges visible in the ledger report without reducing a draft payout; verify the default and explicit deduction policies separately. Leave finalized payroll untouched. Confirm each intended real profile configuration independently before signing off the rollout. Do not infer a profile's policy from a successful migration.

### Current evidence and open gates

- [Production deployment](https://github.com/damell01/VortexOps/actions/runs/48453152737/job/148837200996) completed for `c6b02762`, including the per-streamer ledger policy migration. [SQLite](https://github.com/damell01/VortexOps/actions/runs/48453152737/job/148834209816) passed with 14,663 assertions. The general MySQL PHPUnit lane did not pass; the intentional test-isolation guard must stay in place.
- [Earlier 16 Help Center browser checks](https://github.com/damell01/VortexOps/actions/runs/47674246167/job/146160213822) passed on a prior draft. That is not signed-in staging or production acceptance; repeat against the intended release. Recent browser report/inventory runs still need review.
- The deployment verified local backup integrity. Confirm an encrypted off-server copy independently, then restore into a disposable isolated database with no production credentials, application jobs, scheduler or webhooks. Record the backup timestamp, restore result and read-only schema/data sanity checks. A local checksum, mirror or successful migration does not prove recovery.

### Release decision
Do not mark critical tests, isolated recovery or financial reconciliation as passed without evidence. Document unresolved exceptions and owner approval. Keep sensitive logs and database dumps outside public storage. Do not use artisan down as part of routine maintenance.
