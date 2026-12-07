<x-filament-panels::page>
    <div class="vx-docs space-y-3" x-data="{ query: '', matches(value) { return this.query.toLowerCase().trim().split(/\s+/).every(word => value.toLowerCase().includes(word)) }, fragments(value) { const words = this.query.trim().toLowerCase().split(/\s+/).filter(Boolean); const lower = value.toLowerCase(); if (!words.length) return [{ text: value, hit: false }]; const result = []; let cursor = 0; while (cursor < value.length) { let start = -1; let length = 0; for (const word of words) { const at = lower.indexOf(word, cursor); if (at !== -1 && (start === -1 || at < start || (at === start && word.length > length))) { start = at; length = word.length; } } if (start === -1) { result.push({ text: value.slice(cursor), hit: false }); break; } if (start > cursor) result.push({ text: value.slice(cursor, start), hit: false }); result.push({ text: value.slice(start, start + length), hit: true }); cursor = start + length; } return result; } }">
        @php
            $isAdmin = auth()->user()?->isAdmin() || auth()->user()?->isOwner();
            $setupGuides = collect($isAdmin ? ['guide.payroll', 'guide.estill', 'guide.inventory', 'guide.streamer', 'guide.shows'] : ['guide.shows'])
                ->mapWithKeys(fn ($key) => [$key => \App\Support\HelpTopics::get($key)])->filter();
        @endphp
        @php
            $articles = $setupGuides->all();
            $workspaceLinks = [];
            if ($isAdmin) {
                $articles += \App\Support\HelpContent::pages() + \App\Support\HelpTopics::fields();
                unset($articles['page.roles']);
                if (!\App\Filament\Resources\FeatureFlagResource::canAccess()) {
                    unset($articles['page.flags']);
                }
            }
            if (!$isAdmin && (auth()->user()?->isStreamer() || auth()->user()?->streamer)) {
                $articles += array_intersect_key(\App\Support\HelpContent::pages(), array_flip(['page.my-dashboard','page.my-reports','page.end-of-stream','page.profile']));
            }
            foreach (\App\Support\HelpContent::pageMap() as $class => $topic) {
                $topic = is_array($topic) ? ($topic[$isAdmin ? 'admin' : 'streamer'] ?? null) : $topic;
                if (!$topic || isset($workspaceLinks[$topic]) || !isset($articles[$topic])) continue;
                try {
                    if (!is_subclass_of($class, \Filament\Pages\Page::class) && !is_subclass_of($class, \Filament\Resources\Resource::class)) continue;
                    if (!$class::canAccess() || \App\Support\NavVisibility::isHiddenForUser($class, auth()->user())) continue;
                    $workspaceLinks[$topic] = is_subclass_of($class, \Filament\Resources\Resource::class) ? $class::getUrl('index') : $class::getUrl(panel: 'admin');
                } catch (\Throwable) {
                    // Record-specific pages may require a record; do not generate broken links.
                }
            }
            if ($isAdmin) {
                $articles['troubleshoot.email'] = [
                    'title' => 'An announcement or summary email did not arrive',
                    'intro' => 'Email delivery and on-screen notifications have separate settings.',
                    'steps' => [
                        'Check the announcement’s audience, schedule, and Email option before publishing. The weekly summary goes to the owner.',
                        'In Admin → Notifications → Manage Email, check Send notification emails and the configured mailer. If the server email switch is off or the mailer only records messages, ask the owner to check the server configuration.',
                        'Ask the recipient to check By email under My Notifications, then check Email Log for a matching attempt before sending anything again.',
                    ],
                    'related' => ['page.notifications', 'page.my-notifications'],
                ];
                $articles['troubleshoot.stock'] = ['title' => 'Stock quantity or average cost looks wrong', 'intro' => 'Investigate inventory discrepancies without changing purchase history.', 'steps' => ['Check the product and location, then compare physical stock with the recorded balance.', 'Review receiving history, movements and cost history before making an adjustment. For a selected-stock reset, select the products, enter a reason, and confirm Reset selected stock to 0.', 'Escalate an unexplained difference rather than repeating receipts or transfers.'], 'related' => ['page.item','page.receiving','page.count','page.cost-history']];
                $articles['troubleshoot.sync'] = ['title' => 'Whatnot import failed or data is missing', 'intro' => 'Identify the affected channel and missing date range before retrying.', 'steps' => ['Check the import log and last successful synchronization.', 'Compare the same channel and dates in Whatnot and VortexOps.', 'Record the exact error and ask the administrator to resolve expired sessions or repeated failures.'], 'related' => ['page.scraper','page.ingestion-log','page.channels','page.ledger']];
                $articles['troubleshoot.report'] = ['title' => 'A show report needs corrections', 'intro' => 'Review missing or incorrect report information without altering finalized payroll.', 'steps' => ['Open the correct show report in the inbox.', 'Identify missing quantities, hours or notes and request changes with a reason.', 'Escalate corrections affecting finalized pay runs rather than resetting a report to force recalculation.'], 'related' => ['page.inbox','page.report','page.pay-runs']];
            }
            foreach (\App\Support\GuidedHelp::tours() as $id => $tour) {
                if (!$isAdmin && !in_array($id, ['my-shows', 'show-report'], true)) continue;
                $key = 'tour.'.$id;
                $articles[$key] = ['title' => $tour['title'], 'intro' => $tour['description'], 'sections' => array_map(fn ($step) => ['heading' => $step['title'], 'items' => [$step['body']]], $tour['steps'])];
                $workspaceLinks[$key] = $tour['url'];
            }
            $screenNotes = [
                'ops-streamer-report-guide' => [
                    [2, 4, 35, 13, 'Confirm this is the show you are reporting. Use Change show if needed.'],
                    [2, 60, 35, 11, 'Review your recorded hours, or enter the hours you worked if needed.'],
                    [47, 86, 26, 12, 'Use Add items to search inventory, Scan to use a barcode, or Unlisted item for a product not in the catalogue.'],
                ],
                'ops-streamer-unlisted-item-guide' => [
                    [85, 7, 13, 19, 'Select Unlisted item to open the manual entry form.'],
                    [2, 75, 60, 19, 'Enter the item name as it should appear on the report.'],
                    [63, 75, 28, 19, 'Enter the quantity and choose the type.'],
                    [93, 77, 5, 18, 'Select Add and review the new line in the report.'],
                ],
                'ops-streamer-item-picker' => [
                    [1, 17, 55, 15, 'Search by product name, SKU, or barcode.'],
                    [57, 17, 9, 15, 'Use Scan to look up an item with a barcode.'],
                    [17, 60, 8, 13, 'Select Add beside the item you used, then check the quantity.'],
                    [85, 85, 14, 14, 'Select Add to report after reviewing the selected items.'],
                ],
                'ops-inventory-card-actions' => [
                    [33, 72, 34, 11, 'Choose Add stock to record incoming units for this product.'],
                    [33, 81, 34, 10, 'Choose Stock to move existing units or correct a count.'],
                ],
                'ops-inventory-add-stock' => [
                    [1, 14, 48, 16, 'Choose the location receiving the stock.'],
                    [50, 14, 49, 16, 'Enter how many units are being added.'],
                    [50, 52, 49, 17, 'Review the purchase cost field and its instructions before saving.'],
                    [1, 90, 88, 9, 'Select Add Stock to record this receipt.'],
                ],
                'ops-receiving-create' => [
                    [33, 43, 30, 10, 'Choose the vendor that supplied the delivery.'],
                    [65, 43, 30, 10, 'Use the vendor’s purchase order or reference number.'],
                    [1, 56, 31, 10, 'Choose the receiving status that matches the delivery.'],
                    [90, 66, 6, 9, 'Select Next to enter costs, delivery dates, and attachments.'],
                ],
                'ops-receiving-session-create' => [
                    [2, 33, 46, 12, 'Choose the vendor for this receiving session.'],
                    [48, 33, 47, 12, 'Confirm the session status. A new delivery starts as pending.'],
                    [2, 45, 93, 11, 'Enter the invoice reference and purchase order from the paperwork.'],
                    [1, 70, 8, 10, 'Select Create to open the session and start reviewing the delivery.'],
                ],
                'ops-admin-review' => [
                    [73, 20, 24, 6, 'Approve a complete report or return it with a reason.'],
                    [8, 48, 84, 10, 'Review the reported quantities, hours, costs, and draft pay here.'],
                    [8, 71, 84, 14, 'Check the items the streamer used before approving.'],
                ],
                'ops-pay-run-workspace' => [
                    [4, 43, 91, 7, 'The timeline shows the review, finalization, ADP submission, and payment stages.'],
                    [4, 61, 91, 9, 'Check total payroll, the people included, and any blockers.'],
                ],
                'pallet-create' => [
                    [37, 40, 27, 7, 'Select the vendor for the delivery.'],
                    [65, 40, 28, 6, 'Enter the PO or reference number from the vendor paperwork.'],
                    [37, 57, 27, 6, 'Record the total invoice cost.'],
                    [37, 75, 27, 6, 'Choose the appropriate receiving status.'],
                ],
                'pallet-add-lines' => [
                    [6, 24, 21, 6, 'Choose the destination location for the delivery.'],
                    [25, 40, 16, 18, 'Match each manifest line to an existing product or identify a new item.'],
                    [53, 40, 15, 18, 'Enter the quantities and verify the case information.'],
                    [69, 40, 8, 18, 'Enter the invoice unit cost for each line.'],
                    [79, 66, 17, 6, 'Add the completed lines to the pallet.'],
                ],
                'item-actions' => [
                    [26, 23, 54, 9, 'Add Stock records an incoming quantity.'],
                    [26, 35, 54, 9, 'Move or correct stock changes existing inventory quantities or locations.'],
                    [26, 47, 54, 10, 'Mark Damaged identifies damaged stock.'],
                    [26, 59, 54, 8, 'Move to Returns moves stock to the returns workflow.'],
                    [26, 69, 54, 9, 'Replace Barcode associates a different code with this item.'],
                    [26, 80, 54, 8, 'Delete removes the product record; do not use it to reconcile a stock discrepancy.'],
                ],
            ];
            $manualImages = [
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
            // Prefer reviewed current captures when published, without reusing coordinates
            // from a different image. Older screenshots remain useful as a fallback.
            $freshScreens = [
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
            foreach ($freshScreens as $topic => $slots) {
                $manualImages[$topic] = [];
                foreach ($slots as $alternatives) {
                    foreach ($alternatives as $candidate) {
                        if (is_file(public_path('guide/manual/'.$candidate.'.png'))) {
                            $manualImages[$topic][] = $candidate;
                            break;
                        }
                    }
                }
            }
            $streamerScreenshotTopics = ['page.my-dashboard', 'page.my-reports', 'page.end-of-stream', 'page.profile', 'tour.my-shows', 'tour.show-report'];
            $groups = [
                'Getting started' => ['page.admin-dashboard','page.my-dashboard','page.profile','guide.streamer','guide.shows'],
                'Inventory & receiving' => ['guide.inventory','page.inventory','page.item','page.locations','page.receiving','page.transfer','page.count','page.import-sheet','page.scanner','page.vendors','page.inventory-overview','page.inventory-catalog','page.inventory-search','page.inventory-activity','page.movements','page.stock-levels','page.inventory-health','page.inventory-age','page.inventory-report','page.inventory-analytics','page.stock-status','page.velocity','page.value-dashboard','page.product-insights','page.reconciliation','page.duplicates','page.barcodes','page.product-codes','page.quick-add','page.container-scan','page.importer','page.receiving-history','page.pallet-tracking','page.receiving-sessions','page.archived-pallets','page.cost-history','page.receiving-analytics','tour.inventory'],
                'Shows & Whatnot' => ['page.shows','page.show','page.inbox','page.my-reports','page.report','page.end-of-stream','page.shows-overview','page.show-pipeline','page.show-shipments','page.show-audit','page.show-formats','page.no-shows','page.sheet-check','page.scraper','page.ingestion-log','page.channels','tour.my-shows','tour.show-report'],
                'Payroll & timekeeping' => ['guide.payroll','guide.estill','page.payroll','page.pay-runs','page.pay-run','page.new-pay-run','page.rates','page.simulator','page.time','page.timekeeping','page.payouts','page.loans','page.surcharges','page.backfill','page.deductions','tour.payroll'],
                'Fulfillment' => ['page.fulfillment','page.missing-items','tour.fulfillment'],
                'Reports & finance' => ['page.profit-loss','page.reports','page.whatnot-losses','page.whatnot-performance','page.streamer-analytics','page.statement','page.packet','page.ledger'],
                'Troubleshooting' => ['troubleshoot.stock','troubleshoot.sync','troubleshoot.report'],
                'Field & action reference' => array_keys(\App\Support\HelpTopics::fields()),
                'Administration' => ['page.businesses','page.streamers','page.users','page.notifications','page.settings','page.navigation','page.my-notifications','page.activity-log','page.email-log','page.feedback','page.system-health','page.flags','tour.users'],
            ];
            if (!$isAdmin) {
                $groups = [
                    'Getting started' => ['page.my-dashboard','page.profile','tour.my-shows'],
                    'Show reports' => ['page.my-reports','page.end-of-stream','tour.show-report','guide.shows'],
                ];
            }
            $groups['Other topics'] = array_diff(array_keys($articles), array_merge(...array_values($groups)));
            $groups = array_filter(array_map(fn ($keys) => array_values(array_intersect($keys, array_keys($articles))), $groups));
            $ordered = array_merge(...array_values($groups));
            $initial = request()->query('article');
            $articleUnavailable = $initial !== null && (!is_string($initial) || !isset($articles[$initial]));
            $selected = !$articleUnavailable && is_string($initial) ? $initial : null;
            $quickTopics = $isAdmin
                ? ['page.inventory' => 'Find or update a product', 'page.receiving' => 'Receive a shipment', 'page.inbox' => 'Review show reports', 'page.fulfillment' => 'Manage fulfillment', 'page.payroll' => 'Review payroll', 'page.activity-log' => 'Review activity']
                : ['page.my-dashboard' => 'Find my next show', 'page.end-of-stream' => 'Submit a show report', 'page.my-reports' => 'Correct a submitted report', 'page.profile' => 'Manage my profile'];
            $quickTopics = array_intersect_key($quickTopics, $articles);
        @endphp
        @if($articleUnavailable)
            <p role="status" class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">That article is not available in your manual. Choose a topic from the contents below.</p>
        @endif
        <style>
            .vx-docs { --doc-border: var(--vx-border, #e7e7ef); --doc-panel: var(--vx-surface-2, #fafafd); --doc-text: var(--vx-text, #16161d); --doc-muted: var(--vx-muted, #5a5a68); --doc-accent: var(--primary-700, #5b21b6); --doc-selected: var(--vx-brand-soft, #f3eefe); --doc-bg: var(--vx-surface, #fff); }
            .dark .vx-docs { --doc-panel: var(--vx-page, #16161d); --doc-accent: var(--primary-300, #c4b5fd); --doc-selected: color-mix(in srgb, var(--primary-600, #7c3aed) 24%, var(--doc-bg)); }
            .fi-main:has(.vx-docs) { max-width: none !important; }
            .vx-docs #vx-manual { background: var(--doc-bg); color: var(--doc-text); border: 1px solid var(--doc-border); border-radius: var(--vx-ui-radius, 12px); }
            .vx-docs .vx-doc-toolbar { background: var(--doc-panel); border-bottom: 1px solid var(--doc-border); padding: 10px 14px; }
            .vx-docs .vx-doc-toolbar button, .vx-docs .vx-doc-toolbar a { min-height: 36px; border: 1px solid var(--doc-border); background: var(--doc-bg); border-radius: 5px; padding: 6px 11px; color: var(--doc-text); }
            .vx-docs .vx-doc-brand { color: var(--doc-accent); background: var(--doc-selected); border-radius: 10px; display: grid; place-items: center; width: 40px; height: 40px; flex-shrink: 0; }
            .vx-docs .vx-doc-toolbar button:hover:not(:disabled) { background: var(--doc-selected); color: var(--doc-accent); }
            .vx-docs .vx-doc-jumps { background: var(--doc-panel); border: 1px solid var(--doc-border); border-radius: 10px; padding: 14px 18px; }
            .vx-docs .vx-doc-jumps button { color: var(--doc-accent); text-align: left; text-decoration: underline; text-underline-offset: 3px; font-size: 13px; }
            .vx-docs .vx-doc-reader section[id] { scroll-margin-top: 20px; }
            .vx-docs .vx-doc-reader figure a { display: block; cursor: zoom-in; }
            .vx-docs .vx-doc-image-dialog { position: fixed; inset: 0; margin: auto; width: min(94vw, 1400px); max-width: 94vw; max-height: 92dvh; padding: 0; border: 1px solid var(--doc-border); border-radius: 12px; background: var(--doc-bg); color: var(--doc-text); overflow: hidden; }
            .vx-docs .vx-doc-image-dialog::backdrop { background: rgb(11 16 34 / .8); }
            .vx-docs .vx-doc-image-toolbar { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:12px; padding:12px 16px; border-bottom:1px solid var(--doc-border); }
            .vx-docs .vx-doc-image-toolbar h2 { font-size:15px; font-weight:650; }
            .vx-docs .vx-doc-image-toolbar button, .vx-docs .vx-doc-image-toolbar a { min-height:40px; display:inline-flex; align-items:center; padding:8px 12px; border:1px solid var(--doc-border); border-radius:8px; color:var(--doc-accent); font-size:13px; }
            .vx-docs .vx-doc-image-scroll { overflow:auto; max-height:74dvh; padding:12px; }
            .vx-docs .vx-doc-image-stage { position:relative; width:max-content; margin:0 auto; }
            .vx-docs .vx-doc-image-stage.is-fit { max-width:100%; }
            .vx-docs .vx-doc-image-stage.is-actual { margin:0; }
            .vx-docs .vx-doc-image-fit { display:block; width:auto; height:auto; max-width:100%; max-height:65dvh; object-fit:contain; }
            .vx-docs .vx-doc-image-stage img { display:block; }
            .vx-docs .vx-doc-image-scroll > .vx-doc-legend { margin-top:16px; border:1px solid var(--doc-border); border-radius:8px; }
            .vx-docs .vx-doc-image-actual { max-width:none; width:auto; height:auto; }
            .vx-docs .vx-doc-toolbar button:disabled { opacity: .45; }
            .vx-docs .vx-doc-toolbar button:focus-visible, .vx-docs #vx-manual-contents button:focus-visible, .vx-docs summary:focus-visible, .vx-docs input:focus-visible { outline: 2px solid var(--doc-accent); outline-offset: 2px; }
            .vx-docs #vx-manual-contents { background: var(--doc-panel); border-color: var(--doc-border); padding: 12px 8px; }
            .vx-docs .vx-doc-search { padding: 2px 7px 12px; border-bottom: 1px solid var(--doc-border); margin-bottom: 12px; }
            .vx-docs .vx-doc-search input { width: 100%; color: var(--doc-text); background: var(--doc-bg); border: 1px solid var(--doc-border); border-radius: 5px; padding: 9px 10px; font-size: 14px; }
            .vx-docs #vx-manual-contents summary { color: var(--doc-text); font-size: 13px; font-weight: 650; padding: 7px 8px; }
            .vx-docs #vx-manual-contents details { margin-bottom: 2px; }
            .vx-docs #vx-manual-contents button[data-search] { font-size: 13px; line-height: 1.45; padding: 7px 8px 7px 25px; position: relative; border-radius: 4px; }
            .vx-docs #vx-manual-contents button[data-search]::before { content: ''; position: absolute; top: 10px; left: 10px; width: 9px; height: 11px; border: 1px solid var(--doc-muted); border-radius: 1px; opacity: .7; }
            .vx-docs #vx-manual-contents button[aria-current="page"] { background: var(--doc-selected); color: var(--doc-accent); box-shadow: inset 3px 0 var(--doc-accent); }
            .vx-docs .vx-doc-reader { padding: clamp(18px,3vw,44px); background: var(--doc-bg); color: var(--doc-text); }
            .vx-docs .vx-doc-reader article { max-width: 920px; margin: 0 auto; line-height: 1.75; }
            .vx-docs .vx-doc-reader article h2 { font-size: clamp(25px,2.4vw,36px); font-weight: 700; line-height: 1.2; letter-spacing: -.025em; padding-bottom: 18px; border-bottom: 1px solid var(--doc-border); }
            .vx-docs .vx-doc-reader article h3 { font-size: 18px; font-weight: 650; line-height: 1.4; margin-top: 24px; }
            .vx-docs .vx-doc-reader article li { padding-left: 4px; }
            .vx-docs .vx-doc-reader figure { max-width: 100%; border-radius: 5px; background: var(--doc-panel); }
            .vx-docs .vx-doc-annotated { position:relative; display:block; }
            .vx-docs .vx-doc-marker { position:absolute; border:2px solid #7c3aed; border-radius:4px; pointer-events:none; box-shadow:0 0 0 1px #fff; }
            .vx-docs .vx-doc-marker span { position:absolute; top:0; left:0; transform:translate(-35%,-45%); display:grid; place-items:center; width:24px; height:24px; background:#6d28d9; color:#fff; font:700 12px/1 sans-serif; border:2px solid white; border-radius:50%; }
            .vx-docs .vx-doc-legend { display:grid; gap:8px; padding:12px 16px; border-top:1px solid var(--doc-border); background:var(--doc-panel); font-size:13px; }
            .vx-docs .vx-doc-legend li { display:flex; align-items:baseline; gap:10px; }
            .vx-docs .vx-doc-legend strong { flex-shrink:0; display:inline-grid; place-items:center; width:22px; height:22px; border-radius:50%; background:#6d28d9; color:white; }
            .vx-docs .vx-doc-reader figcaption { color: var(--doc-muted); }
            .vx-docs .vx-doc-reader a { color: var(--doc-accent); }
            .vx-docs .vx-doc-reader .vx-doc-breadcrumb { color: var(--doc-muted); font-size: 12px; letter-spacing: .02em; }
            .vx-docs .vx-doc-resources { border: 1px solid var(--doc-border); border-radius: 6px; background: var(--doc-panel); padding: 10px 14px; }
            .vx-docs .vx-doc-resources > summary { cursor: pointer; font-size: 13px; font-weight: 600; }
            @@media (min-width: 768px) {
                .vx-docs #vx-manual-contents { width: 310px; }
                .vx-docs #vx-manual-contents, .vx-docs .vx-doc-reader { height: max(500px, calc(100dvh - 225px)); max-height: none !important; }
            }
            @@media (min-width: 768px) {
                #vx-manual-contents { resize: horizontal; min-width: 12rem; max-width: 65%; }
            }
            .vx-doc-home { max-width: 1050px; margin:auto; }
            .vx-doc-welcome { padding: 28px; border-radius: 14px; background:var(--doc-selected); border:1px solid var(--doc-border); }
            .vx-doc-welcome h2 { font-size:clamp(25px,3vw,36px); font-weight:750; line-height:1.2; margin:8px 0; letter-spacing:-.025em; }
            .vx-doc-kicker { color:var(--doc-accent); font-size:11px; font-weight:750; letter-spacing:.12em; }
            .vx-doc-welcome p:not(.vx-doc-kicker) { color:var(--doc-muted); font-size:14px; }
            .vx-doc-welcome input { display:block; width:100%; margin-top:18px; border:1px solid var(--doc-border); border-radius:9px; padding:13px 16px; background:var(--doc-bg); color:var(--doc-text); }
            .vx-doc-home h3 { margin:24px 0 12px; font-size:17px; font-weight:700; }
            .vx-doc-task-grid,.vx-doc-topic-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,225px),1fr)); gap:10px; }
            .vx-doc-task-grid button,.vx-doc-topic-grid button,.vx-doc-home-results button { display:flex; align-items:center; gap:12px; text-align:left; padding:14px; background:var(--doc-bg); border:1px solid var(--doc-border); border-radius:10px; color:var(--doc-text); font-size:14px; }
            .vx-doc-task-grid button { justify-content:space-between; font-weight:600; }
            .vx-doc-topic-grid button > span { flex:1; min-width:0; }
            .vx-doc-topic-grid button small { display:block; color:var(--doc-muted); margin-top:4px; font-size:12px; }
            .vx-doc-topic-grid button svg,.vx-doc-task-grid button svg { color:var(--doc-accent); }
            .vx-doc-home button:hover { border-color:var(--doc-accent); background:var(--doc-selected); }
            .vx-doc-home button:focus-visible { outline:2px solid var(--doc-accent); outline-offset:2px; }
            .vx-doc-home-results button { display:flex; flex-direction:column; align-items:flex-start; width:100%; margin-bottom:8px; gap:4px; }
            .vx-doc-home-results button span { color:var(--doc-muted); font-size:13px; }
            .vx-docs #vx-manual-contents summary { padding:10px; border-radius:7px; }
            .vx-docs #vx-manual-contents summary:hover { background:var(--doc-selected); }
            .vx-docs #vx-manual-contents button[data-search] { padding-block:9px; }
            .vx-docs .vx-doc-reader article { font-size:15px; line-height:1.65; }
            .vx-docs .vx-doc-reader article ol.list-decimal { padding-left:28px; }
            .vx-docs .vx-doc-reader article ol.list-decimal li::marker { font-weight:700; color:var(--doc-accent); }
            .vx-docs .vx-doc-reader article section[id] { padding-top:6px; }
            .vx-docs .vx-doc-toolbar button[aria-current="page"] { background:var(--doc-selected); color:var(--doc-accent); }
            @@media(min-width:768px) {
                .vx-docs #vx-manual-contents { width:280px; resize:none; }
                .vx-docs .vx-doc-reader { padding:clamp(22px,3vw,40px); }
            }
            @@media(max-width:767px) {
                .vx-doc-welcome { padding:20px; }
                .vx-docs .vx-doc-reader { max-height:none!important; }
                .vx-docs #vx-manual-contents { max-height:300px!important; }
            }
            /* Dedicated help workspace: occupy the browser content area, not the dashboard card. */
            .vx-docs #vx-manual { display:flex; flex-direction:column; min-height:0; }
            .vx-docs #vx-manual.vx-doc-expanded { position:fixed; inset:0; z-index:900; border:0; border-radius:0; margin:0; width:100%; height:100dvh; background:var(--doc-bg); }
            body:has(#vx-manual.vx-doc-expanded) { overflow:hidden!important; }
            .vx-docs .vx-doc-toolbar { flex:0 0 auto; padding:8px 12px; gap:8px; background:#28163f; color:#fff; }
            .vx-docs .vx-doc-toolbar p { color:#fff!important; }
            .vx-docs .vx-doc-toolbar p.text-xs { color:#ddd3ef!important; }
            .vx-docs .vx-doc-brand { background:#ffffff18; color:#fff; width:34px;height:34px; }
            .vx-docs .vx-doc-toolbar button { background:#ffffff12; border-color:#ffffff30; color:white; min-height:34px; font-size:13px; padding:5px 10px; }
            .vx-docs .vx-doc-toolbar button:hover:not(:disabled), .vx-docs .vx-doc-toolbar button[aria-current="page"] { background:#ffffff25; color:white; }
            .vx-docs .vx-doc-tool { display:inline-flex; align-items:center; gap:6px; }
            .vx-docs .vx-doc-workspace { flex:1; min-height:0; position:relative; overflow:hidden; }
            .vx-docs #vx-manual-contents { padding:0 8px 10px; }
            .vx-docs .vx-doc-nav-tabs { position:sticky; top:0; z-index:2; display:flex; gap:4px; background:var(--doc-panel); padding:9px 0; border-bottom:1px solid var(--doc-border); }
            .vx-docs .vx-doc-nav-tabs button { flex:1; padding:8px 6px; border-radius:6px; font-weight:650; font-size:13px; }
            .vx-docs .vx-doc-nav-tabs button[aria-pressed="true"] { background:var(--doc-selected); color:var(--doc-accent); }
            .vx-docs .vx-doc-search { padding:8px 0; margin-bottom:5px; }
            .vx-docs #vx-manual-contents summary { padding:6px 7px; font-size:14px; }
            .vx-docs #vx-manual-contents button[data-search] { padding-block:5px; font-size:14px; line-height:1.4; }
            .vx-docs #vx-manual-contents button[data-search]::before { top:8px; }
            .vx-docs .vx-doc-reopen { align-self:stretch; flex:0 0 26px; background:var(--doc-panel); color:var(--doc-accent); border-right:1px solid var(--doc-border); display:grid; place-items:center; }
            .vx-docs .vx-doc-reader { padding:0 22px 24px; min-height:0!important; }
            .vx-docs .vx-doc-reader .vx-doc-article { max-width:none; margin:0; font-size:15px; }
            .vx-docs .vx-doc-article > * + * { margin-top:14px!important; }
            .vx-docs .vx-doc-article-heading { position:sticky; top:0; z-index:3; background:var(--doc-bg); padding:12px 0 8px; border-bottom:1px solid var(--doc-border); }
            .vx-docs .vx-doc-reader article h2 { font-size:clamp(22px,2vw,29px); border:0; padding:4px 0 0; }
            .vx-docs .vx-doc-reader article h3 { margin-top:12px; font-size:17px; }
            .vx-docs .vx-doc-reader section[id] { scroll-margin-top:95px; }
            .vx-docs .vx-doc-jumps { padding:8px 12px; border-radius:6px; }
            .vx-docs .vx-doc-reader figure { width:100%; max-width:none; }
            .vx-docs .vx-doc-reader figure img { width:100%; height:auto; }
            .vx-docs .vx-doc-home { padding-top:20px; }
            @@media(min-width:768px) {
                .vx-docs #vx-manual-contents { width:clamp(235px,23vw,310px); max-width:45%; resize:horizontal; }
                .vx-docs #vx-manual.vx-doc-expanded :is(#vx-manual-contents,.vx-doc-reader) { height:100%!important; max-height:none!important; }
                .vx-docs #vx-manual:not(.vx-doc-expanded) .vx-doc-workspace { min-height:500px; }
            }
            @@media(max-width:767px) {
                .vx-docs .vx-doc-toolbar { padding:6px 8px; }
                .vx-docs .vx-doc-toolbar button { min-height:36px; }
                .vx-docs .vx-doc-expanded .vx-doc-workspace { display:flex; flex-direction:column; }
                .vx-docs .vx-doc-expanded #vx-manual-contents { flex:0 0 auto; max-height:34dvh!important; }
                .vx-docs .vx-doc-expanded .vx-doc-reader { flex:1; overflow-y:auto; }
                .vx-docs .vx-doc-reader { padding-inline:14px; }
                .vx-docs .vx-doc-reopen { flex:0 0 28px; }
            }
            @@media print {
                body * { visibility: hidden !important; }
                #vx-manual article[data-print-active="yes"], #vx-manual article[data-print-active="yes"] * { visibility: visible !important; }
                #vx-manual article[data-print-active="yes"] { position: absolute; inset: 0 auto auto 0; width: 100%; max-width: none; color: #111; background: white; }
                #vx-manual [x-ref="reader"], #vx-manual { position:static!important; overflow: visible !important; height:auto!important; max-height: none !important; }
                #vx-manual figure { break-inside: avoid; }
            }
        </style>
        <section wire:ignore id="vx-manual" aria-label="VortexOps manual" @popstate.window="const key = new URL(window.location.href).searchParams.get('article'); active = order.includes(key) ? key : null; $refs.reader.scrollTop = 0" x-data="{ active: @js($selected), order: @js($ordered), sidebar: true, expanded: true, navTab: 'contents', screenshot: null, zoomed: false, openScreenshot(url, caption, notes = []) { this.screenshot = {url, caption, notes}; this.zoomed = false; this.$nextTick(() => this.$refs.screenshotDialog.showModal()); }, closeScreenshot() { this.$refs.screenshotDialog.close(); }, jump(id) { const section = document.getElementById(id); if (!section || !$refs.reader.contains(section)) return; section.scrollIntoView({block: 'start'}); section.focus({preventScroll: true}); }, printArticle() { window.print(); }, choose(key) { if ((key !== null && !this.order.includes(key)) || this.active === key) return; this.active = key; const url = new URL(window.location.href); if (key === null) url.searchParams.delete('article'); else url.searchParams.set('article', key); history.pushState(history.state, '', url); this.$nextTick(() => { this.$refs.reader.scrollTop = 0; this.$refs.reader.focus(); }); } }"  :class="{ 'vx-doc-expanded': expanded }" @keydown.escape.window="if (expanded && !screenshot) expanded = false" class="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
            <div class="vx-doc-toolbar flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-3"><span class="vx-doc-brand"><x-heroicon-o-book-open class="h-6 w-6"/></span><div><p class="text-sm font-bold">VortexOps Help Center</p><p class="text-xs text-gray-500 dark:text-gray-400">{{ $isAdmin ? 'Administrator guides & workflows' : 'Streamer guides & workflows' }}</p></div><button type="button" @click="sidebar = !sidebar" :aria-expanded="sidebar.toString()" aria-controls="vx-manual-contents" class="vx-doc-tool" :title="sidebar ? 'Hide contents' : 'Show contents'"><x-heroicon-o-bars-3 class="h-5 w-5"/><span x-text="sidebar ? 'Hide contents' : 'Contents'"></span></button></div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="choose(null); query = ''" :aria-current="active === null ? 'page' : null">Help home</button>
                    <button type="button" :disabled="active === null" @click="printArticle()" class="rounded-lg border px-3 py-2 text-sm">Print article</button>
                    <button type="button" @click="sidebar = true; navTab = 'search'; $nextTick(() => document.getElementById('vx-help-search').focus())" class="vx-doc-tool"><x-heroicon-o-magnifying-glass class="h-4 w-4"/>Search</button>
                    <button type="button" @click="choose(order[order.indexOf(active)-1])" :disabled="order.indexOf(active) <= 0" class="rounded-lg border px-3 py-2 text-sm disabled:opacity-40">Previous</button>
                    <button type="button" @click="choose(order[order.indexOf(active)+1])" :disabled="order.indexOf(active) >= order.length-1" class="rounded-lg border px-3 py-2 text-sm disabled:opacity-40">Next</button>
                    <button type="button" @click="expanded = !expanded" :aria-pressed="expanded.toString()" class="vx-doc-tool"><x-heroicon-o-arrows-pointing-out class="h-4 w-4"/><span x-text="expanded ? 'Exit full screen' : 'Full screen'"></span></button>
                </div>
            </div>
            <div class="vx-doc-workspace flex flex-col md:flex-row">
                <nav x-ref="contents" id="vx-manual-contents" x-show="sidebar" aria-label="Manual contents" class="max-h-72 overflow-y-auto border-b border-gray-200 p-3 dark:border-gray-700 md:max-h-none md:w-72 md:shrink-0 md:border-b-0 md:border-r" style="max-height:75vh">
                    <div class="vx-doc-nav-tabs" role="group" aria-label="Help navigation"><button type="button" @click="navTab = 'contents'; query = ''" :aria-pressed="(navTab === 'contents').toString()">Contents</button><button type="button" @click="navTab = 'search'; $nextTick(() => document.getElementById('vx-help-search').focus())" :aria-pressed="(navTab === 'search').toString()">Search</button></div>
                    <div class="vx-doc-search" x-show="navTab === 'search' || query.trim()">
                        <label for="vx-help-search" class="sr-only">Search help guides</label>
                        <input id="vx-help-search" type="search" x-model="query" placeholder="Search a task or question…" />
                    </div>
                    <p class="px-2 pb-2 text-xs font-semibold uppercase tracking-wide text-gray-500" x-text="query.trim() ? 'Search results' : 'Table of contents'"></p>
                    <p role="status" x-show="query.trim() && !Array.from($refs.contents.querySelectorAll('button[data-search]')).some(el => matches(el.dataset.search))" x-cloak class="px-2 py-3 text-sm text-gray-500">No matching articles. Try another search term.</p>
                    @foreach($groups as $group => $keys)
                        <details @if(in_array($selected, $keys, true)) open @endif x-effect="if (query.trim() || @js($keys).includes(active)) $el.open = true; else $el.open = false" x-show="Array.from($el.querySelectorAll('[data-search]')).some(el => matches(el.dataset.search))" class="mb-2">
                            <summary class="cursor-pointer rounded-md px-2 py-2 text-sm font-bold">{{ $group }}</summary>
                            @foreach($keys as $key)
                                <button type="button" x-show="matches($el.dataset.search)" data-search="{{ json_encode($articles[$key]) }}" @click="choose(@js($key))" :aria-current="active === @js($key) ? 'page' : null" :class="active === @js($key) ? 'bg-primary-50 text-primary-700 dark:bg-primary-900 dark:text-primary-200 font-semibold' : 'hover:bg-gray-100 dark:hover:bg-gray-800'" class="block w-full rounded-md px-3 py-2 text-left text-sm"><span class="sr-only">{{ $articles[$key]['title'] }}</span><span aria-hidden="true"><template x-for="(part, index) in fragments(@js($articles[$key]['title']))" :key="index"><span x-text="part.text" :class="part.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></span></button>
                            @endforeach
                        </details>
                    @endforeach
                </nav>
                <button type="button" x-show="!sidebar" @click="sidebar = true" class="vx-doc-reopen" aria-label="Show table of contents" title="Show table of contents"><x-heroicon-o-chevron-double-right class="h-4 w-4"/></button>
                <div x-ref="reader" tabindex="-1" class="vx-doc-reader min-w-0 flex-1 overflow-y-auto" style="min-height:28rem;max-height:75vh">
                    <div class="vx-doc-home" x-show="active === null" x-cloak>
                        <div class="vx-doc-welcome">
                            <p class="vx-doc-kicker">VORTEXOPS SUPPORT</p>
                            <h2>What do you need help with?</h2>
                            <p>Find a task, follow a step-by-step guide, or open the workspace directly.</p>
                            <label for="vx-home-search" class="sr-only">Search help</label>
                            <input id="vx-home-search" type="search" x-model="query" @input="sidebar = true" placeholder="Search inventory, shows, reports…" />
                        </div>
                        <div x-show="!query.trim()">
                            <h3>Common tasks</h3>
                            <div class="vx-doc-task-grid">
                                @foreach($quickTopics as $key => $label)
                                    <button type="button" @click="choose(@js($key))"><span>{{ $label }}</span><x-heroicon-o-arrow-right class="h-4 w-4 shrink-0"/></button>
                                @endforeach
                            </div>
                            <h3>Browse by topic</h3>
                            <div class="vx-doc-topic-grid">
                                @foreach($groups as $group => $keys)
                                    @if(count($keys))
                                        <button type="button" @click="choose(@js($keys[0]))"><x-heroicon-o-folder class="h-5 w-5 shrink-0"/><span><strong>{{ $group }}</strong><small>{{ count($keys) }} articles</small></span><x-heroicon-o-chevron-right class="h-4 w-4 shrink-0"/></button>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                        <div x-show="query.trim()" class="vx-doc-home-results">
                            <h3>Matching articles</h3>
                            @foreach($articles as $key => $article)
                                <button type="button" x-show="matches(@js(json_encode($article)))" @click="choose(@js($key))"><strong>{{ $article['title'] }}</strong><span>{{ $article['intro'] ?? '' }}</span></button>
                            @endforeach
                            <p x-show="!Array.from($refs.contents.querySelectorAll('button[data-search]')).some(el => matches(el.dataset.search))">No matches. Try a different search term.</p>
                        </div>
                    </div>
                    @foreach($groups as $group => $keys)
                        @foreach($keys as $key)
                            @php
                                $article = $articles[$key];
                                $anchor = 'doc-'.str_replace('.', '-', $key);
                                $allowsScreens = $isAdmin || in_array($key, $streamerScreenshotTopics, true);
                                $screens = $allowsScreens ? array_values(array_filter($manualImages[$key] ?? [], fn ($image) => is_file(public_path('guide/manual/'.$image.'.png')))) : [];
                                $workspaceShot = $allowsScreens && str_starts_with($key, 'page.') && isset($workspaceLinks[$key])
                                    ? 'ops-doc-'.($isAdmin ? 'admin-' : 'streamer-').substr($key, 5)
                                    : null;
                                if ($workspaceShot && $screens === [] && is_file(public_path('guide/manual/'.$workspaceShot.'.png'))) {
                                    $screens[] = $workspaceShot;
                                }
                                $jumps = [];
                                if (!empty($article['steps'])) $jumps[$anchor.'-steps'] = 'How to use it';
                                foreach ($article['sections'] ?? [] as $index => $part) $jumps[$anchor.'-section-'.$index] = $part['heading'];
                                if ($screens) $jumps[$anchor.'-screens'] = 'Screen reference';
                            @endphp
                            <article :data-print-active="active === @js($key) ? 'yes' : 'no'" x-show="active === @js($key)" x-cloak class="mx-auto max-w-4xl space-y-5 vx-doc-article">
                                <header class="vx-doc-article-heading"><p class="vx-doc-breadcrumb">Documentation / {{ $group }}</p>
                                <h2 class="text-2xl font-bold sm:text-3xl"><span class="sr-only">{{ $article['title'] }}</span><span aria-hidden="true"><template x-for="(part, index) in fragments(@js($article['title']))" :key="index"><span x-text="part.text" :class="part.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></span></h2></header>
                                <p class="text-base leading-relaxed"><template x-for="(part, index) in fragments(@js($article['intro'] ?? ''))" :key="index"><span x-text="part.text" :class="part.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></p>
                                @if(isset($workspaceLinks[$key]))
                                    <a href="{{ $workspaceLinks[$key] }}" @if($workspaceShot && empty($manualImages[$key])) data-handbook-capture="{{ $workspaceShot }}" @endif class="inline-block rounded-lg border border-primary-500 px-4 py-2 text-sm font-semibold text-primary-600 dark:text-primary-300">Open workspace</a>
                                @endif
                                @if(count($jumps) > 1)
                                    <nav class="vx-doc-jumps" aria-label="On this page">
                                        <p class="mb-2 text-xs font-bold uppercase tracking-wide">On this page</p>
                                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                                            @foreach($jumps as $id => $label)
                                                <button type="button" @click="jump(@js($id))">{{ $label }}</button>
                                            @endforeach
                                        </div>
                                    </nav>
                                @endif
                                @if(!empty($article['steps']))
                                    <section id="{{ $anchor }}-steps" tabindex="-1"><h3 class="mb-3 text-lg font-bold">How to use it</h3><ol class="list-decimal space-y-3 pl-6">@foreach($article['steps'] as $step)<li><template x-for="(fragment, index) in fragments(@js($step))" :key="index"><span x-text="fragment.text" :class="fragment.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></li>@endforeach</ol></section>
                                @endif
                                @foreach($article['sections'] ?? [] as $index => $part)
                                    <section id="{{ $anchor }}-section-{{ $index }}" tabindex="-1"><h3 class="mb-3 text-lg font-bold">{{ $part['heading'] }}</h3><ul class="list-disc space-y-2 pl-6">@foreach($part['items'] as $item)<li><template x-for="(fragment, index) in fragments(@js($item))" :key="index"><span x-text="fragment.text" :class="fragment.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></li>@endforeach</ul></section>
                                @endforeach
                                @if($screens)
                                    <section id="{{ $anchor }}-screens" tabindex="-1">
                                        <h3 class="mb-3 text-lg font-bold">Screen reference</h3>
                                        <p class="mb-3 text-sm text-gray-500">Existing VortexOps guide screenshots. Controls may look slightly different after updates. Select an image to enlarge it without leaving the manual.</p>
                                        @foreach($screens as $image)
                                            @if(is_file(public_path('guide/manual/'.$image.'.png')))
                                                @php
                                                    $caption = $image === $workspaceShot ? $article['title'] : ucfirst(str_replace('-', ' ', preg_replace('/^ops-/', '', $image)));
                                                @endphp
                                                <figure class="mb-5 overflow-hidden rounded-xl border border-gray-200 dark:border-gray-700">
                                                    <a href="{{ asset('guide/manual/'.$image.'.png') }}" class="vx-doc-annotated" target="_blank" rel="noopener" @click.prevent="openScreenshot(@js(asset('guide/manual/'.$image.'.png')), @js($caption), @js($screenNotes[$image] ?? []))">
                                                        <img loading="lazy" class="h-auto w-full" src="{{ asset('guide/manual/'.$image.'.png') }}" alt="{{ $caption }} — VortexOps screen reference">
                                                        @foreach($screenNotes[$image] ?? [] as $note)
                                                            <span class="vx-doc-marker" aria-hidden="true" style="left:{{ $note[0] }}%;top:{{ $note[1] }}%;width:{{ $note[2] }}%;height:{{ $note[3] }}%"><span>{{ $loop->iteration }}</span></span>
                                                        @endforeach
                                                    </a>
                                                    @if(!empty($screenNotes[$image]))
                                                        <ol class="vx-doc-legend" aria-label="Numbered screen instructions">
                                                            @foreach($screenNotes[$image] as $note)
                                                                <li><strong aria-hidden="true">{{ $loop->iteration }}</strong><span>{{ $note[4] }}</span></li>
                                                            @endforeach
                                                        </ol>
                                                    @endif
                                                    <figcaption class="border-t px-3 py-2 text-sm text-gray-500">{{ $caption }}</figcaption>
                                                </figure>
                                            @endif
                                        @endforeach
                                    </section>
                                @endif
                                @if(!empty($article['tips']))
                                    <section class="rounded-xl border border-gray-200 p-4 dark:border-gray-700"><h3 class="mb-2 font-bold">Things to know</h3><ul class="list-disc space-y-2 pl-6">@foreach($article['tips'] as $tip)<li>{{ $tip }}</li>@endforeach</ul></section>
                                @endif
                                @if(!empty($article['related']))
                                    <section><h3 class="mb-2 font-bold">Related topics</h3><div class="flex flex-wrap gap-2">@foreach($article['related'] as $related) @if(isset($articles[$related]))<button type="button" @click="choose(@js($related))" class="rounded-lg border px-3 py-2 text-sm text-primary-600 underline">{{ $articles[$related]['title'] }}</button>@endif @endforeach</div></section>
                                @endif
                            </article>
                        @endforeach
                    @endforeach
                </div>
            </div>
            <dialog x-ref="screenshotDialog" class="vx-doc-image-dialog" aria-labelledby="vx-doc-image-title"
                @keydown.escape.stop.prevent="closeScreenshot()" @cancel.prevent="closeScreenshot()"
                @close="screenshot = null; zoomed = false" @click.self="closeScreenshot()">
                <template x-if="screenshot">
                    <div class="vx-doc-image-body">
                        <header class="vx-doc-image-toolbar">
                            <h2 id="vx-doc-image-title" x-text="screenshot.caption"></h2>
                            <div class="flex flex-wrap items-center gap-2">
                                <button type="button" @click="zoomed = !zoomed" :aria-pressed="zoomed.toString()" x-text="zoomed ? 'Fit image' : 'Actual size'"></button>
                                <a :href="screenshot.url" target="_blank" rel="noopener">Open original</a>
                                <button type="button" @click="closeScreenshot()" autofocus aria-label="Close screenshot">Close</button>
                            </div>
                        </header>
                        <div class="vx-doc-image-scroll">
                            <div class="vx-doc-image-stage" :class="zoomed ? 'is-actual' : 'is-fit'">
                                <img :src="screenshot.url" :alt="screenshot.caption + ' — VortexOps screen reference'" :class="zoomed ? 'vx-doc-image-actual' : 'vx-doc-image-fit'">
                                <template x-for="(note, index) in screenshot.notes" :key="index">
                                    <span class="vx-doc-marker" aria-hidden="true" :style="{left: note[0]+'%', top: note[1]+'%', width: note[2]+'%', height: note[3]+'%'}"><span x-text="index + 1"></span></span>
                                </template>
                            </div>
                            <ol class="vx-doc-legend" aria-label="Numbered screen instructions" x-show="screenshot.notes.length">
                                <template x-for="(note, index) in screenshot.notes" :key="index">
                                    <li><strong aria-hidden="true" x-text="index + 1"></strong><span x-text="note[4]"></span></li>
                                </template>
                            </ol>
                        </div>
                    </div>
                </template>
            </dialog>
        </section>
        <details class="vx-doc-resources">
            <summary id="pdf-guides-heading">PDF guides &amp; offline downloads</summary>
            <div class="pt-3">
            <div class="grid gap-4 md:grid-cols-3">
                @forelse($documents as $id => $doc)
                    <article x-show="matches($el.dataset.search)" data-search="{{ $doc['title'] }} {{ $doc['description'] }}" class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900">
                        <div class="flex items-center gap-3"><x-heroicon-o-document-text class="h-6 w-6 shrink-0 text-primary-500"/><h3 class="font-bold">{{ $doc['title'] }}</h3></div>
                        <p class="mt-3 text-sm text-gray-500">{{ $doc['description'] }}</p>
                        <div class="mt-4 flex flex-wrap gap-2">
                            <x-filament::button type="button" wire:click="selectGuide('{{ $id }}')" wire:loading.attr="disabled" wire:target="selectGuide" icon="heroicon-o-book-open">Read here</x-filament::button>
                            <x-filament::button color="gray" tag="a" :href="route('admin.guides.show', ['guide'=>$id,'download'=>1])">Download</x-filament::button>
                        </div>
                    </article>
                @empty
                    <p class="text-sm text-gray-500">A dedicated PDF for your role has not been added yet. Ask an admin for the guide you need.</p>
                @endforelse
            </div>
            </div>
        </details>
        @if($selectedDocument)
        <div wire:key="guide-reader-{{ $selectedGuide }}" x-data="{ view: 'flip' }" x-trap.noscroll="true" x-on:keydown.escape="$wire.closeReader()"
            class="vx-guide-overlay fixed inset-0 flex flex-col" style="z-index:100;background:radial-gradient(ellipse at top,#2a1b4d 0%,#120c26 70%)" role="dialog" aria-modal="true" aria-label="{{ $selectedDocument['title'] }}">
            <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-white sm:px-6">
                <div class="min-w-0">
                    <h2 class="truncate text-base font-bold">{{ $selectedDocument['title'] }}</h2>
                    <p class="mt-0.5 hidden text-xs text-violet-200 sm:block" x-text="view === 'flip' ? 'Drag a page corner, use the arrows, or press ← → to turn pages. + / − zooms. Esc closes.' : 'Use the PDF toolbar to change pages or zoom. Esc closes.'"></p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-sm font-semibold">
                    <div class="inline-flex rounded-lg border border-white/25 p-0.5" role="group" aria-label="Reader view">
                        <button type="button" class="min-h-9 rounded-md px-3" :class="view === 'flip' ? 'bg-white text-violet-800' : 'text-white'" :aria-pressed="(view === 'flip').toString()" @click="view = 'flip'">Flip book</button>
                        <button type="button" class="min-h-9 rounded-md px-3" :class="view === 'pdf' ? 'bg-white text-violet-800' : 'text-white'" :aria-pressed="(view === 'pdf').toString()" @click="view = 'pdf'">Plain PDF</button>
                    </div>
                    <a href="{{ route('admin.guides.show',$selectedGuide) }}" target="_blank" rel="noopener" class="vx-guide-open inline-flex min-h-10 items-center rounded-lg px-3 hover:bg-white/10">Open in browser</a>
                    <a href="{{ route('admin.guides.show',['guide'=>$selectedGuide,'download'=>1]) }}" class="inline-flex min-h-10 items-center gap-1.5 rounded-lg px-3 hover:bg-white/10"><x-heroicon-o-arrow-down-tray class="h-4 w-4"/>Download</a>
                    <button type="button" wire:click="closeReader" class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-lg bg-white/10 hover:bg-white/20" aria-label="Close guide"><x-heroicon-o-x-mark class="h-5 w-5"/></button>
                </div>
            </div>
            <div x-show="view === 'flip'" wire:ignore class="flex min-h-0 flex-1 flex-col">
                <div data-vx-flipbook data-src="{{ route('admin.guides.show',$selectedGuide) }}" data-title="{{ $selectedDocument['title'] }}" class="vx-flipbook flex-1" tabindex="0" aria-label="{{ $selectedDocument['title'] }} flip book">
                    <p class="vx-flipbook-status" data-status role="status">Opening guide…</p>
                    {{-- Pages scroll here; the controls below stay put instead of covering them. --}}
                    <div class="vx-flipbook-scroll" data-scroll><div class="vx-flipbook-stage"><div data-book></div></div></div>
                    <div class="vx-flipbook-controls" data-controls hidden>
                        <button type="button" data-prev aria-label="Previous page">‹ Prev</button>
                        <span data-page aria-live="polite"></span>
                        <button type="button" data-next aria-label="Next page">Next ›</button>
                        <span class="vx-flipbook-zoom" role="group" aria-label="Zoom">
                            <button type="button" data-zoom-out aria-label="Zoom out" title="Zoom out (−)">−</button>
                            <span data-zoom aria-live="polite">Fit width</span>
                            <button type="button" data-zoom-in aria-label="Zoom in" title="Zoom in (+)">+</button>
                        </span>
                        <button type="button" data-fullscreen>Full screen</button>
                    </div>
                </div>
            </div>
            <template x-if="view === 'pdf'">
                <iframe src="{{ route('admin.guides.show',$selectedGuide) }}" title="{{ $selectedDocument['title'] }} PDF" class="min-h-0 w-full flex-1 border-0 bg-white dark:bg-gray-900"></iframe>
            </template>
        </div>
        @endif
        <section x-data="{ ios: /iphone|ipad|ipod/i.test(navigator.userAgent), installed: window.vxIsInstalled ? window.vxIsInstalled() : navigator.standalone === true, canPrompt: !!document.documentElement.dataset.vxInstallable }"
                 x-on:beforeinstallprompt.window="canPrompt = true"
                 class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900" aria-labelledby="install-heading">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 id="install-heading" class="font-bold">Use VortexOps as an app</h2>
                    <p class="mt-1 text-sm text-gray-500">
                        <span x-show="installed">You're using the installed app. It updates itself — there's nothing to reinstall.</span>
                        <span x-show="!installed && ios">On iPhone: tap Share, then <strong>Add to Home Screen</strong>. It opens full screen and updates itself.</span>
                        <span x-show="!installed && !ios">Install it on this device to open it full screen from your home screen or taskbar. It updates itself — there's nothing to reinstall.</span>
                    </p>
                </div>
                <x-filament::button x-show="!installed" x-cloak icon="heroicon-o-arrow-down-tray" x-on:click="window.vxInstallApp()">Install app</x-filament::button>
            </div>
        </section>
        <div class="rounded-2xl border border-gray-200 p-5 dark:border-gray-700">
            <h2 class="font-bold">More reference help</h2>
            <div class="mt-3 flex flex-wrap gap-4 text-sm font-semibold text-primary-600">
                @if(\App\Filament\Pages\InventoryGuide::canAccess())<a href="{{ \App\Filament\Pages\InventoryGuide::getUrl(['tab'=>'tasks']) }}">Inventory workflows in the app</a>@endif
                @if(\App\Filament\Pages\HowItWorks::canAccess())<a href="{{ \App\Filament\Pages\HowItWorks::getUrl(panel:'admin') }}">Your role & workflow</a>@endif
                @if(\App\Filament\Pages\Handbook::canAccess() && ! \App\Support\NavVisibility::isHiddenForUser(\App\Filament\Pages\Handbook::class, auth()->user()))<a href="{{ \App\Filament\Pages\Handbook::getUrl(panel:'admin') }}?module={{ auth()->user()?->isFulfillment() ? 'fulfillment' : 'inventory' }}">Operations handbook</a>@endif
            </div>
        </div>
    </div>
</x-filament-panels::page>
