<table aria-label="{{ $title }}">
    <thead><tr><th>Show / streamer</th><th>Channel</th><th>Show date</th><th>Packages</th><th>Status</th>@if($manager)<th>Assigned worker</th>@endif<th>Action</th></tr></thead>
    <tbody x-ref="rail" x-on:scroll.passive="updateIndex()" @if($items->count()>1) class="pk-rail" @endif>
    @foreach($items as $item)
        @php
            $run = $item instanceof \App\Models\FulfillmentRun ? $item : null;
            $show = $run ? $run->show : $item;
            $mine = $kind !== 'open' && $show->fulfillmentUsers->contains('id', auth()->id());
            $state = $run?->status ?? ($show->fulfillment_ended_at ? 'done' : $show->scheduleStateAt(\App\Support\BusinessTime::local()));
            $label = match($state) {
                'ready'=>'Ready to pack', 'live'=>'Live now', 'upcoming'=>'Waiting for show to end',
                'packing'=>'Packing', 'paused'=>'Paused', default=>'Waiting for orders',
            };
            $editable = in_array($state,['ready','live','upcoming'],true);
        @endphp
        <tr wire:key="{{ $kind }}-{{ $show->id }}-{{ $state }}">
            <td><strong>{{ $show->title }}</strong>
                @if($show->is_slow_pack)<small>Long job</small>@endif
                <small>{{ $show->streamers->pluck('name')->join(', ') }}</small></td>
            <td>{{ $show->channel?->name ?? '—' }}</td>
            <td>{{ $show->show_date?->format('D, M j') }}<small>{{ $show->start_time?->format('g:i A') }}@if($show->end_time) – {{ $show->end_time->format('g:i A') }}@endif</small></td>
            <td>
                @if($kind==='packing' && $run->expected_packages)
                    {{ $run->completed_packages ?? 0 }} / {{ $run->expected_packages }}
                    <progress value="{{ $run->completed_packages ?? 0 }}" max="{{ $run->expected_packages }}" aria-label="Packages packed"></progress>
                @else
                    {{ $run?->expected_packages ?? '—' }} <span class="pk-mobile">packages</span>
                @endif
            </td>
            <td><span class="pk-status pk-{{ $state }}">{{ $label }}</span>@if($run?->open_flags_count)<small>{{ $run->open_flags_count }} open issues</small>@endif</td>
            @if($manager)
                <td>
                    @if($editable)
                        <select aria-label="Give to a worker · {{ $show->title }}" wire:key="worker-{{ $show->id }}-{{ $kind==='open' ? 0 : $show->fulfillmentUsers->pluck('id')->join('-') }}"
                            wire:change="assignCalendarShow({{ $show->id }}, $event.target.value || null)" wire:loading.attr="disabled">
                            <option value="">{{ $kind === 'open' ? 'Assign worker' : 'Return to pool' }}</option>
                            @if($kind !== 'open' && ($show->fulfillmentUsers->count() !== 1 || !isset($team[$show->fulfillmentUsers->first()?->id])))
                                <option selected disabled>{{ $show->fulfillmentUsers->pluck('name')->join(', ') }}</option>
                            @endif
                            @foreach($team as $id => $name)
                                <option value="{{ $id }}" @selected($kind !== 'open' && $show->fulfillmentUsers->count()===1 && $show->fulfillmentUsers->contains('id',$id))>{{ $name }}</option>
                            @endforeach
                        </select>
                    @else
                        {{ $show->fulfillmentUsers->pluck('name')->join(', ') }}
                    @endif
                </td>
            @endif
            <td>
                <div class="pk-actions">
                    @if($kind==='open')
                        <button class="pk-btn pk-primary" wire:click="{{ $run ? 'claimPoolRun' : 'claimScheduledShow' }}({{ $item->id }})" wire:loading.attr="disabled">Claim show</button>
                    @elseif($kind==='assigned' && $mine)
                        <button class="pk-btn pk-primary" wire:click="startPoolRun({{ $run->id }})" wire:loading.attr="disabled">Start packing</button>
                    @elseif($kind==='packing')
                        <a class="pk-btn pk-primary" href="{{ \App\Filament\Pages\FulfillmentStationBoard::getUrl(['run'=>$run->id]) }}">{{ $mine ? 'Resume packing' : 'View packing' }}</a>
                        @if($mine)
                            <button class="pk-btn" wire:click="finishPoolRun({{ $run->id }})" wire:confirm="Is everything for this show packed?" wire:loading.attr="disabled">Done packing</button>
                        @endif
                    @elseif($manager && $kind==='assigned')
                        <a class="pk-btn" href="{{ \App\Filament\Resources\FulfillmentResource::getUrl('view',['record'=>$show->id]) }}">Open show</a>
                    @endif
                    @if($kind!=='open' && $run && ($mine || ($manager && $kind==='packing')))
                        <button class="pk-btn" wire:click="releasePoolRun({{ $run->id }})" wire:confirm="Return this show to the pool? Recorded time is kept.">Back to pool</button>
                    @elseif(!$manager && $kind==='upcoming' && $editable)
                        <button class="pk-btn" wire:click="claimScheduledShow({{ $show->id }}, true)" wire:confirm="Release this assignment?">Back to pool</button>
                    @endif
                </div>
                @if($kind==='packing' && $mine)
                    <details><summary>Report a problem</summary>
                        <textarea aria-label="Describe the issue" wire:model="poolIssues.{{ $run->id }}"></textarea>
                        @error('poolIssues.'.$run->id)<small>{{ $message }}</small>@enderror
                        <button class="pk-btn" wire:click="flagPoolRun({{ $run->id }})">Send</button>
                    </details>
                @endif
            </td>
        </tr>
    @endforeach
    </tbody>
</table>
