<?php

declare(strict_types=1);

namespace Eznix86\Computer\Contracts;

interface DetectsLinks
{
    public function isLink(string $path): bool;
}
