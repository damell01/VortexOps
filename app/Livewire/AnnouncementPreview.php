<?php

namespace App\Livewire;

use App\Services\TeamCommunications;
use Livewire\Attributes\On;
use Livewire\Component;

class AnnouncementPreview extends Component
{
    public function mount(): void { abort_unless(app(TeamCommunications::class)->canViewBanners(auth()->user()), 403); }
    #[On('announcement-preview-changed')]
    public function refreshPreview(): void { abort_unless(auth()->check() && config('chatify-preview.available', false), 403); }
    public function acknowledge(int $id, string $version): void
    {
        abort_unless(auth()->check() && config('chatify-preview.available', false), 403);
        $banner = app(TeamCommunications::class)->banners(auth()->user())->firstWhere('id', $id);
        abort_unless($banner, 403);
        if (! hash_equals($banner->acknowledgmentToken(), $version)) return;
        $request = request();
        $request->merge(['version' => $version]);
        app(\App\Http\Controllers\TeamAnnouncementAcknowledgmentController::class)($request, $banner);
    }

    public function dismiss(int $id): void
    {
        abort_unless(auth()->check() && config('chatify-preview.available', false), 403);
        $banner = app(TeamCommunications::class)->banners(auth()->user())->firstWhere('id', $id);
        abort_unless($banner && $banner->dismissible, 403);
        abort_if(! $banner->acknowledgments()->where('user_id', auth()->id())->exists(), 403, 'Acknowledge this announcement before dismissing it.');
        session()->put('communications.dismissed.'.$id, $banner->acknowledgmentToken());
    }
    public function render()
    {
        abort_unless(auth()->check() && config('chatify-preview.available', false), 403);
        return view('livewire.announcement-preview', ['banners' => app(TeamCommunications::class)->banners(auth()->user())->reject(fn ($b) => $b->dismissible && session('communications.dismissed.'.$b->id) === $b->acknowledgmentToken() && $b->acknowledgments()->where('user_id', auth()->id())->exists())->loadCount('acknowledgments')->load(['acknowledgments' => fn ($q) => $q->where('user_id', auth()->id())])]);
    }
}
