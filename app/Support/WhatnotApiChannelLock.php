<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

final class WhatnotApiChannelLock
{
    public static function forChannel(int $channelId): Lock
    {
        // A Redis lease and a database lease are independent. Choosing a store
        // anew per attempt can overlap work when Redis fails or recovers.
        return Cache::store('database')->lock('whatnot-api-sync:'.$channelId, 1800);
    }
}
