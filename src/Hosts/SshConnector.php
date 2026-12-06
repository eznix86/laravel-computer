<?php

declare(strict_types=1);

namespace Eznix86\Computer\Hosts;

use Eznix86\Computer\Contracts\Host;

interface SshConnector
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function connect(array $config): Host;
}
