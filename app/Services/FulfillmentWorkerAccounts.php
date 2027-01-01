<?php

namespace App\Services;

use App\Filament\Resources\UserResource;
use App\Models\FulfillmentEvent;
use App\Models\FulfillmentRun;
use App\Models\FulfillmentShift;
use App\Models\Show;
use App\Models\TimeEntry;
use App\Models\User;
use App\Support\FulfillmentAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FulfillmentWorkerAccounts
{
    /**
     * Use the fulfillment-only team scope, not the general Users directory.
     * Accounts with other roles or direct privileges must stay with the
     * administrators who can manage those privileges.
     */
    public function workers(User $actor): Builder
    {
        abort_unless(FulfillmentAccess::canViewWorkerAccounts($actor), 403);
        $owner = mb_strtolower((string) (config('app.owner_email') ?: 'dbellcreations@gmail.com'));

        return User::query()->with('streamer')
            ->where('users.id', '!=', $actor->id)
            ->whereRaw('LOWER(users.email) != ?', [$owner])
            ->whereHas('roles', fn ($roles) => $roles->where('name', 'fulfillment')->where('guard_name', 'web'))
            ->whereDoesntHave('roles', fn ($roles) => $roles->where(fn ($other) => $other->where('name', '!=', 'fulfillment')->orWhere('guard_name', '!=', 'web')))
            ->whereDoesntHave('permissions')
            ->whereHas('streamer', fn ($profile) => $profile->where('member_type', 'fulfillment'));
    }

    private function workerForUpdate(User $actor, int $workerId): User
    {
        abort_unless(FulfillmentAccess::canManageWorkerAccounts($actor), 403);

        return $this->workers($actor)->lockForUpdate()->findOrFail($workerId);
    }

    public function resetPassword(User $actor, int $workerId, array $data): void
    {
        DB::transaction(function () use ($actor, $workerId, $data) {
            $worker = $this->workerForUpdate($actor, $workerId);
            if (array_diff(array_keys($data), ['password', 'password_confirmation']) !== []) {
                throw ValidationException::withMessages(['password' => 'Only password fields may be supplied.']);
            }
            $validated = Validator::make($data, [
                'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
            ])->validate();
            $worker->forceFill([
                'password' => Hash::make($validated['password']),
                'remember_token' => Str::random(60),
                'must_change_password' => true,
            ])->save();

            // A reset invalidates older reset links, remember-me cookies and
            // existing database-backed sessions.
            DB::table('password_reset_tokens')->where('email', $worker->email)->delete();
            DB::table('sessions')->where('user_id', $worker->id)->delete();
            activity('fulfillment')->causedBy($actor)->performedOn($worker)->log('Fulfillment worker password reset');
        }, 3);
    }

    /** Keep the existing account and pay identity; forbid leaving open work behind. */
    public function setActive(User $actor, int $workerId, bool $active): void
    {
        DB::transaction(function () use ($actor, $workerId, $active) {
            $worker = $this->workerForUpdate($actor, $workerId);
            $profile = $worker->streamer()->lockForUpdate()->firstOrFail();
            $status = $active ? 'active' : 'inactive';
            if ($profile->status === $status) {
                return;
            }
            if (!$active) {
                if (FulfillmentRun::query()->whereIn('status', FulfillmentRun::OPEN)
                    ->whereHas('show.fulfillmentUsers', fn ($q) => $q->where('users.id', $worker->id))->exists()) {
                    throw ValidationException::withMessages(['worker' => 'Return unfinished shows to the pool before deactivating this worker.']);
                }
                if (Show::query()->where('is_operational', true)->where('status', '!=', 'cancelled')
                    ->whereDoesntHave('fulfillmentRuns')->whereHas('fulfillmentUsers', fn ($q) => $q->where('users.id', $worker->id))->exists()) {
                    throw ValidationException::withMessages(['worker' => 'Clear or reassign reserved shows before deactivation.']);
                }
                if (TimeEntry::query()->where('user_id', $worker->id)->whereNull('clocked_out_at')->exists()) {
                    throw ValidationException::withMessages(['worker' => 'Close the worker’s open time entry before deactivation.']);
                }
                $worker->setRememberToken(Str::random(60));
                $worker->save();
                DB::table('sessions')->where('user_id', $worker->id)->delete();
                DB::table('password_reset_tokens')->where('email', $worker->email)->delete();
            }
            $profile->forceFill(['status' => $status])->save();
            activity('fulfillment')->causedBy($actor)->performedOn($worker)->withProperties(['status' => $status])->log('Fulfillment worker access changed');
        }, 3);
    }

    /** Remove unused logins only; keep accounts that identify packing/payroll history. */
    public function deleteWorker(User $actor, int $workerId): void
    {
        try {
            DB::transaction(function () use ($actor, $workerId) {
                $worker = $this->workerForUpdate($actor, $workerId);
                if ($message = UserResource::workerStillBusy($worker)) {
                    throw ValidationException::withMessages(['worker' => $message]);
                }
                if (TimeEntry::query()->where('user_id', $worker->id)->exists()
                    || FulfillmentShift::query()->where('user_id', $worker->id)->exists()
                    || FulfillmentEvent::query()->where('user_id', $worker->id)->exists()
                    || DB::table('fulfillment_flags')->where('reported_by', $worker->id)->orWhere('resolved_by', $worker->id)->exists()
                    || DB::table('fulfillment_run_buyers')->where('packed_by', $worker->id)->exists()
                    || DB::table('fulfillment_run_packages')->where('packed_by', $worker->id)->exists()) {
                    throw ValidationException::withMessages(['worker' => 'This worker has history. Use Deactivate instead to keep their records.']);
                }

                activity('fulfillment')->causedBy($actor)->performedOn($worker)->log('Fulfillment worker account deleted');
                DB::table('sessions')->where('user_id', $worker->id)->delete();
                DB::table('password_reset_tokens')->where('email', $worker->email)->delete();
                // User's existing deleting observer preserves historical pay profiles.
                $worker->delete();
            }, 3);
        } catch (QueryException $e) {
            report($e);
            throw ValidationException::withMessages(['worker' => 'This account cannot be deleted safely. Use Deactivate to preserve linked records.']);
        }
    }

    /** Directory onboarding requires a temporary password and never sends an invite. */
    public function createFromDirectory(User $actor, array $data): User
    {
        abort_unless(FulfillmentAccess::canManageWorkerAccounts($actor), 403);
        if (array_diff(array_keys($data), ['name', 'email', 'password', 'password_confirmation']) !== []) {
            throw ValidationException::withMessages(['email' => 'Only fulfillment worker account details may be supplied.']);
        }

        $validated = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ])->validate();

        return $this->create($actor, $validated + ['send_invite' => false]);
    }

    /**
     * Create a narrowly scoped worker account. No callers may select roles,
     * payroll businesses, rates, show assignments or other account privileges.
     */
    public function create(User $actor, array $data): User
    {
        abort_unless(FulfillmentAccess::canCreateWorker($actor), 403);
        if (array_diff(array_keys($data), ['name', 'email', 'password', 'send_invite']) !== []) {
            throw ValidationException::withMessages(['email' => 'Only fulfillment worker account details may be supplied.']);
        }

        $data['email'] = mb_strtolower(trim((string)($data['email'] ?? '')));
        $data['name'] = trim((string)($data['name'] ?? ''));
        $validated = Validator::make($data, [
            'name' => ['required','string','max:255'],
            'email' => ['required','email','max:255','unique:users,email'],
            'password' => ['nullable','string','min:8','max:255'],
            'send_invite' => ['sometimes','boolean'],
        ])->validate();
        $ownerEmail = mb_strtolower((string)(config('app.owner_email') ?: 'dbellcreations@gmail.com'));
        if ($validated['email'] === $ownerEmail || User::whereRaw('LOWER(email) = ?', [$validated['email']])->exists()) {
            throw ValidationException::withMessages(['email' => 'This email is already in use or unavailable.']);
        }

        $role = \Spatie\Permission\Models\Role::where('name','fulfillment')->where('guard_name','web')->firstOrFail();
        $temporary = filled($validated['password'] ?? null);

        return DB::transaction(function () use ($validated, $role, $temporary, $actor) {
            $worker = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($temporary ? $validated['password'] : Str::password(40)),
            ]);
            // User::syncRoles also provisions the canonical operational team
            // profile. Worker access remains scoped by the existing show policy.
            $worker->syncRoles([$role]);
            $worker->forceFill(['must_change_password' => $temporary])->save();
            activity('fulfillment')->causedBy($actor)->performedOn($worker)
                ->log('Fulfillment worker account created');
            return $worker;
        }, 3);
    }
}
