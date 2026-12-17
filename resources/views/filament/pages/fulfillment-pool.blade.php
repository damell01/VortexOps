<x-filament-panels::page>
<div class="vxf vx-pool" wire:poll.30s>
    <header class="vxf-head"><div><h1>Fulfillment</h1><p>{{ $this->isManager() ? 'Assign a ready show directly to a worker, or leave it available for anyone to claim.' : 'Select a ready show to start packing. No shift or manager assignment is required.' }}</p></div></header>
    <div class="vx-pool-toolbar">
        <div class="vxf-tabs vx-pool-tabs" role="tablist" aria-label="Packing status">
            @foreach(['ready'=>'Ready to Pack','mine'=>$this->isManager()?'Assigned Shows':'My Shows','upcoming'=>'Upcoming Assignments','completed'=>'Completed'] + ($this->isManager()?['issues'=>'Open Issues']:[]) as $key=>$label)
                <button type="button" role="tab" class="vxf-tab" wire:click="selectPoolTab('{{ $key }}')" aria-selected="{{ $poolTab===$key?'true':'false' }}">{{ $label }}</button>
            @endforeach
        </div>
        <div class="vx-pool-actions">
            <label class="sr-only" for="vx-pool-length">Job length</label>
            <select id="vx-pool-length" class="vxf-select vx-pool-length" wire:model.live="jobs"><option value="all">All jobs</option><option value="slow">Long jobs</option><option value="quick">Quick jobs</option></select>
            <input class="vxf-input vx-pool-search" type="search" wire:model.live.debounce.300ms="queueSearch" aria-label="Search shows" placeholder="Search shows…">
        </div>
    </div>
    @if($this->isManager())
        @include('filament.pages.partials.fulfillment-package-search')
    @endif
    @if($poolTab==='upcoming')
    <div class="vxf-card vx-pool-panel vxf-table-wrap">
        <table class="vxf-table vx-pool-table">
            <thead><tr><th>Show</th><th>Streamer / Channel</th><th>Scheduled time</th><th>Assigned worker</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($this->upcomingAssignments as $show)
                <tr wire:key="upcoming-{{ $show->id }}">
                    <td><strong>{{ $show->title }}</strong><small>#{{ $show->id }}</small></td>
                    <td data-label="Streamer / Channel">{{ $show->streamers->pluck('name')->join(', ') ?: 'Unassigned' }}<small>{{ $show->channel?->name }}</small></td>
                    <td data-label="Scheduled time">{{ $show->show_date?->format('M j, Y') }}<small>{{ $show->start_time?->format('g:i A') ?? 'Time TBD' }}</small></td>
                    <td data-label="Assigned worker">{{ $show->fulfillmentUsers->pluck('name')->join(', ') }}</td>
                    <td data-label="Status"><span class="vxf-pill">Waiting for show to end</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="vx-pool-empty"><strong>No upcoming assignments.</strong><span class="vxf-sub">Shows assigned before they air show up here.</span></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @else
    <div class="vxf-card vx-pool-panel vxf-table-wrap">
        <table class="vxf-table vx-pool-table">
            <thead><tr><th>Show</th><th>Streamer / Channel</th><th>Show ended</th><th>Orders / Shipments</th><th>Assigned to</th><th>Status / Time</th><th>Actions</th></tr></thead>
            <tbody>
            @forelse($this->poolRows as $run)
                @php $assigned=$run->show->fulfillmentUsers; @endphp
                @php $canPack=$this->isManager() || $assigned->contains('id',auth()->id()); @endphp
                <tr wire:key="pool-{{ $run->id }}" @class(['vxf-row--attention' => $run->open_flags_count])>
                    <td><strong>{{ $run->show->title }}</strong>@if($run->show->is_slow_pack)<small>Long job</small>@endif<small>#{{ $run->show_id }} · {{ $run->show->show_date?->format('M j, Y') }}</small></td>
                    <td data-label="Streamer / Channel">{{ $run->show->streamers->pluck('name')->join(', ') ?: 'Unassigned' }}<small>{{ $run->show->channel?->name }}</small></td>
                    <td data-label="Show ended">{{ $run->show->fulfillment_ended_at?->timezone(\App\Support\BusinessTime::zone())->format('M j, g:i A') ?? $run->show->end_time?->format('g:i A') ?? 'Not recorded' }}</td>
                    <td data-label="Orders / Shipments">{{ $run->order_count ?? 'Pending' }} / {{ $run->expected_packages ?? 'Pending' }}</td>
                    <td data-label="Assigned to">{{ ($poolTab==='completed'?$run->packers:$assigned)->pluck('name')->join(', ') ?: 'Available' }}</td>
                    <td data-label="Status / Time"><span class="vxf-pill vxf-pill--{{ $run->status }}">{{ \App\Models\FulfillmentRun::statusLabel($run->status) }}</span>
                    @if($run->started_at)<small>{{ intdiv($run->activeSeconds(),3600) }}h {{ intdiv($run->activeSeconds()%3600,60) }}m packing{{ $run->status==='ready'?' · previously started':'' }}</small>@endif
                    @if($run->open_flags_count)<small class="vx-pool-flags">{{ $run->open_flags_count }} open issues</small>@endif</td>
                    <td><div class="vx-pool-actions">
                    @if($run->status==='ready' && ($assigned->isEmpty() || $canPack))
                        <x-filament::button size="sm" wire:click="claimPoolRun({{ $run->id }})" wire:loading.attr="disabled">Start Packing</x-filament::button>
                    @endif
                    @if(in_array($run->status,['packing','paused']) && $canPack)
                        <x-filament::button size="sm" color="success" wire:click="finishPoolRun({{ $run->id }})" wire:confirm="Confirm all packing is finished?" wire:loading.attr="disabled">Finish Packing</x-filament::button>
                    @endif
                    @if(in_array($run->status,['ready','packing','paused']) && $canPack && $assigned->isNotEmpty())
                        <x-filament::button size="sm" color="gray" wire:click="releasePoolRun({{ $run->id }})" wire:confirm="Return this show to the shared pool?" wire:loading.attr="disabled">Return to Pool</x-filament::button>
                    @endif
                    @if($this->isManager() && $run->status==='ready')
                        <details><summary>{{ $assigned->isEmpty() ? 'Assign worker' : 'Change worker' }}</summary><select class="vxf-select" aria-label="Assign worker" wire:model="poolAssignees.{{ $run->id }}"><option value="">Choose worker</option>@foreach($this->teamOptions as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select><x-filament::button size="sm" wire:click="assignPoolRun({{ $run->id }})">Assign</x-filament::button></details>
                    @endif
                    @if($canPack && in_array($run->status,['packing','paused']))
                        <details><summary>Flag Issue</summary><textarea class="vxf-textarea" aria-label="Issue details" wire:model="poolIssues.{{ $run->id }}" placeholder="Describe the issue"></textarea><x-filament::button size="sm" color="danger" wire:click="flagPoolRun({{ $run->id }})">Report Issue</x-filament::button>@error('poolIssues.'.$run->id)<small>{{ $message }}</small>@enderror</details>
                    @endif
                    @if($this->isManager() && $run->status==='completed')
                        <a class="vxf-btn vxf-btn--sm" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab'=>'shows','signoff'=>$run->id]) }}" wire:navigate>Ready for sign-off</a>
                    @endif
                    @if($canPack || $poolTab==='completed')
                        <a class="vxf-linkbtn" href="{{ \App\Filament\Pages\FulfillmentStationBoard::getUrl(['run'=>$run->id]) }}" wire:navigate>Details</a>
                    @endif
                    </div></td>
                </tr>
            @empty
                <tr><td colspan="7" class="vx-pool-empty"><strong>No shows in this view.</strong><span class="vxf-sub">{{ $poolTab==='ready' ? 'Shows appear here once they end and are ready to pack.' : 'Try another tab or clear the search.' }}</span></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @endif
    @if($this->isManager())<p class="vx-pool-foot"><a class="vxf-linkbtn" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab'=>'issues']) }}" wire:navigate>Review issues and final sign-off</a></p>@endif
</div>
</x-filament-panels::page>
