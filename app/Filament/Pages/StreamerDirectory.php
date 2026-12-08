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
}
