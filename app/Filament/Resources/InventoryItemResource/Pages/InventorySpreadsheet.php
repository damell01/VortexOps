<?php

namespace App\Filament\Resources\InventoryItemResource\Pages;

use App\Filament\Resources\InventoryItemResource;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Services\InventoryAverageCostAdjustment;
use Filament\Resources\Pages\Page;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class InventorySpreadsheet extends Page
{
    protected static string $resource = InventoryItemResource::class;
    protected static ?string $title = 'Inventory Spreadsheet';
    public function getView(): string { return 'filament.resources.inventory-item-resource.pages.inventory-spreadsheet'; }

    public array $rows = [];
    #[Locked] public array $original = [];
    #[Locked] public int $page = 1;
    #[Locked] public int $total = 0;
    public string $search = '';
    #[Locked] public string $warehouse = 'all';
    #[Locked] public string $stockFilter = 'all';

    public function warehouseOptions(): array
    {
        $allowed = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
        return ['all'=>'All permitted locations'] + InventoryLocation::query()
            ->when($allowed !== null, fn ($q) => $q->whereIn('id',$allowed))
            ->where('status','active')->orderBy('name')->pluck('name','id')->all();
    }

    public function setSheetFilters(string $warehouse, string $stock): void
    {
        $this->authorizeSheet();
        if (!array_key_exists($warehouse,$this->warehouseOptions()) || !in_array($stock,['all','in','low','out'],true)) return;
        if ($this->dirtyCount()) {
            Notification::make()->title('Save or discard edits before filtering')->warning()->send();
            return;
        }
        $this->warehouse=$warehouse;
        $this->stockFilter=$stock;
        $this->page=1;
        $this->loadRows();
    }

    private function quantityQuery()
    {
        $ids=\App\Support\InventoryVisibility::shownLocationIdsFor(auth()->user());
        if ($this->warehouse !== 'all') $ids=array_values(array_intersect($ids,[(int)$this->warehouse]));
        return \App\Models\InventoryStock::query()->whereColumn('inventory_item_id','products.id')->whereIn('inventory_location_id',$ids)->selectRaw('COALESCE(SUM(quantity),0)');
    }

    #[Locked] public string $appliedSearch = '';
    #[Locked] public string $sortField = 'name';
    #[Locked] public string $sortDirection = 'asc';
    private const SORTABLE = ['name','sku','barcode','category','product_type','sold_as','unit_cost','average_cost','sale_price','is_active'];
    public const PAGE_SIZE = 50;
    private const FIELDS = ['name','sku','barcode','category','product_type','sold_as','unit_cost','cost','sale_price','is_active'];

    public static function canAccess(array $parameters = []): bool
    {
        return InventoryItemResource::canAccess() && InventoryItemResource::canCreate();
    }

    private function authorizeSheet(): void { abort_unless(static::canAccess(), 403); }

    public function mount(): void
    {
        $this->authorizeSheet();
        $q = request()->query('q', '');
        $this->search = is_string($q) ? mb_substr($q, 0, 255) : '';
        $this->appliedSearch = $this->search;
        $warehouse=request()->query('warehouse','all');
        if (is_string($warehouse) && array_key_exists($warehouse,$this->warehouseOptions())) $this->warehouse=$warehouse;
        $stock=request()->query('stock','all');
        if (is_string($stock) && in_array($stock,['all','in','low','out'],true)) $this->stockFilter=$stock;
        session()->put('inventory.preferred_view','spreadsheet');
        $this->loadRows();
    }

    public function switchView(string $mode): void
    {
        $this->authorizeSheet();
        if (!in_array($mode, ['catalog','table'], true)) return;
        if ($this->dirtyCount()) {
            Notification::make()->title('Save or discard spreadsheet edits before switching views')->warning()->send();
            return;
        }
        session()->put('inventory.preferred_view',$mode);
        $this->redirect(InventoryItemResource::getUrl('index', ['view'=>$mode,'q'=>$this->appliedSearch,'stock'=>$this->stockFilter==='all'?null:$this->stockFilter]));
    }

    private function query()
    {
        return InventoryItemResource::getEloquentQuery()->whereNull('products.deleted_at');
    }

    private function snapshot(InventoryItem $item): array
    {
        $qty = (float) ($item->stock_sum_quantity ?? 0);
        return [
            'id' => $item->id, 'name' => $item->name, 'sku' => $item->sku,
            'barcode' => $item->barcode, 'category' => $item->category,
            'product_type' => $item->product_type, 'sold_as' => $item->sold_as,
            'unit_cost' => $item->unit_cost, 'cost' => $item->average_cost,
            'sale_price' => $item->sale_price, 'is_active' => (bool) $item->is_active,
            'qty' => $qty, 'display_qty' => (float) ($item->sheet_quantity ?? $qty), 'basis' => $item->costBasis(),
            'cost_allowed' => InventoryAverageCostAdjustment::canAdjustVisibleStock($item),
        ];
    }

    private function loadRows(): void
    {
        $this->authorizeSheet();
        if (!array_key_exists($this->warehouse,$this->warehouseOptions())) $this->warehouse='all';
        $quantity=$this->quantityQuery();
        $query = $this->query()->addSelect(['sheet_quantity'=>$quantity]);
        if ($this->stockFilter==='out') $query->whereRaw('('.$quantity->toSql().') <= 0',$quantity->getBindings());
        if (in_array($this->stockFilter,['in','low'],true)) {
            $query->whereRaw('('.$quantity->toSql().') > 0',$quantity->getBindings());
            if ($this->stockFilter==='low') $query->whereNotNull('products.reorder_level')->whereRaw('('.$quantity->toSql().') <= products.reorder_level',$quantity->getBindings());
            else $query->where(fn ($q)=>$q->whereNull('products.reorder_level')->orWhereRaw('('.$quantity->toSql().') > products.reorder_level',$quantity->getBindings()));
        }
        if (trim($this->appliedSearch) !== '') {
            $term = '%'.trim($this->appliedSearch).'%';
            $query->where(fn ($q) => $q->where('products.name','like',$term)
                ->orWhere('products.sku','like',$term)->orWhere('products.barcode','like',$term)
                ->orWhere('products.category','like',$term)
                ->orWhere('products.product_type','like',$term)
                ->orWhere('products.sold_as','like',$term));
        }
        $this->total = (clone $query)->count('products.id');
        $this->page = min(max(1,$this->page), max(1,(int) ceil($this->total/self::PAGE_SIZE)));
        $this->rows = $query->orderBy('products.'.$this->sortField, $this->sortDirection)->orderBy('products.id')
            ->forPage($this->page,self::PAGE_SIZE)->get()
            ->map(fn ($item) => $this->snapshot($item))->values()->all();
        $this->original = $this->rows;
        $this->selectedProducts = [];
        $this->dispatch('inventory-sheet-reloaded');
    }

    private function normalized(mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }

    private function changes(array $row, array $original): array
    {
        return array_filter(array_intersect_key($row, array_flip(self::FIELDS)),
            fn ($v,$k) => in_array($k, ['unit_cost','cost','sale_price'], true)
                ? ($this->normalized($v) === null || $this->normalized($original[$k] ?? null) === null
                    ? $this->normalized($v) !== $this->normalized($original[$k] ?? null)
                    : (!is_numeric($v) || (float)$v !== (float)$original[$k]))
                : (string)$this->normalized($v) !== (string)$this->normalized($original[$k] ?? null),
            ARRAY_FILTER_USE_BOTH);
    }

    public function dirtyCount(): int
    {
        $count = 0;
        foreach ($this->rows as $i => $row) {
            if (!isset($this->original[$i]) || $this->changes($row,$this->original[$i]) !== []) $count++;
        }
        return $count;
    }

    public function searchRows(): void
    {
        $this->authorizeSheet();
        if ($this->dirtyCount()) { Notification::make()->title('Save or discard edits before searching')->warning()->send(); return; }
        $this->validate(['search'=>'nullable|string|max:255']);
        $this->appliedSearch = $this->search;
        $this->page = 1;
        $this->loadRows();
    }

    public function sortBy(string $field): void
    {
        $this->authorizeSheet();
        if (!in_array($field, self::SORTABLE, true)) return;
        if ($this->dirtyCount()) {
            Notification::make()->title('Save or discard edits before sorting')->warning()->send();
            return;
        }
        $this->sortDirection = $this->sortField === $field && $this->sortDirection === 'asc' ? 'desc' : 'asc';
        $this->sortField = $field;
        $this->page = 1;
        $this->loadRows();
    }

    public function goToPage(int $page): void
    {
        $this->authorizeSheet();
        if ($this->dirtyCount()) { Notification::make()->title('Save or discard edits before changing pages')->warning()->send(); return; }
        $this->page = max(1,$page);
        $this->loadRows();
    }

    #[\Livewire\Attributes\On('inventory-stock-added')]
    public function refreshAfterReceipt(): void
    {
        $this->authorizeSheet();
        if ($this->dirtyCount()) {
            Notification::make()->title('Stock saved. Save or discard spreadsheet edits before refreshing.')->warning()->send();
            return;
        }
        $this->loadRows();
    }

    public function openReceipt(int $id): void
    {
        $this->authorizeSheet();
        abort_unless(InventoryItemResource::canManageStock(),403);
        $record=$this->query()->findOrFail($id);
        abort_unless(InventoryItemResource::canEdit($record),403);
        if ($this->dirtyCount()) {
            Notification::make()->title('Save or discard spreadsheet edits before adding stock')->warning()->send();
            return;
        }
        $this->dispatch('vx-sheet-open-receipt', productId: $record->id)->to(\App\Livewire\InventoryQuickStockModal::class);
    }

    public array $selectedProducts = [];
    #[Locked] public array $actionProductIds = [];

    public function selectPage(): void
    {
        $this->authorizeSheet();
        $this->selectedProducts = array_map('strval', array_column($this->original,'id'));
    }

    public function clearProductSelection(): void { $this->selectedProducts = []; }

    private function cleanSelection(): array
    {
        return array_values(array_intersect(array_map('intval',array_filter($this->selectedProducts,'is_scalar')), array_map('intval',array_column($this->original,'id'))));
    }

    private function requireCleanSheet(): void
    {
        $this->authorizeSheet();
        if ($this->dirtyCount()) throw ValidationException::withMessages(['sheet'=>'Save or discard spreadsheet edits before this action.']);
    }

    public function resetSelectedAction(): \Filament\Actions\Action
    {
        // One location at a time (the one picked above the sheet), and no typed
        // phrase: the reason and the confirm click are the safeguard.
        return \Filament\Actions\Action::make('resetSelected')
            ->label('Reset selected stock')->color('danger')->requiresConfirmation()
            ->visible(fn()=>\App\Services\InventoryCountReset::canReset(auth()->user()))
            ->modalHeading(fn()=> 'Reset stock at '.($this->warehouseOptions()[$this->warehouse] ?? 'this location').' for '.count($this->actionProductIds).' selected '.(count($this->actionProductIds)===1?'product':'products').'?')
            ->modalDescription('Only this location is reset. The same products keep their stock at every other location. Products, prices and historical payroll are preserved.')
            ->mountUsing(function (\Filament\Schemas\Schema $form): void {
                $this->requireCleanSheet();
                abort_unless(\App\Services\InventoryCountReset::canReset(auth()->user()),403);
                $this->actionProductIds=$this->query()->whereKey($this->cleanSelection())->pluck('products.id')->map(fn($id)=>(int)$id)->all();
                if (!$this->actionProductIds) throw ValidationException::withMessages(['sheet'=>'Select at least one product.']);
                if ($this->warehouse === 'all') throw ValidationException::withMessages(['sheet'=>'Pick a location above the sheet first. Reset selected stock clears one location at a time.']);
                $form->fill();
            })
            ->schema([
                \Filament\Forms\Components\Textarea::make('reason')->label('Reason for reset')->required()->minLength(3)->maxLength(500)->rows(2),
            ])
            ->action(function(array $data):void {
                $this->requireCleanSheet();
                abort_unless(\App\Services\InventoryCountReset::canReset(auth()->user()) && count($this->actionProductIds)>0,403);
                abort_unless($this->query()->whereKey($this->actionProductIds)->count('products.id')===count($this->actionProductIds),403);
                abort_if($this->warehouse === 'all' || ! array_key_exists($this->warehouse, $this->warehouseOptions()), 422);
                app(\App\Services\InventoryCountReset::class)->reset(auth()->user(),\App\Services\InventoryCountReset::SELECTED_CONFIRMATION,$data['reason'],$this->actionProductIds,(int)$this->warehouse);
                $this->actionProductIds=[];
                $this->loadRows();
                Notification::make()->title('Selected stock reset')->success()->send();
            });
    }

    public function deleteSheetProductAction(): \Filament\Actions\Action
    {
        return InventoryItemResource::deleteItemAction('deleteSheetProduct')
            ->before(function(array $arguments):void {
                $this->requireCleanSheet();
                $item=$this->query()->findOrFail((int)($arguments['product']??0));
                abort_unless(InventoryItemResource::canDelete($item),403);
            })
            ->after(fn()=> $this->loadRows());
    }

    public function openDelete(int $id): void
    {
        $this->requireCleanSheet();
        abort_unless(InventoryItemResource::canDelete($this->query()->findOrFail($id)),403);
        $this->mountAction('deleteSheetProduct',['product'=>$id]);
    }

    public function addRows(int $count = 1): void
    {
        $this->authorizeSheet();
        for ($i = 0; $i < min(100, max(1, $count)); $i++) {
            if (count($this->rows) >= 150) break;
            $this->addRow();
        }
    }

    public function typeOptions(): array
    {
        $base = ['box'=>'Box','pack'=>'Pack','case'=>'Case','single'=>'Single','bundle'=>'Bundle','tin'=>'Tin','other'=>'Other'];
        return $base + collect($this->original)->pluck('product_type')->filter()->unique()
            ->mapWithKeys(fn ($value) => [$value => ucfirst($value)])->all();
    }

    public function saleOptions(): array
    {
        return InventoryItem::soldAsOptions() + collect($this->original)->pluck('sold_as')->filter()->unique()
            ->mapWithKeys(fn ($value) => [$value => $value])->all();
    }

    public function addRow(): void
    {
        $this->authorizeSheet();
        if (count($this->rows) >= 150) return;
        $this->rows[] = array_fill_keys(self::FIELDS,null) + ['id'=>null,'qty'=>0,'basis'=>null,'cost_allowed'=>true];
        $this->rows[array_key_last($this->rows)]['is_active'] = true;
        $this->dispatch('inventory-sheet-row-added');
    }

    public function discard(): void { $this->authorizeSheet(); $this->resetErrorBag(); $this->loadRows(); }

    public function saveRows(): void
    {
        $this->authorizeSheet();
        $this->validate(['rows'=>'array|max:150','rows.*'=>'array']);
        $saved = 0;
        try {
            DB::transaction(function () use (&$saved) {
                foreach ($this->rows as $i => $row) {
                    $old = $this->original[$i] ?? null;
                    if ($old && !$this->changes($row,$old)) continue;
                    if (!$old && blank($row['name'] ?? null)) {
                        if (collect($row)->only(['sku','barcode','category','product_type','sold_as','unit_cost','cost','sale_price'])->filter(fn ($v)=>filled($v))->isEmpty()) continue;
                    }
                    $row = array_intersect_key($row, array_flip(self::FIELDS));
                    foreach ($row as $k => $v) {
                        if (is_string($v)) $row[$k] = trim($v) === '' ? null : trim($v);
                    }
                    $data = validator($row, [
                        'name'=>'required|string|max:255',
                        'sku'=>['nullable','string','max:100',Rule::unique('products','sku')->ignore($old['id'] ?? null)],
                        'barcode'=>'nullable|string|max:255', 'category'=>'nullable|string|max:255',
                        'product_type'=>'nullable|string|max:50','sold_as'=>'nullable|string|max:50',
                        'unit_cost'=>'nullable|numeric|min:0|max:999999.99',
                        'cost'=>'nullable|numeric|min:0|max:999999.9999',
                        'sale_price'=>'nullable|numeric|min:0|max:999999.99','is_active'=>'required|boolean',
                    ])->validate();
                    foreach ($data as $k => $v) $data[$k] = is_string($v) ? (trim($v)==='' ? null : trim($v)) : $v;
                    if (blank($data['name'])) throw new \RuntimeException('Product name is required.');
                    $cost = $data['cost'] ?? null;
                    unset($data['cost']);
                    if (!$old) {
                        abort_unless(InventoryItemResource::canCreate(),403);
                        if (blank($data['sku'] ?? null)) unset($data['sku']);
                        if ($cost !== null) {
                            abort_unless(auth()->user()?->isOwner() || auth()->user()?->hasAnyRole(['admin','super_admin']),403);
                            $data['average_cost'] = $cost;
                        }
                        $item = InventoryItem::create($data);
                        InventoryLocation::tieToMain($item->id);
                    } else {
                        $item = $this->query()->findOrFail($old['id']);
                        abort_unless(InventoryItemResource::canEdit($item),403);
                        $current = $this->snapshot($item);
                        if ($this->changes($current,$old)) throw new \RuntimeException('A product changed since loading the sheet. Discard and reload before saving.');
                        $patch = $this->changes($data,$old);
                        if (blank($data['sku'] ?? null)) throw new \RuntimeException('An existing SKU cannot be cleared.');
                        if ($this->changes(['cost'=>$cost],$old)) {
                            if ($cost === null) throw new \RuntimeException('Cost cannot be cleared. Use the existing cost adjustment workflow.');
                            $preview = app(InventoryAverageCostAdjustment::class)->preview($item);
                            if (abs($preview['quantity'] - $old['qty']) > 0.00005 || $preview['cost'] !== $old['basis']) throw new \RuntimeException('Stock or cost changed. Reload the sheet.');
                            app(InventoryAverageCostAdjustment::class)->adjust($item,(float)$cost,'Inventory spreadsheet update',$preview['cost'],$preview['quantity']);
                        }
                        $item = InventoryItem::query()->lockForUpdate()->findOrFail($old['id']);
                        abort_unless(InventoryItemResource::canEdit($item),403);
                        $latest = $this->snapshot($item);
                        $compare = array_diff_key($latest, ['cost'=>true]);
                        if ($this->changes($compare,$old)) throw new \RuntimeException('A product changed during saving. Reload and review.');
                        $item->fill($patch)->save();
                    }
                    $saved++;
                }
            });
        } catch (ValidationException $e) {
            $this->addError('sheet',collect($e->errors())->flatten()->first() ?? 'Check the edited rows.');
            return;
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            $this->addError('sheet','The batch could not be saved. Check duplicate SKUs or reload and retry. No batch changes were committed.');
            return;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $this->addError('sheet',$e->getMessage());
            return;
        }
        $this->resetErrorBag();
        $this->loadRows();
        Notification::make()->title("Saved {$saved} product(s)")->success()->send();
    }
}
