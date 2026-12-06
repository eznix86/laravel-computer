<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Eznix86\Computer\Data\ProcessResult;

class FakeUnkernel
{
    /** @var array<string, array{stdout: string, stderr: string, exitCode: int, cwd: ?string}> */
    private array $responses = [];

    /** @var list<array{command: string, script: string, argv: list<string>}> */
    public array $boots = [];

    private ?ProcessResult $crash = null;

    private bool $hang = false;

    public function respond(string $command, string $stdout = '', string $stderr = '', int $exitCode = 0, ?string $cwd = null): static
    {
        $this->responses[$command] = ['stdout' => $stdout, 'stderr' => $stderr, 'exitCode' => $exitCode, 'cwd' => $cwd];

        return $this;
    }

    public function crash(int $exitCode, string $console): static
    {
        $this->crash = new ProcessResult($console, '', $exitCode);

        return $this;
    }

    public function hang(): static
    {
        $this->hang = true;

        return $this;
    }

    /**
     * @param  list<string>  $argv
     */
    public function __invoke(array $argv, ?string $input, int $timeout, FakeHost $host): ProcessResult
    {
        $workspace = explode(':', $argv[array_search('--mount', $argv, true) + 1])[0];
        $control = "{$workspace}/.computer";
        $script = $host->get("{$control}/run.sh");
        preg_match('/\n\{\n(.*)\n\} > /s', $script, $matches);
        $command = $matches[1] ?? '';

        $this->boots[] = ['command' => $command, 'script' => $script, 'argv' => $argv];
        $host->put($workspace.'.img', 'disk');

        if ($this->crash instanceof ProcessResult) {
            return $this->crash;
        }

        if ($this->hang) {
            $host->put("{$control}/out", 'partial');

            return new ProcessResult("\e[31mtimeout\e[0m", '', 124);
        }

        $response = $this->responses[$command] ?? ['stdout' => '', 'stderr' => '', 'exitCode' => 0, 'cwd' => null];

        $host->put("{$control}/out", $response['stdout']);
        $host->put("{$control}/err", $response['stderr']);
        $host->put("{$control}/code", $response['exitCode']."\n");
        $host->put("{$control}/cwd", ($response['cwd'] ?? '.')."\n");

        return new ProcessResult('booting...', '', 0);
    }
}
