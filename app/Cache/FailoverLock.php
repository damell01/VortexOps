<?php

namespace App\Cache;

use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\Lock as LockContract;
use Throwable;

/**
 * A lock that tries each store in order and moves to the next only when a
 * store cannot be reached — not when the lock is simply held. Laravel's own
 * failover store hands back the first store's lock object, and a Redis lock
 * connects only when it is acquired, so a Redis outage escaped the failover
 * exactly where the Whatnot sync takes its lock.
 */
class FailoverLock extends Lock
{
    private ?LockContract $held = null;

    /** @param  list<callable(string): LockContract>  $locks  one per store, given the shared owner */
    public function __construct(private array $locks, $name, $seconds, $owner = null)
    {
        parent::__construct($name, $seconds, $owner);
    }

    public function acquire()
    {
        return $this->firstReachable(function (LockContract $lock) {
            if (! $lock->get()) {
                return false;
            }
            $this->held = $lock;

            return true;
        });
    }

    public function release()
    {
        if ($this->held !== null) {
            return (bool) $this->held->release();
        }

        // Restored by owner in another process: release wherever it lives.
        foreach ($this->locks as $make) {
            try {
                if ($make($this->owner)->release()) {
                    return true;
                }
            } catch (Throwable) {
                // That store is down; the lock cannot be there.
            }
        }

        return false;
    }

    public function forceRelease()
    {
        foreach ($this->locks as $make) {
            try {
                $make($this->owner)->forceRelease();
            } catch (Throwable) {
            }
        }
    }

    protected function getCurrentOwner()
    {
        return $this->firstReachable(function (LockContract $lock) {
            if (! $lock->isLocked()) {
                return null;
            }

            return $lock->isOwnedBy($this->owner) ? $this->owner : "\0another-owner";
        });
    }

    private function firstReachable(callable $use): mixed
    {
        $last = null;
        foreach ($this->locks as $make) {
            try {
                return $use($make($this->owner));
            } catch (Throwable $e) {
                $last = $e;
            }
        }

        throw $last ?? new \RuntimeException('No cache store could take the lock.');
    }
}
