<?php

use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Doctor\Doctor;
use Eznix86\Computer\Drivers\BashboxComputer;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Fixtures\FakeFlyApi;
use Eznix86\Computer\Tests\Fixtures\FakeHost;

beforeEach(function (): void {
    $this->installed = ['node' => "v24.1.0\n", 'npx' => "/usr/bin/npx\n", 'docker' => "Docker 29.0.0\n", 'kubectl' => "Client Version: v1.37.3\n"];
    $this->host = new FakeHost(function (array $argv): ProcessResult {
        $binary = $argv[0] === 'sh' ? $argv[4] : $argv[0];

        return isset($this->installed[$binary])
            ? new ProcessResult($this->installed[$binary], '', 0)
            : new ProcessResult('', "{$binary}: not found\n", 127);
    });
    Computer::extendHost('fake', fn () => $this->host);
    $this->fly = FakeFlyApi::install();

    config()->set('computer.computers', [
        'local' => ['driver' => 'bashbox'],
        'sandbox' => ['driver' => 'unkernel', 'host' => ['type' => 'fake'], 'binary' => 'npx --yes unkernel'],
        'docker' => ['driver' => 'docker', 'host' => ['type' => 'fake']],
        'kubernetes' => ['driver' => 'kubernetes', 'host' => ['type' => 'fake']],
        'fly' => ['driver' => 'fly', 'token' => 'fo1_x', 'app' => 'computers'],
    ]);
});

it('passes when every computer has what it needs', function (): void {
    $this->artisan('computer:doctor')
        ->expectsOutputToContain('Docker 29.0.0')
        ->expectsOutputToContain('Client Version: v1.37.3')
        ->expectsOutputToContain('app [computers]')
        ->assertSuccessful();
});

it('fails and says how to fix a missing binary', function (): void {
    unset($this->installed['kubectl']);

    $this->artisan('computer:doctor')
        ->expectsOutputToContain('kubectl was not found on the host as [kubectl].')
        ->assertFailed();
});

it('fails the unkernel check when node is older than 24', function (): void {
    $this->installed['node'] = "v22.9.0\n";

    expect(app(Doctor::class)->check(config('computer.computers.sandbox'))[0])
        ->toEqual(Check::fail('node', 'Node 24 or newer is needed. Install it from https://nodejs.org'));
});

it('fails the fly check when the API refuses the token or app', function (): void {
    $this->fly->failWith = 401;

    expect(app(Doctor::class)->check(config('computer.computers.fly')))
        ->toEqual([Check::fail('fly api', "The Fly API answered 401. Check 'token' and 'app'.")]);
});

it('reports a computer that cannot be built as a setup failure', function (): void {
    expect(app(Doctor::class)->check(['driver' => 'fly', 'token' => 'fo1_x']))
        ->toEqual([Check::fail('setup', "The fly driver needs a 'app'.")]);
});

it('reports a host that cannot be reached instead of stopping', function (): void {
    config()->set('computer.computers.docker.host', 'nowhere');

    $this->artisan('computer:doctor')
        ->expectsOutputToContain('Host [nowhere] is not configured.')
        ->expectsOutputToContain('Client Version: v1.37.3')
        ->assertFailed();
});

it('runs the checks of a custom driver that is diagnosable', function (): void {
    config()->set('computer.computers', ['e2b' => ['driver' => 'e2b', 'root' => $this->scratch]]);

    Computer::extend('e2b', fn ($app, array $config, ?string $name): BashboxComputer => new class($config, 'e2b', $name) extends BashboxComputer implements Diagnosable
    {
        public function diagnose(): array
        {
            return [Check::fail('E2B_API_KEY', 'Set E2B_API_KEY in your .env.')];
        }
    });

    $this->artisan('computer:doctor')
        ->expectsOutputToContain('Set E2B_API_KEY in your .env.')
        ->assertFailed();
});

it('checks only the computers it is given', function (): void {
    unset($this->installed['kubectl']);

    $this->artisan('computer:doctor', ['computer' => ['docker']])->assertSuccessful();
    $this->artisan('computer:doctor', ['computer' => ['nope']])
        ->expectsOutputToContain('Computer [nope] is not configured.')
        ->assertFailed();
});
