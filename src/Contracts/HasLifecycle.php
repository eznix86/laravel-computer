<?php

declare(strict_types=1);

namespace Eznix86\Computer\Contracts;

interface HasLifecycle extends Disposable
{
    public function start(): void;

    public function stop(): void;
}
