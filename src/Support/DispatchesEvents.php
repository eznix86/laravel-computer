<?php

namespace Eznix86\Computer\Support;

use Closure;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Events\CommandExecuted;
use Eznix86\Computer\Events\CommandExecuting;
use Eznix86\Computer\Events\FileWritten;
use Eznix86\Computer\Exceptions\CommandRejected;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

trait DispatchesEvents
{
    /**
     * @param  Closure(string, ExecOptions): ExecResult  $run
     */
    protected function dispatchExec(string $command, ExecOptions $options, Closure $run): ExecResult
    {
        throw_if($this->events()?->until(new CommandExecuting($this, $command, $options)) === false, CommandRejected::class, "A listener rejected the command [{$command}].");

        $result = $run($command, $options);

        $this->events()?->dispatch(new CommandExecuted($this, $command, $options, $result));

        return $result;
    }

    protected function dispatchWritten(string $path, int $bytes): void
    {
        $this->events()?->dispatch(new FileWritten($this, $path, $bytes));
    }

    private function events(): ?Dispatcher
    {
        $container = Container::getInstance();

        return $container->bound('events') ? $container->make(Dispatcher::class) : null;
    }
}
