<?php

use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeDocker;
use Eznix86\Computer\Tests\Fixtures\FakeHost;

beforeEach(function (): void {
    $this->host = new FakeHost($this->docker = new FakeDocker);
    Computer::extendHost('fake', fn () => $this->host);
    config()->set('computer.computers.docker', ComputerConfigFactory::new()->docker()->make([
        'host' => ['type' => 'fake'],
        'memory' => '1g',
        'cpus' => 1,
    ]));
});

it('merges the settings it returns for a name and keeps the resource name', function (): void {
    Computer::configureUsing('docker', fn (string $name, array $config): array => $name === 'big' ? ['memory' => '8g'] : []);

    Computer::on('docker', 'big')->exec('ls');
    Computer::on('docker', 'small')->exec('ls');

    $created = $this->docker->created;

    expect(array_keys($created))->toBe(['computer-docker-big', 'computer-docker-small'])
        ->and($created['computer-docker-big'][array_search('--memory', $created['computer-docker-big'], true) + 1])->toBe('8g')
        ->and($created['computer-docker-small'][array_search('--memory', $created['computer-docker-small'], true) + 1])->toBe('1g');
});

it('merges nested settings instead of replacing the whole array', function (): void {
    config()->set('computer.computers.fly', ComputerConfigFactory::new()->fly()->make(['guest' => ['cpu_kind' => 'shared', 'cpus' => 1, 'memory_mb' => 1024]]));
    Computer::configureUsing('fly', fn (): array => ['guest' => ['memory_mb' => 4096]]);

    $computer = Computer::on('fly', 'team-1');

    expect((fn () => $this->config['guest'])->call($computer))->toBe(['cpu_kind' => 'shared', 'cpus' => 1, 'memory_mb' => 4096]);
});

it('replaces list settings wholesale instead of merging by index', function (): void {
    config()->set('computer.computers.do', ComputerConfigFactory::new()->digitalocean('test-key')->make([
        'ssh_from' => ['0.0.0.0/0', '::/0'],
        'network' => ['enabled' => true, 'allow' => ['https://a.test', 'https://b.test']],
    ]));
    Computer::configureUsing('do', fn (): array => [
        'ssh_from' => ['203.0.113.10/32'],
        'network' => ['allow' => ['https://c.test']],
    ]);

    $computer = Computer::on('do', 'team-1');

    expect($computer->config()['ssh_from'])->toBe(['203.0.113.10/32'])
        ->and($computer->config()['network'])->toBe(['enabled' => true, 'allow' => ['https://c.test']]);
});

it('receives the normalized name and the config it starts from', function (): void {
    Computer::configureUsing('docker', function (string $name, array $config) use (&$received): array {
        $received = [$name, $config['memory']];

        return [];
    });

    $computer = Computer::on('docker', 'Team 42');

    expect($received)->toBe([$computer->name(), '1g'])
        ->and($computer->name())->toStartWith('team-42-');
});

it('leaves a computer without a name as configured', function (): void {
    Computer::configureUsing('docker', fn (): never => throw new RuntimeException('should not run'));

    Computer::on('docker')->exec('ls');

    expect($this->docker->created)->toHaveKey('computer-docker-default');
});

it('refuses to change the driver or the root, so a name cannot leave its jail', function (string $locked): void {
    Computer::configureUsing('docker', fn (): array => [$locked => 'elsewhere']);

    Computer::on('docker', 'team-1');
})->with(['driver', 'root'])->throws(ComputerException::class, 'cannot change');

it('applies to a name that was resolved before it was registered', function (): void {
    $before = Computer::on('docker', 'early');

    Computer::configureUsing('docker', fn (): array => ['memory' => '2g']);

    $after = Computer::on('docker', 'early');

    expect($after)->not->toBe($before)
        ->and((fn () => $this->config['memory'])->call($after))->toBe('2g');
});
