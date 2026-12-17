<?php

namespace App\Filament\Pages;

use App\Services\TeamCommunications;
use Filament\Pages\Page;

class Messages extends Page
{
    protected static ?string $slug = 'messages';
    protected static ?string $title = 'Messages';
    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        return (bool) ($user && !$user->isAccounting() && !$user->isInactiveFulfillmentWorker()
            && config('chatify-preview.available', false)
            && ((config('chatify-preview.enabled', false) && TeamCommunications::canAccess($user))
                || config('chatify-preview.team_enabled', false)));
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getView(): string
    {
        return 'filament.pages.messages';
    }
}
