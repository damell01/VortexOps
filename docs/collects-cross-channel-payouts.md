# Collects cross-channel payouts

Open **Payroll → Collects cross-channel payouts** as the configured VortexOps owner. The Payroll module must be enabled. The page and its CSV export require the same access.

1. Enter the first and last dates of the pay periods you want to reconcile. Both boundaries of a run must fall within the selected dates. Include the entire monthly tips run to see its payout.
2. Choose a pay run status. The default includes finalized, submitted, and paid runs. Select **Draft** to review provisional figures.
3. Review **Vortex Breaks + Vortex Cards** together or choose **All channels and unallocated pay** to reconcile the full Collects payout.

Channel amounts include tips already recorded on payout lines. Monthly tips appear with their tips run. The report shows channel amounts before loan and ledger withholding because payroll can post a person's deductions against the first available payout line. The withholding section shows those deductions once per person and run, across all channels. To tie out to recorded net pay, switch to all channels and subtract the run-level withholding from the total before withholding. The all-channel view also displays recorded net pay by run status. Tracked ledger corrections that affect channel revenue are available on the VCX Whatnot net view.

The CSV follows the selected dates, status, and channel view. Rows with type **Run withholding** are separate from earnings and can include withholding for channels outside the two-channel selection. Amounts without a known originating channel appear as **Unallocated** in the all-channel view.

Pay-run business identifies Collects payroll. Historical runs without a business use the recipient's current Collects membership. Originating channel comes from the recorded payout channel where available, with the linked show's current channel as a fallback for older payouts. This report reads recorded payroll and does not update source records.
