<?php

use Eznix86\Computer\ComputerManager;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Jobs\StopIdleComputer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeDocker;
use Eznix86\Computer\Tests\Fixtures\FakeHost;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

const LAST_USED = 'laravel-computer:idle:docker:team-1:last_used';
const ARMED = 'laravel-computer:idle:docker:team-1:armed';

function runIdleJob(): void
{
    new StopIdleComputer('docker', 'team-1')->handle(app(ComputerManager::class));
}

beforeEach(function (): void {
    config()->set('cache.default', 'array');
    $this->host = new FakeHost($this->docker = new FakeDocker);
    Computer::extendHost('fake', fn () => $this->host);
    config()->set('computer.computers.docker', ComputerConfigFactory::new()->docker()->make([
        'host' => ['type' => 'fake'],
        'idle_stop' => 300,
    ]));
    Queue::fake();
});

it('arms one delayed stop job when a computer is used', function (): void {
    Computer::on('docker', 'team-1')->exec('ls');

    Queue::assertPushed(StopIdleComputer::class, 1);
    Queue::assertPushed(fn (StopIdleComputer $job): bool => $job->delay === 300 && $job->computer === 'docker' && $job->name === 'team-1');
    expect(Cache::get(LAST_USED))->toBe(now()->getTimestamp());
});

it('keeps one pending job however many times a computer is used', function (): void {
    $computer = Computer::on('docker', 'team-1');

    $computer->exec('ls');
    $computer->write('a.txt', 'hello');
    $computer->read('a.txt');
    $computer->list();
    $computer->exists('a.txt');
    $computer->delete('a.txt');

    Queue::assertPushed(StopIdleComputer::class, 1);
});

it('moves the last use forward on every kind of activity', function (Closure $activity): void {
    $computer = Computer::on('docker', 'team-1');
    $computer->exec('ls');
    $computer->write('a.txt', 'x');

    $first = Cache::get(LAST_USED);

    $this->travel(100)->seconds();
    $activity($computer);

    expect(Cache::get(LAST_USED))->toBe($first + 100);
})->with([
    'read' => fn ($computer) => $computer->read('a.txt'),
    'exists' => fn ($computer) => $computer->exists('a.txt'),
    'delete' => fn ($computer) => $computer->delete('a.txt'),
    'list' => fn ($computer) => $computer->list(),
    'exec' => fn ($computer) => $computer->exec('ls'),
]);

it('arms a new job after the previous one has finished', function (): void {
    $computer = Computer::on('docker', 'team-1');
    $computer->exec('ls');
    $this->travel(301)->seconds();
    runIdleJob();

    $computer->exec('ls');

    Queue::assertPushed(StopIdleComputer::class, 2);
});

it('schedules the job again for the remaining time when the computer was used meanwhile', function (): void {
    $computer = Computer::on('docker', 'team-1');
    $computer->exec('ls');

    $this->travel(200)->seconds();
    $computer->exec('ls');
    $this->travel(250)->seconds();
    runIdleJob();

    expect($this->docker->containers['computer-docker-team-1'])->toBe('running')
        ->and(Cache::has(ARMED))->toBeTrue();
    Queue::assertPushed(StopIdleComputer::class, 2);
    Queue::assertPushed(fn (StopIdleComputer $job): bool => $job->delay === 50);
});

it('stops an idle computer and clears both keys', function (): void {
    Computer::on('docker', 'team-1')->exec('ls');

    $this->travel(300)->seconds();
    runIdleJob();

    expect($this->docker->containers['computer-docker-team-1'])->toBe('exited')
        ->and(Cache::has(ARMED))->toBeFalse()
        ->and(Cache::has(LAST_USED))->toBeFalse();
});

it('only clears the armed key when the computer is already stopped', function (): void {
    Computer::on('docker', 'team-1')->exec('ls');
    $this->docker->containers['computer-docker-team-1'] = 'exited';

    $this->travel(300)->seconds();
    runIdleJob();

    expect(Cache::has(ARMED))->toBeFalse();
    Queue::assertPushed(StopIdleComputer::class, 1);
});

it('only clears the armed key when the computer is gone', function (): void {
    Computer::on('docker', 'team-1')->exec('ls');
    unset($this->docker->containers['computer-docker-team-1']);

    $this->travel(300)->seconds();
    runIdleJob();

    expect(Cache::has(ARMED))->toBeFalse()
        ->and(Computer::on('docker', 'team-1')->status())->toBe(Status::Missing);
});

it('clears both keys on a manual stop and on destroy', function (string $action): void {
    $computer = Computer::on('docker', 'team-1');
    $computer->exec('ls');

    expect(Cache::has(ARMED))->toBeTrue();

    $computer->{$action}();

    expect(Cache::has(ARMED))->toBeFalse()
        ->and(Cache::has(LAST_USED))->toBeFalse();
})->with(['stop', 'destroy']);

it('clears the armed key and fails the job when stop throws', function (): void {
    Computer::on('docker', 'team-1')->exec('ls');
    $docker = $this->docker;
    $this->host->handle(fn (array $argv, ?string $input, int $timeout, FakeHost $host): ProcessResult => $argv[1] === 'stop'
        ? new ProcessResult('', 'daemon down', 1)
        : $docker($argv, $input, $timeout, $host));

    $this->travel(300)->seconds();

    expect(fn () => runIdleJob())->toThrow(ComputerUnavailable::class, 'daemon down')
        ->and(Cache::has(ARMED))->toBeFalse();
    Queue::assertPushed(StopIdleComputer::class, 1);
});

it('never touches the cache or the queue when idle_stop is off', function (bool $keyPresent): void {
    config()->set('computer.computers.docker', $keyPresent
        ? [...config('computer.computers.docker'), 'idle_stop' => null]
        : Arr::except(config('computer.computers.docker'), 'idle_stop'));
    Cache::spy();

    $computer = Computer::on('docker', 'team-1');
    $computer->exec('ls');
    $computer->write('a.txt', 'x');
    $computer->stop();

    Cache::shouldNotHaveReceived('store');
    Queue::assertNothingPushed();
})->with(['set to null' => true, 'missing' => false]);

it('ignores idle_stop on a driver that cannot stop', function (): void {
    config()->set('computer.computers.local.idle_stop', 30);
    Cache::spy();

    Computer::on('local', 'plain')->exec('echo hi');

    Cache::shouldNotHaveReceived('store');
    Queue::assertNothingPushed();
});

it('sends the job to the configured connection, queue and cache store', function (): void {
    config()->set('computer.idle', ['queue' => 'low', 'connection' => 'redis', 'cache' => 'file']);
    config()->set('cache.stores.file', ['driver' => 'array']);

    Computer::on('docker', 'team-1')->exec('ls');

    Queue::assertPushed(fn (StopIdleComputer $job): bool => $job->queue === 'low' && $job->connection === 'redis');
    expect(Cache::store('file')->has(ARMED))->toBeTrue()
        ->and(Cache::store('array')->has(ARMED))->toBeFalse();
});

it('ignores non-positive idle_stop values', function (int $seconds): void {
    config()->set('computer.computers.docker.idle_stop', $seconds);
    Cache::spy();

    Computer::on('docker', 'team-1')->exec('ls');

    Cache::shouldNotHaveReceived('store');
    Queue::assertNothingPushed();
})->with([0, -30]);

it('does not mark a computer as used when an operation throws before succeeding', function (): void {
    $computer = Computer::on('docker', 'team-1');

    expect(fn () => $computer->read('../outside.txt'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->write('../outside.txt', 'x'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->delete('../outside.txt'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->list('../outside'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->exists('../outside.txt'))->toThrow(InvalidPath::class);

    $this->host->handle(fn (): ProcessResult => new ProcessResult('', 'daemon down', 1));

    expect(fn () => $computer->exec('ls'))->toThrow(ComputerUnavailable::class)
        ->and(Cache::has(LAST_USED))->toBeFalse()
        ->and(Cache::has(ARMED))->toBeFalse();
    Queue::assertNothingPushed();
});

it('does not stop a computer when the last_used cache entry was evicted', function (): void {
    Computer::on('docker', 'team-1')->exec('ls');
    Cache::forget(LAST_USED);

    $this->travel(300)->seconds();
    runIdleJob();

    expect($this->docker->containers['computer-docker-team-1'])->toBe('running')
        ->and(Cache::has(ARMED))->toBeFalse();
    Queue::assertPushed(StopIdleComputer::class, 1);
});
