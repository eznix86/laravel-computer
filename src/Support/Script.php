<?php

declare(strict_types=1);

namespace Eznix86\Computer\Support;

use Eznix86\Computer\Exceptions\ComputerException;

final class Script
{
    /**
     * @var array<string, string>
     */
    private static array $contents = [];

    /**
     * @return list<string>
     */
    public static function argv(string $name, string|int ...$arguments): array
    {
        return ['sh', '-c', self::contents($name), 'sh', ...array_map(strval(...), $arguments)];
    }

    public static function contents(string $name): string
    {
        return self::$contents[$name] ??= self::load($name);
    }

    private static function load(string $name): string
    {
        $path = __DIR__."/../../resources/scripts/{$name}.sh";

        throw_unless(preg_match('/^[a-z-]+$/', $name) === 1 && is_file($path), ComputerException::class, "Script [{$name}] does not exist.");

        return rtrim((string) file_get_contents($path), "\n");
    }
}
