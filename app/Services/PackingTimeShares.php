<?php

namespace App\Services;

use App\Models\FulfillmentEvent;
use App\Models\FulfillmentRun;
use Illuminate\Support\Collection;

final class PackingTimeShares
{
    /**
     * Allocate each shared run's active time. Walks the run's own log (start,
     * pause, resume, return to the pool, finish) to see who held the show while
     * the clock ran, then scales that to the run's recorded active time so the
     * shares add up to it. With no usable log the time is split evenly.
     *
     * @param  Collection<int, FulfillmentRun>  $runs
     * @return array<int, array<int, int>> seconds by run and packer
     */
    public static function forRuns(Collection $runs): array
    {
        if ($runs->isEmpty()) return [];
        $events = FulfillmentEvent::query()->whereIn('run_id', $runs->pluck('id'))
            ->whereIn('type', ['started', 'paused', 'resumed', 'returned_to_pool', 'finished'])
            ->orderBy('id')->get(['run_id', 'user_id', 'type', 'data', 'created_at'])->groupBy('run_id');

        $out = [];
        foreach ($runs as $run) {
            $held = [];
            $holders = [];
            $running = false;
            $last = null;
            foreach ($events->get($run->id, []) as $e) {
                $at = $e->created_at;
                if ($running && $holders && $last) {
                    $span = max(0, $last->diffInSeconds($at));
                    foreach ($holders as $id) $held[$id] = ($held[$id] ?? 0) + $span / count($holders);
                }
                $packers = array_values(array_filter(array_map('intval', (array) ($e->data['packers'] ?? []))));
                switch ($e->type) {
                    case 'started':
                        $holders = $packers ?: array_filter([(int) $e->user_id]);
                        $running = true;
                        break;
                    case 'resumed':
                        if ($packers) $holders = $packers;
                        $running = true;
                        break;
                    case 'returned_to_pool':
                        $holders = [];
                        $running = false;
                        break;
                    default: // paused, finished
                        $running = false;
                }
                $last = $at;
            }
            $ids = $run->packers->modelKeys();
            sort($ids);
            $held = array_intersect_key($held, array_flip($ids));
            if (!array_sum($held)) $held = array_fill_keys($ids, 1);
            $total = array_sum($held);
            $active = $run->activeSeconds();
            // Round cumulative boundaries so a split never creates extra seconds.
            $elapsed = $allocated = 0;
            foreach ($ids as $id) {
                $elapsed += $held[$id] ?? 0;
                $boundary = (int) round($active * $elapsed / $total);
                $out[$run->id][$id] = $boundary - $allocated;
                $allocated = $boundary;
            }
        }

        return $out;
    }
}
