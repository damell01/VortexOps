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
        if (in_array($report,['overview','streamer'],true)) return $this->centerViewData($request,$report);
        if ($report === 'loans') return app(\App\Http\Controllers\AccountingLoanReportController::class)->adminViewData($request) + ['report'=>'loans'];
        abort_unless(in_array($report,['sales','payroll','profit'],true),404);
        return app(\App\Http\Controllers\AccountingReportController::class)->adminViewData($request,$report);
    }

    /** Overview and streamer record pages of the accounting center. */
    private function centerViewData(\Illuminate\Http\Request $request, string $report): array
    {
        $center = app(\App\Services\AccountingCenter::class);
        $businesses = $center->businesses(auth()->user());
        // A business outside this person's access is refused, never quietly replaced.
        abort_if($request->filled('business') && !$businesses->has((int)$request->query('business')),403);
        $base = ['report'=>$report,'businesses'=>$businesses,'centerMode'=>true];
        if ($businesses->isEmpty()) return $base+['businessId'=>null,'filters'=>['from'=>now('America/Chicago')->startOfMonth()->toDateString(),'until'=>now('America/Chicago')->toDateString()]];
        $filters = $center->filters($request,$businesses);
        $businessId = $filters['business'];
        $base += ['businessId'=>$businessId,'filters'=>$filters];
        if ($report === 'overview') {
            return $base + ['overview'=>$center->overview($businessId,$filters['from'],$filters['until'],$request)];
        }
        $people = \App\Models\Streamer::query()->where('business_id',$businessId)->orderBy('name')->get(['id','name','member_type','status']);
        $streamerId = $request->integer('streamer');
        if (!$streamerId) {
            $figures = $center->overview($businessId,$filters['from'],$filters['until'],$request)['streamers']->keyBy('streamer_id');
            return $base + ['people'=>$people,'figures'=>$figures,'record'=>null];
        }
        $streamer = \App\Models\Streamer::query()->findOrFail($streamerId);
        $record = $center->streamer($businessId,$streamer,$filters['from'],$filters['until'],$request);
        // Only streamers of this business, or with lines recorded to it, have a record here.
        abort_unless((int)$streamer->business_id === $businessId || $record['lines']->isNotEmpty() || $record['payments']->isNotEmpty(),404);
        $selected = null;
        if ($request->filled('show')) $selected = $record['lines']->first(fn($line)=>(int)($line->show_id ?? 0) === $request->integer('show'));
        elseif ($request->filled('order')) $selected = $record['lines']->first(fn($line)=>(int)($line->order_id ?? 0) === $request->integer('order'));
        return $base + ['people'=>$people,'streamer'=>$streamer,'record'=>$record,'selected'=>$selected];
    }
}
