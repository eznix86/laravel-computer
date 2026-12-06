<?php

namespace Eznix86\Computer\Support;

use Eznix86\Computer\Exceptions\InvalidPath;

final class PathGuard
{
    /**
     * @param  list<string>  $reserved
     */
    public static function relative(string $path, array $reserved = []): string
    {
        throw_if(str_contains($path, "\0"), InvalidPath::class, 'Paths cannot contain NUL bytes.');

        $segments = [];

        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw_if($segments === [], InvalidPath::class, "Path [{$path}] is outside the computer's root.");

                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        throw_if($segments !== [] && in_array($segments[0], $reserved, true), InvalidPath::class, "Path [{$path}] is reserved.");

        return $segments === [] ? '.' : implode('/', $segments);
    }

    /**
     * @param  list<string>  $reserved
     */
    public static function file(string $path, array $reserved = []): string
    {
        $relative = self::relative($path, $reserved);

        throw_if($relative === '.', InvalidPath::class, "Path [{$path}] is the computer's root, not a file.");

        return $relative;
    }

    public static function join(string $root, string $relative): string
    {
        $root = $root === '/' ? '' : rtrim($root, '/');

        return $relative === '.' ? ($root === '' ? '/' : $root) : "{$root}/{$relative}";
    }

    public static function within(string $root, string $path): bool
    {
        $root = rtrim($root, '/');

        return $path === $root || str_starts_with($path, $root.'/') || $root === '';
    }
}
