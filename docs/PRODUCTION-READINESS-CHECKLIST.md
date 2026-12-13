# Production readiness checklist

Do not declare maintenance readiness from a green workflow alone. Record the exact candidate commit, databases and browser checks, confirmed deployed revision, and independent acceptance for the live gates. Keep sensitive financial and access evidence private.

## Current release evidence

Reviewed December 13, 2026. Production branch revision `e67d8ce9` is not proof of what is running. Its [Deploy workflow](https://github.com/damell01/VortexOps/actions/runs/48874385486) stopped before SSH on a dashboard-hours assertion. The [last independently verified VPS log](https://github.com/damell01/VortexOps/actions/runs/48853550985/job/150233441304) recorded `2bd90090` and the Marketplace assignment migration. Check approved deployment evidence before using either revision as the live baseline.

| Phase | What is verified | What still closes the gate |
| --- | --- | --- |
| Payroll and inventory repurchase | [SQLite and MySQL](https://github.com/damell01/VortexOps/actions/runs/49100849809) each ran 15,085 assertions with no failures on the combined validation branch (synthetic merge `c27d3ac6`). Coverage includes documented zero versus missing cost, provisional earnings, and the dashboard's approved-cost profit/hour. | Reconcile actual post-fee earnings, approved historical costs, and saved compensation before using results for payroll or inventory transfers. Cross-channel payouts, tips, ledger corrections and accounting reports need authorized comparisons to their own recorded sources; branch status or test totals do not substantiate live amounts. |
| Ledger, Marketplace and accounting | The verified VPS log recorded the Marketplace assignment migration. Neither that migration nor the combined portal/payroll run proves workbook parity or live attribution. | Reconcile Marketplace ownership and late corrections, Collects totals across Breaks and Cards, tips and ledger corrections, uncharged balances, expense categories, and report export/access against approved records. Preserve finalized snapshots. |
| Inventory | The readiness command audits current weighted-average coverage; this checklist does not authorize inventory changes. | Prove location-only reset isolation in a test warehouse and reconcile remaining lots at different costs; verify shop-floor scanner and mobile inventory flows. Keep FIFO off unless separately approved and verified. |
| Streamer portal and role access | The same validation branch covers earlier shows, early reporting access for upcoming shows, and Whatnot net on report cards. [Supervisor route fixtures](https://github.com/damell01/VortexOps/pull/621) opened a permitted show report and rejected four company finance routes. | Repeat navigation-only sign-off with approved staging role sessions; check accounting access and exports separately. Synthetic roles are not live per-account evidence. |
| Performance and reliability | The [Whatnot lock draft](https://github.com/damell01/VortexOps/pull/597) exercised database coordination across cache failover; the [backup drill](https://github.com/damell01/VortexOps/actions/runs/48944093976/job/150535709804) rejected a corrupted mirror and restored a verified synthetic dump on disposable MySQL. | Confirm deployment-compatible scheduler/worker coordination before adopting the lock. Verify an actual encrypted off-server copy, then restore that copy to an approved isolated target. Integrity checks cannot substitute for recovery. |
| Help and handover | [Help Center browser checks](https://github.com/damell01/VortexOps/actions/runs/48965817202/job/150605272401) passed on the screenshot-audit draft. The [maintenance runbook](PRODUCTION-MAINTENANCE.md) provides read-only role and recovery checklists. | Confirm the approved deployment and authenticated help navigation for each intended role. Retain the exact commit and sign-off. Check phone forms, permission boundaries, and mail rendering on their intended clients before closing those acceptance items. |
| Release | The [combined test draft](https://github.com/damell01/VortexOps/pull/619) is test evidence only. | Review the individual candidates [#616](https://github.com/damell01/VortexOps/pull/616), [#618](https://github.com/damell01/VortexOps/pull/618), [#620](https://github.com/damell01/VortexOps/pull/620), and [#626](https://github.com/damell01/VortexOps/pull/626). The overnight scheduler coverage in [#627](https://github.com/damell01/VortexOps/pull/627) is test-only. Re-run verification on the single approved release candidate; confirm deploy completion and then record authorized live smoke results. Do not merge the combined validation draft. |

The [deployment workflow](https://github.com/damell01/VortexOps/blob/e67d8ce949e977c6d3dbc2106f42d916464e401d/.github/workflows/deploy.yml) runs on pushes to both `Dev` and `Production`. Do not merge the small fixes to Production one by one just to assemble the tested set: this can validate or deploy intermediate revisions. Review the individual changes, collect only approved changes on a release branch, then validate that exact tree before a single approved push. The validated aggregate contained ten paths, all matching the individual drafts listed above byte for byte; it remains evidence, not the release branch.

### Interpreting the readiness command

Run the read-only readiness command only from an approved deployed checkout, per the [maintenance runbook](PRODUCTION-MAINTENANCE.md). Use the actual exit status with `--strict`; without it, an automated REVIEW does not necessarily produce a failing exit. Use `--verify-backup` to include the latest local backup or `--verify-mirror` to include the configured mirror. Check that requested checks actually appeared. Whatnot sync is conditional on the health table, and a report without any configured channels is not evidence of a recent channel sync. The inventory command reports current weighted-average cost coverage despite its legacy name; it does not enable FIFO. Importantly, the command does not sign off payroll or test a restore.

## Butler payroll evidence

Have an authorized operator verify Butler’s streamer profile ID and aliases. Run this command from a checkout containing the reconciliation command, using approved read-only access to a production snapshot or a read-only database connection.

```sh
php artisan payroll:reconcile-streamer VERIFIED_STREAMER_ID 2026-11-24 2026-11-30
```

Use the assigned shows and their recorded Whatnot net to check the expected post-fee amount. Confirm shared-show ownership and analytics coverage first. Review candidate shows whose titles match the profile name or a recorded alias. Check ledger status and dates before deciding whether a refund or correction is already included in Whatnot net. Compare saved payout lines and compensation snapshots separately. Overlapping runs may include activity outside the requested period. Marketplace orders without verified ownership need independent reconciliation. Keep command output restricted to authorized payroll reviewers.

## Client acceptance

- Confirm Butler’s identity, which shows and Marketplace sales belong to the period, and whether the expected amount means Whatnot earnings or take-home pay.
- Verify Ty and Luna’s profiles before configuring track-only policies.
- Compare Accounting and owner access using direct URLs and exports. Verify that approved reports open and write actions are denied for Accounting.
- Review a draft and a finalized pay run with a partial charge, a waived charge and a loan repayment against saved payroll records.
- In a test warehouse, verify that a location reset leaves stock elsewhere intact. Receive two lots at different costs and confirm the remaining stock drives average cost after depletion.
- Verify announcement banners and notification delivery with eligible test accounts. Open forms and dialogs with the keyboard visible on a phone.

## Totals / Profit workbook mapping

Reviewed the supplied workbook's `TotalsProfit Report` worksheet, including the note in A1 and the November and December totals.

| Workbook measure | Interpretation and app source |
| --- | --- |
| Gross Rev | The worksheet labels this **after Whatnot fees**. Use recorded post-fee Whatnot earnings and display pre-fee sales as a separately named measure. |
| Product Cost | Historical approved cost on the report or recorded deduction lines. Missing cost makes the result provisional. |
| Net Rev | Pre-profit-share amount after product cost and burden, as recorded in workbook column D. Use recorded cost and burden sources. |
| Hours Streamed | Clocked streaming hours. Do not use scheduled duration as a substitute. |
| Business Revenue | Operating result after profit-share compensation. Reconcile the workbook with saved compensation and historic product costs. |
| Burden Rate | The amount collected from streamers. Keep it separate from unpaid deductions and use a payout snapshot where available. |
| Sales per hour | Post-fee earnings divided by clocked streaming hours, following the workbook's labels. A zero-hour period has no ratio. |
| Profit per hour and margin | The note and current monthly totals use business revenue as the numerator. Some detail rows and the annual summary use pre-share net revenue. Show the pre-share metric separately if needed and verify which basis the client wants in the headline. |
| Burden balance and consolidated profit | Burden collected less covered salaries and expenses. Add the balance to business revenue and subtract other recorded salaries and expenses. Identify duplicate expenses, exclude intercompany transfers and exclude loan principal. |

The December summary references row 48, while the December detail totals are on row 322. The December profit section also leaves some expense subtotals blank. Use the dated detail and verified application sources to reconcile before publishing annual totals. Keep expense coverage visible when confirmed records are missing.

The workbook's only explicit Butler reference is a July fulfillment entry. It does not substantiate the November 24–30 post-fee estimate.

## Earlier verification notes

- Reviewed the current Production heads of #579–#583 and the Inventory Audit, Inventory Report, Handbook screenshots, and Accounting MySQL failures.
- Inventory Audit now selects locations through the available control, verifies the resulting value, and waits for the required receipt cost field before increasing stock.
- Mobile inventory continues to offer table and card views. Browser expectations cover the selected table across a resize and the return to cards.
- Handbook browser tests open the Search tab and check the current streamer guide heading and contents control.
- Earlier work assembled five candidate branches in an isolated worktree and resolved overlapping browser tests, ledger handling, and role grants. This historical preparation is not release proof; use the exact candidate checks above.
- No Production merge or deployment was performed during this verification step.
