<?php

declare(strict_types=1);

namespace Eznix86\Computer\Support;

use Eznix86\Computer\Jobs\StopIdleComputer;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

final class IdleTracker
{
    private const int ARMED_GRACE = 600;

    public static function touch(string $computer, ?string $name, int $idleStop): void
    {
        if ($idleStop <= 0) {
            return;
        }

        self::cache()->put(self::lastUsedKey($computer, $name), now()->getTimestamp(), $idleStop + self::ARMED_GRACE);

        if (self::cache()->add(self::armedKey($computer, $name), true, $idleStop + self::ARMED_GRACE)) {
            self::schedule($computer, $name, $idleStop);
        }
    }

    public static function rearm(string $computer, ?string $name, int $delay): void
    {
        self::cache()->put(self::armedKey($computer, $name), true, $delay + self::ARMED_GRACE);

        self::schedule($computer, $name, $delay);
    }

    public static function lastUsed(string $computer, ?string $name): ?int
    {
        $value = self::cache()->get(self::lastUsedKey($computer, $name));

        return is_numeric($value) ? (int) $value : null;
    }

    public static function disarm(string $computer, ?string $name): void
    {
        self::cache()->forget(self::armedKey($computer, $name));
    }

    public static function forget(?string $computer, ?string $name): void
    {
        if ($computer === null) {
            return;
        }

        self::disarm($computer, $name);
        self::cache()->forget(self::lastUsedKey($computer, $name));
    }

    private static function schedule(string $computer, ?string $name, int $delay): void
    {
        dispatch(new StopIdleComputer($computer, $name))
            ->onConnection(config('computer.idle.connection'))
            ->onQueue(config('computer.idle.queue'))
            ->delay($delay);
    }

    private static function cache(): Repository
    {
        return Cache::store(self::store());
    }

    private static function store(): ?string
    {
        return config('computer.idle.cache');
    }

    private static function lastUsedKey(string $computer, ?string $name): string
    {
        return self::prefix($computer, $name).':last_used';
    }

    private static function armedKey(string $computer, ?string $name): string
    {
        return self::prefix($computer, $name).':armed';
    }

    private static function prefix(string $computer, ?string $name): string
    {
        return 'laravel-computer:idle:'.$computer.':'.($name ?? 'default');
    }
}
