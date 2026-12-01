<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasModuleAccess;
use App\Filament\Resources\InventoryItemResource\Pages;
use App\Models\InventoryItem;
use App\Models\InventoryItemContent;
use App\Models\InventoryLocation;
use App\Models\InventoryStock;
use App\Models\Vendor;
use App\Services\InventoryService;
use App\Support\AdminModules;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Actions\Action as TableAction;
use pxlrbt\FilamentExcel\Actions\Tables\ExportBulkAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\QueryBuilder\Constraints\BooleanConstraint;
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Filament\QueryBuilder\Constraints\SelectConstraint;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\QueryBuilder;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use App\Support\NavVisibility;

class InventoryItemResource extends Resource
{
    use HasModuleAccess;

    protected static string $moduleSlug  = 'inventory';

    protected static ?string $model = InventoryItem::class;

    // Global search does substring LIKE, which can't use an index; cap results
    // low so ⌘K stays cheap on a very large catalogue.
    protected static int $globalSearchResultsLimit = 15;

    /**
     * InventoryItem (Product) is soft-deletable, so this never destroys
     * stock/movement history the way a hard delete would — but still block
     * while it holds real stock so it can't silently vanish from pickers
     * while units are still on hand.
     */
    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        // Stock on hand is handled by the shared delete action's explicit
        // write-off confirmation, not by denying authorization up front.
        return static::canDeleteAny() && $record instanceof InventoryItem && ! $record->trashed();
    }

    /**
     * Delete one item — from a card (`product` argument), a table row, or the
     * item's own page. Stock on hand is shown and must be written off on
     * purpose; the item is soft-deleted, so "Deleted items" can restore it.
     */
    public static function deleteItemAction(string $name = 'deleteItem'): Action
    {
        $resolve = fn ($record, array $arguments): ?InventoryItem => $record instanceof InventoryItem
            ? $record
            : (isset($arguments['product']) ? InventoryItem::find($arguments['product']) : null);
        $deleter = fn () => app(\App\Services\InventoryItemDeleter::class);
        $units = fn (float $n): string => rtrim(rtrim(number_format($n, 2), '0'), '.');

        return Action::make($name)
            ->label('Delete')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn ($record = null) => static::canDeleteAny() && ! ($record instanceof InventoryItem && $record->trashed()))
            ->modalIcon('heroicon-o-trash')
            ->modalHeading(fn ($record, array $arguments) => 'Delete '.($resolve($record, $arguments)?->name ?? 'this item').'?')
            ->modalDescription(function ($record, array $arguments) use ($resolve, $deleter, $units) {
                $item = $resolve($record, $arguments);
                if (! $item) return null;
                $by = $deleter()->stockByLocation($item);
                if ($by === []) return 'No stock on hand. It moves to Deleted items, where it can be restored.';
                $where = collect($by)->map(fn ($q, $loc) => $units($q).' at '.$loc)->join(', ');
                return "It still has stock: {$where}. Writing it off sets each location to 0 and records it in the inventory log.";
            })
            ->schema(function ($record, array $arguments) use ($resolve, $deleter, $units) {
                $item = $resolve($record, $arguments);
                $onHand = $item ? $deleter()->onHand($item) : 0;
                return array_values(array_filter([
                    $onHand > 0 ? Toggle::make('write_off')->label('Write off the '.$units($onHand).' units on hand')->accepted()->validationMessages(['accepted' => 'Turn this on to delete an item that still has stock.']) : null,
                    Textarea::make('reason')->label('Reason (optional)')->rows(2)->placeholder('e.g. Duplicate of another item'),
                ]));
            })
            ->modalSubmitActionLabel('Delete item')
            ->action(function ($record, array $arguments, array $data, $livewire) use ($resolve, $deleter, $units) {
                $item = $resolve($record, $arguments);
                abort_unless($item && static::canDelete($item), 403);
                try {
                    $written = $deleter()->delete($item, (bool) ($data['write_off'] ?? false), $data['reason'] ?? null);
                } catch (\DomainException $e) {
                    Notification::make()->title('Not deleted')->body($e->getMessage())->danger()->send();
                    return;
                }
                Notification::make()->title($item->name.' deleted')
                    ->body($written > 0 ? $units($written).' units written off. Restore it from Deleted items if this was a mistake.' : 'Restore it from Deleted items if this was a mistake.')
                    ->success()->send();
                if ($livewire instanceof \Filament\Resources\Pages\ViewRecord
                    || $livewire instanceof \Filament\Resources\Pages\EditRecord
                    || $livewire instanceof Pages\ViewInventoryItem) {
                    $livewire->redirect(static::getUrl('index'));
                }
            });
    }

    /**
     * The Add Stock sheet, shared by the cards and the item page: a quantity
     * stepper, cost per unit, the total it comes to, where it goes, the day it
     * arrived, and a note. Vendor, entry type and the barcode check sit under
     * "More options".
     *
     * @param  \Closure|null  $scan  starts a barcode check (cards only)
     */
    public static function addStockFields(?\Closure $scan = null): array
    {
        $step = fn (int $dir) => Action::make($dir > 0 ? 'qty_plus' : 'qty_minus')
            ->icon($dir > 0 ? 'heroicon-m-plus' : 'heroicon-m-minus')
            ->label($dir > 0 ? 'Add one' : 'Remove one')
            ->color('gray')
            ->action(fn (\Filament\Schemas\Components\Utilities\Set $set, \Filament\Schemas\Components\Utilities\Get $get) => $set('quantity', max(1, (float) $get('quantity') + $dir)));

        $more = [
            Select::make('movement_type')->label('Entry type')
                ->options(['opening' => 'Restock / received', 'adjustment' => 'Count correction', 'return' => 'Return'])
                ->default('opening')->required()->live(),
            Select::make('vendor_id')->label('Vendor')->options(fn () => \App\Models\Vendor::activeOptions())->searchable()->placeholder('Optional'),
        ];
        if ($scan) {
            $more[] = TextInput::make('barcode_check')->label('Barcode check')
                ->placeholder('Tap scan to verify this item')->readOnly()->dehydrated(false)
                ->suffixAction(Action::make('scan_quick_stock')->label('Scan')->icon('heroicon-o-qr-code')->color('primary')->action($scan));
        }

        return [
            \Filament\Schemas\Components\Grid::make(2)->schema([
                TextInput::make('quantity')->label('Quantity')->numeric()->required()->minValue(0.01)->default(1)
                    ->extraInputAttributes(['class' => 'text-center', 'inputmode' => 'decimal'])
                    ->prefixAction($step(-1))->suffixAction($step(1))
                    ->live(onBlur: true),
                TextInput::make('unit_cost')->label('Cost Per Unit')->numeric()->minValue(0)->prefix('
                    ->extraInputAttributes(['inputmode' => 'decimal'])
                    ->live(onBlur: true),
            ]),
            \Filament\Forms\Components\Placeholder::make('total_cost')->label('Total Cost')
                ->content(fn (\Filament\Schemas\Components\Utilities\Get $get) => '$' . number_format((float) $get('quantity') * (float) $get('unit_cost'), 2))
                ->extraAttributes(['class' => 'ivx-total-cost']),
            Select::make('location_id')->label('Location')
                ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))->required()->searchable(),
            \Filament\Forms\Components\DatePicker::make('received_at')->label('Received Date')
                ->default(now())->maxDate(now())->native(false)->displayFormat('M j, Y'),
            Textarea::make('reason')->label('Notes (Optional)')->rows(2)->placeholder('Add notes…'),
            \Filament\Schemas\Components\Section::make('More options')->schema($more)->collapsed()->compact(),
        ];
    }

    /** Book an Add Stock sheet's data in. */
    public static function bookAddStock(InventoryItem $record, array $data): InventoryLocation
    {
        $location = InventoryLocation::findOrFail((int) $data['location_id']);
        \App\Support\StockGate::authorize($location);
        $reason = trim((string) ($data['reason'] ?? ''));
        if (! empty($data['vendor_id'])) {
            $vendor = \App\Models\Vendor::find($data['vendor_id']);
            $reason = ($reason !== '' ? $reason . ' — ' : '') . 'From ' . ($vendor?->name ?? 'Unknown Vendor');
        }
        $cost = isset($data['unit_cost']) && $data['unit_cost'] !== null && $data['unit_cost'] !== '' ? (float) $data['unit_cost'] : null;

        if (($data['movement_type'] ?? 'opening') === 'opening' && ($cost === null || ! is_finite($cost) || $cost < 0)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['unit_cost' => 'Enter the actual receipt unit cost (0 if free).']);
        }

        app(InventoryService::class)->addStock(
            $record,
            $location,
            (float) $data['quantity'],
            $data['movement_type'] ?? 'opening',
            $reason !== '' ? $reason : null,
            $cost,
            filled($data['received_at'] ?? null) ? \Illuminate\Support\Carbon::parse($data['received_at']) : null,
        );

        return $location;
    }

    public static function restoreItemAction(): Action
    {
        return Action::make('restore_item')
            ->label('Restore')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->visible(fn ($record = null) => static::canDeleteAny() && $record instanceof InventoryItem && $record->trashed())
            ->action(function ($record) {
                app(\App\Services\InventoryItemDeleter::class)->restore((int) $record->getKey());
                Notification::make()->title($record->name.' restored')->success()->send();
            });
    }

    public static function canDeleteAny(): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        $user = auth()->user();
        return (bool) ($user?->isAdmin() || $user?->isOwner());
    }

    public static function canAccess(): bool
    {
        if (! AdminModules::isEnabled('inventory') || NavVisibility::isHiddenForUser(static::class, auth()->user())) return false;
        if (\App\Support\RoleAccess::grants(static::class)) return true;
        return parent::canAccess();
    }

    // No shouldRegisterNavigation() override. It ended in
    // parent::shouldRegisterNavigation(), and `parent::` is Filament's base
    // resource, not the trait — so it skipped the trait's rule and registered
    // the link without asking whether the page would open, which is how
    // fulfillment users got a link here that 403'd. Its other branch showed
    // streamers a link even with the inventory module off, which canAccess()
    // refuses. The trait derives the link from canAccess() for everyone.

    protected static function passesModuleAccessCheck(): bool
    {
        $user = auth()->user();
        return (bool) ($user?->isAdmin() || $user?->isOwner() || $user?->isFulfillmentAdmin() || $user?->isStreamer() || $user?->hasRole('streamer_assistant'));
    }

    public static function canCreate(): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        $user = auth()->user();
        return ($user?->isAdmin() ?? false) || ($user?->isOwner() ?? false);
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        // Inventory maintenance is admin-only. Streamers may view stock and
        // select existing products in their show reports, not edit stock.
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * Adding stock and moving it between locations. Admins and the owner;
     * streamer assistants only look stock up.
     */
    public static function canManageStock(): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        // Anyone who runs a location (App\Support\StockGate): the owner and
        // staff for Main, a streamer for their own shelf; nobody else.
        return \App\Support\StockGate::canChangeAny();
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-archive-box';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        // All users see it under the Inventory group
        return AdminModules::navigationGroupFor('inventory');
    }

    public static function getNavigationSort(): ?int
    {
        return 2;
    }

    public static function getNavigationLabel(): string
    {
        return 'All Inventory';
    }

    public static function getEloquentQuery(): Builder
    {
        // Quantities count only the locations this person is shown: for an
        // admin, the business's own (not streamers' shelves).
        $shown = \App\Support\InventoryVisibility::shownLocationIdsFor(auth()->user());
        $query = parent::getEloquentQuery()->withSum(['stock' => fn ($q) => $q->whereIn('inventory_location_id', $shown)], 'quantity');

        // This used to limit streamers to their own shelves, which meant they
        // could not see that a case existed anywhere else — and so could not
        // ask for one. What they can see is now a decision made in Settings
        // (Inventory → what streamers can see), with their own location always
        // included because it is theirs.
        $visible = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());

        if ($visible !== null) {
            return $query
                ->where(fn ($q) => $q->whereHas('stock', fn ($q) => $q->whereIn('inventory_location_id', $visible))
                    ->orWhereDoesntHave('stock', fn ($q) => $q->withoutGlobalScope('streamerLocationOverride')))
                ->distinct();
        }

        return $query;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['sku', 'name', 'category'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return $record->name;
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        // Lowercase keys are slots in the global-search override, not labels:
        // subtitle / status / tone / figure. See that view for the contract.
        $onHand = (int) ($record->stock_sum_quantity ?? 0);
        $state  = static::stockStatus($record);

        return array_filter([
            'subtitle' => filled($record->sku) ? 'SKU: ' . $record->sku : null,
            'status'   => match ($state) {
                'out'   => 'Out of Stock',
                'low'   => 'Low Stock',
                default => 'In Stock',
            },
            'tone' => match ($state) {
                'out'   => 'danger',
                'low'   => 'warning',
                default => 'success',
            },
            'figure' => number_format($onHand) . ' ' . \Illuminate\Support\Str::plural('unit', $onHand),
        ]);
    }

    /** Global search hits need the stock sum the details above read. */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->withSum('stock', 'quantity');
    }

    public static function form(Schema $schema): Schema
    {
        // Flat on edit. Create groups the same sections into wizard steps
        // via CreateInventoryItem::getSteps(), so there is one definition
        // of every field rather than two that drift apart.
        return $schema->components(static::formSections());
    }

    /** @return array<int, Section> */
    public static function formSections(): array
    {
        return [
            static::itemIdentificationSection(),
            static::containerSettingsSection(),
            static::classificationSection(),
            static::pricingSection(),
            static::notesSection(),
            static::initialStockSection(),
            static::stockByLocationSection(),
        ];
    }

    public static function itemIdentificationSection(): Section
    {
        return Section::make('Item Identification')
            ->icon('heroicon-o-identification')
            ->description('Name, SKU, and barcode for tracking and scanning')
            ->columnSpanFull()
            ->schema([
                // A photo settles "is this the right box" faster than any of
                // the text below it, and card product names are near-identical
                // by design. Disk named explicitly: the app default is `local`,
                // which the public symlink these are served through cannot see.
                \Filament\Forms\Components\FileUpload::make('image_path')
                    ->label('Photo')
                    // Deliberately not ->image() or ->imageEditor(). Both make
                    // Laravel re-read the Livewire temp file when the form is
                    // saved — validateImage() stats it for dimensions — and by
                    // then the upload has been consumed, which threw
                    // UnableToRetrieveMetadata and blocked the save entirely.
                    // acceptedFileTypes already restricts this to images, and
                    // this mirrors the pallet attachment upload that works.
                    ->disk(\App\Models\Product::IMAGE_DISK)
                    ->directory('products')
                    ->visibility('public')
                    ->maxSize(5120)
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                    ->helperText('Optional. Up to 5MB — or use Take Photo to capture one now.')
                    // Shrunk once it is safely stored. A phone writes several
                    // megabytes at 4000px and nothing here renders a product
                    // above a few hundred, so the rest is paid for on every
                    // backup and every page load for pixels no one sees.
                    ->saveUploadedFileUsing(function ($file, $component) {
                        $path = $file->store($component->getDirectory(), [
                            'disk'       => $component->getDiskName(),
                            'visibility' => 'public',
                        ]);

                        app(\App\Services\ImageCompressor::class)
                            ->compress($component->getDiskName(), $path);

                        return $path;
                    })
                    ->columnSpanFull(),
                \Filament\Schemas\Components\View::make('filament.components.photo-capture-button')
                    ->columnSpanFull(),
                Grid::make(3)->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->label('Item Name')
                        ->placeholder('e.g., 2024 Topps Chrome Box')
                        ->columnSpan(2),
                    Toggle::make('is_active')
                        ->label('Active')
                        ->default(true)
                        ->columnSpan(1)
                        ->helperText('Inactive items won\'t appear in dropdowns'),
                    TextInput::make('sku')
                        ->label('SKU')
                        ->unique(ignoreRecord: true)
                        ->maxLength(100)
                        ->default(fn () => \App\Models\Product::generateSku())
                        ->helperText('Auto-generated — edit to customize')
                        ->columnSpan(2)
                        ->suffixAction(
                            \Filament\Actions\Action::make('regenerate_sku')
                                ->icon('heroicon-o-arrow-path')
                                ->tooltip('Generate new SKU')
                                // Schemas\Components\Utilities\Set, not Forms\Set.
                                // Filament v5 moved it, and the old name still
                                // exists — so the type hint resolved, did not
                                // match what was passed, and 500'd on click.
                                ->action(function (\Filament\Schemas\Components\Utilities\Set $set) {
                                    $set('sku', \App\Models\Product::generateSku());
                                })
                        ),
                    TextInput::make('barcode')
                        ->label('Barcode/UPC')
                        ->unique(ignoreRecord: true)
                        ->maxLength(100)
                        ->helperText('Scan with camera, Bluetooth scanner, or type manually')
                        ->columnSpan(1)
                        ->suffixAction(
                            \Filament\Actions\Action::make('scan_barcode')
                                ->icon('heroicon-o-video-camera')
                                ->tooltip('Open camera scanner')
                                ->action(fn () => null) // Handled by inline JS
                                ->extraAttributes([
                                    'onclick' => "window.dispatchEvent(new Event('open-camera-scanner'))",
                                    'type' => 'button',
                                ])
                        ),
                ]),
            ]);
    }

    public static function containerSettingsSection(): Section
    {
        return Section::make('Container / Case Settings')
            ->icon('heroicon-o-cube')
            ->description('Define if this item is a container that holds other inventory items.')
            ->columnSpanFull()
            ->schema([
                // Two labelled choices rather than a toggle: "container or
                // not" is a decision about what the thing is, and a bare
                // switch gave no hint which way to go.
                Radio::make('is_container')
                    ->label('')
                    ->options([
                        1 => 'This is a container (case, box, pack)',
                        0 => 'This is a single item',
                    ])
                    ->descriptions([
                        1 => 'Holds individual items (SKUs) inside it. Recommended for cases, boxes, or packs.',
                        0 => 'Sold and tracked on its own.',
                    ])
                    ->default(0)
                    // The model casts this to a boolean, and the options above
                    // are keyed 1/0 — so an existing item loaded as false
                    // matched no option, rendered with neither choice selected,
                    // and submitted null. The column is NOT NULL, so saving any
                    // existing item then died on a constraint violation.
                    ->formatStateUsing(fn ($state) => $state === null ? null : (int) (bool) $state)
                    ->dehydrateStateUsing(fn ($state) => (bool) $state)
                    ->inline()
                    ->extraAttributes(['class' => 'vx-choice-cards'])
                    ->live(),
                Repeater::make('childContents')
                    ->relationship('childContents', modifyQueryUsing: fn ($query) => $query->with('childItem'))
                    ->label('Items Inside This Container')
                    ->visible(fn (Get $get) => $get('is_container'))
                    // Starts empty. A repeater defaults to one row, and the
                    // item inside it is required — so ticking "this is a
                    // container" produced a blank line that had to be filled
                    // before the item could be saved at all. A sealed case
                    // whose contents nobody has itemised yet is the ordinary
                    // situation, not an incomplete form.
                    ->defaultItems(0)
                    ->addActionLabel('Add Item Inside')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(12)->schema([
                            Select::make('child_inventory_item_id')
                                ->label('Item')
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search) => InventoryItem::where('is_active', true)
                                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                                        ->orWhere('sku', 'like', "%{$search}%"))
                                    ->whereNot('id', fn ($q) => $q->select('id')->from('products')->where('is_container', true)->limit(1))
                                    ->orderBy('name')
                                    ->limit(30)
                                    ->pluck('name', 'id')
                                    ->toArray())
                                ->getOptionLabelUsing(fn ($value) => InventoryItem::find($value)?->name)
                                ->required()
                                ->columnSpan(6)
                                ->createOptionForm([
                                    TextInput::make('name')->label('Item Name')->required(),
                                    TextInput::make('sku')->label('SKU')->required(),
                                    TextInput::make('barcode')->label('Barcode (optional)'),
                                ])
                                ->createOptionUsing(function (array $data) {
                                    return InventoryItem::create(array_merge($data, ['is_active' => true, 'is_container' => false]))->getKey();
                                }),
                            TextInput::make('quantity_per_parent')
                                ->label('Qty Inside')
                                ->numeric()
                                ->step(1)
                                ->default(1)
                                ->minValue(1)
                                ->required()
                                ->columnSpan(3),
                            TextInput::make('unit_type')
                                ->label('Unit Type')
                                ->placeholder('e.g., box, pack, bundle')
                                ->helperText('Describes what you\'re counting')
                                ->columnSpan(3),
                        ]),
                    ]),
            ]);
    }

    public static function classificationSection(): Section
    {
        return Section::make('Classification & Sourcing')
            ->icon('heroicon-o-rectangle-stack')
            ->description('Organize and track inventory by category and vendor')
            ->columnSpanFull()
            ->schema([
                Grid::make(2)->schema([
                    Select::make('category')
                        ->options(fn () => Cache::remember('filter:item_categories', 300, fn () => InventoryItem::whereNotNull('category')
                            ->distinct()->orderBy('category')->pluck('category', 'category')->toArray()))
                        ->getOptionLabelUsing(fn ($value) => $value)
                        ->searchable()
                        ->native(false)
                        ->placeholder('Select or create category...')
                        ->createOptionForm([
                            TextInput::make('category')
                                ->label('New category')
                                ->required()
                                ->maxLength(100),
                        ])
                        ->createOptionUsing(fn (array $data) => $data['category'])
                        ->helperText('Group items by type (e.g., Sports Cards, Autographs)'),
                    Select::make('preferred_vendor_id')
                        ->label('Preferred Vendor')
                        ->options(fn () => Vendor::activeOptions())
                        ->searchable()
                        ->nullable()
                        ->placeholder('No preferred vendor'),
                    // Free text underneath, so a value a vendor's sheet used
                    // that nobody here has seen still appears in the picker
                    // rather than being silently unselectable.
                    Select::make('sold_as')
                        ->label('Sold as')
                        ->options(fn () => InventoryItem::soldAsOptions() + Cache::remember(
                            'filter:item_sold_as',
                            300,
                            fn () => InventoryItem::whereNotNull('sold_as')
                                ->distinct()->orderBy('sold_as')->pluck('sold_as', 'sold_as')->toArray(),
                        ))
                        ->getOptionLabelUsing(fn ($value) => $value)
                        ->native(false)
                        ->nullable()
                        ->placeholder('Not set')
                        ->helperText('How this normally goes out on stream — auction, buy it now, or both.'),
                ]),
            ]);
    }

    public static function pricingSection(): Section
    {
        return Section::make('Pricing & Inventory Levels')
            ->icon('heroicon-o-currency-dollar')
            ->description('Set costs and reorder points')
            ->columnSpanFull()
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('unit_cost')
                        ->label('List Unit Cost ($)')
                        ->numeric()
                        ->prefix('$')
                        ->required()
                        ->default(0)
                        ->step(0.01)
                        ->helperText('Fallback cost when no receipts exist'),
                    TextInput::make('average_cost')
                        ->label('Current Avg Cost ($)')
                        ->numeric()
                        ->prefix('$')
                        ->formatStateUsing(fn ($state, $record) => $record
                            ? number_format((float) ($record->costBasis() ?? $state ?? 0), 4, '.', '')
                            : ($state ?? 0))
                        ->disabled(fn ($record) => $record !== null)
                        ->dehydrated(fn ($record) => $record === null)
                        ->default(0)
                        ->step(0.0001)
                        ->helperText('Current FIFO average cost. This is calculated from stock on hand and updates when costed stock is received or consumed.'),
                    TextInput::make('sale_price')
                        ->label('Sale Price / Target ($)')
                        ->numeric()
                        ->prefix('$')
                        ->minValue(0)
                        ->step(0.01)
                        ->placeholder('—')
                        ->helperText('What this should sell for'),
                    Placeholder::make('margin_potential')
                        ->label('Margin Potential')
                        ->content(function ($record, $get) {
                            $sale = (float) ($get('sale_price') ?? 0);
                            $cost = (float) ($get('average_cost') ?? 0) > 0
                                ? (float) $get('average_cost')
                                : (float) ($get('unit_cost') ?? 0);

                            if ($sale <= 0 || $cost <= 0) {
                                return 'Set a cost and a target to see this';
                            }

                            $margin = $sale - $cost;

                            return '$' . number_format($margin, 2)
                                . ' per unit  ·  ' . number_format(($margin / $sale) * 100, 1) . '%'
                                . ($margin < 0 ? '  ·  selling below cost' : '');
                        }),
                    TextInput::make('reorder_level')
                        ->numeric()
                        ->minValue(0)
                        ->label('Reorder Level (units)')
                        ->placeholder('0')
                        ->helperText('Alert when stock drops below this'),
                ]),
            ]);
    }

    public static function notesSection(): Section
    {
        return Section::make('Notes & Description')
            ->icon('heroicon-o-document-text')
            ->description('Additional details about this item')
            ->columnSpanFull()
            ->schema([
                Textarea::make('description')
                    ->rows(3)
                    ->placeholder('Brand, set, year, condition, or other details...')
                    ->columnSpanFull(),
                Textarea::make('notes')
                    ->rows(2)
                    ->placeholder('Internal notes for your team...')
                    ->columnSpanFull(),
            ]);
    }

    public static function initialStockSection(): Section
    {
        return Section::make('Initial Stock (Optional)')
            ->icon('heroicon-o-inbox-arrow-down')
            ->description('Add stock when creating this item')
            ->columnSpanFull()
            ->visible(fn (Get $get) => !$get('id'))
            ->schema([
                Grid::make(2)->schema([
                    Select::make('initial_stock_location_id')
                        ->label('Stock Location')
                        ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))
                        ->searchable()
                        ->dehydrated(false)
                        ->placeholder('Select location to add stock'),
                    TextInput::make('initial_stock_quantity')
                        ->label('Initial Quantity')
                        ->numeric()
                        ->minValue(0)
                        ->step(0.01)
                        ->dehydrated(false)
                        ->placeholder('0'),
                    TextInput::make('initial_stock_cost')
                        ->label('Stock Unit Cost ($)')
                        ->numeric()
                        ->prefix('$')
                        ->step(0.01)
                        ->dehydrated(false)
                        ->placeholder('Leave blank to use List Unit Cost'),
                ]),
            ]);
    }

    public static function stockByLocationSection(): Section
    {
        return Section::make('Stock by Location')
            ->icon('heroicon-o-map-pin')
            ->description('Current inventory levels by location')
            ->columnSpanFull()
            ->visible(fn (Get $get) => !!$get('id'))
            ->schema([
                Repeater::make('stock')
                    ->relationship('stock')
                    ->schema([
                        Grid::make(3)->schema([
                            // Was TextInput::make('location.name'), which
                            // rendered empty for every row: the repeater fills
                            // from the stock row's own attributes, and a dotted
                            // path there is read as a nested array key rather
                            // than as a relationship. inventory_location_id is
                            // a real column, so this resolves — and it reads
                            // every location, not just active ones, so stock
                            // sitting in a retired location still says where.
                            Select::make('inventory_location_id')
                                ->label('Location')
                                ->options(fn () => \App\Models\InventoryLocation::orderBy('name')->pluck('name', 'id')->toArray())
                                ->disabled()
                                ->columnSpan(2)
                                ->dehydrated(false),
                            // Read-only where the location is not this person's
                            // to change (a streamer's own shelf, for admins).
                            TextInput::make('quantity')
                                ->label('Qty')
                                ->numeric()
                                ->step(0.01)
                                ->disabled(fn (Get $get) => ! \App\Support\StockGate::canChange(auth()->user(), (int) $get('inventory_location_id')))
                                ->dehydrated(fn (Get $get) => \App\Support\StockGate::canChange(auth()->user(), (int) $get('inventory_location_id')))
                                ->columnSpan(1),
                        ]),
                    ])
                    ->columnSpanFull()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false),
            ]);
    }

    /**
     * Stock health for a row: 'out', 'low' or 'ok'.
     *
     * An item with no reorder level set can only be out or in stock — there's
     * no threshold to be "low" against.
     */
    public static function stockStatus(InventoryItem $record): string
    {
        $onHand = (float) ($record->stock_sum_quantity ?? 0);

        if ($onHand <= 0) {
            return 'out';
        }

        return $record->reorder_level !== null && $onHand <= (float) $record->reorder_level
            ? 'low'
            : 'ok';
    }

    /**
     * Product ids whose barcode or UPC is also carried by the other form —
     * a case sharing a scannable code with the singles inside it.
     *
     * Not SKU: that column is uniquely indexed, so two products cannot share
     * one and looking there found nothing by construction. Barcodes and UPCs
     * are not unique, and a vendor reusing one code for the case and for the
     * boxes inside it is exactly the case worth flagging — scanning it is then
     * ambiguous, and picking the wrong row is a twelve-fold counting error.
     *
     * Keyed by product id rather than by code, so a row can be checked without
     * knowing which of its two codes caused the clash. One query, memoised for
     * the request.
     *
     * @return array<int, int>
     */
    public static function productsSharingAScanCode(): array
    {
        // Cached rather than just memoised per-request: this is a full,
        // unindexed scan of every barcode, UPC and learned alias in the
        // catalog (product_identities grows with every AI-assisted match
        // made while receiving, so it can be far larger than products
        // itself), re-run on every render of the inventory table — visiting
        // it on every keystroke of a filter. Ten minutes of staleness on a
        // "shares a barcode" warning is a fair trade for not re-scanning the
        // whole catalog per request; a real barcode collision doesn't need
        // to be caught within seconds of being created.
        return \Illuminate\Support\Facades\Cache::remember('vx.products_sharing_scan_code', now()->addMinutes(10), function () {
            // Every scannable code a product answers to, in one column —
            // fetched once and grouped in PHP rather than running the same
            // union-all scan a second time as a subquery to resolve which
            // ids the ambiguous codes belong to.
            $codes = \App\Models\Product::query()
                ->selectRaw('barcode as code, id, is_container')
                ->whereNotNull('barcode')->where('barcode', '!=', '')
                ->unionAll(
                    \App\Models\Product::query()
                        ->selectRaw('upc as code, id, is_container')
                        ->whereNotNull('upc')->where('upc', '!=', '')
                )
                ->unionAll(
                    \Illuminate\Support\Facades\DB::table('product_identities')
                        ->join('products', 'products.id', '=', 'product_identities.product_id')
                        ->selectRaw('product_identities.value as code, products.id, products.is_container')
                        ->whereNotNull('product_identities.value')
                        ->where('product_identities.value', '!=', '')
                )
                ->get();

            $ids = [];

            foreach ($codes->groupBy('code') as $rows) {
                if ($rows->pluck('is_container')->unique()->count() > 1) {
                    foreach ($rows as $row) {
                        $ids[(int) $row->id] = true;
                    }
                }
            }

            return array_keys($ids);
        });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Leading the row rather than buried: scanning a list of
                // near-identical names is exactly the job a thumbnail does
                // better than text. Toggleable for anyone who wants it gone.
                // Picture first, then what the thing is, then its code — the
                // order the row is actually read in. SKU led the row before,
                // which is the one column nobody scans a list by.
                //
                // Sizing is set as an inline style rather than through
                // ->width()/->height(): extraImgAttributes replaces Filament's
                // own class list, which is where its width came from, so the
                // thumbnails rendered 36px tall and 0px wide — present in the
                // DOM and invisible on screen.
                \Filament\Tables\Columns\ImageColumn::make('image_path')
                    ->label('')
                    ->disk(\App\Models\Product::IMAGE_DISK)
                    // The brand mark rather than a gap: a missing image in a
                    // list is a hole in the layout, not information.
                    ->defaultImageUrl(fn () => \App\Models\Product::placeholderImageUrl())
                    ->extraImgAttributes(fn ($record) => [
                        'class' => 'rounded-md border border-gray-200 dark:border-gray-700 '
                            . ($record->hasImage() ? 'object-cover' : 'object-contain p-1 opacity-50'),
                        // flex:none because .fi-ta-image is a flex container:
                        // the img carried width:40px and still computed to 14px,
                        // shrunk to fit, which is why the thumbnails were in the
                        // DOM but invisible.
                        'style' => 'width:40px;height:40px;min-width:40px;flex:none;',
                    ])
                    ->toggleable(),
                TextColumn::make('name')
                    ->label('Item')
                    ->searchable()
                    ->sortable()
                    ->weight('semibold')
                    // Containers get a marker so it's obvious which rows have
                    // something to open; the Contents action does the rest.
                    ->icon(fn ($record) => $record->is_container ? 'heroicon-m-archive-box' : null)
                    ->iconPosition(\Filament\Support\Enums\IconPosition::Before)
                    ->iconColor('primary')
                    ->description(fn ($record) => filled($record->description)
                        ? \Illuminate\Support\Str::limit($record->description, 70)
                        : null),
                // Recent catalog additions are highlighted without changing stock
                // availability or requiring a separate notification.
                TextColumn::make('new_arrival_badge')
                    ->label('New')
                    ->getStateUsing(fn ($record) => $record->created_at?->greaterThanOrEqualTo(now()->subDays(7)) ? 'New' : null)
                    ->badge()
                    ->color('primary')
                    ->placeholder('')
                    ->toggleable(),
                TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->placeholder('—')
                    ->color('gray')
                    // Null rather than an em dash: Filament skips the second
                    // line entirely, so rows without a barcode stay one line
                    // tall instead of carrying an empty placeholder.
                    ->description(fn ($record) => filled($record->barcode) ? $record->barcode : null),
                // Case or single. A vendor may use one SKU for both, so the
                // row has to say which of the two it is rather than leaving it
                // to be inferred from the name.
                TextColumn::make('item_type')
                    ->label('Type')
                    ->badge()
                    ->getStateUsing(fn ($record) => $record->is_container ? 'Case' : 'Item')
                    ->color(fn ($record) => $record->is_container ? 'warning' : 'gray')
                    ->icon(fn ($record) => $record->is_container ? 'heroicon-m-archive-box' : 'heroicon-m-cube')
                    // Only says anything when the same SKU exists in both
                    // forms, which is exactly when the distinction can bite.
                    ->description(fn ($record) => in_array((int) $record->id, static::productsSharingAScanCode(), true)
                        ? ($record->is_container ? 'Shares a barcode with the singles' : 'Shares a barcode with a case')
                        : null),
                // Stock health, not the active flag — this is the status the
                // tiles above the table count, so the two agree at a glance.
                TextColumn::make('stock_status')
                    ->label('Status')
                    ->badge()
                    ->getStateUsing(fn ($record) => static::stockStatus($record))
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'out'   => 'Out of Stock',
                        'low'   => 'Low Stock',
                        default => 'In Stock',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'out'   => 'danger',
                        'low'   => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('stock_sum_quantity')
                    ->label('Qty on Hand')
                    ->numeric(decimalPlaces: 0)
                    ->default(0)
                    ->sortable()
                    ->weight('semibold')
                    // The tiles above the table already carry the totals, so
                    // the summary row is redundant noise under every page.
                    ->color(fn ($record) => match (static::stockStatus($record)) {
                        'out'   => 'danger',
                        'low'   => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('created_at')
                    ->label('Added')
                    ->date('M j, Y')
                    ->sortable(),
                TextColumn::make('category')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reorder_level')
                    // hiddenFrom('md') hid the header but not the data cells,
                    // leaving an unlabeled column on desktop, so this is simply
                    // a visible column: the card pairs it with Stock on phones.
                    ->label('Reorder Level')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('average_cost')
                    ->label('Avg Cost')
                    // A weighted average only exists once something has been
                    // received. Until then the column read $0.00 for every item
                    // that had a perfectly good list cost, which looks like the
                    // stock is worth nothing rather than like nothing has been
                    // received yet. effectiveCost() is what the rest of the app
                    // already values stock at.
                    ->getStateUsing(fn ($record) => $record->effectiveCost())
                    ->money('USD')
                    // Sort on the number shown, not the raw column — otherwise
                    // every not-yet-received item sorts as if it cost nothing.
                    ->sortable(query: fn ($query, string $direction) => $query->orderByRaw(
                        'CASE WHEN COALESCE(products.average_cost, 0) > 0
                              THEN products.average_cost
                              ELSE COALESCE(products.unit_cost, 0) END ' . $direction
                    ))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->description(function ($record) {
                        $units = (int) ($record->stock_sum_quantity ?? 0);

                        if ($units > 0) {
                            return number_format($units) . ' units • $'
                                . number_format($units * $record->effectiveCost(), 2);
                        }

                        // Say which number is on show, so a list cost is never
                        // mistaken for an average nothing has earned yet.
                        return ((float) $record->average_cost) > 0
                            ? '(' . number_format((float) $record->total_units_received, 0) . ' units received)'
                            : 'list cost — nothing received yet';
                    }),
                TextColumn::make('sold_as')
                    ->label('Sold as')
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sale_price')
                    ->label('Sale Target')
                    ->money('USD')
                    ->sortable()
                    ->placeholder('Not set')
                    ->toggleable(isToggledHiddenByDefault: true),
                // Not a stored column: it is the target less whichever cost
                // is real for this item, and a saved copy of that subtraction
                // is wrong the moment a receipt moves the weighted average.
                TextColumn::make('margin_potential')
                    ->label('Margin Potential')
                    ->getStateUsing(fn ($record) => $record->marginPotential())
                    ->money('USD')
                    ->placeholder('—')
                    ->description(fn ($record) => $record->marginPercent() !== null
                        ? number_format($record->marginPercent(), 1) . '% of target'
                        : null)
                    ->color(fn ($record) => match (true) {
                        $record->marginPotential() === null => 'gray',
                        $record->marginPotential() < 0      => 'danger',
                        default                             => 'success',
                    })
                    // Sortable through the same arithmetic the accessor does,
                    // so the column can be ordered without a stored copy.
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderByRaw(
                        'CASE WHEN products.sale_price IS NULL THEN 1 ELSE 0 END,
                         (products.sale_price - CASE WHEN COALESCE(products.average_cost, 0) > 0
                            THEN products.average_cost ELSE COALESCE(products.unit_cost, 0) END) ' . $direction
                    ))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('inventory_value')
                    ->label('Inventory Value')
                    ->getStateUsing(fn ($record) => ((int) ($record->stock_sum_quantity ?? 0)) * ((float) ($record->average_cost ?? 0)))
                    ->money('USD')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('is_active')
                    ->label('Active')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state ? 'Active' : 'Inactive')
                    ->color(fn ($state) => $state ? 'success' : 'gray')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('barcode')
                    ->label('Barcode')
                    ->searchable()
                    ->copyable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    // Card footer on phones; a normal sortable column on desktop.
                    ->label('Updated')
                    ->date('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->striped()
            ->emptyStateIcon('heroicon-o-cube')
            ->emptyStateHeading('No inventory items yet')
            ->emptyStateDescription('Add the products you stock and break. You can also create items on the fly while receiving pallets.')
            ->emptyStateActions([
                \Filament\Actions\CreateAction::make()
                    ->label('+ Add Inventory')
                    ->color('success')
                    ->visible(function () {
                        $user = auth()->user();
                        return ($user?->isAdmin() ?? false) || ($user?->isOwner() ?? false) || ($user?->isStreamer() ?? false);
                    }),
            ])
            // Layout and trigger come from TableFilterPresentation, applied to
            // every table in the panel. Eight filters here is what put it over
            // the line into a dialog: AboveContent pushed the table below the
            // fold, and the dropdown ran off the bottom of the window.
            // Deleted items are hidden unless the "Deleted items" filter asks for them.
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class))
            ->filters([
                \Filament\Tables\Filters\TrashedFilter::make()
                    ->label('Deleted items')
                    ->placeholder('Hide deleted')
                    ->trueLabel('Show with deleted')
                    ->falseLabel('Only deleted')
                    ->visible(fn () => static::canDeleteAny()),
                SelectFilter::make('item_type')
                    ->label('Type')
                    ->options(['case' => 'Cases / containers', 'single' => 'Single items'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'case'   => $query->where('is_container', true),
                        'single' => $query->where('is_container', false),
                        default  => $query,
                    }),
                Filter::make('shared_scan_code')
                    ->label('Barcode used by both a case and a single')
                    // The rows worth checking by hand: one scan, two meanings.
                    ->query(fn (Builder $query) => $query->whereIn('id', static::productsSharingAScanCode())),
                // "Where is it?" is the first question anyone asks of a stock
                // list and there was no way to ask it. Scoped to what the
                // viewer is allowed to see, so the filter can never become a
                // way to look somewhere they cannot.
                SelectFilter::make('location')
                    ->label('Location')
                    ->options(fn () => InventoryLocation::whereIn('id', \App\Support\InventoryVisibility::shownLocationIdsFor(auth()->user()))
                        ->when(! \App\Support\InventoryVisibility::isLimited(auth()->user()), fn ($q) => $q->where('status', 'active'))
                        ->orderBy('name')->pluck('name', 'id')->all())
                    ->multiple()
                    ->query(function (Builder $query, array $data) {
                        $ids = array_filter((array) ($data['values'] ?? []));

                        return $ids === []
                            ? $query
                            // Stock rows of zero are still rows, and an item
                            // that sat at a location and ran out is not at that
                            // location any more.
                            : $query->whereHas('stock', fn ($q) => $q
                                ->whereIn('inventory_location_id', $ids)
                                ->where('quantity', '>', 0));
                    }),
                SelectFilter::make('category')
                    ->options(fn () => Cache::remember('filter:item_categories', 300, fn () => InventoryItem::whereNotNull('category')
                        ->distinct()
                        ->pluck('category', 'category')
                        ->toArray()))
                    ->multiple(),
                Filter::make('low_stock')
                    ->label('Low Stock Only')
                    ->query(fn (Builder $query) => $query
                        ->whereNotNull('reorder_level')
                        ->whereExists(function ($q) {
                            $q->selectRaw('1')
                                ->from('inventory_stock')
                                ->whereColumn('inventory_stock.inventory_item_id', 'products.id')
                                ->groupBy('inventory_stock.inventory_item_id')
                                ->havingRaw('SUM(quantity) <= products.reorder_level');
                        })
                    ),
                // A streamer opening All Inventory wants their own shelves —
                // that is what they count, pick from and report against. The
                // wider list matters too, but only when they are looking for
                // something to request a transfer of, which is the rarer trip.
                //
                // So: their own by default, one toggle away from everything
                // they are allowed to see. Off, this filter adds nothing and
                // getEloquentQuery()'s visibility scope is what remains.
                Filter::make('mine_only')
                    ->label('My inventory only')
                    ->visible(fn () => \App\Support\InventoryVisibility::isReadOnlyStreamer())
                    ->default(fn () => \App\Support\InventoryVisibility::isReadOnlyStreamer())
                    ->query(function (Builder $query) {
                        if (! \App\Support\InventoryVisibility::isReadOnlyStreamer()) return $query;
                        $user = auth()->user();
                        $own  = $user ? \App\Support\InventoryVisibility::ownLocationIds($user) : [];

                        // With no location of their own, this would filter the
                        // page down to nothing and read as an empty catalog.
                        if ($own === []) {
                            return $query;
                        }

                        return $query->whereHas('stock', fn ($q) => $q
                            ->whereIn('inventory_location_id', $own)
                            ->where('quantity', '>', 0));
                    }),
                SelectFilter::make('sold_as')
                    ->label('Sold as')
                    // Options come from the data as well as the known three,
                    // so a value someone typed by hand is still filterable.
                    ->options(fn () => InventoryItem::soldAsOptions() + InventoryItem::whereNotNull('sold_as')
                        ->distinct()->orderBy('sold_as')->pluck('sold_as', 'sold_as')->toArray()),
                // An item with no target cannot be judged at all — it is
                // absent from every margin figure rather than showing badly
                // in one, which is exactly how it stays missing.
                Filter::make('no_sale_price')
                    ->label('Missing a sale target')
                    ->query(fn (Builder $query) => $query->whereNull('sale_price')),
                Filter::make('thin_margin')
                    ->label('Margin under 25%')
                    ->query(fn (Builder $query) => $query
                        ->whereNotNull('sale_price')
                        ->where('sale_price', '>', 0)
                        ->whereRaw(
                            '(products.sale_price - CASE WHEN COALESCE(products.average_cost, 0) > 0
                                THEN products.average_cost ELSE COALESCE(products.unit_cost, 0) END)
                             < (products.sale_price * 0.25)'
                        )),
                Filter::make('is_active')
                    ->label('Active Only')
                    ->query(fn (Builder $query) => $query->where('is_active', true))
                    ->default(),
                QueryBuilder::make()
                    ->label('Advanced Filters')
                    // Its rules are full-width controls; squeezed into one
                    // column of three it is unusable.
                    ->columnSpanFull()
                    ->constraintPickerColumns(2)
                    ->constraints([
                        TextConstraint::make('name')->label('Item Name'),
                        TextConstraint::make('sku')->label('SKU'),
                        TextConstraint::make('barcode')->label('Barcode'),
                        SelectConstraint::make('category')
                            ->options(fn () => Cache::remember('filter:item_categories', 300, fn () => InventoryItem::whereNotNull('category')
                                ->distinct()->pluck('category', 'category')->toArray()))
                            ->multiple(),
                        NumberConstraint::make('average_cost')->label('Avg Cost ($)'),
                        NumberConstraint::make('sale_price')->label('Sale Target ($)'),
                        NumberConstraint::make('reorder_level')->label('Reorder Level'),
                        BooleanConstraint::make('is_active')->label('Active'),
                    ]),
            ])
            ->actions([
                \App\Support\InventoryHistory::action()->visible(fn () => auth()->user()?->isAdmin() ?? false),
                // Only rendered for containers, so it sits alongside view/edit
                // as a third icon rather than adding a column to every row.
                TableAction::make('contents')
                    ->label('Contents')
                    ->icon('heroicon-o-archive-box')
                    ->color('primary')
                    ->size('sm')
                    ->iconButton()
                    ->tooltip('See what is inside')
                    ->visible(fn ($record) => (bool) $record->is_container)
                    ->modalHeading(fn ($record) => 'Inside ' . $record->name)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalWidth('2xl')
                    ->modalContent(fn ($record) => view(
                        'filament.modals.container-contents',
                        // Eager-loaded here: lazy loading is off outside
                        // production, so the view would fatal otherwise.
                        ['record' => $record->load('childContents.childItem.stock')],
                    )),
                // Turns a container's recorded contents into real stock: one
                // case out, twelve boxes in. Only shown when there is
                // something to break it into.
                TableAction::make('break_container')
                    ->label('Break Case')
                    ->icon('heroicon-o-scissors')
                    ->color('warning')
                    ->size('sm')
                    ->iconButton()
                    ->tooltip('Break this container into its contents')
                    ->visible(fn ($record) => (bool) $record->is_container
                        && $record->childContents()->exists())
                    ->modalHeading(fn ($record) => 'Break ' . $record->name)
                    ->modalDescription('Deducts the containers and adds their contents as stock at the same location.')
                    ->modalSubmitActionLabel('Break')
                    ->form([
                        Select::make('location_id')
                            ->label('Location')
                            ->options(fn ($record) => InventoryStock::query()
                                ->where('inventory_item_id', $record->getKey())
                                ->whereIn('inventory_location_id', \App\Support\StockGate::changeableIds(auth()->user()))
                                ->where('quantity', '>', 0)
                                ->with('location')
                                ->get()
                                ->mapWithKeys(fn ($stock) => [
                                    $stock->inventory_location_id =>
                                        ($stock->location?->name ?? 'Location') . ' — ' . (int) $stock->quantity . ' on hand',
                                ])
                                ->toArray())
                            ->required()
                            ->helperText('Only locations holding this container are listed.'),
                        TextInput::make('count')
                            ->label('How many to break')
                            ->numeric()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
                        Placeholder::make('contents_preview')
                            ->label('Each one produces')
                            ->content(fn ($record) => $record->childContents()->with('childItem')->get()
                                ->map(fn ($l) => (int) $l->quantity_per_parent . ' × ' . ($l->childItem?->name ?? 'unknown'))
                                ->implode(', ') ?: '—'),
                    ])
                    ->action(function (InventoryItem $record, array $data): void {
                        \App\Support\StockGate::authorize((int) $data['location_id']);
                        try {
                            $result = app(\App\Services\ContainerBreakdownService::class)->break(
                                $record,
                                InventoryLocation::findOrFail($data['location_id']),
                                (int) $data['count'],
                            );
                        } catch (\Throwable $e) {
                            Notification::make()->title('Could not break this container')
                                ->body($e->getMessage())->danger()->send();

                            return;
                        }

                        $summary = collect($result['produced'])
                            ->map(fn ($p) => $p['quantity'] . ' × ' . $p['name'])
                            ->implode(', ');

                        Notification::make()
                            ->title('Broke ' . $result['containers_broken'] . ' × ' . $result['container'])
                            ->body('Added ' . $summary)
                            ->success()
                            ->send();
                    }),
                ViewAction::make()
                    ->size('sm')
                    ->iconButton(),
                EditAction::make()
                    ->visible(fn () => auth()->user()?->isAdmin() ?? false)
                    ->size('sm')
                    ->iconButton(),
                // Everything past view/edit lives behind the overflow menu, so
                // a row is three controls wide instead of five.
                ActionGroup::make([
                    Action::make('add_stock')
                        ->label('Add Stock')
                        ->icon('heroicon-o-plus-circle')
                        ->color('success')
                        ->form([
                            Grid::make(2)->schema([
                                Select::make('location_id')
                                    ->label('Location')
                                    ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))
                                    ->required()
                                    ->searchable()
                                    ->columnSpan(1),
                                Select::make('vendor_id')
                                    ->label('Vendor')
                                    ->options(fn () => Vendor::activeOptions())
                                    ->searchable()
                                    ->columnSpan(1)
                                    ->helperText('Track which vendor this stock came from'),
                            ]),
                            TextInput::make('quantity')
                                ->numeric()
                                ->required()
                                ->minValue(0.01)
                                ->label('Quantity to Add'),
                            TextInput::make('unit_cost')
                                ->label('Unit Cost ($)')
                                ->numeric()
                                ->minValue(0)
                                ->helperText('Blends into this item\'s weighted average cost. Leave blank to add stock without changing the average.'),
                            Textarea::make('reason')->rows(2)->placeholder('e.g., Restock from Vendor, damaged replacement, etc.'),
                        ])
                        ->action(function (InventoryItem $record, array $data): void {
                            $location = InventoryLocation::findOrFail($data['location_id']);
                            \App\Support\StockGate::authorize($location);
                            $reason = $data['reason'] ?? '';
                            if (isset($data['vendor_id'])) {
                                $vendor = Vendor::find($data['vendor_id']);
                                $reason = ($reason ? $reason . ' — ' : '') . 'From ' . ($vendor?->name ?? 'Unknown Vendor');
                            }
                            app(InventoryService::class)->addStock(
                                $record,
                                $location,
                                (float) $data['quantity'],
                                'opening',
                                $reason ?: null,
                                isset($data['unit_cost']) && $data['unit_cost'] !== null && $data['unit_cost'] !== ''
                                    ? (float) $data['unit_cost']
                                    : null,
                            );
                            Notification::make()->title('Stock added successfully')->success()->send();
                        }),
                    // One page, three operations. These were three modals
                    // that each asked you to decide a number against figures
                    // the dialog itself was covering — what is here now, where,
                    // and what it will be afterwards. On a page those stay on
                    // screen while the decision is made, and the three stop
                    // being three places for the same mistake to be made
                    // differently.
                    Action::make('manage_stock')
                        ->label('Move or correct stock')
                        ->icon('heroicon-o-arrows-right-left')
                        ->color('warning')
                        ->url(fn (InventoryItem $record) => static::getUrl('stock', ['record' => $record])),
                    Action::make('mark_damaged')
                        ->visible(fn () => auth()->user()?->isAdmin() ?? false)
                        ->label('Mark Damaged')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->color('danger')
                        ->form([
                            Select::make('from_location_id')
                                ->label('From Location')
                                ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))
                                ->required()
                                ->searchable(),
                            Select::make('damaged_location_id')
                                ->label('Damaged Inventory Location')
                                ->options(fn () => InventoryLocation::activeOptionsByType('damaged'))
                                ->required()
                                ->searchable(),
                            TextInput::make('quantity')
                                ->numeric()
                                ->required()
                                ->minValue(0.01),
                            Textarea::make('reason')->rows(2),
                        ])
                        ->action(function (InventoryItem $record, array $data): void {
                            $from = InventoryLocation::findOrFail($data['from_location_id']);
                            \App\Support\StockGate::authorize($from);
                            $damaged = InventoryLocation::findOrFail($data['damaged_location_id']);
                            app(InventoryService::class)->markDamaged($record, $from, $damaged, (float) $data['quantity'], $data['reason'] ?? null);
                            Notification::make()->title('Items marked as damaged')->warning()->send();
                        }),
                    Action::make('move_to_returns')
                        ->visible(fn () => auth()->user()?->isAdmin() ?? false)
                        ->label('Move to Returns')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('gray')
                        ->form([
                            Select::make('from_location_id')
                                ->label('From Location')
                                ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))
                                ->required()
                                ->searchable(),
                            Select::make('returns_location_id')
                                ->label('Returns Location')
                                ->options(fn () => InventoryLocation::activeOptionsByType('returned'))
                                ->required()
                                ->searchable(),
                            TextInput::make('quantity')
                                ->numeric()
                                ->required()
                                ->minValue(0.01),
                            Textarea::make('reason')->rows(2),
                        ])
                        ->action(function (InventoryItem $record, array $data): void {
                            $from = InventoryLocation::findOrFail($data['from_location_id']);
                            \App\Support\StockGate::authorize($from);
                            $returns = InventoryLocation::findOrFail($data['returns_location_id']);
                            app(InventoryService::class)->moveToReturns($record, $from, $returns, (float) $data['quantity'], $data['reason'] ?? null);
                            Notification::make()->title('Items moved to returns')->success()->send();
                        }),
                    // This used to open a notification telling you to go and
                    // edit the item — a menu entry whose whole function was
                    // to name the four screens you still had to walk through
                    // to record one number a phone can read in a second.
                    Action::make('scan_barcode')
                        ->label(fn ($record) => filled($record->barcode) ? 'Replace Barcode' : 'Scan Barcode')
                        ->icon('heroicon-o-qr-code')
                        ->color('info')
                        ->visible(fn () => (auth()->user()?->isAdmin() ?? false)
                            || (auth()->user()?->isOwner() ?? false)
                            || (auth()->user()?->isStreamer() ?? false))
                        // The page owns the capture. The camera reports back
                        // through a window event carrying only the code, so
                        // something has to remember which item it was opened
                        // for, and the record is not in scope by then.
                        ->action(fn (InventoryItem $record, $livewire) => $livewire->startBarcodeScan($record->getKey())),
                    static::deleteItemAction(),
                    static::restoreItemAction(),
                ])->visible(fn () => static::canManageStock()),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    ExportBulkAction::make(),
                    \Filament\Actions\BulkAction::make('reset_selected_stock')
                        ->label('Reset selected stock')->icon('heroicon-o-arrow-path')->color('danger')
                        ->visible(fn () => \App\Services\InventoryCountReset::canReset(auth()->user()))
                        ->requiresConfirmation()->modalHeading('Reset selected products’ stock to zero?')
                        ->modalDescription('Resets only selected products, across all their locations. Products, prices and history are kept.')
                        ->schema([
                            Textarea::make('reason')->label('Reason for reset')->required()->minLength(3)->maxLength(500),
                            TextInput::make('confirmation')->label('Type RESET SELECTED STOCK to confirm')->required()->rule('in:RESET SELECTED STOCK'),
                        ])
                        ->action(function (\Illuminate\Database\Eloquent\Collection $records, array $data): void {
                            $result = app(\App\Services\InventoryCountReset::class)->reset(auth()->user(), $data['confirmation'], $data['reason'], $records->modelKeys());
                            Notification::make()->title('Selected stock reset')->body($result['rows'].' stock rows reset to zero.')->success()->send();
                        })->deselectRecordsAfterCompletion(),
                    \Filament\Actions\BulkAction::make('delete_selected')
                        ->label('Delete selected')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn () => static::canDeleteAny())
                        ->requiresConfirmation()
                        ->modalHeading('Delete the selected items?')
                        ->modalDescription('Deleted items can be restored from the "Deleted items" filter.')
                        ->schema([
                            Toggle::make('write_off')->label('Also delete items that still have stock (write that stock off)')
                                ->helperText('Off: items with stock are skipped. On: their stock is set to 0 and recorded in the inventory log.'),
                            Textarea::make('reason')->label('Reason (optional)')->rows(2),
                        ])
                        ->action(function (\Illuminate\Database\Eloquent\Collection $records, array $data): void {
                            $deleter = app(\App\Services\InventoryItemDeleter::class);
                            $deleted = 0; $skipped = 0; $units = 0.0;
                            foreach ($records as $record) {
                                if ($record->trashed()) continue;
                                try {
                                    $units += $deleter->delete($record, (bool) ($data['write_off'] ?? false), $data['reason'] ?? null);
                                    $deleted++;
                                } catch (\DomainException) {
                                    $skipped++;
                                }
                            }
                            Notification::make()
                                ->title($deleted . ' item(s) deleted')
                                ->body(trim(($units > 0 ? rtrim(rtrim(number_format($units, 2), '0'), '.') . ' units written off. ' : '') . ($skipped > 0 ? "{$skipped} skipped — they still hold stock." : '')) ?: null)
                                ->{$skipped > 0 ? 'warning' : 'success'}()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    \Filament\Actions\BulkAction::make('restore_selected')
                        ->label('Restore selected')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('success')
                        ->visible(fn () => static::canDeleteAny())
                        ->action(function (\Illuminate\Database\Eloquent\Collection $records): void {
                            $n = 0;
                            foreach ($records as $record) if ($record->trashed() && app(\App\Services\InventoryItemDeleter::class)->restore((int) $record->getKey())) $n++;
                            Notification::make()->title($n . ' item(s) restored')->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->striped()
            ->persistFiltersInSession()
            ->paginationPageOptions(\App\Support\MobileTablePagination::options([10, 25, 50]))
            ->defaultPaginationPageOption(\App\Support\MobileTablePagination::defaultPageSize(25))
            ->deferLoading()
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\InventoryItemResource\RelationManagers\BarcodesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventoryItems::route('/'),
            'quick-add' => Pages\QuickAddInventoryItem::route('/quick-add'),
            'create' => Pages\CreateInventoryItem::route('/create'),
            'view' => Pages\ViewInventoryItem::route('/{record}'),
            'edit' => Pages\EditInventoryItem::route('/{record}/edit'),
            'stock' => Pages\ManageStock::route('/{record}/stock'),
        ];
    }
}

)
                    ->required(fn (\Filament\Schemas\Components\Utilities\Get $get) => ($get('movement_type') ?? 'opening') === 'opening')
                    ->helperText('Actual purchase price per unit. Enter 0 for free stock.')
                    ->extraInputAttributes(['inputmode' => 'decimal'])
                    ->live(onBlur: true),
            ]),
            \Filament\Forms\Components\Placeholder::make('total_cost')->label('Total Cost')
                ->content(fn (\Filament\Schemas\Components\Utilities\Get $get) => '$' . number_format((float) $get('quantity') * (float) $get('unit_cost'), 2))
                ->extraAttributes(['class' => 'ivx-total-cost']),
            Select::make('location_id')->label('Location')
                ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))->required()->searchable(),
            \Filament\Forms\Components\DatePicker::make('received_at')->label('Received Date')
                ->default(now())->maxDate(now())->native(false)->displayFormat('M j, Y'),
            Textarea::make('reason')->label('Notes (Optional)')->rows(2)->placeholder('Add notes…'),
            \Filament\Schemas\Components\Section::make('More options')->schema($more)->collapsed()->compact(),
        ];
    }

    /** Book an Add Stock sheet's data in. */
    public static function bookAddStock(InventoryItem $record, array $data): InventoryLocation
    {
        $location = InventoryLocation::findOrFail((int) $data['location_id']);
        \App\Support\StockGate::authorize($location);
        $reason = trim((string) ($data['reason'] ?? ''));
        if (! empty($data['vendor_id'])) {
            $vendor = \App\Models\Vendor::find($data['vendor_id']);
            $reason = ($reason !== '' ? $reason . ' — ' : '') . 'From ' . ($vendor?->name ?? 'Unknown Vendor');
        }
        $cost = isset($data['unit_cost']) && $data['unit_cost'] !== null && $data['unit_cost'] !== '' ? (float) $data['unit_cost'] : null;

        app(InventoryService::class)->addStock(
            $record,
            $location,
            (float) $data['quantity'],
            $data['movement_type'] ?? 'opening',
            $reason !== '' ? $reason : null,
            $cost,
            filled($data['received_at'] ?? null) ? \Illuminate\Support\Carbon::parse($data['received_at']) : null,
        );

        return $location;
    }

    public static function restoreItemAction(): Action
    {
        return Action::make('restore_item')
            ->label('Restore')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->visible(fn ($record = null) => static::canDeleteAny() && $record instanceof InventoryItem && $record->trashed())
            ->action(function ($record) {
                app(\App\Services\InventoryItemDeleter::class)->restore((int) $record->getKey());
                Notification::make()->title($record->name.' restored')->success()->send();
            });
    }

    public static function canDeleteAny(): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        $user = auth()->user();
        return (bool) ($user?->isAdmin() || $user?->isOwner());
    }

    public static function canAccess(): bool
    {
        if (! AdminModules::isEnabled('inventory') || NavVisibility::isHiddenForUser(static::class, auth()->user())) return false;
        if (\App\Support\RoleAccess::grants(static::class)) return true;
        return parent::canAccess();
    }

    // No shouldRegisterNavigation() override. It ended in
    // parent::shouldRegisterNavigation(), and `parent::` is Filament's base
    // resource, not the trait — so it skipped the trait's rule and registered
    // the link without asking whether the page would open, which is how
    // fulfillment users got a link here that 403'd. Its other branch showed
    // streamers a link even with the inventory module off, which canAccess()
    // refuses. The trait derives the link from canAccess() for everyone.

    protected static function passesModuleAccessCheck(): bool
    {
        $user = auth()->user();
        return (bool) ($user?->isAdmin() || $user?->isOwner() || $user?->isFulfillmentAdmin() || $user?->isStreamer() || $user?->hasRole('streamer_assistant'));
    }

    public static function canCreate(): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        $user = auth()->user();
        return ($user?->isAdmin() ?? false) || ($user?->isOwner() ?? false);
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        // Inventory maintenance is admin-only. Streamers may view stock and
        // select existing products in their show reports, not edit stock.
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * Adding stock and moving it between locations. Admins and the owner;
     * streamer assistants only look stock up.
     */
    public static function canManageStock(): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer()) return false;
        // Anyone who runs a location (App\Support\StockGate): the owner and
        // staff for Main, a streamer for their own shelf; nobody else.
        return \App\Support\StockGate::canChangeAny();
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-archive-box';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        // All users see it under the Inventory group
        return AdminModules::navigationGroupFor('inventory');
    }

    public static function getNavigationSort(): ?int
    {
        return 2;
    }

    public static function getNavigationLabel(): string
    {
        return 'All Inventory';
    }

    public static function getEloquentQuery(): Builder
    {
        // Quantities count only the locations this person is shown: for an
        // admin, the business's own (not streamers' shelves).
        $shown = \App\Support\InventoryVisibility::shownLocationIdsFor(auth()->user());
        $query = parent::getEloquentQuery()->withSum(['stock' => fn ($q) => $q->whereIn('inventory_location_id', $shown)], 'quantity');

        // This used to limit streamers to their own shelves, which meant they
        // could not see that a case existed anywhere else — and so could not
        // ask for one. What they can see is now a decision made in Settings
        // (Inventory → what streamers can see), with their own location always
        // included because it is theirs.
        $visible = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());

        if ($visible !== null) {
            return $query
                ->where(fn ($q) => $q->whereHas('stock', fn ($q) => $q->whereIn('inventory_location_id', $visible))
                    ->orWhereDoesntHave('stock', fn ($q) => $q->withoutGlobalScope('streamerLocationOverride')))
                ->distinct();
        }

        return $query;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['sku', 'name', 'category'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return $record->name;
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        // Lowercase keys are slots in the global-search override, not labels:
        // subtitle / status / tone / figure. See that view for the contract.
        $onHand = (int) ($record->stock_sum_quantity ?? 0);
        $state  = static::stockStatus($record);

        return array_filter([
            'subtitle' => filled($record->sku) ? 'SKU: ' . $record->sku : null,
            'status'   => match ($state) {
                'out'   => 'Out of Stock',
                'low'   => 'Low Stock',
                default => 'In Stock',
            },
            'tone' => match ($state) {
                'out'   => 'danger',
                'low'   => 'warning',
                default => 'success',
            },
            'figure' => number_format($onHand) . ' ' . \Illuminate\Support\Str::plural('unit', $onHand),
        ]);
    }

    /** Global search hits need the stock sum the details above read. */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->withSum('stock', 'quantity');
    }

    public static function form(Schema $schema): Schema
    {
        // Flat on edit. Create groups the same sections into wizard steps
        // via CreateInventoryItem::getSteps(), so there is one definition
        // of every field rather than two that drift apart.
        return $schema->components(static::formSections());
    }

    /** @return array<int, Section> */
    public static function formSections(): array
    {
        return [
            static::itemIdentificationSection(),
            static::containerSettingsSection(),
            static::classificationSection(),
            static::pricingSection(),
            static::notesSection(),
            static::initialStockSection(),
            static::stockByLocationSection(),
        ];
    }

    public static function itemIdentificationSection(): Section
    {
        return Section::make('Item Identification')
            ->icon('heroicon-o-identification')
            ->description('Name, SKU, and barcode for tracking and scanning')
            ->columnSpanFull()
            ->schema([
                // A photo settles "is this the right box" faster than any of
                // the text below it, and card product names are near-identical
                // by design. Disk named explicitly: the app default is `local`,
                // which the public symlink these are served through cannot see.
                \Filament\Forms\Components\FileUpload::make('image_path')
                    ->label('Photo')
                    // Deliberately not ->image() or ->imageEditor(). Both make
                    // Laravel re-read the Livewire temp file when the form is
                    // saved — validateImage() stats it for dimensions — and by
                    // then the upload has been consumed, which threw
                    // UnableToRetrieveMetadata and blocked the save entirely.
                    // acceptedFileTypes already restricts this to images, and
                    // this mirrors the pallet attachment upload that works.
                    ->disk(\App\Models\Product::IMAGE_DISK)
                    ->directory('products')
                    ->visibility('public')
                    ->maxSize(5120)
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                    ->helperText('Optional. Up to 5MB — or use Take Photo to capture one now.')
                    // Shrunk once it is safely stored. A phone writes several
                    // megabytes at 4000px and nothing here renders a product
                    // above a few hundred, so the rest is paid for on every
                    // backup and every page load for pixels no one sees.
                    ->saveUploadedFileUsing(function ($file, $component) {
                        $path = $file->store($component->getDirectory(), [
                            'disk'       => $component->getDiskName(),
                            'visibility' => 'public',
                        ]);

                        app(\App\Services\ImageCompressor::class)
                            ->compress($component->getDiskName(), $path);

                        return $path;
                    })
                    ->columnSpanFull(),
                \Filament\Schemas\Components\View::make('filament.components.photo-capture-button')
                    ->columnSpanFull(),
                Grid::make(3)->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->label('Item Name')
                        ->placeholder('e.g., 2024 Topps Chrome Box')
                        ->columnSpan(2),
                    Toggle::make('is_active')
                        ->label('Active')
                        ->default(true)
                        ->columnSpan(1)
                        ->helperText('Inactive items won\'t appear in dropdowns'),
                    TextInput::make('sku')
                        ->label('SKU')
                        ->unique(ignoreRecord: true)
                        ->maxLength(100)
                        ->default(fn () => \App\Models\Product::generateSku())
                        ->helperText('Auto-generated — edit to customize')
                        ->columnSpan(2)
                        ->suffixAction(
                            \Filament\Actions\Action::make('regenerate_sku')
                                ->icon('heroicon-o-arrow-path')
                                ->tooltip('Generate new SKU')
                                // Schemas\Components\Utilities\Set, not Forms\Set.
                                // Filament v5 moved it, and the old name still
                                // exists — so the type hint resolved, did not
                                // match what was passed, and 500'd on click.
                                ->action(function (\Filament\Schemas\Components\Utilities\Set $set) {
                                    $set('sku', \App\Models\Product::generateSku());
                                })
                        ),
                    TextInput::make('barcode')
                        ->label('Barcode/UPC')
                        ->unique(ignoreRecord: true)
                        ->maxLength(100)
                        ->helperText('Scan with camera, Bluetooth scanner, or type manually')
                        ->columnSpan(1)
                        ->suffixAction(
                            \Filament\Actions\Action::make('scan_barcode')
                                ->icon('heroicon-o-video-camera')
                                ->tooltip('Open camera scanner')
                                ->action(fn () => null) // Handled by inline JS
                                ->extraAttributes([
                                    'onclick' => "window.dispatchEvent(new Event('open-camera-scanner'))",
                                    'type' => 'button',
                                ])
                        ),
                ]),
            ]);
    }

    public static function containerSettingsSection(): Section
    {
        return Section::make('Container / Case Settings')
            ->icon('heroicon-o-cube')
            ->description('Define if this item is a container that holds other inventory items.')
            ->columnSpanFull()
            ->schema([
                // Two labelled choices rather than a toggle: "container or
                // not" is a decision about what the thing is, and a bare
                // switch gave no hint which way to go.
                Radio::make('is_container')
                    ->label('')
                    ->options([
                        1 => 'This is a container (case, box, pack)',
                        0 => 'This is a single item',
                    ])
                    ->descriptions([
                        1 => 'Holds individual items (SKUs) inside it. Recommended for cases, boxes, or packs.',
                        0 => 'Sold and tracked on its own.',
                    ])
                    ->default(0)
                    // The model casts this to a boolean, and the options above
                    // are keyed 1/0 — so an existing item loaded as false
                    // matched no option, rendered with neither choice selected,
                    // and submitted null. The column is NOT NULL, so saving any
                    // existing item then died on a constraint violation.
                    ->formatStateUsing(fn ($state) => $state === null ? null : (int) (bool) $state)
                    ->dehydrateStateUsing(fn ($state) => (bool) $state)
                    ->inline()
                    ->extraAttributes(['class' => 'vx-choice-cards'])
                    ->live(),
                Repeater::make('childContents')
                    ->relationship('childContents', modifyQueryUsing: fn ($query) => $query->with('childItem'))
                    ->label('Items Inside This Container')
                    ->visible(fn (Get $get) => $get('is_container'))
                    // Starts empty. A repeater defaults to one row, and the
                    // item inside it is required — so ticking "this is a
                    // container" produced a blank line that had to be filled
                    // before the item could be saved at all. A sealed case
                    // whose contents nobody has itemised yet is the ordinary
                    // situation, not an incomplete form.
                    ->defaultItems(0)
                    ->addActionLabel('Add Item Inside')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(12)->schema([
                            Select::make('child_inventory_item_id')
                                ->label('Item')
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search) => InventoryItem::where('is_active', true)
                                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                                        ->orWhere('sku', 'like', "%{$search}%"))
                                    ->whereNot('id', fn ($q) => $q->select('id')->from('products')->where('is_container', true)->limit(1))
                                    ->orderBy('name')
                                    ->limit(30)
                                    ->pluck('name', 'id')
                                    ->toArray())
                                ->getOptionLabelUsing(fn ($value) => InventoryItem::find($value)?->name)
                                ->required()
                                ->columnSpan(6)
                                ->createOptionForm([
                                    TextInput::make('name')->label('Item Name')->required(),
                                    TextInput::make('sku')->label('SKU')->required(),
                                    TextInput::make('barcode')->label('Barcode (optional)'),
                                ])
                                ->createOptionUsing(function (array $data) {
                                    return InventoryItem::create(array_merge($data, ['is_active' => true, 'is_container' => false]))->getKey();
                                }),
                            TextInput::make('quantity_per_parent')
                                ->label('Qty Inside')
                                ->numeric()
                                ->step(1)
                                ->default(1)
                                ->minValue(1)
                                ->required()
                                ->columnSpan(3),
                            TextInput::make('unit_type')
                                ->label('Unit Type')
                                ->placeholder('e.g., box, pack, bundle')
                                ->helperText('Describes what you\'re counting')
                                ->columnSpan(3),
                        ]),
                    ]),
            ]);
    }

    public static function classificationSection(): Section
    {
        return Section::make('Classification & Sourcing')
            ->icon('heroicon-o-rectangle-stack')
            ->description('Organize and track inventory by category and vendor')
            ->columnSpanFull()
            ->schema([
                Grid::make(2)->schema([
                    Select::make('category')
                        ->options(fn () => Cache::remember('filter:item_categories', 300, fn () => InventoryItem::whereNotNull('category')
                            ->distinct()->orderBy('category')->pluck('category', 'category')->toArray()))
                        ->getOptionLabelUsing(fn ($value) => $value)
                        ->searchable()
                        ->native(false)
                        ->placeholder('Select or create category...')
                        ->createOptionForm([
                            TextInput::make('category')
                                ->label('New category')
                                ->required()
                                ->maxLength(100),
                        ])
                        ->createOptionUsing(fn (array $data) => $data['category'])
                        ->helperText('Group items by type (e.g., Sports Cards, Autographs)'),
                    Select::make('preferred_vendor_id')
                        ->label('Preferred Vendor')
                        ->options(fn () => Vendor::activeOptions())
                        ->searchable()
                        ->nullable()
                        ->placeholder('No preferred vendor'),
                    // Free text underneath, so a value a vendor's sheet used
                    // that nobody here has seen still appears in the picker
                    // rather than being silently unselectable.
                    Select::make('sold_as')
                        ->label('Sold as')
                        ->options(fn () => InventoryItem::soldAsOptions() + Cache::remember(
                            'filter:item_sold_as',
                            300,
                            fn () => InventoryItem::whereNotNull('sold_as')
                                ->distinct()->orderBy('sold_as')->pluck('sold_as', 'sold_as')->toArray(),
                        ))
                        ->getOptionLabelUsing(fn ($value) => $value)
                        ->native(false)
                        ->nullable()
                        ->placeholder('Not set')
                        ->helperText('How this normally goes out on stream — auction, buy it now, or both.'),
                ]),
            ]);
    }

    public static function pricingSection(): Section
    {
        return Section::make('Pricing & Inventory Levels')
            ->icon('heroicon-o-currency-dollar')
            ->description('Set costs and reorder points')
            ->columnSpanFull()
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('unit_cost')
                        ->label('List Unit Cost ($)')
                        ->numeric()
                        ->prefix('$')
                        ->required()
                        ->default(0)
                        ->step(0.01)
                        ->helperText('Fallback cost when no receipts exist'),
                    TextInput::make('average_cost')
                        ->label('Current Avg Cost ($)')
                        ->numeric()
                        ->prefix('$')
                        ->formatStateUsing(fn ($state, $record) => $record
                            ? number_format((float) ($record->costBasis() ?? $state ?? 0), 4, '.', '')
                            : ($state ?? 0))
                        ->disabled(fn ($record) => $record !== null)
                        ->dehydrated(fn ($record) => $record === null)
                        ->default(0)
                        ->step(0.0001)
                        ->helperText('Current FIFO average cost. This is calculated from stock on hand and updates when costed stock is received or consumed.'),
                    TextInput::make('sale_price')
                        ->label('Sale Price / Target ($)')
                        ->numeric()
                        ->prefix('$')
                        ->minValue(0)
                        ->step(0.01)
                        ->placeholder('—')
                        ->helperText('What this should sell for'),
                    Placeholder::make('margin_potential')
                        ->label('Margin Potential')
                        ->content(function ($record, $get) {
                            $sale = (float) ($get('sale_price') ?? 0);
                            $cost = (float) ($get('average_cost') ?? 0) > 0
                                ? (float) $get('average_cost')
                                : (float) ($get('unit_cost') ?? 0);

                            if ($sale <= 0 || $cost <= 0) {
                                return 'Set a cost and a target to see this';
                            }

                            $margin = $sale - $cost;

                            return '$' . number_format($margin, 2)
                                . ' per unit  ·  ' . number_format(($margin / $sale) * 100, 1) . '%'
                                . ($margin < 0 ? '  ·  selling below cost' : '');
                        }),
                    TextInput::make('reorder_level')
                        ->numeric()
                        ->minValue(0)
                        ->label('Reorder Level (units)')
                        ->placeholder('0')
                        ->helperText('Alert when stock drops below this'),
                ]),
            ]);
    }

    public static function notesSection(): Section
    {
        return Section::make('Notes & Description')
            ->icon('heroicon-o-document-text')
            ->description('Additional details about this item')
            ->columnSpanFull()
            ->schema([
                Textarea::make('description')
                    ->rows(3)
                    ->placeholder('Brand, set, year, condition, or other details...')
                    ->columnSpanFull(),
                Textarea::make('notes')
                    ->rows(2)
                    ->placeholder('Internal notes for your team...')
                    ->columnSpanFull(),
            ]);
    }

    public static function initialStockSection(): Section
    {
        return Section::make('Initial Stock (Optional)')
            ->icon('heroicon-o-inbox-arrow-down')
            ->description('Add stock when creating this item')
            ->columnSpanFull()
            ->visible(fn (Get $get) => !$get('id'))
            ->schema([
                Grid::make(2)->schema([
                    Select::make('initial_stock_location_id')
                        ->label('Stock Location')
                        ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))
                        ->searchable()
                        ->dehydrated(false)
                        ->placeholder('Select location to add stock'),
                    TextInput::make('initial_stock_quantity')
                        ->label('Initial Quantity')
                        ->numeric()
                        ->minValue(0)
                        ->step(0.01)
                        ->dehydrated(false)
                        ->placeholder('0'),
                    TextInput::make('initial_stock_cost')
                        ->label('Stock Unit Cost ($)')
                        ->numeric()
                        ->prefix('$')
                        ->step(0.01)
                        ->dehydrated(false)
                        ->placeholder('Leave blank to use List Unit Cost'),
                ]),
            ]);
    }

    public static function stockByLocationSection(): Section
    {
        return Section::make('Stock by Location')
            ->icon('heroicon-o-map-pin')
            ->description('Current inventory levels by location')
            ->columnSpanFull()
            ->visible(fn (Get $get) => !!$get('id'))
            ->schema([
                Repeater::make('stock')
                    ->relationship('stock')
                    ->schema([
                        Grid::make(3)->schema([
                            // Was TextInput::make('location.name'), which
                            // rendered empty for every row: the repeater fills
                            // from the stock row's own attributes, and a dotted
                            // path there is read as a nested array key rather
                            // than as a relationship. inventory_location_id is
                            // a real column, so this resolves — and it reads
                            // every location, not just active ones, so stock
                            // sitting in a retired location still says where.
                            Select::make('inventory_location_id')
                                ->label('Location')
                                ->options(fn () => \App\Models\InventoryLocation::orderBy('name')->pluck('name', 'id')->toArray())
                                ->disabled()
                                ->columnSpan(2)
                                ->dehydrated(false),
                            // Read-only where the location is not this person's
                            // to change (a streamer's own shelf, for admins).
                            TextInput::make('quantity')
                                ->label('Qty')
                                ->numeric()
                                ->step(0.01)
                                ->disabled(fn (Get $get) => ! \App\Support\StockGate::canChange(auth()->user(), (int) $get('inventory_location_id')))
                                ->dehydrated(fn (Get $get) => \App\Support\StockGate::canChange(auth()->user(), (int) $get('inventory_location_id')))
                                ->columnSpan(1),
                        ]),
                    ])
                    ->columnSpanFull()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false),
            ]);
    }

    /**
     * Stock health for a row: 'out', 'low' or 'ok'.
     *
     * An item with no reorder level set can only be out or in stock — there's
     * no threshold to be "low" against.
     */
    public static function stockStatus(InventoryItem $record): string
    {
        $onHand = (float) ($record->stock_sum_quantity ?? 0);

        if ($onHand <= 0) {
            return 'out';
        }

        return $record->reorder_level !== null && $onHand <= (float) $record->reorder_level
            ? 'low'
            : 'ok';
    }

    /**
     * Product ids whose barcode or UPC is also carried by the other form —
     * a case sharing a scannable code with the singles inside it.
     *
     * Not SKU: that column is uniquely indexed, so two products cannot share
     * one and looking there found nothing by construction. Barcodes and UPCs
     * are not unique, and a vendor reusing one code for the case and for the
     * boxes inside it is exactly the case worth flagging — scanning it is then
     * ambiguous, and picking the wrong row is a twelve-fold counting error.
     *
     * Keyed by product id rather than by code, so a row can be checked without
     * knowing which of its two codes caused the clash. One query, memoised for
     * the request.
     *
     * @return array<int, int>
     */
    public static function productsSharingAScanCode(): array
    {
        // Cached rather than just memoised per-request: this is a full,
        // unindexed scan of every barcode, UPC and learned alias in the
        // catalog (product_identities grows with every AI-assisted match
        // made while receiving, so it can be far larger than products
        // itself), re-run on every render of the inventory table — visiting
        // it on every keystroke of a filter. Ten minutes of staleness on a
        // "shares a barcode" warning is a fair trade for not re-scanning the
        // whole catalog per request; a real barcode collision doesn't need
        // to be caught within seconds of being created.
        return \Illuminate\Support\Facades\Cache::remember('vx.products_sharing_scan_code', now()->addMinutes(10), function () {
            // Every scannable code a product answers to, in one column —
            // fetched once and grouped in PHP rather than running the same
            // union-all scan a second time as a subquery to resolve which
            // ids the ambiguous codes belong to.
            $codes = \App\Models\Product::query()
                ->selectRaw('barcode as code, id, is_container')
                ->whereNotNull('barcode')->where('barcode', '!=', '')
                ->unionAll(
                    \App\Models\Product::query()
                        ->selectRaw('upc as code, id, is_container')
                        ->whereNotNull('upc')->where('upc', '!=', '')
                )
                ->unionAll(
                    \Illuminate\Support\Facades\DB::table('product_identities')
                        ->join('products', 'products.id', '=', 'product_identities.product_id')
                        ->selectRaw('product_identities.value as code, products.id, products.is_container')
                        ->whereNotNull('product_identities.value')
                        ->where('product_identities.value', '!=', '')
                )
                ->get();

            $ids = [];

            foreach ($codes->groupBy('code') as $rows) {
                if ($rows->pluck('is_container')->unique()->count() > 1) {
                    foreach ($rows as $row) {
                        $ids[(int) $row->id] = true;
                    }
                }
            }

            return array_keys($ids);
        });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Leading the row rather than buried: scanning a list of
                // near-identical names is exactly the job a thumbnail does
                // better than text. Toggleable for anyone who wants it gone.
                // Picture first, then what the thing is, then its code — the
                // order the row is actually read in. SKU led the row before,
                // which is the one column nobody scans a list by.
                //
                // Sizing is set as an inline style rather than through
                // ->width()/->height(): extraImgAttributes replaces Filament's
                // own class list, which is where its width came from, so the
                // thumbnails rendered 36px tall and 0px wide — present in the
                // DOM and invisible on screen.
                \Filament\Tables\Columns\ImageColumn::make('image_path')
                    ->label('')
                    ->disk(\App\Models\Product::IMAGE_DISK)
                    // The brand mark rather than a gap: a missing image in a
                    // list is a hole in the layout, not information.
                    ->defaultImageUrl(fn () => \App\Models\Product::placeholderImageUrl())
                    ->extraImgAttributes(fn ($record) => [
                        'class' => 'rounded-md border border-gray-200 dark:border-gray-700 '
                            . ($record->hasImage() ? 'object-cover' : 'object-contain p-1 opacity-50'),
                        // flex:none because .fi-ta-image is a flex container:
                        // the img carried width:40px and still computed to 14px,
                        // shrunk to fit, which is why the thumbnails were in the
                        // DOM but invisible.
                        'style' => 'width:40px;height:40px;min-width:40px;flex:none;',
                    ])
                    ->toggleable(),
                TextColumn::make('name')
                    ->label('Item')
                    ->searchable()
                    ->sortable()
                    ->weight('semibold')
                    // Containers get a marker so it's obvious which rows have
                    // something to open; the Contents action does the rest.
                    ->icon(fn ($record) => $record->is_container ? 'heroicon-m-archive-box' : null)
                    ->iconPosition(\Filament\Support\Enums\IconPosition::Before)
                    ->iconColor('primary')
                    ->description(fn ($record) => filled($record->description)
                        ? \Illuminate\Support\Str::limit($record->description, 70)
                        : null),
                // Recent catalog additions are highlighted without changing stock
                // availability or requiring a separate notification.
                TextColumn::make('new_arrival_badge')
                    ->label('New')
                    ->getStateUsing(fn ($record) => $record->created_at?->greaterThanOrEqualTo(now()->subDays(7)) ? 'New' : null)
                    ->badge()
                    ->color('primary')
                    ->placeholder('')
                    ->toggleable(),
                TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->placeholder('—')
                    ->color('gray')
                    // Null rather than an em dash: Filament skips the second
                    // line entirely, so rows without a barcode stay one line
                    // tall instead of carrying an empty placeholder.
                    ->description(fn ($record) => filled($record->barcode) ? $record->barcode : null),
                // Case or single. A vendor may use one SKU for both, so the
                // row has to say which of the two it is rather than leaving it
                // to be inferred from the name.
                TextColumn::make('item_type')
                    ->label('Type')
                    ->badge()
                    ->getStateUsing(fn ($record) => $record->is_container ? 'Case' : 'Item')
                    ->color(fn ($record) => $record->is_container ? 'warning' : 'gray')
                    ->icon(fn ($record) => $record->is_container ? 'heroicon-m-archive-box' : 'heroicon-m-cube')
                    // Only says anything when the same SKU exists in both
                    // forms, which is exactly when the distinction can bite.
                    ->description(fn ($record) => in_array((int) $record->id, static::productsSharingAScanCode(), true)
                        ? ($record->is_container ? 'Shares a barcode with the singles' : 'Shares a barcode with a case')
                        : null),
                // Stock health, not the active flag — this is the status the
                // tiles above the table count, so the two agree at a glance.
                TextColumn::make('stock_status')
                    ->label('Status')
                    ->badge()
                    ->getStateUsing(fn ($record) => static::stockStatus($record))
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'out'   => 'Out of Stock',
                        'low'   => 'Low Stock',
                        default => 'In Stock',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'out'   => 'danger',
                        'low'   => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('stock_sum_quantity')
                    ->label('Qty on Hand')
                    ->numeric(decimalPlaces: 0)
                    ->default(0)
                    ->sortable()
                    ->weight('semibold')
                    // The tiles above the table already carry the totals, so
                    // the summary row is redundant noise under every page.
                    ->color(fn ($record) => match (static::stockStatus($record)) {
                        'out'   => 'danger',
                        'low'   => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('created_at')
                    ->label('Added')
                    ->date('M j, Y')
                    ->sortable(),
                TextColumn::make('category')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reorder_level')
                    // hiddenFrom('md') hid the header but not the data cells,
                    // leaving an unlabeled column on desktop, so this is simply
                    // a visible column: the card pairs it with Stock on phones.
                    ->label('Reorder Level')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('average_cost')
                    ->label('Avg Cost')
                    // A weighted average only exists once something has been
                    // received. Until then the column read $0.00 for every item
                    // that had a perfectly good list cost, which looks like the
                    // stock is worth nothing rather than like nothing has been
                    // received yet. effectiveCost() is what the rest of the app
                    // already values stock at.
                    ->getStateUsing(fn ($record) => $record->effectiveCost())
                    ->money('USD')
                    // Sort on the number shown, not the raw column — otherwise
                    // every not-yet-received item sorts as if it cost nothing.
                    ->sortable(query: fn ($query, string $direction) => $query->orderByRaw(
                        'CASE WHEN COALESCE(products.average_cost, 0) > 0
                              THEN products.average_cost
                              ELSE COALESCE(products.unit_cost, 0) END ' . $direction
                    ))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->description(function ($record) {
                        $units = (int) ($record->stock_sum_quantity ?? 0);

                        if ($units > 0) {
                            return number_format($units) . ' units • $'
                                . number_format($units * $record->effectiveCost(), 2);
                        }

                        // Say which number is on show, so a list cost is never
                        // mistaken for an average nothing has earned yet.
                        return ((float) $record->average_cost) > 0
                            ? '(' . number_format((float) $record->total_units_received, 0) . ' units received)'
                            : 'list cost — nothing received yet';
                    }),
                TextColumn::make('sold_as')
                    ->label('Sold as')
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sale_price')
                    ->label('Sale Target')
                    ->money('USD')
                    ->sortable()
                    ->placeholder('Not set')
                    ->toggleable(isToggledHiddenByDefault: true),
                // Not a stored column: it is the target less whichever cost
                // is real for this item, and a saved copy of that subtraction
                // is wrong the moment a receipt moves the weighted average.
                TextColumn::make('margin_potential')
                    ->label('Margin Potential')
                    ->getStateUsing(fn ($record) => $record->marginPotential())
                    ->money('USD')
                    ->placeholder('—')
                    ->description(fn ($record) => $record->marginPercent() !== null
                        ? number_format($record->marginPercent(), 1) . '% of target'
                        : null)
                    ->color(fn ($record) => match (true) {
                        $record->marginPotential() === null => 'gray',
                        $record->marginPotential() < 0      => 'danger',
                        default                             => 'success',
                    })
                    // Sortable through the same arithmetic the accessor does,
                    // so the column can be ordered without a stored copy.
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderByRaw(
                        'CASE WHEN products.sale_price IS NULL THEN 1 ELSE 0 END,
                         (products.sale_price - CASE WHEN COALESCE(products.average_cost, 0) > 0
                            THEN products.average_cost ELSE COALESCE(products.unit_cost, 0) END) ' . $direction
                    ))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('inventory_value')
                    ->label('Inventory Value')
                    ->getStateUsing(fn ($record) => ((int) ($record->stock_sum_quantity ?? 0)) * ((float) ($record->average_cost ?? 0)))
                    ->money('USD')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('is_active')
                    ->label('Active')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state ? 'Active' : 'Inactive')
                    ->color(fn ($state) => $state ? 'success' : 'gray')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('barcode')
                    ->label('Barcode')
                    ->searchable()
                    ->copyable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    // Card footer on phones; a normal sortable column on desktop.
                    ->label('Updated')
                    ->date('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->striped()
            ->emptyStateIcon('heroicon-o-cube')
            ->emptyStateHeading('No inventory items yet')
            ->emptyStateDescription('Add the products you stock and break. You can also create items on the fly while receiving pallets.')
            ->emptyStateActions([
                \Filament\Actions\CreateAction::make()
                    ->label('+ Add Inventory')
                    ->color('success')
                    ->visible(function () {
                        $user = auth()->user();
                        return ($user?->isAdmin() ?? false) || ($user?->isOwner() ?? false) || ($user?->isStreamer() ?? false);
                    }),
            ])
            // Layout and trigger come from TableFilterPresentation, applied to
            // every table in the panel. Eight filters here is what put it over
            // the line into a dialog: AboveContent pushed the table below the
            // fold, and the dropdown ran off the bottom of the window.
            // Deleted items are hidden unless the "Deleted items" filter asks for them.
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class))
            ->filters([
                \Filament\Tables\Filters\TrashedFilter::make()
                    ->label('Deleted items')
                    ->placeholder('Hide deleted')
                    ->trueLabel('Show with deleted')
                    ->falseLabel('Only deleted')
                    ->visible(fn () => static::canDeleteAny()),
                SelectFilter::make('item_type')
                    ->label('Type')
                    ->options(['case' => 'Cases / containers', 'single' => 'Single items'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'case'   => $query->where('is_container', true),
                        'single' => $query->where('is_container', false),
                        default  => $query,
                    }),
                Filter::make('shared_scan_code')
                    ->label('Barcode used by both a case and a single')
                    // The rows worth checking by hand: one scan, two meanings.
                    ->query(fn (Builder $query) => $query->whereIn('id', static::productsSharingAScanCode())),
                // "Where is it?" is the first question anyone asks of a stock
                // list and there was no way to ask it. Scoped to what the
                // viewer is allowed to see, so the filter can never become a
                // way to look somewhere they cannot.
                SelectFilter::make('location')
                    ->label('Location')
                    ->options(fn () => InventoryLocation::whereIn('id', \App\Support\InventoryVisibility::shownLocationIdsFor(auth()->user()))
                        ->when(! \App\Support\InventoryVisibility::isLimited(auth()->user()), fn ($q) => $q->where('status', 'active'))
                        ->orderBy('name')->pluck('name', 'id')->all())
                    ->multiple()
                    ->query(function (Builder $query, array $data) {
                        $ids = array_filter((array) ($data['values'] ?? []));

                        return $ids === []
                            ? $query
                            // Stock rows of zero are still rows, and an item
                            // that sat at a location and ran out is not at that
                            // location any more.
                            : $query->whereHas('stock', fn ($q) => $q
                                ->whereIn('inventory_location_id', $ids)
                                ->where('quantity', '>', 0));
                    }),
                SelectFilter::make('category')
                    ->options(fn () => Cache::remember('filter:item_categories', 300, fn () => InventoryItem::whereNotNull('category')
                        ->distinct()
                        ->pluck('category', 'category')
                        ->toArray()))
                    ->multiple(),
                Filter::make('low_stock')
                    ->label('Low Stock Only')
                    ->query(fn (Builder $query) => $query
                        ->whereNotNull('reorder_level')
                        ->whereExists(function ($q) {
                            $q->selectRaw('1')
                                ->from('inventory_stock')
                                ->whereColumn('inventory_stock.inventory_item_id', 'products.id')
                                ->groupBy('inventory_stock.inventory_item_id')
                                ->havingRaw('SUM(quantity) <= products.reorder_level');
                        })
                    ),
                // A streamer opening All Inventory wants their own shelves —
                // that is what they count, pick from and report against. The
                // wider list matters too, but only when they are looking for
                // something to request a transfer of, which is the rarer trip.
                //
                // So: their own by default, one toggle away from everything
                // they are allowed to see. Off, this filter adds nothing and
                // getEloquentQuery()'s visibility scope is what remains.
                Filter::make('mine_only')
                    ->label('My inventory only')
                    ->visible(fn () => \App\Support\InventoryVisibility::isReadOnlyStreamer())
                    ->default(fn () => \App\Support\InventoryVisibility::isReadOnlyStreamer())
                    ->query(function (Builder $query) {
                        if (! \App\Support\InventoryVisibility::isReadOnlyStreamer()) return $query;
                        $user = auth()->user();
                        $own  = $user ? \App\Support\InventoryVisibility::ownLocationIds($user) : [];

                        // With no location of their own, this would filter the
                        // page down to nothing and read as an empty catalog.
                        if ($own === []) {
                            return $query;
                        }

                        return $query->whereHas('stock', fn ($q) => $q
                            ->whereIn('inventory_location_id', $own)
                            ->where('quantity', '>', 0));
                    }),
                SelectFilter::make('sold_as')
                    ->label('Sold as')
                    // Options come from the data as well as the known three,
                    // so a value someone typed by hand is still filterable.
                    ->options(fn () => InventoryItem::soldAsOptions() + InventoryItem::whereNotNull('sold_as')
                        ->distinct()->orderBy('sold_as')->pluck('sold_as', 'sold_as')->toArray()),
                // An item with no target cannot be judged at all — it is
                // absent from every margin figure rather than showing badly
                // in one, which is exactly how it stays missing.
                Filter::make('no_sale_price')
                    ->label('Missing a sale target')
                    ->query(fn (Builder $query) => $query->whereNull('sale_price')),
                Filter::make('thin_margin')
                    ->label('Margin under 25%')
                    ->query(fn (Builder $query) => $query
                        ->whereNotNull('sale_price')
                        ->where('sale_price', '>', 0)
                        ->whereRaw(
                            '(products.sale_price - CASE WHEN COALESCE(products.average_cost, 0) > 0
                                THEN products.average_cost ELSE COALESCE(products.unit_cost, 0) END)
                             < (products.sale_price * 0.25)'
                        )),
                Filter::make('is_active')
                    ->label('Active Only')
                    ->query(fn (Builder $query) => $query->where('is_active', true))
                    ->default(),
                QueryBuilder::make()
                    ->label('Advanced Filters')
                    // Its rules are full-width controls; squeezed into one
                    // column of three it is unusable.
                    ->columnSpanFull()
                    ->constraintPickerColumns(2)
                    ->constraints([
                        TextConstraint::make('name')->label('Item Name'),
                        TextConstraint::make('sku')->label('SKU'),
                        TextConstraint::make('barcode')->label('Barcode'),
                        SelectConstraint::make('category')
                            ->options(fn () => Cache::remember('filter:item_categories', 300, fn () => InventoryItem::whereNotNull('category')
                                ->distinct()->pluck('category', 'category')->toArray()))
                            ->multiple(),
                        NumberConstraint::make('average_cost')->label('Avg Cost ($)'),
                        NumberConstraint::make('sale_price')->label('Sale Target ($)'),
                        NumberConstraint::make('reorder_level')->label('Reorder Level'),
                        BooleanConstraint::make('is_active')->label('Active'),
                    ]),
            ])
            ->actions([
                \App\Support\InventoryHistory::action()->visible(fn () => auth()->user()?->isAdmin() ?? false),
                // Only rendered for containers, so it sits alongside view/edit
                // as a third icon rather than adding a column to every row.
                TableAction::make('contents')
                    ->label('Contents')
                    ->icon('heroicon-o-archive-box')
                    ->color('primary')
                    ->size('sm')
                    ->iconButton()
                    ->tooltip('See what is inside')
                    ->visible(fn ($record) => (bool) $record->is_container)
                    ->modalHeading(fn ($record) => 'Inside ' . $record->name)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalWidth('2xl')
                    ->modalContent(fn ($record) => view(
                        'filament.modals.container-contents',
                        // Eager-loaded here: lazy loading is off outside
                        // production, so the view would fatal otherwise.
                        ['record' => $record->load('childContents.childItem.stock')],
                    )),
                // Turns a container's recorded contents into real stock: one
                // case out, twelve boxes in. Only shown when there is
                // something to break it into.
                TableAction::make('break_container')
                    ->label('Break Case')
                    ->icon('heroicon-o-scissors')
                    ->color('warning')
                    ->size('sm')
                    ->iconButton()
                    ->tooltip('Break this container into its contents')
                    ->visible(fn ($record) => (bool) $record->is_container
                        && $record->childContents()->exists())
                    ->modalHeading(fn ($record) => 'Break ' . $record->name)
                    ->modalDescription('Deducts the containers and adds their contents as stock at the same location.')
                    ->modalSubmitActionLabel('Break')
                    ->form([
                        Select::make('location_id')
                            ->label('Location')
                            ->options(fn ($record) => InventoryStock::query()
                                ->where('inventory_item_id', $record->getKey())
                                ->whereIn('inventory_location_id', \App\Support\StockGate::changeableIds(auth()->user()))
                                ->where('quantity', '>', 0)
                                ->with('location')
                                ->get()
                                ->mapWithKeys(fn ($stock) => [
                                    $stock->inventory_location_id =>
                                        ($stock->location?->name ?? 'Location') . ' — ' . (int) $stock->quantity . ' on hand',
                                ])
                                ->toArray())
                            ->required()
                            ->helperText('Only locations holding this container are listed.'),
                        TextInput::make('count')
                            ->label('How many to break')
                            ->numeric()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
                        Placeholder::make('contents_preview')
                            ->label('Each one produces')
                            ->content(fn ($record) => $record->childContents()->with('childItem')->get()
                                ->map(fn ($l) => (int) $l->quantity_per_parent . ' × ' . ($l->childItem?->name ?? 'unknown'))
                                ->implode(', ') ?: '—'),
                    ])
                    ->action(function (InventoryItem $record, array $data): void {
                        \App\Support\StockGate::authorize((int) $data['location_id']);
                        try {
                            $result = app(\App\Services\ContainerBreakdownService::class)->break(
                                $record,
                                InventoryLocation::findOrFail($data['location_id']),
                                (int) $data['count'],
                            );
                        } catch (\Throwable $e) {
                            Notification::make()->title('Could not break this container')
                                ->body($e->getMessage())->danger()->send();

                            return;
                        }

                        $summary = collect($result['produced'])
                            ->map(fn ($p) => $p['quantity'] . ' × ' . $p['name'])
                            ->implode(', ');

                        Notification::make()
                            ->title('Broke ' . $result['containers_broken'] . ' × ' . $result['container'])
                            ->body('Added ' . $summary)
                            ->success()
                            ->send();
                    }),
                ViewAction::make()
                    ->size('sm')
                    ->iconButton(),
                EditAction::make()
                    ->visible(fn () => auth()->user()?->isAdmin() ?? false)
                    ->size('sm')
                    ->iconButton(),
                // Everything past view/edit lives behind the overflow menu, so
                // a row is three controls wide instead of five.
                ActionGroup::make([
                    Action::make('add_stock')
                        ->label('Add Stock')
                        ->icon('heroicon-o-plus-circle')
                        ->color('success')
                        ->form([
                            Grid::make(2)->schema([
                                Select::make('location_id')
                                    ->label('Location')
                                    ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))
                                    ->required()
                                    ->searchable()
                                    ->columnSpan(1),
                                Select::make('vendor_id')
                                    ->label('Vendor')
                                    ->options(fn () => Vendor::activeOptions())
                                    ->searchable()
                                    ->columnSpan(1)
                                    ->helperText('Track which vendor this stock came from'),
                            ]),
                            TextInput::make('quantity')
                                ->numeric()
                                ->required()
                                ->minValue(0.01)
                                ->label('Quantity to Add'),
                            TextInput::make('unit_cost')
                                ->label('Unit Cost ($)')
                                ->numeric()
                                ->minValue(0)
                                ->helperText('Blends into this item\'s weighted average cost. Leave blank to add stock without changing the average.'),
                            Textarea::make('reason')->rows(2)->placeholder('e.g., Restock from Vendor, damaged replacement, etc.'),
                        ])
                        ->action(function (InventoryItem $record, array $data): void {
                            $location = InventoryLocation::findOrFail($data['location_id']);
                            \App\Support\StockGate::authorize($location);
                            $reason = $data['reason'] ?? '';
                            if (isset($data['vendor_id'])) {
                                $vendor = Vendor::find($data['vendor_id']);
                                $reason = ($reason ? $reason . ' — ' : '') . 'From ' . ($vendor?->name ?? 'Unknown Vendor');
                            }
                            app(InventoryService::class)->addStock(
                                $record,
                                $location,
                                (float) $data['quantity'],
                                'opening',
                                $reason ?: null,
                                isset($data['unit_cost']) && $data['unit_cost'] !== null && $data['unit_cost'] !== ''
                                    ? (float) $data['unit_cost']
                                    : null,
                            );
                            Notification::make()->title('Stock added successfully')->success()->send();
                        }),
                    // One page, three operations. These were three modals
                    // that each asked you to decide a number against figures
                    // the dialog itself was covering — what is here now, where,
                    // and what it will be afterwards. On a page those stay on
                    // screen while the decision is made, and the three stop
                    // being three places for the same mistake to be made
                    // differently.
                    Action::make('manage_stock')
                        ->label('Move or correct stock')
                        ->icon('heroicon-o-arrows-right-left')
                        ->color('warning')
                        ->url(fn (InventoryItem $record) => static::getUrl('stock', ['record' => $record])),
                    Action::make('mark_damaged')
                        ->visible(fn () => auth()->user()?->isAdmin() ?? false)
                        ->label('Mark Damaged')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->color('danger')
                        ->form([
                            Select::make('from_location_id')
                                ->label('From Location')
                                ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))
                                ->required()
                                ->searchable(),
                            Select::make('damaged_location_id')
                                ->label('Damaged Inventory Location')
                                ->options(fn () => InventoryLocation::activeOptionsByType('damaged'))
                                ->required()
                                ->searchable(),
                            TextInput::make('quantity')
                                ->numeric()
                                ->required()
                                ->minValue(0.01),
                            Textarea::make('reason')->rows(2),
                        ])
                        ->action(function (InventoryItem $record, array $data): void {
                            $from = InventoryLocation::findOrFail($data['from_location_id']);
                            \App\Support\StockGate::authorize($from);
                            $damaged = InventoryLocation::findOrFail($data['damaged_location_id']);
                            app(InventoryService::class)->markDamaged($record, $from, $damaged, (float) $data['quantity'], $data['reason'] ?? null);
                            Notification::make()->title('Items marked as damaged')->warning()->send();
                        }),
                    Action::make('move_to_returns')
                        ->visible(fn () => auth()->user()?->isAdmin() ?? false)
                        ->label('Move to Returns')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('gray')
                        ->form([
                            Select::make('from_location_id')
                                ->label('From Location')
                                ->options(fn () => \App\Support\StockGate::filter(InventoryLocation::activeOptions()))
                                ->required()
                                ->searchable(),
                            Select::make('returns_location_id')
                                ->label('Returns Location')
                                ->options(fn () => InventoryLocation::activeOptionsByType('returned'))
                                ->required()
                                ->searchable(),
                            TextInput::make('quantity')
                                ->numeric()
                                ->required()
                                ->minValue(0.01),
                            Textarea::make('reason')->rows(2),
                        ])
                        ->action(function (InventoryItem $record, array $data): void {
                            $from = InventoryLocation::findOrFail($data['from_location_id']);
                            \App\Support\StockGate::authorize($from);
                            $returns = InventoryLocation::findOrFail($data['returns_location_id']);
                            app(InventoryService::class)->moveToReturns($record, $from, $returns, (float) $data['quantity'], $data['reason'] ?? null);
                            Notification::make()->title('Items moved to returns')->success()->send();
                        }),
                    // This used to open a notification telling you to go and
                    // edit the item — a menu entry whose whole function was
                    // to name the four screens you still had to walk through
                    // to record one number a phone can read in a second.
                    Action::make('scan_barcode')
                        ->label(fn ($record) => filled($record->barcode) ? 'Replace Barcode' : 'Scan Barcode')
                        ->icon('heroicon-o-qr-code')
                        ->color('info')
                        ->visible(fn () => (auth()->user()?->isAdmin() ?? false)
                            || (auth()->user()?->isOwner() ?? false)
                            || (auth()->user()?->isStreamer() ?? false))
                        // The page owns the capture. The camera reports back
                        // through a window event carrying only the code, so
                        // something has to remember which item it was opened
                        // for, and the record is not in scope by then.
                        ->action(fn (InventoryItem $record, $livewire) => $livewire->startBarcodeScan($record->getKey())),
                    static::deleteItemAction(),
                    static::restoreItemAction(),
                ])->visible(fn () => static::canManageStock()),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    ExportBulkAction::make(),
                    \Filament\Actions\BulkAction::make('reset_selected_stock')
                        ->label('Reset selected stock')->icon('heroicon-o-arrow-path')->color('danger')
                        ->visible(fn () => \App\Services\InventoryCountReset::canReset(auth()->user()))
                        ->requiresConfirmation()->modalHeading('Reset selected products’ stock to zero?')
                        ->modalDescription('Resets only selected products, across all their locations. Products, prices and history are kept.')
                        ->schema([
                            Textarea::make('reason')->label('Reason for reset')->required()->minLength(3)->maxLength(500),
                            TextInput::make('confirmation')->label('Type RESET SELECTED STOCK to confirm')->required()->rule('in:RESET SELECTED STOCK'),
                        ])
                        ->action(function (\Illuminate\Database\Eloquent\Collection $records, array $data): void {
                            $result = app(\App\Services\InventoryCountReset::class)->reset(auth()->user(), $data['confirmation'], $data['reason'], $records->modelKeys());
                            Notification::make()->title('Selected stock reset')->body($result['rows'].' stock rows reset to zero.')->success()->send();
                        })->deselectRecordsAfterCompletion(),
                    \Filament\Actions\BulkAction::make('delete_selected')
                        ->label('Delete selected')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn () => static::canDeleteAny())
                        ->requiresConfirmation()
                        ->modalHeading('Delete the selected items?')
                        ->modalDescription('Deleted items can be restored from the "Deleted items" filter.')
                        ->schema([
                            Toggle::make('write_off')->label('Also delete items that still have stock (write that stock off)')
                                ->helperText('Off: items with stock are skipped. On: their stock is set to 0 and recorded in the inventory log.'),
                            Textarea::make('reason')->label('Reason (optional)')->rows(2),
                        ])
                        ->action(function (\Illuminate\Database\Eloquent\Collection $records, array $data): void {
                            $deleter = app(\App\Services\InventoryItemDeleter::class);
                            $deleted = 0; $skipped = 0; $units = 0.0;
                            foreach ($records as $record) {
                                if ($record->trashed()) continue;
                                try {
                                    $units += $deleter->delete($record, (bool) ($data['write_off'] ?? false), $data['reason'] ?? null);
                                    $deleted++;
                                } catch (\DomainException) {
                                    $skipped++;
                                }
                            }
                            Notification::make()
                                ->title($deleted . ' item(s) deleted')
                                ->body(trim(($units > 0 ? rtrim(rtrim(number_format($units, 2), '0'), '.') . ' units written off. ' : '') . ($skipped > 0 ? "{$skipped} skipped — they still hold stock." : '')) ?: null)
                                ->{$skipped > 0 ? 'warning' : 'success'}()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    \Filament\Actions\BulkAction::make('restore_selected')
                        ->label('Restore selected')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('success')
                        ->visible(fn () => static::canDeleteAny())
                        ->action(function (\Illuminate\Database\Eloquent\Collection $records): void {
                            $n = 0;
                            foreach ($records as $record) if ($record->trashed() && app(\App\Services\InventoryItemDeleter::class)->restore((int) $record->getKey())) $n++;
                            Notification::make()->title($n . ' item(s) restored')->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->striped()
            ->persistFiltersInSession()
            ->paginationPageOptions(\App\Support\MobileTablePagination::options([10, 25, 50]))
            ->defaultPaginationPageOption(\App\Support\MobileTablePagination::defaultPageSize(25))
            ->deferLoading()
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\InventoryItemResource\RelationManagers\BarcodesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventoryItems::route('/'),
            'quick-add' => Pages\QuickAddInventoryItem::route('/quick-add'),
            'create' => Pages\CreateInventoryItem::route('/create'),
            'view' => Pages\ViewInventoryItem::route('/{record}'),
            'edit' => Pages\EditInventoryItem::route('/{record}/edit'),
            'stock' => Pages\ManageStock::route('/{record}/stock'),
        ];
    }
}

