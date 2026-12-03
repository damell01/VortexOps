<x-filament-panels::page>
    <div class="vx-sheet" x-data="{
        navigateCell(event) {
            if (event.key !== 'Enter' || event.isComposing) return;
            const input = event.target;
            if (!input.matches('input[data-sheet-cell]')) return;
            event.preventDefault();
            const row = input.closest('tr');
            const next = event.shiftKey ? row.previousElementSibling : row.nextElementSibling;
            next?.querySelector('[data-sheet-cell=\x22'+input.dataset.sheetCell+'\x22]:not(:disabled)')?.focus();
        },
        pasteCells(event) {
            const target = event.target;
            if (!target.matches('[data-sheet-cell]:not(:disabled)')) return;
            const text = event.clipboardData?.getData('text/plain') || '';
            if (!text.includes('\t') && !text.includes('\n')) return;
            event.preventDefault();
            const all = Array.from(target.closest('tbody').rows);
            const start = all.indexOf(target.closest('tr'));
            const columns = Array.from(target.closest('tr').querySelectorAll('[data-sheet-cell]')).map(el=>el.dataset.sheetCell);
            const col = columns.indexOf(target.dataset.sheetCell);
            const lines = text.replace(/\r\n/g,'\n').replace(/\n$/,'').split('\n');
            if (start + lines.length > all.length || lines.some(line=>col+line.split('\t').length>columns.length)) {
                window.alert('Add enough rows or select a smaller range before pasting.'); return;
            }
            const edits = [];
            for (let r=0;r<lines.length;r++) {
                const values=lines[r].split('\t');
                for (let c=0;c<values.length;c++) {
                    const el=all[start+r].querySelector('[data-sheet-cell=\x22'+columns[col+c]+'\x22]');
                    if (!el || el.disabled || el.type==='checkbox') { window.alert('The pasted range includes a protected cell. Nothing was pasted.'); return; }
                    let value = values[c];
                    if (el.tagName === 'SELECT') {
                        const options = Array.from(el.options);
                        const normalized = value.trim().toLowerCase();
                        const option = options.find(o=>o.value.toLowerCase()===normalized || o.textContent.trim().toLowerCase()===normalized);
                        if (!option) { window.alert('Unknown dropdown value: '+value+'. Nothing was pasted.'); return; }
                        value = option.value;
                    }
                    edits.push([el,value]);
                }
            }
            edits.forEach(([el,value])=>{el.value=value;el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));});
        }
    }" x-on:inventory-sheet-row-added.window="$nextTick(() => { requestAnimationFrame(() => { const el = $root.querySelector('tbody tr.vx-sheet-new:last-child [data-sheet-cell=name]'); if(el) { el.focus({preventScroll:true}); el.scrollIntoView({block:'nearest',inline:'nearest'}); } }); })" x-on:keydown.enter="navigateCell($event)" x-on:paste="pasteCells($event)">
        <div class="vx-sheet-toolbar vx-sheet-main-toolbar">
            <a class="vx-sheet-button" href="{{ \App\Filament\Resources\InventoryItemResource::getUrl('index') }}">← All Inventory</a>
            <span class="vx-sheet-label">Spreadsheet</span>
            <span class="vx-sheet-spacer"></span>
            @if(\App\Filament\Pages\ImportInventorySheet::canAccess())
                <a class="vx-sheet-button" href="{{ \App\Filament\Pages\ImportInventorySheet::getUrl() }}" onclick="return confirm('Open the import preview? Save any spreadsheet edits first.')">Import Excel / CSV</a>
            @endif
            @if(auth()->user()?->isAdmin())
                <a class="vx-sheet-button" href="{{ route('export.inventory-prices') }}">Export price list</a>
            @endif
            <button type="button" class="vx-sheet-button vx-sheet-add-top" wire:click="addRow" wire:loading.attr="disabled">+ Add row</button>
            <button type="button" class="vx-sheet-button" wire:click="addRows(5)" wire:loading.attr="disabled">+ 5 rows</button>
            <button type="button" class="vx-sheet-button" wire:click="discard" wire:confirm="Discard unsaved spreadsheet edits?" wire:loading.attr="disabled">Discard</button>
            <button type="button" class="vx-sheet-button vx-sheet-primary" wire:click="saveRows" wire:confirm="Save product changes? Edited average costs revalue current on-hand stock." wire:loading.attr="disabled">Save changes</button>
        </div>
        <div class="vx-sheet-toolbar vx-sheet-secondary">
            <form wire:submit="searchRows" class="vx-sheet-search">
                <input type="search" wire:model="search" placeholder="Find any product, SKU, barcode, type…" aria-label="Search inventory">
                <button class="vx-sheet-button" type="submit">Find products</button>
            </form>
            @if($appliedSearch !== '')<button type="button" class="vx-sheet-button" x-on:click="$wire.search = ''; $wire.searchRows()">Clear search</button>@endif
            <span>{{ number_format($total) }} matching products · Page {{ $page }} of {{ max(1, ceil($total / static::PAGE_SIZE)) }}</span>
            <span class="vx-sheet-spacer"></span>
            <button type="button" class="vx-sheet-button" wire:click="goToPage({{ $page-1 }})" @disabled($page<=1) wire:loading.attr="disabled">Previous</button>
            <button type="button" class="vx-sheet-button" wire:click="goToPage({{ $page+1 }})" @disabled($page*static::PAGE_SIZE >= $total) wire:loading.attr="disabled">Next</button>
        </div>
        <p class="vx-sheet-help">Edit cells, paste a rectangular range from Excel, or add blank rows. Tab moves across cells; Enter moves down. Blank SKU on new products generates one automatically. Unit cost is a list/reference value; average / saved cost changes use the existing inventory adjustment rules. Quantity is read-only and reflects your visible locations. Save before searching or changing pages.</p>
        @error('sheet') <div class="vx-sheet-error" role="alert">{{ $message }}</div> @enderror
        @error('rows') <div class="vx-sheet-error" role="alert">{{ $message }}</div> @enderror
        <div wire:loading class="vx-sheet-help" role="status">Working…</div>
        <div class="vx-sheet-scroll" tabindex="0" aria-label="Inventory spreadsheet grid">
            <table class="vx-sheet-table" data-vx-own-sticky>
                <thead><tr><th scope="col">#</th>
                    @foreach(['name'=>'Product name','sku'=>'SKU','barcode'=>'Barcode','category'=>'Category','product_type'=>'Type','sold_as'=>'Sale method','unit_cost'=>'List cost','cost'=>'Avg / saved cost','sale_price'=>'Target price'] as $label)
                        <th scope="col">{{ $label }}</th>
                    @endforeach
                    <th scope="col">On hand</th><th scope="col">Potential profit</th><th scope="col">Margin %</th><th scope="col">Active</th>
                </tr></thead>
                <tbody>
                    @foreach($rows as $i=>$row)
                        <tr wire:key="sheet-row-{{ $row['id'] ?? 'new-'.$i }}" @class(['vx-sheet-new'=>!isset($original[$i])])>
                            <th scope="row">{{ isset($original[$i]) ? ($page-1)*static::PAGE_SIZE+$i+1 : 'New' }}</th>
                            @foreach(['name'=>'Product name','sku'=>'SKU','barcode'=>'Barcode','category'=>'Category','product_type'=>'Type','sold_as'=>'Sale method','unit_cost'=>'List cost','cost'=>'Average or saved cost','sale_price'=>'Target price'] as $field=>$label)
                                <td>
                                @if(in_array($field,['product_type','sold_as']))
                                    <select data-sheet-cell="{{ $field }}" aria-label="{{ $label }} row {{ $i+1 }}" wire:model="rows.{{ $i }}.{{ $field }}">
                                        <option value="">— Select —</option>
                                        @foreach(($field==='product_type' ? $this->typeOptions() : $this->saleOptions()) as $value=>$optionLabel)
                                            <option value="{{ $value }}">{{ $optionLabel }}</option>
                                        @endforeach
                                    </select>
                                @else
                                <input type="text" @if(in_array($field,['unit_cost','cost','sale_price'])) inputmode="decimal" @endif
                                    data-sheet-cell="{{ $field }}" aria-label="{{ $label }} row {{ $i+1 }}" wire:model="rows.{{ $i }}.{{ $field }}"
                                    @if($field==='cost' && !($row['cost_allowed'] ?? false)) disabled @endif
                                    placeholder="{{ $field==='name' ? 'Product name' : ($field==='sku' && !isset($original[$i]) ? 'Auto' : '—') }}"
                                    class="{{ $field==='name' ? 'vx-sheet-name' : '' }}">
                                @endif
                                </td>
                            @endforeach
                            <td class="vx-sheet-readonly">{{ number_format((float) ($original[$i]['qty'] ?? 0),2) }}</td>
                            @php
                                $basis = $row['cost'] ?? $row['unit_cost'] ?? null;
                                $target = $row['sale_price'] ?? null;
                                $profit = is_numeric($basis) && is_numeric($target) ? (float)$target-(float)$basis : null;
                            @endphp
                            <td class="vx-sheet-readonly">{{ $profit === null ? '—' : '$'.number_format($profit,2) }}</td>
                            <td class="vx-sheet-readonly">{{ $profit !== null && (float)$target>0 ? number_format($profit/(float)$target*100,1).'%' : '—' }}</td>
                            <td class="vx-sheet-readonly"><input type="checkbox" aria-label="Active row {{ $i+1 }}" wire:model="rows.{{ $i }}.is_active"></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <button class="vx-sheet-add-bottom" type="button" wire:click="addRow" wire:loading.attr="disabled">+ Add another product row</button>
        </div>
    </div>
    <style>
        .vx-sheet{--sheet-border:#e2e8f0;--sheet-bg:#fff;--sheet-head:#f1f5f9;--sheet-text:#172033;--sheet-muted:#64748b;color:var(--sheet-text);min-width:0}
        .dark .vx-sheet{--sheet-border:#374151;--sheet-bg:#111827;--sheet-head:#1f2937;--sheet-text:#e5e7eb;--sheet-muted:#a1a1aa}
        .vx-sheet-toolbar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:10px 0}
        .vx-sheet-spacer{flex:1}
        .vx-sheet-button{display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:8px 13px;border:1px solid var(--sheet-border);border-radius:8px;background:var(--sheet-bg);color:var(--sheet-text);font-weight:600;font-size:13px}
        .vx-sheet-primary{background:#6d28d9;color:#fff;border-color:#6d28d9}
        .vx-sheet-label{font-size:14px;font-weight:700;color:#7c3aed}
        .dark .vx-sheet-label{color:#c4b5fd}
        .vx-sheet-button:disabled{opacity:.5;cursor:not-allowed}
        .vx-sheet-search{display:flex;align-items:center;gap:6px;flex:1;min-width:240px}
        .vx-sheet-search input{flex:1;min-width:0;border:1px solid var(--sheet-border);border-radius:8px;background:var(--sheet-bg);color:var(--sheet-text);padding:8px;font-size:14px}
        .vx-sheet-secondary,.vx-sheet-help{font-size:13px;color:var(--sheet-muted);line-height:1.55}
        .vx-sheet-help{margin:4px 0 12px}
        .vx-sheet-scroll{max-height:70vh;overflow:auto;overscroll-behavior:contain;border:1px solid var(--sheet-border);border-radius:10px;background:var(--sheet-bg)}
        .vx-sheet-table{border-collapse:separate;border-spacing:0;width:max-content;min-width:100%;font-size:13px}
        .vx-sheet-table th,.vx-sheet-table td{border-right:1px solid var(--sheet-border);border-bottom:1px solid var(--sheet-border);padding:0;text-align:left;white-space:nowrap}
        .vx-sheet-table thead th{position:sticky;top:0;z-index:3;background:var(--sheet-head);padding:10px 8px;font-weight:700}
        .vx-sheet-table tbody th{background:var(--sheet-head);padding:6px 8px;color:var(--sheet-muted);min-width:45px}
        .vx-sheet-table tr>:nth-child(2){position:sticky;left:0;z-index:2;background:var(--sheet-bg)}
        .vx-sheet-table thead tr>:nth-child(2){z-index:4;background:var(--sheet-head)}
        .vx-sheet-table input:not([type=checkbox]){width:125px;min-height:37px;padding:6px 8px;border:0;border-radius:0;background:transparent;color:inherit;font:inherit}
        .vx-sheet-table input.vx-sheet-name{width:290px}
        .vx-sheet-table input:focus{outline:2px solid #8b5cf6;outline-offset:-2px;background:var(--sheet-bg)}
        .vx-sheet-table input:disabled,.vx-sheet-table .vx-sheet-readonly{background:var(--sheet-head);color:var(--sheet-muted)}
        .vx-sheet-table .vx-sheet-readonly{padding:7px 10px;text-align:right}
        .vx-sheet-new input{box-shadow:inset 0 -2px #a78bfa}
        .vx-sheet-add-bottom{padding:10px 14px;font-size:13px;font-weight:700;color:#7c3aed}
        .dark .vx-sheet-add-bottom{color:#c4b5fd}
        .vx-sheet-error{padding:10px;border:1px solid #ef4444;border-radius:8px;margin:8px 0}
        @media(max-width:640px){.vx-sheet-table input:not([type=checkbox]){font-size:16px;min-height:44px}.vx-sheet-button{min-height:44px}.vx-sheet-table input.vx-sheet-name{width:180px}.vx-sheet-scroll{max-height:65dvh}}
    
        .vx-sheet{max-width:100%;overflow:visible}
        .vx-sheet-scroll{position:relative;isolation:isolate;max-height:min(65dvh,650px)}
        .vx-sheet-table>thead{display:table-header-group!important;position:static!important;transform:none!important;box-shadow:none!important}
        .vx-sheet-table>thead>tr>th{position:sticky!important;top:0!important;transform:none!important;z-index:5;background:var(--sheet-head)!important}
        .vx-sheet-table>tbody>tr>th:first-child,.vx-sheet-table>thead>tr>th:first-child{position:sticky;left:0;width:48px;min-width:48px;max-width:48px;box-sizing:border-box;background:var(--sheet-head);z-index:3}
        .vx-sheet-table>thead>tr>th:first-child{z-index:7}
        .vx-sheet-table tr>:nth-child(2){left:48px}
        .vx-sheet-table>thead>tr>th:nth-child(2){z-index:6}
        .vx-sheet-table td select{width:125px;min-height:37px;padding:6px 24px 6px 8px;border:0;border-radius:0;background-color:var(--sheet-bg);color:var(--sheet-text);font:inherit}
        .vx-sheet-table td select:focus{outline:2px solid #8b5cf6;outline-offset:-2px}
        .vx-sheet-add-top{border-color:#6d28d9;color:#6d28d9;font-weight:700}
        .dark .vx-sheet-add-top{color:#c4b5fd;border-color:#a78bfa}
        .vx-sheet-main-toolbar{background:var(--sheet-bg);border-radius:8px;padding:8px}
        @media(max-width:640px){.vx-sheet-table td select{font-size:16px;min-height:44px}.vx-sheet-search{min-width:0;flex-basis:100%}}
    </style>
</x-filament-panels::page>
