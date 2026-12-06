<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Drivers\DaytonaComputer;

function liveDaytona(string $prefix): DaytonaComputer
{
    return new DaytonaComputer(array_filter([
        'key' => getenv('COMPUTER_TEST_DAYTONA_KEY'),
        'url' => getenv('COMPUTER_TEST_DAYTONA_URL') ?: null,
        'target' => getenv('COMPUTER_TEST_DAYTONA_TARGET') ?: null,
        'timeout' => 30,
    ]), 'daytona', $prefix.bin2hex(random_bytes(3)));
}

beforeEach(function (): void {
    requiresEnv('COMPUTER_TEST_DAYTONA_KEY');
});

it('creates a sandbox, runs commands, moves files and keeps them after a stop', function (): void {
    withComputer(liveDaytona('it-'), function (DaytonaComputer $computer): void {
        $result = $computer->exec('pwd; echo "$X"; echo err >&2; exit 3', new ExecOptions(env: ['X' => 'y']));

        expect($result->stdout)->toBe("/home/daytona/workspace\ny\n")
            ->and($result->stderr)->toBe("err\n")
            ->and($result->exitCode)->toBe(3)
            ->and($computer->exec('printf hello')->stdout)->toBe('hello')
            ->and($computer->exec('true')->stdout)->toBeEmpty()
            ->and($computer->exec('echo hello')->stdout)->toBe("hello\n");

        $binary = random_bytes(200_000);
        $computer->write('src/a.txt', 'hello');
        $computer->write('bin/blob', $binary);

        expect($computer->read('bin/blob'))->toBe($binary)
            ->and($computer->exec('cat a.txt', new ExecOptions(cwd: 'src'))->stdout)->toBe('hello')
            ->and(array_map(fn (FileEntry $e): string => $e->path, $computer->list()))->toContain('bin', 'src');

        $computer->stop();

        expect($computer->status())->toBe(Status::Stopped);

        $computer->start();

        expect($computer->read('src/a.txt'))->toBe('hello')
            ->and($computer->read('bin/blob'))->toBe($binary);
    });
});

it('reports a command that runs past its timeout after a normal command succeeded', function (): void {
    withComputer(liveDaytona('it-timeout-'), fn ($computer) => expectRealTimeout($computer));
});

it('gives secrets to the command and redacts them from the tools', function (): void {
    withComputer(liveDaytona('it-secret-'), fn ($computer) => expectSecretsRedacted($computer, 'ghp_daytona_integration'));
});
