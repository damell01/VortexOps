<?php

namespace App\Services;

use App\Models\User;
use App\Support\FulfillmentAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FulfillmentWorkerAccounts
{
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
