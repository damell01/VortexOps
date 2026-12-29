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
        $chargebacks = $charged ? collect() : $this->chargebackQuery((int) $business->id, $from, $until)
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
        $marketplaceConflicts = (int) $business->id === self::vcxId()
            ? VcxBusinessLedgerCorrections::marketplaceConflicts($this->unfilteredChargebackQuery((int) $business->id, $from, $until))->count()
            : 0;

        return [
            'business' => $business->short_name ?: $business->name,
            'chargebacks' => $chargebackTotal,
            'marketplace_conflicts' => $marketplaceConflicts,
            'total_after_chargebacks' => round((float) $rows->sum('net') - $chargebackTotal, 2),
            'total' => round((float) $rows->sum('net'), 2),
            'shows' => (int) $rows->sum('shows'),
            'channels' => $channels,
            'pair' => self::pair($channels),
        ];
    }

    /**
     * Each approved ledger charge behind a business's channel chargebacks for
     * the period, newest first — what the pay run's "Ledger chargebacks"
     * popup lists. Empty for the business that charges its streamers.
     *
     * @return list<array{id:int, date:?string, channel:string, show_id:int, show:string, streamer:?string, category:string, type:?string, message:?string, order:?string, amount:float}>
     */
    public function chargebackLines(?int $businessId, string $from, string $until): array
    {
        if (! $businessId || \App\Services\LedgerChargeReport::chargedBusinessId() === $businessId) return [];

        $lines = $this->chargebackQuery($businessId, $from, $until)
            ->orderByDesc('le.created_date')->orderByDesc('le.id')
            ->get(['le.id', 'le.created_date', 'le.amount', 'le.transaction_type', 'le.message', 'le.whatnot_order_id',
                'a.category', 'shows.id as show_id', 'shows.title as show_title', 'whatnot_channels.name as channel']);

        $hosts = DB::table('show_streamer')->join('streamers', 'streamers.id', '=', 'show_streamer.streamer_id')
            ->whereIn('show_streamer.show_id', $lines->pluck('show_id')->unique())->where('show_streamer.is_primary', true)
            ->pluck('streamers.name', 'show_streamer.show_id');

        return $lines->map(fn ($l) => [
            'id' => (int) $l->id,
            'date' => $l->created_date ? \Illuminate\Support\Carbon::parse($l->created_date)->toDateString() : null,
            'channel' => $l->channel ?: 'No channel',
            'show_id' => (int) $l->show_id,
            'show' => (string) ($l->show_title ?: 'Show #'.$l->show_id),
            'streamer' => $hosts->get($l->show_id),
            'category' => \App\Services\LedgerChargeReport::LABELS[$l->category] ?? ucfirst((string) $l->category),
            'type' => $l->transaction_type,
            'message' => $l->message,
            'order' => $l->whatnot_order_id,
            'amount' => round(-(float) $l->amount, 2),
        ])->values()->all();
    }

    /** Approved charge attributions on the business's (non-cancelled) shows in the period. */
    private function chargebackQuery(int $businessId, string $from, string $until): \Illuminate\Database\Query\Builder
    {
        $query = $this->unfilteredChargebackQuery($businessId, $from, $until);
        return $businessId === self::vcxId()
            ? VcxBusinessLedgerCorrections::excludePersonalAndMarketplace($query)
            : $query;
    }

    private function unfilteredChargebackQuery(int $businessId, string $from, string $until): \Illuminate\Database\Query\Builder
    {
        return DB::table('ledger_attributions as a')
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
                ->where('streamers.business_id', $businessId));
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
        $rows = array_filter($channels, fn ($c) => self::isPairChannel($c['channel']));

        $chargebacks = round(array_sum(array_map(fn ($c) => (float) ($c['chargebacks'] ?? 0), $rows)), 2);

        return ['net' => round(array_sum(array_column($rows, 'net')), 2), 'shows' => (int) array_sum(array_column($rows, 'shows')),
            'chargebacks' => $chargebacks, 'after_chargebacks' => round(array_sum(array_column($rows, 'net')) - $chargebacks, 2)];
    }

    public static function isPairChannel(string $name): bool
    {
        return in_array(preg_replace('/[^a-z]/', '', strtolower($name)), ['vortexbreaks', 'vortexcards'], true);
    }

    /** The business named VCX (Vortex Collects), whose streamers' net payroll checks against. */
    public static function vcxId(): ?int
    {
        $id = Business::query()->where('short_name', 'VCX')->orWhere('name', 'Vortex Collects')->value('id');

        return $id ? (int) $id : null;
    }
}
