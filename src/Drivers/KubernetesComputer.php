<?php

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Illuminate\Support\Str;
use stdClass;

class KubernetesComputer extends MachineDriver implements Diagnosable
{
    private bool $kubectlFound = false;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name, private readonly Host $host)
    {
        parent::__construct($config, $key, $name);
    }

    public function diagnose(): array
    {
        return [$this->kubectlCheck()];
    }

    public function pod(): string
    {
        return $this->resourceName();
    }

    /**
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        $sizeLimit = $this->config['empty_dir_size'] ?? null;

        $spec = [
            'restartPolicy' => 'Always',
            'automountServiceAccountToken' => false,
            'containers' => [array_filter([
                'name' => 'computer',
                'image' => (string) ($this->config['image'] ?? 'ubuntu:26.04'),
                'command' => ['sleep', 'infinity'],
                'workingDir' => $this->root(),
                'resources' => $this->config['resources'] ?? null,
                'securityContext' => $this->config['security_context'] ?? [
                    'allowPrivilegeEscalation' => false,
                    'capabilities' => ['drop' => ['ALL']],
                ],
                'volumeMounts' => [['name' => 'workspace', 'mountPath' => $this->root()]],
            ])],
            'volumes' => [[
                'name' => 'workspace',
                'emptyDir' => filled($sizeLimit) ? ['sizeLimit' => (string) $sizeLimit] : new stdClass,
            ]],
        ];

        if (filled($this->config['runtime_class'] ?? null)) {
            $spec['runtimeClassName'] = (string) $this->config['runtime_class'];
        }

        return [
            'apiVersion' => 'v1',
            'kind' => 'Pod',
            'metadata' => [
                'name' => $this->pod(),
                'labels' => array_filter([
                    'app' => 'laravel-computer',
                    'computer-key' => $this->key ?? 'inline',
                    'computer-name' => $this->name ?? 'default',
                ]),
            ],
            'spec' => $spec,
        ];
    }

    protected function execute(array $command, ?string $input, int $timeout): ProcessResult
    {
        $result = $this->host->run([
            ...$this->kubectl(), 'exec', ...($input === null ? [] : ['-i']), $this->pod(), '--', ...$command,
        ], $input, $timeout);

        return new ProcessResult(
            $result->stdout,
            (string) preg_replace("/(^|\n)command terminated with exit code {$result->exitCode}\n?$/", '$1', $result->stderr),
            $result->exitCode,
            $result->timedOut,
        );
    }

    protected function provision(): void
    {
        $this->kubectlOrFail(['apply', '-f', '-'], (string) json_encode($this->manifest()));
        $this->waitUntilReady();
    }

    protected function currentStatus(): Status
    {
        return match ($this->podPhase()) {
            null => Status::Missing,
            'Running' => Status::Running,
            default => Status::Stopped,
        };
    }

    protected function resume(): void
    {
        $phase = $this->podPhase();

        throw_if($phase === 'Failed', ComputerUnavailable::class, "Pod [{$this->pod()}] failed, so its workspace is lost. Delete the computer to start again.");

        if ($phase === 'Succeeded') {
            $this->remove();
            $this->provision();

            return;
        }

        $this->waitUntilReady();
    }

    private function podPhase(): ?string
    {
        $result = $this->host->run([...$this->kubectl(), 'get', 'pod', $this->pod(), '-o', 'jsonpath={.status.phase}']);

        if (! $result->successful()) {
            $stderr = trim($result->stderr);

            if (Str::contains($stderr, ['NotFound', 'not found'], ignoreCase: true)) {
                return null;
            }

            throw new ComputerUnavailable("kubectl get failed for pod [{$this->pod()}]: ".($stderr ?: 'no error output'));
        }

        return trim($result->stdout);
    }

    protected function remove(): void
    {
        $this->kubectlOrFail(['delete', 'pod', $this->pod(), '--ignore-not-found', '--grace-period=1']);
    }

    private function waitUntilReady(): void
    {
        $timeout = (int) ($this->config['ready_timeout'] ?? 120);

        $this->kubectlOrFail(['wait', '--for=condition=Ready', "pod/{$this->pod()}", "--timeout={$timeout}s"]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function kubectlOrFail(array $arguments, ?string $input = null): void
    {
        $result = $this->host->run([...$this->kubectl(), ...$arguments], $input, 300);

        throw_unless($result->successful(), ComputerUnavailable::class, "kubectl {$arguments[0]} failed for pod [{$this->pod()}]: ".trim($result->stderr));
    }

    /**
     * @return list<string>
     */
    private function kubectl(): array
    {
        if (! $this->kubectlFound) {
            $check = $this->kubectlCheck();
            $this->kubectlFound = $check->passed ?: throw new ComputerUnavailable($check->detail);
        }

        $kubeconfig = (string) ($this->config['kubeconfig'] ?? '');

        return [
            $this->binary(),
            ...($kubeconfig !== '' ? ['--kubeconfig', $kubeconfig] : []),
            '-n', (string) ($this->config['namespace'] ?? 'default'),
        ];
    }

    private function kubectlCheck(): Check
    {
        return Check::command(
            $this->host,
            'kubectl',
            [$this->binary(), 'version', '--client'],
            "kubectl was not found on the host as [{$this->binary()}]. Install it (https://kubernetes.io/docs/tasks/tools/), or set 'binary' in the computer config.",
        );
    }

    private function binary(): string
    {
        return (string) ($this->config['binary'] ?? 'kubectl');
    }
}
