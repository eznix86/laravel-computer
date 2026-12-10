<?php

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Contracts\HasLifecycle;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Drivers\Concerns\InjectsEnvironment;
use Eznix86\Computer\Drivers\Concerns\TransfersFiles;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Support\DispatchesEvents;
use Eznix86\Computer\Support\IdleTracker;
use Eznix86\Computer\Support\PathGuard;
use Eznix86\Computer\Tools\ComputerTools;

abstract class Driver implements Computer
{
    use DispatchesEvents;
    use InjectsEnvironment;
    use TransfersFiles;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        protected array $config,
        protected ?string $key = null,
        protected ?string $name = null,
    ) {}

    abstract protected function run(string $command, ExecOptions $options): ExecResult;

    abstract protected function readFile(string $path): string;

    abstract protected function writeFile(string $path, string $contents): void;

    /**
     * @return list<FileEntry>
     */
    abstract protected function listDirectory(string $path): array;

    abstract protected function pathExists(string $path): bool;

    abstract protected function deletePath(string $path): void;

    public function key(): ?string
    {
        return $this->key;
    }

    public function name(): ?string
    {
        return $this->name;
    }

    /**
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->config;
    }

    public function exec(string $command, ?ExecOptions $options = null): ExecResult
    {
        $result = $this->dispatchExec(
            $command,
            $this->withInstanceEnv($options ?? new ExecOptions),
            fn (string $command, ExecOptions $options): ExecResult => $this->redactResult(
                $this->run($command, $this->withSecretEnv($options)),
            ),
        );

        $this->markUsed();

        return $result;
    }

    public function read(string $path): string
    {
        $contents = $this->readFile($this->filePath($path));

        $this->markUsed();

        return $contents;
    }

    public function write(string $path, string $contents): void
    {
        $relative = $this->filePath($path);

        $this->writeFile($relative, $contents);

        $this->markUsed();
        $this->dispatchWritten($relative, strlen($contents));
    }

    public function list(string $path = '.'): array
    {
        $entries = array_values(array_filter(
            $this->listDirectory(PathGuard::relative($this->fromCommandRoot($path), $this->reserved())),
            fn (FileEntry $entry): bool => ! in_array(explode('/', $entry->path)[0], $this->reserved(), true),
        ));

        $this->markUsed();

        return $entries;
    }

    public function exists(string $path): bool
    {
        $exists = $this->pathExists(PathGuard::relative($this->fromCommandRoot($path), $this->reserved()));

        $this->markUsed();

        return $exists;
    }

    public function delete(string $path): void
    {
        $this->deletePath($this->filePath($path));

        $this->markUsed();
    }

    public function tools(?string $as = null, ?string $description = null, ?array $only = null): array
    {
        return ComputerTools::forComputer($this, $as, $description, $only);
    }

    /**
     * @return list<string>
     */
    protected function reserved(): array
    {
        return [];
    }

    protected function timeout(ExecOptions $options): int
    {
        return $options->timeout ?? (int) ($this->config['timeout'] ?? 60);
    }

    public function commandRoot(): ?string
    {
        return null;
    }

    protected function filePath(string $path): string
    {
        return PathGuard::file($this->fromCommandRoot($path), $this->reserved());
    }

    private function fromCommandRoot(string $path): string
    {
        $root = rtrim((string) $this->commandRoot(), '/');

        if ($root === '' || ! str_starts_with($path, '/')) {
            return $path;
        }

        throw_if($path !== $root && ! str_starts_with($path, "{$root}/"), InvalidPath::class, "Path [{$path}] is outside the computer's root [{$root}]. Use a path inside it.");

        return substr($path, strlen($root)) ?: '.';
    }

    protected function cwd(ExecOptions $options): string
    {
        return PathGuard::relative($this->fromCommandRoot($options->cwd ?? '.'), $this->reserved());
    }

    protected function markUsed(): void
    {
        $idleStop = $this->idleStop();

        if ($idleStop === null) {
            return;
        }

        IdleTracker::touch((string) $this->key, $this->name, $idleStop);
    }

    protected function forgetIdle(): void
    {
        if ($this->idleStop() !== null) {
            IdleTracker::forget($this->key, $this->name);
        }
    }

    private function idleStop(): ?int
    {
        $idleStop = $this->config['idle_stop'] ?? null;

        return $this->key !== null && is_int($idleStop) && $idleStop > 0 && $this instanceof HasLifecycle ? $idleStop : null;
    }

    protected function instance(): string
    {
        return $this->name ?? 'default';
    }

    protected function instanceRoot(string $root): string
    {
        return $this->name === null ? rtrim($root, '/') : PathGuard::join($root, $this->name);
    }

    protected function joinPath(string $base, string $relative): string
    {
        if ($relative === '.') {
            return $base;
        }

        return $base === '.' ? $relative : "{$base}/{$relative}";
    }
}
