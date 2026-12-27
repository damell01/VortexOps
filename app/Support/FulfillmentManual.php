<?php

namespace App\Support;

class FulfillmentManual
{
    public static function title(): string { return 'Fulfillment Handbook'; }
    public static function subtitle(): string { return 'Claim, pack and complete shows without station assignments.'; }

    public static function sections(): array
    {
        return [[
            'title' => 'Fulfillment workflow',
            'icon' => 'heroicon-o-truck',
            'blurb' => 'Each show has one assigned worker; managers can assign ready or scheduled shows.',
            'steps' => [
                [
                    'title' => 'Choose a show to pack',
                    'where' => 'Fulfillment → Ready to Pack / My Shows',
                    'screen' => \App\Filament\Pages\FulfillmentHome::class,
                    'body' => [
                        'Ready to Pack lists ended operational shows available for someone to claim. Show readiness is separate from approval of the streamer payroll report.',
                        'Select Assign to Me on an available show. Assigned shows and active packing work appear in My Shows. Claiming does not start the timer.',
                        'If a manager assigned you an upcoming show, it appears under Coming up in My Shows; when it is released, your existing assignment carries forward. Notifications follow your enabled preferences.',
                    ],
                    'shot' => 'ops-fulfillment-center.png',
                    'fields' => [
                        ['Ready to Pack', 'Unassigned shows ready for packing.'],
                        ['Assign to Me', 'Claims a ready show without starting packing time.'],
                        ['My Shows', 'Your assigned, active and upcoming work.'],
                        ['My Packing Report', 'Your own completed shows and packing statistics.'],
                    ],
                    'note' => 'The manager can assign a show instead. New unassigned shows before the configured packing date are excluded; prior assigned or returned work remains available.',
                ],
                [
                    'title' => 'Start, flag, return or finish',
                    'where' => 'My Shows → Details',
                    'screen' => \App\Filament\Pages\FulfillmentHome::class,
                    'body' => [
                        'Open the assigned show and select Start Packing when you are physically ready. The packing timer starts automatically.',
                        'Pack the physical orders. Buyer and label details can help when available, but you do not need to mark every individual order or item packed to finish the show.',
                        'Use Flag Issue to describe missing, damaged or otherwise problematic work. The issue stays visible for management review; do not hide it to finish a show.',
                        'Return to Pool if someone else needs to take over. Your recorded packing history is retained; the next worker claims and starts the show. Select Finish Packing only when physical packing is finished.',
                    ],
                    'shot' => 'ops-packing-workstation.png',
                    'fields' => [
                        ['Start Packing', 'Starts active packing time; assigned shows otherwise stay ready.'],
                        ['Flag Issue', 'Records an exception and asks management to review it.'],
                        ['Return to Pool', 'Makes the show available again while preserving recorded work.'],
                        ['Finish Packing', 'Records packing completion and stops the active timer.'],
                    ],
                    'note' => 'A manager can review completed shows, outstanding issues and worksheet counts before final sign-off and payroll handoff.',
                ],
                [
                    'title' => 'Schedule and review work (managers)',
                    'where' => 'Fulfillment → Show Schedule / Assigned Shows',
                    'screen' => \App\Filament\Pages\FulfillmentHome::class,
                    'body' => [
                        'In Show Schedule, drag a fulfillment worker onto an existing scheduled show or choose the worker using the assignment control. The show keeps its existing date and time.',
                        'Assign or reassign ready shows directly; remove a future reservation when coverage changes. Leave a completed, unassigned show in Ready to Pack for workers to claim.',
                        'After packing, choose the show you want to review in Sign-offs. Review any blocking issues and verified worksheet counts before completing the manager handoff.',
                    ],
                    'shot' => 'ops-fulfillment-manager-schedule.png',
                    'fields' => [
                        ['Show Schedule', 'Upcoming streams and staffing coverage.'],
                        ['Assigned Shows', 'Work already assigned to a fulfillment member.'],
                        ['Open Issues', 'Exceptions needing management attention.'],
                        ['Sign-offs', 'Select a finished show for review.'],
                    ],
                ],
            ],
        ]];
    }

    public static function troubleshooting(): array
    {
        return [
            ['A show is missing from my queue', 'Check Ready to Pack and My Shows. If it has not ended, it appears under Coming up when assigned. A manager can check show readiness, channel scope, assignment and the packing date cutoff.'],
            ['The timer has not started', 'Assign to Me only claims the show. Open My Shows and press Start Packing.'],
            ['I cannot finish or sign off a show', 'Check that packing has started. Report any exception and ask a manager to review blocking issues or missing worksheet verification.'],
            ['I need another worker to take over', 'Use Return to Pool; the work already recorded remains attached to the show.'],
        ];
    }

    public static function screenIndex(): array
    {
        return [
            ['Fulfillment', 'Ready to Pack, My Shows and manager assignment/scheduling.', \App\Filament\Pages\FulfillmentHome::class],
            ['My Packing Report', 'Your own packing statistics and recorded work.', \App\Filament\Pages\FulfillmentMyReport::class],
        ];
    }
}
