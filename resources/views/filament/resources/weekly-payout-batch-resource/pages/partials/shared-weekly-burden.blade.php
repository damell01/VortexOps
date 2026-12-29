@if(auth()->user()?->canSeeBusinessFinancials())
    @php($weeklyBurden = app(\App\Services\SharedWeeklyBurden::class)->summary($run))
    @if($weeklyBurden)
        @php($burdenMoney = fn ($cents) => '$'.number_format($cents / 100, 2))
        <section class="vxw-card" data-vx-shared-weekly-burden>
            <div class="vxw-card-head">
                <h3 class="vxw-h2">Shared weekly burden</h3>
                <span class="vxw-pill vxw-pill--accent">{{ $weeklyBurden['draft'] ? 'Draft allocation' : 'Recorded allocation' }}</span>
            </div>
            <div class="vxw-card-body">
                <p class="vxw-meta">{{ $weeklyBurden['month'] }} · scheduled payday {{ \Illuminate\Support\Carbon::parse($weeklyBurden['payday'])->format('M j') }}</p>
                <dl class="vxw-dl">
                    <div><dt>This weekly charge</dt><dd>{{ $burdenMoney($weeklyBurden['current_cents']) }}</dd></div>
                    <div><dt>Separate payroll allowance</dt><dd>{{ $burdenMoney($weeklyBurden['current_cents']) }}</dd></div>
                    <div><dt>Finalized this month ({{ $weeklyBurden['finalized_weeks'] }} weeks)</dt><dd>{{ $burdenMoney($weeklyBurden['finalized_cents']) }}</dd></div>
                    <div><dt>Allocated including drafts ({{ $weeklyBurden['allocated_weeks'] }} of {{ $weeklyBurden['max_weeks'] }})</dt><dd>{{ $burdenMoney($weeklyBurden['allocated_cents']) }}</dd></div>
                    <div><dt>Remaining cap ({{ $weeklyBurden['remaining_weeks'] }} weeks)</dt><dd>{{ $burdenMoney($weeklyBurden['remaining_cents']) }}</dd></div>
                    @if(!$weeklyBurden['remaining_weeks'] || !$weeklyBurden['remaining_cents'])
                        <div><dt>Monthly cap reached</dt><dd>Yes</dd></div>
                    @endif
                </dl>
                <p class="vxw-meta mt-2">The first eligible show deducts the weekly burden before calculating profit share. An equal allowance is recorded on this wages/combined run, not added again on a separate profit-share run. Draft amounts are not confirmed bank payments.</p>
            </div>
        </section>
    @endif
@endif
