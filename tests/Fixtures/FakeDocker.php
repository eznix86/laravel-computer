<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Eznix86\Computer\Data\ProcessResult;

class FakeDocker
{
    /** @var array<string, string> */
    public array $containers = [];

    /** @var array<string, list<string>> */
    public array $created = [];

    public function __construct(public FakeMachine $machine = new FakeMachine) {}

    /**
     * @param  list<string>  $argv
     */
    public function __invoke(array $argv, ?string $input, int $timeout, FakeHost $host): ProcessResult
    {
        $arguments = array_slice($argv, 1);

        switch ($arguments[0]) {
            case 'inspect':
                $name = end($arguments);

                return isset($this->containers[$name])
                    ? new ProcessResult($this->containers[$name]."\n", '', 0)
                    : new ProcessResult('', "Error: No such object: {$name}\n", 1);
            case 'run':
                $name = $arguments[array_search('--name', $arguments, true) + 1];
                $this->containers[$name] = 'running';
                $this->created[$name] = $arguments;

                return new ProcessResult(bin2hex(random_bytes(32))."\n", '', 0);
            case 'start':
            case 'unpause':
                $this->containers[$arguments[1]] = 'running';

                return new ProcessResult($arguments[1]."\n", '', 0);
            case 'stop':
                $this->containers[$arguments[1]] = 'exited';

                return new ProcessResult($arguments[1]."\n", '', 0);
            case 'rm':
                unset($this->containers[end($arguments)]);

                return new ProcessResult('', '', 0);
            case 'exec':
                $rest = array_slice($arguments, 1);

                if ($rest[0] === '-i') {
                    array_shift($rest);
                }

                $name = array_shift($rest);

                if (($this->containers[$name] ?? null) !== 'running') {
                    return new ProcessResult('', "Error: container {$name} is not running\n", 1);
                }

                return ($this->machine)($rest, $input);
        }

        return new ProcessResult('', 'unknown docker command', 125);
    }
}
