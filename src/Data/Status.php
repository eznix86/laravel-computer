<?php

declare(strict_types=1);

namespace Eznix86\Computer\Data;

enum Status: string
{
    case Running = 'running';
    case Stopped = 'stopped';
    case Suspended = 'suspended';
    case Missing = 'missing';
}
