<?php

declare(strict_types=1);

namespace Eznix86\Computer\Hosts;

use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Exceptions\MissingDependency;
use phpseclib3\Net\SSH2;

class PhpseclibConnector implements SshConnector
{
    public function connect(array $config): Host
    {
        if (! class_exists(SSH2::class)) {
            throw MissingDependency::package('phpseclib/phpseclib:^3.0', 'SSH computers and hosts');
        }

        return new SshHost($config);
    }
}
