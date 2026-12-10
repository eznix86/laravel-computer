<?php

declare(strict_types=1);

namespace Eznix86\Computer\Support;

use Eznix86\Computer\Exceptions\ComputerException;

final class Shell
{
    public const string FROM_STDIN = 'eval "$(cat)"';

    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * @param  list<string>  $argv
     */
    public static function join(array $argv): string
    {
        return implode(' ', array_map(self::quote(...), $argv));
    }

    /**
     * @param  array<string, string>  $env
     */
    public static function exports(array $env): string
    {
        $lines = [];

        foreach ($env as $key => $value) {
            throw_unless(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key), ComputerException::class, "Environment variable name [{$key}] is not valid.");

            $lines[] = "export {$key}=".self::quote((string) $value);
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, string>  $env
     */
    public static function script(string $directory, array $env, string $command): string
    {
        $exports = self::exports($env);

        return 'cd '.self::quote($directory).' || exit 1'."\n"
            .($exports === '' ? '' : $exports."\n")
            .$command;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function view(string $name, array $data = []): string
    {
        /** @var view-string $view */
        $view = "computer::scripts.{$name}";

        return view($view, $data)->render();
    }
}
