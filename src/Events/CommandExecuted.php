<?php

declare(strict_types=1);

namespace Eznix86\Computer\Events;

use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;

final readonly class CommandExecuted
{
    public function __construct(
        public Computer $computer,
        public string $command,
        public ExecOptions $options,
        public ExecResult $result,
    ) {}
}
