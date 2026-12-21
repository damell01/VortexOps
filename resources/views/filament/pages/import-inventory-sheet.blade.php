<x-filament-panels::page>
@php
    $badge = [
        'create'    => ['New item',   'bg-green-100 text-green-700 dark:bg-green-500/15 dark:text-green-300'],
        'update'    => ['Update',     'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'],
        'unchanged' => ['No change',  'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400'],
        'skip'      => ['Not importing', 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300'],
    ];
    $modes = [
        'all' => ['Add and update products', 'Create new products and update matches, including prices.'],
        'new' => ['Add new products only', 'Skip products already in inventory.'],
        'existing' => ['Update existing products only', 'Skip new products.'],
        'prices' => ['Update prices only', 'Update costs and targets for existing products.'],
        'missing' => ['Fill missing prices', 'Keep prices already on file. New products can still be added.'],
    ];
@endphp

<div class="sheet-import" data-vx-no-pagination>
    @if (\App\Filament\Resources\InventoryItemResource\Pages\InventorySpreadsheet::canAccess())
        <a class="si-link" href="{{ \App\Filament\Resources\InventoryItemResource::getUrl('spreadsheet') }}"><x-heroicon-o-arrow-left /> Back to spreadsheet</a>
    @endif
    @if (!$storedPath)
        <section class="si-box si-start" wire:key="sheet-upload" x-data="{ dragging: false, failed: false }"
                 x-on:livewire-upload-start="failed=false" x-on:livewire-upload-error="failed=true">
            <div class="si-line">
                <h2>Upload a product sheet</h2>
                <button type="button" class="si-link" wire:click="downloadTemplate" wire:loading.attr="disabled"><x-heroicon-o-arrow-down-tray /> Download CSV template</button>
            </div>
            <label class="si-drop" :class="{ 'si-dragging': dragging }">
                <input type="file" wire:model="upload" accept=".xlsx,.xls,.csv" aria-label="Choose an Excel or CSV file"
                       x-on:dragenter="dragging=true" x-on:dragleave="dragging=false" x-on:drop="dragging=false">
                <x-heroicon-o-arrow-up-tray />
                <strong>Drop your spreadsheet here</strong>
                <span>Excel (.xlsx, .xls) or CSV</span>
                <span class="si-primary" wire:loading.remove wire:target="upload">Choose file</span>
                <span role="status" wire:loading wire:target="upload">Preparing preview…</span>
            </label>
            <p x-cloak x-show="failed" role="alert">Upload failed. Check the file type and size, then try again.</p>
            @error('upload') <p role="alert">{{ $message }}</p> @enderror
            <p>Include a <b>Product name</b> column. You can also add SKU, type, auction or BIN, cost and sale target.</p>
            <p class="si-hint"><x-heroicon-o-shield-check /> Nothing changes until you confirm the import.</p>
        </section>
    @else
        <section class="si-box si-setup" wire:key="sheet-settings">
            <div class="si-file"><x-heroicon-o-document-text /><div>
                <strong>{{ $fileName }}</strong>
                <button type="button" class="si-link" wire:click="startOver" wire:loading.attr="disabled"
                        @if ($edits || $decisions) wire:confirm="Discard the preview and choose another file?" @endif>Change file</button>
            </div></div>
            @if (count($sheets) > 1)
                <label>Worksheet
                    <select data-native-select wire:model.live="sheet" wire:loading.attr="disabled">
                        @foreach ($sheets as $name)<option value="{{ $name }}">{{ $name }}</option>@endforeach
                    </select>
                </label>
            @endif
            @if ($rows !== [])
                <label>Import mode
                    <select data-native-select wire:change="setImportMode($event.target.value)" wire:loading.attr="disabled">
                        @foreach($modes as $key=>[$title])
                            <option value="{{ $key }}" @selected($importMode===$key)>{{ $title }}</option>
                        @endforeach
                    </select>
                </label>
                <p class="si-mode">{{ $modes[$importMode][1] }}</p>
            @endif
        </section>
    @endif

    @if ($result)
        <div class="si-box si-done" role="status">
            <x-heroicon-o-check-circle /> Import complete. {{ $result['created'] }} created, {{ $result['updated'] }} updated, {{ $result['unchanged'] }} unchanged.
        </div>
    @endif
    @if ($error)
        <x-guide.panel tone="amber" title="That sheet could not be read"><p>{{ $error }}</p></x-guide.panel>
    @endif

    @if ($rows !== [])
        @php $toWrite = $summary['create'] + $summary['update']; @endphp
        <section class="si-box si-preview">
            <div class="si-line">
                <h2>Review changes <span>· {{ number_format($summary['total']) }} rows</span></h2>
                <details>
                    <summary>How prices work</summary>
                    <p>Blank prices keep existing values. Sheet costs set the average for new or out-of-stock products. Stock quantities and weighted averages for stocked products stay the same.</p>
                </details>
            </div>
            @if ($summary['similar'] > 0)
                <div class="flex flex-wrap items-center gap-2 border-b border-violet-200 bg-violet-50 px-5 py-3 text-sm text-violet-900 dark:border-violet-500/20 dark:bg-violet-500/10 dark:text-violet-200">
                    <span class="mr-1"><b>{{ number_format($summary['similar']) }}</b> {{ $summary['similar'] === 1 ? 'row looks' : 'rows look' }} like something already in the catalogue. For all of them:</span>
                    <button type="button" wire:click="decideAllSimilar('update')" class="vx-plain rounded-lg border border-violet-300 bg-white px-3 py-1.5 text-xs font-semibold text-violet-800 hover:bg-violet-100 dark:border-violet-500/40 dark:bg-transparent dark:text-violet-200">Update the existing item</button>
                    <button type="button" wire:click="decideAllSimilar('new')" class="vx-plain rounded-lg border border-violet-300 bg-white px-3 py-1.5 text-xs font-semibold text-violet-800 hover:bg-violet-100 dark:border-violet-500/40 dark:bg-transparent dark:text-violet-200">Import as new items</button>
                    <button type="button" wire:click="decideAllSimilar('skip')" class="vx-plain rounded-lg border border-violet-300 bg-white px-3 py-1.5 text-xs font-semibold text-violet-800 hover:bg-violet-100 dark:border-violet-500/40 dark:bg-transparent dark:text-violet-200">Leave them out</button>
                </div>
            @endif

            <div class="si-toolbar">
                <div class="si-tabs" role="group" aria-label="Filter preview">
                    @foreach (array_filter([
                        'attention' => $summary['attention'] || $filter==='attention' ? ['Needs review', $summary['attention']] : null,
                        'all' => ['All', $summary['total']],
                        'create' => ['New', $summary['create']],
                        'update' => ['Updates', $summary['update']],
                        'unchanged' => ['Unchanged', $summary['unchanged']],
                        'skip' => ['Skipped', $summary['skipped']],
                    ]) as $key => [$label, $count])
                        <button type="button" wire:click="setFilter('{{ $key }}')" wire:key="import-filter-{{ $key }}" aria-pressed="{{ $filter === $key ? 'true':'false' }}">
                            {{ $label }} <span>{{ number_format($count) }}</span>
                        </button>
                    @endforeach
                </div>
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="Name, SKU or row number" aria-label="Find a row">
                @if ($this->matchingCount() > 0)
                    <details x-on:click.outside="$el.open=false" x-on:keydown.escape="$el.open=false">
                        <summary>Bulk actions</summary>
                        <div class="si-actions">
                            <b>{{ number_format($this->matchingCount()) }} matching rows across all pages</b>
                            <button type="button" wire:click="decideAllShown('import')" wire:confirm="Include matching rows? Skipped look-alikes will be added as new products.">Include matching rows</button>
                            <button type="button" wire:click="decideAllShown('skip')">Skip matching rows</button>
                        </div>
                    </details>
                @endif
            </div>
            @if ($filter === 'attention' && $summary['ready'] > 0)
                <div class="border-b border-gray-200 bg-green-50/70 px-5 py-2.5 text-sm text-green-800 dark:border-gray-700 dark:bg-green-500/10 dark:text-green-300">
                    <b>{{ number_format($summary['ready']) }}</b> other {{ $summary['ready'] === 1 ? 'row is' : 'rows are' }} ready to import with nothing to check.
                    <button type="button" wire:click="setFilter('all')" class="vx-plain ml-1 font-semibold underline">Show them</button>
                </div>
            @endif

            <div class="si-scroll" tabindex="0" role="region" aria-label="Product preview">
                <table class="w-full text-sm">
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
                            <tr wire:key="import-row-{{ $row['line'] }}-{{ $row['action'] }}-{{ $row['decision'] }}" class="si-row {{ $row['warnings'] ? 'bg-red-50/50 dark:bg-red-500/5' : ($row['duplicate'] ? 'bg-violet-50/50 dark:bg-violet-500/5' : '') }}">
                                <td class="px-4 py-3 align-top text-xs text-gray-500"><span class="sm:hidden">Row </span>{{ $row['line'] }}</td>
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
                                <td data-label="Cost" class="px-4 py-3 align-top font-semibold">{{ $row['sheet_cost'] !== null ? '$'.number_format($row['sheet_cost'],2) : '—' }}</td>
                                <td data-label="Target" class="px-4 py-3 align-top font-semibold">{{ $row['sheet_target'] !== null ? '$'.number_format($row['sheet_target'],2) : '—' }}</td>
                                <td data-label="Margin" class="px-4 py-3 align-top">@if($row['sheet_margin'] !== null)<div class="font-semibold {{ $row['sheet_margin'] < 0 ? 'text-red-600' : 'text-emerald-600' }}">${{ number_format($row['sheet_margin'],2) }}</div><div class="text-[10px] text-gray-500">{{ $row['sheet_margin_pct'] !== null ? number_format($row['sheet_margin_pct'],1).'%' : '' }}</div>@else — @endif</td>
                                <td class="px-4 py-3 align-top"><span class="inline-flex rounded-md px-2 py-0.5 text-xs font-semibold {{ $classes }}">{{ $label }}</span>@if ($row['match'] && $row['action'] !== 'skip')<div class="mt-1 text-xs text-gray-500 dark:text-gray-400">matched on {{ $row['matched_by'] }} → {{ $row['match']['name'] }}</div>@endif</td>
                                <td data-label="Changes" class="px-4 py-3 align-top">@if ($row['changes'] === [] || $row['action'] === 'skip')<span class="text-xs text-gray-500">—</span>@else<ul class="space-y-0.5">@foreach ($row['changes'] as $change)<li class="text-xs text-gray-600 dark:text-gray-300"><span class="text-gray-500">{{ $change['field'] }}</span> @if ($change['from'] !== null)<span class="text-gray-400 line-through">{{ $change['from'] }}</span> <span class="text-gray-400">→</span>@endif <b class="text-gray-900 dark:text-white">{{ $change['to'] }}</b></li>@endforeach</ul>@endif</td>
                                <td data-label="Decision" class="px-4 py-3 align-top">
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

        <footer class="si-box si-line vx-import-go">
            <div aria-live="polite">
                <strong>{{ number_format($summary['create']) }} new · {{ number_format($summary['update']) }} updates</strong>
                @if($editingLine !== null)
                    <button type="button" class="si-link" wire:click="cancelEdit">Cancel edit on row {{ $editingLine }}</button>
                @endif
                <p>{{ $editingLine !== null ? 'Save or cancel your row edit first.' : 'Import includes all selected changes, even outside this view.' }}</p>
            </div>
            <button type="button" class="si-primary" wire:click="import" wire:loading.attr="disabled"
                    @disabled(!$toWrite || $editingLine !== null)
                    wire:confirm="Apply {{ $toWrite }} changes across all pages? Stock quantities and weighted averages of stocked items are preserved. Saved average costs for empty items may change.">
                <span wire:loading.remove wire:target="import">{{ $toWrite ? 'Import '.number_format($toWrite).' '.\Illuminate\Support\Str::plural('row', $toWrite) : 'No changes to import' }}</span>
                <span wire:loading wire:target="import">Importing…</span>
            </button>
        </footer>
    @endif
</div>
</x-filament-panels::page>
