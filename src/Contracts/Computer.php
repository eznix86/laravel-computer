<?php

declare(strict_types=1);

namespace Eznix86\Computer\Contracts;

use Closure;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Data\FileEntry;
use Illuminate\Http\Response;
use Laravel\Ai\Contracts\Tool;
use SplFileInfo;

interface Computer
{
    public function key(): ?string;

    public function name(): ?string;

    public function exec(string $command, ?ExecOptions $options = null): ExecResult;

    public function read(string $path): string;

    public function write(string $path, string $contents): void;

    /**
     * @return list<FileEntry>
     */
    public function list(string $path = '.'): array;

    public function exists(string $path): bool;

    public function delete(string $path): void;

    public function commandRoot(): ?string;

    /**
     * @param  array<string, string>  $env
     */
    public function withEnv(array $env): static;

    /**
     * @param  array<string, string|Closure(): string>  $secrets
     */
    public function withSecrets(array $secrets): static;

    public function redact(string $text): string;

    public function upload(SplFileInfo|string $file, string $path): void;

    public function download(string $path, ?string $name = null): Response;

    public function copyToDisk(string $path, string $disk, ?string $target = null, bool $viaUrl = false): string;

    public function copyFromDisk(string $disk, string $source, ?string $path = null, bool $viaUrl = false): string;

    /**
     * @template TResult
     *
     * @param  Closure(Computer): TResult  $callback
     * @return TResult
     */
    public function withFile(string $path, string $contents, Closure $callback): mixed;

    /**
     * @param  list<string>|null  $only
     * @return list<Tool>
     */
    public function tools(?string $as = null, ?string $description = null, ?array $only = null): array;
}
