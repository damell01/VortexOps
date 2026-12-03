# On-hand weighted-average costing (FIFO rollout superseded)

The production costing method is product-wide on-hand weighted average. Location stock counts are separate; transfers do not change cost. Stock consumption proportionally reduces remaining receipt balances in hundredths of a unit, preserving the average subject to quantity rounding. New costed receipts blend with only the remaining inventory.

Original receipt costs, historical movement allocations and filed report costs are retained. New report costs snapshot the average before deduction. The legacy database field `fifo_cost_total` is retained as a posted cost snapshot for backwards compatibility; it does not select the costing method. Report reversals restore recorded allocations, whether those were made under the previous FIFO or current weighted-average method. No historical repricing or migration of existing lot balances is required.

Read-only coverage and valuation check (legacy command name):

```sh
php artisan inventory:preview-fifo --all
php artisan inventory:sync-lots
```

Review any coverage gaps before applying corrections. Run inventory and show-report regression tests on an isolated test database, never against production data.
