<?php

use Eznix86\Computer\ComputerManager;
use Eznix86\Computer\Contracts\Computer as ComputerContract;
use Eznix86\Computer\Drivers\BashboxComputer;
use Eznix86\Computer\Drivers\DaytonaComputer;
use Eznix86\Computer\Drivers\SpritesComputer;
use Eznix86\Computer\Drivers\SshComputer;
use Eznix86\Computer\Drivers\UnkernelComputer;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\DriverNotFound;
use Eznix86\Computer\Exceptions\HostNotFound;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\LocalHost;
use Eznix86\Computer\Hosts\SshConnector;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeHost;

it('resolves the default computer when none is named', function (): void {
    $computer = Computer::on();

    expect($computer)->toBeInstanceOf(BashboxComputer::class)
        ->and($computer->key())->toBe('local')
        ->and($computer->name())->toBeNull();
});

it('builds each configured driver', function (string $key, string $class): void {
    expect(Computer::on($key))->toBeInstanceOf($class);
})->with([
    ['sandbox', UnkernelComputer::class],
    ['server', SshComputer::class],
]);

it('builds the daytona driver from its config', function (): void {
    config()->set('computer.computers.daytona', ComputerConfigFactory::new()->daytona()->make());

    expect(Computer::on('daytona', 'team-1'))->toBeInstanceOf(DaytonaComputer::class);
});

it('builds the sprites driver from its config', function (): void {
    config()->set('computer.computers.sprites', ComputerConfigFactory::new()->sprites()->make());

    expect(Computer::on('sprites', 'team-1'))->toBeInstanceOf(SpritesComputer::class);
});

it('caches instances per computer and normalized name', function (): void {
    expect(Computer::on('local', 'Team 1'))->toBe(Computer::on('local', 'Team 1'))
        ->and(Computer::on('local', 'team-1'))->not->toBe(Computer::on('local', 'Team 1'))
        ->and(Computer::on('local', 'Team 1')->name())->toStartWith('team-1-');
});

it('forgets cached instances on request', function (): void {
    $first = Computer::on();

    Computer::forgetInstances();

    expect(Computer::on())->not->toBe($first);
});

it('fails clearly for an unknown computer', function (): void {
    Computer::on('nope');
})->throws(ComputerException::class, 'Computer [nope] is not configured.');

it('fails clearly for an unknown driver', function (): void {
    config()->set('computer.computers.weird', ['driver' => 'quantum']);

    Computer::on('weird');
})->throws(DriverNotFound::class, 'Computer driver [quantum] is not supported.');

it('builds uncached computers from inline config without a key', function (): void {
    $config = ComputerConfigFactory::new()->bashbox($this->scratch.'/inline')->make();

    $computer = Computer::build($config, 'Demo Box');

    expect($computer->key())->toBeNull()
        ->and($computer->name())->toStartWith('demo-box-')
        ->and(Computer::build($config, 'Demo Box'))->not->toBe($computer);
});

it('requires a driver for inline computers', function (): void {
    Computer::build(['root' => '/tmp']);
})->throws(DriverNotFound::class);

it('resolves hosts by name, inline array and custom type', function (): void {
    $fake = new FakeHost;
    Computer::extendHost('fake', fn ($app, array $config): FakeHost => $fake);
    config()->set('computer.hosts.custom', ['type' => 'fake']);

    expect(Computer::host('local'))->toBeInstanceOf(LocalHost::class)
        ->and(Computer::host(['type' => 'local']))->toBeInstanceOf(LocalHost::class)
        ->and(Computer::host('custom'))->toBe($fake)
        ->and(Computer::host('vps'))->toBe(app(SshConnector::class)->host);
});

it('fails clearly for unknown hosts', function (string|array $host): void {
    Computer::host($host);
})->throws(HostNotFound::class)->with(['missing', [['type' => 'ftp']]]);

it('lets developers register drivers that receive the resolved host', function (): void {
    $fakeHost = new FakeHost;
    Computer::extendHost('fake', fn (): FakeHost => $fakeHost);
    config()->set('computer.computers.mine', ['driver' => 'mine', 'host' => ['type' => 'fake']]);

    $received = null;
    Computer::extend('mine', function ($app, array $config, ?string $name, $host) use (&$received) {
        $received = ['config' => $config, 'name' => $name, 'host' => $host];

        return Computer::build(['driver' => 'bashbox', 'filesystem' => 'memory'], $name);
    });

    $computer = Computer::on('mine', 'x');

    expect($computer)->toBeInstanceOf(ComputerContract::class)
        ->and($received['name'])->toBe('x')
        ->and($received['host'])->toBe($fakeHost);
});

it('forwards unknown calls to the default computer', function (): void {
    Computer::write('hello.txt', 'hi');

    expect(Computer::read('hello.txt'))->toBe('hi')
        ->and(Computer::on()->exists('hello.txt'))->toBeTrue();
});

it('is bound as a singleton under both names', function (): void {
    expect(app('computer'))->toBe(app(ComputerManager::class));
});
