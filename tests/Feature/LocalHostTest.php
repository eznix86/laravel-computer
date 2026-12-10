<?php

use Eznix86\Computer\Hosts\LocalHost;

it('runs argv without a shell and separates the streams', function (): void {
    $result = (new LocalHost)->run(['php', '-r', 'fwrite(STDOUT, "o"); fwrite(STDERR, "e"); exit(4);']);

    expect($result->stdout)->toBe('o')
        ->and($result->stderr)->toBe('e')
        ->and($result->exitCode)->toBe(4);
});

it('passes input and reports timeouts', function (): void {
    $host = new LocalHost;

    expect($host->run(['php', '-r', 'echo strtoupper(stream_get_contents(STDIN));'], 'abc')->stdout)->toBe('ABC')
        ->and($host->run(['php', '-r', 'sleep(5);'], timeout: 1)->timedOut)->toBeTrue();
});

it('manages files and directories', function (): void {
    $host = new LocalHost;
    $root = $this->scratch.'/host';

    $host->put("{$root}/a/b.txt", 'hello');

    expect($host->get("{$root}/a/b.txt"))->toBe('hello')
        ->and($host->list($root)[0]->isDirectory())->toBeTrue()
        ->and($host->list("{$root}/a")[0]->size)->toBe(5)
        ->and($host->realpath("{$root}/a/../a/b.txt"))->toBe(realpath("{$root}/a/b.txt"))
        ->and($host->realpath("{$root}/missing"))->toBeNull();

    $host->delete("{$root}/a");

    expect($host->exists("{$root}/a"))->toBeFalse();
});

it('detects valid and dangling symlinks with isLink', function (): void {
    $host = new LocalHost;
    $root = $this->scratch.'/links';
    $host->put("{$root}/target.txt", 'ok');

    symlink("{$root}/target.txt", "{$root}/valid");
    symlink("{$root}/missing.txt", "{$root}/dangling");

    expect($host->isLink("{$root}/valid"))->toBeTrue()
        ->and($host->isLink("{$root}/dangling"))->toBeTrue()
        ->and($host->isLink("{$root}/target.txt"))->toBeFalse()
        ->and($host->isLink("{$root}/nope"))->toBeFalse();
});
