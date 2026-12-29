{{--
    Who can see it: shared by New folder, Upload and Access.
    Binds to pickMode, pickRoles and pickUsers on the page (pickRoles and
    pickUsers are entangled, so nothing is sent until the form is saved). The
    server checks the choice again; this only collects it.

    Layout: roles on the left (pick one to see everyone in it), that role's
    people on the right with checkboxes, Select all and a level for each, and
    a summary of every grant at the bottom, all saved together.
--}}
@php
    $levels = \App\FileHub\FileHubService::LEVELS;
    $atTop = $modalData['atTop'] ?? true;
    $people = $modalData['people'] ?? collect();
    $roles = $modalData['roles'] ?? collect();
    $roleMembers = $modalData['roleMembers'] ?? collect();
    $modes = array_filter([
        'inherit' => $atTop ? null : ['Same as '.($modalData['inheritName'] ?? 'its folder'), 'Follows that folder, now and when it changes.'],
        'admins' => ['Only admins', 'Admins can see and manage it. Nobody else.'],
        'everyone' => ['Everyone', 'View only for all current roles, including future members.'],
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
    @elseif ($pickMode === 'everyone')
        <p class="vxfh-pick-summary">This replaces custom permissions. The owner and super admins keep full access.</p>
    @elseif ($pickMode === 'custom')
        @php
            $roleInfo = $roles->mapWithKeys(fn ($role) => [$role->id => [
                'label' => \App\FileHub\FileHubRoles::label($role->name),
                'count' => $roleMembers->get($role->id, collect())->count(),
            ]]);
            $personInfo = $people->mapWithKeys(fn ($person) => [$person->id => [
                'name' => $person->name,
                'roles' => $person->roles->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
                'search' => mb_strtolower($person->name.' '.$person->roles->map(fn ($r) => \App\FileHub\FileHubRoles::label($r->name))->join(' ')),
            ]]);
        @endphp
        <div class="vxfh-share"
             x-data="{
                chosen: $wire.entangle('pickUsers'),
                roles: $wire.entangle('pickRoles'),
                active: '',
                pane: 'roles',
                roleSearch: '',
                search: '',
                selectedOnly: false,
                roleInfo: @js($roleInfo),
                people: @js($personInfo),
                levels: @js($levels),
                order: ['view', 'download', 'upload', 'manage'],
                level(id) { return (this.chosen || {})[id] || '' },
                roleLevel(id) { return (this.roles || {})[id] || '' },
                setPerson(id, level) { const next = { ...(this.chosen || {}) }; if (level) next[id] = level; else delete next[id]; this.chosen = next; },
                setRole(id, level) { this.roles = { ...(this.roles || {}), [id]: level || '' }; },
                shown(id) {
                    const p = this.people[id];
                    if (!p) return false;
                    if (this.active && !p.roles.includes(String(this.active))) return false;
                    if (this.selectedOnly && !this.level(id)) return false;
                    return p.search.includes(this.search.trim().toLowerCase());
                },
                visibleIds() { return Object.keys(this.people).filter((id) => this.shown(id)) },
                checkedCount() { return this.visibleIds().filter((id) => this.level(id)).length },
                allChecked() { const ids = this.visibleIds(); return ids.length > 0 && ids.every((id) => this.level(id)) },
                toggleAll() {
                    const ids = this.visibleIds();
                    const next = { ...(this.chosen || {}) };
                    if (this.allChecked()) ids.forEach((id) => delete next[id]);
                    else ids.forEach((id) => { if (!next[id]) next[id] = 'view' });
                    this.chosen = next;
                },
                setChecked(level) {
                    if (!level) return;
                    const next = { ...(this.chosen || {}) };
                    this.visibleIds().forEach((id) => { if (next[id]) next[id] = level });
                    this.chosen = next;
                },
                fromRole(id) {
                    const p = this.people[id];
                    let best = -1, from = '';
                    (p?.roles || []).forEach((r) => { const i = this.order.indexOf(this.roleLevel(r)); if (i > best) { best = i; from = this.roleInfo[r]?.label || '' } });
                    return best < 0 ? '' : this.levels[this.order[best]] + ' through ' + from;
                },
                roleShown(id) { return (this.roleInfo[id]?.label || '').toLowerCase().includes(this.roleSearch.trim().toLowerCase()) },
                pickedPeople() { return Object.entries(this.chosen || {}).filter(([id, l]) => l && this.people[id]).map(([id, l]) => ({ id, name: this.people[id].name, level: this.levels[l] || l })) },
                pickedRoles() { return Object.entries(this.roles || {}).filter(([id, l]) => l && this.roleInfo[id]).map(([id, l]) => ({ id, name: this.roleInfo[id].label, level: this.levels[l] || l })) },
                open(id) { this.active = id ? String(id) : ''; this.search = ''; this.selectedOnly = false; },
             }">
            <div class="vxfh-mobile-grants" data-native-select>
                <div class="vxfh-switch-pane">
                    <button type="button" :aria-pressed="pane === 'roles'" x-on:click="pane = 'roles'">Roles</button>
                    <button type="button" :aria-pressed="pane === 'people'" x-on:click="pane = 'people'; open('')">People</button>
                </div>
                <div x-show="pane === 'roles'">
                    @foreach ($roleInfo as $roleId => $info)
                        <label>{{ $info['label'] }}
                            <select :value="roleLevel({{ $roleId }})" x-on:change="setRole({{ $roleId }}, $event.target.value)">
                                <option value="">No access</option>
                                @foreach ($levels as $level => $levelLabel)<option value="{{ $level }}">{{ $levelLabel }}</option>@endforeach
                            </select>
                        </label>
                    @endforeach
                    <p x-text="pickedRoles().length === 1 ? '1 role has access' : pickedRoles().length + ' roles have access'"></p>
                </div>
            </div>
            <div class="vxfh-share-grid" :class="{ 'vxfh-show-people': pane === 'people' }">
                {{-- Roles: pick one to see everyone in it. --}}
                <section class="vxfh-share-roles" aria-labelledby="vxfh-role-heading">
                    <h3 id="vxfh-role-heading">Roles</h3>
                    <label class="vxfh-share-search">
                        {!! svg('heroicon-o-magnifying-glass')->toHtml() !!}
                        <input type="search" x-model="roleSearch" placeholder="Search roles…" aria-label="Search roles">
                    </label>
                    <div class="vxfh-share-rolelist" role="group" aria-label="Roles">
                        <button type="button" class="vxfh-share-role" :class="{ 'is-active': active === '' }" :aria-pressed="active === '' ? 'true' : 'false'" x-on:click="open('')">
                            <span><b>Everyone</b><small>Every person who can be given access</small></span>
                            <span class="vxfh-share-count" title="People">{!! svg('heroicon-o-users')->toHtml() !!}{{ $people->count() }}</span>
                        </button>
                        @foreach ($roleInfo as $roleId => $info)
                            <button type="button" class="vxfh-share-role" wire:key="pr-{{ $roleId }}" x-show="roleShown({{ $roleId }})"
                                    :class="{ 'is-active': active === '{{ $roleId }}', 'has-access': !!roleLevel({{ $roleId }}) }" :aria-pressed="active === '{{ $roleId }}' ? 'true' : 'false'"
                                    x-on:click="open({{ $roleId }})" aria-label="{{ $info['label'] }}: show its {{ $info['count'] }} {{ \Illuminate\Support\Str::plural('person', $info['count']) }}">
                                <span><b>{{ $info['label'] }}</b><small x-text="roleLevel({{ $roleId }}) ? levels[roleLevel({{ $roleId }})] + ' (whole role)' : 'No role access'">No role access</small></span>
                                <span class="vxfh-share-count" title="People in this role">{!! svg('heroicon-o-users')->toHtml() !!}{{ $info['count'] }}</span>
                            </button>
                        @endforeach
                    </div>
                </section>

                {{-- People in the open role (or everyone), each with a checkbox and a level. --}}
                <section class="vxfh-share-people" aria-labelledby="vxfh-person-heading">
                    <h3 id="vxfh-person-heading" x-text="active ? roleInfo[active].label + ' members' : 'Everyone'">Everyone</h3>
                    <label class="vxfh-share-search">
                        {!! svg('heroicon-o-magnifying-glass')->toHtml() !!}
                        <input type="search" x-model="search" placeholder="Find a person…" aria-label="Find a person">
                    </label>

                    <div class="vxfh-share-bar">
                        <label class="vxfh-share-all">
                            <input type="checkbox" :checked="allChecked()" x-effect="$el.indeterminate = checkedCount() > 0 && !allChecked()" x-on:change="toggleAll()" :disabled="visibleIds().length === 0" aria-label="Select everyone in this list">
                            <span><b>Select all</b><small x-text="checkedCount() + ' of ' + visibleIds().length + ' selected'"></small></span>
                        </label>
                        <label class="vxfh-share-field" x-show="active" x-cloak>
                            <span>Whole role access</span>
                            <select :value="roleLevel(active)" x-on:change="setRole(active, $event.target.value)" aria-label="Access for everyone in this role">
                                <option value="">No role access</option>
                                @foreach ($levels as $level => $levelLabel)<option value="{{ $level }}">{{ $levelLabel }}</option>@endforeach
                            </select>
                        </label>
                        <label class="vxfh-share-field" x-show="checkedCount() > 1" x-cloak>
                            <span>Set selected to</span>
                            <select x-on:change="setChecked($event.target.value); $event.target.value = ''" aria-label="Set the level for everyone selected in this list">
                                <option value="">Choose a level…</option>
                                @foreach ($levels as $level => $levelLabel)<option value="{{ $level }}">{{ $levelLabel }}</option>@endforeach
                            </select>
                        </label>
                        <label class="vxfh-share-only"><input type="checkbox" x-model="selectedOnly"> Selected only</label>
                    </div>

                    <div class="vxfh-share-list" role="group" aria-label="People">
                        @forelse ($people as $person)
                            @php $personRoles = $person->roles->map(fn ($r) => \App\FileHub\FileHubRoles::label($r->name))->join(', '); @endphp
                            <div class="vxfh-share-person" wire:key="pu-{{ $person->id }}" x-show="shown({{ $person->id }})" :class="{ 'is-on': !!level({{ $person->id }}) }">
                                <label class="vxfh-share-who">
                                    <input type="checkbox" :checked="!!level({{ $person->id }})" x-on:change="setPerson({{ $person->id }}, $event.target.checked ? 'view' : '')" aria-label="Give {{ $person->name }} individual access">
                                    <span class="vxfh-avatar">{{ \Illuminate\Support\Str::of($person->name)->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->join('') }}</span>
                                    <span class="vxfh-share-name"><b>{{ $person->name }}</b><small>{{ $personRoles }}<span x-show="fromRole({{ $person->id }})" x-text="' · ' + fromRole({{ $person->id }})"></span></small></span>
                                </label>
                                <select :value="level({{ $person->id }})" x-on:change="setPerson({{ $person->id }}, $event.target.value)" aria-label="Individual access for {{ $person->name }}">
                                    <option value="">No individual access</option>
                                    @foreach ($levels as $lv => $levelLabel)<option value="{{ $lv }}">{{ $levelLabel }}</option>@endforeach
                                </select>
                            </div>
                        @empty
                            <p class="vxfh-note">Nobody can be given access yet.</p>
                        @endforelse
                        <p class="vxfh-note vxfh-share-none" x-show="visibleIds().length === 0" x-cloak>Nobody here matches.</p>
                    </div>
                </section>
            </div>

            {{-- Everything that will be saved, in one place. --}}
            <div class="vxfh-share-summary" aria-live="polite">
                <b x-text="pickedPeople().length === 1 ? '1 person chosen' : pickedPeople().length + ' people chosen'"></b>
                <template x-for="r in pickedRoles()" :key="'r' + r.id">
                    <span class="vxfh-share-chip is-role">{!! svg('heroicon-o-user-group')->toHtml() !!}<span x-text="r.name + ' (role): ' + r.level"></span><button type="button" x-on:click="setRole(r.id, '')" :aria-label="'Remove access for the ' + r.name + ' role'">{!! svg('heroicon-m-x-mark')->toHtml() !!}</button></span>
                </template>
                <template x-for="p in pickedPeople()" :key="'p' + p.id">
                    <span class="vxfh-share-chip"><span x-text="p.name + ': ' + p.level"></span><button type="button" x-on:click="setPerson(p.id, '')" :aria-label="'Remove ' + p.name">{!! svg('heroicon-m-x-mark')->toHtml() !!}</button></span>
                </template>
            </div>
        </div>
        <p class="vxfh-note">Individual access adds to what a person's role gets. The owner and whoever adds it can always open it.</p>
    @endif
</fieldset>
