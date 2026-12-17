<x-filament-panels::page>
<style>
.vx-pool{display:grid;gap:14px;min-width:0}.vx-pool h1{font-size:24px;font-weight:750}.vx-pool p{font-size:13px;color:var(--gray-500,#64748b)}.vx-pool-toolbar,.vx-pool-tabs,.vx-pool-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.vx-pool-toolbar{justify-content:space-between}.vx-pool-tabs button{padding:9px 14px;border:1px solid #dcd5e8;border-radius:8px;font-size:13px;font-weight:600}.vx-pool-tabs button[aria-pressed=true]{background:#6931b6;color:white;border-color:#6931b6}.vx-pool-panel{border:1px solid #dcd5e8;border-radius:12px;background:white;overflow:hidden}.dark .vx-pool-panel{background:#211b2c;border-color:#423951}.vx-pool-table{width:100%;border-collapse:collapse;font-size:13px}.vx-pool-table th,.vx-pool-table td{padding:12px 10px;text-align:left;border-bottom:1px solid #a99abb30;vertical-align:middle}.vx-pool-table th{background:#eee8f8;color:#35254c;font-size:11px;white-space:nowrap}.dark .vx-pool-table th{background:#392958;color:white}.vx-pool-table small{display:block;color:#77718a}.dark .vx-pool-table small{color:#c6bbd8}.vx-pool-status{display:inline-block;background:#eee8f8;color:#6229a5;border-radius:20px;padding:4px 8px;white-space:nowrap;font-size:11px;font-weight:600}.vx-pool-search,.vx-pool select,.vx-pool textarea{border:1px solid #a99abb88;border-radius:7px;padding:8px;background:transparent;font-size:13px}.vx-pool details summary{cursor:pointer;font-size:12px;font-weight:600}.vx-pool details textarea{width:100%;min-width:150px;display:block;margin:6px 0}.vx-pool-empty{padding:32px;text-align:center}.vx-pool a{color:#7934bd;text-decoration:underline}.dark .vx-pool a{color:#c4a0ff}.vx-pool-scroll{overflow:auto}.vx-pool-actions{min-width:170px}.vx-pool-actions button{white-space:nowrap}@media(max-width:767px){.vx-pool-table,.vx-pool-table tbody{display:block}.vx-pool-table thead{display:none}.vx-pool-table tr{display:grid;grid-template-columns:1fr 1fr;padding:12px;border-bottom:1px solid #a99abb55}.vx-pool-table td{display:block;border:0;padding:5px}.vx-pool-table td:first-child,.vx-pool-table td:last-child{grid-column:1/-1}.vx-pool-table td:before{content:attr(data-label);display:block;font-size:10px;font-weight:600;color:#77718a}.vx-pool-table td:first-child:before,.vx-pool-table td:last-child:before{display:none}.vx-pool-tabs button{min-height:44px}}
</style>
<div class="vx-pool" wire:poll.30s>
    <div><h1>Fulfillment</h1><p>{{ $this->isManager() ? 'Assign a ready show directly to a worker, or leave it available for anyone to claim.' : 'Select a ready show to start packing. No shift or manager assignment is required.' }}</p></div>
    <div class="vx-pool-toolbar">
        <div class="vx-pool-tabs" role="group" aria-label="Packing status">
            @foreach(['ready'=>'Ready to Pack','mine'=>$this->isManager()?'Assigned Shows':'My Shows','upcoming'=>'Upcoming Assignments','completed'=>'Completed'] + ($this->isManager()?['issues'=>'Open Issues']:[]) as $key=>$label)
                <button type="button" wire:click="selectPoolTab('{{ $key }}')" aria-pressed="{{ $poolTab===$key?'true':'false' }}">{{ $label }}</button>
            @endforeach
        </div>
        <div class="vx-pool-actions">
            <label class="sr-only" for="vx-pool-length">Job length</label>
            <select id="vx-pool-length" wire:model.live="jobs"><option value="all">All jobs</option><option value="slow">Long jobs</option><option value="quick">Quick jobs</option></select>
            <input class="vx-pool-search" type="search" wire:model.live.debounce.300ms="queueSearch" aria-label="Search shows" placeholder="Search shows…">
        </div>
    </div>
    @if($this->isManager())
        @include('filament.pages.partials.fulfillment-package-search')
    @endif
    @if($poolTab==='upcoming')
    <div class="vx-pool-panel vx-pool-scroll">
        <table class="vx-pool-table">
            <thead><tr><th>Show</th><th>Streamer / Channel</th><th>Scheduled time</th><th>Assigned worker</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($this->upcomingAssignments as $show)
                <tr wire:key="upcoming-{{ $show->id }}">
                    <td><strong>{{ $show->title }}</strong><small>#{{ $show->id }}</small></td>
                    <td data-label="Streamer / Channel">{{ $show->streamers->pluck('name')->join(', ') ?: 'Unassigned' }}<small>{{ $show->channel?->name }}</small></td>
                    <td data-label="Scheduled time">{{ $show->show_date?->format('M j, Y') }}<small>{{ $show->start_time?->format('g:i A') ?? 'Time TBD' }}</small></td>
                    <td data-label="Assigned worker">{{ $show->fulfillmentUsers->pluck('name')->join(', ') }}</td>
                    <td data-label="Status"><span class="vx-pool-status">Waiting for show to end</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="vx-pool-empty">No upcoming assignments.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @else
    <div class="vx-pool-panel vx-pool-scroll">
        <table class="vx-pool-table">
            <thead><tr><th>Show</th><th>Streamer / Channel</th><th>Show ended</th><th>Orders / Shipments</th><th>Assigned to</th><th>Status / Time</th><th>Actions</th></tr></thead>
            <tbody>
            @forelse($this->poolRows as $run)
                @php $assigned=$run->show->fulfillmentUsers; @endphp
                @php $canPack=$this->isManager() || $assigned->contains('id',auth()->id()); @endphp
                <tr wire:key="pool-{{ $run->id }}">
                    <td><strong>{{ $run->show->title }}</strong>@if($run->show->is_slow_pack)<small>Long job</small>@endif<small>#{{ $run->show_id }} · {{ $run->show->show_date?->format('M j, Y') }}</small></td>
                    <td data-label="Streamer / Channel">{{ $run->show->streamers->pluck('name')->join(', ') ?: 'Unassigned' }}<small>{{ $run->show->channel?->name }}</small></td>
                    <td data-label="Show ended">{{ $run->show->fulfillment_ended_at?->timezone(\App\Support\BusinessTime::zone())->format('M j, g:i A') ?? $run->show->end_time?->format('g:i A') ?? 'Not recorded' }}</td>
                    <td data-label="Orders / Shipments">{{ $run->order_count ?? 'Pending' }} / {{ $run->expected_packages ?? 'Pending' }}</td>
                    <td data-label="Assigned to">{{ ($poolTab==='completed'?$run->packers:$assigned)->pluck('name')->join(', ') ?: 'Available' }}</td>
                    <td data-label="Status / Time"><span class="vx-pool-status">{{ \App\Models\FulfillmentRun::statusLabel($run->status) }}</span>
                    @if($run->started_at)<small>{{ intdiv($run->activeSeconds(),3600) }}h {{ intdiv($run->activeSeconds()%3600,60) }}m packing{{ $run->status==='ready'?' · previously started':'' }}</small>@endif
                    @if($run->open_flags_count)<small>{{ $run->open_flags_count }} open issues</small>@endif</td>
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
                        <details><summary>{{ $assigned->isEmpty() ? 'Assign worker' : 'Change worker' }}</summary><select aria-label="Assign worker" wire:model="poolAssignees.{{ $run->id }}"><option value="">Choose worker</option>@foreach($this->teamOptions as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select><x-filament::button size="sm" wire:click="assignPoolRun({{ $run->id }})">Assign</x-filament::button></details>
                    @endif
                    @if($canPack && in_array($run->status,['packing','paused']))
                        <details><summary>Flag Issue</summary><textarea aria-label="Issue details" wire:model="poolIssues.{{ $run->id }}" placeholder="Describe the issue"></textarea><x-filament::button size="sm" color="danger" wire:click="flagPoolRun({{ $run->id }})">Report Issue</x-filament::button>@error('poolIssues.'.$run->id)<small>{{ $message }}</small>@enderror</details>
                    @endif
                    @if($this->isManager() && $run->status==='completed')
                        <a href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab'=>'shows','signoff'=>$run->id]) }}" wire:navigate>Ready for sign-off</a>
                    @endif
                    @if($canPack || $poolTab==='completed')
                        <a href="{{ \App\Filament\Pages\FulfillmentStationBoard::getUrl(['run'=>$run->id]) }}" wire:navigate>Details</a>
                    @endif
                    </div></td>
                </tr>
            @empty
                <tr><td colspan="7" class="vx-pool-empty">No shows in this view.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @endif
    @if($this->isManager())<p><a href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab'=>'issues']) }}" wire:navigate>Review issues and final sign-off</a></p>@endif
</div>
</x-filament-panels::page>
