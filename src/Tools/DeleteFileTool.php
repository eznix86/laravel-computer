<?php

declare(strict_types=1);

namespace Eznix86\Computer\Tools;

use Eznix86\Computer\Contracts\Computer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class DeleteFileTool extends ComputerTool
{
    protected function toolName(): string
    {
        return 'delete_file';
    }

    protected function summary(): string
    {
        return 'Delete a file or directory from the computer.';
    }

    protected function parameters(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('The file or directory to delete.')->required(),
        ];
    }

    protected function perform(Computer $computer, Request $request): string
    {
        $path = (string) $request->string('path');

        $computer->delete($path);

        return "Deleted {$path}";
    }
}
