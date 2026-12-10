<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Drivers\BashboxComputer;
use Eznix86\Computer\Events\CommandExecuting;
use Eznix86\Computer\Exceptions\CommandRejected;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Support\IdleTracker;
use Eznix86\Computer\Testing\FakeComputer;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\AssertionFailedError;

it('replaces every computer, or only the named keys', function (): void {
    Computer::fake(['sandbox']);

    expect(Computer::on('sandbox'))->toBeInstanceOf(FakeComputer::class)
        ->and(Computer::on('local'))->toBeInstanceOf(BashboxComputer::class);

    Computer::fake();

    expect(Computer::on('local'))->toBeInstanceOf(FakeComputer::class)
        ->and(Computer::build(['driver' => 'ssh']))->toBeInstanceOf(FakeComputer::class);
});

it('answers expected commands by exact string or regex', function (): void {
    $fake = Computer::fake();
    $fake->expect('git status', stdout: 'clean');
    $fake->expect('/^npm /', stdout: 'ok', exitCode: 3);

    expect(Computer::on('sandbox')->exec('git status')->stdout)->toBe('clean')
        ->and(Computer::on('sandbox')->exec('npm test')->exitCode)->toBe(3)
        ->and(Computer::on('sandbox')->exec('ls')->successful())->toBeTrue();
});

it('throws for unmatched commands in strict mode', function (): void {
    Computer::fake()->strict();

    Computer::on()->exec('ls');
})->throws(ComputerException::class, 'No fake response for command [ls].');

it('asserts what ran and what did not', function (): void {
    $fake = Computer::fake();

    $fake->assertNothingExecuted();

    Computer::on('sandbox', 'team-1')->exec('git status');

    $fake->assertExecuted('git status');
    $fake->assertExecuted('git status', times: 1);
    $fake->assertExecuted(fn (string $command, FakeComputer $computer): bool => str_contains($command, 'git') && $computer->name() === 'team-1');
    $fake->assertNotExecuted('rm -rf /');

    expect(fn () => $fake->assertNothingExecuted())->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertExecuted('npm test'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertNotExecuted('/^git/'))->toThrow(AssertionFailedError::class);
});

it('keeps files in memory and asserts writes', function (): void {
    $fake = Computer::fake();
    $computer = Computer::on();

    $computer->write('/docs/notes.md', 'hello');

    expect($computer->read('docs/notes.md'))->toBe('hello')
        ->and($computer->list())->toHaveCount(1)
        ->and($computer->list()[0]->isDirectory())->toBeTrue()
        ->and($computer->list('docs')[0]->path)->toBe('docs/notes.md');

    $fake->assertWritten('docs/notes.md');
    $fake->assertWritten('docs/notes.md', 'hello');

    expect(fn () => $fake->assertWritten('docs/notes.md', 'bye'))->toThrow(AssertionFailedError::class);

    $computer->delete('docs');

    expect($computer->exists('docs/notes.md'))->toBeFalse();
});

it('dispatches the same events as real drivers', function (): void {
    Computer::fake();
    Event::listen(CommandExecuting::class, fn (): false => false);

    Computer::on()->exec('ls');
})->throws(CommandRejected::class);

it('answers expected commands using static ExecResult or dynamic Closure', function (): void {
    $attempt = 0;
    $fake = Computer::fake();
    $fake->expect('static', new ExecResult('done', '', 0, 0.25));
    $fake->expect('retry', function (string $command, ?ExecOptions $options) use (&$attempt): ExecResult {
        $attempt++;

        return $attempt === 1
            ? new ExecResult('', 'busy', 1, 0.0)
            : new ExecResult("ok:{$options?->cwd}", '', 0, 0.0);
    });

    $computer = Computer::on();

    expect($computer->exec('static')->stdout)->toBe('done')
        ->and($computer->exec('retry', new ExecOptions(cwd: 'app'))->exitCode)->toBe(1)
        ->and($computer->exec('retry', new ExecOptions(cwd: 'app'))->stdout)->toBe('ok:app');
});

it('normalizes paths in assertWritten and asserts not-written and deleted paths', function (): void {
    $fake = Computer::fake();
    $computer = Computer::on();

    $computer->write('src/a.txt', 'alpha');

    $fake->assertWritten('./src/a.txt');
    $fake->assertWritten('src/../src/a.txt', 'alpha');
    $fake->assertNotWritten('./src/b.txt');

    expect(fn () => $fake->assertNotWritten('./src/a.txt'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertDeleted('src/a.txt'))->toThrow(AssertionFailedError::class);

    $computer->delete('./src/a.txt');

    $fake->assertDeleted('src/a.txt');
    $fake->assertDeleted('/src/a.txt');
});

it('forgets idle tracking on stop and destroy', function (): void {
    config()->set('cache.default', 'array');
    config()->set('computer.computers.docker.idle_stop', 300);
    Queue::fake();
    Computer::fake();

    $computer = Computer::on('docker');
    $computer->exec('ls');

    expect(IdleTracker::lastUsed('docker', null))->not->toBeNull();

    $computer->stop();

    expect($computer->status())->toBe(Status::Stopped)
        ->and(IdleTracker::lastUsed('docker', null))->toBeNull();

    $computer->start();
    $computer->exec('ls');

    expect(IdleTracker::lastUsed('docker', null))->not->toBeNull();

    $computer->destroy();

    expect($computer->status())->toBe(Status::Missing)
        ->and(IdleTracker::lastUsed('docker', null))->toBeNull();
});
