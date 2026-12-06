<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Contracts\Disposable;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Tests\TestCase;
use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Laravel\Ai\Tools\Request;
use Symfony\Component\Process\Process as SymfonyProcess;

pest()->extend(TestCase::class)->in(__DIR__);

function loadEnvFile(string $directory): void
{
    Dotenv::createUnsafeImmutable($directory)->safeLoad();
}

loadEnvFile(dirname(__DIR__));

function requiresDocker(): void
{
    exec('docker info > /dev/null 2>&1', result_code: $code);

    if ($code !== 0) {
        test()->markTestSkipped('Docker is not running.');
    }

    Process::swap(new Factory);
}

function requiresEnv(string ...$names): void
{
    $missing = array_values(array_filter($names, fn (string $name): bool => (string) getenv($name) === ''));

    if ($missing !== []) {
        test()->markTestSkipped('Set '.implode(', ', $missing).' to run this test.');
    }
}

/**
 * @return array{0: string, 1: SymfonyProcess}
 */
function startTunnel(int $port, int $timeout = 20): array
{
    $process = new SymfonyProcess(['w-share', 'http', '--name', 'it-'.bin2hex(random_bytes(4)), '--host-header', 'preserve', ':'.$port]);
    $process->setTimeout(null);
    $process->start();

    $deadline = microtime(true) + $timeout;

    while ($process->isRunning() && microtime(true) < $deadline) {
        if (preg_match('#https://[^\s]+#', (string) preg_replace('/\e\[[0-9;]*m/', '', $process->getOutput()), $match)) {
            return [rtrim($match[0], '/'), $process];
        }

        Sleep::usleep(200_000);
    }

    $process->stop();

    throw new RuntimeException('w-share did not print a public URL: '.trim($process->getOutput().$process->getErrorOutput()));
}

function withComputer(Computer $computer, Closure $test): void
{
    try {
        $test($computer);
    } finally {
        if ($computer instanceof Disposable) {
            $computer->destroy();
        }
    }

    if ($computer instanceof Disposable) {
        expect($computer->status())->toBe(Status::Missing);
    }
}

function waitUntilMissing(Disposable $computer, int $seconds = 60): void
{
    $deadline = microtime(true) + $seconds;

    while ($computer->status() !== Status::Missing && microtime(true) < $deadline) {
        Sleep::usleep(2_000_000);
    }

    expect($computer->status())->toBe(Status::Missing);
}

function expectRealTimeout(Computer $computer, int $seconds = 3): void
{
    expect($computer->exec('echo ready')->stdout)->toBe("ready\n");

    $started = microtime(true);
    $result = $computer->exec('sleep 30', new ExecOptions(timeout: $seconds));
    $elapsed = microtime(true) - $started;

    expect($result->timedOut)->toBeTrue()
        ->and($result->exitCode)->toBe(124)
        ->and($elapsed)->toBeGreaterThanOrEqual($seconds - 0.5)
        ->and($elapsed)->toBeLessThan($seconds + 8);
}

function expectSecretsRedacted(Computer $computer, string $secret): void
{
    $withSecret = $computer->withSecrets(['TOKEN' => $secret]);
    $bash = collect($withSecret->tools())->first(fn ($tool): bool => $tool->name() === 'bash');

    expect($withSecret->exec('echo "len=${#TOKEN}"; cat; echo stdin-done')->stdout)->toBe('len='.strlen($secret)."\nstdin-done\n")
        ->and((string) $bash->handle(new Request(['command' => 'echo "token=$TOKEN"'])))->toContain('token=[redacted]')->not->toContain($secret);
}
