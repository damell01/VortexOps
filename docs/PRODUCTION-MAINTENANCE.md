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

Use the same release candidate on staging first, with one approved Admin and one approved Streamer test account in separate browser profiles. Repeat the read-only checks after any approved rollout. Use an existing show and inventory record the account is allowed to see; don't create fixtures in production.

- [ ] **Admin:** Open Help & Guides at `/admin/help-guides`. Open the Receiving article; check that its screen reference loads and search can find the stock quantity or average cost article. Open Inventory Items, switch views, and check that an existing item page renders without editing it. Open Shows and confirm an existing show and its current stage are visible.
- [ ] **Streamer:** Open My Dashboard and My Reports as the Streamer, not by switching from an active Admin tab. Confirm the assigned show and current report status are visible. Open Help & Guides and confirm streamer-facing guidance loads without admin-only content. Check that the Streamer navigation does not expose payroll or inventory administration.
- [ ] **Streamer Supervisor (staging only):** Use a separate authorized test account with Streamer and Streamer Supervisor, not Admin. Open another streamer's seeded show and report: verify show figures are available, report fields cannot be edited, and other streamers' pay and item costs are hidden. A submitted report may offer **Send back**, but not approval; do not invoke either action. Check that warehouse stock is visible without exposing another streamer's private shelf. Confirm business Profit & Loss is not in the menu and opening the ordinary `/admin/profit-loss` page directly denies access without showing figures. Do not create, edit, submit, export, change stock or costs, delete a product, or change roles. Production policy permits product management; this read-only check does not certify those write actions.
- [ ] **Keyboard and mobile:** Open and close Help & Guides search and contents using the keyboard; check visible focus, readable headings and screenshots, and that opening or hiding contents on a narrow viewport does not cause page-wide horizontal scrolling.

Open and navigate only. Don't save or submit a report (some report routes can start a draft), scan or adjust stock, import prices, assign fulfillment, send messages, or modify pay runs during this smoke check. Run the write-based acceptance scenarios above only in an isolated demonstration environment. Record role, release commit, environment, date, expected/actual result and a private screenshot or log reference. Do not include credentials or customer data.

### Verification candidate history

On December 6, the [verification-only candidate](https://github.com/damell01/VortexOps/pull/552) at `d6456f1` had five matching failures in [SQLite](https://github.com/damell01/VortexOps/actions/runs/47650594047/job/146085494364) and [integration](https://github.com/damell01/VortexOps/actions/runs/47650594048/job/146085494147): payroll reconciliation diagnostics, Admin profile editing, role escalation coverage, historical inventory-cost reversal, and the show-report cost snapshot. MySQL verification is blocked by the test isolation guard. Do not bypass it. The [16 passing Help Center browser checks](https://github.com/damell01/VortexOps/actions/runs/47674246167/job/146160213822) were on a separate draft, not live role sign-off. Refresh this evidence against the exact release before making a maintenance-readiness decision.

On December 7, [Production branch validation](https://github.com/damell01/VortexOps/actions/runs/47898231523) at `63c7e89` ran the Supervisor checks without assertion failures. SQLite had one remaining failure in the broad Admin page grants test for the explicitly owner-only message audit; MySQL still refused test isolation and deployment was skipped. The test-only [draft #558](https://github.com/damell01/VortexOps/pull/558) was awaiting usable CI. That run did not deploy.

On December 8, [the bare-metal deployment](https://github.com/damell01/VortexOps/actions/runs/47972466481/job/147165649588) completed at `d4066cc`. [SQLite](https://github.com/damell01/VortexOps/actions/runs/47972466481/job/147161692884) completed with 14,466 assertions and no assertion failures, including warehouse-only stock scope and product management. MySQL remains informational and did not establish compatibility. Signed-in staging role acceptance and direct profitability-page denial are still to be checked.

### Release decision
Do not mark critical tests, isolated recovery or financial reconciliation as passed without evidence. Document unresolved exceptions and owner approval. Keep sensitive logs and database dumps outside public storage. Do not use artisan down as part of routine maintenance.
