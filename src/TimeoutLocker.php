<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace Hyperf\GrpcClient;

use Hyperf\Engine\Channel;

/**
 * A coroutine contention lock with a bounded wait (spec 20261207-e8e3
 * 实现决策 7), modeled on Hyperf\Coroutine\Locker's channel registry — the
 * one difference being the wait itself: Locker parks contenders in
 * pop(-1), so when a holder coroutine dies without unlocking (kill skips
 * finally) the channel never closes and every contender parks forever.
 * Here a wait that outlives the timeout presumes exactly that: the
 * orphaned entry is taken over — the registry slot is cleared and the dead
 * channel closed, waking any further contenders to race for a fresh lock —
 * and the timed-out caller receives false so it can fail with a clear
 * error and retry successfully.
 *
 * The presumption cuts both ways: a wait budget set below a legitimately
 * slow holder degrades mutual exclusion for the takeover window. The
 * budgets used by BaseClient are therefore generous by default
 * (lock_wait_timeout, 30s) and only triable by a holder that stopped
 * progressing.
 */
final class TimeoutLocker
{
    /**
     * @var array<string, null|Channel>
     */
    private static array $channels = [];

    /**
     * Attempts to acquire the named lock, waiting at most $timeout seconds
     * while a holder is present. Returns false once the wait expires (the
     * holder is presumed dead; the next attempt starts from a fresh lock).
     */
    public static function lock(string $key, float $timeout): bool
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $channel = static::$channels[$key] ?? null;
            if (! $channel instanceof Channel) {
                static::$channels[$key] = new Channel(1);
                return true;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                static::takeOver($key, $channel);
                return false;
            }
            $channel->pop($remaining);
            if ($channel->isTimeout()) {
                static::takeOver($key, $channel);
                return false;
            }
            // The holder unlocked (channel closed): race for the fresh lock
            // like any other contender — no error, this is the normal path.
        }
    }

    public static function unlock(string $key): void
    {
        if (isset(static::$channels[$key])) {
            $channel = static::$channels[$key];
            static::$channels[$key] = null;
            $channel->close();
        }
    }

    /**
     * Breaks an orphaned lock open: the registry slot is released first (a
     * contender waking from the close must not see a stale entry), then the
     * channel is closed to wake whoever is still parked on it.
     */
    private static function takeOver(string $key, Channel $channel): void
    {
        static::$channels[$key] = null;
        $channel->close();
    }
}
