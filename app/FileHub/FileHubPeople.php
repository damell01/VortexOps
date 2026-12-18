<?php

namespace App\FileHub;

use App\Models\User;
use Illuminate\Support\Collection;

/** The people an access picker can name: everyone with a login who has at least one role. */
final class FileHubPeople
{
    /** @return Collection<int, User> sorted by name */
    public static function pickable(): Collection
    {
        return User::query()->with('roles:id,name')->orderBy('name')->select(['id', 'name', 'email'])
            ->withExists(['streamer as has_inactive_streamer' => fn ($query) => $query->where('status', 'inactive')])->get()
            ->filter(fn (User $u) => $u->roles->isNotEmpty() && ! (! $u->isOwner() && $u->getRoleNames()->sort()->values()->all() === ['fulfillment'] && $u->has_inactive_streamer))
            ->values();
    }
}
