<x-filament-panels::page>
@php
    $badge = [
        'create'    => ['New item',   'bg-green-100 text-green-700 dark:bg-green-500/15 dark:text-green-300'],
        'update'    => ['Update',     'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'],
        'unchanged' => ['No change',  'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400'],
        'skip'      => ['Not importing', 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300'],
    ];
    $input = 'w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white';
@endphp

<div class="space-y-5">
    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-900">
        <div class="flex items-start gap-3">
            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-100 text-xs font-bold text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">1</span>
            <div class="min-w-0 flex-1">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">Choose the sheet</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Upload Excel or CSV. The product cost reference worksheet is selected automatically.</p>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1.5 block text-xs font-semibold text-gray-700 dark:text-gray-200">Spreadsheet</label>
                        <input type="file" wire:model="upload" accept=".xlsx,.xls,.csv"
                               class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-primary-600 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:bg-primary-500 dark:text-gray-300">
                        <div wire:loading wire:target="upload" class="mt-2 text-xs text-primary-600 dark:text-primary-400">Reading the file…</div>
                        @error('upload') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    @if ($sheets !== [])
                        <div>
                            <label class="mb-1.5 block text-xs font-semibold text-gray-700 dark:text-gray-200">Worksheet</label>
                            <select data-native-select wire:model.live="sheet" class="min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                                @foreach ($sheets as $name)<option value="{{ $name }}">{{ $name }}</option>@endforeach
                            </select>
                        </div>
                    @endif
                </div>

                <div class="mt-4">
                    <div class="mb-2 flex items-center justify-between gap-2">
                        <h3 class="text-sm font-bold">What would you like to import?</h3>
                        @if ($storedPath)<button type="button" wire:click="startOver" class="vx-plain text-xs font-medium text-gray-500 hover:underline">Start over</button>@endif
                    </div>
                    <div class="vx-import-modes">
                        @foreach ([
                            'all'=>['Import everything','New items and updated prices'],
                            'prices'=>['Update prices only','Existing costs and sale targets'],
                            'new'=>['Add new items only','Leave existing items alone'],
                            'existing'=>['Update existing only','No new products'],
                            'missing'=>['Fill missing prices','Keep existing populated prices'],
                        ] as $mode=>[$title,$description])
                            <button type="button" wire:click="setImportMode('{{ $mode }}')" wire:loading.attr="disabled"
                                aria-pressed="{{ $importMode === $mode ? 'true' : 'false' }}"
                                class="vx-import-mode {{ $importMode === $mode ? 'is-selected' : '' }}">
                                <strong>{{ $title }}</strong><span>{{ $description }}</span>
                            </button>
                        @endforeach
                    </div>
                    <p class="mt-2 text-xs text-gray-500">Sheet costs set the saved average for new and out-of-stock items. Current weighted averages for stocked items are preserved. Blank prices leave existing values unchanged.</p>
                </div>
                @if (\App\Filament\Resources\InventoryItemResource\Pages\InventorySpreadsheet::canAccess())
                    <a class="mt-3 inline-block text-sm font-semibold text-primary-600" href="{{ \App\Filament\Resources\InventoryItemResource::getUrl('spreadsheet') }}">← Back to spreadsheet</a>
                @endif
            </div>
        </div>
    </section>

    @if ($error)
        <x-guide.panel tone="amber" title="That sheet could not be read"><p>{{ $error }}</p></x-guide.panel>
    @endif

    @if ($rows !== [])
        <section class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-900">
            @php $toWrite = $summary['create'] + $summary['update']; @endphp
            {{-- At a glance: what this sheet will do, and the one button that does it. --}}
            <div class="flex flex-wrap items-start gap-4 border-b border-gray-200 p-5 dark:border-gray-700" x-intersect:enter="$dispatch('vx-import-top', true)" x-intersect:leave="$dispatch('vx-import-top', false)">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-100 text-xs font-bold text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">2</span>
                <div class="min-w-0 flex-1">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">Check and import</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                        <b>{{ number_format($summary['total']) }}</b> rows read ·
                        <span class="text-green-700 dark:text-green-300"><b>{{ number_format($summary['create']) }}</b> new</span> ·
                        <span class="text-amber-700 dark:text-amber-300"><b>{{ number_format($summary['update']) }}</b> {{ \Illuminate\Support\Str::plural('update', $summary['update']) }}</span> ·
                        <b>{{ number_format($summary['unchanged']) }}</b> already up to date
                        @if ($summary['skipped']) · <b>{{ number_format($summary['skipped']) }}</b> left out @endif
                    </p>
                    <p class="mt-1 text-sm {{ $summary['attention'] ? 'text-violet-700 dark:text-violet-300' : 'text-green-700 dark:text-green-300' }}">
                        @if ($summary['attention'])
                            <b>{{ number_format($summary['attention']) }}</b> {{ $summary['attention'] === 1 ? 'row needs' : 'rows need' }} a decision (a warning, or it may already exist). Everything else is ready.
                        @else
                            No matching conflicts or warnings.
                        @endif
                    </p>
                </div>
                <button type="button" wire:click="import" wire:confirm="Apply the previewed inventory changes? Stock quantities and weighted averages of stocked items are preserved. Saved average costs for empty items may change." wire:loading.attr="disabled" wire:target="import" @disabled($toWrite === 0)
                        class="vx-plain shrink-0 rounded-lg bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50">
                    <span wire:loading.remove wire:target="import">{{ $toWrite === 0 ? 'No changes to import' : 'Import '.number_format($toWrite).' '.\Illuminate\Support\Str::plural('row', $toWrite) }}</span><span wire:loading wire:target="import">Importing…</span>
                </button>
            </div>

            @if ($summary['similar'] > 0)
                <div class="flex flex-wrap items-center gap-2 border-b border-violet-200 bg-violet-50 px-5 py-3 text-sm text-violet-900 dark:border-violet-500/20 dark:bg-violet-500/10 dark:text-violet-200">
                    <span class="mr-1"><b>{{ number_format($summary['similar']) }}</b> {{ $summary['similar'] === 1 ? 'row looks' : 'rows look' }} like something already in the catalogue. For all of them:</span>
                    <button type="button" wire:click="decideAllSimilar('update')" class="vx-plain rounded-lg border border-violet-300 bg-white px-3 py-1.5 text-xs font-semibold text-violet-800 hover:bg-violet-100 dark:border-violet-500/40 dark:bg-transparent dark:text-violet-200">Update the existing item</button>
                    <button type="button" wire:click="decideAllSimilar('new')" class="vx-plain rounded-lg border border-violet-300 bg-white px-3 py-1.5 text-xs font-semibold text-violet-800 hover:bg-violet-100 dark:border-violet-500/40 dark:bg-transparent dark:text-violet-200">Import as new items</button>
                    <button type="button" wire:click="decideAllSimilar('skip')" class="vx-plain rounded-lg border border-violet-300 bg-white px-3 py-1.5 text-xs font-semibold text-violet-800 hover:bg-violet-100 dark:border-violet-500/40 dark:bg-transparent dark:text-violet-200">Leave them out</button>
                </div>
            @endif

            <div class="flex flex-wrap items-center gap-2 border-b border-gray-200 p-3 dark:border-gray-700">
                <div class="flex min-w-0 flex-1 gap-1.5 overflow-x-auto">
                    @foreach (array_filter([
                        'attention' => $summary['attention'] ? ['Needs a decision', $summary['attention']] : null,
                        'all'       => ['Everything', $summary['total']],
                        'create'    => ['New', $summary['create']],
                        'update'    => ['Updates', $summary['update']],
                        'unchanged' => ['Up to date', $summary['unchanged']],
                        'skip'      => ['Left out', $summary['skipped']],
                    ]) as $key => [$label, $count])
                        <button type="button" wire:click="setFilter('{{ $key }}')" wire:key="import-filter-{{ $key }}"
                                class="vx-plain flex shrink-0 items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium transition-colors {{ $filter === $key ? 'bg-primary-600 text-white' : ($key === 'attention' ? 'bg-violet-50 text-violet-800 hover:bg-violet-100 dark:bg-violet-500/10 dark:text-violet-200' : 'text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800') }}">
                            {{ $label }}
                            <span class="rounded px-1 text-[11px] {{ $filter === $key ? 'bg-white/20' : 'bg-gray-100 dark:bg-gray-800' }}">{{ number_format($count) }}</span>
                        </button>
                    @endforeach
                </div>
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="Find a row: name, SKU or row number" aria-label="Find a row"
                       class="vxw-input" style="min-height:36px;width:min(100%,18rem);font-size:13px">
                @if ($this->matchingCount() > 0)
                    <div class="flex gap-1.5 text-xs">
                        <button type="button" wire:click="decideAllShown('import')" class="vx-plain rounded-lg border border-gray-300 px-2.5 py-1.5 font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200" title="Include every row in this list">Include these {{ number_format($this->matchingCount()) }}</button>
                        <button type="button" wire:click="decideAllShown('skip')" class="vx-plain rounded-lg border border-gray-300 px-2.5 py-1.5 font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200" title="Leave out every row in this list">Leave these out</button>
                    </div>
                @endif
            </div>

            @if ($filter === 'attention' && $summary['ready'] > 0)
                <div class="border-b border-gray-200 bg-green-50/70 px-5 py-2.5 text-sm text-green-800 dark:border-gray-700 dark:bg-green-500/10 dark:text-green-300">
                    <b>{{ number_format($summary['ready']) }}</b> other {{ $summary['ready'] === 1 ? 'row is' : 'rows are' }} ready to import with nothing to check.
                    <button type="button" wire:click="setFilter('all')" class="vx-plain ml-1 font-semibold underline">Show them</button>
                </div>
            @endif

            <div class="overflow-x-auto">
                <table class="w-full min-w-[1050px] text-sm">
                    <thead class="bg-gray-50 text-left text-[11px] font-bold uppercase tracking-wide text-gray-500 dark:bg-gray-800/60 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-2.5">Row</th>
                            <th class="px-4 py-2.5">Product</th>
                            <th class="px-4 py-2.5">Cost</th>
                            <th class="px-4 py-2.5">Target</th>
                            <th class="px-4 py-2.5">Margin</th>
                            <th class="px-4 py-2.5">What happens</th>
                            <th class="px-4 py-2.5">Changes</th>
                            <th class="px-4 py-2.5">Import?</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($this->visibleRows as $row)
                            @php [$label, $classes] = $badge[$row['action']]; @endphp
                            <tr wire:key="import-row-{{ $row['line'] }}-{{ $row['action'] }}-{{ $row['decision'] }}" class="{{ $row['action'] === 'skip' ? 'opacity-60' : '' }} {{ $row['warnings'] ? 'bg-red-50/50 dark:bg-red-500/5' : ($row['duplicate'] ? 'bg-violet-50/50 dark:bg-violet-500/5' : '') }}">
                                <td class="px-4 py-3 align-top text-xs text-gray-500">{{ $row['line'] }}</td>
                                <td class="px-4 py-3 align-top">
                                    <div class="font-medium text-gray-900 dark:text-white">{{ $row['name'] }}@if($row['edited'])<span class="ml-1.5 rounded bg-primary-100 px-1.5 py-0.5 text-[10px] font-semibold text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">edited</span>@endif</div>
                                    @if ($row['sku'])<div class="text-xs text-gray-500">{{ $row['sku'] }}</div>@endif
                                    @foreach ($row['warnings'] as $warning)<div class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $warning }}</div>@endforeach
                                    @foreach ($row['similar'] as $similar)<div class="mt-1 text-xs text-violet-700 dark:text-violet-300">Looks like existing: <b>{{ $similar['name'] }}</b>@if($similar['sku']) ({{ $similar['sku'] }})@endif</div>@endforeach
                                    <div class="mt-1.5 flex gap-3">
                                        <button type="button" wire:click="startEdit({{ $row['line'] }})" class="vx-plain text-xs font-semibold text-primary-600 hover:underline dark:text-primary-400">Edit</button>
                                        @if($row['edited'])<button type="button" wire:click="undoEdit({{ $row['line'] }})" class="vx-plain text-xs font-medium text-gray-500 hover:underline">Undo edit</button>@endif
                                    </div>
                                </td>
                                <td class="px-4 py-3 align-top font-semibold">{{ $row['sheet_cost'] !== null ? '$'.number_format($row['sheet_cost'],2) : '—' }}</td>
                                <td class="px-4 py-3 align-top font-semibold">{{ $row['sheet_target'] !== null ? '$'.number_format($row['sheet_target'],2) : '—' }}</td>
                                <td class="px-4 py-3 align-top">@if($row['sheet_margin'] !== null)<div class="font-semibold {{ $row['sheet_margin'] < 0 ? 'text-red-600' : 'text-emerald-600' }}">${{ number_format($row['sheet_margin'],2) }}</div><div class="text-[10px] text-gray-500">{{ $row['sheet_margin_pct'] !== null ? number_format($row['sheet_margin_pct'],1).'%' : '' }}</div>@else — @endif</td>
                                <td class="px-4 py-3 align-top"><span class="inline-flex rounded-md px-2 py-0.5 text-xs font-semibold {{ $classes }}">{{ $label }}</span>@if ($row['match'] && $row['action'] !== 'skip')<div class="mt-1 text-xs text-gray-500 dark:text-gray-400">matched on {{ $row['matched_by'] }} → {{ $row['match']['name'] }}</div>@endif</td>
                                <td class="px-4 py-3 align-top">@if ($row['changes'] === [] || $row['action'] === 'skip')<span class="text-xs text-gray-500">—</span>@else<ul class="space-y-0.5">@foreach ($row['changes'] as $change)<li class="text-xs text-gray-600 dark:text-gray-300"><span class="text-gray-500">{{ $change['field'] }}</span> @if ($change['from'] !== null)<span class="text-gray-400 line-through">{{ $change['from'] }}</span> <span class="text-gray-400">→</span>@endif <b class="text-gray-900 dark:text-white">{{ $change['to'] }}</b></li>@endforeach</ul>@endif</td>
                                <td class="px-4 py-3 align-top">
                                    <select data-native-select aria-label="Import row {{ $row['line'] }}?" wire:change="decide({{ $row['line'] }}, $event.target.value)" class="vxw-select" style="min-width:12rem;font-size:12.5px">
                                        <option value="import" @selected($row['decision'] === 'import')>{{ $row['similar'] !== [] ? 'Import as a new item' : 'Import' }}</option>
                                        @if ($row['similar'] !== [] || $row['decision'] === 'new')<option value="new" @selected($row['decision'] === 'new')>New item — not a duplicate</option>@endif
                                        @foreach ($row['similar'] as $similar)<option value="match:{{ $similar['id'] }}" @selected($row['decision'] === 'match:'.$similar['id'])>Update “{{ \Illuminate\Support\Str::limit($similar['name'], 28) }}”</option>@endforeach
                                        @if (str_starts_with($row['decision'], 'match:') && $row['match'])<option value="{{ $row['decision'] }}" selected>Update “{{ \Illuminate\Support\Str::limit($row['match']['name'], 28) }}”</option>@endif
                                        <option value="skip" @selected($row['decision'] === 'skip')>Don't import</option>
                                    </select>
                                </td>
                            </tr>
                            @if ($editingLine === $row['line'])
                                <tr wire:key="import-edit-{{ $row['line'] }}" class="bg-primary-50/40 dark:bg-primary-500/5">
                                    <td></td>
                                    <td colspan="7" class="px-4 py-3">
                                        <form wire:submit="saveEdit" style="display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(150px,1fr))" novalidate>
                                            <label class="vxw-field" style="grid-column:span 2"><span class="vxw-label">Product name</span><input wire:model="editForm.name" type="text" class="vxw-input" required>@error('name')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                                            <label class="vxw-field"><span class="vxw-label">SKU</span><input wire:model="editForm.sku" type="text" class="vxw-input"></label>
                                            <label class="vxw-field"><span class="vxw-label">Type</span><input wire:model="editForm.type" type="text" list="import-types" class="vxw-input"></label>
                                            <label class="vxw-field"><span class="vxw-label">Auction or BIN?</span><select data-native-select wire:model="editForm.sold_as" class="vxw-select"><option value="">—</option>@foreach (\App\Models\Product::soldAsOptions() + array_filter([($editForm['sold_as'] ?? '') => $editForm['sold_as'] ?? null]) as $value => $text)<option value="{{ $value }}">{{ $text }}</option>@endforeach</select></label>
                                            <label class="vxw-field"><span class="vxw-label">Cost</span><input wire:model="editForm.cost" type="number" step="0.01" min="0" class="vxw-input">@error('cost')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                                            <label class="vxw-field"><span class="vxw-label">Target</span><input wire:model="editForm.sale_price" type="number" step="0.01" min="0" class="vxw-input">@error('sale_price')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                                            <div class="flex flex-wrap items-center gap-2" style="grid-column:1/-1">
                                                <button type="submit" class="vxw-btn vxw-btn--primary vxw-btn--sm">Save row</button>
                                                <button type="button" wire:click="cancelEdit" class="vxw-btn vxw-btn--ghost vxw-btn--sm">Cancel</button>
                                                <span class="text-xs text-gray-500">Changes apply to this import only — the spreadsheet itself is not changed.</span>
                                            </div>
                                        </form>
                                        <datalist id="import-types"><option value="box"><option value="pack"><option value="single"><option value="case"></datalist>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                        @if ($this->visibleRows === [])<tr><td colspan="8" class="px-4 py-5 text-center text-sm text-gray-500">{{ trim($search) !== '' ? 'No row matches “'.$search.'”.' : 'Nothing in this group.' }}</td></tr>@endif
                    </tbody>
                </table>
            </div>

            @if ($this->pageCount() > 1)
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 px-4 py-3 text-sm dark:border-gray-700">
                    <span class="text-gray-500">Rows {{ number_format(($page - 1) * \App\Filament\Pages\ImportInventorySheet::PER_PAGE + 1) }}–{{ number_format(min($page * \App\Filament\Pages\ImportInventorySheet::PER_PAGE, $this->matchingCount())) }} of {{ number_format($this->matchingCount()) }}</span>
                    <div class="flex items-center gap-1.5">
                        <button type="button" wire:click="setPage({{ $page - 1 }})" @disabled($page <= 1) class="vx-plain rounded-lg border border-gray-300 px-3 py-1.5 font-semibold disabled:opacity-40 dark:border-gray-600">Previous</button>
                        <span class="px-2 text-gray-500">Page {{ $page }} of {{ $this->pageCount() }}</span>
                        <button type="button" wire:click="setPage({{ $page + 1 }})" @disabled($page >= $this->pageCount()) class="vx-plain rounded-lg border border-gray-300 px-3 py-1.5 font-semibold disabled:opacity-40 dark:border-gray-600">Next</button>
                    </div>
                </div>
            @endif
        </section>

        <section x-data="{ topInView: true }" x-on:vx-import-top.window="topInView = $event.detail" x-show="! topInView" x-cloak x-transition.opacity class="vx-import-go sticky bottom-3 z-10 rounded-xl border border-primary-200 bg-white/95 p-4 shadow-lg backdrop-blur dark:border-primary-500/30 dark:bg-gray-900/95 dark:border-gray-700 dark:bg-gray-900">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-start gap-3"><span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-100 text-xs font-bold text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">3</span><div><h2 class="text-base font-semibold text-gray-950 dark:text-white">Import it</h2><p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Writes {{ $summary['create'] + $summary['update'] }} rows that actually change something. Existing no-change rows are left alone{{ $summary['skipped'] ? ', and the '.$summary['skipped'].' marked “Don\'t import” are left out' : '' }}.</p></div></div>
                @php $toWrite = $summary['create'] + $summary['update']; @endphp<button type="button" wire:click="import" wire:confirm="Apply the previewed inventory changes? Stock quantities and weighted averages of stocked items are preserved. Saved average costs for empty items may change." wire:loading.attr="disabled" wire:target="import" @disabled($toWrite === 0) class="vx-plain shrink-0 rounded-lg bg-primary-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50"><span wire:loading.remove wire:target="import">{{ $toWrite === 0 ? 'Nothing to import' : 'Import '.$toWrite.' '.\Illuminate\Support\Str::plural('row', $toWrite) }}</span><span wire:loading wire:target="import">Importing…</span></button>
            </div>
            @if ($result)<div class="mt-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-500/20 dark:bg-green-500/10 dark:text-green-300">Done — <b>{{ $result['created'] }}</b> created, <b>{{ $result['updated'] }}</b> updated, <b>{{ $result['unchanged'] }}</b> already matched.</div>@endif
        </section>
    @endif
</div>
<style>
.vx-import-modes{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px}
.vx-import-mode{display:flex;flex-direction:column;align-items:flex-start;text-align:left;gap:4px;padding:12px;border:1px solid #d1d5db;border-radius:8px;background:#fff;color:#1f2937;min-height:74px}
.vx-import-mode strong{font-size:13px}.vx-import-mode span{font-size:11px;color:#64748b}
.vx-import-mode.is-selected{border:2px solid #7c3aed;padding:11px;background:#f5f3ff}
.vx-import-mode:focus-visible{outline:2px solid #7c3aed;outline-offset:2px}
.dark .vx-import-mode{background:#1f2937;color:#f3f4f6;border-color:#4b5563}.dark .vx-import-mode span{color:#cbd5e1}.dark .vx-import-mode.is-selected{background:#31234d;border-color:#a78bfa}
</style>
</x-filament-panels::page>
