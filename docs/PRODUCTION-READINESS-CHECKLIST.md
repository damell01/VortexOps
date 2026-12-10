# Production readiness checklist

Baseline reviewed December 10, 2026 at Production commit `c6b0276`. The [deployment workflow](https://github.com/damell01/VortexOps/actions/runs/48453152737) reported success for that commit. Ledger/API reconciliation, reliability, and Stream Review also reported success. Record the PR, test evidence, deployment run, and production acceptance for each release.

| Phase | Verified baseline and work still open |
| --- | --- |
| 0. Consolidation | Supervisor #563 and individual ledger policy #569 merged. Review overlapping #565, #567 and #570 against Production. Compare #557 with #544, #545, #549–#554, #556 and later browser/MySQL fixes before consolidation. |
| 1. Payroll integrity | Read-only streamer reconciliation command available on the readiness branch. Butler’s November 24–30 evidence requires a verified profile ID and production records. Check finalized snapshots, idempotency, and report bases before changing financial formulas. |
| 2. Ledger policies and reporting | The report built on #575 is in #581. #576 is still a draft. The readiness branch preserves finalized deduction visibility when the streamer changes business. Compare #575 with #572/#573. #576 uses the current streamer setting for every date and treats missing attribution as business-absorbed. Verify recorded deductions, partial balances and historical liability before releasing either report. Verify Ty and Luna’s IDs before setting track-only in Production. |
| 3. Marketplace | #580 consolidates Marketplace ingestion and reconciliation from #571 and adds guarded assignment and listing review. Verify ownership, late corrections, conversion to show-linked orders, finalized payroll handling and duplicate imports before enabling payroll integration. |
| 4. Cross-channel payouts | #582 extends #577 with the Collects report and filtered CSV. Compare with overlapping #574. Reconcile saved payout amounts, tips, and unallocated deductions before release. |
| 5–6. Accounting | #578 covers the loan-report foundation. Verify server-side role restrictions and export permissions, then validate sales, payroll and loan balances against recorded sources. |
| 7. Totals & Profit | Workbook rules mapped below. The readiness branch excludes collected loan principal from show profit. Verify Marketplace earnings, expense coverage, transfers and monthly totals. |
| 8. Inventory | Compare #557 and #543/#546/#548/#564. Production has one-location reset and confirmation without a phrase for selected products. Focused reset and costing tests pass. Verify historical cost, scanner workflows and mobile dialogs. |
| 9. Portal and messaging | Supervisor changes merged via #563. Verify portal boundaries, owner message audit, announcement targeting and delivery. Review #537/#539/#558. |
| 10. UI and emails | Compare #542/#557/#559/#560/#562. Verify responsive forms and keyboard access. Check rendered email in Apple Mail, Gmail and Outlook. |
| 11–12. Reliability and tests | Focused SQLite payroll and ledger tests pass. The existing MySQL job refused the runner database at bootstrap. The readiness branch adds a dedicated loopback opt-in. Inventory browser logs show scanner and Quick Add timeouts. Verify the full matrix against the exact release head. |
| 13. Handover | Update the [User Guide](USER_GUIDE.md), [maintenance runbook](PRODUCTION-MAINTENANCE.md) and relevant screenshots as each feature passes acceptance. |
| 14. Release | Target Production through GitHub PRs. Confirm CI, the push-triggered Deploy workflow, then production behavior for each merged feature. |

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

## Verification follow-up

- Reviewed the current Production heads of #579–#583 and the Inventory Audit, Inventory Report, Handbook screenshots, and Accounting MySQL failures.
- Inventory Audit now selects locations through the available control, verifies the resulting value, and waits for the required receipt cost field before increasing stock.
- Mobile inventory continues to offer table and card views. Browser expectations cover the selected table across a resize and the return to cards.
- Handbook browser tests open the Search tab and check the current streamer guide heading and contents control.
- Assembled all five candidate branches in an isolated worktree. Resolved overlapping browser tests, ledger history handling, and the role-grant test list. Local integration testing is in progress.
- No Production merge or deployment was performed during this verification step.
