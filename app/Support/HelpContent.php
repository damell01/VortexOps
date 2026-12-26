<?php

namespace App\Support;

use App\Filament\Pages;
use App\Filament\Resources;

/**
 * The words behind the "?" on every page (App\Support\HelpTopics): what the
 * page is for, how to use it, and the setup guides it points to.
 *
 * Kept short on purpose — a page's help answers "what is this and what do I
 * do here"; the Handbook is the long version.
 */
class HelpContent
{
    /** Start-to-finish setup guides, linked from the pages they involve. */
    public static function guides(): array
    {
        return [
            'guide.payroll' => [
                'title' => 'Setting up payroll',
                'intro' => 'Everything payroll needs, in the order to set it up. After this, each week is: settle hours, approve reports, run the pay run.',
                'sections' => [
                    ['heading' => '1. Businesses', 'items' => [
                        'Admin → Businesses lists Vortex Collects and Estill Distribution. Drag each person into the business they work for.',
                        'Tick "Pay tips monthly" on a business that pays tips once a month.',
                    ]],
                    ['heading' => '2. Team rates', 'items' => [
                        'Payroll → Rates & Adjustments. Pick the business at the top, then "Edit team rates".',
                        'Choose how its streamers are paid by default: the show formula (profit share) or a sales split (the business keeps a %).',
                        'Set the default %, hourly rate and burden. Fulfillment staff get their own defaults below.',
                    ]],
                    ['heading' => '3. People who are paid differently', 'items' => [
                        'In "People & pay methods", open a person and tick only what is different for them.',
                        'Estill\'s hourly streamers: "Hourly + shipments + profit share", with their hourly rate, envelope and package rates, share % and any burden.',
                        'You can also set pay from a user\'s profile, in its Pay section.',
                    ]],
                    ['heading' => '4. Pay run types', 'items' => [
                        'In "Pay run types", add the runs you pay: weekly All pay at once (or separate wage and profit-share runs, like VCX), and a monthly Tips run if a business pays tips monthly.',
                        'Turn on a schedule to have dates suggested, and auto-create if you want runs made for you.',
                    ]],
                    ['heading' => '5. Each week', 'items' => [
                        'Timekeeping: settle flagged hours. Payroll pays approved Hours Worked only.',
                        'Show report inbox: approve or send back reports.',
                        'Payroll: open the period, clear blockers, review the pay run, finalize, export, mark paid.',
                        'On each run, the Business account transfer card says what to move to the business\'s separate account.',
                    ]],
                ],
                'tips' => ['Try a change in Payroll Simulator first: it never touches real pay.'],
                'related' => ['guide.estill', 'page.rates', 'page.payroll'],
            ],
            'guide.estill' => [
                'title' => 'Estill Distribution setup',
                'intro' => 'Estill has two kinds of streamer, pays tips monthly, keeps its own stock, and moves its share to a separate account.',
                'sections' => [
                    ['heading' => 'Independent streamers', 'items' => [
                        'Estill\'s team default is a sales split: the business keeps a %, the streamer gets the rest, paid weekly.',
                        'Change a person\'s % in their pay; change one show\'s % under that show → Financials → "Business keeps (this show only)".',
                    ]],
                    ['heading' => 'Hourly streamers', 'items' => [
                        'Pay type "Hourly + shipments + profit share": hours × rate and envelopes and packages at their rates, plus a share of (net − product cost − burden − hourly − shipment pay). All paid weekly.',
                        'Set its rates once in Estill\'s team rates (Edit team rates → "Hourly + shipments + profit share rates"), then just choose the pay type on each hourly streamer.',
                        'Give each their own stock: Inventory → Locations → "Give a streamer their own location".',
                    ]],
                    ['heading' => 'Stock, tips and the transfer', 'items' => [
                        'Inventory → Locations → "Set up business storage" for Estill, then move Estill\'s stock in. Its streamers then sell from it, not the shared Main Storage.',
                        'Pay run types are made for you: "Estill Weekly" (sales splits, hours, shipments and shares) and "Estill Monthly Tips". Pick Estill as the business when you create the run. Businesses → Estill → "Pay tips monthly".',
                        'Each weekly pay run\'s Business account transfer = product cost + (Whatnot net − all pay for those shows except tips).',
                    ]],
                ],
                'related' => ['guide.payroll', 'guide.inventory'],
            ],
            'guide.inventory' => [
                'title' => 'Setting up inventory',
                'intro' => 'Where stock lives, how it gets in, and how it leaves when a show sells it.',
                'sections' => [
                    ['heading' => '1. Locations', 'items' => [
                        'Inventory → Locations. Start with a Main Storage everyone shares.',
                        'A business that keeps its own stock gets its own storage ("Set up business storage"); a streamer who holds stock gets their own location with "Set up inventory" on their page.',
                        'Add Returned and Damaged locations for stock you won\'t sell.',
                    ]],
                    ['heading' => '2. Vendors and products', 'items' => [
                        'Add the vendors you buy from.',
                        'Add products one at a time, with Quick Add, or many at once with Import Inventory Sheet (it previews everything before writing).',
                    ]],
                    ['heading' => '3. Getting stock in', 'items' => [
                        'Deliveries: Receiving → create a pallet, add its lines, then receive by scanning or "Receive all". Each receipt sets the item\'s cost.',
                        'Small top-ups: Add stock on the item, or Quick Add Stock.',
                        'Moving stock: Stock Transfer between locations.',
                    ]],
                    ['heading' => '4. Stock leaving', 'items' => [
                        'Streamers log what they used in each show report; approving the report takes it out of stock.',
                        'Count a location from time to time with Inventory Count to correct drift.',
                    ]],
                ],
                'tips' => ['Average cost is the weighted average of recorded on-hand inventory costs. Receiving adds new costs; proportional stock depletion preserves the average. Purchase history is kept separately.'],
                'related' => ['page.locations', 'page.receiving', 'page.inventory'],
            ],
            'guide.streamer' => [
                'title' => 'Adding a streamer',
                'intro' => 'From a new account to their first paid show.',
                'steps' => [
                    'Users → Add User. Give them the Streamer role and choose In-House or Remote.',
                    'Add aliases: the Whatnot names and title wording that mean them, so shows match to them automatically.',
                    'Put them in their business, and set any pay that differs from the team under Pay.',
                    'If they hold their own stock: "Set up inventory" on their page (or the Team list) makes their location and moves stock in, in one step.',
                    'They sign in, pick a dashboard buddy, and log each show from their dashboard.',
                ],
                'related' => ['guide.payroll', 'guide.shows'],
            ],
            'guide.shows' => [
                'title' => 'How a show flows',
                'intro' => 'From Whatnot to payroll.',
                'steps' => [
                    'Shows sync from Whatnot with their sales, earnings and shipments, and match to streamers by alias.',
                    'The streamer can start logging items for an assigned show before it airs (Sold, Giveaway, Promo, Other), save the draft and return to finish and submit the report with hours and notes.',
                    'The report is approved automatically or waits in the Show report inbox, depending on your review policy.',
                    'Approving posts the stock and makes the show ready for payroll.',
                    'The next pay run picks it up and pays everyone on it.',
                ],
                'related' => ['page.inbox', 'page.payroll'],
            ],
        ];
    }

    /** What each page is for and how to use it. */
    public static function pages(): array
    {
        return [
            'page.admin-dashboard' => [
                'title' => 'Dashboard',
                'intro' => 'What needs you today: reports to review, unmatched items, open shipments and payroll waiting.',
                'steps' => ['Start with the action cards — each opens the list behind it.', 'Use the channel picker in the top bar to look at one channel.'],
                'related' => ['guide.shows', 'guide.payroll', 'guide.inventory'],
            ],
            'page.my-dashboard' => [
                'title' => 'Your dashboard',
                'intro' => 'Your next show, your numbers, your time clock, and every show you need to report.',
                'steps' => [
                    'To complete: shows waiting for your report. "Log hours & items" starts one.',
                    'Needs changes: an admin sent it back. Fix it and submit again.',
                    'Submitted shows what\'s in review; Upcoming lets you start or continue a report for a scheduled show before it airs.',
                    'Clock in and out from the time clock strip.',
                ],
                'tips' => ['Filed a report and need to fix it? "Need to change something?" asks an admin to reopen it.', 'Click your buddy to say hi; change it under Profile.'],
                'sections' => [
                    ['heading' => 'Find your next action', 'items' => [
                        'To complete: open a show that still needs a report using Log hours & items.',
                        'Needs changes: open the returned report, read the requested corrections and submit it again.',
                        'Submitted: check reports already filed. Upcoming: open a scheduled show with Log hours & items, or Continue report if you already started its draft.',
                    ]],
                    ['heading' => 'Time clock', 'items' => [
                        'Use the time clock strip to clock in when starting work and clock out when finished. Check the recorded status before leaving the page.',
                    ]],
                ],
            ],
            'page.shows' => [
                'title' => 'Shows',
                'intro' => 'Every Whatnot show: when it airs, who streamed it, and where it is in its flow.',
                'steps' => ['Find a show by date, channel or streamer.', 'Open it to see its sales, report, shipments and pay in one place.', 'Assign streamers or fix the channel if Whatnot matched it wrongly.'],
                'related' => ['guide.shows'],
                'sections' => [
                    ['heading' => 'Find the correct show', 'items' => [
                        'Use the date, channel and streamer filters together when shows have similar titles.',
                        'Open the show and verify its title, channel and assigned streamer before making corrections.',
                    ]],
                    ['heading' => 'Review progress', 'items' => [
                        'Check the report, shipment and financial information in the show workspace. Follow missing information to its source rather than entering duplicate records.',
                    ]],
                ],
            ],
            'page.show' => [
                'title' => 'A show',
                'intro' => 'One show in full: details, financials, Whatnot analytics and the streamer report.',
                'steps' => ['Overview: title, date, channel and streamers.', 'Financials: gross, net, tips, and the business\'s % for this show if it differs.', 'Analytics: Whatnot\'s numbers for the show.'],
                'related' => ['guide.shows', 'show.house_cut'],
                'sections' => [
                    ['heading' => 'Review the overview', 'items' => [
                        'Confirm the date, channel and streamer assignment against the actual broadcast.',
                    ]],
                    ['heading' => 'Financials and analytics', 'items' => [
                        'Compare gross sales, net earnings and tips separately; they represent different amounts.',
                        'Check the imported Whatnot analytics before investigating a discrepancy. Escalate any correction affecting a finalized pay run rather than attempting to recreate the run.',
                    ]],
                ],
            ],
            'page.inbox' => [
                'title' => 'Show report inbox',
                'intro' => 'Every streamer\'s show report as a card, with their pay and anything missing.',
                'steps' => [
                    'Needs attention: waiting on you, sent back, or asking to be reopened.',
                    'Review a card, then approve it or request changes with a reason.',
                    '"Submit for streamer" files a report for them; "Reset" clears it back to not started.',
                ],
                'tips' => ['Amber on a card means something pay or stock depends on is missing.', 'Shows before the report start date are history: listed, never counted as waiting.'],
                'related' => ['guide.shows'],
                'sections' => [
                    ['heading' => 'Reviewing submitted reports', 'items' => [
                        'Open the correct show and confirm the streamer, quantities, hours and any outstanding warnings.',
                        'Approve only when the report is ready. If information is missing, request changes and explain what needs correcting.',
                    ]],
                    ['heading' => 'Corrections and administrative actions', 'items' => [
                        'Submit for streamer is for entering a report on their behalf. Verify the person and show before submitting.',
                        'Reset returns a report to its initial state; do not use it as a general troubleshooting step or to force an existing pay run to change.',
                    ]],
                ],
            ],
            'page.my-reports' => [
                'title' => 'Your show reports',
                'intro' => 'Every report you\'ve filed or need to file.',
                'steps' => ['Open a show to log what you used.', 'Submitted reports are locked; ask an admin to reopen one if you need to change it.'],
                'sections' => [
                    ['heading' => 'Correct a submitted report', 'items' => [
                        'Open the relevant report from your dashboard. Use Need to change something? to request reopening.',
                        'Explain what needs correcting so the administrator can review the request. Once the report is returned for changes, correct the specified information and submit again.',
                    ]],
                ],
            ],
            'page.report' => [
                'title' => 'Reviewing a report',
                'intro' => 'Review a submitted show report before approving it or returning it to the streamer.',
                'steps' => [
                    'Open the submitted report and confirm the show and streamer.',
                    'Review the hours, notes, shipment counts and each item quantity and usage type.',
                    'Match unlisted items to the correct inventory product before approval.',
                    'Select Approve Report when the information is correct, or Reject & Return when it needs correction.',
                ],
                'sections' => [
                    ['heading' => 'Approve a report', 'items' => [
                        'Check that Sold, Giveaway, Promo and Other usage reflects the actual show.',
                        'Verify quantities and product identities. Review the recorded costs rather than guessing or changing inventory to force a match.',
                        'Select Approve Report, enter optional Approval Notes and confirm.',
                    ]],
                    ['heading' => 'Return a report for corrections', 'items' => [
                        'Select Reject & Return. Enter the required Rejection Reason and identify the specific lines, hours or information that need correction.',
                        'Review the updated report when the streamer resubmits it.',
                    ]],
                    ['heading' => 'Handle a request to reopen', 'items' => [
                        'Read the revision request and reason. Select Approve Edit Request to reopen it, or Decline Edit Request and enter the reason visible to the streamer.',
                        'For an administrator-initiated correction, use Reopen for Editing when available. Review the corrected report before approving again.',
                    ]],
                ],
                'related' => ['guide.shows', 'page.inbox'],
            ],
            'page.end-of-stream' => [
                'title' => 'Show report',
                'intro' => 'Record the products used, hours and notes for your assigned show, then submit the completed report.',
                'steps' => [
                    'From your dashboard, select Log hours & items for the correct show, or open End of Stream and choose your show.',
                    'Check the selected show before entering any quantities. Choose Change show if it is not the one you worked.',
                    'Open Add items to browse the inventory catalogue. Add every product used and mark it Sold, Giveaway, Promo or Other.',
                    'Time & notes: check your hours and explain anything unusual.',
                    'Review everything, then submit.',
                ],
                'tips' => ['Not in the catalogue? Use Unlisted Item rather than something close.', 'After submitting it locks; ask to reopen it if you need a change.'],
                'sections' => [
                    ['heading' => '1. Add items', 'items' => [
                        'Confirm the selected show. Open Add items to bring up the inventory picker. Search by product name, SKU or barcode.',
                        'Stage the quantities using the plus and minus controls. Check the product and amount before adding the staged items to the report.',
                        'If the correct product is missing, close the picker and open Unlisted Item. Enter its actual name, quantity and usage type, then choose Add.',
                        'Review the report lines. Use the quantity controls to correct counts and choose Sold, Giveaway, Promo or Other for each line. Remove a line only if it was entered in error.',
                    ]],
                    ['heading' => '2. Time and notes', 'items' => [
                        'Review the hours for the selected show. If clocked hours are available, choose Use clocked time and verify the result against your actual working time.',
                        'Complete the requested shipment information and notes applicable to your show. Explain unusual usage, missing items or special handling clearly.',
                    ]],
                    ['heading' => '3. Review and submit', 'items' => [
                        'Check the show, each product, quantity, usage type, hours and notes. Select Submit report only after reviewing the complete report, and confirm when prompted.',
                        'Return to your dashboard and look in Submitted to confirm the report has been filed.',
                        'Once submitted, the report is locked. Use the correction request if a change is needed.',
                    ]],
                ],
            ],
            'page.payroll' => [
                'title' => 'Payroll',
                'intro' => 'The pay period at a glance: what is ready, what is blocked, and the pay run.',
                'steps' => [
                    'Pick the pay period at the top.',
                    'Work the show list by stage: Needs report, Needs approval, Blocked, then Ready.',
                    'Create or open the pay run, clear its blockers, finalize, export, and mark paid.',
                ],
                'related' => ['guide.payroll', 'guide.estill'],
            ],
            'page.pay-runs' => [
                'title' => 'Pay runs',
                'intro' => 'Every pay run, newest first.',
                'steps' => ['Open one to review it.', 'Create a run when you need one; its type decides what it pays.'],
                'related' => ['pay.run_types', 'guide.payroll'],
            ],
            'page.pay-run' => [
                'title' => 'A pay run',
                'intro' => 'Review → Finalized → Sent to ADP → Paid. Follow the current status and complete each step in order.',
                'steps' => [
                    'Confirm the business, pay period and pay run type.',
                    'Check Readiness: blockers must be zero before finalizing.',
                    'Open each person to review the pay lines and supporting show information.',
                    'Select Finalize to lock the amounts.',
                    'Export ADP CSV, submit the file in ADP and select Mark submitted.',
                    'Select Mark paid only after ADP confirms that payments went out.',
                ],
                'sections' => [
                    ['heading' => 'Review the draft', 'items' => [
                        'Review the included shows and people. Use Previous shows and Next shows to inspect additional shows when the list is paginated.',
                        'Resolve missing reports, approval issues and other readiness blockers at their source.',
                        'Compare individual pay lines and totals with the supporting records. Use Add Payment or Add Payment for the selected person only for an authorized additional payment.',
                        'Verify corrections and adjustments before finalizing. Do not change unrelated rates or source records just to force an expected total.',
                    ]],
                    ['heading' => 'Finalize and submit to ADP', 'items' => [
                        'Once the draft is accurate and ready, choose Finalize. Finalization locks the amounts.',
                        'Choose Export ADP CSV and review the export before submitting it in ADP.',
                        'After the external submission is complete, select Mark submitted in VortexOps. Exporting alone does not confirm submission.',
                    ]],
                    ['heading' => 'Confirm payment', 'items' => [
                        'Wait for ADP confirmation that payments went out before selecting Mark paid.',
                        'Review the Business account transfer card for the amount to move to the separate business account.',
                        'Review the displayed status, finalized by, finalized at and notes for the run when checking its history.',
                    ]],
                ],
                'related' => ['payrun.transfer', 'guide.payroll', 'page.time'],
            ],
            'page.new-pay-run' => [
                'title' => 'New pay run',
                'intro' => 'Pick the type and the dates; the run gathers every ready pay line in them.',
                'steps' => ['Choose a pay run type (or what it pays).', 'Confirm the dates and business. Check existing runs to avoid overlapping coverage.', 'Create, then open the draft to inspect readiness, included shows, people and pay lines.'],
                'related' => ['pay.run_types'],
            ],
            'page.rates' => [
                'title' => 'Rates & Adjustments',
                'intro' => 'How each business\'s team is paid, who is paid differently, and the types of pay run.',
                'steps' => [
                    'Pick the business at the top.',
                    '"Edit team rates" sets the default for everyone in it.',
                    'In People & pay methods, open a person to override only what is different for them.',
                    'Pay run types: what each run pays and how often.',
                ],
                'related' => ['guide.payroll', 'pay.shift_share', 'pay.sales_split', 'pay.run_types'],
            ],
            'page.simulator' => [
                'title' => 'Payroll Simulator',
                'intro' => 'Try pay changes on the real shows. Nothing here is saved.',
                'steps' => ['Pick a period, and a business or person if you like.', 'Edit a show\'s numbers or a person\'s pay — edited values are marked.', 'See each person\'s pay, the working behind it and the difference from real.'],
            ],
            'page.businesses' => [
                'title' => 'Businesses',
                'intro' => 'Each person works for one business, and each business runs its own payroll.',
                'steps' => ['Drag people between columns, or tick several and move them together.', '"Set up inventory" on a business gives everyone in it their own inventory location, and can hand each the same stock.', 'Edit a business to rename it or turn on "Pay tips monthly".'],
                'related' => ['business.tips_monthly', 'guide.estill'],
            ],
            'page.time' => [
                'title' => 'Time & Attendance',
                'intro' => 'Payroll pays approved Hours Worked only. Settle what\'s flagged here before the pay run.',
                'steps' => ['Work the flagged entries: missing clock-outs, long shifts, unlinked shows.', 'Approve or correct each one.'],
                'related' => ['guide.payroll'],
                'sections' => [
                    ['heading' => 'Review flagged hours', 'items' => [
                        'Identify missing clock-outs, unusually long shifts and unlinked shows before approving hours.',
                        'Verify actual work time and the associated show before correcting an entry. Do not use estimated hours to clear a warning without checking.',
                    ]],
                ],
            ],
            'page.timekeeping' => [
                'title' => 'Timekeeping',
                'intro' => 'Clock in and out, link your time to a show, and fix your own entries.',
                'steps' => ['Clock in when you start; pick the show if it\'s for one.', 'Clock out when you finish.', 'Fix a mistake in your history; an admin approves the change.'],
                'sections' => [
                    ['heading' => 'Review your recorded time', 'items' => [
                        'Check that clock-in and clock-out entries refer to the intended shift or show.',
                        'Use the history correction workflow if an entry is wrong; explain the correction so an administrator can review it.',
                    ]],
                ],
            ],
            'page.profit-loss' => [
                'title' => 'Business Profitability',
                'intro' => 'Profit and loss by business and period: sales, product cost, pay and what\'s left.',
                'steps' => ['Pick the period and business.', 'Work the checklist so the numbers are complete.', 'Open a line for the shows behind it.'],
                'sections' => [
                    ['heading' => 'Review the reporting scope', 'items' => [
                        'Select the intended business and reporting period. Compare revenue, product cost and pay as separate components.',
                        'Work through the existing completeness checklist and inspect underlying shows before drawing conclusions about profitability.',
                    ]],
                ],
            ],
            'page.reports' => [
                'title' => 'Reports',
                'intro' => 'Every report, grouped by what it answers.',
                'steps' => ['Pick a report from its group.', 'Most can be filtered by channel and date, and downloaded.'],
                'sections' => [
                    ['heading' => 'Choose comparable filters', 'items' => [
                        'Select the report that answers the question, then confirm the relevant date range and channel where those filters are available.',
                        'Use the same filter scope when comparing totals between reports. Inspect the underlying records when a total differs.',
                    ]],
                    ['heading' => 'Exporting', 'items' => [
                        'Check the active filters before downloading a report. Keep the reporting period and channel with the exported file.',
                    ]],
                ],
            ],
            'page.streamers' => [
                'title' => 'Streamers',
                'intro' => 'Everyone who streams or fulfills, with their business and pay.',
                'steps' => ['Open a person for their shows, pay and stock.', '"Set up inventory" (the box icon on a row) gives a streamer their own location and moves stock in, in one step.',
                    'Tick several people to set them all up at once, or use "Set up inventory for a business" for everyone in a business — optionally giving each the same items.', 'Set up new people from Users.'],
                'related' => ['guide.streamer'],
            ],
            'page.users' => [
                'title' => 'Users',
                'intro' => 'Accounts, roles, aliases and pay.',
                'steps' => ['Add User, then choose their role.', 'For a streamer: In-House or Remote, aliases, business and pay.', 'Leave Password blank when editing to keep it.'],
                'related' => ['guide.streamer', 'guide.payroll'],
            ],
            'page.inventory' => [
                'title' => 'All inventory',
                'intro' => 'Every product, its stock and what it\'s worth.',
                'steps' => [
                    'Search by name, SKU, UPC, barcode or brand.',
                    'Click a stock tile (In stock, Low, Out) to show only those.',
                    'Each card: History, Add stock, View, Edit, Stock (move or correct), Scan (set its barcode), Delete.',
                ],
                'tips' => ['Switch to Table for a sortable list.'],
                'related' => ['guide.inventory'],
                'sections' => [
                    ['heading' => 'Finding products', 'items' => [
                        'Search for a product by its name, SKU, UPC, barcode or brand. Use the In stock, Low or Out tile to narrow the results.',
                        'Switch to Table when comparing several products or sorting the catalogue.',
                    ]],
                    ['heading' => 'Product actions', 'items' => [
                        'History: review previous changes before correcting a discrepancy.',
                        'View: inspect the product and its quantities by location. Edit: change the product record, rather than using it to record a stock movement.',
                        'Add Stock: open the product action menu, select Add Stock, choose the destination location and enter the actual quantity and unit cost. Verify the vendor where applicable before saving.',
                        'Move or correct stock: choose the appropriate action and verify both the product and affected location. Use a transfer for stock that physically moves between locations.',
                        'Mark Damaged and Move to Returns: use these actions for their specific physical stock conditions; do not delete a product merely because some units are damaged or returned.',
                        'Check the resulting quantities and average cost after recording a receipt. Previous purchase costs remain in the historical records.',
                        'Scan: associate the correct barcode with the product. Verify that the barcode belongs to that product before saving.',
                        'Delete: confirm that the selected record is the one intended for removal; do not use deletion to reconcile a physical stock discrepancy.',
                    ]],
                ],
            ],
            'page.item' => [
                'title' => 'A product',
                'intro' => 'One product in full: stock by location, cost, history and codes.',
                'steps' => ['See where its stock is.', 'Add, move or correct stock from the actions.', 'History shows every change and who made it.'],
                'related' => ['guide.inventory'],
                'sections' => [
                    ['heading' => 'Understanding cost', 'items' => [
                        'Average cost is the recorded weighted average of inventory costs; original purchase prices are retained separately.',
                        'Current inventory valuation uses the stored average cost multiplied by stock quantity.',
                    ]],
                    ['heading' => 'Investigating a discrepancy', 'items' => [
                        'Compare stock by location with the physical quantity, then inspect movements and cost history.',
                        'Check receiving records and remaining lot quantities before making a correction. Do not alter a purchase price just to change a displayed average.',
                    ]],
                ],
            ],
            'page.locations' => [
                'title' => 'Inventory locations',
                'intro' => 'Where stock lives, and who sells from it.',
                'steps' => [
                    '"New location": name it, say what it\'s for, and who uses it.',
                    '"Give a streamer their own location" or "Set up business storage" do it in one step.',
                    'Receive or transfer stock into it.',
                ],
                'tips' => ['A business with storage of its own stops selling from the shared Main Storage — move its stock in right away.'],
                'related' => ['locations.audience', 'guide.inventory'],
            ],
            'page.receiving' => [
                'title' => 'Receiving',
                'intro' => 'Deliveries (pallets) and getting their stock in.',
                'steps' => [
                    'Create a pallet with its vendor and PO number.',
                    'Add its lines: item, location, cases and unit cost — or import the manifest.',
                    'Receive by scanning each case, or "Receive all" on a line.',
                ],
                'tips' => ['A partly received pallet keeps its place; carry on later.', 'Receiving updates current weighted average cost while retaining the historical purchase cost.'],
                'related' => ['guide.inventory'],
                'sections' => [
                    ['heading' => 'Before receiving', 'items' => [
                        'Confirm the vendor, PO, expected case count, units per case and invoice unit cost against the delivery paperwork.',
                        'Map every line to the correct product and destination before crediting stock.',
                    ]],
                    ['heading' => 'Create the delivery record', 'items' => [
                        'Open Receiving and choose Create Pallet. Select the vendor and enter the PO or reference number. Enter the invoice, shipping and payment costs if applicable.',
                        'Choose the correct status for the physical shipment. Save the pallet before adding its manifest lines.',
                    ]],
                    ['heading' => 'Add the manifest', 'items' => [
                        'Open the pallet and add its manifest lines. Choose a destination location or leave the destination to be decided when the shipment arrives.',
                        'Match each line to an existing product or identify a new product. Check whether the line represents cases or individual units, and enter the invoice unit cost.',
                        'Compare the line totals and quantities with the vendor paperwork before adding the lines to the pallet.',
                    ]],
                    ['heading' => 'When a shipment is short', 'items' => [
                        'Scan only the cases that physically arrived. Do not use Receive all on an incomplete line.',
                        'Review outstanding cases before finishing. A partial delivery should retain its missing quantities in the receiving history.',
                    ]],
                    ['heading' => 'Troubleshooting', 'items' => [
                        'If a scan does not match, verify the product barcode or SKU and that the pallet line is mapped.',
                        'If a case is already received, check the receiving history before attempting another stock adjustment.',
                    ]],
                ],
            ],
            'page.transfer' => [
                'title' => 'Stock transfer',
                'intro' => 'Move stock between locations.',
                'steps' => ['Pick where from and where to.', 'Add the items and quantities.', 'Transfer. Moving stock never changes its cost.'],
                'related' => ['guide.inventory'],
                'sections' => [
                    ['heading' => 'Before transferring', 'items' => [
                        'Confirm both locations and the quantity physically being moved. A transfer is not a new purchase or a sale.',
                        'Review the source balance before submitting.',
                    ]],
                    ['heading' => 'After transferring', 'items' => [
                        'Check the destination and source balances in the product record. If the quantities do not agree, inspect movements before entering another transfer.',
                    ]],
                ],
            ],
            'page.count' => [
                'title' => 'Inventory count',
                'intro' => 'Count a location and correct the system to match.',
                'steps' => ['Pick the location.', 'Scan or find each item and enter what you counted.', 'Save: the differences become adjustments.'],
                'sections' => [
                    ['heading' => 'Performing a count', 'items' => [
                        'Count physical inventory at the selected location, not across the entire warehouse. Enter actual quantities, including zero where stock is absent.',
                        'Review discrepancies before saving. The differences are recorded as adjustments.',
                    ]],
                    ['heading' => 'Investigating a mismatch', 'items' => [
                        'Check recent receiving and transfers, and confirm the correct product and location before accepting a discrepancy.',
                    ]],
                ],
            ],
            'page.import-sheet' => [
                'title' => 'Import inventory sheet',
                'intro' => 'Read a product spreadsheet into the catalogue, after you\'ve seen what it will do.',
                'steps' => ['Upload the sheet.', 'Read the preview: new, updated and skipped rows.', 'Apply.'],
                'tips' => ['A price cell with a formula is skipped and reported, never turned into $0.'],
                'sections' => [
                    ['heading' => 'Review the preview', 'items' => [
                        'Check which records will be created, updated or skipped before applying the import.',
                        'Confirm product identifiers and prices against the original spreadsheet. Resolve unexpected skipped rows or incorrect matches before applying.',
                    ]],
                    ['heading' => 'After importing', 'items' => [
                        'Open the affected products and check their identifiers and saved values. Do not repeatedly apply a file just to investigate an unexpected preview.',
                    ]],
                ],
            ],
            'page.scanner' => [
                'title' => 'Inventory scanner',
                'intro' => 'Scan to look items up, add stock, or receive a delivery.',
                'steps' => ['Choose what you\'re doing.', 'Scan, or type the code.'],
                'sections' => [
                    ['heading' => 'Choose the right scanner mode', 'items' => [
                        'Lookup: identify a product without intentionally changing stock.',
                        'Add stock: record a stock addition for the scanned item.',
                        'Receive: match the scanned item to the delivery being received. Confirm the pallet and its line before crediting cases.',
                    ]],
                    ['heading' => 'When a barcode is not recognized', 'items' => [
                        'Check the printed barcode, try entering the code manually, and search the product catalogue by SKU or name. Verify the product identity before associating a new code.',
                    ]],
                ],
            ],
            'page.vendors' => [
                'title' => 'Vendors',
                'intro' => 'Who you buy from. Pallets and costs link back to them.',
                'steps' => ['Add a vendor before receiving from them.'],
            ],
            'page.fulfillment' => [
                'title' => 'Fulfillment center',
                'intro' => 'Manage packing work and shipment tracking for approved shows.',
                'steps' => [
                    'Open Fulfillment and choose the show you need to work on.',
                    'Confirm the show, assigned team and outstanding packing work.',
                    'Review the packing lines, record actual packed quantities and resolve any discrepancies.',
                    'Review shipment tracking and outstanding issues before completing the show.',
                ],
                'sections' => [
                    ['heading' => 'Assign packing work', 'items' => [
                        'Open the show. Use Assign Fulfillment when no team is assigned, or Change Assignment to update the team.',
                        'Select the Fulfillment Team and confirm the assignment. Open Station Board to review the work at packing stations.',
                    ]],
                    ['heading' => 'Shipping and package counts', 'items' => [
                        'Open Shipping & Labels to work with shipment information and labels.',
                        'Use Envelope / package counts to record the actual Envelopes (PWE) and Packages. Verify the counts before saving.',
                        'Use All Shipment Tracking in the Go to menu when checking shipments across shows.',
                    ]],
                    ['heading' => 'Handling a packing issue', 'items' => [
                        'Confirm the show and assigned packing work before changing quantities.',
                        'If a logged item cannot be packed, record the actual quantity and flag the issue with a clear reason.',
                        'Resolve outstanding exceptions before completing fulfillment. Use Fulfillment Home to return to the queue.',
                    ]],
                ],
            ],
            'page.whatnot-losses' => [
                'title' => 'Whatnot losses',
                'intro' => 'Shows where Whatnot paid out less than nothing, and why.',
                'steps' => ['Review each loss and its cause.'],
            ],
            'page.notifications' => [
                'title' => 'Notifications',
                'intro' => 'Who is told about what, and when.',
                'steps' => ['Open a notification to choose who gets it and how.'],
            ],
            'page.settings' => [
                'title' => 'Settings',
                'intro' => 'How the app behaves: review policy, report start date, modules and more.',
                'steps' => ['Change a setting and save. Most take effect straight away.'],
            ],
            'page.inventory-overview' => [
                'title' => 'Inventory overview',
                'intro' => 'Stock health, recent activity and the key numbers in one place.',
                'steps' => ['Check the headline numbers: value, low and out of stock.', 'Open a card to see the items behind it.'],
                'related' => ['guide.inventory'],
            ],
            'page.inventory-catalog' => [
                'title' => 'Inventory catalog',
                'intro' => 'A visual way to browse products, stock and prices without a table.',
                'steps' => ['Search or filter by type and category.', 'Open a product for its full record.'],
                'related' => ['guide.inventory'],
            ],
            'page.inventory-search' => [
                'title' => 'Advanced inventory search',
                'intro' => 'Search everything with filters, and save searches you use often.',
                'steps' => ['Combine filters: location, type, stock level, vendor.', 'Save the search to run it again in one click.'],
            ],
            'page.inventory-activity' => [
                'title' => 'Recent inventory activity',
                'intro' => 'The latest additions, adjustments and transfers.',
                'steps' => ['Scan the list for anything unexpected.', 'Open an entry to see who did it and why.'],
            ],
            'page.movements' => [
                'title' => 'Inventory movements',
                'intro' => 'Every stock change — receipts, sales, adjustments — with who made it, when and why.',
                'steps' => ['Filter by item, location or type of change.', 'Open a movement for its details.'],
                'tips' => ['Moves are the record of what happened; they are never edited, only corrected by a new movement.'],
            ],
            'page.stock-levels' => [
                'title' => 'Stock by location',
                'intro' => 'On-hand quantity for every item at every location — one row each.',
                'steps' => ['Filter to a location to see what it holds.', 'Sort by quantity to find empties.'],
                'related' => ['guide.inventory'],
            ],
            'page.inventory-health' => [
                'title' => 'Inventory health',
                'intro' => 'Fresh stock, and items that need attention.',
                'steps' => ['Work the "needs attention" items: no cost, no barcode, stuck stock.'],
            ],
            'page.inventory-age' => [
                'title' => 'Inventory age',
                'intro' => 'How long stock has been sitting.',
                'steps' => ['Sort by age to find what isn\'t moving.', 'Decide: promote it, bundle it, or return it.'],
            ],
            'page.inventory-report' => [
                'title' => 'Inventory report',
                'intro' => 'Stock health, movement and money tied up in inventory.',
                'steps' => ['Pick the period.', 'Read value, movement and the slowest items.', 'Download the PDF to share it.'],
            ],
            'page.inventory-analytics' => [
                'title' => 'Inventory analytics',
                'intro' => 'Key inventory numbers, health and quick actions.',
                'steps' => ['Use the quick actions to jump to the work.'],
            ],
            'page.stock-status' => [
                'title' => 'Stock status',
                'intro' => 'Catalogue health across active SKUs.',
                'steps' => ['See which items are in, low or out.'],
            ],
            'page.velocity' => [
                'title' => 'Velocity analytics',
                'intro' => 'Fast movers, slow movers and dead stock.',
                'steps' => ['Fast movers: reorder before they run out.', 'Slow and dead stock: plan to move it.'],
            ],
            'page.value-dashboard' => [
                'title' => 'Inventory value',
                'intro' => 'What your stock is worth now, and how that is trending.',
                'steps' => ['Read total value and how it moved.', 'Open a category for its items.'],
                'tips' => ['Value uses each item\'s live average cost of what\'s on hand.'],
            ],
            'page.product-insights' => [
                'title' => 'Product insights',
                'intro' => 'Which products make money and which are stuck: margin, sell-through and dead stock.',
                'steps' => ['Sort by margin or sell-through.', 'Act on the stuck ones: they tie up money.'],
                'tips' => ['Reorder suggestions use each vendor\'s lead time.'],
            ],
            'page.reconciliation' => [
                'title' => 'Inventory reconciliation',
                'intro' => 'Count stock and reconcile it with what the system says.',
                'steps' => ['Pick the location and count.', 'Review the differences, then apply them.'],
                'related' => ['page.count'],
            ],
            'page.duplicates' => [
                'title' => 'Duplicate detector',
                'intro' => 'Products that look like the same thing entered twice.',
                'steps' => ['Review each pair.', 'Merge them so stock and sales stop splitting across two entries.'],
            ],
            'page.barcodes' => [
                'title' => 'Barcode labels',
                'intro' => 'Print labels for items that arrive without one.',
                'steps' => ['Pick the items and how many labels.', 'Print, and stick them on.'],
            ],
            'page.product-codes' => [
                'title' => 'Extra product codes',
                'intro' => 'Extra barcodes and UPCs that point at one product.',
                'steps' => ['Add a code when a product comes in more than one vendor package.'],
                'tips' => ['Scanning any of its codes finds the product.'],
            ],
            'page.quick-add' => [
                'title' => 'Quick add stock',
                'intro' => 'Add stock to an item in seconds.',
                'steps' => ['Find the item by scan or search.', 'Enter the quantity and location.', 'Save.'],
                'related' => ['guide.inventory'],
            ],
            'page.container-scan' => [
                'title' => 'Quick add by container',
                'intro' => 'Scan a case first, then the items inside it.',
                'steps' => ['Scan the case or box.', 'Scan each item in it.', 'Save to add it all.'],
            ],
            'page.importer' => [
                'title' => 'Inventory importer',
                'intro' => 'Upload the latest inventory spreadsheet and import only what you approve.',
                'steps' => ['Upload the file.', 'Review what\'s new and what already exists.', 'Import the rows you approve.'],
                'related' => ['page.import-sheet'],
            ],
            'page.receiving-history' => [
                'title' => 'Receiving history',
                'intro' => 'Received and unfinished deliveries, expected vs received, costs and attachments.',
                'steps' => ['Find a delivery by vendor, PO or date.', 'Open it to compare expected and received cases.'],
                'tips' => ['Unfinished deliveries can be carried on from here.'],
                'related' => ['page.receiving'],
                'sections' => [
                    ['heading' => 'Review a delivery', 'items' => [
                        'Find the vendor and PO, open the delivery, and compare expected cases with received cases.',
                        'Review recorded costs and attached paperwork together. Check outstanding quantities before resuming an unfinished delivery.',
                    ]],
                ],
            ],
            'page.pallet-tracking' => [
                'title' => 'Pallet tracking',
                'intro' => 'Every pallet\'s status, receiving history, cost changes and sessions.',
                'steps' => ['Filter by status.', 'Open a pallet for its full story.'],
                'related' => ['page.receiving'],
            ],
            'page.receiving-sessions' => [
                'title' => 'Receiving sessions',
                'intro' => 'Each barcode-scanning session used while receiving, with the items scanned.',
                'steps' => ['Open a session to see what was scanned.', 'Export it as a PDF.'],
                'sections' => [
                    ['heading' => 'Review a session', 'items' => [
                        'Locate the relevant session and compare its scanned items with the actual delivery and receiving history.',
                        'Export the session as a PDF when a record of the scan activity is needed.',
                    ]],
                ],
            ],
            'page.archived-pallets' => [
                'title' => 'Archived pallets',
                'intro' => 'Pallets archived by mistake, ready to restore.',
                'steps' => ['Restore a pallet to bring back the stock it credited.'],
            ],
            'page.cost-history' => [
                'title' => 'Cost adjustment history',
                'intro' => 'Every cost change, who made it and what changed.',
                'steps' => ['Filter by item or person.'],
                'sections' => [
                    ['heading' => 'Trace a cost change', 'items' => [
                        'Filter by the affected product or person and review the recorded old and new values.',
                        'Compare the change with the associated receipt or stock history before making another correction. Preserve the original invoice price.',
                    ]],
                ],
            ],
            'page.receiving-analytics' => [
                'title' => 'Receiving analytics',
                'intro' => 'How receiving is going: speed, accuracy and a vendor scorecard.',
                'steps' => ['Compare vendors on accuracy and speed.'],
            ],
            'page.shows-overview' => [
                'title' => 'Shows overview',
                'intro' => 'Hosted shows, Whatnot performance, the upcoming schedule and report progress.',
                'steps' => ['Check what\'s coming up.', 'See which past shows still need reports.'],
                'related' => ['guide.shows'],
            ],
            'page.show-pipeline' => [
                'title' => 'Show status board',
                'intro' => 'Every show moving through its stages, and how long each has waited.',
                'steps' => ['Work the oldest shows in each column first.'],
                'related' => ['guide.shows'],
                'sections' => [
                    ['heading' => 'Work through outstanding shows', 'items' => [
                        'Review the oldest outstanding shows in each stage and identify the information needed to move them forward.',
                        'Open the associated show or report to address the actual blocker. Upcoming shows are not overdue reports before they air.',
                    ]],
                ],
            ],
            'page.show-shipments' => [
                'title' => 'Show shipments',
                'intro' => 'Pick a show, then see its full Whatnot shipment list.',
                'steps' => ['Choose the show.', 'Work through its shipments.'],
            ],
            'page.show-audit' => [
                'title' => 'Show data audit',
                'intro' => 'How complete each show\'s Whatnot data is, and which need a follow-up.',
                'steps' => ['Check coverage at the top.', 'Work the follow-up list: shows missing analytics.'],
                'tips' => ['Only verified imported values count as captured.'],
                'sections' => [
                    ['heading' => 'Investigate incomplete data', 'items' => [
                        'Check the coverage summary and identify the specific missing analytics on the follow-up list.',
                        'Compare the affected show and channel with the import log. A missing value should not be treated as a verified zero.',
                        'If the source has not published the data, keep the show on the follow-up list until verified data is available.',
                    ]],
                ],
            ],
            'page.show-formats' => [
                'title' => 'Show formats',
                'intro' => 'How each kind of break performs against the others.',
                'steps' => ['Classify a show from its Notes section.', 'Compare formats on revenue and units.'],
            ],
            'page.no-shows' => [
                'title' => 'No-show cleanup',
                'intro' => 'Shows that never happened, so they stop asking for reports and pay.',
                'steps' => ['Review each candidate.', 'Clear the ones that didn\'t air.'],
            ],
            'page.sheet-check' => [
                'title' => 'Whatnot sheet check',
                'intro' => 'Check the app\'s shows against Whatnot\'s own list.',
                'steps' => ['Download each channel\'s Shows list from Whatnot Seller Hub (Analytics → Shows).', 'Upload it here.', 'Review the differences, then apply.'],
                'tips' => ['Nothing changes until you apply.'],
            ],
            'page.scraper' => [
                'title' => 'Whatnot scraper',
                'intro' => 'Whether the Whatnot import is running, and recovery tools when it isn\'t.',
                'steps' => ['Check the status and last run.', 'Upload an analytics CSV to backfill older shows.'],
                'tips' => ['If it says signed out, the Whatnot session lapsed: sign in again with whatnot:login.'],
                'sections' => [
                    ['heading' => 'Troubleshooting a stopped import', 'items' => [
                        'Select the affected channel and check its most recent successful run in the import log.',
                        'Distinguish an expired session from a missing report or an incomplete source response. Record the channel, date range and error before retrying.',
                        'If Whatnot reports a sign-in failure, ask the system administrator to refresh the session.',
                    ]],
                    ['heading' => 'Missing financial data', 'items' => [
                        'Compare the same date range and channel in Whatnot and VortexOps before deciding that rows are missing.',
                        'Avoid manually creating a second transaction for an existing import. Leave ambiguous transactions for review.',
                    ]],
                ],
            ],
            'page.ingestion-log' => [
                'title' => 'Import log',
                'intro' => 'What the Whatnot importer pulled in, per channel, and whether it\'s still working.',
                'steps' => ['Check each channel\'s last successful run.'],
            ],
            'page.channels' => [
                'title' => 'Whatnot channels',
                'intro' => 'Your connected channels: branding, sign-in and status.',
                'steps' => ['Edit a channel\'s name or colour.', 'Switch the active channel from the top bar to look at just one.'],
            ],
            'page.whatnot-performance' => [
                'title' => 'Whatnot performance',
                'intro' => 'Show revenue, channel performance and streamer activity by week.',
                'steps' => ['Weeks start on Monday.', 'Hover a point for that week\'s shows, revenue and units.'],
                'related' => ['page.reports'],
            ],
            'page.streamer-analytics' => [
                'title' => 'Streamer analytics',
                'intro' => 'How each streamer is performing: revenue, shows and trends.',
                'steps' => ['Pick the period.', 'Open a streamer for their detail.'],
            ],
            'page.statement' => [
                'title' => 'Streamer statement',
                'intro' => 'One person\'s show-by-show earnings, payments and balance for a period.',
                'steps' => ['Pick the streamer and period.', 'Print or share it.'],
            ],
            'page.packet' => [
                'title' => 'Profit share packet',
                'intro' => 'A printable packet of every profit-share streamer\'s numbers for a month — for ADP or bookkeeping.',
                'steps' => ['Pick the month.', 'Print or download it.'],
            ],
            'page.payouts' => [
                'title' => 'Payouts',
                'intro' => 'Every pay line, across all runs.',
                'steps' => ['Filter by person, run or status.', 'Open a line to see how it was worked out.'],
                'related' => ['guide.payroll'],
            ],
            'page.loans' => [
                'title' => 'Loans & advances',
                'intro' => 'Advances against a streamer\'s future pay. Repayments come off automatically at pay run time.',
                'steps' => ['Add the advance and how much to repay each run.'],
            ],
            'page.surcharges' => [
                'title' => 'Shipping surcharges',
                'intro' => 'Extra shipping costs charged against a streamer\'s pay for a show.',
                'steps' => ['Add the show, person and amount; it comes off at the next pay run.'],
            ],
            'page.ledger' => [
                'title' => 'Ledger',
                'intro' => 'Money in and out by channel, with a running total.',
                'steps' => ['Filter by channel and dates.'],
                'sections' => [
                    ['heading' => 'Review a discrepancy', 'items' => [
                        'Select the same channel and dates on both sources. Compare transaction amounts, types and identifiers rather than only the number of rows.',
                        'A transaction can be present in the ledger without a verified show or streamer allocation. Review unassigned entries separately.',
                    ]],
                    ['heading' => 'Protect existing pay runs', 'items' => [
                        'Do not create a duplicate tip or reassign an approved transaction to force totals to agree. Escalate ambiguous allocations for review.',
                    ]],
                ],
            ],
            'page.backfill' => [
                'title' => 'Pay run backfill',
                'intro' => 'Rebuild pay runs for past periods.',
                'steps' => ['Pick the period.', 'Review, then create the runs.'],
                'tips' => ['Use with care: it is for filling gaps in history.'],
            ],
            'page.deductions' => [
                'title' => 'Stock deductions',
                'intro' => 'Items logged as sold, waiting for ops to confirm cost and approve taking them out of stock.',
                'steps' => ['Check each line\'s item and cost.', 'Approve to take it out of stock.'],
            ],
            'page.missing-items' => [
                'title' => 'Missing item reports',
                'intro' => 'Items reported missing, so they can be found or written off.',
                'steps' => ['Investigate each report.', 'Resolve it as found or written off.'],
            ],
            'page.roles' => [
                'title' => 'Roles & permissions',
                'intro' => 'What each role can see and do.',
                'steps' => ['Pick a role to see its page access at a glance.', 'Open it to change what it can use.'],
            ],
            'page.navigation' => [
                'title' => 'Navigation manager',
                'intro' => 'Arrange the menu and choose what each role can use.',
                'steps' => ['Drag items into order.', 'Preview as a role before saving.'],
            ],
            'page.my-notifications' => [
                'title' => 'My notifications',
                'intro' => 'Choose what reaches you, and whether it comes by email.',
                'steps' => ['Turn each notification on or off.', 'Choose email for the ones you want in your inbox.'],
            ],
            'page.activity-log' => [
                'title' => 'Activity log',
                'intro' => 'Who changed what, across the app.',
                'steps' => ['Filter by person, record or date to trace an edit.'],
            ],
            'page.email-log' => [
                'title' => 'Email log',
                'intro' => 'Every email the app sent, and exactly what it said.',
                'steps' => ['Search by recipient or subject.'],
            ],
            'page.feedback' => [
                'title' => 'Feedback',
                'intro' => 'Bug reports and ideas sent from inside the app.',
                'steps' => ['Read each ticket and set its status.'],
            ],
            'page.system-health' => [
                'title' => 'System health',
                'intro' => 'Checks that the queue, database, storage and scraper are actually working.',
                'steps' => ['Anything red needs looking at.'],
                'sections' => [
                    ['heading' => 'When a check fails', 'items' => [
                        'Note the failed component and time of the check. Check the affected workflow and its most recent successful run.',
                        'For a stalled import or background report, inspect its status before starting another attempt.',
                        'Escalate repeated failures to the administrator with the exact error and affected page.',
                    ]],
                ],
            ],
            'page.flags' => [
                'title' => 'Feature flags',
                'intro' => 'Turn in-progress features on or off without a deploy.',
                'steps' => ['Toggle a feature; it takes effect straight away.'],
            ],
            'page.profile' => [
                'title' => 'Your profile',
                'intro' => 'Your name, email, password and dashboard buddy.',
                'steps' => ['Change what you need and save.'],
                'sections' => [
                    ['heading' => 'Updating your account', 'items' => [
                        'Open your profile and review your name and email. Save changes when finished.',
                        'Change your dashboard buddy from the profile. Check the dashboard to confirm the selection.',
                    ]],
                ],
            ],
        ];
    }

    /**
     * Page or resource class => topic, or ['admin' => topic, 'streamer' => topic].
     *
     * @return array<class-string, string|array{admin?:string, streamer?:string}>
     */
    public static function pageMap(): array
    {
        return [
            Pages\DashboardImproved::class => ['admin' => 'page.admin-dashboard', 'streamer' => 'page.my-dashboard'],
            Pages\Shows::class => 'page.shows',
            Resources\ShowResource\Pages\ListShows::class => 'page.shows',
            Resources\ShowResource\Pages\EditShow::class => 'page.show',
            Resources\ShowResource\Pages\ViewShow::class => 'page.show',
            Resources\StreamerLogResource\Pages\ListStreamerLogEntries::class => ['admin' => 'page.inbox', 'streamer' => 'page.my-reports'],
            Resources\StreamerLogResource\Pages\EditStreamerLogEntry::class => 'page.report',
            Resources\StreamerLogResource\Pages\ViewStreamerLogEntry::class => 'page.report',
            Pages\EndOfStreamForm::class => 'page.end-of-stream',
            Pages\PayrollOverview::class => 'page.payroll',
            Resources\WeeklyPayoutBatchResource\Pages\ListWeeklyPayoutBatches::class => 'page.pay-runs',
            Resources\WeeklyPayoutBatchResource\Pages\ViewWeeklyPayoutBatch::class => 'page.pay-run',
            Resources\WeeklyPayoutBatchResource\Pages\CreateWeeklyPayoutBatch::class => 'page.new-pay-run',
            Pages\PaymentStructures::class => 'page.rates',
            Pages\PayrollSimulator::class => 'page.simulator',
            Pages\Businesses::class => 'page.businesses',
            Pages\TimeAttendance::class => 'page.time',
            Pages\Timekeeping::class => 'page.timekeeping',
            Pages\ProfitLoss::class => 'page.profit-loss',
            Pages\ReportsOverview::class => 'page.reports',
            Resources\StreamerResource::class => 'page.streamers',
            Resources\UserResource::class => 'page.users',
            Resources\InventoryItemResource\Pages\ListInventoryItems::class => 'page.inventory',
            Resources\InventoryItemResource\Pages\ViewInventoryItem::class => 'page.item',
            Resources\InventoryItemResource\Pages\EditInventoryItem::class => 'page.item',
            Resources\InventoryItemResource\Pages\ManageStock::class => 'page.item',
            Resources\InventoryLocationResource::class => 'page.locations',
            Resources\PalletResource::class => 'page.receiving',
            Pages\StockTransfer::class => 'page.transfer',
            Pages\InventoryCount::class => 'page.count',
            Pages\ImportInventorySheet::class => 'page.import-sheet',
            Pages\InventoryScanner::class => 'page.scanner',
            Resources\VendorResource::class => 'page.vendors',
            Pages\FulfillmentCenter::class => 'page.fulfillment',
            Pages\WhatnotLosses::class => 'page.whatnot-losses',
            Pages\NotificationSettings::class => 'page.notifications',
            Pages\AppSettings::class => 'page.settings',
            Pages\InventoryOverview::class => 'page.inventory-overview',
            Pages\InventoryCatalog::class => 'page.inventory-catalog',
            Pages\InventorySearch::class => 'page.inventory-search',
            Pages\InventoryActivity::class => 'page.inventory-activity',
            Resources\InventoryMovementResource::class => 'page.movements',
            Resources\InventoryStockResource::class => 'page.stock-levels',
            Pages\InventoryHealth::class => 'page.inventory-health',
            Pages\InventoryAge::class => 'page.inventory-age',
            Pages\InventoryReport::class => 'page.inventory-report',
            Pages\InventoryAnalytics::class => 'page.inventory-analytics',
            Pages\StockStatus::class => 'page.stock-status',
            Pages\InventoryVelocityAnalytics::class => 'page.velocity',
            Pages\InventoryValueDashboard::class => 'page.value-dashboard',
            Pages\ProductInsights::class => 'page.product-insights',
            Pages\InventoryReconciliation::class => 'page.reconciliation',
            Pages\DuplicateProductDetector::class => 'page.duplicates',
            Pages\BarcodePrinter::class => 'page.barcodes',
            Resources\ProductIdentityResource::class => 'page.product-codes',
            Pages\QuickAddStock::class => 'page.quick-add',
            Pages\QuickAddContainerScan::class => 'page.container-scan',
            Pages\InventoryImporter::class => 'page.importer',
            Pages\PalletReceivingHistory::class => 'page.receiving-history',
            Pages\PalletStatusDashboard::class => 'page.pallet-tracking',
            Pages\ReceivingSessionsHistory::class => 'page.receiving-sessions',
            Resources\ReceivingSessionResource::class => 'page.receiving-sessions',
            Pages\ArchivedPallets::class => 'page.archived-pallets',
            Pages\CostAdjustmentHistory::class => 'page.cost-history',
            Pages\ReceivingAnalytics::class => 'page.receiving-analytics',
            Pages\StreamsOverview::class => 'page.shows-overview',
            Pages\ShowStatusBoard::class => 'page.show-pipeline',
            Pages\ShowShipments::class => 'page.show-shipments',
            Pages\ShowDataAudit::class => 'page.show-audit',
            Pages\ShowFormatComparison::class => 'page.show-formats',
            Pages\NoShowCleanup::class => 'page.no-shows',
            Pages\WhatnotSheetCheck::class => 'page.sheet-check',
            Pages\WhatnotSyncPage::class => 'page.scraper',
            Pages\WhatnotScraperPage::class => 'page.scraper',
            Resources\ShowIngestionLogResource::class => 'page.ingestion-log',
            Resources\WhatnotChannelResource::class => 'page.channels',
            Pages\Reports::class => 'page.whatnot-performance',
            Pages\StreamerAnalytics::class => 'page.streamer-analytics',
            Pages\StreamerStatement::class => 'page.statement',
            Pages\ProfitSharePacket::class => 'page.packet',
            Resources\PayoutResource::class => 'page.payouts',
            Resources\StreamerLoanResource::class => 'page.loans',
            Resources\ShippingSurchargeResource::class => 'page.surcharges',
            Resources\LedgerResource::class => 'page.ledger',
            Pages\PayRunBackfill::class => 'page.backfill',
            Resources\DeductionRequestResource::class => 'page.deductions',
            Resources\MissingItemReportResource::class => 'page.missing-items',
            Resources\RoleResource::class => 'page.roles',
            Pages\NavigationManager::class => 'page.navigation',
            Pages\MyNotifications::class => 'page.my-notifications',
            Resources\ActivityLogResource::class => 'page.activity-log',
            Pages\EmailLog::class => 'page.email-log',
            Resources\FeedbackTicketResource::class => 'page.feedback',
            Pages\SystemHealth::class => 'page.system-health',
            Resources\FeatureFlagResource::class => 'page.flags',
            Pages\EditProfile::class => 'page.profile',
            \App\Filament\Auth\EditProfile::class => 'page.profile',
        ];
    }
}
