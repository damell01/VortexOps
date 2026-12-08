<?php

namespace App\Services;

use App\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * Whatnot net earned on the shows a business's streamers hosted, per channel,
 * for a period: "how much did VCX's streamers make on VortexBreaks and Vortex
 * Cards this pay period". A show belongs to the business of its primary
 * streamer, the same rule as the P&L and business statements. Read-only.
 */
final class BusinessChannelNet
{
    /**
     * @return array{business: ?string, total: float, shows: int, channels: list<array{channel: string, net: float, shows: int}>}
     */
    public function between(?int $businessId, string $from, string $until): array
    {
        $business = $businessId ? Business::query()->find($businessId) : null;
        if (! $business) {
            return ['business' => null, 'total' => 0.0, 'chargebacks' => 0.0, 'total_after_chargebacks' => 0.0, 'shows' => 0, 'channels' => [], 'pair' => ['net' => 0.0, 'shows' => 0, 'chargebacks' => 0.0, 'after_chargebacks' => 0.0]];
        }

        $rows = DB::table('shows')
            ->leftJoin('whatnot_channels', 'whatnot_channels.id', '=', 'shows.whatnot_channel_id')
            // Half-open by day, so a date stored with a time still counts.
            ->where('shows.show_date', '>=', $from)
            ->where('shows.show_date', '<', \Illuminate\Support\Carbon::parse($until)->addDay()->toDateString())
            ->where('shows.status', '!=', 'cancelled')
            ->whereExists(fn ($q) => $q->from('show_streamer')
                ->join('streamers', 'streamers.id', '=', 'show_streamer.streamer_id')
                ->whereColumn('show_streamer.show_id', 'shows.id')
                ->where('show_streamer.is_primary', true)
                ->where('streamers.business_id', $business->id))
            ->groupBy('shows.whatnot_channel_id', 'whatnot_channels.name')
            ->selectRaw('whatnot_channels.name as channel, COUNT(*) as shows, SUM(COALESCE(shows.whatnot_net, 0)) as net')
            ->get();

        // Ledger chargebacks on this business's shows come off the channel
        // they happened on — unless the business charges its streamers
        // (Estill), where they come off the streamer's pay instead.
        $charged = \App\Services\LedgerChargeReport::chargedBusinessId() === (int) $business->id;
        $chargebacks = $charged ? collect() : DB::table('ledger_attributions as a')
            ->join('whatnot_ledger_entries as le', 'le.id', '=', 'a.whatnot_ledger_entry_id')
            ->join('shows', 'shows.id', '=', 'a.show_id')
            ->leftJoin('whatnot_channels', 'whatnot_channels.id', '=', 'shows.whatnot_channel_id')
            ->where('a.status', 'approved')
            ->whereIn('a.category', \App\Services\LedgerChargeReport::CATEGORIES)
            ->where('shows.show_date', '>=', $from)
            ->where('shows.show_date', '<', \Illuminate\Support\Carbon::parse($until)->addDay()->toDateString())
            ->where('shows.status', '!=', 'cancelled')
            ->whereExists(fn ($q) => $q->from('show_streamer')
                ->join('streamers', 'streamers.id', '=', 'show_streamer.streamer_id')
                ->whereColumn('show_streamer.show_id', 'shows.id')
                ->where('show_streamer.is_primary', true)
                ->where('streamers.business_id', $business->id))
            ->groupBy('whatnot_channels.name')
            ->selectRaw('whatnot_channels.name as channel, SUM(le.amount) as amount, COUNT(*) as entries')
            ->get()
            ->keyBy(fn ($r) => $r->channel ?: 'No channel');

        $channels = $rows->map(function ($r) use ($chargebacks) {
            $name = $r->channel ?: 'No channel';
            $charge = round(-(float) ($chargebacks->get($name)?->amount ?? 0), 2);

            return ['channel' => $name, 'net' => round((float) $r->net, 2), 'shows' => (int) $r->shows,
                'chargebacks' => $charge, 'chargeback_entries' => (int) ($chargebacks->get($name)?->entries ?? 0),
                'after_chargebacks' => round((float) $r->net - $charge, 2)];
        })->sortByDesc('net')->values()->all();
        $chargebackTotal = round(array_sum(array_column($channels, 'chargebacks')), 2);

        return [
            'business' => $business->short_name ?: $business->name,
            'chargebacks' => $chargebackTotal,
            'total_after_chargebacks' => round((float) $rows->sum('net') - $chargebackTotal, 2),
            'total' => round((float) $rows->sum('net'), 2),
            'shows' => (int) $rows->sum('shows'),
            'channels' => $channels,
            'pair' => self::pair($channels),
        ];
    }

    /** The two stream channels payroll checks together. */
    public const PAIR_LABEL = 'Vortex Breaks + Vortex Cards';

    /**
     * Vortex Breaks and Vortex Cards added together (Vortex Shop and any other
     * channel left out), matched by name whatever the spacing or case.
     *
     * @param  list<array{channel:string,net:float,shows:int}>  $channels
     * @return array{net: float, shows: int}
     */
    public static function pair(array $channels): array
    {
        $rows = array_filter($channels, fn ($c) => in_array(preg_replace('/[^a-z]/', '', strtolower($c['channel'])), ['vortexbreaks', 'vortexcards'], true));

        $chargebacks = round(array_sum(array_map(fn ($c) => (float) ($c['chargebacks'] ?? 0), $rows)), 2);

        return ['net' => round(array_sum(array_column($rows, 'net')), 2), 'shows' => (int) array_sum(array_column($rows, 'shows')),
            'chargebacks' => $chargebacks, 'after_chargebacks' => round(array_sum(array_column($rows, 'net')) - $chargebacks, 2)];
    }

    /** The business named VCX (Vortex Collects), whose streamers' net payroll checks against. */
    public static function vcxId(): ?int
    {
        $id = Business::query()->where('short_name', 'VCX')->orWhere('name', 'Vortex Collects')->value('id');

        return $id ? (int) $id : null;
    }
}
