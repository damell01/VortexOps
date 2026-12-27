<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Services\UserTeamProfileService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /** @var array<int,string> privileged roles the target held before this edit */
    private array $privilegedBefore = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['streamer_type'] = $this->record->streamer?->streamer_type ?? 'in_house';
        $data['streamer_aliases'] = $this->record->streamer?->aliases()->orderBy('alias')->pluck('alias')->all() ?? [];
        $locations = \App\Support\InventoryVisibility::overrideForStreamer($this->record->streamer?->id);
        $data['inventory_location_override_enabled'] = $locations !== null;
        $data['inventory_location_override_ids'] = $locations ?? [];
        return $data + \App\Support\UserPayFields::prefill($this->record->streamer);
    }

    protected function beforeSave(): void
    {
        abort_unless(UserResource::mayManageAccount(auth()->user(),$this->record),403);
        if (UserResource::fulfillmentOnlyManager(auth()->user())) {
            $allowed = \Spatie\Permission\Models\Role::where('name','fulfillment')->where('guard_name','web')->value('id');
            $roles = array_map('intval',(array)($this->data['roles'] ?? []));
            if (!$allowed || $roles !== [(int)$allowed]) {
                throw \Illuminate\Validation\ValidationException::withMessages(['data.roles'=>'Only the Fulfillment role may be assigned.']);
            }
            $ownerEmail = config('app.owner_email') ?: 'dbellcreations@gmail.com';
            abort_if(strcasecmp((string)($this->data['email'] ?? ''), $ownerEmail) === 0,403);
            abort_if(!empty($this->data['accountingBusinesses']) || !empty($this->data['assistedStreamers']),403);
        }
        $this->privilegedBefore = $this->record->getRoleNames()
            ->intersect(UserResource::PRIVILEGED_ROLES)
            ->values()
            ->all();
    }

    protected function afterSave(): void
    {
        // super_admin is frozen from this UI entirely — nobody, owner included,
        // may grant OR revoke it here. Granting is blocked outright; restoring
        // on removal matters because super_admin is filtered out of the select
        // options, so an unrelated edit to an existing super admin would
        // otherwise silently drop the role from the submitted state.
        foreach (auth()->user()?->isOwner() ? UserResource::UNGRANTABLE_ROLES : UserResource::PRIVILEGED_ROLES as $role) {
            $had = in_array($role, $this->privilegedBefore, true);
            $has = $this->record->hasRole($role);
            if ($has && ! $had) {
                $this->record->removeRole($role);
            } elseif ($had && ! $has) {
                $this->record->assignRole($role);
            }
        }

        // Admin and Fulfillment Admin are managed from this single Users flow.
        $profile = app(UserTeamProfileService::class)->sync(
            $this->record,
            $this->data['streamer_type'] ?? $this->record->streamer?->streamer_type ?? 'in_house',
            $this->data['streamer_aliases'] ?? null,
        );

        // The Pay section: blank boxes follow the team default.
        if ($profile && !UserResource::fulfillmentOnlyManager(auth()->user())) {
            \App\Support\UserPayFields::apply($profile, $this->data);
            if ($this->record->isStreamer()) {
                \App\Support\InventoryVisibility::saveOverride($profile->id, $this->data);
            }
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            UserResource::inviteAction(),
            DeleteAction::make()
                ->visible(fn () => UserResource::canDelete($this->record))
                ->before(function (DeleteAction $action) {
                    // Defense in depth: canDelete() already hides the button for
                    // these cases, but guard the actual delete call too in case
                    // it's ever reached via a crafted request.
                    if ($this->record->id === auth()->id()) {
                        \Filament\Notifications\Notification::make()
                            ->title('You cannot delete your own account.')
                            ->warning()
                            ->send();
                        $action->cancel();
                    } elseif ($busy = UserResource::workerStillBusy($this->record)) {
                        \Filament\Notifications\Notification::make()->title($busy)->danger()->send();
                        $action->cancel();
                    } elseif (! UserResource::canDelete($this->record)) {
                        \Filament\Notifications\Notification::make()
                            ->title('You do not have permission to delete this account.')
                            ->danger()
                            ->send();
                        $action->cancel();
                    }
                }),
        ];
    }
}
