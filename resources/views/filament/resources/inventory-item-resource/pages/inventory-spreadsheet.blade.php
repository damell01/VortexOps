<x-filament-panels::page>
    <div class="vx-sheet" data-native-select x-bind:class="{ 'vx-sheet-expanded': expanded }" x-data="{
        expanded: false, toolsOpen: false, anchor: null, active: null, undoStack: [], redoStack: [], dirtyCells: 0, bulkPercent: '', address: '—', cellValue: '',
        fitWorkspace() {
            if(window.innerWidth<1024)return;
            const topbar=document.querySelector('.fi-topbar-ctn')||document.querySelector('.fi-topbar');
            const top=Math.max(0,topbar?.getBoundingClientRect().bottom??0);
            this.$root.style.setProperty('--sheet-top',top+'px');
            const nav=document.querySelector('.fi-topbar-ctn')||document.querySelector('.fi-topbar');
            this.$root.style.setProperty('--sheet-left',Math.max(0,nav?.getBoundingClientRect().left??0)+'px');

        },
        grid() { return Array.from(this.$root.querySelectorAll('tbody tr')).map(row=>Array.from(row.querySelectorAll('[data-sheet-cell]'))); },
        locate(el) { const g=this.grid(); for(let r=0;r<g.length;r++){const c=g[r].indexOf(el);if(c>=0)return [r,c];} return null; },
        cellKey(el) { return el.getAttribute('wire:model') || ''; },
        byKey(key) { return this.grid().flat().find(el=>this.cellKey(el)===key); },
        resetTools() { this.anchor=null;this.active=null;this.undoStack=[];this.redoStack=[];this.address='—';this.cellValue='';this.$nextTick(()=>this.refreshGrid()); },
        selectCell(el, extend=false) {
            if(!el.matches('[data-sheet-cell]'))return;
            const p=this.locate(el);if(!p)return;
            if(!extend||!this.anchor)this.anchor=p;
            this.active=p;this.address=String.fromCharCode(65+p[1])+String(Number(el.closest('tr').dataset.sheetRow));
            this.cellValue=el.value;
            this.paintSelection();
        },
        selection() {
            if(!this.anchor||!this.active)return [];
            const [a,b]=this.anchor,[c,d]=this.active,g=this.grid();
            return g.slice(Math.min(a,c),Math.max(a,c)+1).map(row=>row.slice(Math.min(b,d),Math.max(b,d)+1));
        },
        paintSelection() {
            this.$root.querySelectorAll('.vx-sheet-selected').forEach(el=>el.classList.remove('vx-sheet-selected'));
            this.selection().flat().forEach(el=>el.closest('td').classList.add('vx-sheet-selected'));
        },
        refreshGrid() {
            let count=0;
            this.$root.querySelectorAll('[data-sheet-cell]').forEach(el=>{
                const initial=el.dataset.initial??'';
                const numeric=['unit_cost','cost','sale_price'].includes(el.dataset.sheetCell);
                const same=numeric&&initial!==''&&el.value!==''&&Number.isFinite(Number(el.value))?Number(initial)===Number(el.value):initial===el.value;
                el.closest('td').classList.toggle('vx-sheet-changed',!same);
                if(!same)count++;
                el.dataset.previous=el.value;
            });
            this.dirtyCells=count;
            this.$root.querySelectorAll('tbody tr').forEach(row=>this.recalculate(row));
            this.paintSelection();
        },
        recalculate(row) {
            const read=name=>row.querySelector('[data-sheet-cell='+name+']')?.value?.trim()??'';
            const a=read('cost'),u=read('unit_cost'),t=read('sale_price');
            const number=v=>v!==''&&Number.isFinite(Number(v))&&Number(v)>=0?Number(v):null;
            const emptyStock=row.dataset.stockStatus==='empty'||row.dataset.stockStatus==='new';
            let cost=number(a);
            if(emptyStock) cost=cost!==null&&cost>0?cost:(number(u)>0?number(u):null);
            else if(row.dataset.stockStatus==='unknown'||(cost===0&&row.dataset.verifiedZero!=='1'&&a===row.querySelector('[data-sheet-cell=cost]')?.dataset.initial)) cost=null;
            const target=number(t), profit=cost===null||target===null?null:target-cost;
            const money=row.querySelector('[data-sheet-profit]'),margin=row.querySelector('[data-sheet-margin]');
            if(money){money.textContent=profit===null?'—':'$'+profit.toFixed(2);money.classList.toggle('vx-sheet-loss',profit!==null&&profit<0);}
            if(margin)margin.textContent=profit===null||target<=0?'—':(profit/target*100).toFixed(1)+'%';
        },
        remember(edits) {
            const diff=edits.filter(e=>e.before!==e.after);
            if(!diff.length)return;
            this.undoStack.push(diff);if(this.undoStack.length>100)this.undoStack.shift();this.redoStack=[];
        },
        track(event) {
            const el=event.target;
            if(!el.matches('[data-sheet-cell]'))return;
            const before=el.dataset.previous??el.dataset.initial??'';
            this.remember([{key:this.cellKey(el),before,after:el.value}]);
            if(this.active&&this.grid()[this.active[0]]?.[this.active[1]]===el)this.cellValue=el.value;
            this.refreshGrid();
        },
        write(edits,record=true) {
            if(!edits.length)return;
            const resolved=edits.map(e=>({el:this.byKey(e.key),...e}));
            if(resolved.some(e=>!e.el||e.el.disabled||(e.el.tagName==='SELECT'&&!Array.from(e.el.options).some(o=>o.value===e.after)))){window.alert('A selected cell is unavailable or has an invalid value. Nothing was changed.');return false;}
            if(record)this.remember(edits);
            resolved.forEach(e=>{e.el.value=e.after;e.el.dataset.previous=e.after;e.el.dispatchEvent(new Event('input',{bubbles:true}));e.el.dispatchEvent(new Event('change',{bubbles:true}));});
            this.refreshGrid();return true;
        },
        undo() {const step=this.undoStack.at(-1);if(!step)return;if(this.write(step.map(e=>({...e,before:e.after,after:e.before})),false)){this.undoStack.pop();this.redoStack.push(step);}},
        redo() {const step=this.redoStack.at(-1);if(!step)return;if(this.write(step,false)){this.redoStack.pop();this.undoStack.push(step);}},
        fillDown() {
            const rows=this.selection();if(rows.length<2){window.alert('Select two or more rows with Shift + click.');return;}
            const edits=[];for(let r=1;r<rows.length;r++)for(let c=0;c<rows[r].length;c++){const el=rows[r][c];if(['sku','name','barcode'].includes(el.dataset.sheetCell)){window.alert('Identity columns cannot be filled down. Select pricing or classification cells.');return;}edits.push({key:this.cellKey(el),before:el.value,after:rows[0][c].value});}this.write(edits);
        },
        bulkPrices() {
            const percent=Number(this.bulkPercent);if(this.bulkPercent.trim()===''||!Number.isFinite(percent)||percent<=-100||percent>10000){window.alert('Enter a percentage greater than -100 and no more than 10000.');return;}
            const cells=this.selection().flat().filter(el=>el.dataset.sheetCell==='sale_price');
            if(!cells.length){window.alert('Select target price cells first.');return;}
            if(cells.some(el=>el.value.trim()===''||!Number.isFinite(Number(el.value))||Number(el.value)<0||Number(el.value)*(1+percent/100)>999999.99)){window.alert('Check selected prices before applying the percentage.');return;}
            this.write(cells.map(el=>({key:this.cellKey(el),before:el.value,after:(Number(el.value)*(1+percent/100)).toFixed(2)})));
        },
        setValue() {
            const el=this.active&&this.grid()[this.active[0]]?.[this.active[1]];
            if(!el||el.disabled)return;
            this.write([{key:this.cellKey(el),before:el.value,after:this.cellValue}]);
        },
        navigateCell(event) {
            if(event.isComposing)return;
            const input=event.target;
            if(!input.matches('[data-sheet-cell]'))return;
            if((event.ctrlKey||event.metaKey)&&event.key.toLowerCase()==='z'){event.preventDefault();event.shiftKey?this.redo():this.undo();return;}
            if((event.ctrlKey||event.metaKey)&&event.key.toLowerCase()==='y'){event.preventDefault();this.redo();return;}
            const p=this.locate(input);if(!p)return;
            let [r,c]=p;
            if(event.key==='Enter'&&input.tagName!=='SELECT')r+=event.shiftKey?-1:1;
            else if(event.key==='ArrowDown'&&event.altKey)r++;
            else if(event.key==='ArrowUp'&&event.altKey)r--;
            else if(event.key==='ArrowLeft'&&event.altKey)c--;
            else if(event.key==='ArrowRight'&&event.altKey)c++;
            else return;
            event.preventDefault();const next=this.grid()[r]?.[c];if(next&&!next.disabled){next.focus();this.selectCell(next,event.shiftKey&&event.key!=='Enter');}
        },
        resizeColumn(event,index) {
            event.preventDefault();event.stopPropagation();const root=this.$root, start=event.clientX, th=event.target.closest('th'),width=th.getBoundingClientRect().width;
            const move=e=>{const size=Math.max(85,Math.min(650,width+e.clientX-start));root.querySelectorAll('tr > :nth-child('+index+')').forEach(cell=>{cell.style.width=size+'px';cell.style.minWidth=size+'px';cell.style.maxWidth=size+'px';});};
            const stop=()=>{window.removeEventListener('pointermove',move);window.removeEventListener('pointerup',stop);window.removeEventListener('pointercancel',stop);};
            window.addEventListener('pointermove',move);window.addEventListener('pointerup',stop,{once:true});window.addEventListener('pointercancel',stop,{once:true});
        },
        pasteCells(event) {
            const target=event.target;if(!target.matches('[data-sheet-cell]:not(:disabled)'))return;
            const text=event.clipboardData?.getData('text/plain')||'';if(!text.includes('\t')&&!text.includes('\n'))return;
            event.preventDefault();const [r,c]=this.locate(target),g=this.grid(),lines=text.replace(/\r\n/g,'\n').replace(/\n$/,'').split('\n'),edits=[];
            for(let i=0;i<lines.length;i++){const values=lines[i].split('\t');for(let j=0;j<values.length;j++){const el=g[r+i]?.[c+j];if(!el||el.disabled){window.alert('Add enough rows or avoid protected cells before pasting. Nothing was pasted.');return;}let value=values[j];if(el.tagName==='SELECT'){const normal=value.trim().toLowerCase();const option=Array.from(el.options).find(o=>o.value.toLowerCase()===normal||o.textContent.trim().toLowerCase()===normal);if(!option){window.alert('Unknown dropdown value: '+value);return;}value=option.value;}edits.push({key:this.cellKey(el),before:el.value,after:value});}}
            this.write(edits);
        }
    }" x-on:inventory-sheet-row-added.window="$nextTick(() => { requestAnimationFrame(() => { const el = $root.querySelector('tbody tr.vx-sheet-new:last-child [data-sheet-cell=name]'); if(el) { el.focus({preventScroll:true}); el.scrollIntoView({block:'nearest',inline:'nearest'}); } }); })" x-init="$nextTick(() => { refreshGrid(); fitWorkspace(); })" x-on:resize.window="fitWorkspace()" x-on:inventory-sheet-reloaded.window="$nextTick(() => resetTools())" x-on:keydown="navigateCell($event)" x-on:paste="pasteCells($event)" x-on:input="track($event)" x-on:change="track($event)" x-on:focusin="if ($event.target.matches('[data-sheet-cell]')) selectCell($event.target)" x-on:click="if ($event.target.matches('[data-sheet-cell]')) selectCell($event.target,$event.shiftKey); const link=$event.target.closest('a[href]'); if(link && !link.target && (dirtyCells || $wire.rows.length>$wire.original.length || $wire.rows.some((row,i)=>row.is_active!==$wire.original[i]?.is_active)) && !window.confirm('Leave without saving spreadsheet changes?')) $event.preventDefault()">
        <div class="vx-sheet-toolbar vx-sheet-main-toolbar">
            <div class="vx-sheet-view-toggle" aria-label="Inventory view">
                <button type="button" class="vx-sheet-button" wire:click="switchView('catalog')"><x-heroicon-o-squares-2x2 class="h-4 w-4"/> Cards</button>
                <button type="button" class="vx-sheet-button" wire:click="switchView('table')"><x-heroicon-o-list-bullet class="h-4 w-4"/> Table</button>
                <span class="vx-sheet-button vx-sheet-view-active" aria-current="page"><x-heroicon-o-table-cells class="h-4 w-4"/> Spreadsheet</span>
            </div>
            <button type="button" class="vx-sheet-button" x-on:click="toolsOpen=!toolsOpen" x-bind:aria-expanded="toolsOpen"><x-heroicon-o-adjustments-horizontal class="h-4 w-4"/> Inventory actions</button>
            <span class="vx-sheet-spacer"></span>
            <button type="button" class="vx-sheet-button" x-on:click="expanded=!expanded; $nextTick(()=>fitWorkspace())" x-bind:aria-pressed="expanded"><x-heroicon-o-arrows-pointing-out class="h-4 w-4"/> <span x-text="expanded?'Collapse':'Expand'"></span></button>
            <button type="button" class="vx-sheet-button vx-sheet-add-top" wire:click="addRow" wire:loading.attr="disabled">+ Add row</button>
            <button type="button" class="vx-sheet-button" wire:click="addRows(5)" wire:loading.attr="disabled">+ 5 rows</button>
            <button type="button" class="vx-sheet-button" wire:click="discard" wire:confirm="Discard unsaved spreadsheet edits?" wire:loading.attr="disabled">Discard</button>
            <button type="button" class="vx-sheet-button vx-sheet-primary" wire:click="saveRows" wire:confirm="Save product changes? Edited average costs revalue current on-hand stock." wire:loading.attr="disabled">Save</button>
        </div>
        <div class="vx-sheet-toolbar vx-sheet-actions" x-show="toolsOpen" x-cloak>
            @unless(auth()->user()?->isStreamerAssistant())
                <button type="button" class="vx-sheet-button" x-on:click="Livewire.dispatchTo('inventory-recent-changes','vx-sheet-recent-changes')">Recent changes</button>
            @endunless
            @if(\App\Filament\Pages\InventoryScanner::canAccess())
                <a class="vx-sheet-button" href="{{ \App\Filament\Pages\InventoryScanner::getUrl() }}">Quick Scan</a>
            @endif
            @if(\App\Filament\Pages\ImportInventorySheet::canAccess())
                <a class="vx-sheet-button" href="{{ \App\Filament\Pages\ImportInventorySheet::getUrl() }}">Import Sheet</a>
            @endif
            @if(\App\Support\StockGate::canChangeAny())
                @if(\App\Filament\Resources\PalletResource::canAccess())<a class="vx-sheet-button" href="{{ \App\Filament\Resources\PalletResource::getUrl('index') }}">Receive</a>@endif
                <a class="vx-sheet-button" href="{{ \App\Filament\Resources\InventoryItemResource::getUrl('quick-add') }}">Quick Add</a>
            @endif
            @if(\App\Filament\Pages\InventoryReport::canAccess())
                <a class="vx-sheet-button" href="{{ \App\Filament\Pages\InventoryReport::getUrl() }}">View Report</a>
                @if(\App\Support\InventoryExportAccess::canExport())
                <a class="vx-sheet-button" href="{{ route('export.inventory-pdf') }}?download=1" target="_blank" rel="noopener">Report PDF</a>
                <a class="vx-sheet-button" href="{{ route('export.inventory-items') }}" target="_blank" rel="noopener">Export CSV</a>
                @endif
            @endif
            @if(auth()->user()?->isAdmin())
                <a class="vx-sheet-button" href="{{ route('export.inventory-prices') }}">Inventory &amp; Prices</a>
                @if(\App\Services\InventoryCountReset::canReset(auth()->user()))
                    <button class="vx-sheet-button vx-sheet-danger" type="button" wire:click="switchView('catalog')" title="Open the existing protected stock reset controls in Cards">Stock reset controls</button>
                @endif
            @endif
        </div>
        <div class="vx-sheet-toolbar vx-sheet-secondary">
            <select data-native-select aria-label="Warehouse" wire:key="warehouse-{{ $warehouse }}" x-on:change="const value=$event.target.value; $event.target.value=@js($warehouse); $wire.setSheetFilters(value,@js($stockFilter))">
                @foreach($this->warehouseOptions() as $id=>$name)<option value="{{ $id }}" @selected((string)$id===$warehouse)>{{ $name }}</option>@endforeach
            </select>
            <select data-native-select aria-label="Stock status" wire:key="stock-filter-{{ $stockFilter }}" x-on:change="const value=$event.target.value; $event.target.value=@js($stockFilter); $wire.setSheetFilters(@js($warehouse),value)">
                @foreach(['all'=>'All stock statuses','in'=>'In stock','low'=>'Low stock','out'=>'Out of stock'] as $value=>$label)<option value="{{ $value }}" @selected($stockFilter===$value)>{{ $label }}</option>@endforeach
            </select>

            <form wire:submit="searchRows" class="vx-sheet-search">
                <input type="search" wire:model="search" placeholder="Find any product, SKU, barcode, type…" aria-label="Search inventory">
                <button class="vx-sheet-button" type="submit">Find</button>
            </form>
            @if($appliedSearch !== '')<button type="button" class="vx-sheet-button" x-on:click="$wire.search = ''; $wire.searchRows()">Clear search</button>@endif
            
            <span class="vx-sheet-spacer"></span>
            <button type="button" class="vx-sheet-button" wire:click="goToPage({{ $page-1 }})" @disabled($page<=1) wire:loading.attr="disabled">Previous</button>
            <button type="button" class="vx-sheet-button" wire:click="goToPage({{ $page+1 }})" @disabled($page*static::PAGE_SIZE >= $total) wire:loading.attr="disabled">Next</button>
        </div>
        @if(count($selectedProducts))
        <div class="vx-sheet-toolbar vx-sheet-selection-tools">
            <strong>{{ count($selectedProducts) }} selected on this page</strong>
            <button type="button" class="vx-sheet-button" wire:click="clearProductSelection">Clear selection</button>
            @if(\App\Services\InventoryCountReset::canReset(auth()->user()))
                <button type="button" class="vx-sheet-button vx-sheet-danger" wire:click="mountAction('resetSelected')">Reset selected stock</button>
            @endif
        </div>
        @endif
        <div class="vx-sheet-toolbar vx-sheet-edit-tools">
            <button type="button" class="vx-sheet-button" x-on:click="undo()" x-bind:disabled="!undoStack.length">↶ Undo</button>
            <button type="button" class="vx-sheet-button" x-on:click="redo()" x-bind:disabled="!redoStack.length">↷ Redo</button>
            <button type="button" class="vx-sheet-button" x-on:click="fillDown()">Fill down</button>
            <label class="vx-sheet-percent">Price change % <input type="text" inputmode="decimal" x-model="bulkPercent" placeholder="10" aria-label="Target price percentage change"></label>
            <button type="button" class="vx-sheet-button" x-on:click="bulkPrices()">Apply %</button>
            <span class="vx-sheet-spacer"></span><span class="vx-sheet-dirty-count" x-text="dirtyCells+' edited cells'"></span>
        </div>
        <div class="vx-sheet-formula"><span class="vx-sheet-address" x-text="address"></span><strong>fx</strong><input aria-label="Selected cell value" x-model="cellValue" x-on:keydown.enter.prevent.stop="setValue()" x-bind:disabled="!active"><button type="button" class="vx-sheet-button" x-on:click="setValue()" x-bind:disabled="!active">Apply</button></div>
        @error('sheet') <div class="vx-sheet-error" role="alert">{{ $message }}</div> @enderror
        @error('rows') <div class="vx-sheet-error" role="alert">{{ $message }}</div> @enderror
        <div wire:loading class="vx-sheet-help" role="status">Working…</div>
        <div class="vx-sheet-scroll" tabindex="0" aria-label="Inventory spreadsheet grid">
            <table class="vx-sheet-table" data-vx-own-sticky>
                <thead><tr><th scope="col"><button type="button" wire:click="selectPage" title="Select all products on this page" aria-label="Select all products on this page"># ✓</button></th>
                    @foreach(['name'=>'Product name','sku'=>'SKU','barcode'=>'Barcode','category'=>'Category','product_type'=>'Type','sold_as'=>'Sale method','unit_cost'=>'Sheet / list cost','cost'=>'Avg / saved cost','sale_price'=>'Target price'] as $field=>$label)
                        @php $sortKey=$field==='cost'?'average_cost':$field; @endphp
                        <th scope="col" aria-sort="{{ $sortField===$sortKey ? ($sortDirection==='asc'?'ascending':'descending') : 'none' }}"><span class="vx-sheet-letter">{{ chr(65+$loop->index) }}</span><button type="button" class="vx-sheet-sort" wire:click="sortBy('{{ $sortKey }}')">{{ $label }} @if($sortField===$sortKey){{ $sortDirection==='asc'?'↑':'↓' }}@endif</button><span class="vx-sheet-resize" x-on:pointerdown="resizeColumn($event,{{ $loop->index+2 }})" aria-hidden="true"></span></th>
                    @endforeach
                    <th scope="col">On hand</th><th scope="col">Potential profit</th><th scope="col">Margin %</th><th scope="col">Active</th><th scope="col">Actions</th>
                </tr></thead>
                <tbody>
                    @foreach($rows as $i=>$row)
                        <tr data-stock-status="{{ !isset($original[$i]) ? 'new' : (($original[$i]['qty'] ?? 0) <= 0 ? 'empty' : 'stocked') }}" data-verified-zero="{{ isset($original[$i]) && $original[$i]['basis'] === 0.0 ? '1' : '0' }}" data-sheet-row="{{ ($page-1)*static::PAGE_SIZE+$i+2 }}" wire:key="sheet-row-{{ $row['id'] ?? 'new-'.$i }}" @class(['vx-sheet-new'=>!isset($original[$i])])>
                            <th scope="row">@if(isset($original[$i]))<input type="checkbox" wire:model.live="selectedProducts" value="{{ $original[$i]['id'] }}" aria-label="Select {{ $original[$i]['name'] }}">@else New @endif</th>
                            @foreach(['name'=>'Product name','sku'=>'SKU','barcode'=>'Barcode','category'=>'Category','product_type'=>'Type','sold_as'=>'Sale method','unit_cost'=>'List cost','cost'=>'Average or saved cost','sale_price'=>'Target price'] as $field=>$label)
                                <td>
                                @if(in_array($field,['product_type','sold_as']))
                                    <select data-native-select data-sheet-cell="{{ $field }}" data-initial="{{ $original[$i][$field] ?? '' }}" aria-label="{{ $label }} row {{ $i+1 }}" wire:model="rows.{{ $i }}.{{ $field }}">
                                        <option value="">— Select —</option>
                                        @foreach(($field==='product_type' ? $this->typeOptions() : $this->saleOptions()) as $value=>$optionLabel)
                                            <option value="{{ $value }}">{{ $optionLabel }}</option>
                                        @endforeach
                                    </select>
                                @else
                                <input type="text" @if(in_array($field,['unit_cost','cost','sale_price'])) inputmode="decimal" @endif
                                    data-sheet-cell="{{ $field }}" data-initial="{{ $original[$i][$field] ?? '' }}" aria-label="{{ $label }} row {{ $i+1 }}" wire:model="rows.{{ $i }}.{{ $field }}"
                                    @if($field==='cost' && !($row['cost_allowed'] ?? false)) disabled @endif
                                    placeholder="{{ $field==='name' ? 'Product name' : ($field==='sku' && !isset($original[$i]) ? 'Auto' : '—') }}"
                                    class="{{ $field==='name' ? 'vx-sheet-name' : '' }}">
                                @endif
                                @if($field==='cost' && isset($original[$i]) && ($original[$i]['qty'] ?? 0)<=0)
                                    <span class="vx-sheet-cost-source" title="No stock on hand. Potential margin uses saved cost or sheet/list cost.">Ref</span>
                                @endif
                                </td>
                            @endforeach
                            <td class="vx-sheet-readonly">
                                @if(isset($original[$i]) && ($original[$i]['display_qty'] ?? $original[$i]['qty'] ?? 0)<=0)<span class="vx-sheet-stock-badge">Out of stock</span>@else{{ number_format((float) ($original[$i]['display_qty'] ?? $original[$i]['qty'] ?? 0),2) }}@endif
                                @if(isset($original[$i]) && \App\Filament\Resources\InventoryItemResource::canManageStock())
                                    <button type="button" class="vx-sheet-row-action" wire:click="openReceipt({{ (int)$original[$i]['id'] }})" wire:loading.attr="disabled" title="Add stock" aria-label="Add stock to {{ $original[$i]['name'] }}">+ Stock</button>
                                @endif
                            </td>
                            @php
                                $basis = $row['cost'] ?? null;
                                if (($original[$i]['qty'] ?? 0)<=0) {
                                    $basis = (float)$basis>0 ? $basis : ((float)($row['unit_cost'] ?? 0)>0 ? $row['unit_cost'] : null);
                                } elseif ((float)$basis===0.0 && ($original[$i]['basis'] ?? null)!==0.0) {
                                    $basis = null;
                                }
                                $target = $row['sale_price'] ?? null;
                                $profit = is_numeric($basis) && is_numeric($target) ? (float)$target-(float)$basis : null;
                            @endphp
                            <td class="vx-sheet-readonly" data-sheet-profit>{{ $profit === null ? '—' : '$'.number_format($profit,2) }}</td>
                            <td class="vx-sheet-readonly" data-sheet-margin>{{ $profit !== null && (float)$target>0 ? number_format($profit/(float)$target*100,1).'%' : '—' }}</td>
                            <td class="vx-sheet-readonly"><input type="checkbox" aria-label="Active row {{ $i+1 }}" wire:model="rows.{{ $i }}.is_active"></td>
                            <td class="vx-sheet-row-actions">
                                @if(isset($original[$i]))
                                    <a class="vx-sheet-row-action" href="{{ \App\Filament\Resources\InventoryItemResource::getUrl('view',['record'=>$original[$i]['id']]) }}">View</a>
                                    <a class="vx-sheet-row-action" href="{{ \App\Filament\Resources\InventoryItemResource::getUrl('edit',['record'=>$original[$i]['id']]) }}">Edit</a>
                                    @if(\App\Filament\Resources\InventoryItemResource::canManageStock())
                                        <a class="vx-sheet-row-action" href="{{ \App\Filament\Resources\InventoryItemResource::getUrl('stock',['record'=>$original[$i]['id']]) }}">Adjust / move</a>
                                    @endif
                                    <button type="button" class="vx-sheet-row-action" wire:click="$dispatch('vx-open-item-history', {itemId: {{ (int)$original[$i]['id'] }}})">History</button>
                                    @if(\App\Filament\Resources\InventoryItemResource::canDeleteAny())
                                        <button type="button" class="vx-sheet-row-action vx-sheet-danger" wire:click="openDelete({{ (int)$original[$i]['id'] }})">Delete</button>
                                    @endif
                                @else <span class="vx-sheet-muted">Save first</span> @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <button class="vx-sheet-add-bottom" type="button" wire:click="addRow" wire:loading.attr="disabled">+ Add another product row</button>
        </div>
        <div class="vx-sheet-footer"><span class="vx-sheet-tab">Inventory</span><button type="button" class="vx-sheet-button" wire:click="addRow" wire:loading.attr="disabled" aria-label="Add product">+</button><span class="vx-sheet-spacer"></span><span>{{ number_format($total) }} products · Page {{ $page }} / {{ max(1, ceil($total / static::PAGE_SIZE)) }}</span></div>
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
    
        .vx-sheet-letter{display:block;font-size:10px;font-weight:600;letter-spacing:.08em;text-align:center;color:var(--sheet-muted);padding-bottom:3px}
        .vx-sheet-sort{display:block;width:100%;text-align:left;font:inherit;white-space:nowrap;padding-right:10px}
        .vx-sheet-resize{position:absolute;right:0;top:0;width:8px;height:100%;cursor:col-resize;touch-action:none}
        .vx-sheet-table td input:not([type=checkbox]),.vx-sheet-table td select{max-width:100%;box-sizing:border-box}
        .vx-sheet-table td.vx-sheet-selected{box-shadow:inset 0 0 0 1px #217346;background:#dcfce7}
        .vx-sheet-table td.vx-sheet-changed{background:#fef3c7}
        .dark .vx-sheet-table td.vx-sheet-selected{background:#14532d}
        .dark .vx-sheet-table td.vx-sheet-changed{background:#422006}
        .vx-sheet-table .vx-sheet-loss{color:#dc2626;font-weight:600}
        .dark .vx-sheet-table .vx-sheet-loss{color:#fca5a5}
        .vx-sheet-edit-tools{border-top:1px solid var(--sheet-border);font-size:12px}
        .vx-sheet-percent{display:flex;align-items:center;gap:6px}
        .vx-sheet-percent input,.vx-sheet-formula input{border:1px solid var(--sheet-border);background:var(--sheet-bg);color:var(--sheet-text);border-radius:4px;padding:6px 8px;min-width:0}
        .vx-sheet-percent input{width:80px}
        .vx-sheet-formula{display:flex;align-items:center;gap:8px;border:1px solid var(--sheet-border);padding:5px 8px;background:var(--sheet-head);border-radius:5px}
        .vx-sheet-address{min-width:54px;text-align:center;font-size:12px;font-weight:600}
        .vx-sheet-formula input{flex:1}
        .vx-sheet-dirty-count{font-size:12px;color:var(--sheet-muted)}
        @media(max-width:640px){.vx-sheet-percent input,.vx-sheet-formula input{font-size:16px}}
    
        .vx-sheet{--sheet-border:#d1d5db;--sheet-head:#f3f4f6;display:flex;flex-direction:column;gap:0;border:1px solid var(--sheet-border);background:var(--sheet-bg);border-radius:4px;position:relative;font-size:12px}
        .dark .vx-sheet{--sheet-border:#374151;--sheet-head:#1f2937}
        .vx-sheet .vx-sheet-toolbar{padding:4px 7px;gap:5px;border-bottom:1px solid var(--sheet-border);border-radius:0;background:var(--sheet-head);margin:0}
        .vx-sheet .vx-sheet-main-toolbar{background:var(--sheet-bg)}
        .vx-sheet .vx-sheet-button{min-height:28px;padding:3px 8px;font-size:12px;border-radius:4px;line-height:20px;white-space:nowrap;box-shadow:none}
        .vx-sheet .vx-sheet-search{flex:0 1 370px;min-width:160px}
        .vx-sheet .vx-sheet-search input,.vx-sheet .vx-sheet-percent input,.vx-sheet .vx-sheet-formula input{font-size:12px!important;min-height:26px!important;height:26px!important;padding:3px 7px!important;border-radius:3px!important}
        .vx-sheet .vx-sheet-formula{border:0;border-bottom:1px solid var(--sheet-border);border-radius:0;padding:3px 7px;gap:6px}
        .vx-sheet .vx-sheet-scroll{min-height:240px;height:calc(100dvh - 300px);max-height:none;overflow:auto;border:0;border-radius:0;scroll-padding-top:42px}
        .vx-sheet .vx-sheet-table{font:12px Arial,sans-serif;line-height:1.2;border-spacing:0}
        .vx-sheet .vx-sheet-table thead th{padding:3px 6px!important;height:38px;vertical-align:middle;border-bottom:2px solid #9ca3af}
        .vx-sheet .vx-sheet-letter{font-size:10px;padding:0 0 3px;border-bottom:1px solid var(--sheet-border);margin:0 -6px 3px}
        .vx-sheet .vx-sheet-table tbody th{padding:2px 4px!important;text-align:center;font-size:11px;font-weight:400}
        .vx-sheet .vx-sheet-table tbody td{height:25px;padding:0!important;vertical-align:middle}
        .vx-sheet .vx-sheet-table input:not([type=checkbox]){width:102px;height:25px!important;min-height:25px!important;max-height:25px!important;padding:2px 5px!important;border:0!important;border-radius:0!important;box-shadow:none!important;font:inherit!important;background:transparent!important}
        .vx-sheet .vx-sheet-table input.vx-sheet-name{width:240px}
        .vx-sheet .vx-sheet-table input[inputmode=decimal]{text-align:right;width:88px;font-variant-numeric:tabular-nums}
        .vx-sheet .vx-sheet-table td select{width:102px;height:21px!important;min-height:21px!important;max-height:21px!important;margin:1px 3px;padding:0 18px 0 6px!important;border:0!important;border-radius:12px!important;background-color:#e5e7eb!important;background-size:12px!important;background-position:right 4px center!important;font:inherit!important;box-shadow:none!important}
        .dark .vx-sheet .vx-sheet-table td select{background-color:#374151!important}
        .vx-sheet .vx-sheet-table td.vx-sheet-readonly{padding:2px 6px!important;font-variant-numeric:tabular-nums}
        .vx-sheet .vx-sheet-table td input:focus,.vx-sheet .vx-sheet-table td select:focus{outline:2px solid #2563eb!important;outline-offset:-2px!important}
        .vx-sheet .vx-sheet-table tr>:nth-child(2){left:36px}
        .vx-sheet .vx-sheet-table>tbody>tr>th:first-child,.vx-sheet .vx-sheet-table>thead>tr>th:first-child{width:36px;min-width:36px;max-width:36px}
        .vx-sheet-footer{display:flex;align-items:center;gap:8px;padding:3px 8px;border-top:1px solid var(--sheet-border);background:var(--sheet-head);font-size:11px;color:var(--sheet-muted)}
        .vx-sheet-tab{padding:6px 12px;color:#6d28d9;background:var(--sheet-bg);border-top:2px solid #7c3aed;font-weight:700}
        .dark .vx-sheet-tab{color:#c4b5fd}
        @media(min-width:1024px){.fi-main:has(.vx-sheet){max-width:none!important;padding-inline:12px!important}.fi-page:has(.vx-sheet) .fi-header{display:none!important}.fi-page:has(.vx-sheet) .fi-page-content{gap:0!important}}
        @media(max-width:640px){.vx-sheet .vx-sheet-button{min-height:40px}.vx-sheet .vx-sheet-scroll{height:60dvh}.vx-sheet .vx-sheet-table input:not([type=checkbox]),.vx-sheet .vx-sheet-table td select{font-size:16px!important;height:40px!important;min-height:40px!important;max-height:40px!important}.vx-sheet .vx-sheet-table tbody td{height:42px}.vx-sheet .vx-sheet-table input.vx-sheet-name{width:170px}.vx-sheet .vx-sheet-search input,.vx-sheet .vx-sheet-percent input,.vx-sheet .vx-sheet-formula input{font-size:16px!important}}
    
        /* Dedicated desktop worksheet: only the grid scrolls. */
        .vx-sheet .vx-sheet-table td select[data-native-select]{appearance:auto!important;background-image:none!important;display:inline-block!important;visibility:visible!important;position:static!important;opacity:1!important;pointer-events:auto!important;padding-right:3px!important}
        .vx-sheet .vx-sheet-table .vx-picker-trigger{display:none!important}
        @media(min-width:1024px){
            .fi-main:has(.vx-sheet){max-width:none!important;width:100%!important;padding:4px 8px 0!important;margin:0!important}
            .fi-page:has(.vx-sheet){gap:0!important;padding:0!important;margin:0!important}
            .fi-page:has(.vx-sheet) .fi-header,.fi-page:has(.vx-sheet) .fi-breadcrumbs,.fi-page:has(.vx-sheet) .vx-inventory-page-nav{display:none!important}
            .fi-page:has(.vx-sheet) .fi-page-content{gap:0!important;padding:0!important;margin:0!important}
            .vx-sheet{height:var(--sheet-height,calc(100dvh - 140px));min-height:320px;max-height:none;overflow:hidden;border-radius:0}
            .vx-sheet .vx-sheet-toolbar,.vx-sheet .vx-sheet-formula,.vx-sheet-footer{flex-shrink:0}
            .vx-sheet .vx-sheet-scroll{flex:1 1 0;min-height:0;height:auto;max-height:none}
            .vx-sheet .vx-sheet-table{min-width:100%;width:max-content;font-size:12px}
            .vx-sheet .vx-sheet-table input.vx-sheet-name{width:205px}
            .vx-sheet .vx-sheet-table input[data-sheet-cell=sku]{width:103px}
            .vx-sheet .vx-sheet-table input[data-sheet-cell=barcode]{width:78px}
            .vx-sheet .vx-sheet-table input[data-sheet-cell=category]{width:75px}
            .vx-sheet .vx-sheet-table select[data-sheet-cell=product_type]{width:75px}
            .vx-sheet .vx-sheet-table select[data-sheet-cell=sold_as]{width:85px}
            .vx-sheet .vx-sheet-table input[inputmode=decimal]{width:76px}
            .vx-sheet .vx-sheet-table thead th{padding:3px 4px!important;font-size:11px}
            .vx-sheet .vx-sheet-sort{padding-right:7px}
            .vx-sheet .vx-sheet-letter{margin-inline:-4px}
        }
    
        .vx-sheet-stock-badge{display:inline-block;padding:2px 5px;border-radius:3px;background:#fee2e2;color:#991b1b;font-size:10px;font-weight:600;white-space:nowrap}
        .dark .vx-sheet-stock-badge{background:#450a0a;color:#fecaca}
        .vx-sheet-cost-source{font-size:9px;color:var(--sheet-muted);padding-right:3px}
        @media(min-width:1024px){
            .vx-sheet{position:fixed!important;inset:var(--sheet-top,112px) 0 0!important;z-index:35;height:auto!important;min-height:0!important;max-width:none!important;width:auto!important;border:0!important}
            .vx-sheet .vx-sheet-toolbar{padding:2px 5px;gap:4px}
            .vx-sheet .vx-sheet-button{min-height:24px;padding:1px 6px;line-height:18px}
            .vx-sheet .vx-sheet-formula{padding:2px 5px}
            .vx-sheet .vx-sheet-table tbody td{height:22px}
            .vx-sheet .vx-sheet-table input:not([type=checkbox]){height:22px!important;min-height:22px!important;max-height:22px!important}
            .vx-sheet .vx-sheet-table td select{height:19px!important;min-height:19px!important;max-height:19px!important;margin-block:0}
            .vx-sheet .vx-sheet-scroll{flex:1 1 0;min-height:0;height:auto!important}
            .vx-sheet-footer{padding:1px 6px}
        }
    
        .vx-sheet-view-toggle{display:flex;align-items:center;gap:2px;background:var(--sheet-head);padding:3px;border-radius:8px}
        .vx-sheet .vx-sheet-view-toggle .vx-sheet-button{gap:5px;border-color:transparent;background:transparent}
        .vx-sheet .vx-sheet-view-toggle .vx-sheet-view-active{color:#6d28d9;background:#ede9fe;font-weight:700}
        .dark .vx-sheet .vx-sheet-view-toggle .vx-sheet-view-active{background:#31234d;color:#ddd6fe}
        .vx-sheet .vx-sheet-main-toolbar{background:var(--sheet-bg);padding:6px;gap:6px}
        .vx-sheet .vx-sheet-actions{padding:5px 7px;background:var(--sheet-head)}
        .vx-sheet .vx-sheet-danger{color:#b91c1c}
        .dark .vx-sheet .vx-sheet-danger{color:#fca5a5}
        @media(min-width:1024px){
            .vx-sheet:not(.vx-sheet-expanded){position:relative!important;inset:auto!important;z-index:auto;height:max(420px,calc(100dvh - var(--sheet-top,112px) - 42px))!important;width:100%!important;border:1px solid var(--sheet-border)!important;border-radius:10px}
            .vx-sheet.vx-sheet-expanded{position:fixed!important;inset:var(--sheet-top,112px) 0 0!important}
            .fi-main:has(.vx-sheet){padding:6px 12px!important}
        }
        @media(max-width:1023px){.vx-sheet-expanded{position:fixed!important;inset:0!important;z-index:90;height:var(--vx-visible-height,100dvh)!important;border-radius:0;padding-top:env(safe-area-inset-top);padding-bottom:env(safe-area-inset-bottom)}.vx-sheet-expanded .vx-sheet-scroll{flex:1;min-height:0;height:auto;max-height:none}}
    </style>
    <livewire:inventory-quick-stock-modal wire:key="spreadsheet-receipt-modal" />
    <livewire:inventory-item-history wire:key="spreadsheet-history-modal" />
    <livewire:inventory-recent-changes wire:key="spreadsheet-recent-changes" />
    <style>
        .vx-sheet-secondary select{max-width:180px;min-height:28px;border:1px solid var(--sheet-border);border-radius:5px;background:var(--sheet-bg);color:var(--sheet-text);font-size:12px;padding:3px 6px}
        .vx-sheet-row-action{display:inline-flex;align-items:center;color:#6d28d9;font-weight:600;font-size:11px;padding:3px 5px;white-space:nowrap}
        .dark .vx-sheet-row-action{color:#c4b5fd}
        .vx-sheet-row-action:hover{text-decoration:underline}
        .vx-sheet-row-actions{white-space:nowrap}
        .vx-sheet-muted{color:var(--sheet-muted);font-size:11px}
        @media(max-width:640px){.vx-sheet-secondary select{font-size:16px;min-height:44px}.vx-sheet-row-action{min-height:44px}}

        /* Keep the normal sheet inside the viewport, not below the page's
           Back/header wrapper. The grid is the only vertical scroll region. */
        @media(min-width:1024px){
            .vx-sheet:not(.vx-sheet-expanded){
                position:fixed!important;
                inset:calc(var(--sheet-top,112px) + 6px) 8px 6px calc(var(--sheet-left,0px) + 8px)!important;
                z-index:35!important;height:auto!important;min-height:0!important;
                width:auto!important;max-width:none!important;
            }
            .vx-sheet.vx-sheet-expanded{left:var(--sheet-left,0px)!important}
            .vx-sheet .vx-sheet-toolbar{padding:3px 6px!important;gap:4px!important;min-height:0!important}
            .vx-sheet .vx-sheet-main-toolbar{padding:4px 6px!important}
            .vx-sheet .vx-sheet-view-toggle{padding:1px!important}
            .vx-sheet .vx-sheet-secondary select[data-native-select]{
                height:28px!important;min-height:28px!important;max-height:28px!important;
                padding:2px 6px!important;appearance:auto!important;background-image:none!important;
            }
            .vx-sheet .vx-sheet-search input,.vx-sheet .vx-sheet-formula input,.vx-sheet .vx-sheet-percent input{
                height:26px!important;min-height:26px!important;max-height:26px!important;padding-block:2px!important;
            }
            .vx-sheet .vx-sheet-secondary,.vx-sheet .vx-sheet-edit-tools{line-height:1.2!important}
            .vx-sheet .vx-sheet-formula{padding:2px 6px!important;min-height:0!important}
            .vx-sheet .vx-sheet-scroll{flex:1 1 0!important;min-height:0!important;max-height:none!important;height:auto!important;overflow:auto!important}
            .vx-sheet .vx-sheet-table tbody td,.vx-sheet .vx-sheet-table tbody th{height:24px!important;padding-block:0!important}
            .vx-sheet .vx-sheet-table tbody td.vx-sheet-readonly{padding-block:0!important}
            .vx-sheet .vx-sheet-add-bottom{display:none}
            .vx-sheet .vx-sheet-footer{min-height:24px;padding:1px 6px!important}
            .vx-sheet .vx-sheet-tab{padding:2px 8px!important}
        }

        /* VortexOps worksheet theme: brand chrome, restrained data surfaces. */
        .vx-sheet{
            --sheet-bg:#fff;--sheet-head:#f5f0fc;--sheet-border:#e1d8ef;
            --sheet-text:#261b39;--sheet-muted:#665875;--sheet-accent:#6d28d9;
            --sheet-hover:#f6f0ff;--sheet-alt:#fbf9fe;--sheet-select:#ede2ff;
            --sheet-chip:#eee6fa;--sheet-chip-text:#50317e;
            border-radius:12px!important;box-shadow:0 6px 24px #29164014;
        }
        .dark .vx-sheet{
            --sheet-bg:#1d162b;--sheet-head:#2e2342;--sheet-border:#443455;
            --sheet-text:#f0eaf8;--sheet-muted:#c4b5d5;--sheet-accent:#c4a4ff;
            --sheet-hover:#322246;--sheet-alt:#231a32;--sheet-select:#493268;
            --sheet-chip:#3d2c54;--sheet-chip-text:#e0d0ff;
        }
        .vx-sheet .vx-sheet-main-toolbar{
            background:linear-gradient(105deg,#291640,#412363)!important;
            color:#fff;border-bottom-color:#57377a;
        }
        .vx-sheet .vx-sheet-main-toolbar .vx-sheet-button{
            background:#ffffff0d;color:#f5eeff;border-color:#ffffff30;
            border-radius:6px;gap:4px;
        }
        .vx-sheet .vx-sheet-main-toolbar .vx-sheet-button:hover{background:#ffffff20}
        .vx-sheet .vx-sheet-main-toolbar .vx-sheet-primary{
            background:#7c3aed!important;color:#fff!important;border-color:#a78bfa!important;
        }
        .vx-sheet .vx-sheet-main-toolbar .vx-sheet-add-top{color:#fff;border-color:#a78bfa;background:#ffffff16}
        .vx-sheet .vx-sheet-view-toggle{background:#180d2a55;border:1px solid #ffffff24;border-radius:7px}
        .vx-sheet .vx-sheet-view-toggle .vx-sheet-button{border-color:transparent}
        .vx-sheet .vx-sheet-view-toggle .vx-sheet-view-active{background:#eee5ff!important;color:#492179!important}
        .vx-sheet .vx-sheet-toolbar:not(.vx-sheet-main-toolbar),.vx-sheet .vx-sheet-formula{background:var(--sheet-head)}
        .vx-sheet .vx-sheet-toolbar:not(.vx-sheet-main-toolbar) .vx-sheet-button{
            border-color:var(--sheet-border);border-radius:6px;color:var(--sheet-text);background:var(--sheet-bg);
        }
        .vx-sheet .vx-sheet-toolbar:not(.vx-sheet-main-toolbar) .vx-sheet-button:not(:disabled):hover{
            background:var(--sheet-select);color:var(--sheet-accent);
        }
        .vx-sheet .vx-sheet-toolbar .vx-sheet-danger{color:#b91c1c!important}
        .dark .vx-sheet .vx-sheet-toolbar .vx-sheet-danger{color:#fca5a5!important}
        .vx-sheet .vx-sheet-table{font-family:inherit;font-size:12px}
        .vx-sheet .vx-sheet-table>thead>tr>th{
            background:var(--sheet-head)!important;color:var(--sheet-text)!important;border-bottom:2px solid #b69bdc!important;
        }
        .vx-sheet .vx-sheet-letter{color:var(--sheet-accent);border-color:var(--sheet-border)}
        .vx-sheet .vx-sheet-table tbody tr{background:var(--sheet-bg)}
        .vx-sheet .vx-sheet-table tbody tr:nth-child(even){background:var(--sheet-alt)}
        .vx-sheet .vx-sheet-table tbody tr:hover{background:var(--sheet-hover)}
        .vx-sheet .vx-sheet-table tbody tr>:nth-child(2){background:var(--sheet-bg)}
        .vx-sheet .vx-sheet-table tbody tr:nth-child(even)>:nth-child(2){background:var(--sheet-alt)}
        .vx-sheet .vx-sheet-table tbody tr:hover>:nth-child(2){background:var(--sheet-hover)}
        .vx-sheet .vx-sheet-table tbody tr>th:first-child{background:var(--sheet-head);color:var(--sheet-muted)}
        .vx-sheet .vx-sheet-table tbody td.vx-sheet-readonly{background:transparent;color:var(--sheet-text)}
        .vx-sheet .vx-sheet-table td select[data-native-select]{
            background-color:var(--sheet-chip)!important;color:var(--sheet-chip-text)!important;
            border-radius:5px!important;
        }
        .vx-sheet .vx-sheet-table td input:focus,.vx-sheet .vx-sheet-table td select:focus{
            outline:2px solid var(--sheet-accent)!important;outline-offset:-2px!important;
        }
        .vx-sheet .vx-sheet-table tbody tr td.vx-sheet-selected{
            background:var(--sheet-select)!important;box-shadow:inset 0 0 0 1px var(--sheet-accent)!important;
        }
        .vx-sheet .vx-sheet-table tbody tr td.vx-sheet-changed{background:#fef3c7!important;color:#5a390a!important}
        .dark .vx-sheet .vx-sheet-table tbody tr td.vx-sheet-changed{background:#493415!important;color:#fff0bd!important}
        .vx-sheet input[type=checkbox]{accent-color:#7c3aed}
        .vx-sheet .vx-sheet-row-action{color:var(--sheet-accent);border-radius:4px}
        .vx-sheet .vx-sheet-row-action:hover{background:var(--sheet-select);text-decoration:none}
        .vx-sheet .vx-sheet-stock-badge{border-radius:5px;font-weight:600}
        .vx-sheet .vx-sheet-footer{background:var(--sheet-head);color:var(--sheet-muted)}
        .vx-sheet .vx-sheet-tab{color:var(--sheet-accent);border-top-color:var(--sheet-accent)}
        .vx-sheet .vx-sheet-button:focus-visible,.vx-sheet .vx-sheet-row-action:focus-visible,
        .vx-sheet .vx-sheet-toolbar input:focus-visible,.vx-sheet .vx-sheet-toolbar select:focus-visible{
            outline:2px solid var(--sheet-accent);outline-offset:1px;
        }
        .vx-sheet .vx-sheet-main-toolbar .vx-sheet-button:focus-visible{outline-color:#ddd0ff}
        .vx-sheet .vx-sheet-scroll{scrollbar-color:#ad96ca var(--sheet-head)}
        @media(min-width:1024px){
            .vx-sheet:not(.vx-sheet-expanded){border:1px solid var(--sheet-border)!important}
            .vx-sheet.vx-sheet-expanded{border-radius:0!important}
        }
    </style>
</x-filament-panels::page>
