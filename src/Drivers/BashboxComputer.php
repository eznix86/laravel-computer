<?php

namespace Eznix86\Computer\Drivers;

use BashBox\Bash;
use BashBox\BashOptions;
use BashBox\Exceptions\BashException;
use BashBox\ExecOptions as BashExecOptions;
use BashBox\Filesystem\FileSystemInterface;
use BashBox\Filesystem\InMemoryFs;
use BashBox\Filesystem\OverlayFs;
use BashBox\Filesystem\ReadWriteFs;
use BashBox\Limits;
use BashBox\Network\NetworkConfig;
use Eznix86\Computer\Contracts\Disposable;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Exceptions\ComputerException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

class BashboxComputer extends Driver implements Disposable
{
    private ?Bash $bash = null;

    protected function prepareClone(): void
    {
        if ($this->mode() !== 'read-write') {
            $this->bash();
        }
    }

    protected function run(string $command, ExecOptions $options): ExecResult
    {
        $started = microtime(true);

        try {
            $result = $this->bash()->exec($command, new BashExecOptions(
                cwd: $this->virtual($this->cwd($options)),
                env: $options->env,
            ));
        } catch (BashException $bashException) {
            return new ExecResult('', $bashException->getMessage()."\n", 1, microtime(true) - $started);
        }

        return new ExecResult($result->stdout, $result->stderr, $result->exitCode, microtime(true) - $started);
    }

    protected function readFile(string $path): string
    {
        $fs = $this->filesystem();

        throw_if(! $fs->exists("/{$path}") || ! $fs->stat("/{$path}")->isFile, ComputerException::class, "File [{$path}] does not exist.");

        return $this->guard(fn (): string => $fs->readFile("/{$path}"));
    }

    protected function writeFile(string $path, string $contents): void
    {
        $fs = $this->filesystem();

        $this->guard(function () use ($fs, $path, $contents): void {
            $fs->mkdir('/'.dirname($path), ['recursive' => true]);
            $fs->writeFile("/{$path}", $contents);
        });
    }

    protected function listDirectory(string $path): array
    {
        $fs = $this->filesystem();
        $directory = $this->virtual($path);

        throw_if(! $fs->exists($directory) || ! $fs->stat($directory)->isDirectory, ComputerException::class, "Directory [{$path}] does not exist.");

        $entries = [];

        foreach ($this->guard(fn (): array => $fs->readdirWithFileTypes($directory)) as $entry) {
            $relative = $path === '.' ? $entry->name : "{$path}/{$entry->name}";

            try {
                $stat = $fs->stat("/{$relative}");
            } catch (RuntimeException) {
                continue;
            }

            $entries[] = $stat->isDirectory
                ? new FileEntry($relative, FileEntry::DIRECTORY)
                : new FileEntry($relative, FileEntry::FILE, $stat->size);
        }

        return $entries;
    }

    protected function pathExists(string $path): bool
    {
        try {
            return $this->filesystem()->exists($this->virtual($path));
        } catch (RuntimeException) {
            return false;
        }
    }

    protected function deletePath(string $path): void
    {
        $this->guard(fn () => $this->filesystem()->rm("/{$path}", ['recursive' => true, 'force' => true]));
    }

    public function status(): Status
    {
        if ($this->mode() !== 'read-write') {
            return Status::Running;
        }

        return is_dir($this->root()) ? Status::Running : Status::Missing;
    }

    public function destroy(): void
    {
        throw_if($this->name === null, ComputerException::class, 'Refusing to destroy the shared root of a computer without a name.');

        File::deleteDirectory($this->root());

        $this->bash = null;
    }

    public function root(): string
    {
        return $this->instanceRoot((string) ($this->config['root'] ?? storage_path('computer/bashbox')));
    }

    private function virtual(string $path): string
    {
        return $path === '.' ? '/' : "/{$path}";
    }

    private function filesystem(): FileSystemInterface
    {
        return $this->bash()->getFilesystem();
    }

    private function bash(): Bash
    {
        return $this->bash ??= new Bash(new BashOptions(
            fs: $this->makeFilesystem(),
            cwd: '/',
            limits: $this->limits(),
            network: $this->network(),
        ));
    }

    private function mode(): string
    {
        return (string) ($this->config['filesystem'] ?? 'read-write');
    }

    private function makeFilesystem(): FileSystemInterface
    {
        return match ($this->mode()) {
            'memory' => new InMemoryFs,
            'overlay' => new OverlayFs($this->overlayDirectory()),
            'read-write' => new ReadWriteFs($this->ensureRoot()),
            default => throw new ComputerException("Bashbox filesystem [{$this->mode()}] is not supported. Use memory, overlay or read-write."),
        };
    }

    private function ensureRoot(): string
    {
        File::ensureDirectoryExists($this->root());

        return $this->root();
    }

    private function overlayDirectory(): string
    {
        $directory = $this->config['overlay'] ?? null;

        throw_if(! is_string($directory) || ! is_dir($directory), ComputerException::class, "Bashbox overlay mode needs an existing 'overlay' directory.");

        return $directory;
    }

    private function limits(): Limits
    {
        $limits = [];

        foreach ((array) ($this->config['limits'] ?? []) as $key => $value) {
            $limits[Str::camel((string) $key)] = (int) $value;
        }

        return new Limits(...$limits);
    }

    private function network(): ?NetworkConfig
    {
        $network = (array) ($this->config['network'] ?? []);

        if (! ($network['enabled'] ?? false)) {
            return null;
        }

        return new NetworkConfig(allowedUrlPrefixes: array_values((array) ($network['allow'] ?? [])));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guard(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (RuntimeException $runtimeException) {
            throw new ComputerException($runtimeException->getMessage(), previous: $runtimeException);
        }
    }
}
