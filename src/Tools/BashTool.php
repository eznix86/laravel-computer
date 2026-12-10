<?php

namespace Eznix86\Computer\Tools;

use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Exceptions\CommandRejected;
use Eznix86\Computer\Exceptions\ComputerException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class BashTool extends ComputerTool
{
    protected function toolName(): string
    {
        return 'bash';
    }

    protected function summary(): string
    {
        return 'Run a shell command on the computer and get its exit code, stdout and stderr.';
    }

    protected function parameters(JsonSchema $schema): array
    {
        return [
            'command' => $schema->string()->description('The shell command to run.')->required(),
            'cwd' => $schema->string()->description('Working directory for this command.'),
            'timeout' => $schema->integer()->min(1)->max(300)->description('Timeout in seconds (1 to 300).'),
        ];
    }

    protected function perform(Computer $computer, Request $request): string
    {
        $cwd = $request->string('cwd')->toString();
        $timeout = $request->filled('timeout')
            ? (int) $request->clamp('timeout', 1, 300, 60)
            : null;
        $result = $computer->exec(
            (string) $request->string('command'),
            new ExecOptions(
                cwd: $cwd === '' ? null : $cwd,
                timeout: $timeout,
            ),
        );

        $lines = ["exit_code: {$result->exitCode}"];

        if ($result->timedOut) {
            $lines[] = 'timed out: the command did not finish in time.';
        }

        if ($result->stdout !== '') {
            $lines[] = "stdout:\n".rtrim($result->stdout, "\n");
        }

        if ($result->stderr !== '') {
            $lines[] = "stderr:\n".rtrim($result->stderr, "\n");
        }

        return implode("\n", $lines);
    }

    protected function error(ComputerException $e): string
    {
        return $e instanceof CommandRejected ? 'Command rejected: '.$e->getMessage() : parent::error($e);
    }
}
