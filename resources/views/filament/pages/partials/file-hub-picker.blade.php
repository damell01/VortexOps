{{--
    Who can see it: shared by New folder, Upload and Access.
    Binds to pickMode, pickRoles and pickUsers on the page. The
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
        <div x-data="{ search: '', roleFilter: '', selectedOnly: false, chosen: $wire.entangle('pickUsers'), setPerson(id, level) { const next = {...this.chosen}; if (level) next[id] = level; else delete next[id]; this.chosen = next; } }" class="vxfh-access-grid">
            <section aria-labelledby="vxfh-role-heading">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <h3 id="vxfh-role-heading" class="text-sm font-semibold">Roles</h3>
                    <small class="vxfh-note">Applies to everyone in the role</small>
                </div>
                <div class="vxfh-pick-list" role="group" aria-label="Roles">
                    @foreach ($roles as $role)
                        @php
                            $label = \App\FileHub\FileHubRoles::label($role->name);
                            $members = $modalData['roleMembers']->get($role->id, collect());
                        @endphp
                        <div wire:key="pr-{{ $role->id }}" class="border-b border-gray-200 dark:border-gray-700 last:border-0">
                            <div class="vxfh-pick-row">
                                <span class="vxfh-pick-who">
                                    <span class="vxfh-pick-badge">{!! svg('heroicon-o-user-group')->toHtml() !!}</span>
                                    <span>{{ $label }} <small class="block text-gray-500 dark:text-gray-400">{{ $members->count() }} {{ \Illuminate\Support\Str::plural('person', $members->count()) }}</small></span>
                                </span>
                                <select wire:model="pickRoles.{{ $role->id }}" aria-label="Access for {{ $label }}">
                                    <option value="">No role access</option>
                                    @foreach ($levels as $level => $levelLabel)<option value="{{ $level }}">{{ $levelLabel }}</option>@endforeach
                                </select>
                            </div>
                            <details class="px-3 pb-2 text-sm">
                                <summary class="cursor-pointer text-primary-600 dark:text-primary-400">View members</summary>
                                @if ($members->isNotEmpty())
                                    <ul class="mt-2 flex flex-wrap gap-1.5">
                                        @foreach ($members as $person)
                                            <li class="rounded-md bg-gray-100 dark:bg-gray-800 px-2 py-1 text-xs">{{ $person->name }}</li>
                                        @endforeach
                                    </ul>
                                    <button type="button" class="vxfh-link mt-2" x-on:click="roleFilter = '{{ $role->id }}'; selectedOnly = false; search = ''; $refs.peopleSearch.focus()">Choose specific members</button>
                                @else
                                    <p class="vxfh-note mt-2">No eligible members.</p>
                                @endif
                            </details>
                        </div>
                    @endforeach
                </div>
            </section>

            <section aria-labelledby="vxfh-person-heading">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <h3 id="vxfh-person-heading" class="text-sm font-semibold">Individual people</h3>
                    <span class="text-xs font-medium text-primary-600 dark:text-primary-400" aria-live="polite" x-text="Object.values(chosen || {}).filter(Boolean).length + ' selected'"></span>
                </div>
                <div class="vxfh-access-toolbar flex flex-wrap items-center gap-2 mb-2">
                    <input type="search" x-model="search" x-ref="peopleSearch" placeholder="Search people…" aria-label="Search people" class="flex-1 min-w-0">
                    <select x-model="roleFilter" aria-label="Filter people by role">
                        <option value="">All roles</option>
                        @foreach ($roles as $role)<option value="{{ $role->id }}">{{ \App\FileHub\FileHubRoles::label($role->name) }}</option>@endforeach
                    </select>
                    <label class="flex items-center gap-2 text-xs whitespace-nowrap"><input type="checkbox" x-model="selectedOnly"> Selected only</label>
                </div>
                <div class="vxfh-pick-list" role="group" aria-label="Individual people">
                    @forelse ($people as $person)
                        @php
                            $personRoles = $person->roles->map(fn ($r) => \App\FileHub\FileHubRoles::label($r->name))->join(', ');
                            $roleKeys = '|'.$person->roles->pluck('id')->join('|').'|';
                        @endphp
                        <div class="vxfh-pick-row border-b border-gray-200 dark:border-gray-700 last:border-0" wire:key="pu-{{ $person->id }}"
                             data-search="{{ mb_strtolower($person->name.' '.$personRoles) }}" data-roles="{{ $roleKeys }}"
                             x-show="(!selectedOnly || !!chosen[{{ $person->id }}]) && (!roleFilter || $el.dataset.roles.includes('|' + roleFilter + '|')) && $el.dataset.search.includes(search.trim().toLowerCase())">
                            <label class="vxfh-pick-who flex items-center gap-2 cursor-pointer min-w-0">
                                <input type="checkbox" :checked="!!chosen[{{ $person->id }}]" x-on:change="setPerson({{ $person->id }}, $event.target.checked ? 'view' : '')" aria-label="Grant individual access to {{ $person->name }}">
                                <span class="vxfh-avatar">{{ \Illuminate\Support\Str::of($person->name)->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->join('') }}</span>
                                <span class="min-w-0">{{ $person->name }}<small class="block text-gray-500 dark:text-gray-400">{{ $personRoles }}</small></span>
                            </label>
                            <select :value="chosen[{{ $person->id }}] || ''" x-on:change="setPerson({{ $person->id }}, $event.target.value)" aria-label="Individual access for {{ $person->name }}">
                                <option value="">No individual access</option>
                                @foreach ($levels as $lv => $levelLabel)<option value="{{ $lv }}">{{ $levelLabel }}</option>@endforeach
                            </select>
                        </div>
                    @empty
                        <p class="vxfh-note p-3">No eligible people.</p>
                    @endforelse
                </div>
                <p class="vxfh-note mt-2">Check multiple people to grant view access, or choose a different level for each. Individual grants add to role access.</p>
            </section>
        </div>
        <p class="vxfh-note">The owner and whoever adds it can always open it. People named here get access even if their role doesn't.</p>
    @endif
</fieldset>
