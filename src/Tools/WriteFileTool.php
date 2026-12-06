<?php

declare(strict_types=1);

namespace Eznix86\Computer\Tools;

use Eznix86\Computer\Contracts\Computer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class WriteFileTool extends ComputerTool
{
    protected function toolName(): string
    {
        return 'write_file';
    }

    protected function summary(): string
    {
        return 'Write a file on the computer, replacing it if it exists and creating parent directories.';
    }

    protected function parameters(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('The file to write.')->required(),
            'content' => $schema->string()->description('The full file content.')->required(),
        ];
    }

    protected function perform(Computer $computer, Request $request): string
    {
        $path = (string) $request->string('path');
        $content = (string) ($request['content'] ?? '');

        $computer->write($path, $content);

        return 'Wrote '.strlen($content)." bytes to {$path}";
    }
}
