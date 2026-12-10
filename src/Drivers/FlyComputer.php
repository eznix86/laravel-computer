<?php

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Contracts\HasLifecycle;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Drivers\Concerns\StartsAndStops;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class FlyComputer extends MachineDriver implements Diagnosable, HasLifecycle
{
    use StartsAndStops;

    public const string API = 'https://api.machines.dev/v1';

    public const int MAX_EXEC_TIMEOUT = 600;

    private ?string $machineId = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name)
    {
        foreach (['token', 'app'] as $required) {
            throw_if(blank($config[$required] ?? null), ComputerException::class, "The fly driver needs a '{$required}'.");
        }

        parent::__construct($config, $key, $name);
    }

    public function diagnose(): array
    {
        try {
            $response = $this->api(15)->get($this->appPath('machines'));
        } catch (ConnectionException $connectionException) {
            return [Check::fail('fly api', $this->clean("Could not reach the Fly API: {$connectionException->getMessage()}"))];
        }

        return [match (true) {
            $response->successful() => Check::pass('fly api', "app [{$this->config['app']}]"),
            $response->status() === 404 && $this->org() !== null => Check::pass('fly api', "app [{$this->config['app']}] will be created in org [{$this->org()}] on first use"),
            default => Check::fail('fly api', "The Fly API answered {$response->status()}. Check 'token' and 'app'."),
        }];
    }

    protected function reserved(): array
    {
        return filled($this->config['volume_gb'] ?? null) ? ['lost+found'] : [];
    }

    public function machineName(): string
    {
        return $this->resourceName();
    }

    public function volumeName(): string
    {
        $name = str_replace('-', '_', $this->machineName());

        return strlen($name) <= 30 ? $name : 'computer_'.substr(sha1($name), 0, 21);
    }

    protected function execute(array $command, ?string $input, int $timeout): ProcessResult
    {
        $timeout = min($timeout, self::MAX_EXEC_TIMEOUT);

        try {
            $response = $this->api($timeout + 15)->post($this->machineEndpoint('exec'), array_filter([
                'command' => $command,
                'timeout' => $timeout,
                'stdin' => $input,
            ], fn (array|int|string|null $value): bool => $value !== null));
        } catch (ConnectionException $connectionException) {
            if ($this->isTimeout($connectionException)) {
                return new ProcessResult('', '', 124, true);
            }

            throw new ComputerUnavailable($this->clean("Fly exec failed: {$connectionException->getMessage()}"), previous: $connectionException);
        }

        if ($response->status() === 408) {
            return new ProcessResult('', '', 124, true);
        }

        $this->ensureOk($response, 'exec');

        return new ProcessResult(
            (string) $response->json('stdout', ''),
            (string) $response->json('stderr', ''),
            (int) $response->json('exit_code', 0),
        );
    }

    protected function chunkBytes(): int
    {
        return 2 * 1024 * 1024;
    }

    protected function provision(): void
    {
        if ($this->fixedMachine() !== null) {
            throw new ComputerUnavailable("Fly machine [{$this->fixedMachine()}] does not exist.");
        }

        if ($this->org() !== null) {
            $this->ensureApp();
        }

        $config = [
            'image' => (string) ($this->config['image'] ?? 'ubuntu:26.04'),
            'guest' => (array) ($this->config['guest'] ?? ['cpu_kind' => 'shared', 'cpus' => 1, 'memory_mb' => 1024]),
            'metadata' => ['computer_key' => $this->key ?? 'inline', 'computer_name' => $this->name ?? 'default'],
            'init' => ['exec' => ['sleep', 'inf']],
        ];

        $volume = $this->createVolume();

        if ($volume !== null) {
            $config['mounts'] = [['volume' => $volume, 'path' => $this->root()]];
        }

        try {
            $response = $this->api()->post($this->appPath('machines'), array_filter([
                'name' => $this->machineName(),
                'region' => $this->config['region'] ?? null,
                'config' => $config,
            ]));

            $this->ensureOk($response, 'create machine');
        } catch (Throwable $throwable) {
            $this->discardVolume($volume);

            throw $throwable;
        }

        $this->machineId = (string) $response->json('id');
        $this->waitFor('started');
    }

    protected function currentStatus(): Status
    {
        $machine = $this->machine();

        return match ($machine['state'] ?? null) {
            null, 'destroyed', 'destroying' => Status::Missing,
            'started' => Status::Running,
            'suspended' => Status::Suspended,
            default => Status::Stopped,
        };
    }

    protected function resume(): void
    {
        $this->ensureOk($this->api()->post($this->machineEndpoint('start')), 'start');
        $this->waitFor('started');
    }

    protected function halt(): void
    {
        $action = ($this->config['stop'] ?? 'suspend') === 'stop' ? 'stop' : 'suspend';

        $this->ensureOk($this->api()->post($this->machineEndpoint($action)), $action);
        $this->waitFor($action === 'stop' ? 'stopped' : 'suspended');
    }

    protected function remove(): void
    {
        throw_if($this->fixedMachine() !== null, ComputerException::class, 'Refusing to destroy a fly machine set with machine_id.');

        $volume = $this->machine()['config']['mounts'][0]['volume'] ?? null;

        $endpoint = $this->machineEndpoint('');
        $this->ensureOk($this->api()->delete($endpoint.'?force=true'), 'destroy');
        $this->waitFor('destroyed', missingIsDone: true);
        $this->machineId = null;

        if (is_string($volume) && $volume !== '') {
            $this->ensureOk($this->api()->delete($this->appPath("volumes/{$volume}")), 'delete volume');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function machine(): array
    {
        $id = $this->fixedMachine() ?? $this->machineId;

        if ($id !== null) {
            $response = $this->api()->get($this->appPath("machines/{$id}"));

            if ($response->status() === 404) {
                return [];
            }

            $this->ensureOk($response, 'get machine');

            return (array) $response->json();
        }

        $response = $this->api()->get($this->appPath('machines'));

        if ($response->status() === 404 && $this->org() !== null) {
            return [];
        }

        $this->ensureOk($response, 'list machines');

        foreach ((array) $response->json() as $machine) {
            if (($machine['name'] ?? null) === $this->machineName() && ! in_array($machine['state'] ?? null, ['destroyed', 'destroying'], true)) {
                $this->machineId = (string) $machine['id'];

                return $machine;
            }
        }

        return [];
    }

    private function ensureApp(): void
    {
        $app = (string) $this->config['app'];

        if ($this->api()->get('/apps/'.rawurlencode($app))->status() !== 404) {
            return;
        }

        $response = $this->api()->post('/apps', ['app_name' => $app, 'org_slug' => $this->org()]);

        if ($response->status() !== 409) {
            $this->ensureOk($response, 'create app');
        }
    }

    private function org(): ?string
    {
        $org = $this->config['org'] ?? null;

        return is_string($org) && $org !== '' ? $org : null;
    }

    private function createVolume(): ?string
    {
        $size = $this->config['volume_gb'] ?? null;

        if ($size === null) {
            return null;
        }

        $response = $this->api()->post($this->appPath('volumes'), array_filter([
            'name' => $this->volumeName(),
            'region' => $this->config['region'] ?? null,
            'size_gb' => (int) $size,
        ]));

        $this->ensureOk($response, 'create volume');

        return (string) $response->json('id');
    }

    private function discardVolume(?string $volume): void
    {
        if ($volume === null) {
            return;
        }

        try {
            $this->ensureOk($this->api()->delete($this->appPath("volumes/{$volume}")), 'delete volume');
        } catch (Throwable) {
        }
    }

    private function waitFor(string $state, bool $missingIsDone = false): void
    {
        $response = $this->api(75)->get($this->machineEndpoint('wait'), ['state' => $state, 'timeout' => 60]);

        if ($missingIsDone && $response->status() === 404) {
            return;
        }

        $this->ensureOk($response, "wait for {$state}");
    }

    private function fixedMachine(): ?string
    {
        $id = $this->config['machine_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private function machineEndpoint(string $action): string
    {
        $id = $this->fixedMachine() ?? $this->machineId ?? ($this->machine()['id'] ?? null);

        if ($id === null) {
            throw new ComputerUnavailable("Fly machine [{$this->machineName()}] does not exist.");
        }

        return rtrim($this->appPath("machines/{$id}/{$action}"), '/');
    }

    private function appPath(string $path): string
    {
        return '/apps/'.rawurlencode((string) $this->config['app'])."/{$path}";
    }

    private function api(int $timeout = 30): PendingRequest
    {
        $token = (string) $this->config['token'];

        return Http::baseUrl(self::API)
            ->withHeaders(['Authorization' => str_starts_with($token, 'FlyV1 ') ? $token : "Bearer {$token}"])
            ->acceptJson()
            ->timeout($timeout);
    }

    private function isTimeout(ConnectionException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'curl error 28')
            || str_contains($message, 'timed out')
            || str_contains($message, 'timeout');
    }

    private function ensureOk(Response $response, string $action): void
    {
        if ($response->failed()) {
            throw new ComputerUnavailable("Fly {$action} failed ({$response->status()}): ".substr($this->clean($response->body()), 0, 500));
        }
    }

    private function clean(string $message): string
    {
        return str_replace((string) $this->config['token'], '[redacted]', $this->redact($message));
    }
}
