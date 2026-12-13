<?php

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Contracts\HasLifecycle;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Drivers\Concerns\StartsAndStops;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class DockerComputer extends MachineDriver implements Diagnosable, HasLifecycle
{
    use StartsAndStops;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name, private readonly Host $host)
    {
        parent::__construct($config, $key, $name);
    }

    public function diagnose(): array
    {
        return [Check::command(
            $this->host,
            'docker',
            [$this->binary(), 'version', '--format', 'Docker {{.Server.Version}}'],
            'Docker is not installed or its daemon is not running. See https://docs.docker.com/engine/install/',
        )];
    }

    public function container(): string
    {
        return $this->resourceName();
    }

    protected function execute(array $command, ?string $input, int $timeout): ProcessResult
    {
        return $this->host->run([
            $this->binary(), 'exec', ...($input === null ? [] : ['-i']), $this->container(), ...$command,
        ], $input, $timeout);
    }

    protected function provision(): void
    {
        $this->docker([
            'run', '-d',
            '--name', $this->container(),
            '--label', 'laravel-computer=1',
            '--network', (string) ($this->config['network'] ?? 'none'),
            '--memory', (string) ($this->config['memory'] ?? '1g'),
            '--cpus', (string) ($this->config['cpus'] ?? 1),
            ...$this->hardeningArguments(),
            '-w', $this->root(),
            (string) ($this->config['image'] ?? 'ubuntu:26.04'),
            'sleep', 'infinity',
        ]);
    }

    /**
     * @return list<string>
     */
    private function hardeningArguments(): array
    {
        $arguments = [];

        $pidsLimit = array_key_exists('pids_limit', $this->config) ? $this->config['pids_limit'] : 256;

        if ($pidsLimit !== null) {
            $arguments[] = '--pids-limit';
            $arguments[] = (string) $pidsLimit;
        }

        if ((bool) ($this->config['no_new_privileges'] ?? true)) {
            $arguments[] = '--security-opt=no-new-privileges';
        }

        $capDrop = array_key_exists('cap_drop', $this->config) ? $this->config['cap_drop'] : ['ALL'];

        foreach (array_filter(Arr::wrap($capDrop), filled(...)) as $cap) {
            $arguments[] = "--cap-drop={$cap}";
        }

        return $arguments;
    }

    protected function currentStatus(): Status
    {
        return match ($this->inspectState()) {
            null => Status::Missing,
            'running' => Status::Running,
            'paused' => Status::Suspended,
            default => Status::Stopped,
        };
    }

    protected function resume(): void
    {
        $this->docker([$this->inspectState() === 'paused' ? 'unpause' : 'start', $this->container()]);
    }

    private function inspectState(): ?string
    {
        $result = $this->host->run([$this->binary(), 'inspect', '-f', '{{.State.Status}}', $this->container()]);

        if (! $result->successful()) {
            $stderr = trim($result->stderr);

            if (Str::contains($stderr, ['no such object', 'no such container'], ignoreCase: true)) {
                return null;
            }

            throw new ComputerUnavailable("docker inspect failed for [{$this->container()}]: ".($stderr ?: 'no error output'));
        }

        return trim($result->stdout);
    }

    protected function halt(): void
    {
        $this->docker(['stop', $this->container()]);
    }

    protected function remove(): void
    {
        $this->docker(['rm', '-f', $this->container()]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function docker(array $arguments): void
    {
        $result = $this->host->run([$this->binary(), ...$arguments], timeout: 300);

        throw_unless($result->successful(), ComputerUnavailable::class, "docker {$arguments[0]} failed for [{$this->container()}]: ".trim($result->stderr));
    }

    private function binary(): string
    {
        return (string) ($this->config['binary'] ?? 'docker');
    }
}
