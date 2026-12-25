<?php

namespace App\Support;

use App\Models\User;

/**
 * Who may download the whole-catalog inventory files: the CSV of every item
 * (export.inventory-items) and the inventory report PDF (export.inventory-pdf).
 * Both carry average costs and stock value, so they stay with admins.
 *
 * The controller refuses with this check and the pages hide their buttons
 * with it, so a button is never shown to someone the download would refuse.
 */
class InventoryExportAccess
{
    public static function canExport(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user instanceof User && $user->isAdmin();
    }
}
