<?php

declare(strict_types=1);

namespace Eznix86\Computer\Data;

final readonly class FileEntry
{
    public const string FILE = 'file';

    public const string DIRECTORY = 'directory';

    public function __construct(
        public string $path,
        public string $type,
        public ?int $size = null,
    ) {}

    public function isDirectory(): bool
    {
        return $this->type === self::DIRECTORY;
    }
}
