<?php

declare(strict_types=1);

namespace Eznix86\Computer\Contracts;

use Eznix86\Computer\Doctor\Check;

interface Diagnosable
{
    /**
     * @return list<Check>
     */
    public function diagnose(): array;
}
