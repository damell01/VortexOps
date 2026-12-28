<?php

namespace App\Support;

use App\Models\Product;

/**
 * Small, server-side product search used by async pickers.
 *
 * Keep large product catalogs out of HTML <select> elements. Callers send the
 * text the user typed and receive only a short list of matching products.
 */
class ProductSearch
{
    private const COLUMNS = ['id', 'name', 'sku', 'upc', 'barcode', 'unit_cost', 'average_cost', 'is_container'];

    /**
     * Async type-ahead: nothing until two characters, keeps a compact dropdown
     * from flashing the whole catalog at every keystroke.
     *
     * @return array<int, array{id:int,name:string,sku:?string,upc:?string,barcode:?string,unit_cost:?float,is_container:bool}>
     */
    public static function search(string $term, int $limit = 12, ?array $locationIds = null): array
    {
        $term = trim($term);

        if (mb_strlen($term) < 2) {
            return [];
        }

        return static::baseQuery($locationIds)
            ->where(function ($query) use ($term): void {
                $like = '%' . $term . '%';
                $query->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('upc', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('description', 'like', $like);
            })
            ->orderByRaw('CASE WHEN name = ? THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END', [$term, $term . '%'])
            ->orderBy('name')
            ->limit(max(1, min($limit, 25)))
            ->select(self::COLUMNS)
            ->selectRaw(Product::costBasisSql().' AS resolved_cost_basis')
            ->get()
            ->map(fn (Product $product) => static::toArray($product))
            ->all();
    }

    /**
     * Catalog picker: an empty term lists active products alphabetically
     * instead of returning nothing, so opening the picker shows something to
     * scroll through immediately rather than an empty box waiting for input.
     *
     * @return array<int, array{id:int,name:string,sku:?string,upc:?string,barcode:?string,unit_cost:?float,is_container:bool}>
     */
    public static function browse(string $term = '', int $limit = 50, ?array $locationIds = null): array
    {
        $term = trim($term);
        $query = static::baseQuery($locationIds);

        if ($term !== '') {
            $like = '%' . $term . '%';
            $query->where(function ($query) use ($term, $like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('upc', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('description', 'like', $like);
            })->orderByRaw('CASE WHEN name = ? THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END', [$term, $term . '%']);
        }

        return $query->orderBy('name')
            ->limit(max(1, min($limit, 100)))
            ->select(self::COLUMNS)
            ->selectRaw(Product::costBasisSql().' AS resolved_cost_basis')
            ->get()
            ->map(fn (Product $product) => static::toArray($product))
            ->all();
    }

    /** @param list<int>|null $locationIds  Only products with a stock line at one of these; null for all. */
    private static function baseQuery(?array $locationIds = null): \Illuminate\Database\Eloquent\Builder
    {
        return Product::query()->where('is_active', true)
            ->when($locationIds !== null, fn ($q) => $q->whereExists(fn ($s) => $s->from('inventory_stock')
                ->whereColumn('inventory_stock.inventory_item_id', 'products.id')
                ->whereIn('inventory_stock.inventory_location_id', $locationIds ?: [0])));
    }

    /** @return array{id:int,name:string,sku:?string,upc:?string,barcode:?string,unit_cost:?float,is_container:bool} */
    private static function toArray(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'upc' => $product->upc,
            'barcode' => $product->barcode,
            'unit_cost' => $product->resolved_cost_basis === null ? null : (float) $product->resolved_cost_basis,
            'is_container' => (bool) $product->is_container,
        ];
    }
}
