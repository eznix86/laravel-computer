<?php

declare(strict_types=1);

namespace Eznix86\Computer\Tools;

use Eznix86\Computer\Contracts\Computer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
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
            'offset' => $schema->integer()->min(1)->description('1-based line number to start reading from.'),
            'limit' => $schema->integer()->min(1)->description('Maximum number of lines to return.'),
        ];
    }

    protected function perform(Computer $computer, Request $request): string
    {
        $offset = $this->positiveInteger($request, 'offset');
        $limit = $this->positiveInteger($request, 'limit');

        $contents = $computer->read((string) $request->string('path'));

        if (str_contains($contents, "\0") || ! mb_check_encoding($contents, 'UTF-8')) {
            return 'Binary file, '.strlen($contents).' bytes';
        }

        if ($offset === null && $limit === null) {
            return $contents;
        }

        $lines = explode("\n", $contents);
        $start = ($offset ?? 1) - 1;

        return implode("\n", array_slice($lines, $start, $limit));
    }

    private function positiveInteger(Request $request, string $key): ?int
    {
        if (! $request->filled($key)) {
            return null;
        }

        $value = $request->integer($key, 0, strict: true);

        throw_if($value < 1, InvalidArgumentException::class, "Parameter [{$key}] must be an integer greater than 0.");

        return $value;
    }
}
