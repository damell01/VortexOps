<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\InventoryItem;
use Illuminate\Auth\Access\HandlesAuthorization;

class InventoryItemPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        // Allow admins, owners, and streamers to view inventory items
        if ($authUser->isAdmin() || $authUser->isOwner()) {
            return $authUser->can('ViewAny:InventoryItem');
        }

        // Assistants look stock up for their streamers; they never edit it.
        if ($authUser->isStreamer() || $authUser->isStreamerAssistant()) {
            return true;
        }

        return false;
    }

    public function view(AuthUser $authUser, InventoryItem $inventoryItem): bool
    {
        // Allow admins, owners, and streamers to view inventory items
        if ($authUser->isAdmin() || $authUser->isOwner()) {
            return $authUser->can('View:InventoryItem');
        }

        if ($authUser->isStreamer() || $authUser->isStreamerAssistant()) {
            return true;
        }

        return false;
    }

    public function create(AuthUser $authUser): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        // Allow admins, owners, and streamers to create inventory items
        if ($authUser->isAdmin() || $authUser->isOwner()) {
            return $authUser->can('Create:InventoryItem');
        }

        if ($authUser->isStreamer()) {
            return true;
        }

        return false;
    }

    public function update(AuthUser $authUser, InventoryItem $inventoryItem): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        // Allow admins and owners
        if ($authUser->isAdmin() || $authUser->isOwner()) {
            return $authUser->can('Update:InventoryItem');
        }

        // Streamers can only edit items in their assigned inventory locations
        if ($authUser->isStreamer()) {
            $streamer = $authUser->streamer;
            if (!$streamer) {
                return false;
            }

            return $inventoryItem->stock()
                ->whereIn('inventory_location_id', $streamer->inventoryLocations()->pluck('id'))
                ->exists();
        }

        return false;
    }

    public function delete(AuthUser $authUser, InventoryItem $inventoryItem): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        return $authUser->isAdmin() || $authUser->isShowSupervisor() || $authUser->can('Delete:InventoryItem');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        return $authUser->isAdmin() || $authUser->isShowSupervisor() || $authUser->can('DeleteAny:InventoryItem');
    }

    public function restore(AuthUser $authUser, InventoryItem $inventoryItem): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        return $authUser->isAdmin() || $authUser->can('Restore:InventoryItem');
    }

    public function forceDelete(AuthUser $authUser, InventoryItem $inventoryItem): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        return $authUser->can('ForceDelete:InventoryItem');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        return $authUser->can('ForceDeleteAny:InventoryItem');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        return $authUser->isAdmin() || $authUser->can('RestoreAny:InventoryItem');
    }

    public function replicate(AuthUser $authUser, InventoryItem $inventoryItem): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        return $authUser->can('Replicate:InventoryItem');
    }

    public function reorder(AuthUser $authUser): bool
    {
        if (\App\Support\InventoryVisibility::isReadOnlyStreamer($authUser)) return false;
        return $authUser->can('Reorder:InventoryItem');
    }

}