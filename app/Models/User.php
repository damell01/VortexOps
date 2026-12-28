<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'timezone', 'buddy', 'notifications_enabled', 'notification_in_app_enabled', 'notification_email_enabled', 'notification_preferences', 'celebrations', 'birthday'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, LogsActivity, TwoFactorAuthenticatable;
    use HasRoles {
        hasPermissionTo as private spatieHasPermissionTo;
        assignRole as private spatieAssignRole;
        syncRoles as private spatieSyncRoles;
        removeRole as private spatieRemoveRole;
    }

    /**
     * Keep the existing payroll identity aligned even when roles are changed
     * outside the Filament Users create/edit pages.
     */
    public function assignRole(...$roles)
    {
        $result = $this->spatieAssignRole(...$roles);
        $this->syncPayrollIdentityAfterRoleChange();
        return $result;
    }

    public function syncRoles(...$roles)
    {
        $result = $this->spatieSyncRoles(...$roles);
        $this->syncPayrollIdentityAfterRoleChange();
        return $result;
    }

    public function removeRole($role)
    {
        $result = $this->spatieRemoveRole($role);
        $this->syncPayrollIdentityAfterRoleChange();
        return $result;
    }

    private function syncPayrollIdentityAfterRoleChange(): void
    {
        if (! $this->exists) {
            return;
        }

        $this->unsetRelation('roles');
        $this->unsetRelation('streamer');
        app(\App\Services\UserTeamProfileService::class)->sync($this);
    }

    /** @var array<string, bool> permission answers already worked out this request */
    private array $permissionAnswers = [];

    /**
     * Spatie's check, remembered for the rest of a web request.
     *
     * Every lookup by name scans the whole permission list again, and the menu,
     * quick-create and each resource's canAccess() ask the same few questions
     * many times per page — about a quarter of a page's server time. Roles don't
     * change mid-request; commands, workers and tests always check afresh.
     */
    public function hasPermissionTo($permission, ?string $guardName = null): bool
    {
        if (! is_string($permission) || app()->runningInConsole()) {
            return $this->spatieHasPermissionTo($permission, $guardName);
        }

        $key = $permission . '|' . $guardName;
        if (array_key_exists($key, $this->permissionAnswers)) {
            $answer = $this->permissionAnswers[$key];
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return $answer;
        }

        try {
            return $this->permissionAnswers[$key] = $this->spatieHasPermissionTo($permission, $guardName);
        } catch (\Spatie\Permission\Exceptions\PermissionDoesNotExist $e) {
            // Policy abilities ("viewAny"…) reach here through the gate and are
            // not permissions at all; finding that out scans the whole list, so
            // it is worth remembering too.
            $this->permissionAnswers[$key] = $e;

            throw $e;
        }
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('user');
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'must_change_password' => 'boolean',
            'password' => 'hashed',
            'notifications_enabled' => 'boolean',
            'notification_in_app_enabled' => 'boolean',
            'notification_email_enabled' => 'boolean',
            'notification_preferences' => 'array',
            'birthday' => 'date',
        ];
    }

    public function wantsNotificationChannel(string $channel): bool
    {
        // A column that has not been read back yet is null; the database default is on.
        if ($this->notifications_enabled === false) {
            return false;
        }

        return match ($channel) {
            'database' => $this->notification_in_app_enabled !== false,
            'mail' => $this->notification_email_enabled !== false,
            default => true,
        };
    }

    /** This person's choice for one event; anything not chosen yet is on. */
    public function notificationPreference(string $event): array
    {
        $saved = ($this->notification_preferences ?? [])[$event] ?? [];

        return [
            'in_app' => (bool) ($saved['in_app'] ?? true),
            'email' => (bool) ($saved['email'] ?? true),
        ];
    }

    public const ACCOUNTING_ROLE = 'accounting';

    public function isAccounting(): bool
    {
        return $this->hasRole(self::ACCOUNTING_ROLE) && ! $this->isOwner();
    }

    public function accountingBusinesses(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Business::class, 'accounting_business_user');
    }

    public function isInactiveFulfillmentWorker(): bool
    {
        return !$this->isOwner()
            && $this->getRoleNames()->sort()->values()->all() === ['fulfillment']
            && $this->streamer()->where('status', 'inactive')->exists();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return !$this->isInactiveFulfillmentWorker();
    }

    protected static function booted(): void
    {
        // A deleted login takes its pay profile off payroll with it, so the
        // person stops showing on Rates & Adjustments and in new Pay Runs.
        // Profiles with past shows or pay are archived, not deleted.
        static::deleting(function (self $user): void {
            if ($profile = $user->streamer()->first()) {
                app(\App\Services\TeamProfileRemoval::class)->remove($profile);
            }
        });
    }

    public function streamer(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Streamer::class);
    }

    /** Streamers this assistant supports; assignments never transfer payroll ownership. */
    public function assistedStreamers(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(\App\Models\Streamer::class, 'streamer_assistant_assignments')->withTimestamps();
    }

    /** Shows this user is assigned to work in the Fulfillment Center. */
    public function assignedFulfillmentShows(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Show::class, 'show_fulfillment_user')->withTimestamps();
    }

    public function isSuperAdmin(): bool
    {
        return $this->isOwner() || (! $this->isStreamerAssistant() && $this->hasRole('super_admin'));
    }

    public function isAdmin(): bool
    {
        // Show supervisors run the floor like an admin (shows, inventory, ops).
        // Money summaries stay off via canSeeShowMoney / canSeeBusinessFinancials.
        return $this->isOwner() || (! $this->hasRole(\App\Support\AssistantPayrollRole::NAME) && $this->hasAnyRole(['admin', 'super_admin', 'fulfillment_admin', self::SHOW_SUPERVISOR_ROLE]));
    }

    /**
     * Summaries of how profitable the businesses are (P&L, business profit,
     * the business account transfer). Whoever can open those pages sees
     * them, except a fulfillment admin who is not also an admin.
     */
    public function canSeeBusinessFinancials(): bool
    {
        // Owner and real admins. Fulfillment admins and show supervisors
        // (streamer admin) do not see business-wide P&L / profit summaries.
        if ($this->isOwner() || $this->hasAnyRole(['admin', 'super_admin'])) {
            return true;
        }

        return ! $this->hasRole('fulfillment_admin') && ! $this->hasRole(self::SHOW_SUPERVISOR_ROLE);
    }

    /** Dashboard preference is independent of operational permissions. */
    public function usesStreamerDashboard(): bool
    {
        return $this->isStreamer() || ($this->isShowSupervisor()
            && ! $this->isOwner() && ! $this->hasAnyRole(['admin', 'super_admin']));
    }

    public function isStreamer(): bool
    {
        return $this->hasRole('streamer') && ! $this->isAdmin() && ! $this->isStreamerAssistant();
    }

    /** Spatie role added on top of `streamer` for a show supervisor. */
    public const SHOW_SUPERVISOR_ROLE = 'streamer_supervisor';

    /**
     * Streamer admin / show supervisor: full operational admin access (shows,
     * inventory, warehouse, reports) except business-wide financials. Pay,
     * rates and business profit stay hidden (canSeeShowMoney / canSeeBusinessFinancials).
     */
    public function isShowSupervisor(): bool
    {
        return $this->hasRole(self::SHOW_SUPERVISOR_ROLE) && ! $this->isStreamerAssistant();
    }

    /** Create, edit and see every show (admins, and show supervisors). */
    public function canManageShows(): bool
    {
        return $this->isAdmin() || $this->isShowSupervisor();
    }

    /** Pay, pay rates and business profit on show screens: admins and the owner only. */
    public function canSeeShowMoney(): bool
    {
        // Supervisors manage shows but do not see pay, rates, or business profit.
        return $this->isOwner() || (! $this->isStreamerAssistant() && $this->hasAnyRole(['admin', 'super_admin', 'fulfillment_admin']));
    }

    public function isStreamerAssistant(): bool
    {
        return $this->hasRole(\App\Support\AssistantPayrollRole::NAME) && ! $this->isOwner();
    }

    public function isFulfillment(): bool
    {
        return $this->hasRole('fulfillment') && ! $this->isAdmin();
    }

    /** Elevated fulfillment role: sees every channel's fulfillment work, not just their own assigned shows. */
    public function isFulfillmentAdmin(): bool
    {
        return $this->hasRole('fulfillment_admin') && ! $this->isStreamerAssistant();
    }

    /** Roles allowed to pick a specific channel (or "All Channels") via the topbar switcher. */
    public function canSwitchChannels(): bool
    {
        return ! $this->isStreamerAssistant() && ($this->isAdmin() || $this->isFulfillmentAdmin());
    }

    /**
     * The feedback "receiver": triages tickets (status, priority, assignment,
     * deletion). Deliberately narrower than isAdmin() — a plain 'admin' role
     * holder is just another submitter/commenter here, same as any other role.
     */
    public function canManageFeedback(): bool
    {
        return $this->isOwner() || (! $this->isStreamerAssistant() && $this->hasRole('super_admin'));
    }

    public function isOwner(): bool
    {
        // `?:` not `??`, and not config()'s default argument: APP_OWNER_EMAIL
        // ships blank, so the key exists holding '' and only a falsy check
        // reaches the fallback. With `??` every email was compared against ''
        // and isOwner() returned false for everyone — which silently hid the
        // module toggles, the balances widget, and every owner-only page.
        $ownerEmail = config('app.owner_email') ?: 'dbellcreations@gmail.com';

        return $this->email === $ownerEmail;
    }

    public function managedStreamers(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(
            Streamer::class,
            'user_streamer_managers',
            'manager_id',
            'streamer_id'
        );
    }

    public function profitSharePacketsToReview(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProfitSharePacket::class, 'manager_id')
            ->where('status', 'submitted')
            ->orderBy('created_at', 'desc');
    }

    public function isManagerFor(Streamer $streamer): bool
    {
        return $this->managedStreamers()->where('streamer_id', $streamer->id)->exists();
    }
}
