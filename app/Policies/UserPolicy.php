<?php

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Auth\Access\HandlesAuthorization;

class UserPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:User');
    }

    public function view(AuthUser $authUser, \App\Models\User $target): bool
    {
        return $authUser->can('View:User') && (!\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) || \App\Filament\Resources\UserResource::mayManageAccount($authUser,$target));
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:User');
    }

    public function update(AuthUser $authUser, \App\Models\User $target): bool
    {
        return $authUser instanceof \App\Models\User
            && \App\Filament\Resources\UserResource::mayManageAccount($authUser, $target)
            && $authUser->can('Update:User');
    }

    public function delete(AuthUser $authUser): bool
    {
        return !\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) && $authUser->can('Delete:User');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return !\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) && $authUser->can('DeleteAny:User');
    }

    public function restore(AuthUser $authUser): bool
    {
        return !\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) && $authUser->can('Restore:User');
    }

    public function forceDelete(AuthUser $authUser): bool
    {
        return !\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) && $authUser->can('ForceDelete:User');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return !\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) && $authUser->can('ForceDeleteAny:User');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return !\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) && $authUser->can('RestoreAny:User');
    }

    public function replicate(AuthUser $authUser): bool
    {
        return !\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) && $authUser->can('Replicate:User');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return !\App\Filament\Resources\UserResource::fulfillmentOnlyManager($authUser) && $authUser->can('Reorder:User');
    }

}