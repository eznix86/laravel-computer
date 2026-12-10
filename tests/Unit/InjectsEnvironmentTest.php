<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Events\CommandExecuted;
use Eznix86\Computer\Events\CommandExecuting;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Facades\Computer;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Tools\Request;

it('gives env and secrets to every command and lets a per-call env win', function (): void {
    $computer = Computer::on('local', 'env')
        ->withEnv(['APP_ENV' => 'sandbox'])
        ->withSecrets(['TOKEN' => 'ghp_secret_value']);

    expect($computer->exec('[ "$TOKEN" = "ghp_secret_value" ] && echo "$APP_ENV ok"')->stdout)->toBe("sandbox ok\n")
        ->and($computer->exec('echo "$APP_ENV $TOKEN"')->stdout)->toBe("sandbox [redacted]\n")
        ->and($computer->exec('echo $TOKEN', new ExecOptions(env: ['TOKEN' => 'override']))->stdout)->toBe("override\n");
});

it('returns a copy, so the shared computer never holds the secrets', function (): void {
    $shared = Computer::on('local', 'env');
    $shared->withSecrets(['TOKEN' => 'ghp_secret_value'])->withEnv(['APP_ENV' => 'sandbox']);

    expect($shared->exec('echo "[$APP_ENV][$TOKEN]"')->stdout)->toBe("[][]\n");
});

it('keeps secrets out of the options that event listeners see', function (): void {
    Event::fake([CommandExecuting::class]);

    Computer::on('local', 'env')->withEnv(['APP_ENV' => 'sandbox'])->withSecrets(['TOKEN' => 'ghp_secret_value'])->exec('true');

    Event::assertDispatched(fn (CommandExecuting $event): bool => $event->options->env === ['APP_ENV' => 'sandbox']);
});

it('resolves a secret closure only when a command needs it, and once', function (): void {
    $calls = 0;
    $computer = Computer::on('local', 'env')->withSecrets(['TOKEN' => function () use (&$calls): string {
        $calls++;

        return 'ghp_secret_value';
    }]);

    expect($calls)->toBe(0);

    $computer->exec('true');
    $computer->exec('true');

    expect($calls)->toBe(1);
});

it('redacts secrets from what the tools send back to the model, errors included', function (): void {
    $computer = Computer::on('local', 'env')->withSecrets(['TOKEN' => 'ghp_secret_value']);
    $computer->write('ghp_secret_value.txt', 'x');

    $tools = collect($computer->tools())->keyBy(fn ($tool): string => $tool->name());

    expect((string) $tools['bash']->handle(new Request(['command' => 'echo "token=$TOKEN"'])))->toContain('token=[redacted]')
        ->not->toContain('ghp_secret_value')
        ->and((string) $tools['read_file']->handle(new Request(['path' => 'missing-ghp_secret_value'])))->toContain('[redacted]')
        ->not->toContain('ghp_secret_value')
        ->and((string) $tools['list_files']->handle(new Request([])))->toContain('[redacted].txt');
});

it('redacts secrets from exec results, CommandExecuted events and ExecResult::throw()', function (): void {
    Event::fake([CommandExecuted::class]);

    $computer = Computer::on('local', 'env')->withSecrets(['TOKEN' => 'ghp_secret_value']);
    $result = $computer->exec('echo "out=$TOKEN"; echo "err=$TOKEN" >&2; exit 2');

    expect($result->stdout)->toBe("out=[redacted]\n")
        ->and($result->stderr)->toBe("err=[redacted]\n")
        ->and(fn () => $result->throw())->toThrow(ComputerException::class, 'Command failed with exit code 2: err=[redacted]');

    Event::assertDispatched(fn (CommandExecuted $event): bool => $event->result->stdout === "out=[redacted]\n"
        && $event->result->stderr === "err=[redacted]\n"
        && ! str_contains($event->result->stdout.$event->result->stderr, 'ghp_secret_value'));
});

it('does not stop an agent that encodes a secret, because redaction only matches the plain value', function (): void {
    $computer = Computer::on('local', 'env')->withSecrets(['TOKEN' => 'ghp_secret_value']);
    $bash = collect($computer->tools())->first(fn ($tool): bool => $tool->name() === 'bash');

    expect((string) $bash->handle(new Request(['command' => 'echo $TOKEN | base64'])))->toContain(base64_encode("ghp_secret_value\n"));
});
