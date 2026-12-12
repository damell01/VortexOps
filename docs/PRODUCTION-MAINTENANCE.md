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

Run `php artisan maintenance:readiness --strict --verify-backup` in the approved deployed checkout to read health and local backup integrity. If a mirror is configured, use `--verify-mirror` to compare its checksum too. This does not establish physical off-server storage, encryption, or restoration.

Run `composer audit --locked --no-dev` and `bash scripts/maintenance-regression.sh` from a separate checkout of the same SHA. The regression runner needs development dependencies and compiled test assets. Do not install development dependencies, run PHPUnit, or seed the live checkout to satisfy this gate.

Record the commit, date, exit status and private regression log location. Automated readiness is not business sign-off. SQLite, MySQL, and browser results establish different things.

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
- [ ] **Streamer Supervisor:** Open a different streamer's existing report on staging. Verify show-level sales, item cost, calculation breakdown, profit share and Estimated Pay are visible on a fixture that has those values. Separately open the general show edit page and confirm it does not display pay or Profit & Loss. Check warehouse stock without exposing other streamers' private shelves. Confirm Business Profitability and Payroll Overview are not in navigation and ordinary direct navigation to `/admin/profit-loss`, `/admin/reports-overview` and `/admin/payroll-overview` displays no restricted content. A rejection or redirect is acceptable; inspect the resulting page. Do not open a create-report route, approve, send back, change stock or export.
- [ ] **Keyboard and mobile:** Verify Help & Guides search and contents have visible focus, meaningful headings, working screenshots and no page-wide overflow at a phone viewport.

Record role, release SHA, environment, date, expected/actual result and a private evidence reference. Do not record credentials or customer data.

### Staging-only write acceptance

Use synthetic shows, reports, stock and payroll records on an isolated environment with no live integrations or email. Exercise the Supervisor's edit, approval and edit-request acceptance on another streamer's eligible show; check that transitions persist and stay scoped to the selected show. Do not exercise these workflow writes in production as a smoke test. The report workflow grants no company-wide profitability or payroll administration access.

Verify that a synthetic streamer set to **Track only** keeps attributed charges visible in the ledger report without reducing a draft payout; verify the default and explicit deduction policies separately. Leave finalized payroll untouched. Confirm each intended real profile configuration independently before signing off the rollout. Do not infer a profile's policy from a successful migration.

### Current evidence and open gates

| Gate | Evidence verified | What is still required |
| --- | --- | --- |
| Production revision | [The last verified VPS deployment](https://github.com/damell01/VortexOps/actions/runs/48853550985/job/150233441304) recorded `2bd90090` and completed the marketplace assignment migration. [The newer branch revision's deploy workflow](https://github.com/damell01/VortexOps/actions/runs/48874385486) stopped before deployment after the dashboard-hours test failed. | Confirm the active revision from authorized deployment evidence; the GitHub branch tip is not proof of what's running. Capture readiness and sign-off for that exact release. |
| Help & Guides | [Production-based draft](https://github.com/damell01/VortexOps/pull/545) at `f19fb863` passed [16 desktop Chromium checks](https://github.com/damell01/VortexOps/actions/runs/48716828050/job/149753297618), with [screenshots](https://github.com/damell01/VortexOps/actions/runs/48716828050/artifacts/16489165349) and [14,663 SQLite assertions](https://github.com/damell01/VortexOps/actions/runs/48716828132/job/149753298114). | No release or authenticated staging/production sign-off from CI. Use the approved Admin, Streamer, and Supervisor staging sessions above; record expected and actual access. |
| Release candidate tests | [Validation-only draft](https://github.com/damell01/VortexOps/pull/619) combined the dashboard-hours and unverified-zero-cost fixes. [SQLite and MySQL](https://github.com/damell01/VortexOps/actions/runs/48922019374) each ran 15,028 assertions with no failures; [financial report checks](https://github.com/damell01/VortexOps/actions/runs/48922019775/job/150463287058) passed 39 tests. | These are tests on synthetic records, not a deployment or approval of any live payout or inventory transfer. Review the original fixes separately: [#616](https://github.com/damell01/VortexOps/pull/616) and [#618](https://github.com/damell01/VortexOps/pull/618). |
| Payroll and accounting | Draft test data verified the [accounting navigation fix](https://github.com/damell01/VortexOps/pull/595) and [strict workbook month check](https://github.com/damell01/VortexOps/pull/594). | Compare the requested closed VCX months with the matching, approved read-only dataset. Record matched, different and skipped months separately. Do not accept a partial match as financial sign-off or publish amounts in GitHub. |
| Recovery | [MySQL drill](https://github.com/damell01/VortexOps/actions/runs/48550813540/job/149167008211) restored synthetic backup data to a second, disposable server. | Prove a recoverable copy of the actual backup exists encrypted off-server and restore that copy in an approved isolated environment. Synthetic CI and a matching local mirror are not substitutes. |
| Whatnot sync | The database lease in [draft #597](https://github.com/damell01/VortexOps/pull/597) passed both SQLite and targeted MySQL tests. | If this change is in the intended release, verify that scheduled sync, manual Shows sync, and financial backfill use the same lock connection, table, and cache prefix. Pause these entry points, let old workers finish, and avoid mixed versions during the switch. Verify contention in staging before resuming and observe a normal sync cycle. Do not force-release locks. |

### Inventory-repurchase evidence to keep privately

For a show the report flags, compare the primary streamer's recorded show cost in the matching run with the latest deduction's approval status and saved line costs, or the approved show report's saved product cost when no approved deduction supplies it. Compare Whatnot completed earnings separately from any estimates or incomplete import, and check both hosts' recorded pay lines. Record the show ID, run ID, source status, and a private evidence reference for each missing or conflicting input. Do not substitute today's inventory average, list cost, or zero for an unknown historical cost. Do not approve, reprice, rerun a sync or payroll, or publish a bank transfer total during this read-only check.

### Recovery evidence to keep privately

- Identify the exact backup timestamp, verification checksum, and independent storage location. Confirm encryption and recovery-key access without recording keys or credentials in evidence.
- Retrieve the off-server copy for the drill, verify its integrity, and restore only to a disposable database with no production credentials, mail, queues, scheduler or webhooks. Verify the target identity before importing.
- Record the restore date and duration, migration/schema and sampled read-only data checks, and any discrepancies. Compare the measured recovery point and time with the owner's agreed targets; leave the gate open if either target or result is unknown.
- Keep the evidence reference, actual dump and any operator credentials in their authorized private destinations. Do not attach dumps or private records to a pull request.

### Release decision
Do not mark critical tests, isolated recovery or financial reconciliation as passed without evidence. Document unresolved exceptions and owner approval. Keep sensitive logs and database dumps outside public storage. Do not use artisan down as part of routine maintenance.
