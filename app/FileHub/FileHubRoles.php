<?php

namespace App\FileHub;

use App\Models\User;
use Spatie\Permission\Models\Role;

/** The roles a File Hub permission can name, with the labels people know them by. */
final class FileHubRoles
{
    /** Always full access, so never listed (and never lockable out). */
    public const ALWAYS_FULL = ['super_admin'];

    private const LABELS = [
        'admin' => 'Admin',
        User::ACCOUNTING_ROLE => 'Accounting',
        User::SHOW_SUPERVISOR_ROLE => 'Show Supervisor',
        'streamer' => 'Streamer',
        'streamer_assistant' => 'Streamer Assistant',
        'fulfillment_admin' => 'Fulfillment Admin',
        'fulfillment' => 'Fulfillment',
    ];

    private const ORDER = ['admin', User::ACCOUNTING_ROLE, User::SHOW_SUPERVISOR_ROLE, 'streamer', 'streamer_assistant', 'fulfillment_admin', 'fulfillment'];

    public static function label(string $name): string
    {
        return self::LABELS[$name] ?? str($name)->replace(['_', '-'], ' ')->title()->toString();
    }

    /** @return \Illuminate\Support\Collection<int, Role> */
    public static function assignable(): \Illuminate\Support\Collection
    {
        $order = array_flip(self::ORDER);

        return Role::query()
            ->where('guard_name', 'web')
            ->whereNotIn('name', self::ALWAYS_FULL)
            ->get()
            ->sortBy(fn (Role $r) => [$order[$r->name] ?? 99, $r->name])
            ->values();
    }
}
