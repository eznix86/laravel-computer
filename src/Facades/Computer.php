<?php

declare(strict_types=1);

namespace Eznix86\Computer\Facades;

use Eznix86\Computer\ComputerManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Eznix86\Computer\Contracts\Computer on(?string $computer = null, ?string $name = null)
 * @method static \Eznix86\Computer\Contracts\Computer build(array<string, mixed> $config, ?string $name = null)
 * @method static list<\Laravel\Ai\Contracts\Tool> tools(array<string, \Eznix86\Computer\Contracts\Computer> $computers = [])
 * @method static ComputerManager configureUsing(string $computer, \Closure $callback)
 * @method static ComputerManager extend(string $driver, \Closure $factory)
 * @method static ComputerManager extendHost(string $type, \Closure $factory)
 * @method static \Eznix86\Computer\Contracts\Host host(string|array<string, mixed> $host)
 * @method static \Eznix86\Computer\Testing\ComputerFake fake(list<string> $computers = [])
 * @method static ComputerManager forgetInstances()
 * @method static \Eznix86\Computer\Data\ExecResult exec(string $command, ?\Eznix86\Computer\Data\ExecOptions $options = null)
 * @method static string read(string $path)
 * @method static void write(string $path, string $contents)
 * @method static list<\Eznix86\Computer\Data\FileEntry> list(string $path = '.')
 * @method static bool exists(string $path)
 * @method static void delete(string $path)
 * @method static \Eznix86\Computer\Contracts\Computer withEnv(array<string, string> $env)
 * @method static \Eznix86\Computer\Contracts\Computer withSecrets(array<string, string|\Closure> $secrets)
 * @method static string redact(string $text)
 * @method static void upload(\SplFileInfo|string $file, string $path)
 * @method static \Illuminate\Http\Response download(string $path, ?string $name = null)
 * @method static string copyToDisk(string $path, string $disk, ?string $target = null, bool $viaUrl = false)
 * @method static string copyFromDisk(string $disk, string $source, ?string $path = null, bool $viaUrl = false)
 * @method static mixed withFile(string $path, string $contents, \Closure $callback)
 *
 * @see ComputerManager
 */
class Computer extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'computer';
    }
}
