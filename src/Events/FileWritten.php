<?php

declare(strict_types=1);

namespace Eznix86\Computer\Events;

use Eznix86\Computer\Contracts\Computer;

final readonly class FileWritten
{
    public function __construct(
        public Computer $computer,
        public string $path,
        public int $bytes,
    ) {}
}
