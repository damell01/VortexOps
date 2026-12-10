# VortexOps production maintenance runbook

Track outstanding release verification and payroll reconciliation in the [Production Readiness Checklist](PRODUCTION-READINESS-CHECKLIST.md).

## Operating policy
Maintenance mode here means normal live service with limited development, not Laravel's artisan down mode. Preserve current on-hand weighted-average costing, saved cost references for sold-out products, historical report snapshots and existing payroll formulas. No automatic historical repricing or ledger deduplication.

## Routine checks
- Daily: health:check, whatnot:sync-health, backup freshness and checksum; check failed queue jobs and disk space.
- Weekly: inventory:preview-fifo (legacy name, read-only cost coverage check), review overdue API resources and retention preview, review disk growth.
- Monthly: isolated regression suite, dependency/security review, recovery drill and access review.
- Alerts: investigate fresh sync overdue after 10 minutes, catchup/recent after 30, analytics after 60, finance after 180; finance retries every 10 minutes when due (one-hour success gate). Busy locks are not proof of failure. Never clear shared cache or force-release active locks.

## Uncharged ledgers

Open **Payroll → Uncharged ledgers** with an administrator account that has ledger access. Select an inclusive UTC date range and optionally a streamer or status. **Export CSV** downloads the same filtered rows.

The report covers approved shipping charges, refunds and corrections for streamers covered by the default deduction policy, individual ledger policy, or recorded finalized history. It compares the original signed Whatnot amount with actual finalized payroll deductions. A $40 shipping charge split so payroll withheld $25 appears as a $15 undeducted difference. Draft amounts are proposals, and carried amounts have yet to be applied. Track-only and waived totals are for reference. Use the streamer’s ledger charge policy to set a new hire up as track-only. The report is read-only and a partial difference does not create another deduction.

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

### Release decision
Do not mark critical tests, isolated recovery or financial reconciliation as passed without evidence. Document unresolved exceptions and owner approval. Keep sensitive logs and database dumps outside public storage. Do not use artisan down as part of routine maintenance.
