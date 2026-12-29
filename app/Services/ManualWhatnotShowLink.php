<?php

namespace App\Services;

use App\Filament\Resources\ShowResource;
use App\Models\Show;
use App\Models\ShowChangeLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Record a manager's proposed match without collapsing two show records. */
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

    private static function candidates(Show $show): Builder
    {
        return Show::query()->inChannelContext()->inBusinessContext()
            ->where('whatnot_channel_id', $show->whatnot_channel_id)
            ->where('id', '!=', $show->id)
            ->where('import_source', 'auto_whatnot')
            ->whereNotNull('whatnot_show_id')->where('whatnot_show_id', '!=', '')
            ->where('status', '!=', 'cancelled');
    }

    public static function options(Show $show, string $search = ''): array
    {
        abort_unless(self::canStage($show), 403);
        return self::candidates($show)->when(trim($search) !== '', fn ($q) =>
            $q->where(fn ($query) => $query->where('title', 'like', '%'.trim($search).'%')
                ->orWhere('show_date', 'like', '%'.trim($search).'%')))
            ->orderByDesc('show_date')->orderByDesc('id')->limit(50)->get()
            ->filter(fn ($candidate) => self::validUuid($candidate->whatnot_show_id))
            ->mapWithKeys(fn ($candidate) => [$candidate->id => self::label($candidate)])->all();
    }

    public static function optionLabel(Show $show, int $id): ?string
    {
        abort_unless(self::canStage($show), 403);
        $candidate = self::candidates($show)->whereKey($id)->first();
        return $candidate && self::validUuid($candidate->whatnot_show_id) ? self::label($candidate) : null;
    }

    private static function label(Show $show): string
    {
        return $show->show_date?->format('M j, Y').' — '.$show->title.' — Show #'.$show->id;
    }

    private static function validUuid(?string $id): bool
    {
        return (bool) preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i', (string) $id);
    }

    /** The candidate lock serializes proposals even across separate business views. */
    public static function hasCompetingProposal(Show $manual, Show $candidate, bool $lock = false): bool
    {
        // Do not apply business context here: a candidate must never be
        // reserved twice, including when managers switch business views.
        $query = Show::query()->where('whatnot_channel_id', $candidate->whatnot_channel_id)
            ->where('id', '!=', $manual->id)
            ->where('raw_import_payload->_manual_whatnot_review->show_id', $candidate->id);
        return ($lock ? $query->lockForUpdate() : $query)->first(['id']) !== null;
    }

    /** Cleanup must retain either side of a manager's unresolved proposal.
     * With a deletion transaction holding the show row lock, a locking read
     * also sees requests committed since the cleanup page or scan was loaded.
     */
    public static function hasOutstandingProposal(Show $show, bool $lock = false): bool
    {
        if (data_get($show->raw_import_payload, '_manual_whatnot_review') !== null) {
            return true;
        }

        // IDs are globally unique. Do not hide proposals based on the current
        // channel/business scope, or on a stale/cancelled source status.
        $query = Show::query()->where('id', '!=', $show->id)
            ->where('raw_import_payload->_manual_whatnot_review->show_id', $show->id);
        return ($lock ? $query->lockForUpdate() : $query)->first(['id']) !== null;
    }

    public function clear(Show $show): void
    {
        abort_unless(self::canStage($show), 403);
        DB::transaction(function () use ($show) {
            $locked = Show::query()->whereKey($show->id)->lockForUpdate()->first();
            abort_unless($locked && self::canStage($locked), 403);
            $raw = is_array($locked->raw_import_payload) ? $locked->raw_import_payload : [];
            $old = $raw['_manual_whatnot_review'] ?? null;
            if (! is_array($old)) return;
            unset($raw['_manual_whatnot_review']);
            $locked->forceFill(['raw_import_payload' => $raw])->saveQuietly();
            ShowChangeLog::create([
                'show_id' => $locked->id, 'field_name' => 'manual_whatnot_review',
                'old_value' => json_encode($old), 'new_value' => null,
                'changed_by' => auth()->user()->email, 'source' => 'manual',
                'notes' => 'Manager cleared a proposed Whatnot match. Both show records retained.',
            ]);
        }, 3);
    }

    public function stage(Show $show, int $candidateId, bool $confirmed): void
    {
        abort_unless(self::canStage($show), 403);
        if (! $confirmed) throw ValidationException::withMessages(['confirmed' => 'Confirm that this is the same stream and channel.']);

        DB::transaction(function () use ($show, $candidateId) {
            // Acquire both row locks in deterministic order.
            $rows = Show::query()->whereKey([$show->id, $candidateId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $locked = $rows->get($show->id);
            abort_unless($locked && self::canStage($locked), 403);
            $candidate = $rows->get($candidateId);
            if (! $candidate || ! self::candidates($locked)->whereKey($candidateId)->exists()
                || ! self::validUuid($candidate->whatnot_show_id)) {
                throw ValidationException::withMessages(['candidate_id' => 'Select an imported Whatnot show from this show’s channel.']);
            }
            if (self::hasCompetingProposal($locked, $candidate, true)) {
                throw ValidationException::withMessages(['candidate_id' => 'This imported show already has another proposed match. Review or clear the existing proposal before selecting it.']);
            }
            $raw = is_array($locked->raw_import_payload) ? $locked->raw_import_payload : [];
            $old = $raw['_manual_whatnot_review'] ?? null;
            $uuid = strtolower($candidate->whatnot_show_id);
            if (is_array($old) && (int) ($old['show_id'] ?? 0) === $candidate->id && ($old['uuid'] ?? null) === $uuid) return;

            // A proposed match is not a canonical linkage. Both rows remain
            // fully intact because the existing merger can discard conflicts.
            $raw['_manual_whatnot_review'] = [
                'show_id' => $candidate->id, 'uuid' => $uuid,
                'requested_by' => auth()->id(), 'requested_at' => now()->toIso8601String(),
            ];
            $locked->forceFill(['raw_import_payload' => $raw])->saveQuietly();
            ShowChangeLog::create([
                'show_id' => $locked->id, 'field_name' => 'manual_whatnot_review',
                'old_value' => is_array($old) ? json_encode($old) : null,
                'new_value' => json_encode($raw['_manual_whatnot_review']),
                'changed_by' => auth()->user()->email, 'source' => 'manual',
                'notes' => 'Manager confirmed a proposed Whatnot match. Both records retained for merge review.',
            ]);
        }, 3);
    }
}
