<?php

namespace App\Services;

use App\Models\Streamer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MarketplaceOwnership
{
    public function __construct(private readonly MarketplaceEarnings $earnings) {}

    public function listing(object $order): ?string
    {
        $listing = $this->earnings->forOrders([$order])[$order->id]['ownership_listing_id'] ?? null;

        return $listing !== null && strlen($listing) <= 191 ? $listing : null;
    }

    public function verify(object $order, int $streamerId, int $actorId): void
    {
        $listing = $this->listing($order);
        if ($listing === null) {
            throw ValidationException::withMessages(['rememberListing' => 'This order needs one verified listing ID before it can be remembered.']);
        }

        $key = ['whatnot_channel_id' => $order->whatnot_channel_id, 'listing_key' => hash('sha256', $listing)];
        DB::table('marketplace_listing_owners')->insertOrIgnore($key + [
            'listing_id' => $listing, 'streamer_id' => $streamerId, 'verified_by' => $actorId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $mapping = DB::table('marketplace_listing_owners')->where($key)->lockForUpdate()->first();
        if ($mapping->revoked_at === null && (int) $mapping->streamer_id !== $streamerId) {
            throw ValidationException::withMessages(['rememberListing' => 'This listing is already verified for another streamer. Turn off the existing rule before changing it.']);
        }
        DB::table('marketplace_listing_owners')->where($key)->update([
            'streamer_id' => $streamerId, 'verified_by' => $actorId, 'revoked_at' => null, 'updated_at' => now(),
        ]);
    }

    public function revoke(object $order): void
    {
        $listing = $this->listing($order);
        if ($listing === null) {
            throw ValidationException::withMessages(['orderId' => 'This order does not identify a single listing.']);
        }

        DB::table('marketplace_listing_owners')->where('whatnot_channel_id', $order->whatnot_channel_id)
            ->where('listing_key', hash('sha256', $listing))->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    public function assignForChannel(int $channelId): int
    {
        $rules = DB::table('marketplace_listing_owners')->where('whatnot_channel_id', $channelId)
            ->whereNull('revoked_at')->pluck('listing_id');
        if ($rules->isEmpty()) {
            return 0;
        }

        $assigned = 0;
        $candidates = DB::table('marketplace_orders')->where('whatnot_channel_id', $channelId)->whereNull('streamer_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('marketplace_assignment_history')
                ->whereColumn('marketplace_order_id', 'marketplace_orders.id'))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('whatnot_ledger_entries as evidence')
                ->whereColumn('evidence.whatnot_channel_id', 'marketplace_orders.whatnot_channel_id')
                ->whereColumn('evidence.whatnot_order_id', 'marketplace_orders.whatnot_order_id')
                ->whereNotNull('evidence.completed_date')->whereIn(DB::raw('TRIM(evidence.listing_id)'), $rules));

        foreach ($candidates->lazyById(100) as $candidate) {
            $assigned += (int) DB::transaction(fn () => $this->assignOrder($candidate->id, $channelId));
        }

        return $assigned;
    }

    private function assignOrder(int $orderId, int $channelId): bool
    {
        $order = DB::table('marketplace_orders')->where('id', $orderId)->where('whatnot_channel_id', $channelId)
            ->whereNull('streamer_id')->lockForUpdate()->first();
        if (! $order || DB::table('marketplace_assignment_history')->where('marketplace_order_id', $orderId)->exists()
            || DB::table('payouts')->where('marketplace_order_id', $orderId)->exists()) {
            return false;
        }

        $listing = $this->listing($order);
        if ($listing === null) {
            return false;
        }

        $rule = DB::table('marketplace_listing_owners')->where('whatnot_channel_id', $channelId)
            ->where('listing_key', hash('sha256', $listing))->whereNull('revoked_at')->lockForUpdate()->first();
        if (! $rule || ! Streamer::whereKey($rule->streamer_id)->where('member_type', 'streamer')->where('status', 'active')->exists()) {
            return false;
        }

        $note = 'Automatically assigned using verified listing '.$listing;
        DB::table('marketplace_assignment_history')->insert([
            'marketplace_order_id' => $orderId, 'previous_streamer_id' => null, 'streamer_id' => $rule->streamer_id,
            'actor_id' => $rule->verified_by, 'reason' => $note, 'created_at' => now(),
        ]);
        DB::table('marketplace_orders')->where('id', $orderId)->update([
            'streamer_id' => $rule->streamer_id, 'assigned_by' => $rule->verified_by, 'assigned_at' => now(),
            'assignment_note' => $note, 'updated_at' => now(),
        ]);

        return true;
    }
}
