{{--
    Who can see it: shared by New folder, Upload and Access.
    Binds to pickMode, pickRoles, pickUsers and pickAddUser on the page. The
    server checks the choice again; this only collects it.
--}}
@php
    $levels = \App\FileHub\FileHubService::LEVELS;
    $atTop = $modalData['atTop'] ?? true;
    $people = $modalData['people'] ?? collect();
    $roles = $modalData['roles'] ?? collect();
    $modes = array_filter([
        'inherit' => $atTop ? null : ['Same as '.($modalData['inheritName'] ?? 'its folder'), 'Follows that folder, now and when it changes.'],
        'admins' => ['Only admins', 'Admins can see and manage it. Nobody else.'],
        'custom' => ['Choose roles and people', 'Pick who can see it and what they can do.'],
    ]);
@endphp
<fieldset class="vxfh-picker">
    <legend>Who can see it</legend>
    <div class="vxfh-choice vxfh-choice--{{ count($modes) }}" role="radiogroup" aria-label="Who can see it">
        @foreach ($modes as $mode => [$title, $hint])
            <button type="button" role="radio" @class(['is-on' => $pickMode === $mode]) wire:click="setPickMode('{{ $mode }}')" aria-checked="{{ $pickMode === $mode ? 'true' : 'false' }}"><span><b>{{ $title }}</b><small>{{ $hint }}</small></span></button>
        @endforeach
    </div>

    @if ($pickMode === 'inherit' && ! $atTop)
        <p class="vxfh-pick-summary">{{ $modalData['inheritSummary'] ?: 'Only admins.' }}</p>
    @elseif ($pickMode === 'custom')
        <div class="vxfh-pick-list" role="group" aria-label="Roles">
            @foreach ($roles as $role)
                @php $label = \App\FileHub\FileHubRoles::label($role->name); @endphp
                <div class="vxfh-pick-row" wire:key="pr-{{ $role->id }}">
                    <span class="vxfh-pick-who"><span class="vxfh-pick-badge">{!! svg('heroicon-o-user-group')->toHtml() !!}</span>{{ $label }}</span>
                    <select wire:model.live="pickRoles.{{ $role->id }}" aria-label="Access for {{ $label }}">
                        <option value="">No access</option>
                        @foreach ($levels as $level => $levelLabel)<option value="{{ $level }}">{{ $levelLabel }}</option>@endforeach
                    </select>
                </div>
            @endforeach
        </div>

        <div class="vxfh-pick-list" role="group" aria-label="People">
            @foreach ($pickUsers as $userId => $level)
                @php $person = $people[(int) $userId] ?? null; @endphp
                @continue(! $person)
                <div class="vxfh-pick-row" wire:key="pu-{{ $userId }}">
                    <span class="vxfh-pick-who"><span class="vxfh-avatar">{{ \Illuminate\Support\Str::of($person->name)->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->join('') }}</span>{{ $person->name }}</span>
                    <select wire:model.live="pickUsers.{{ $userId }}" aria-label="Access for {{ $person->name }}">
                        @foreach ($levels as $lv => $levelLabel)<option value="{{ $lv }}">{{ $levelLabel }}</option>@endforeach
                    </select>
                    <button type="button" class="vxfh-icon-btn" wire:click="removePickUser({{ (int) $userId }})" aria-label="Remove {{ $person->name }}" title="Remove">{!! svg('heroicon-o-x-mark')->toHtml() !!}</button>
                </div>
            @endforeach
            @php $addable = $people->reject(fn ($p) => array_key_exists($p->id, $pickUsers)); @endphp
            @if ($addable->isNotEmpty())
                <label class="vxfh-pick-add">
                    <span class="sr-only">Add a person</span>
                    <select wire:model.live="pickAddUser" aria-label="Add a person">
                        <option value="">+ Add a person…</option>
                        @foreach ($addable as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach
                    </select>
                </label>
            @endif
        </div>
        <p class="vxfh-note">The owner and whoever adds it can always open it. People named here get access even if their role doesn't.</p>
    @endif
</fieldset>
