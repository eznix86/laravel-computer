<?php

use Eznix86\Computer\Drivers\BashboxComputer;
use Eznix86\Computer\Events\CommandExecuting;
use Eznix86\Computer\Exceptions\CommandRejected;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Testing\FakeComputer;
use Illuminate\Support\Facades\Event;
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
