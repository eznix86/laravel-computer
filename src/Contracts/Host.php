<?php

declare(strict_types=1);

namespace Eznix86\Computer\Contracts;

use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;

interface Host
{
    /**
     * @param  list<string>  $command
     */
    public function run(array $command, ?string $input = null, int $timeout = 60): ProcessResult;

    public function put(string $path, string $contents): void;

    public function get(string $path): string;

    public function exists(string $path): bool;

    public function delete(string $path): void;

    /**
     * @return list<FileEntry>
     */
    public function list(string $path): array;

    public function makeDirectory(string $path): void;

    public function realpath(string $path): ?string;

    public function isLink(string $path): bool;
}
