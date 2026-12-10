<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Closure;
use Eznix86\Computer\Contracts\DetectsLinks;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Exceptions\ComputerException;

class FakeHost implements DetectsLinks, Host
{
    /** @var array<string, string> */
    public array $files = [];

    /** @var array<string, true> */
    public array $directories = ['/' => true];

    /** @var array<string, string> */
    public array $links = [];

    /** @var list<array{command: list<string>, input: ?string, timeout: int}> */
    public array $runs = [];

    /** @var Closure(list<string>, ?string, int, FakeHost): ProcessResult */
    private Closure $handler;

    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler === null ? fn (): ProcessResult => new ProcessResult('', '', 0) : Closure::fromCallable($handler);
    }

    public function handle(callable $handler): static
    {
        $this->handler = Closure::fromCallable($handler);

        return $this;
    }

    public function run(array $command, ?string $input = null, int $timeout = 60): ProcessResult
    {
        $this->runs[] = ['command' => $command, 'input' => $input, 'timeout' => $timeout];

        return ($this->handler)($command, $input, $timeout, $this);
    }

    public function put(string $path, string $contents): void
    {
        $this->makeDirectory(dirname($path));
        $this->files[$path] = $contents;
    }

    public function get(string $path): string
    {
        return $this->files[$this->resolve($path)] ?? throw new ComputerException("File [{$path}] does not exist on the fake host.");
    }

    public function exists(string $path): bool
    {
        $path = $this->resolve($path);

        return isset($this->files[$path]) || isset($this->directories[$path]);
    }

    public function delete(string $path): void
    {
        foreach ([&$this->files, &$this->directories, &$this->links] as &$bucket) {
            foreach (array_keys($bucket) as $entry) {
                if ($entry === $path || str_starts_with($entry, rtrim($path, '/').'/')) {
                    unset($bucket[$entry]);
                }
            }
        }
    }

    public function list(string $path): array
    {
        $path = rtrim($this->resolve($path), '/');

        throw_unless(isset($this->directories[$path === '' ? '/' : $path]), ComputerException::class, "Directory [{$path}] does not exist on the fake host.");

        $entries = [];

        foreach (array_keys($this->directories) as $directory) {
            if (dirname($directory) === $path && $directory !== $path) {
                $entries[basename($directory)] = new FileEntry(basename($directory), FileEntry::DIRECTORY);
            }
        }

        foreach ($this->files as $file => $contents) {
            if (dirname($file) === $path) {
                $entries[basename($file)] = new FileEntry(basename($file), FileEntry::FILE, strlen($contents));
            }
        }

        ksort($entries);

        return array_values($entries);
    }

    public function makeDirectory(string $path): void
    {
        for ($current = rtrim($path, '/'); ! in_array($current, ['', '/', '.'], true); $current = dirname($current)) {
            $this->directories[$current] = true;
        }
    }

    public function realpath(string $path): ?string
    {
        $resolved = $this->resolve($path);

        return isset($this->files[$resolved]) || isset($this->directories[$resolved]) ? $resolved : null;
    }

    public function isLink(string $path): bool
    {
        return isset($this->links[$path]);
    }

    public function symlink(string $link, string $target): void
    {
        $this->links[$link] = $target;
    }

    /**
     * @return list<list<string>>
     */
    public function commands(): array
    {
        return array_column($this->runs, 'command');
    }

    private function resolve(string $path): string
    {
        foreach ($this->links as $link => $target) {
            if ($path === $link || str_starts_with($path, $link.'/')) {
                return $target.substr($path, strlen($link));
            }
        }

        return $path;
    }
}
