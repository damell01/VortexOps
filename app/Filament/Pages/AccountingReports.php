<?php
namespace App\Filament\Pages;

use App\Support\AdminModules;
use Filament\Pages\Page;

class AccountingReports extends Page
{
    protected static ?string $title = 'Accounting Reports';
    protected static ?string $slug = 'accounting-reports';
    protected static string|\UnitEnum|null $navigationGroup = 'Payroll';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';
    protected string $view = 'filament.pages.accounting-reports';

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        return AdminModules::isEnabled('reporting') && $user && !$user->isAccounting() && $user->isAdmin() && $user->canSeeBusinessFinancials() && !\App\Support\NavVisibility::isHiddenForUser(static::class,$user);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(),403);

        \Livewire\Livewire::forceAssetInjection();
    }

    protected function getViewData(): array
    {
        $request = request();
        $report = $request->query('report','profit');
        if ($report === 'loans') return app(\App\Http\Controllers\AccountingLoanReportController::class)->adminViewData($request) + ['report'=>'loans'];
        abort_unless(in_array($report,['sales','payroll','profit'],true),404);
        return app(\App\Http\Controllers\AccountingReportController::class)->adminViewData($request,$report);
    }
}
