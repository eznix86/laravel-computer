<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Drivers\SpritesComputer;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Tests\Fixtures\FakeMachine;
use Eznix86\Computer\Tests\Fixtures\FakeSpritesApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

function sprites(array $config = [], string $name = 'team-1'): SpritesComputer
{
    return new SpritesComputer($config + ['token' => 'sprites_secret', 'timeout' => 30], 'sprites', $name);
}

beforeEach(function (): void {
    Sleep::fake(syncWithCarbon: true);
    $this->api = FakeSpritesApi::install();
});

it('creates the sprite when it does not exist', function (): void {
    sprites()->exec('ls');

    expect(array_keys($this->api->sprites))->toBe(['computer-sprites-team-1'])
        ->and($this->api->sprites['computer-sprites-team-1']['runtime'])->toBeNull();
});

it('sends the runtime when one is configured', function (): void {
    sprites(['runtime' => 'dev'])->exec('ls');

    expect($this->api->sprites['computer-sprites-team-1']['runtime'])->toBe('dev');
});

it('rejects a runtime the API does not know', function (): void {
    sprites(['runtime' => 'huge']);
})->throws(ComputerException::class, 'runtime must be one of');

it('finds an existing sprite by name instead of creating one', function (): void {
    $this->api->addSprite('computer-sprites-team-1', ['status' => 'cold']);

    sprites()->exec('ls');

    expect($this->api->sprites)->toHaveCount(1)
        ->and($this->api->calls)->not->toContain('POST /v1/sprites');
});

it('survives a create that answers 409 because the sprite appeared meanwhile', function (): void {
    $this->api->addSprite('computer-sprites-team-1');
    $hidden = true;
    $this->api->intercept = function (Request $request) use (&$hidden) {
        if ($hidden && $request->method() === 'GET' && str_ends_with($request->url(), 'team-1')) {
            $hidden = false;

            return Http::response(['error' => 'sprite not found'], 404);
        }
    };

    expect(sprites()->exec('true')->exitCode)->toBe(0)
        ->and($this->api->sprites)->toHaveCount(1);
});

it('sends the bearer token and uses the configured url', function (): void {
    sprites(['url' => 'https://sprites.example.test/'])->exec('ls');

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://sprites.example.test/v1/sprites') && $request->hasHeader('Authorization', 'Bearer sprites_secret'));
});

it('runs a command and returns its stdout, stderr and exit code', function (): void {
    $this->api->machine->respond('make', stdout: "built\n", stderr: "warn\n", exitCode: 3);

    $result = sprites()->exec('make');

    expect($result->stdout)->toBe("built\n")
        ->and($result->stderr)->toBe("warn\n")
        ->and($result->exitCode)->toBe(3)
        ->and($result->timedOut)->toBeFalse();
});

it('sends the script on stdin through a private file and never in the query', function (): void {
    $computer = sprites()->withSecrets(['TOKEN' => 'ghp_sprites_secret']);

    $computer->exec('true');

    $writes = array_filter($this->api->calls, fn (string $call): bool => $call === 'PUT /v1/sprites/computer-sprites-team-1/fs/write');

    expect($writes)->toHaveCount(1)
        ->and($this->api->modes)->toBe(['0600']);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/exec') && ! str_contains($request->url(), 'ghp_sprites_secret'));
});

it('passes the exec timeout to the sprite and takes the default from the config', function (): void {
    $computer = sprites();

    $computer->exec('true');
    $computer->exec('true', new ExecOptions(timeout: 7));

    expect($this->api->timeouts)->toBe([30, 7]);
});

it('runs commands in the cwd under the root and with the env given', function (): void {
    sprites()->exec('pwd', new ExecOptions(cwd: 'src', env: ['X' => 'a b']));

    $script = end($this->api->machine->scripts);

    expect($script)->toStartWith("cd '/home/sprite/src' || exit 1\nexport X='a b'\n");
});

it('uses the configured root', function (): void {
    $api = FakeSpritesApi::install(new FakeMachine('/srv/work'));

    sprites(['root' => '/srv/work'])->exec('pwd');

    expect(end($api->machine->scripts))->toStartWith("cd '/srv/work' || exit 1");
});

it('reports a command killed at its timeout as timed out', function (): void {
    $this->api->machine->respond('sleep 999', timedOut: true);

    $result = sprites()->exec('sleep 999', new ExecOptions(timeout: 2));

    expect($result->timedOut)->toBeTrue()->and($result->exitCode)->toBe(124);
});

it('reports a dropped exec connection as a timeout and still removes the temporary files', function (): void {
    $this->api->execConnectionDrops = true;

    expect(sprites()->exec('sleep 999')->timedOut)->toBeTrue()
        ->and(array_filter(array_keys($this->api->machine->files), fn (string $path): bool => str_starts_with($path, '/tmp/.computer-')))->toBeEmpty();
});

it('removes the temporary files after every command', function (): void {
    sprites()->exec('true');

    expect(array_filter(array_keys($this->api->machine->files), fn (string $path): bool => str_starts_with($path, '/tmp/.computer-')))->toBeEmpty();
});

it('fails when the sprite does not report an exit code', function (): void {
    $this->api->intercept = fn (Request $request) => str_contains($request->url(), '/exec') ? Http::response('', 200) : null;

    sprites()->exec('true');
})->throws(ComputerUnavailable::class, 'did not report an exit code');

it('writes and reads binary files unchanged', function (): void {
    $binary = random_bytes(5000)."\0\x01\x02\x03";
    $computer = sprites();

    $computer->write('bin/blob', $binary);

    expect($computer->read('bin/blob'))->toBe($binary)
        ->and($this->api->machine->files['/home/sprite/bin/blob'])->toBe($binary);
});

it('lists, checks and deletes files', function (): void {
    $computer = sprites();
    $computer->write('src/a.txt', 'abc');
    $computer->write('b.txt', 'b');

    $entries = array_map(fn (FileEntry $entry): array => [$entry->path, $entry->type, $entry->size], $computer->list());

    expect($entries)->toBe([['src', 'directory', null], ['b.txt', 'file', 1]])
        ->and(array_map(fn (FileEntry $entry): string => $entry->path, $computer->list('src')))->toBe(['src/a.txt'])
        ->and($computer->exists('src/a.txt'))->toBeTrue()
        ->and($computer->exists('src'))->toBeTrue()
        ->and($computer->exists('.'))->toBeTrue()
        ->and($computer->exists('nope.txt'))->toBeFalse();

    $computer->delete('src');

    expect($computer->exists('src/a.txt'))->toBeFalse()
        ->and($computer->exists('src'))->toBeFalse();
});

it('lists an empty directory as no entries', function (): void {
    expect(sprites()->list())->toBeEmpty();
});

it('fails to read a missing file and to list a missing directory', function (): void {
    $computer = sprites();

    expect(fn (): string => $computer->read('nope.txt'))->toThrow(ComputerException::class, 'File [nope.txt] does not exist.')
        ->and(fn (): array => $computer->list('nope'))->toThrow(ComputerException::class, 'Directory [nope] does not exist.');
});

it('rejects a write the sprite stored with a different size', function (): void {
    $this->api->intercept = fn (Request $request) => $request->method() === 'PUT' ? Http::response(['path' => 'x', 'size' => 1, 'mode' => '644']) : null;

    sprites()->write('a.txt', 'abc');
})->throws(ComputerException::class, 'size on the sprite does not match');

it('maps the sprite state to the package status', function (string $state, Status $status): void {
    $this->api->addSprite('computer-sprites-team-1', ['status' => $state]);

    expect(sprites()->status())->toBe($status);
})->with([
    ['running', Status::Running],
    ['warm', Status::Running],
    ['cold', Status::Running],
    ['suspended', Status::Suspended],
    ['error', Status::Stopped],
    ['deleting', Status::Missing],
]);

it('reports a missing sprite', function (): void {
    expect(sprites()->status())->toBe(Status::Missing);
});

it('sends nothing on stop and keeps the sprite for the next request', function (): void {
    $computer = sprites();
    $computer->start();

    $this->api->calls = [];

    $computer->stop();

    expect($this->api->calls)->toBe(['GET /v1/sprites/computer-sprites-team-1'])
        ->and($this->api->sprites)->toHaveCount(1);
});

it('does not create a second sprite on start after a stop', function (): void {
    $computer = sprites();
    $computer->write('a.txt', 'kept');

    $computer->stop();
    $computer->start();

    expect($this->api->sprites)->toHaveCount(1)
        ->and($computer->read('a.txt'))->toBe('kept');
});

it('wakes a suspended sprite on start with a cheap request', function (): void {
    $this->api->addSprite('computer-sprites-team-1', ['status' => 'suspended']);

    sprites()->start();

    expect($this->api->sprites['computer-sprites-team-1']['status'])->toBe('running');
});

it('refuses to start a sprite in an error state and says so', function (): void {
    $this->api->addSprite('computer-sprites-team-1', ['status' => 'error']);

    sprites()->start();
})->throws(ComputerUnavailable::class, 'is in an error state');

it('deletes the sprite on destroy', function (): void {
    $computer = sprites();
    $computer->start();

    $computer->destroy();

    expect($this->api->sprites)->toBe([])
        ->and($computer->status())->toBe(Status::Missing);
});

it('waits until the sprite is gone after a delete', function (): void {
    $computer = sprites();
    $computer->start();

    $this->api->lingerPolls = 3;

    $computer->destroy();

    expect($this->api->sprites)->toBe([]);

    Sleep::assertSleptTimes(3);
});

it('does nothing on destroy when the sprite is already gone', function (): void {
    sprites()->destroy();

    expect($this->api->calls)->not->toContain('DELETE /v1/sprites/computer-sprites-team-1');
});

it('passes the doctor check when the token is accepted', function (): void {
    expect(sprites()->diagnose())->toEqual([Check::pass('sprites api', 'token accepted')]);
});

it('fails the doctor check when the token is refused, without printing the token', function (): void {
    $checks = sprites(['token' => 'wrong_token_value'])->diagnose();

    expect($checks)->toHaveCount(1)
        ->and($checks[0]->label)->toBe('sprites api')
        ->and($checks[0]->passed)->toBeFalse()
        ->and($checks[0]->detail)->toContain('401')->not->toContain('wrong_token_value');
});

it('fails the doctor check when the API is unreachable', function (): void {
    $this->api->intercept = fn () => Http::failedConnection('no route');

    $checks = sprites()->diagnose();

    expect($checks[0]->passed)->toBeFalse()->and($checks[0]->detail)->toContain('Could not reach');
});

it('requires a token', function (): void {
    new SpritesComputer([], 'sprites', null);
})->throws(ComputerException::class, "needs a 'token'");

it('surfaces API errors without the token', function (): void {
    $this->api->failWith = 500;

    try {
        sprites()->exec('ls');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())->toContain('Sprites get sprite failed (500)')->not->toContain('sprites_secret');

        return;
    }

    $this->fail('No exception was thrown.');
});

it('does not leak the token when the token is refused', function (): void {
    try {
        sprites(['token' => 'wrong_token_value'])->exec('ls');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())->toContain('(401)')->not->toContain('wrong_token_value');

        return;
    }

    $this->fail('No exception was thrown.');
});

it('redacts the API token and secrets and truncates long HTTP error bodies', function (): void {
    $this->api->failWith = 500;
    $this->api->failBody = 'boom sprites_secret ghp_sprites_secret '.str_repeat('x', 800);

    try {
        sprites()->withSecrets(['TOKEN' => 'ghp_sprites_secret'])->exec('ls');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())
            ->toContain('Sprites get sprite failed (500): boom [redacted] [redacted] ')
            ->not->toContain('sprites_secret')
            ->not->toContain('ghp_sprites_secret')
            ->and(strlen($computerUnavailable->getMessage()))->toBeLessThan(600);

        return;
    }

    $this->fail('No exception was thrown.');
});

it('throws ComputerUnavailable on non-timeout network failures during exec', function (): void {
    $computer = sprites();
    $computer->start();

    $this->api->execConnectionError = 'cURL error 35: SSL connect error sprites_secret';

    try {
        $computer->exec('ls');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())
            ->toContain('Sprites exec failed:')
            ->toContain('SSL connect error')
            ->not->toContain('sprites_secret');

        return;
    }

    $this->fail('No exception was thrown.');
});

it('reports cURL error 28 during exec as a timeout', function (): void {
    $computer = sprites();
    $computer->start();

    $this->api->execConnectionError = 'cURL error 28: Operation timed out after 45000 milliseconds';

    $result = $computer->exec('sleep 999');

    expect($result->timedOut)->toBeTrue()->and($result->exitCode)->toBe(124);
});

it('ignores 404 when deleting a path that does not exist', function (): void {
    $computer = sprites();
    $computer->start();

    $this->api->intercept = fn (Request $request) => $request->method() === 'DELETE' && str_contains($request->url(), '/fs/delete')
        ? Http::response(['error' => 'not found'], 404)
        : null;

    $computer->delete('missing.txt');

    expect($this->api->sprites)->toHaveCount(1);
});
