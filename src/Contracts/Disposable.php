<?php

declare(strict_types=1);

namespace Eznix86\Computer\Contracts;

use Eznix86\Computer\Data\Status;

interface Disposable
{
    public function status(): Status;

    public function destroy(): void;
}
