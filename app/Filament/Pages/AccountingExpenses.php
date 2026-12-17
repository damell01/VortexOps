<?php
namespace App\Filament\Pages;
use Filament\Pages\Page;
class AccountingExpenses extends Page
{
    protected static ?string $title = 'Monthly Expenses';
    protected static ?string $slug = 'accounting-expenses';
    protected string $view = 'filament.pages.accounting-expenses';
    protected static bool $shouldRegisterNavigation = false;
    public static function canAccess(): bool
    {
        $user = auth()->user();
        return $user && ($user->isOwner() || $user->isAdmin()) && $user->canSeeBusinessFinancials() && !$user->isAccounting();
    }
    public function mount(): void { abort_unless(static::canAccess(),403); }
    protected function getViewData(): array
    {
        return app(\App\Http\Controllers\AccountingExpenseController::class)->adminViewData(request());
    }
}
