<?php

namespace Eznix86\Computer\Tools;

use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Data\FileEntry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ListFilesTool extends ComputerTool
{
    protected function toolName(): string
    {
        return 'list_files';
    }

    protected function summary(): string
    {
        return 'List the files and directories in one directory of the computer. Directories end with "/".';
    }

    protected function parameters(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('The directory to list. Defaults to the working directory.'),
        ];
    }

    protected function perform(Computer $computer, Request $request): string
    {
        $path = $request->string('path')->toString();
        $entries = $computer->list($path === '' ? '.' : $path);

        if ($entries === []) {
            return 'The directory is empty.';
        }

        return implode("\n", array_map(
            fn (FileEntry $entry): string => $entry->isDirectory() ? "{$entry->path}/" : $entry->path,
            $entries,
        ));
    }
}
