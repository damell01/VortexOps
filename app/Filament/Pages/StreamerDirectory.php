<?php

namespace App\Filament\Pages;

use App\Models\Show;
use App\Models\Streamer;
use App\Support\AdminModules;
use App\Support\BusinessTime;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * The streamers, for whoever runs the shows: contact details, channel and
 * show activity. Deliberately no pay type, rates or earnings: this is the
 * show supervisor's view of the team (Streamers is the admin's).
 */
class StreamerDirectory extends Page
{
    protected static ?string $title = 'Streamer Directory';
    protected static ?string $slug = 'streamer-directory';

    #[Url(as: 'q')] public string $search = '';
    #[Url(as: 'status')] public string $status = 'active';
    /** The streamer whose profile is open (their schedule and show history). */
    #[Url(as: 'streamer')] public ?int $openStreamerId = null;
    /** Bumped on every open so the modal starts fresh even if a close never reached the server. */
    public int $profileOpenCount = 0;

    public static function shouldRegisterNavigation(): bool { return false; }
    public function getView(): string { return 'filament.pages.streamer-directory'; }
    public function getSubheading(): ?string { return 'Who is on the team, how to reach them, and when they last and next go live.'; }

    public static function canAccess(): bool
    {
        return AdminModules::isEnabled('streams')
            && (\App\Support\RoleAccess::grants(static::class) || (bool) auth()->user()?->canManageShows());
    }

    #[Computed]
    public function streamers(): Collection
    {
        $today = BusinessTime::local()->toDateString();
        $monthStart = BusinessTime::local()->startOfMonth()->toDateString();
        $term = trim($this->search);

        return Streamer::query()->streamers()
            ->with(['channel:id,name', 'business:id,name', 'aliases:id,streamer_id,alias'])
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$term.'%')->orWhere('email', 'like', '%'.$term.'%')
                ->orWhereHas('aliases', fn ($a) => $a->where('alias', 'like', '%'.$term.'%'))))
            ->withMax(['shows as last_show_date' => fn ($q) => $q->where('status', '!=', 'cancelled')->whereDate('show_date', '<=', $today)], 'show_date')
            ->withMin(['shows as next_show_date' => fn ($q) => $q->where('status', '!=', 'cancelled')->whereDate('show_date', '>', $today)], 'show_date')
            ->withCount(['shows as shows_this_month' => fn ($q) => $q->where('status', '!=', 'cancelled')->whereDate('show_date', '>=', $monthStart)->whereDate('show_date', '<=', $today)])
            ->orderBy('name')
            ->limit(300)
            ->get(['id', 'name', 'email', 'phone', 'status', 'whatnot_channel_id', 'business_id']);
    }

    public function setStatus(string $status): void
    {
        $this->status = in_array($status, ['active', 'on_leave', 'inactive', 'all'], true) ? $status : 'active';
        unset($this->streamers);
    }

    public function updatedSearch(): void
    {
        unset($this->streamers);
    }

    public function openStreamer(int $id): void
    {
        $this->openStreamerId = $id;
        $this->profileOpenCount++;
        unset($this->profile);
    }

    public function closeStreamer(): void
    {
        $this->openStreamerId = null;
        unset($this->profile);
    }

    /**
     * One streamer's schedule and history: upcoming shows, recent shows with
     * their gross, net and product cost, and when they usually go live.
     * Never pay or profit — the supervisor doesn't see those.
     */
    #[Computed]
    public function profile(): ?array
    {
        if (! $this->openStreamerId) return null;

        $streamer = Streamer::query()->streamers()
            ->with(['channel:id,name', 'business:id,name', 'aliases:id,streamer_id,alias'])
            ->find($this->openStreamerId);
        if (! $streamer) return null;

        $today = BusinessTime::local()->toDateString();
        $base = fn () => Show::query()
            ->whereHas('streamers', fn ($q) => $q->where('streamers.id', $streamer->id))
            ->with(['channel:id,name', 'streamerLogEntry:id,show_id,product_cost'])
            ->select(['id', 'title', 'show_date', 'start_time', 'end_time', 'status', 'whatnot_channel_id', 'gross_revenue', 'whatnot_net']);
        $live = fn ($q) => $q->where(fn ($w) => $w->whereNull('status')->orWhere('status', '!=', 'cancelled'));

        $upcoming = $base()->whereDate('show_date', '>=', $today)->tap($live)
            ->orderBy('show_date')->orderBy('start_time')->limit(30)->get();
        $recent = $base()->whereDate('show_date', '<', $today)
            ->orderByDesc('show_date')->orderByDesc('start_time')->limit(60)->get();

        $since = BusinessTime::local()->subDays(90)->toDateString();
        $pattern = $base()->whereDate('show_date', '>=', $since)->whereDate('show_date', '<', $today)->tap($live)->get();
        $days = $pattern->groupBy(fn ($s) => $s->show_date?->format('D'))->map->count()->sortDesc()->take(3);
        $hours = $pattern->filter(fn ($s) => $s->start_time)->groupBy(fn ($s) => $s->start_time->format('g A'))->map->count()->sortDesc()->take(1);

        $money = fn ($shows) => [
            'gross' => (float) $shows->sum(fn ($s) => (float) $s->gross_revenue),
            'net' => (float) $shows->sum(fn ($s) => (float) $s->whatnot_net),
            'cost' => (float) $shows->sum(fn ($s) => (float) $s->streamerLogEntry?->product_cost),
        ];
        $monthStartDate = BusinessTime::local()->startOfMonth()->toDateString();

        $counts = Show::query()->whereHas('streamers', fn ($q) => $q->where('streamers.id', $streamer->id))->tap($live);
        $monthStart = BusinessTime::local()->startOfMonth()->toDateString();

        return [
            'streamer' => $streamer,
            'upcoming' => $upcoming,
            'recent' => $recent,
            'usualDays' => $days->keys()->filter()->values()->all(),
            'usualTime' => $hours->keys()->first(),
            'total' => (clone $counts)->whereDate('show_date', '<', $today)->count(),
            'thisMonth' => (clone $counts)->whereDate('show_date', '>=', $monthStart)->whereDate('show_date', '<', $today)->count(),
            'last90' => $pattern->count(),
            'money90' => $money($pattern),
            'moneyMonth' => $money($pattern->filter(fn ($s) => $s->show_date?->toDateString() >= $monthStartDate)),
        ];
    }

    /** Where a show opens for this person, or null when they may not open it. */
    public function showUrl(Show $show): ?string
    {
        try {
            return \App\Filament\Resources\ShowResource::canView($show)
                ? \App\Filament\Resources\ShowResource::getUrl('view', ['record' => $show])
                : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
