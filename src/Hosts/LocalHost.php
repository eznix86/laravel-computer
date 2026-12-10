<?php

declare(strict_types=1);

namespace Eznix86\Computer\Hosts;

use Eznix86\Computer\Contracts\DetectsLinks;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Exceptions\ComputerException;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class LocalHost implements DetectsLinks, Host
{
    public function run(array $command, ?string $input = null, int $timeout = 60): ProcessResult
    {
        $process = new Process($command, input: $input, timeout: $timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return new ProcessResult($process->getOutput(), $process->getErrorOutput(), 124, true);
        }

        return new ProcessResult($process->getOutput(), $process->getErrorOutput(), (int) $process->getExitCode());
    }

    public function put(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname($path));

        throw_if(file_put_contents($path, $contents) === false, ComputerException::class, "Could not write [{$path}] on the local host.");
    }

    public function get(string $path): string
    {
        throw_unless(is_file($path), ComputerException::class, "File [{$path}] does not exist on the local host.");

        return (string) file_get_contents($path);
    }

    public function exists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    public function delete(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            File::deleteDirectory($path);
        } elseif ($this->exists($path)) {
            File::delete($path);
        }
    }

    public function list(string $path): array
    {
        throw_unless(is_dir($path), ComputerException::class, "Directory [{$path}] does not exist on the local host.");

        $entries = [];

        foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
            $full = "{$path}/{$name}";
            $entries[] = is_dir($full)
                ? new FileEntry((string) $name, FileEntry::DIRECTORY)
                : new FileEntry((string) $name, FileEntry::FILE, (int) @filesize($full));
        }

        return $entries;
    }

    public function makeDirectory(string $path): void
    {
        File::ensureDirectoryExists($path);
    }

    public function realpath(string $path): ?string
    {
        return realpath($path) ?: null;
    }

    public function isLink(string $path): bool
    {
        return is_link($path);
    }
}
