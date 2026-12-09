<?php
namespace App\Services;

use App\Models\Payout;
use Illuminate\Support\Collection;

final class ChannelPayoutReport
{
    public function rows(?int $business, string $from, string $until, bool $pairOnly = false, ?int $runId = null): Collection
    {
        if (! $business) return collect();
        return Payout::query()->when($runId !== null, fn ($q) => $q->where('weekly_payout_batch_id', $runId))->whereHas('streamer', fn ($q) => $q->where('business_id',$business)->where('member_type','streamer'))
            ->whereHas('show', fn ($q) => $q->inPayrollPeriod($from,$until)->where('status','!=','cancelled'))
            ->with(['show.channel','streamer'])->get()
            ->filter(fn ($p) => ! $pairOnly || in_array(preg_replace('/[^a-z]/','',strtolower($p->show?->channel?->name ?? '')),['vortexbreaks','vortexcards'],true))
            ->groupBy(fn ($p) => $p->streamer_id.':'.$p->show->whatnot_channel_id.':'.$p->status)
            ->map(fn ($rows) => ['streamer'=>$rows->first()->streamer->name,'channel'=>($rows->first()->show->channel?->name ?? 'No channel'),'status'=>$rows->first()->status,
                'shows'=>$rows->pluck('show_id')->unique()->count(),'tips'=>$rows->sum('tips_included'),'deductions'=>$rows->sum('ledger_charges_deducted'),'payout'=>$rows->sum('calculated_payout')])->values();
    }
}
