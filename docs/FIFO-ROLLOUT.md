# FIFO costing

FIFO is the built-in product-wide accounting method, not a setting. Physical stock continues to be tracked by location. Transfers between locations do not consume cost lots. Sales, giveaways and stock decreases consume oldest remaining receipt lots by received_at and ID. Average cost is recalculated from remaining lots. The last average is retained for a sold-out item; zero stock has zero inventory value.

Existing remaining lots are the prospective starting pool. No historical sale reconstruction or finalized payroll recalculation is performed. New movements record lot allocations and historical cost; reversals restore recorded lots (at a corrected receipt's current cost if applicable). Older movements without recorded costs remain uncosted. This is accounting FIFO, not physical location-specific receipt picking.

Deploy using normal migrations. The lot_allocations column is required; the previously introduced location balance table is unused by this product-wide costing design. No initialization command or configuration flag is required.

Read-only review:
php artisan inventory:preview-fifo --all
php artisan inventory:sync-lots
php artisan inventory:backfill-lots

Review coverage gaps and historical valuation differences before any --apply command. Do not assume historical proportional balances represent historical FIFO. Receipt archive/restore retains its existing workflow; validate mixed receipts and archival before use. Existing show/payroll cost snapshots are not changed by this implementation.

Run tests against an isolated database, never production:
php artisan test tests/Feature/Inventory/OnHandAverageCostTest.php
php artisan test tests/Feature/Inventory
