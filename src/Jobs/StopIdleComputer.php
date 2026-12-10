<?php

declare(strict_types=1);

namespace Eznix86\Computer\Jobs;

use Eznix86\Computer\ComputerManager;
use Eznix86\Computer\Contracts\HasLifecycle;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Drivers\Driver;
use Eznix86\Computer\Support\IdleTracker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class StopIdleComputer implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $computer, public ?string $name = null) {}

    public function handle(ComputerManager $computers): void
    {
        try {
            $this->stopWhenIdle($computers);
        } catch (Throwable $throwable) {
            IdleTracker::disarm($this->computer, $this->name);

            throw $throwable;
        }
    }

    private function stopWhenIdle(ComputerManager $computers): void
    {
        $computer = $computers->on($this->computer, $this->name);
        $idleStop = $computer instanceof Driver && $computer instanceof HasLifecycle ? ($computer->config()['idle_stop'] ?? null) : null;

        if (! is_int($idleStop) || $idleStop <= 0) {
            IdleTracker::disarm($this->computer, $this->name);

            return;
        }

        $lastUsed = IdleTracker::lastUsed($this->computer, $this->name);

        if ($lastUsed === null) {
            IdleTracker::disarm($this->computer, $this->name);

            return;
        }

        $remaining = $idleStop - (now()->getTimestamp() - $lastUsed);

        if ($remaining > 0) {
            IdleTracker::rearm($this->computer, $this->name, $remaining);

            return;
        }

        if ($computer->status() === Status::Running) {
            $computer->stop();
        }

        IdleTracker::disarm($this->computer, $this->name);
    }
}
