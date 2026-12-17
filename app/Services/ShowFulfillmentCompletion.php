<?php

namespace App\Services;

use App\Models\Show;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\ChannelContext;
use App\Support\FulfillmentAccess;
use Illuminate\Support\Facades\DB;

final class ShowFulfillmentCompletion
{
    public function canComplete(Show $show, ?User $actor): bool
    {
        if (!$actor || !FulfillmentAccess::moduleEnabled() || !$show->is_operational
            || $show->status === 'cancelled' || !$show->show_date
            || $show->show_date->toDateString() > BusinessTime::local()->toDateString()
            // Only a known start time can say the show has not begun: a show dated today
            // with its time still TBD reads as "upcoming" all day, and would otherwise not
            // release until tomorrow, even after its report was filed.
            || ($show->start_time && $show->scheduleStateAt(BusinessTime::local()) === 'upcoming')
            || $show->show_date->toDateString() < FulfillmentQueue::earliestShowDate()) return false;
        if (ChannelContext::isScoped() && (int)$show->whatnot_channel_id !== (int)ChannelContext::currentId()) return false;
        return $actor->isOwner() || $actor->isShowSupervisor()
            || ($actor->isAdmin() && !$actor->isInactiveFulfillmentWorker())
            || ($actor->isStreamer() && $actor->streamer && $show->streamers()->whereKey($actor->streamer->id)->exists());
    }

    /**
     * The streamer's own shows that can be ended now (newest first): aired, not
     * yet released to fulfillment, inside the packing window.
     *
     * @return \Illuminate\Support\Collection<int, Show>
     */
    public function finishableFor(?User $actor): \Illuminate\Support\Collection
    {
        $streamer = $actor?->isStreamer() ? $actor->streamer : null;
        if (! $streamer || ! FulfillmentAccess::moduleEnabled()) return collect();

        return $streamer->shows()->inChannelContext()
            ->whereNull('fulfillment_ended_at')->where('is_operational', true)
            ->whereDate('show_date', '>=', FulfillmentQueue::earliestShowDate())
            ->whereDate('show_date', '<=', BusinessTime::local()->toDateString())
            ->orderByDesc('show_date')->orderByDesc('start_time')->limit(30)->get()
            ->filter(fn (Show $show) => $this->canComplete($show, $actor))->values();
    }

    public function complete(int $showId, User $actor, bool $fromReport = false): bool
    {
        return DB::transaction(function () use ($showId,$actor,$fromReport) {
            $show = Show::query()->lockForUpdate()->findOrFail($showId);
            if (!$this->canComplete($show,$actor)) {
                if ($fromReport) return false;
                abort(403);
            }
            if ($show->fulfillment_ended_at) return true;
            $show->forceFill(['fulfillment_ended_at'=>now(),'fulfillment_ended_by'=>$actor->id])->save();
            activity('fulfillment')->causedBy($actor)->performedOn($show)
                ->log($fromReport ? 'Show finished through report submission' : 'Show finished manually');
            $run = app(FulfillmentQueue::class)->ensureRun($show,$actor->id);
            DB::afterCommit(function () use ($run,$show) {
                try {
                    app(FulfillmentQueue::class)->announceReady($run,$show->fresh());
                } catch (\Throwable $e) {
                    report($e);
                }
            });
            return true;
        });
    }
}
