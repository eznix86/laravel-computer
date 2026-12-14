<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Drivers\DaytonaComputer;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Tests\Fixtures\FakeDaytonaApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

function daytona(array $config = [], string $name = 'team-1'): DaytonaComputer
{
    return new DaytonaComputer($config + ['key' => 'dtn_secret_key', 'timeout' => 30], 'daytona', $name);
}

beforeEach(function (): void {
    Sleep::fake();
    $this->daytona = FakeDaytonaApi::install();
});

it('creates a sandbox with its name, labels and resources, then waits until it started', function (): void {
    $computer = daytona(['snapshot' => 'base', 'target' => 'eu', 'cpu' => 2, 'memory' => 4, 'disk' => 10, 'auto_stop' => 15]);

    $computer->exec('ls');

    $sandbox = array_values($this->daytona->sandboxes)[0];

    expect($sandbox)->toMatchArray([
        'name' => 'computer-daytona-team-1',
        'labels' => ['computer_key' => 'daytona', 'computer_name' => 'team-1'],
        'snapshot' => 'base',
        'target' => 'eu',
        'cpu' => 2,
        'memory' => 4,
        'disk' => 10,
        'autoStopInterval' => 15,
        'state' => 'started',
    ])->and($sandbox)->not->toHaveKey('buildInfo');
});

it('builds the sandbox from an image through a one line Dockerfile', function (): void {
    daytona(['image' => 'ubuntu:26.04'])->exec('ls');

    $sandbox = array_values($this->daytona->sandboxes)[0];

    expect($sandbox['buildInfo'])->toBe(['dockerfileContent' => 'FROM ubuntu:26.04'])
        ->and($sandbox)->not->toHaveKey('snapshot')
        ->and($sandbox)->not->toHaveKey('cpu');
});

it('creates the root folder after the sandbox started', function (): void {
    daytona(['root' => '/srv/work/'])->exec('ls');

    expect($this->daytona->directories)->toHaveKey('/srv/work');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/files/folder') && str_contains($request->url(), 'mode=0755'));
});

it('finds an existing sandbox by name instead of creating one', function (): void {
    $id = $this->daytona->addSandbox(['name' => 'computer-daytona-team-1', 'state' => 'stopped']);

    daytona()->exec('ls');

    expect($this->daytona->sandboxes)->toHaveCount(1)
        ->and($this->daytona->sandboxes[$id]['state'])->toBe('started')
        ->and($this->daytona->calls)->not->toContain('POST /api/sandbox');
});

it('sends the API key as a bearer token to the default API and to the toolbox', function (): void {
    daytona()->exec('ls');

    $urls = array_column($this->daytona->headers, 'url');
    $sandboxId = array_key_first($this->daytona->sandboxes);

    expect(array_unique(array_column($this->daytona->headers, 'Authorization')))->toBe(['Bearer dtn_secret_key'])
        ->and($urls[0])->toStartWith('https://app.daytona.io/api/sandbox/computer-daytona-team-1')
        ->and(collect($urls)->contains("https://proxy.daytona.test/toolbox/{$sandboxId}/process/session"))->toBeTrue();
});

it('uses the configured API url', function (): void {
    $this->daytona->prefix = '/v2';

    $check = daytona(['url' => 'https://daytona.internal/v2/'])->diagnose()[0];

    expect($check->passed)->toBeTrue()
        ->and($this->daytona->headers[0]['url'])->toStartWith('https://daytona.internal/v2/sandbox');
});

it('waits while the sandbox is still starting', function (): void {
    $this->daytona->pollsBeforeSettled = 3;

    daytona()->exec('ls');

    Sleep::assertSleptTimes(3);

    expect(array_values($this->daytona->sandboxes)[0]['state'])->toBe('started');
});

it('fails when the sandbox never leaves its pending state', function (): void {
    $this->daytona->neverSettles = true;

    daytona()->exec('ls');
})->throws(ComputerUnavailable::class, 'did not reach state [started] in time');

it('reports the reason when the sandbox ends in an error state', function (): void {
    $this->daytona->addSandbox(['name' => 'computer-daytona-team-1', 'state' => 'stopped', 'errorReason' => 'runner lost']);
    $this->daytona->startOutcome = 'error';

    daytona()->start();
})->throws(ComputerUnavailable::class, 'runner lost');

it('runs the command in a session started async and removes the session afterwards', function (): void {
    $this->daytona->respond('uname', "Linux\n");

    $result = daytona()->exec('uname');

    expect($result->stdout)->toBe("Linux\n")
        ->and($result->exitCode)->toBe(0)
        ->and($this->daytona->executions[0]['async'])->toBeTrue()
        ->and($this->daytona->sessions)->toBe([])
        ->and($this->daytona->deletedSessions)->toHaveCount(1);
});

it('keeps standard output and standard error apart', function (): void {
    $this->daytona->respond('noisy', "out\n", 0, "err\n");

    $result = daytona()->exec('noisy');

    expect($result->stdout)->toBe("out\n")->and($result->stderr)->toBe("err\n");
});

it('returns the exit code of a failing command', function (): void {
    $this->daytona->respond('false', 'oops', 3);

    $result = daytona()->exec('false');

    expect($result->exitCode)->toBe(3)->and($result->failed())->toBeTrue();
});

it('returns exactly what the command wrote, with and without a final newline', function (string $script, string $written, string $stdout): void {
    $this->daytona->respond($script, $written);

    $result = daytona()->exec($script);

    expect($result->stdout)->toBe($stdout)->and($result->stderr)->toBeEmpty();
})->with([
    'no newline' => ['printf hello', 'hello', 'hello'],
    'one newline' => ['echo hello', "hello\n", "hello\n"],
    'two newlines' => ['printf two', "a\n\n", "a\n\n"],
    'no output' => ['true', '', ''],
]);

it('returns standard error exactly as written too', function (): void {
    $this->daytona->respond('warn', '', 0, 'bad');

    $result = daytona()->exec('warn');

    expect($result->stdout)->toBeEmpty()->and($result->stderr)->toBe('bad');
});

it('keeps the exit code of the command after the framing', function (): void {
    $this->daytona->respond('fail', 'x', 7);

    expect(daytona()->exec('fail')->exitCode)->toBe(7);
});

it('saves the exit code, ends both streams with a newline and restores the code', function (): void {
    daytona()->exec('true');

    expect($this->daytona->executions[0]['command'])->toEndWith("; code=\$?; printf '\\n'; printf '\\n' >&2; (exit \$code)");
});

it('fails when Daytona returns logs without separate streams', function (): void {
    $this->daytona->plainLogs = true;

    daytona()->exec('old');
})->throws(ComputerUnavailable::class, 'without separate streams');

it('puts the script with its cwd and quoted env on stdin, never in the command line', function (): void {
    daytona()->exec('echo "$X"', new ExecOptions(cwd: 'my dir', env: ['X' => "it's"]));

    $execution = $this->daytona->executions[0];

    expect($execution['stdin'])->toContain("cd '/home/daytona/workspace/my dir' || exit 1")
        ->and($execution['stdin'])->toContain("export X='it'\\''s'")
        ->and($execution['command'])->not->toContain('my dir')
        ->and($execution['command'])->not->toContain("it's");
});

it('rejects an env name that is not a valid shell identifier', function (): void {
    daytona()->exec('true', new ExecOptions(env: ['BAD NAME' => 'x']));
})->throws(ComputerException::class, 'Environment variable name [BAD NAME] is not valid.');

it('rejects a working directory outside the root', function (): void {
    daytona()->exec('ls', new ExecOptions(cwd: '../etc'));
})->throws(InvalidPath::class);

it('uploads stdin into a 0700 folder created first and removes the folder after the command', function (): void {
    daytona()->exec('true');

    $path = $this->daytona->executions[0]['stdinPath'];
    $folder = dirname((string) $path);

    expect($folder)->toStartWith('/tmp/.computer-stdin-')
        ->and($this->daytona->modes[$folder])->toBe('0700')
        ->and($this->daytona->uploadedTo)->toBe([$path])
        ->and($this->daytona->files)->not->toHaveKey($path)
        ->and($this->daytona->directories)->not->toHaveKey($folder);
});

it('sends the SDK version header so the logs come back as separate streams', function (): void {
    daytona()->exec('true');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/logs') && $request->hasHeader('X-Daytona-SDK-Version', DaytonaComputer::SDK_VERSION));
});

it('defaults the root to a folder the sandbox user can create', function (): void {
    expect(daytona()->commandRoot())->toBe('/home/daytona/workspace')
        ->and(daytona(['root' => '/data/'])->commandRoot())->toBe('/data');
});

it('removes the temp file and the session when the command cannot start', function (): void {
    $computer = daytona();
    $computer->start();

    $this->daytona->failExec = true;

    expect(fn (): ExecResult => $computer->exec('true'))->toThrow(ComputerUnavailable::class, 'Daytona exec failed (500)')
        ->and(array_filter(array_keys($this->daytona->files), fn (string $path): bool => str_starts_with($path, '/tmp/.computer-stdin-')))->toBeEmpty()
        ->and($this->daytona->deletedSessions)->toHaveCount(1);
});

it('reports a command that outlives its timeout as a timeout and deletes its session', function (): void {
    $this->daytona->hang('sleep 999');

    $result = daytona()->exec('sleep 999', new ExecOptions(timeout: 2));

    expect($result->timedOut)->toBeTrue()
        ->and($result->exitCode)->toBe(124)
        ->and($this->daytona->deletedSessions)->toHaveCount(1)
        ->and($this->daytona->sessions)->toBe([])
        ->and($this->daytona->files)->not->toHaveKey($this->daytona->executions[0]['stdinPath']);
});

it('polls every quarter second until the timeout', function (): void {
    $this->daytona->hang('sleep 999');

    daytona()->exec('sleep 999', new ExecOptions(timeout: 2));

    Sleep::assertSleptTimes(8);
});

it('reports a dropped exec connection as a timeout', function (): void {
    $computer = daytona();
    $computer->start();

    $this->daytona->execConnectionDrops = true;

    expect($computer->exec('sleep 999')->timedOut)->toBeTrue();
});

it('sends secrets on stdin and never in the command or the request fields', function (): void {
    daytona()->withSecrets(['TOKEN' => 'ghp_daytona_secret'])->exec('echo ok');

    $execution = $this->daytona->executions[0];

    expect($execution['stdin'])->toContain('ghp_daytona_secret')
        ->and($execution['command'])->not->toContain('ghp_daytona_secret');
});

it('keeps the API key and the secrets out of exception messages', function (): void {
    $this->daytona->failWith = 500;
    $this->daytona->failBody = 'boom dtn_secret_key ghp_daytona_secret';

    try {
        daytona()->withSecrets(['TOKEN' => 'ghp_daytona_secret'])->exec('true');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())->toContain('boom [redacted] [redacted]')
            ->not->toContain('dtn_secret_key')
            ->not->toContain('ghp_daytona_secret');

        return;
    }

    $this->fail('No exception was thrown.');
});

it('writes and reads binary files unchanged', function (): void {
    $computer = daytona();
    $binary = random_bytes(5000)."\0\xff\r\n";

    $computer->write('bin/blob', $binary);
    $computer->write('src/a.txt', 'hello');

    expect($computer->read('bin/blob'))->toBe($binary)
        ->and($this->daytona->files['/home/daytona/workspace/bin/blob'])->toBe($binary)
        ->and($computer->read('src/a.txt'))->toBe('hello');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/files/upload-v2?path=%2Fhome%2Fdaytona%2Fworkspace%2Fsrc%2Fa.txt'));
});

it('lists, checks and deletes paths', function (): void {
    $computer = daytona();
    $computer->write('src/a.txt', 'abc');
    $computer->write('b.txt', 'de');

    $entries = collect($computer->list())->mapWithKeys(fn (FileEntry $entry): array => [$entry->path => [$entry->type, $entry->size]]);

    expect($entries->all())->toBe(['src' => [FileEntry::DIRECTORY, null], 'b.txt' => [FileEntry::FILE, 2]])
        ->and(array_map(fn (FileEntry $entry): string => $entry->path, $computer->list('src')))->toBe(['src/a.txt'])
        ->and($computer->exists('src/a.txt'))->toBeTrue()
        ->and($computer->exists('nope'))->toBeFalse();

    $computer->delete('src');
    $computer->delete('src');

    expect($computer->exists('src/a.txt'))->toBeFalse();
});

it('fails to read a file or list a directory that does not exist', function (): void {
    $computer = daytona();

    expect(fn (): string => $computer->read('nope.txt'))->toThrow(ComputerException::class, 'File [nope.txt] does not exist.')
        ->and(fn (): array => $computer->list('nope'))->toThrow(ComputerException::class, 'Directory [nope] does not exist.');
});

it('fails with the status when a write is refused', function (): void {
    $computer = daytona();
    $computer->exec('true');

    $this->daytona->failToolboxWith = 403;

    $computer->write('a.txt', 'x');
})->throws(ComputerException::class, 'Could not write [a.txt]: Daytona answered 403.');

it('surfaces toolbox errors on read and delete', function (): void {
    $computer = daytona();
    $computer->exec('true');

    $this->daytona->failToolboxWith = 500;

    expect(fn (): string => $computer->read('a'))->toThrow(ComputerUnavailable::class, 'Daytona read file failed (500)')
        ->and(fn () => $computer->delete('a'))->toThrow(ComputerUnavailable::class, 'Daytona delete file failed (500)');
});

it('stops the sandbox, keeps its files and starts it again', function (): void {
    $computer = daytona();
    $computer->write('keep.txt', 'kept');

    $computer->stop();

    expect(array_values($this->daytona->sandboxes)[0]['state'])->toBe('stopped')
        ->and($computer->status())->toBe(Status::Stopped);

    $computer->start();

    expect($computer->status())->toBe(Status::Running)
        ->and($computer->read('keep.txt'))->toBe('kept');
});

it('boots a stopped sandbox again on the next command', function (): void {
    $computer = daytona();
    $computer->start();
    $computer->stop();

    $computer->exec('true');

    expect($computer->status())->toBe(Status::Running);
});

it('does not call stop on a sandbox that is not running', function (): void {
    $this->daytona->addSandbox(['name' => 'computer-daytona-team-1', 'state' => 'stopped']);

    daytona()->stop();

    expect($this->daytona->calls)->not->toContain('POST /api/sandbox/computer-daytona-team-1/stop');
});

it('waits for the sandbox to be stopped before stop returns', function (): void {
    $this->daytona->pollsBeforeSettled = 2;
    $computer = daytona();
    $computer->start();

    $computer->stop();

    expect(array_values($this->daytona->sandboxes)[0]['state'])->toBe('stopped');
});

it('maps Daytona states to package states', function (?string $state, Status $status): void {
    if ($state !== null) {
        $this->daytona->addSandbox(['name' => 'computer-daytona-team-1', 'state' => $state]);
    }

    expect(daytona()->status())->toBe($status);
})->with([
    [null, Status::Missing],
    ['destroyed', Status::Missing],
    ['destroying', Status::Missing],
    ['started', Status::Running],
    ['stopped', Status::Stopped],
    ['archived', Status::Stopped],
    ['error', Status::Stopped],
    ['build_failed', Status::Stopped],
    ['paused', Status::Suspended],
]);

it('waits for a pending state to settle before it reports the status', function (): void {
    $id = $this->daytona->addSandbox(['name' => 'computer-daytona-team-1', 'state' => 'starting']);
    $this->daytona->sandboxes[$id]['pending'] = ['started', 2];

    expect(daytona()->status())->toBe(Status::Running);
});

it('deletes the sandbox and waits until it is gone', function (): void {
    $this->daytona->pollsBeforeSettled = 2;
    $computer = daytona();
    $computer->start();

    $computer->destroy();

    expect(array_values($this->daytona->sandboxes)[0]['state'])->toBe('destroyed')
        ->and($this->daytona->calls)->toContain('DELETE /api/sandbox/computer-daytona-team-1')
        ->and($computer->status())->toBe(Status::Missing);
});

it('treats a sandbox that vanishes at once as deleted', function (): void {
    $computer = daytona();
    $computer->start();

    $computer->destroy();

    expect($this->daytona->sandboxes)->toBe([])
        ->and($computer->status())->toBe(Status::Missing);
});

it('does not call delete when the sandbox is already missing', function (): void {
    daytona()->destroy();

    expect($this->daytona->calls)->not->toContain('DELETE /api/sandbox/computer-daytona-team-1');
});

it('creates a new sandbox after destroy', function (): void {
    $computer = daytona();
    $computer->exec('true');
    $computer->destroy();

    $computer->exec('true');

    expect($this->daytona->sandboxes)->toHaveCount(1)->and($computer->status())->toBe(Status::Running);
});

it('passes the doctor check when the key is accepted', function (): void {
    expect(daytona()->diagnose())->toEqual([Check::pass('daytona api', 'https://app.daytona.io/api')]);
});

it('fails the doctor check when the key is refused', function (): void {
    $this->daytona->failWith = 401;

    expect(daytona()->diagnose())->toEqual([Check::fail('daytona api', "The Daytona API answered 401. Check 'key' and 'url'.")]);
});

it('fails the doctor check without leaking the key when the API cannot be reached', function (): void {
    $this->daytona->connectionFails = 'cURL error 6: Could not resolve host dtn_secret_key';

    $check = daytona()->diagnose()[0];

    expect($check->passed)->toBeFalse()
        ->and($check->detail)->toContain('Could not reach the Daytona API')
        ->not->toContain('dtn_secret_key');
});

it('requires a key', function (): void {
    new DaytonaComputer(['snapshot' => 'x'], 'daytona', null);
})->throws(ComputerException::class, "needs a 'key'");

it('rejects a snapshot and an image together', function (): void {
    daytona(['snapshot' => 'a', 'image' => 'b']);
})->throws(ComputerException::class, "'snapshot' or an 'image', not both");

it('surfaces a refused create', function (): void {
    $this->daytona->failCreate = true;

    daytona()->exec('ls');
})->throws(ComputerUnavailable::class, 'Daytona create sandbox failed (500)');

it('surfaces API errors', function (): void {
    $this->daytona->failWith = 401;

    daytona()->exec('ls');
})->throws(ComputerUnavailable::class, 'Daytona get sandbox failed (401)');

it('fails when the sandbox has no toolbox URL', function (): void {
    $this->daytona->addSandbox(['name' => 'computer-daytona-team-1', 'toolboxProxyUrl' => '']);

    daytona()->exec('ls');
})->throws(ComputerUnavailable::class, 'has no toolbox URL');

it('throws ComputerUnavailable on non-timeout network failures during exec', function (): void {
    $computer = daytona();
    $computer->start();

    $this->daytona->execConnectionError = 'cURL error 7: Failed to connect to proxy.daytona.test dtn_secret_key';

    try {
        $computer->exec('ls');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())
            ->toContain('Daytona exec failed:')
            ->toContain('Failed to connect')
            ->not->toContain('dtn_secret_key');

        return;
    }

    $this->fail('No exception was thrown.');
});

it('reports cURL error 28 during exec as a timeout', function (): void {
    $computer = daytona();
    $computer->start();

    $this->daytona->execConnectionError = 'cURL error 28: Operation timed out after 45001 milliseconds';

    $result = $computer->exec('sleep 999');

    expect($result->timedOut)->toBeTrue()->and($result->exitCode)->toBe(124);
});

it('does not mark the sandbox ready or re-enter boot when creating the root folder fails', function (): void {
    $this->daytona->failRootFolder = true;
    $computer = daytona();

    expect(fn () => $computer->start())->toThrow(ComputerUnavailable::class, 'Daytona create root folder failed (500)');

    $this->daytona->failRootFolder = false;
    $this->daytona->calls = [];

    $computer->exec('ls');

    expect($this->daytona->calls[0])->toBe('GET /api/sandbox/computer-daytona-team-1');
});

it('fails at once when polling a command returns a client error', function (): void {
    $computer = daytona();
    $computer->start();

    $this->daytona->failPollWith = 403;

    expect(fn (): ExecResult => $computer->exec('ls', new ExecOptions(timeout: 5)))
        ->toThrow(ComputerUnavailable::class, 'Daytona poll command failed (403)');

    Sleep::assertNeverSlept();
});

it('keeps polling through three server errors in a row', function (): void {
    $computer = daytona();
    $computer->start();

    $this->daytona->failPollWith = 503;
    $this->daytona->failPollTimes = 3;

    expect($computer->exec('ls', new ExecOptions(timeout: 5))->exitCode)->toBe(0);
});

it('fails on the fourth server error in a row while polling a command', function (): void {
    $computer = daytona();
    $computer->start();

    $this->daytona->failPollWith = 503;
    $this->daytona->failPollTimes = 4;

    expect(fn (): ExecResult => $computer->exec('ls', new ExecOptions(timeout: 5)))
        ->toThrow(ComputerUnavailable::class, 'Daytona poll command failed (503)');
});

it('preserves the original exec error when cleanup throws any Throwable', function (): void {
    $computer = daytona();
    $computer->start();

    $this->daytona->failExec = true;
    $this->daytona->intercept = function (Request $request): mixed {
        throw_if($request->method() === 'DELETE' && str_contains($request->url(), '/process/session/'), RuntimeException::class, 'cleanup exploded');

        return null;
    };

    expect(fn (): ExecResult => $computer->exec('true'))
        ->toThrow(ComputerUnavailable::class, 'Daytona exec failed (500)');
});
