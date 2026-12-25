<?php
namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FulfillmentPayrollHandoffService
{
    public function verify(User $actor, int $runId, int $shipments, int $pwes, bool $hardCopy): void
    {
        abort_unless($actor->isAdmin() || $actor->isFulfillmentAdmin(), 403);
        if ($shipments < 0 || $pwes < 0) {
            throw ValidationException::withMessages(['counts' => 'Counts cannot be negative.']);
        }
        DB::transaction(function () use ($actor, $runId, $shipments, $pwes, $hardCopy) {
            $run = DB::table('fulfillment_runs')->where('id', $runId)->lockForUpdate()->first();
            if (! $run || ! in_array($run->status, ['completed', 'approved'], true) || $run->payroll_handoff_at) {
                throw ValidationException::withMessages(['run' => 'Run must be completed and not handed off.']);
            }
            $show = \App\Models\Show::findOrFail($run->show_id);
            $imported = app(PayoutService::class)->importedShipmentSplit($show);
            if ($imported !== null) {
                $pwes = $imported['pwe'];
                $shipments = $pwes + $imported['labels'];
            }
            if ($pwes > $shipments) {
                throw ValidationException::withMessages(['counts'=>'PWE count cannot exceed total shipments.']);
            }
            $packedBuyers = DB::table('fulfillment_run_buyers')
                ->where('run_id', $runId)->where('status', 'packed')->count();
            if ($packedBuyers === 0 && ! $hardCopy && $imported === null) {
                throw ValidationException::withMessages(['run' => 'No completed buyer records; verify the physical worksheet first.']);
            }
            DB::table('fulfillment_runs')->where('id', $runId)->update([
                'reported_shipments' => $shipments, 'reported_pwes' => $pwes,
                'hard_copy_verified' => $hardCopy || $imported !== null, 'verified_by' => $actor->id,
                'verified_at' => now(), 'updated_at' => now(),
            ]);
        });
    }
    public function handoff(User $actor, int $runId, string $method, ?string $notes = null, array $allocations = []): void
    {
        abort_unless($actor->isAdmin() || $actor->isFulfillmentAdmin(), 403);
        if (! in_array($method, ['single', 'even', 'custom'], true)) {
            throw ValidationException::withMessages(['method' => 'Invalid split method.']);
        }
        DB::transaction(function () use ($actor, $runId, $method, $notes, $allocations) {
            $run = DB::table('fulfillment_runs')->where('id', $runId)->lockForUpdate()->first();
            if (! $run || ! $run->verified_at || $run->payroll_handoff_at || ! $run->hard_copy_verified) {
                throw ValidationException::withMessages(['run' => 'Manager verification and confirmed Whatnot counts or a verified worksheet are required.']);
            }
            if (!in_array($run->status,['completed','approved'],true) || $run->reported_shipments === null || $run->reported_pwes === null) {
                throw ValidationException::withMessages(['run'=>'A completed run with verified shipment and PWE counts is required.']);
            }
            $packerIds = DB::table('fulfillment_run_packers')->where('run_id',$runId)->pluck('user_id')->unique();
            $count = $packerIds->count();
            if (!$count) {
                throw ValidationException::withMessages(['packers'=>'No packing contributors have been recorded.']);
            }
            $profiles = \App\Models\Streamer::query()->whereIn('user_id',$packerIds)->where('member_type','fulfillment')->whereNotNull('business_id')->get()->keyBy('user_id');
            if ($packerIds->contains(fn ($id)=>!$profiles->has($id))) {
                throw ValidationException::withMessages(['packers'=>'Every contributing worker needs a linked fulfillment payroll profile and business before handoff.']);
            }
            if ($count > 1 && $method === 'single') {
                throw ValidationException::withMessages(['method' => 'Select an even or custom split for multiple packers.']);
            }
            if ($method === 'custom' && blank($notes)) {
                throw ValidationException::withMessages(['notes' => 'Describe the agreed split.']);
            }
            $resolved = FulfillmentShipmentAllocation::resolve(
                $packerIds->all(), (int)$run->reported_pwes,
                (int)$run->reported_shipments - (int)$run->reported_pwes, $method, $allocations
            );
            DB::table('fulfillment_runs')->where('id', $runId)->update([
                'payroll_allocations' => json_encode($resolved, JSON_THROW_ON_ERROR),
                'payroll_split_method' => $method, 'payroll_split_notes' => $notes,
                'payroll_handoff_at' => now(), 'payroll_handoff_by' => $actor->id,
                'updated_at' => now(),
            ]);
        });
    }

}
