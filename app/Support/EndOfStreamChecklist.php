<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

/** Required attestation for a streamer's own report submission; draft saves are unaffected. */
final class EndOfStreamChecklist
{
    public const ITEMS = [
        'restock' => 'Restock Top Loaders, Sleeves, & Product for the Next Streamer to use.',
        'clean_desk' => 'Clean Streaming Desk - Team Bags, Sharpies, Pens, Trash, & Reset for Next Person',
        'organize_inventory' => 'Organize your personal streamer Inventory Shelving',
        'cancellations' => 'Check for Cancellation Requests',
        'labels' => 'Generate Labels',
        'scan_sheet' => 'Generate USPS Scan Sheet',
        'sanitize' => 'Sanitize your Desk, Keyboard, Streaming Device, & Mouse.',
    ];

    public static function requiredFor(?User $user): bool
    {
        return (bool) ($user && ! $user->isOwner() && ! $user->canSeeShowMoney()
            && ! $user->isStreamerAssistant() && ($user->isStreamer() || $user->isShowSupervisor()));
    }

    /** Translate a checkbox-list selection into the same required attestations. */
    public static function assertSelectedKeysComplete(array $selected): void
    {
        $validKeys = array_intersect(array_keys(self::ITEMS), array_filter($selected, 'is_string'));
        self::assertComplete(array_fill_keys($validKeys, true));
    }

    public static function assertComplete(array $checklist): void
    {
        $rules = $attributes = [];
        foreach (self::ITEMS as $key => $label) {
            $rules["submissionChecklist.{$key}"] = ['required', 'accepted'];
            $attributes["submissionChecklist.{$key}"] = $label;
        }
        Validator::make(['submissionChecklist' => $checklist], $rules, [], $attributes)->validate();
    }
}
