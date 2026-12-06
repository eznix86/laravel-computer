<?php

namespace Eznix86\Computer\Tests;

use Eznix86\Computer\ComputerServiceProvider;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\SshConnector;
use Eznix86\Computer\Tests\Fixtures\FakeSshConnector;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    public string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scratch = sys_get_temp_dir().'/laravel-computer-tests/'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->scratch);

        config()->set('computer.computers.local.root', $this->scratch.'/bashbox');
        $this->app->instance(SshConnector::class, new FakeSshConnector);

        Process::fake([])->preventStrayProcesses();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [ComputerServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Computer' => Computer::class];
    }
}
