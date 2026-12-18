<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasModuleAccess;
use App\Services\InventoryVelocityService;
use App\Support\AdminModules;
use Filament\Pages\Page;
use App\Support\NavVisibility;

class InventoryVelocityAnalytics extends Page
{
    use HasModuleAccess;

    protected static string $moduleSlug = 'inventory';
    protected static ?string $title = 'Velocity Analytics';

    /**
     * Stock values sit on this page, so it has the audience of its sibling
     * Product Insights: admins, or a role Roles & Permissions grants it to.
     * It used to open for anyone signed in, which mattered little while no
     * menu linked to it.
     */
    protected static function passesModuleAccessCheck(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return AdminModules::navigationGroupFor('inventory');
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-bolt';
    }

    public static function shouldRegisterNavigation(): bool
    {
        // Nav visibility is configured per role in Settings; without this
        // check an override here silently ignored that setting and the link
        // stayed in the sidebar regardless.
        if (NavVisibility::isHiddenForUser(static::class, auth()->user())) {
            return false;
        }

        return false;
    }

    public static function getNavigationLabel(): string
    {
        return 'Velocity Analytics';
    }

    public static function getNavigationSort(): ?int
    {
        return 999;
    }

    public function getView(): string
    {
        return 'filament.pages.inventory-velocity-analytics';
    }

    public function getSubheading(): ?string
    {
        return 'Identify fast movers, slow movers, and dead stock for optimization';
    }

    // ── Computed Properties ────────────────────────────────────────────────

    private ?InventoryVelocityService $velocityService = null;

    /** One instance per request, so its ranking is computed once for every panel. */
    private function velocity(): InventoryVelocityService
    {
        return $this->velocityService ??= app(InventoryVelocityService::class);
    }

    public function getSummaryProperty(): array
    {
        return $this->velocity()->getSummary(30);
    }

    public function getFastMoversProperty(): array
    {
        return $this->velocity()->getFastMovers(30, 10);
    }

    public function getSlowMoversProperty(): array
    {
        return $this->velocity()->getSlowMovers(30, 10);
    }

    public function getDeadStockProperty(): array
    {
        return $this->velocity()->getDeadStock(30, 10);
    }

    public function getHighValueFastMoversProperty(): array
    {
        return $this->velocity()->getHighValueFastMovers(30, 10);
    }

    public function getAllRankedProperty(): array
    {
        return $this->velocity()->getRankedByVelocity(30);
    }
}
