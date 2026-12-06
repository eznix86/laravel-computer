<?php

declare(strict_types=1);

namespace Eznix86\Computer\Tools;

use Eznix86\Computer\Contracts\Computer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ReadFileTool extends ComputerTool
{
    protected function toolName(): string
    {
        return 'read_file';
    }

    protected function summary(): string
    {
        return 'Read a text file from the computer.';
    }

    protected function parameters(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('The file to read.')->required(),
        ];
    }

    protected function perform(Computer $computer, Request $request): string
    {
        $contents = $computer->read((string) $request->string('path'));

        if (str_contains($contents, "\0") || ! mb_check_encoding($contents, 'UTF-8')) {
            return 'Binary file, '.strlen($contents).' bytes';
        }

        return $contents;
    }
}
