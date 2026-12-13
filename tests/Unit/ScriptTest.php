<?php

use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Support\Script;

it('builds an sh argv with the script as the command and sh as $0', function (): void {
    $argv = Script::argv('size', '/tmp/a', 3);

    expect($argv)->toBe(['sh', '-c', Script::contents('size'), 'sh', '/tmp/a', '3'])
        ->and($argv[2])->toContain('wc -c');
});

it('refuses a script that does not exist', function (string $name): void {
    Script::argv($name);
})->with(['missing', '../composer', ''])->throws(ComputerException::class);

it('has a script file for every name the package asks for', function (): void {
    $files = array_map(fn (string $path): string => basename($path, '.sh'), glob(__DIR__.'/../../resources/scripts/*.sh'));
    $used = collect(glob(__DIR__.'/../../src/{,*/,*/*/}*.php', GLOB_BRACE))
        ->flatMap(fn (string $file): array => preg_match_all("/Script::(?:argv|contents)\\('([a-z-]+)'/", (string) file_get_contents($file), $matches) ? $matches[1] : [])
        ->unique()
        ->sort()
        ->values()
        ->all();

    sort($files);

    expect($used)->toBe($files);
});
