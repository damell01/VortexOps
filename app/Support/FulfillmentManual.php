<?php

namespace App\Support;

class FulfillmentManual
{
    public static function title(): string { return 'Fulfillment Handbook'; }
    public static function subtitle(): string { return 'Choose a packing date, claim work, pack and hand it off for review.'; }

    public static function sections(): array
    {
        return [[
            'title' => 'Fulfillment workflow',
            'icon' => 'heroicon-o-truck',
            'blurb' => 'Packing readiness is separate from approval of the streamer payroll report.',
            'steps' => [
                [
                    'title' => 'Choose a packing day and a show',
                    'where' => 'Fulfillment → Ready to pack',
                    'screen' => \App\Filament\Pages\FulfillmentHome::class,
                    'body' => [
                        'The unassigned pool opens on the oldest show date with ready work. Use the picker, previous and next arrows, quick dates or All dates. When the selected date empties, the pool moves to a day with work.',
                        'Check the show title, date and available package or buyer count. Count coming means the source data has not established a count.',
                        'Select Take this show to claim an available card without starting the timer. On phones, swipe the cards; desktop uses a grid. My shows remains visible regardless of the picked date.',
                    ],
                    'shot' => 'ops-fulfillment-center.png',
                    'fields' => [
                        ['Show date', 'Filters ready, unassigned shows; not your assigned work.'],
                        ['Take this show', 'Claims the show without starting packing time.'],
                        ['My shows', 'Your assigned and active work. Upcoming assignments appear under Coming up.'],
                        ['My packing report', 'Your own packing history and statistics.'],
                    ],
                    'note' => 'Ended operational shows become ready when supported by order, shipment or report evidence, or a manual end marker. Historical and cancelled shows do not create new work.',
                ],
                [
                    'title' => 'Start, report, return or finish',
                    'where' => 'Fulfillment → My shows',
                    'screen' => \App\Filament\Pages\FulfillmentHome::class,
                    'body' => [
                        'Select Start packing when physically ready. Claiming alone does not start the timer.',
                        'Pack actual orders. Report a problem for missing or damaged items or other discrepancies. Per-order ticking is not required in the simple workflow.',
                        'Select Back to pool and confirm when someone else needs to take over. Recorded packing time stays with the show.',
                        'Select Done packing and confirm only once all physical work is finished. Recently packed indicates whether the work is waiting for sign-off or signed off.',
                    ],
                    'shot' => 'ops-packing-workstation.png',
                    'fields' => [
                        ['Start packing', 'Starts active packing time.'],
                        ['Report a problem', 'Describes a packing exception for review.'],
                        ['Back to pool', 'Releases the show and keeps recorded work.'],
                        ['Done packing', 'Records completion and stops packing time.'],
                    ],
                ],
                [
                    'title' => 'Assign, schedule and review (managers)',
                    'where' => 'Fulfillment → Being packed / Show schedule / Ready for sign-off',
                    'screen' => \App\Filament\Pages\FulfillmentHome::class,
                    'body' => [
                        'Assign to worker gives a ready show to a selected worker. Show schedule reserves upcoming shows; Find a package searches by buyer, order or tracking number.',
                        'Review the correct completed show under Ready for sign-off. Check show-specific packages, recorded work, worksheet and shipment evidence. If the source has no imported buyers, an apparent zero is not confirmation of zero shipments; check the physical worksheet and shipment evidence. Resolve open issues before final sign-off.',
                        'Sign-off records the manager review; it does not make a payroll payment.',
                    ],
                    'shot' => 'ops-fulfillment-center.png',
                    'fields' => [
                        ['Assign to worker', 'Gives ready work to a selected worker.'],
                        ['Show schedule', 'Upcoming show staffing.'],
                        ['Review & sign off', 'Open the selected completed show for review.'],
                    ],
                ],
            ],
        ]];
    }

    public static function troubleshooting(): array
    {
        return [
            ['A show is missing', 'Try All dates, check filters and My shows. If assigned but not ended, check Coming up. A manager can check readiness, channel scope, assignment and the packing cutoff.'],
            ['The timer has not started', 'Take this show only claims it. Press Start packing in My shows.'],
            ['A count is unknown', 'Count coming is not zero. Verify the physical worksheet and shipment evidence.'],
            ['Another worker needs to take over', 'Use Back to pool; recorded work is kept.'],
            ['Sign-off is unavailable', 'Only completed shows can be signed off; resolve open issues first.'],
        ];
    }

    public static function screenIndex(): array
    {
        return [
            ['Fulfillment', 'Date-filtered pool, assigned work, scheduling and review.', \App\Filament\Pages\FulfillmentHome::class],
            ['My packing report', 'Your packing statistics and recorded work.', \App\Filament\Pages\FulfillmentMyReport::class],
        ];
    }
}
