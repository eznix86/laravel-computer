<?php

namespace Eznix86\Computer\Support;

use Eznix86\Computer\Contracts\DetectsLinks;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\InvalidPath;

trait JailsHostPaths
{
    abstract protected function host(): Host;

    abstract protected function workspace(): string;

    protected function jailed(string $relative): string
    {
        $workspace = $this->workspace();
        $this->host()->makeDirectory($workspace);
        $root = $this->host()->realpath($workspace) ?? $workspace;
        $full = $this->joinPath($workspace, $relative);

        for ($candidate = $full; ; $candidate = dirname($candidate)) {
            $real = $this->host()->realpath($candidate);

            if ($real !== null) {
                throw_unless(PathGuard::within($root, $real), InvalidPath::class, "Path [{$relative}] is outside the computer's root.");

                return $full;
            }

            throw_if($this->host() instanceof DetectsLinks && $this->host()->isLink($candidate), InvalidPath::class, "Path [{$relative}] is outside the computer's root.");

            if ($candidate === $workspace || dirname($candidate) === $candidate) {
                return $full;
            }
        }
    }

    protected function readFile(string $path): string
    {
        $full = $this->jailed($path);

        throw_unless($this->host()->exists($full), ComputerException::class, "File [{$path}] does not exist.");

        return $this->host()->get($full);
    }

    protected function writeFile(string $path, string $contents): void
    {
        $this->host()->put($this->jailed($path), $contents);
    }

    protected function listDirectory(string $path): array
    {
        $full = $this->jailed($path);

        throw_unless($this->host()->exists($full), ComputerException::class, "Directory [{$path}] does not exist.");

        return array_map(
            fn (FileEntry $entry): FileEntry => new FileEntry($this->joinPath($path, $entry->path), $entry->type, $entry->size),
            $this->host()->list($full),
        );
    }

    protected function pathExists(string $path): bool
    {
        return $this->host()->exists($this->jailed($path));
    }

    protected function deletePath(string $path): void
    {
        $this->host()->delete($this->jailed($path));
    }
}
