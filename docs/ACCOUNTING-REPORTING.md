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

## Accounting access

1. As the owner, create or edit a dedicated login in **Admin → Users**.
2. Select **Accounting** in **Role & access** and select the businesses the login may review. Save the account.
3. The user lands on **Loan report** after signing in. They can also bookmark `/accounting/loans`.

Accounting access is read-only and takes precedence over other roles assigned to the same non-owner account. The owner account keeps its existing access. The report and its CSV use the same business assignments and date filter. Accounts with no assignments see an empty landing page, and downloads are unavailable. Remove businesses in **Users** to revoke their report access. To retire the access entirely, clear the business assignments before removing the role.

Choose a business and inclusive payment dates, then use **Apply filters** or **Download CSV**. The default dates run from the first day of the current month through today in U.S. Central time. The CSV includes the selected business and reporting dates on each row. Loans without a current business assignment are outside the Accounting report's scope. Users who can manage loans can continue to do so through the existing admin resource.

## Remaining reporting scope

The Accounting workspace includes Sales, Payroll, Loans, and Profit reports. Financial administrators open **Accounting Reports** in the admin panel. Accounting users use the separate read-only workspace scoped to their approved businesses. Report and export requests enforce the same business scope.

Review Sales for recorded show earnings and assigned Marketplace activity. Use Payroll to reconcile finalized compensation and its recorded pay types, tips, and deductions. Loans displays current balances and recorded payment activity. Profit follows the workbook measures and highlights incomplete inputs. Available download formats depend on the report.

Marketplace imports preserve the seller channel and order ID. In Marketplace Reconciliation, an owner can save an order assignment and choose to remember the listing on that channel. The next order or ledger sync applies the rule to matching unreviewed orders with a single listing confirmed by completed sales entries. Ambiguous orders and orders previously cleared by a reviewer stay in the queue. Open an order for the listing and turn off automatic assignment to stop future use of that rule. Eligible orders can join draft payroll through their order-linked compensation records. A linked finalized payout remains historical evidence. Confirm ownership and any required cost inputs before accepting the totals.
## VCX 2026 workbook parity contract

Source: Copy of VCX 2026(2).xlsx, TotalsProfit Report cells B9:R21 and Streamer Template columns H:P. Use actual cell formulas, not contradictory prose in A1.

- Gross revenue is after Whatnot fees (not customer gross).
- Net revenue = gross revenue minus product cost and burden.
- Business revenue = net revenue minus profit share.
- Hourly GMV = gross revenue / streamed hours.
- Profit per hour = net revenue / streamed hours (I9 = D9/E9).
- Net profit margin = net revenue / gross revenue (J9 = D9/B9).
- Burden balance = burden collected minus included salaries and included expenses.
- Profit/loss = business revenue + burden balance minus other salaries and other expenses.
- Annual ratios use annual numerator and denominator, not averages of monthly ratios.
- Preserve historical burden rates and payout snapshots rather than recomputing using current settings.
- December has missing inputs and division errors in this copy; do not treat it as a completed month.
- Salary and fulfillment sheets feed operating expenses; do not add them a second time when manual monthly totals already include them.
- Special Events is a separate sheet; do not assume events are incremental revenue without checking existing show records.

The workbook is the reconciliation reference, not a second live accounting ledger. A matching formula alone does not establish matching historical data.
