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
        if ($user?->isAccounting()) return true;
        return AdminModules::isEnabled('reporting') && $user && !$user->isAccounting() && $user->isAdmin() && $user->canSeeBusinessFinancials() && !\App\Support\NavVisibility::isHiddenForUser(static::class,$user);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(),403);
    }

    protected function getViewData(): array
    {
        $request = request();
        if ($request->boolean('history')) {
            $history = app(\App\Services\AccountingWorkbookHistory::class);
            $businesses = $history->businesses(auth()->user());
            $businessId = (int)$request->query('business',$businesses->keys()->first());
            abort_if($businessId && !$businesses->has($businessId),403);
            $archive = $businessId ? $history->view($businessId,is_string($request->query('sheet'))?$request->query('sheet'):null,(int)$request->query('archive_page',1)) : ['metadata'=>null];
            return ['historyMode'=>true,'businesses'=>$businesses,'businessId'=>$businessId,'archive'=>$archive];
        }
        $report = $request->query('report','profit');
        if ($report === 'loans') return app(\App\Http\Controllers\AccountingLoanReportController::class)->adminViewData($request) + ['report'=>'loans'];
        abort_unless(in_array($report,['sales','payroll','profit'],true),404);
        return app(\App\Http\Controllers\AccountingReportController::class)->adminViewData($request,$report);
    }
}
