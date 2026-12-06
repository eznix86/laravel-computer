<?php

declare(strict_types=1);

namespace Eznix86\Computer\Drivers\Concerns;

use Eznix86\Computer\Data\Status;

trait StartsAndStops
{
    abstract protected function halt(): void;

    abstract protected function forgetIdle(): void;

    public function start(): void
    {
        $this->boot();
    }

    public function stop(): void
    {
        if ($this->currentStatus() === Status::Running) {
            $this->halt();
        }

        $this->ready = false;

        $this->forgetIdle();
    }
}
