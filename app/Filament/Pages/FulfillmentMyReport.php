<?php

namespace App\Filament\Pages;

use App\Models\FulfillmentEvent;
use App\Models\FulfillmentRun;
use App\Support\BusinessTime;
use App\Support\FulfillmentAccess;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * My packing report: the signed-in worker's own numbers and nothing else.
 *
 * Every query is pinned to auth()->id(); there is no way to ask for anyone
 * else, so a worker can never see a teammate's figures (managers see the team
 * on Fulfillment Reports). Figures come from the recorded packing runs:
 *
 *  - A show packed by one person is all theirs: its packages, buyers, orders
 *    and active packing time (pauses left out).
 *  - A show that changed hands (returned to the pool and finished by someone
 *    else) gives each person the buyers and packages they marked, plus the
 *    rest to whoever finished it, and splits the active time by who held the
 *    show while the clock ran.
 *
 * Read-only. Pay is worked out elsewhere and is not changed by this page.
 */
class FulfillmentMyReport extends Page
{
    protected static ?string $title = 'My Packing Report';
    protected static ?string $slug = 'fulfillment/my-report';
    protected static bool $shouldRegisterNavigation = false;

    public const PERIODS = ['7' => '7 days', '30' => '30 days', '90' => '90 days', 'custom' => 'Custom'];
    public const SHOWS_PER_PAGE = 10;

    #[Url(as: 'period')]
    public string $period = '30';

    #[Url(as: 'from')]
    public ?string $from = null;

    #[Url(as: 'until')]
    public ?string $until = null;

    public int $showPage = 1;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return FulfillmentAccess::moduleEnabled()
            && (bool) ($user && (FulfillmentAccess::isManager($user) || $user->isFulfillment()));
    }

    public function getView(): string
    {
        return 'filament.pages.fulfillment-my-report';
    }

    /** The page draws its own header. */
    public function getHeading(): string { return ''; }

    public function mount(): void
    {
        if (! array_key_exists($this->period, self::PERIODS)) $this->period = '30';
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['period', 'from', 'until'], true)) {
            if (! array_key_exists($this->period, self::PERIODS)) $this->period = '30';
            $this->showPage = 1;
            unset($this->range, $this->rows, $this->totals, $this->weeks);
        }
    }

    public function setShowPage(int $page): void
    {
        $this->showPage = max(1, $page);
    }

    /** Always the signed-in person. Nothing on the page can change this. */
    private function me(): int
    {
        abort_unless(static::canAccess(), 403);

        return (int) auth()->id();
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} local start / end of day */
    #[Computed]
    public function range(): array
    {
        $tz = BusinessTime::zone();
        $today = CarbonImmutable::now($tz)->startOfDay();
        if ($this->period === 'custom') {
            $from = $this->parseDate($this->from) ?? $today->subDays(29);
            $until = $this->parseDate($this->until) ?? $today;
            if ($until->lessThan($from)) [$from, $until] = [$until, $from];
            if ($from->diffInDays($until) > 366) $from = $until->subDays(366);

            return [$from, $until->endOfDay()];
        }
        $days = (int) $this->period ?: 30;

        return [$today->subDays($days - 1), $today->endOfDay()];
    }

    private function parseDate(?string $value): ?CarbonImmutable
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return null;
        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value, BusinessTime::zone())->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * One row per show I helped finish in the period, with my share of it.
     *
     * @return Collection<int, array{run: FulfillmentRun, seconds: int, packages: int, buyers: int, orders: int, items: int, shared: bool}>
     */
    #[Computed]
    public function rows(): Collection
    {
        $me = $this->me();
        [$from, $until] = $this->range;

        $runs = FulfillmentRun::query()
            ->whereIn('status', [FulfillmentRun::COMPLETED, FulfillmentRun::APPROVED])
            ->whereBetween('finished_at', [$from->utc(), $until->utc()])
            ->whereHas('packers', fn ($q) => $q->where('users.id', $me))
            ->with(['show:id,title,show_date,whatnot_channel_id', 'show.channel:id,name'])
            ->withCount('packers')
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->get();
        if ($runs->isEmpty()) return collect();

        $ids = $runs->pluck('id');
        $shared = $runs->filter(fn (FulfillmentRun $r) => $r->packers_count > 1)->pluck('id');

        // Packed buyers and packages per run and per person who marked them
        // (null: confirmed when the show was finished).
        $buyers = DB::table('fulfillment_run_buyers')->whereIn('run_id', $ids)->where('status', 'packed')
            ->select('run_id', 'packed_by', DB::raw('COUNT(*) as n'), DB::raw('COALESCE(SUM(order_count), 0) as orders'), DB::raw('COALESCE(SUM(item_count), 0) as items'))
            ->groupBy('run_id', 'packed_by')->get()->groupBy('run_id');
        $packages = DB::table('fulfillment_run_packages')->whereIn('run_id', $ids)->where('status', 'packed')
            ->select('run_id', 'packed_by', DB::raw('COUNT(*) as n'))
            ->groupBy('run_id', 'packed_by')->get()->groupBy('run_id');

        $finishers = $shared->isEmpty() ? collect() : FulfillmentEvent::query()->whereIn('run_id', $shared)->where('type', 'finished')
            ->orderBy('id')->get(['run_id', 'user_id'])->keyBy('run_id')->map(fn ($e) => (int) $e->user_id);
        $timeShares = $this->timeShares($runs->whereIn('id', $shared->all()), $me);

        return $runs->map(function (FulfillmentRun $run) use ($me, $buyers, $packages, $finishers, $timeShares) {
            $solo = $run->packers_count <= 1;
            // Rows I marked, plus the unmarked rest when the show is all mine or I finished it.
            $takesUnmarked = $solo || (int) ($finishers[$run->id] ?? 0) === $me;
            $mine = fn ($row) => $row->packed_by === null ? $takesUnmarked : ($solo || (int) $row->packed_by === $me);
            $b = collect($buyers->get($run->id, []))->filter($mine);
            $p = collect($packages->get($run->id, []))->filter($mine);

            return [
                'run' => $run,
                'seconds' => $solo ? $run->activeSeconds() : (int) ($timeShares[$run->id] ?? 0),
                // A run without package rows still records how many packages it finished with.
                'packages' => $solo && $p->isEmpty() ? (int) $run->completed_packages : (int) $p->sum('n'),
                'buyers' => (int) $b->sum('n'),
                'orders' => (int) $b->sum('orders'),
                'items' => (int) $b->sum('items'),
                'shared' => ! $solo,
            ];
        })->values();
    }

    /**
     * My part of each shared run's active time. Walks the run's own log (start,
     * pause, resume, return to the pool, finish) to see who held the show while
     * the clock ran, then scales that to the run's recorded active time so the
     * shares add up to it. With no usable log the time is split evenly.
     *
     * @param  Collection<int, FulfillmentRun>  $runs
     * @return array<int, int> run id => my seconds
     */
    private function timeShares(Collection $runs, int $me): array
    {
        if ($runs->isEmpty()) return [];
        $events = FulfillmentEvent::query()->whereIn('run_id', $runs->pluck('id'))
            ->whereIn('type', ['started', 'paused', 'resumed', 'returned_to_pool', 'finished'])
            ->orderBy('id')->get(['run_id', 'user_id', 'type', 'data', 'created_at'])->groupBy('run_id');

        $out = [];
        foreach ($runs as $run) {
            $held = [];
            $holders = [];
            $running = false;
            $last = null;
            foreach ($events->get($run->id, []) as $e) {
                $at = $e->created_at;
                if ($running && $holders && $last) {
                    $span = max(0, $last->diffInSeconds($at));
                    foreach ($holders as $id) $held[$id] = ($held[$id] ?? 0) + $span / count($holders);
                }
                $packers = array_values(array_filter(array_map('intval', (array) ($e->data['packers'] ?? []))));
                switch ($e->type) {
                    case 'started':
                        $holders = $packers ?: array_filter([(int) $e->user_id]);
                        $running = true;
                        break;
                    case 'resumed':
                        if ($packers) $holders = $packers;
                        $running = true;
                        break;
                    case 'returned_to_pool':
                        $holders = [];
                        $running = false;
                        break;
                    default: // paused, finished
                        $running = false;
                }
                $last = $at;
            }
            $total = array_sum($held);
            $active = $run->activeSeconds();
            $out[$run->id] = $total > 0
                ? (int) round($active * ($held[$me] ?? 0) / $total)
                : (int) round($active / max(1, (int) $run->packers_count));
        }

        return $out;
    }

    #[Computed]
    public function totals(): array
    {
        $me = $this->me();
        [$from, $until] = $this->range;
        $rows = $this->rows;
        $seconds = (int) $rows->sum('seconds');
        $packages = (int) $rows->sum('packages');

        return [
            'shows' => $rows->count(),
            'packages' => $packages,
            'buyers' => (int) $rows->sum('buyers'),
            'orders' => (int) $rows->sum('orders'),
            'items' => (int) $rows->sum('items'),
            'seconds' => $seconds,
            'avg_seconds' => $rows->count() ? (int) round($seconds / $rows->count()) : null,
            'per_hour' => $seconds > 0 ? round($packages / ($seconds / 3600), 1) : null,
            'awaiting' => $rows->filter(fn ($r) => $r['run']->status === FulfillmentRun::COMPLETED)->count(),
            'issues' => DB::table('fulfillment_flags')->where('reported_by', $me)
                ->whereBetween('created_at', [$from->utc(), $until->utc()])->count(),
            'in_progress' => FulfillmentRun::query()->whereIn('status', FulfillmentRun::ON_STATION)
                ->whereHas('show.fulfillmentUsers', fn ($q) => $q->where('users.id', $me))->count(),
        ];
    }

    /** My numbers per week (Monday to Sunday), newest first. */
    #[Computed]
    public function weeks(): Collection
    {
        $tz = BusinessTime::zone();

        return $this->rows
            ->groupBy(fn ($r) => $r['run']->finished_at->timezone($tz)->startOfWeek(\Carbon\CarbonInterface::MONDAY)->toDateString())
            ->map(fn (Collection $rows, string $week) => [
                'week' => CarbonImmutable::parse($week, $tz),
                'shows' => $rows->count(),
                'packages' => (int) $rows->sum('packages'),
                'buyers' => (int) $rows->sum('buyers'),
                'seconds' => (int) $rows->sum('seconds'),
            ])->sortByDesc(fn ($w) => $w['week']->timestamp)->values();
    }

    public function showSlice(): Collection
    {
        $pages = max(1, (int) ceil($this->rows->count() / self::SHOWS_PER_PAGE));
        $this->showPage = max(1, min($this->showPage, $pages));

        return $this->rows->forPage($this->showPage, self::SHOWS_PER_PAGE)->values();
    }

    public static function hours(int $seconds): string
    {
        $m = intdiv(max(0, $seconds), 60);

        return intdiv($m, 60) . 'h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT) . 'm';
    }
}
