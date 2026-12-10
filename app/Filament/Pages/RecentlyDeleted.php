<?php

namespace App\Filament\Pages;

use App\Filament\Resources\InventoryItemResource;
use App\Services\InventoryCountReset;
use App\Services\InventoryRecentlyDeleted;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * Deleted products and stock resets by date, with restore and undo.
 * See App\Services\InventoryRecentlyDeleted for how the stock is put back.
 */
class RecentlyDeleted extends Page
{
    use \App\Filament\Concerns\HasAdminNavVisibility;

    protected static string $moduleSlug = 'inventory';
    protected static ?string $title = 'Recently deleted';
    protected static ?string $slug = 'recently-deleted';

    public const RANGES = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last year'];

    #[Url(as: 'tab')] public string $tab = 'items';
    #[Url(as: 'days')] public int $days = 30;
    #[Url(as: 'q')] public string $search = '';
    /** Selected deleted products (ids as strings, as checkbox wire:model sends them). */
    public array $selected = [];

    public static function shouldRegisterNavigation(): bool { return false; }
    public function getView(): string { return 'filament.pages.recently-deleted'; }
    public function getSubheading(): ?string { return 'Bring back deleted products — with their stock — or undo a stock reset.'; }

    public static function canAccess(): bool
    {
        // A role granted this page on Roles & Permissions may see the list;
        // restoring and undoing stay admin-only (canRestoreItems/canUndoResets).
        return InventoryItemResource::canAccess()
            && (\App\Support\RoleAccess::grants(static::class) || InventoryRecentlyDeleted::canView(auth()->user()));
    }

    public function mount(): void
    {
        if (! array_key_exists($this->days, self::RANGES)) $this->days = 30;
        if (! in_array($this->tab, ['items', 'resets'], true)) $this->tab = 'items';
    }

    public function canRestoreItems(): bool { return InventoryItemResource::canDeleteAny(); }
    public function canUndoResets(): bool { return InventoryCountReset::canReset(auth()->user()); }

    #[Computed]
    public function items(): Collection
    {
        return app(InventoryRecentlyDeleted::class)->deletedItems(now()->subDays($this->days), $this->search);
    }

    #[Computed]
    public function resets(): Collection
    {
        return app(InventoryRecentlyDeleted::class)->resets(now()->subDays($this->days));
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['items', 'resets'], true) ? $tab : 'items';
    }

    public function setDays(int $days): void
    {
        $this->days = array_key_exists($days, self::RANGES) ? $days : 30;
        $this->selected = [];
        unset($this->items, $this->resets);
    }

    public function updatedSearch(): void
    {
        $this->selected = [];
        unset($this->items);
    }

    public function selectAll(): void
    {
        $this->selected = $this->items->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function restore(array|int $ids, bool $withStock = true): void
    {
        abort_unless($this->canRestoreItems(), 403);
        $ids = array_values(array_filter(array_map('intval', (array) $ids)));
        if ($ids === []) return;

        $result = app(InventoryRecentlyDeleted::class)->restoreItems($ids, $withStock);
        $this->selected = array_values(array_diff($this->selected, array_map('strval', $ids)));
        unset($this->items);

        $body = $withStock && $result['units'] > 0
            ? rtrim(rtrim(number_format($result['units'], 2), '0'), '.').' units put back at their locations.'
            : ($withStock ? 'No written-off stock was found to put back.' : 'Stock was left at zero.');
        if ($result['skipped']) $body .= ' '.implode(' ', $result['skipped']);

        Notification::make()
            ->title($result['restored'].' '.($result['restored'] === 1 ? 'product' : 'products').' restored')
            ->body($body)
            ->{$result['skipped'] ? 'warning' : 'success'}()
            ->send();
    }

    public function restoreSelected(bool $withStock = true): void
    {
        $this->restore($this->selected, $withStock);
    }

    /** Undo every reset still in place from $day (business time) onward. */
    public function undoResetsFrom(string $day): void
    {
        abort_unless($this->canUndoResets(), 403);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return;

        $result = app(InventoryRecentlyDeleted::class)->undoResetsFrom(auth()->user(), $day);
        unset($this->resets);

        if ($result['resets'] === 0) {
            Notification::make()->title('Nothing to undo')->body('Every reset from that day on has already been undone.')->warning()->send();
            return;
        }

        Notification::make()
            ->title($result['resets'].' '.($result['resets'] === 1 ? 'reset' : 'resets').' undone')
            ->body('Stock is back to how it was before '.\Illuminate\Support\Carbon::parse($day)->format('M j').'\'s resets: '.rtrim(rtrim(number_format($result['units'], 2), '0'), '.').' units put back.'.($result['skipped'] ? ' '.implode(' ', $result['skipped']) : ''))
            ->{$result['skipped'] ? 'warning' : 'success'}()
            ->send();
    }

    public function undoReset(string $resetId): void
    {
        abort_unless($this->canUndoResets(), 403);

        try {
            $result = app(InventoryRecentlyDeleted::class)->undoReset(auth()->user(), $resetId);
        } catch (\Illuminate\Validation\ValidationException $e) {
            Notification::make()->title('Nothing to undo')->body(collect($e->errors())->flatten()->first())->warning()->send();
            return;
        }
        unset($this->resets);

        Notification::make()
            ->title('Stock reset undone')
            ->body(rtrim(rtrim(number_format($result['units'], 2), '0'), '.').' units put back across '.$result['rows'].' '.($result['rows'] === 1 ? 'row' : 'rows').'.'.($result['skipped'] ? ' '.implode(' ', $result['skipped']) : ''))
            ->{$result['skipped'] ? 'warning' : 'success'}()
            ->send();
    }
}
