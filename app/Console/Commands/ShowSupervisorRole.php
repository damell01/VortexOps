<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the Streamer Supervisor role and, given an email, adds it to that
 * person on top of their streamer role. A supervisor can see, create and edit
 * every show and work the Shows menu, but sees no pay, pay rates, product
 * cost or business profit (see User::isShowSupervisor()).
 */
class ShowSupervisorRole extends Command
{
    protected $signature = 'roles:show-supervisor {email? : Give this person the role (they keep their streamer role)} {--remove : Take the role away from that person instead}';

    protected $description = 'Create the Streamer Supervisor role, and optionally add it to (or remove it from) a streamer';

    public function handle(): int
    {
        Role::findOrCreate(User::SHOW_SUPERVISOR_ROLE, 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->info('The "'.User::SHOW_SUPERVISOR_ROLE.'" role exists.');

        $email = $this->argument('email');
        if (! $email) {
            $this->line('Give it to someone with: php artisan roles:show-supervisor their@email.com');

            return self::SUCCESS;
        }

        $user = User::where('email', $email)->first();
        if (! $user) {
            $this->error("No user with the email {$email}.");

            return self::FAILURE;
        }

        if ($this->option('remove')) {
            $user->removeRole(User::SHOW_SUPERVISOR_ROLE);
            $this->info("{$user->name} is no longer a show supervisor. Their other roles are unchanged.");

            return self::SUCCESS;
        }

        if (! $user->hasRole('streamer')) {
            $this->error("{$user->name} is not a streamer. The supervisor role is added on top of the streamer role, so give them that first.");

            return self::FAILURE;
        }
        if ($user->isAdmin()) {
            $this->warn("{$user->name} is an admin, so they already see everything; the role changes nothing for them.");
        }

        $user->assignRole(User::SHOW_SUPERVISOR_ROLE);
        $this->info("{$user->name} is now a show supervisor (roles: ".$user->getRoleNames()->implode(', ').').');

        return self::SUCCESS;
    }
}
