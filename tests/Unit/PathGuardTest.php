<?php

declare(strict_types=1);

use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Support\PathGuard;

it('treats absolute paths as relative to the root', function (string $path, string $expected): void {
    expect(PathGuard::relative($path))->toBe($expected);
})->with([
    ['/src/a.php', 'src/a.php'],
    ['src/a.php', 'src/a.php'],
    ['./src//b/../a.php', 'src/a.php'],
    ['/', '.'],
    ['', '.'],
    ['a/..', '.'],
]);

it('rejects paths that leave the root', function (string $path): void {
    PathGuard::relative($path);
})->throws(InvalidPath::class)->with(['../etc/passwd', '/../x', 'a/../../b', "a\0b"]);

it('rejects reserved top-level names but not nested ones', function (): void {
    expect(PathGuard::relative('src/.computer/x', ['.computer']))->toBe('src/.computer/x')
        ->and(fn (): string => PathGuard::relative('/.computer/run.sh', ['.computer']))->toThrow(InvalidPath::class);
});

it('refuses the root where a file is required', function (): void {
    PathGuard::file('/');
})->throws(InvalidPath::class);

it('joins roots without doubling slashes', function (): void {
    expect(PathGuard::join('/workspace/', 'a/b'))->toBe('/workspace/a/b')
        ->and(PathGuard::join('/workspace', '.'))->toBe('/workspace')
        ->and(PathGuard::join('/', 'a'))->toBe('/a');
});

it('does not treat a sibling with the same prefix as inside the root', function (): void {
    expect(PathGuard::within('/srv/a', '/srv/a/b'))->toBeTrue()
        ->and(PathGuard::within('/srv/a', '/srv/ab'))->toBeFalse();
});
