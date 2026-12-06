<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Drivers\SpritesComputer;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    requiresEnv('COMPUTER_TEST_SPRITES_TOKEN');

    $this->sprites = fn (string $name): SpritesComputer => new SpritesComputer([
        'token' => getenv('COMPUTER_TEST_SPRITES_TOKEN'),
        'timeout' => 30,
    ], 'it', $name.'-'.bin2hex(random_bytes(3)));
});

it('creates a sprite, runs commands, moves files and keeps them after a stop and start', function (): void {
    withComputer(($this->sprites)('basic'), function ($computer): void {
        $result = $computer->exec('pwd; echo "$X"; echo err >&2; cat; exit 3', new ExecOptions(env: ['X' => 'y']));

        expect($result->stdout)->toBe("/home/sprite\ny\n")
            ->and($result->stderr)->toBe("err\n")
            ->and($result->exitCode)->toBe(3);

        $binary = random_bytes(200_000);
        $computer->write('src/a.txt', 'hello');
        $computer->write('bin/blob', $binary);

        expect($computer->read('bin/blob'))->toBe($binary)
            ->and($computer->exec('cat a.txt', new ExecOptions(cwd: 'src'))->stdout)->toBe('hello')
            ->and($computer->exists('src/a.txt'))->toBeTrue()
            ->and(array_map(fn (FileEntry $e): string => $e->path, $computer->list()))->toContain('bin', 'src');

        $computer->stop();
        $computer->start();

        expect($computer->status())->toBe(Status::Running)
            ->and($computer->read('src/a.txt'))->toBe('hello')
            ->and($computer->read('bin/blob'))->toBe($binary)
            ->and(Http::withToken((string) getenv('COMPUTER_TEST_SPRITES_TOKEN'))->get('https://api.sprites.dev/v1/sprites/'.$computer->spriteName().'/fs/list', ['path' => '/tmp'])->collect('entries')->pluck('name')->filter(fn (string $name): bool => str_starts_with($name, '.computer-'))->all())->toBeEmpty();
    });
});

it('returns output bytes the exec stream framing would confuse', function (): void {
    withComputer(($this->sprites)('bytes'), function ($computer): void {
        $result = $computer->exec('printf "\001\002\003\000x"; printf "\003" >&2');

        expect($result->stdout)->toBe("\x01\x02\x03\0x")->and($result->stderr)->toBe("\x03");
    });
});

it('reports a command that runs past its timeout after a normal command succeeded', function (): void {
    withComputer(($this->sprites)('timeout'), fn ($computer) => expectRealTimeout($computer));
});

it('gives secrets to the command on stdin and redacts them from the tools', function (): void {
    withComputer(($this->sprites)('secret'), fn ($computer) => expectSecretsRedacted($computer, 'ghp_sprites_integration'));
});
