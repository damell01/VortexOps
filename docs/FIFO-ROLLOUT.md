# FIFO rollout (prospective, opt-in)

FIFO consumes oldest verified receipt stock **at the actual stock location**; the product's displayed average remains the weighted cost of all remaining receipt quantities. Transfers retain the same lot IDs and original receipt dates. Show movements capture allocated lot IDs, location, quantities and unit costs. Report reversals restore those allocations, not today's average. Finalized payroll is not changed.

## Before activation

1. Deploy schema and code with `INVENTORY_FIFO_ENABLED=false`.
2. Back up the database and verify restore procedures. Pause inventory mutations during the initialization and cutover; do not run this alongside receiving, sales or reconciliation jobs.
3. Run `php artisan inventory:initialize-fifo-locations` (read only). For products in several locations, prepare an operator-verified JSON array of objects containing `lot_id`, `location_id`, and `quantity`. Do not infer historical FIFO positions from proportional balances.
4. Preview with `--manifest=/secure/path/verified.json`. Correct discrepancies separately using approved records. Initialization requires total stock and every lot/location balance to match; it never changes stock or cost.
5. Only after authorization, run the same command with `--apply`. It refuses to overwrite existing initialized balances.
6. Run `php artisan inventory:preview-fifo --all`. Resolve every blocker and verify both database test suites and end-to-end posting, transfers and reversal.
7. Keep FIFO disabled until all outstanding workflows (including legacy report corrections and receipt cost correction reversals) are safely resolved. Activation is a separate authorized production change.

Known limitations: legacy reports have no exact lot allocation. They must be reconciled before reversal. Direct average overrides, legacy proportional backfill/reconciliation are intentionally blocked in FIFO mode. New pallet archive/restore operations use receipt-specific allocations; legacy archives require reconciliation. Missing or ambiguous pallet costs must be verified. No historic show product cost, payroll or stock valuation reconstruction is authorized by the initializer.

Do not turn FIFO off and continue stock movements after FIFO activation without a documented reconciliation and rollback plan: the location ledger would no longer be maintained.
