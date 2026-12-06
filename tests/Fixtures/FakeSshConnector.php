<?php

declare(strict_types=1);

namespace Eznix86\Computer\Tests\Fixtures;

use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Hosts\SshConnector;

class FakeSshConnector implements SshConnector
{
    /** @var list<array<string, mixed>> */
    public array $connections = [];

    public function __construct(public FakeHost $host = new FakeHost) {}

    public function connect(array $config): Host
    {
        $this->connections[] = $config;

        return $this->host;
    }
}
