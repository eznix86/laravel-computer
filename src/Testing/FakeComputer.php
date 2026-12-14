<?php

namespace Eznix86\Computer\Testing;

use Eznix86\Computer\Contracts\HasLifecycle;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Drivers\Driver;
use Eznix86\Computer\Exceptions\ComputerException;

class FakeComputer extends Driver implements HasLifecycle
{
    /**
     * @var array<string, string>
     */
    protected array $files = [];

    protected Status $status = Status::Running;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name, protected ComputerFake $fake)
    {
        parent::__construct($config, $key, $name);
    }

    protected function run(string $command, ExecOptions $options): ExecResult
    {
        return $this->fake->respond($this, $command, $options);
    }

    protected function readFile(string $path): string
    {
        return $this->files[$path] ?? throw new ComputerException("File [{$path}] does not exist.");
    }

    protected function writeFile(string $path, string $contents): void
    {
        $this->files[$path] = $contents;
        $this->fake->recordWrite($this, $path, $contents);
    }

    protected function listDirectory(string $path): array
    {
        $prefix = $path === '.' ? '' : "{$path}/";
        $entries = [];

        foreach ($this->files as $file => $contents) {
            if ($prefix !== '' && ! str_starts_with($file, $prefix)) {
                continue;
            }

            $rest = explode('/', substr($file, strlen($prefix)), 2);
            $entries[$prefix.$rest[0]] ??= isset($rest[1])
                ? new FileEntry($prefix.$rest[0], FileEntry::DIRECTORY)
                : new FileEntry($prefix.$rest[0], FileEntry::FILE, strlen($contents));
        }

        throw_if($entries === [] && $path !== '.' && ! $this->pathExists($path), ComputerException::class, "Directory [{$path}] does not exist.");

        ksort($entries);

        return array_values($entries);
    }

    protected function pathExists(string $path): bool
    {
        if ($path === '.' || isset($this->files[$path])) {
            return true;
        }

        return array_any(array_keys($this->files), fn (string $file): bool => str_starts_with($file, "{$path}/"));
    }

    protected function deletePath(string $path): void
    {
        foreach (array_keys($this->files) as $file) {
            if ($file === $path || str_starts_with($file, "{$path}/")) {
                unset($this->files[$file]);
            }
        }

        $this->fake->recordDelete($this, $path);
    }

    public function status(): Status
    {
        return $this->status;
    }

    public function start(): void
    {
        $this->status = Status::Running;
    }

    public function stop(): void
    {
        $this->status = Status::Stopped;

        $this->forgetIdle();
    }

    public function destroy(): void
    {
        $this->files = [];
        $this->status = Status::Missing;

        $this->forgetIdle();
    }
}
