<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Eznix86\Computer\Data\ProcessResult;

class FakeKubectl
{
    /** @var array<string, string> */
    public array $pods = [];

    /** @var array<string, array<string, mixed>> */
    public array $manifests = [];

    public function __construct(public FakeMachine $machine = new FakeMachine) {}

    /**
     * @param  list<string>  $argv
     */
    public bool $installed = true;

    public function __invoke(array $argv, ?string $input, int $timeout, FakeHost $host): ProcessResult
    {
        if (($argv[1] ?? null) === 'version') {
            return $this->installed
                ? new ProcessResult("Client Version: v1.37.3\n", '', 0)
                : new ProcessResult('', 'kubectl: command not found', 127);
        }

        $arguments = array_slice($argv, array_search('-n', $argv, true) + 2);

        switch ($arguments[0]) {
            case 'get':
                $pod = $arguments[2];

                return isset($this->pods[$pod])
                    ? new ProcessResult($this->pods[$pod], '', 0)
                    : new ProcessResult('', "Error from server (NotFound): pods \"{$pod}\" not found\n", 1);
            case 'apply':
                $manifest = json_decode((string) $input, true);
                $this->manifests[$manifest['metadata']['name']] = $manifest;
                $this->pods[$manifest['metadata']['name']] = 'Pending';

                return new ProcessResult("pod/{$manifest['metadata']['name']} created\n", '', 0);
            case 'wait':
                $pod = substr($arguments[2], 4);
                $this->pods[$pod] = 'Running';

                return new ProcessResult("pod/{$pod} condition met\n", '', 0);
            case 'delete':
                unset($this->pods[$arguments[2]]);

                return new ProcessResult('', '', 0);
            case 'exec':
                $rest = array_slice($arguments, 1);
                $pod = $rest[0] === '-i' ? $rest[1] : $rest[0];

                if (($this->pods[$pod] ?? null) !== 'Running') {
                    return new ProcessResult('', "error: pod {$pod} is not running\n", 1);
                }

                $result = ($this->machine)(array_slice($rest, array_search('--', $rest, true) + 1), $input);

                return $result->exitCode === 0 || $result->timedOut ? $result : new ProcessResult(
                    $result->stdout,
                    $result->stderr."command terminated with exit code {$result->exitCode}\n",
                    $result->exitCode,
                );
        }

        return new ProcessResult('', 'unknown kubectl command', 1);
    }
}
