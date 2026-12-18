<?php

namespace App\Http\Controllers;

use App\Filament\Pages\AccountingReports;
use App\Services\AccountingWorkbookHistory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AccountingWorkbookHistoryController extends Controller
{
    public function store(Request $request, AccountingWorkbookHistory $history)
    {
        $user = $request->user();
        abort_unless(AccountingReports::canAccess() && $user->isOwner() && !$user->isAccounting(),403);
        $data=$request->validate([
            'business'=>['required','integer',Rule::in($history->businesses($user)->keys()->all())],
            'workbook'=>['required','file','mimes:xlsx','max:20480'],
        ]);
        $history->save((int)$data['business'],$data['workbook']);
        return redirect()->route('filament.admin.pages.accounting-reports',['history'=>1,'business'=>$data['business']])
            ->with('history_status','Historical workbook uploaded. Live transactions are unchanged.');
    }
}
