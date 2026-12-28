<?php

namespace App\Services;

use App\Filament\Resources\ShowResource;
use App\Models\Show;
use App\Models\ShowChangeLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Stage a manager-confirmed pending identity; never move or delete show records. */
final class ManualWhatnotShowLink
{
    public static function canStage(Show $show): bool
    {
        $user = auth()->user();
        return $user !== null && ($user->isOwner() || $user->hasAnyRole(['admin', 'super_admin']))
            && ShowResource::canEdit($show)
            && $show->import_source === 'manual' && blank($show->whatnot_show_id)
            && $show->whatnot_channel_id !== null && $show->status !== 'cancelled'
            && Show::query()->inChannelContext()->inBusinessContext()->whereKey($show->id)->exists();
    }

    /** Only a verified import for the assigned channel can resolve a staged identity. */
    public static function pendingMatch(int $channelId, string $id): ?Show
    {
        if (Show::query()->whereRaw('LOWER(whatnot_show_id) = ?', [strtolower($id)])->exists()) return null;
        $matches = Show::query()->where('whatnot_channel_id', $channelId)
            ->where('import_source', 'manual')->whereNull('whatnot_show_id')
            ->where('raw_import_payload->_manual_whatnot_link', strtolower($id))
            ->where('status', '!=', 'cancelled')->limit(2)->get();
        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function stage(Show $show, string $url, bool $confirmed): void
    {
        abort_unless(self::canStage($show), 403);
        if (! $confirmed) {
            throw ValidationException::withMessages(['confirmed' => 'Confirm that this is the same stream and channel.']);
        }
        $parts = parse_url(trim($url));
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || ! in_array(strtolower($parts['host'] ?? ''), ['whatnot.com', 'www.whatnot.com'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || ! preg_match('#^/(?:dashboard/)?live/([a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12})/?$#i', $parts['path'] ?? '', $m)) {
            throw ValidationException::withMessages(['whatnot_url' => 'Enter the full Whatnot show link, such as https://www.whatnot.com/live/<show ID>.']);
        }
        $id = strtolower($m[1]);


        DB::transaction(function () use ($show, $id) {
            $locked = Show::query()->whereKey($show->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::canStage($locked), 403);

            // The importer already resolves a UUID from detail_url, so do not
            // create an ambiguous match when another show owns that identity.
            $other = Show::query()->where('id', '!=', $locked->id)
                ->where(fn ($q) => $q->whereRaw('LOWER(whatnot_show_id) = ?', [$id])
                    ->orWhereRaw('LOWER(detail_url) LIKE ?', ['%'.$id.'%'])
                    ->orWhere('raw_import_payload->_manual_whatnot_link', $id))
                ->lockForUpdate()->first();
            if ($other) {
                $visibleMatch = (int) $other->whatnot_channel_id === (int) $locked->whatnot_channel_id
                    && Show::query()->inChannelContext()->inBusinessContext()->whereKey($other->id)->exists();
                $reference = $visibleMatch ? ' (show #'.$other->id.')' : '';
                throw ValidationException::withMessages(['whatnot_url' => 'This Whatnot identity is already recorded or pending'.$reference.'. Review the existing show and possible duplicate; no records were changed.']);
            }
            $raw = is_array($locked->raw_import_payload) ? $locked->raw_import_payload : [];
            $old = $raw['_manual_whatnot_link'] ?? null;
            if ($old === $id) return;
            if (filled($old) || (filled($locked->detail_url) && ! str_contains(strtolower($locked->detail_url), $id))) {
                throw ValidationException::withMessages(['whatnot_url' => 'This manual show already has a different link. Review it before trying again.']);
            }

            // Do not set detail_url or the actual UUID until an incoming
            // verified-channel import confirms the identity.
            $raw['_manual_whatnot_link'] = $id;
            $locked->forceFill(['raw_import_payload' => $raw])->saveQuietly();
            ShowChangeLog::create([
                'show_id' => $locked->id,
                'field_name' => 'manual_whatnot_link',
                'old_value' => null,
                'new_value' => $id,
                'changed_by' => auth()->user()->email,
                'source' => 'manual',
                'notes' => 'Manager confirmed the same Whatnot stream and channel; staged for the next import.',
            ]);
        }, 3);
    }
}
