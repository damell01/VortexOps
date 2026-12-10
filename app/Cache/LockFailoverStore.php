<?php

namespace App\Cache;

use Illuminate\Cache\FailoverStore;
use Illuminate\Support\Str;

/** Laravel's failover store, with locks that fail over too (see FailoverLock). */
class LockFailoverStore extends FailoverStore
{
    public function lock($name, $seconds = 0, $owner = null)
    {
        return new FailoverLock(
            array_map(fn (string $store) => fn (string $owner) => $this->store($store)->lock($name, $seconds, $owner), $this->stores),
            $name, $seconds, $owner ?? Str::random(),
        );
    }

    public function restoreLock($name, $owner)
    {
        return new FailoverLock(
            array_map(fn (string $store) => fn (string $owner) => $this->store($store)->restoreLock($name, $owner), $this->stores),
            $name, 0, $owner,
        );
    }
}
