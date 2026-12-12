<?php

namespace App\Support;

/** The screen references owned by the interactive Help Center. */
final class HelpCenterScreenshots
{
    private const MANUAL_IMAGES = [
        'page.my-dashboard' => ['streamer-home'],
        'tour.my-shows' => ['streamer-home'],
        'guide.inventory' => ['inventory-hub', 'items-list', 'pallets-list'],
        'page.inventory' => ['items-list', 'items-filters', 'item-actions'],
        'page.item' => ['item-view', 'item-stock', 'cost-adjustments'],
        'page.locations' => ['locations', 'location-create'],
        'page.receiving' => ['pallets-list', 'pallet-create', 'pallet-add-lines', 'pallet-receive'],
        'page.transfer' => ['transfer'],
        'page.scanner' => ['scanner-lookup', 'scanner-receive', 'scanner-addstock'],
        'page.import-sheet' => ['import-sheet', 'import-sheet-2', 'import-sheet-3'],
        'page.inventory-report' => ['inventory-report'],
        'page.receiving-history' => ['receiving-history'],
        'page.receiving-sessions' => ['receiving-sessions'],
        'page.receiving-analytics' => ['receiving-analytics'],
        'page.payroll' => ['ops-payroll-command-center'],
        'page.pay-runs' => ['ops-pay-run-workspace'],
        'page.pay-run' => ['ops-pay-run-workspace'],
        'page.new-pay-run' => ['pay-run-new'],
        'page.rates' => ['pay-team-rates', 'pay-run-types'],
        'page.shows' => ['ops-shows-command-center'],
        'page.show' => ['ops-show-workspace'],
        'page.inbox' => ['report-inbox'],
        'page.report' => ['ops-admin-review'],
        'page.fulfillment' => ['ops-fulfillment-center', 'ops-packing-workstation'],
        'page.ledger' => ['rep-ledger'],
        'page.profit-loss' => ['rep-profit'],
        'page.reports' => ['rep-overview'],
        'page.whatnot-losses' => ['rep-losses'],
        'page.whatnot-performance' => ['rep-performance'],
        'page.streamer-analytics' => ['rep-streamers'],
        'page.missing-items' => ['missing-items', 'missing-create'],
        'page.show-shipments' => ['shipments'],
        'page.inventory-search' => ['inventory-search'],
        'page.inventory-health' => ['product-health'],
        'page.cost-history' => ['cost-adjustments'],
        'page.pallet-tracking' => ['pallet-status'],
        'page.stock-levels' => ['stock-levels'],
        'page.vendors' => ['vendors', 'vendor-create'],
        'page.barcodes' => ['barcode-printer'],
        'page.product-codes' => ['product-identities'],
        'page.quick-add' => ['quick-add-stock'],
        'page.reconciliation' => ['reconciliation'],
        'page.duplicates' => ['duplicate-detector'],
        'page.inventory-age' => ['inventory-age'],
        'page.inventory-analytics' => ['inventory-analytics'],
        'page.value-dashboard' => ['value-dashboard'],
        'page.product-insights' => ['product-insights'],
        'page.flags' => ['ops-feature-flags'],
    ];

    // Ordered alternatives allow staging and older deployments to use safe fallbacks.
    private const FRESH_SCREENS = [
        'page.admin-dashboard' => [['ops-dashboard']],
        'page.my-dashboard' => [['ops-streamer-dashboard', 'streamer-home']],
        'tour.my-shows' => [['ops-streamer-dashboard', 'streamer-home']],
        'page.end-of-stream' => [['ops-streamer-report-guide', 'ops-streamer-report'], ['ops-streamer-item-picker'], ['ops-streamer-unlisted-item-guide', 'ops-streamer-unlisted-item']],
        'tour.show-report' => [['ops-streamer-report-guide', 'ops-streamer-report'], ['ops-streamer-item-picker'], ['ops-streamer-unlisted-item-guide', 'ops-streamer-unlisted-item']],
        'guide.inventory' => [['inventory-hub'], ['ops-inventory-list', 'items-list'], ['ops-receiving-list', 'pallets-list']],
        'page.inventory' => [['ops-inventory-list', 'items-list'], ['ops-inventory-create', 'item-create'], ['items-filters'], ['ops-inventory-card-actions', 'item-actions'], ['ops-inventory-add-stock'], ['ops-inventory-manage-stock']],
        'page.locations' => [['ops-inventory-locations', 'locations'], ['ops-location-create', 'location-create']],
        'page.receiving' => [['ops-receiving-list', 'pallets-list'], ['ops-receiving-create', 'pallet-create'], ['pallet-add-lines'], ['pallet-receive']],
        'page.receiving-sessions' => [['ops-receiving-sessions', 'receiving-sessions'], ['ops-receiving-session-create']],
        'page.receiving-analytics' => [['ops-receiving-analytics', 'receiving-analytics']],
        'page.scanner' => [['ops-inventory-scanner', 'scanner-lookup'], ['scanner-receive'], ['scanner-addstock']],
        'page.movements' => [['ops-inventory-movements']],
        'page.stock-levels' => [['ops-inventory-stock', 'stock-levels']],
        'page.inventory-health' => [['ops-product-health', 'product-health']],
        'page.vendors' => [['ops-vendors', 'vendors'], ['ops-vendor-create', 'vendor-create']],
        'page.reports' => [['ops-reports', 'rep-overview']],
        'page.inbox' => [['report-inbox'], ['ops-admin-review']],
        'page.channels' => [['ops-whatnot-channels']],
        'page.ingestion-log' => [['ops-ingestion-logs']],
        'page.streamers' => [['ops-streamers']],
        'page.users' => [['ops-users']],
        'page.settings' => [['ops-settings']],
        'page.activity-log' => [['ops-activity-log']],
    ];

    // Explicitly published workspace captures, grouped by their intended audience.
    private const WORKSPACE_TOPICS = [
        'admin' => [
            'archived-pallets',
            'backfill',
            'businesses',
            'container-scan',
            'count',
            'deductions',
            'email-log',
            'feedback',
            'importer',
            'inventory-activity',
            'inventory-catalog',
            'inventory-overview',
            'loans',
            'my-notifications',
            'navigation',
            'no-shows',
            'notifications',
            'packet',
            'payouts',
            'profile',
            'scraper',
            'sheet-check',
            'show-audit',
            'show-formats',
            'show-pipeline',
            'shows-overview',
            'simulator',
            'statement',
            'stock-status',
            'surcharges',
            'system-health',
            'time',
            'timekeeping',
            'velocity',
        ],
        'streamer' => [
            'my-reports',
            'profile',
        ],
    ];

    // The handbook capture workflow publishes these viewer snapshots for QA.
    // Unlike the article figures above, they depict the manual itself.
    private const PUBLISHED_VIEWER_CAPTURES = [
        'ops-interactive-manual',
        'ops-manual-screenshot-viewer',
        'ops-streamer-manual',
    ];

    public static function resolve(): array
    {
        $images = self::MANUAL_IMAGES;
        foreach (self::FRESH_SCREENS as $topic => $slots) {
            $images[$topic] = [];
            foreach ($slots as $alternatives) {
                foreach ($alternatives as $candidate) {
                    if (is_file(public_path('guide/manual/'.$candidate.'.png'))) {
                        $images[$topic][] = $candidate;
                        break;
                    }
                }
            }
        }

        return $images;
    }

    public static function workspaceCapture(string $topic, bool $isAdmin): ?string
    {
        if (! str_starts_with($topic, 'page.')) {
            return null;
        }

        return 'ops-doc-'.($isAdmin ? 'admin-' : 'streamer-').substr($topic, 5);
    }

    public static function ownedFiles(): array
    {
        $images = array_merge(self::PUBLISHED_VIEWER_CAPTURES, ...array_values(self::MANUAL_IMAGES));
        foreach (self::FRESH_SCREENS as $slots) {
            foreach ($slots as $alternatives) {
                $images = array_merge($images, $alternatives);
            }
        }
        foreach (self::WORKSPACE_TOPICS as $role => $topics) {
            foreach ($topics as $topic) {
                $images[] = self::workspaceCapture('page.'.$topic, $role === 'admin');
            }
        }

        return array_map(static fn ($image) => $image.'.png', array_values(array_unique($images)));
    }
}
