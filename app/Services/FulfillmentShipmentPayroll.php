<?php

namespace App\Services;

use App\Models\FulfillmentRun;
use App\Models\Payout;
use App\Models\Streamer;
use App\Models\WeeklyPayoutBatch;
use Illuminate\Support\Facades\DB;

final class FulfillmentShipmentPayroll
{
    public const TYPE = 'fulfillment_shipments';

    public function sync(WeeklyPayoutBatch $batch, bool $checkOnly = false, bool $existingOnly = false): array
    {
        return DB::transaction(function () use ($batch, $checkOnly, $existingOnly) {
            $batch = WeeklyPayoutBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($batch->status !== 'draft' || !in_array($batch->kind,[null,'wages'],true)) return [];
            $warnings = [];
            $keep = [];
            $runs = FulfillmentRun::query()->whereIn('status',[FulfillmentRun::COMPLETED,FulfillmentRun::APPROVED])
                ->whereHas('show',fn ($q)=>$q->where('is_operational',true)->where('status','!=','cancelled')
                    ->inPayrollPeriod($batch->week_start,$batch->week_end))
                ->with(['show','packers'])->orderBy('id')->lockForUpdate()->get();
            foreach ($runs->groupBy('show_id') as $group) {
                $run = $group->first();
                $members = Streamer::query()->whereIn('user_id',$run->packers->pluck('id'))->where('member_type','fulfillment')->get()->keyBy('user_id');
                $eligible = $members->filter(fn ($m)=>$m->compensationValue('payout_type')==='pwe_labels'
                    && ($batch->business_id===null || (int)$m->business_id===(int)$batch->business_id));
                $title = $run->show->title ?: "Show #{$run->show_id}";
                if ($eligible->isEmpty()) continue;
                if ($group->count()!==1 || $members->count()!==$run->packers->count()) {
                    $warnings[]="$title — conflicting packing runs or missing contributor profiles.";
                    continue;
                }
                $counts = app(PayoutService::class)->importedShipmentSplit($run->show);
                if ($counts===null) {
                    $warnings[]="$title — complete Whatnot PWE and label counts are required.";
                    continue;
                }
                // Returned pool shows can have historical contributors, but
                // only one worker is normally responsible for the shipment pay.
                // Never infer an even split for a reassigned show.
                if ($run->station_id === null && $run->packers->count() > 1
                    && (!$run->payroll_handoff_at || !$run->payroll_allocations)) {
                    $warnings[]="$title — returned show has multiple historical contributors; confirm shipment credit before payroll.";
                    continue;
                }
                $method = $run->packers->count()===1 ? 'single' : $run->payroll_split_method;
                if (!in_array($method,['single','even','custom'],true) || ($method==='custom' && !$run->payroll_allocations)) {
                    $warnings[]="$title — confirm a structured worker shipment allocation before payroll.";
                    continue;
                }
                try {
                    $allocated = FulfillmentShipmentAllocation::resolve(
                        $run->packers->pluck('id')->all(), $counts['pwe'], $counts['labels'],
                        $run->payroll_allocations ? 'custom' : $method, $run->payroll_allocations ?? []
                    );
                } catch (\Illuminate\Validation\ValidationException $e) {
                    $warnings[]="$title — saved worker allocation no longer matches Whatnot totals or contributors; review required.";
                    continue;
                }
                foreach ($eligible as $userId=>$member) {
                    if (!$member->business_id) {
                        $warnings[]="$title — {$member->name} needs a payroll business.";
                        continue;
                    }
                    $a = $allocated[$userId];
                    $pweRate = $member->compensationValue('pwe_rate');
                    $labelRate = $member->compensationValue('label_rate');
                    if (($a['pwe']>0 && ($pweRate===null || $pweRate<0)) || ($a['labels']>0 && ($labelRate===null || $labelRate<0))) {
                        $warnings[]="$title — {$member->name} needs shipment compensation rates.";
                        continue;
                    }
                    $existing = Payout::query()->where('show_id',$run->show_id)->where('streamer_id',$member->id)->lockForUpdate()->get();
                    if ($existing->contains(fn ($p)=>$p->payout_type!==self::TYPE)) {
                        $warnings[]="$title — {$member->name} has another show payout; review to avoid duplicate compensation.";
                        continue;
                    }
                    $line = $existing->first();
                    if ($existing->count()>1 || ($line && ($line->status!=='draft' || ($line->weekly_payout_batch_id && (int)$line->weekly_payout_batch_id!==(int)$batch->id)))) {
                        if ($line && (int)$line->weekly_payout_batch_id===(int)$batch->id) $keep[]=$line->id;
                        $warnings[]="$title — {$member->name} already has a closed or conflicting shipment payout.";
                        continue;
                    }
                    $amount = round((float)$pweRate*$a['pwe'],2)+round((float)$labelRate*$a['labels'],2);
                    if ($checkOnly) {
                        if (!$line || (int)$line->weekly_payout_batch_id !== (int)$batch->id
                            || (int)$line->pwe_count !== $a['pwe'] || (int)$line->label_count !== $a['labels']
                            || (int)round((float)$line->calculated_payout * 100) !== (int)round($amount * 100)) {
                            $warnings[]="$title — {$member->name}'s fulfillment payout is missing or out of date. Recalculate payroll.";
                        } else {
                            $keep[]=$line->id;
                        }
                        continue;
                    }
                    $identity = "show:{$run->show_id}:{$member->id}:".self::TYPE;
                    if (in_array($identity, $batch->payout_exclusions ?? [], true)) continue;
                    if ($existingOnly && (!$line || (int)$line->weekly_payout_batch_id !== (int)$batch->id)) continue;
                    if ($line && ($line->isManualPayrollAmount() || ($existingOnly && !$line->isAutomaticPayrollAmount('fulfillment_formula')))) {
                        $keep[] = $line->id;
                        if (round((float)$line->calculated_payout, 2) !== round($amount, 2))
                            $warnings[] = "$title — {$member->name}'s saved manual or historical shipment payout differs; review required.";
                        continue;
                    }
                    $hash = hash('sha256',json_encode([$run->id,$a,$method],JSON_THROW_ON_ERROR));
                    if ($existingOnly && !$line->automaticInputChanged('fulfillment_formula',$hash)) {
                        $keep[] = $line->id;
                        continue;
                    }
                    $line ??= new Payout;
                    $line->fill([
                        'show_id'=>$run->show_id,'streamer_id'=>$member->id,'weekly_payout_batch_id'=>$batch->id,
                        'whatnot_channel_id'=>$run->show->whatnot_channel_id,'payout_type'=>self::TYPE,
                        'gross_show_revenue'=>0,'hours_worked'=>0,'pwe_count'=>$a['pwe'],'label_count'=>$a['labels'],
                        'shipments_count'=>$a['pwe']+$a['labels'],'owner_fee_deducted'=>0,'tips_included'=>0,
                        'calculated_payout'=>$amount,
                        'calculation_notes'=>"Fulfillment run #{$run->id}: Whatnot counts; {$method} allocation; {$a['pwe']} PWE × {$pweRate} + {$a['labels']} labels × {$labelRate}. Clock wages are separate.",
                        'status'=>'draft',
                    ]);
                    $line->saveAutomaticCalculation('fulfillment_formula',$hash);
                    $keep[]=$line->id;
                }
            }
            // Do not delete previously calculated earnings when source data becomes
            // incomplete. Retain the draft and surface a review warning instead.
            if (Payout::where('weekly_payout_batch_id',$batch->id)->where('payout_type',self::TYPE)->where('status','draft')->whereNotIn('id',$keep ?: [0])->exists()) {
                $warnings[]='Existing fulfillment shipment payouts require review because their current source could not be reconciled.';
            }
            return array_values(array_unique($warnings));
        });
    }
}
