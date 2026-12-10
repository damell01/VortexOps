# Accounting reporting

## Loan report service

`AccountingLoanReport::between()` combines the current snapshot for each selected loan with recorded payment activity. Supply inclusive payment dates in `YYYY-MM-DD` format. Optional streamer and business filters intersect, and the business filter uses the streamer's current assignment.

| Field | Source |
| --- | --- |
| Manual payments | Standalone payments recorded on the loan with source `manual`. |
| Payroll payments | Deductions recorded at pay-run finalization with source `payroll`, including manually entered pay-run overrides. |
| Other payments | Recorded amounts with any remaining source value. |
| Total payments | All recorded payment amounts in the selected date range. |
| Lifetime recorded payments | Payment amounts across all stored dates for the loan. |
| Unreconciled balance difference | Stored original principal less current balance and lifetime recorded payments. |

Payroll payment dates reflect the finalization date. For a payroll-period or cash-disbursement report, use the pay run period or payment records as appropriate. Manual payments use the entered payment date. The report includes current loans with zero activity in the period, including loans created after the period. Creation date is the record creation date. Grouping by the current business can reassign earlier payment activity when a streamer moves.

The application began writing payroll payment history with the change that created that history workflow. Older deductions can exist without per-loan payment rows. Editable principal and remaining balance can also create differences. The signed unreconciled difference is a review signal. It can be zero even if offsetting adjustments or gaps exist. Deleted loans cascade-delete payment history. Period-end balances, historical business ownership, and the original funding date require additional historical records.

## Accounting access and report gaps

- The loan service has no page, route, or export. The existing loan resource uses separate view and mutation permissions and supports balance editing, payment entry and deletion for authorized staff.
- The codebase has no dedicated Accounting role or approved business scope for it. The payroll overview requires admin access. A report-only login needs explicit permissions on pages, direct routes and downloads, with business scope enforced server-side and tests for denied access and mutations.
- Reports exports show-level sales by date and channel, so marketplace-only orders need their own coverage check. Profit & Loss also exports CSV. Accounting still needs a defined export for dated sales and reconciled payroll separated into sales-based pay, tips, profit share, and other adjustments, alongside the loan snapshot and recorded payment activity. Confirm period and business attribution for each source before presenting a combined total.
