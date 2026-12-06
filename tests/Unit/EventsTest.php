<?php

use Eznix86\Computer\Events\CommandExecuted;
use Eznix86\Computer\Events\CommandExecuting;
use Eznix86\Computer\Events\FileWritten;
use Eznix86\Computer\Exceptions\CommandRejected;
use Eznix86\Computer\Facades\Computer;
use Illuminate\Support\Facades\Event;

it('dispatches events around exec and write with the computer attached', function (): void {
    Event::fake([CommandExecuting::class, CommandExecuted::class, FileWritten::class]);

    $computer = Computer::on('local', 'events');
    $computer->exec('echo hi');
    $computer->write('/notes.md', 'hello');

    Event::assertDispatched(fn (CommandExecuting $e): bool => $e->command === 'echo hi' && $e->computer === $computer);
    Event::assertDispatched(fn (CommandExecuted $e): bool => $e->result->stdout === "hi\n");
    Event::assertDispatched(fn (FileWritten $e): bool => $e->path === 'notes.md' && $e->bytes === 5);
});

it('stops a command when a listener returns false', function (): void {
    Event::listen(CommandExecuting::class, fn (CommandExecuting $e): ?false => str_starts_with($e->command, 'git push') ? false : null);

    $computer = Computer::on('local', 'guarded');

    expect(fn () => $computer->exec('git push origin main'))->toThrow(CommandRejected::class)
        ->and($computer->exec('echo allowed')->stdout)->toBe("allowed\n");
});

it('does not run a rejected command', function (): void {
    Event::listen(CommandExecuting::class, fn (): false => false);
    $executed = false;
    Event::listen(CommandExecuted::class, function () use (&$executed): void {
        $executed = true;
    });
    expect(fn () => Computer::on()->exec('touch should-not-exist'))->toThrow(CommandRejected::class)
        ->and($executed)->toBeFalse()
        ->and(Computer::on()->exists('should-not-exist'))->toBeFalse();
});
