<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\ProcessResult;

class PlainHost implements Host
{
    public function __construct(public readonly FakeHost $inner) {}

    public function run(array $command, ?string $input = null, int $timeout = 60): ProcessResult
    {
        return $this->inner->run($command, $input, $timeout);
    }

    public function put(string $path, string $contents): void
    {
        $this->inner->put($path, $contents);
    }

    public function get(string $path): string
    {
        return $this->inner->get($path);
    }

    public function exists(string $path): bool
    {
        return $this->inner->exists($path);
    }

    public function delete(string $path): void
    {
        $this->inner->delete($path);
    }

    public function list(string $path): array
    {
        return $this->inner->list($path);
    }

    public function makeDirectory(string $path): void
    {
        $this->inner->makeDirectory($path);
    }

    public function realpath(string $path): ?string
    {
        return $this->inner->realpath($path);
    }
}
