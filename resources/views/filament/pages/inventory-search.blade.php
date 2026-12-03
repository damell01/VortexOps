<x-filament-panels::page>
    <div class="space-y-3">
        <!-- Search & Filters Panel -->
        <div class="bg-white dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700 p-3 sm:p-4">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-2">Search & Filter</h2>

            <div class="space-y-4">
                <!-- Main search input -->
                <div>
                    <label for="vx-search-searchQuery" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Search</label>
                    <input id="vx-search-searchQuery" wire:model.live.debounce.500ms="searchQuery" type="text" placeholder="Search by name, SKU, barcode, or UPC..."
                        class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-500 focus:ring-2 focus:ring-primary-500 focus:border-transparent" />
                </div>

                <!-- Filters Grid -->
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                    <!-- Category Filter -->
                    <div>
                        <label for="vx-search-categoryFilter" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Category</label>
                        <select id="vx-search-categoryFilter" wire:model.live="categoryFilter"
                            class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:border-transparent">
                            <option value="">All Categories</option>
                            @foreach(\App\Models\InventoryItem::distinct()->pluck('category')->filter() as $cat)
                            <option value="{{ $cat }}">{{ $cat }}</option>
                            @endforeach
                        </select>
                    </div>

                    <!-- Vendor Filter -->
                    <div>
                        <label for="vx-search-vendorFilter" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Vendor</label>
                        <select id="vx-search-vendorFilter" wire:model.live="vendorFilter"
                            class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:border-transparent">
                            <option value="">All Vendors</option>
                            @foreach(\App\Models\Vendor::orderBy('name')->pluck('name') as $vendor)
                            <option value="{{ $vendor }}">{{ $vendor }}</option>
                            @endforeach
                        </select>
                    </div>

                    <!-- Stock Status -->
                    <div class="space-y-2">
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Stock Status</label>
                        <div class="flex items-center gap-3">
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" wire:model.live="lowStockOnly" class="rounded" />
                                <span class="text-sm text-gray-700 dark:text-gray-300">Low Stock</span>
                            </label>
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" wire:model.live="noStockOnly" class="rounded" />
                                <span class="text-sm text-gray-700 dark:text-gray-300">Out of Stock</span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Active/Inactive Toggle -->
                <div>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" wire:model.live="activeOnly" class="rounded" />
                        <span class="text-sm font-medium text-gray-700 dark:text-gray-300">Active items only</span>
                    </label>
                </div>

                <!-- Sort Options -->
                <div class="grid grid-cols-2 gap-4 pt-4 border-t border-gray-200 dark:border-gray-700">
                    <div>
                        <label for="vx-search-sortBy" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Sort By</label>
                        <select id="vx-search-sortBy" wire:model.live="sortBy"
                            class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:border-transparent">
                            <option value="name">Name</option>
                            <option value="sku">SKU</option>
                            <option value="category">Category</option>
                            <option value="average_cost">Cost</option>
                            <option value="created_at">Date Added</option>
                        </select>
                    </div>

                    <div>
                        <label for="vx-search-sortDirection" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Order</label>
                        <select id="vx-search-sortDirection" wire:model.live="sortDirection"
                            class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:border-transparent">
                            <option value="asc">Ascending</option>
                            <option value="desc">Descending</option>
                        </select>
                    </div>
                </div>

                <!-- Action Buttons -->
                <div class="flex gap-2 pt-4 border-t border-gray-200 dark:border-gray-700 flex-wrap">
                    <button type="button" wire:click="clearFilters" wire:loading.attr="disabled" wire:target="clearFilters,loadFilter,deleteFilter" class="px-4 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 border border-gray-300 dark:border-gray-600 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 transition">
                        <x-heroicon-o-x-mark class="h-4 w-4 inline mr-1" />
                        Clear Filters
                    </button>

                    <!-- Save Filter Modal Trigger -->
                    <div x-data="{ open: false }" x-on:inventory-filter-saved.window="open = false" class="flex-1 flex gap-2">
                        <button @click="open = true" class="px-4 py-2 text-sm font-medium text-white bg-primary-600 hover:bg-primary-500 rounded-lg transition">
                            <x-heroicon-o-bookmark class="h-4 w-4 inline mr-1" />
                            Save Filter
                        </button>

                        <!-- Modal -->
                        {{-- x-cloak: full-viewport overlay, inert until Alpine boots. --}}
                        <div x-cloak x-show="open" x-on:keydown.escape.stop="open = false" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 rounded-lg">
                            <div role="dialog" aria-modal="true" aria-labelledby="vx-save-filter-title" x-trap.inert.noscroll="open" class="bg-white dark:bg-gray-800 rounded-lg p-6 max-w-md w-full mx-4">
                                <h3 id="vx-save-filter-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Save Search Filter</h3>
                                <input wire:model="savedFilterName" aria-label="Filter name" maxlength="100" @error('savedFilterName') aria-invalid="true" aria-describedby="vx-filter-name-error" @enderror type="text" placeholder="Filter name (e.g., 'Low Stock Cards')"
                                    class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white mb-4" />
                                @error('savedFilterName')<p id="vx-filter-name-error" data-validation-error class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
                                <div class="flex gap-2">
                                    <button type="button" wire:click="saveFilter" wire:loading.attr="disabled" wire:target="saveFilter" class="flex-1 px-4 py-2 bg-primary-600 hover:bg-primary-500 text-white rounded-lg font-medium transition">
                                        <span wire:loading.remove wire:target="saveFilter">Save</span><span wire:loading wire:target="saveFilter">Saving…</span>
                                    </button>
                                    <button @click="open = false" class="flex-1 px-4 py-2 bg-gray-200 dark:bg-gray-700 text-gray-900 dark:text-white rounded-lg font-medium transition">
                                        Cancel
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div role="status" class="text-sm text-gray-500" wire:loading wire:target="searchQuery,categoryFilter,vendorFilter,lowStockOnly,noStockOnly,activeOnly,sortBy,sortDirection,clearFilters,loadFilter">Updating inventory results…</div>
        <!-- Saved Filters -->
        @if(count($savedFilters) > 0)
        <div class="bg-white dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700 p-4">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">Saved Filters</h3>
            <div class="flex gap-2 flex-wrap">
                @foreach($savedFilters as $filter)
                <div class="inline-flex items-center gap-2 px-3 py-1 bg-primary-100 dark:bg-primary-900/30 text-primary-800 dark:text-primary-300 rounded-full text-sm">
                    <button type="button" wire:click="loadFilter(@js($filter))" wire:loading.attr="disabled" wire:target="loadFilter,deleteFilter,clearFilters" class="hover:underline font-medium">
                        {{ $filter }}
                    </button>
                    <button type="button" aria-label="Remove saved filter {{ $filter }}" wire:click="deleteFilter(@js($filter))" wire:confirm="Remove this saved filter? Your inventory will not change." wire:loading.attr="disabled" wire:target="loadFilter,deleteFilter,clearFilters" class="hover:text-primary-600 dark:hover:text-primary-200">
                        <x-heroicon-o-x-mark class="h-4 w-4" />
                    </button>
                </div>
                @endforeach
            </div>
        </div>
        @endif

        <!-- Results -->
        <div class="bg-white dark:bg-gray-800 rounded-lg border border-gray-200 dark:border-gray-700 overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                <h3 class="text-lg font-semibold text-gray-900 dark:text-white">
                    Results ({{ number_format($this->totalResults) }})@if($this->totalResults > count($this->results))<span class="ml-2 text-sm font-normal text-gray-500">showing {{ count($this->results) }}</span>@endif
                </h3>
            </div>

            @if(count($this->results) === 0)
            <div class="px-6 py-8 text-center text-gray-500 dark:text-gray-400">
                <x-heroicon-o-magnifying-glass class="h-12 w-12 mx-auto mb-3 opacity-50" />
                <p>No inventory items found matching your search criteria.</p>
                <button type="button" wire:click="clearFilters" wire:loading.attr="disabled" wire:target="clearFilters" class="mt-3 min-h-10 rounded-lg border border-gray-300 px-4 py-2 font-semibold dark:border-gray-600">Clear filters</button>
            </div>
            @else
            <div class="overflow-x-auto vx-table-scroll" role="region" aria-label="Inventory search results" tabindex="0">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 dark:bg-gray-700 border-b border-gray-200 dark:border-gray-600">
                        <tr>
                            <th class="px-6 py-3 text-left text-gray-600 dark:text-gray-300 font-medium">Item</th>
                            <th class="px-6 py-3 text-left text-gray-600 dark:text-gray-300 font-medium">SKU / Barcode</th>
                            <th class="px-6 py-3 text-center text-gray-600 dark:text-gray-300 font-medium">Stock</th>
                            <th class="px-6 py-3 text-left text-gray-600 dark:text-gray-300 font-medium">Category</th>
                            <th class="px-6 py-3 text-right text-gray-600 dark:text-gray-300 font-medium">Current Avg Cost</th>
                            <th class="px-6 py-3 text-right text-gray-600 dark:text-gray-300 font-medium">Target Selling Price</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach($this->results as $item)
                        <tr wire:key="result-{{ $item->id }}" class="hover:bg-gray-50 dark:hover:bg-gray-800 transition">
                            <td class="px-6 py-3">
                                <a href="{{ \App\Filament\Resources\InventoryItemResource::getUrl('view', ['record' => $item]) }}" class="text-primary-600 underline underline-offset-2 hover:text-primary-700 font-medium dark:text-primary-400">
                                    {{ $item->name }}
                                </a>
                                @if(!$item->is_active)
                                <span class="ml-2 text-xs bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-300 px-2 py-0.5 rounded">Inactive</span>
                                @endif
                            </td>
                            <td class="px-6 py-3 text-xs font-mono text-gray-600 dark:text-gray-400">
                                {{ $item->sku }} {{ $item->barcode ? '/ ' . $item->barcode : '' }}
                            </td>
                            <td class="px-6 py-3 text-center font-semibold {{ $item->totalQuantity() <= ($item->reorder_level ?? 0) ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                                {{ number_format($item->totalQuantity()) }}
                            </td>
                            <td class="px-6 py-3 text-sm text-gray-600 dark:text-gray-400">{{ $item->category ?? '—' }}</td>
                            <td class="px-6 py-3 text-right text-gray-900 dark:text-white">{{ $item->totalQuantity() <= 0 ? '—' : ($item->average_cost === null ? 'Unknown' : '$' . number_format((float) $item->average_cost, 2)) }}}}</td>
                            <td class="px-6 py-3 text-right font-semibold text-gray-900 dark:text-white">
                                {{ $item->sale_price === null ? 'Not set' : '$'.number_format((float) $item->sale_price, 2) }}
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($this->totalResults > count($this->results))
            <div class="border-t border-gray-200 px-6 py-3 text-center dark:border-gray-700">
                <button type="button" wire:click="showMore" wire:loading.attr="disabled" wire:target="showMore" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">
                    <span wire:loading.remove wire:target="showMore">Show {{ min($this::PAGE, $this->totalResults - count($this->results)) }} more</span><span wire:loading wire:target="showMore">Loading…</span>
                </button>
            </div>
            @endif
            @endif
        </div>
    </div>
</x-filament-panels::page>
.number_format((float) $item->average_cost, 2)) }}</td>
                            <td class="px-6 py-3 text-right font-semibold text-gray-900 dark:text-white">
                                {{ $item->sale_price === null ? 'Not set' : '$'.number_format((float) $item->sale_price, 2) }}
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($this->totalResults > count($this->results))
            <div class="border-t border-gray-200 px-6 py-3 text-center dark:border-gray-700">
                <button type="button" wire:click="showMore" wire:loading.attr="disabled" wire:target="showMore" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">
                    <span wire:loading.remove wire:target="showMore">Show {{ min($this::PAGE, $this->totalResults - count($this->results)) }} more</span><span wire:loading wire:target="showMore">Loading…</span>
                </button>
            </div>
            @endif
            @endif
        </div>
    </div>
</x-filament-panels::page>
