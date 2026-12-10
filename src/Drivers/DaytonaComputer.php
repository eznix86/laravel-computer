<?php

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Contracts\HasLifecycle;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Drivers\Concerns\StartsAndStops;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Support\Shell;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

class DaytonaComputer extends MachineDriver implements Diagnosable, HasLifecycle
{
    use StartsAndStops;

    public const string API = 'https://app.daytona.io/api';

    public const string ROOT = '/home/daytona/workspace';

    public const string SDK_VERSION = '0.170.0';

    public const int WAIT_ATTEMPTS = 300;

    private const array PENDING = ['creating', 'restoring', 'starting', 'stopping', 'pending_build', 'building_snapshot', 'pulling_snapshot', 'archiving', 'resizing', 'snapshotting', 'forking', 'pausing', 'resuming'];

    private const array FAILED = ['error', 'build_failed'];

    /**
     * @var array<string, mixed>
     */
    private array $sandbox = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name)
    {
        throw_if(blank($config['key'] ?? null), ComputerException::class, "The daytona driver needs a 'key'.");
        throw_if(filled($config['snapshot'] ?? null) && filled($config['image'] ?? null), ComputerException::class, "The daytona driver takes a 'snapshot' or an 'image', not both.");

        parent::__construct($config, $key, $name);
    }

    public function diagnose(): array
    {
        try {
            $response = $this->api(15)->get('/sandbox', ['limit' => 1]);
        } catch (ConnectionException $connectionException) {
            return [Check::fail('daytona api', $this->clean('Could not reach the Daytona API: '.$connectionException->getMessage()))];
        }

        return [$response->successful()
            ? Check::pass('daytona api', $this->baseUrl())
            : Check::fail('daytona api', "The Daytona API answered {$response->status()}. Check 'key' and 'url'.")];
    }

    public function sandboxName(): string
    {
        return $this->resourceName();
    }

    protected function execute(array $command, ?string $input, int $timeout): ProcessResult
    {
        $folder = $input === null ? null : '/tmp/.computer-stdin-'.bin2hex(random_bytes(8));
        $stdin = $folder === null ? null : "{$folder}/input";
        $session = 'computer-'.bin2hex(random_bytes(8));

        try {
            if ($folder !== null) {
                $this->putInput($folder, (string) $stdin, (string) $input);
            }

            return $this->runInSession($session, $this->framed(Shell::join($command).($stdin === null ? '' : ' < '.Shell::quote($stdin))), $timeout);
        } catch (ConnectionException $connectionException) {
            if ($this->isTimeout($connectionException)) {
                return new ProcessResult('', '', 124, true);
            }

            throw new ComputerUnavailable($this->clean("Daytona exec failed: {$connectionException->getMessage()}"), previous: $connectionException);
        } finally {
            $this->cleanUp($session, $folder);
        }
    }

    protected function root(): string
    {
        return rtrim((string) (filled($this->config['root'] ?? null) ? $this->config['root'] : self::ROOT), '/') ?: '/';
    }

    protected function readFile(string $path): string
    {
        $response = $this->toolbox()->get('/files/download', ['path' => $this->machinePath($path)]);

        throw_if($response->status() === 404, ComputerException::class, "File [{$path}] does not exist.");
        $this->ensureOk($response, 'read file');

        return $response->body();
    }

    protected function writeFile(string $path, string $contents): void
    {
        $response = $this->toolbox(120)
            ->attach('file', $contents, basename($path))
            ->post('/files/upload-v2?'.http_build_query(['path' => $this->machinePath($path)]));

        throw_if($response->failed(), ComputerException::class, $this->clean("Could not write [{$path}]: Daytona answered {$response->status()}."));
    }

    protected function listDirectory(string $path): array
    {
        $response = $this->toolbox()->get('/files', ['path' => $this->machinePath($path)]);

        throw_if($response->status() === 404, ComputerException::class, "Directory [{$path}] does not exist.");
        $this->ensureOk($response, 'list files');

        $entries = [];

        foreach ((array) $response->json() as $file) {
            $relative = $this->joinPath($path, (string) $file['name']);
            $entries[] = $file['isDir']
                ? new FileEntry($relative, FileEntry::DIRECTORY)
                : new FileEntry($relative, FileEntry::FILE, (int) $file['size']);
        }

        return $entries;
    }

    protected function pathExists(string $path): bool
    {
        $response = $this->toolbox()->get('/files/info', ['path' => $this->machinePath($path)]);

        if ($response->status() === 404) {
            return false;
        }

        $this->ensureOk($response, 'inspect file');

        return true;
    }

    protected function deletePath(string $path): void
    {
        $response = $this->toolbox()->delete('/files?'.http_build_query(['path' => $this->machinePath($path), 'recursive' => 'true']));

        if ($response->status() !== 404) {
            $this->ensureOk($response, 'delete file');
        }
    }

    protected function provision(): void
    {
        $body = array_filter([
            'name' => $this->sandboxName(),
            'labels' => ['computer_key' => $this->key ?? 'inline', 'computer_name' => $this->name ?? 'default'],
            'snapshot' => $this->config['snapshot'] ?? null,
            'buildInfo' => filled($this->config['image'] ?? null) ? ['dockerfileContent' => 'FROM '.$this->config['image']] : null,
            'target' => $this->config['target'] ?? null,
            'cpu' => $this->integer('cpu'),
            'memory' => $this->integer('memory'),
            'disk' => $this->integer('disk'),
            'autoStopInterval' => $this->integer('auto_stop'),
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        $response = $this->api(60)->post('/sandbox', $body);
        $this->ensureOk($response, 'create sandbox');

        $this->sandbox = (array) $response->json();
        $this->waitFor('started');

        $folder = $this->toolboxClient()->post('/files/folder?'.http_build_query(['path' => $this->root(), 'mode' => '0755']));
        $this->ensureOk($folder, 'create root folder');
    }

    protected function currentStatus(): Status
    {
        $sandbox = $this->settled();

        return match ($sandbox['state'] ?? null) {
            null, 'destroyed', 'destroying' => Status::Missing,
            'started' => Status::Running,
            'paused' => Status::Suspended,
            default => Status::Stopped,
        };
    }

    protected function resume(): void
    {
        $this->ensureOk($this->api()->post($this->sandboxPath('start')), 'start sandbox');
        $this->waitFor('started');
    }

    protected function halt(): void
    {
        $this->ensureOk($this->api()->post($this->sandboxPath('stop')), 'stop sandbox');
        $this->waitFor('stopped');
    }

    protected function remove(): void
    {
        $this->ensureOk($this->api()->delete($this->sandboxPath('')), 'delete sandbox');
        $this->waitFor('destroyed', missingIsDone: true);
        $this->sandbox = [];
    }

    private function putInput(string $folder, string $path, string $input): void
    {
        $this->ensureOk($this->toolbox()->post('/files/folder?'.http_build_query(['path' => $folder, 'mode' => '0700'])), 'create input folder');

        $upload = $this->toolbox(60)->attach('file', $input, 'stdin')->post('/files/upload-v2?'.http_build_query(['path' => $path]));
        $this->ensureOk($upload, 'upload input');
    }

    private function runInSession(string $session, string $command, int $timeout): ProcessResult
    {
        $toolbox = $this->toolbox($timeout + 15);

        $this->ensureOk($toolbox->post('/process/session', ['sessionId' => $session]), 'create session');

        $started = $toolbox->post("/process/session/{$session}/exec", ['command' => $command, 'runAsync' => true]);
        $this->ensureOk($started, 'exec');

        $path = "/process/session/{$session}/command/{$started->json('cmdId')}";
        $deadline = microtime(true) + $timeout;

        for ($attempt = 0; $attempt < max(1, $timeout * 4); $attempt++) {
            $poll = $toolbox->get($path);
            $this->ensureOk($poll, 'poll command');

            $exitCode = $poll->json('exitCode');

            if ($exitCode !== null) {
                return $this->output($toolbox->get("{$path}/logs"), (int) $exitCode);
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            Sleep::for(250)->milliseconds();
        }

        return new ProcessResult('', '', 124, true);
    }

    private function framed(string $command): string
    {
        return $command."; code=\$?; printf '\\n'; printf '\\n' >&2; (exit \$code)";
    }

    private function output(Response $logs, int $exitCode): ProcessResult
    {
        $this->ensureOk($logs, 'read logs');

        $json = $logs->json();

        throw_unless(is_array($json), ComputerUnavailable::class, 'Daytona returned logs without separate streams.');

        return new ProcessResult(
            $this->withoutFrame((string) ($json['stdout'] ?? '')),
            $this->withoutFrame((string) ($json['stderr'] ?? '')),
            $exitCode,
        );
    }

    private function withoutFrame(string $stream): string
    {
        return str_ends_with($stream, "\n") ? substr($stream, 0, -1) : $stream;
    }

    private function cleanUp(string $session, ?string $folder): void
    {
        try {
            $toolbox = $this->toolboxClient();
            $toolbox->delete("/process/session/{$session}");

            if ($folder !== null) {
                $toolbox->delete('/files?'.http_build_query(['path' => $folder, 'recursive' => 'true']));
            }
        } catch (Throwable) {
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(): array
    {
        $response = $this->api()->get('/sandbox/'.rawurlencode($this->sandboxName()));

        if ($response->status() === 404) {
            return $this->sandbox = [];
        }

        $this->ensureOk($response, 'get sandbox');

        return $this->sandbox = (array) $response->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function settled(): array
    {
        for ($attempt = 0; $attempt < self::WAIT_ATTEMPTS; $attempt++) {
            $sandbox = $this->fetch();

            if (! in_array($sandbox['state'] ?? null, self::PENDING, true)) {
                return $sandbox;
            }

            Sleep::for(1)->second();
        }

        throw new ComputerUnavailable("Daytona sandbox [{$this->sandboxName()}] stays in state [{$this->sandbox['state']}].");
    }

    private function waitFor(string $state, bool $missingIsDone = false): void
    {
        for ($attempt = 0; $attempt < self::WAIT_ATTEMPTS; $attempt++) {
            $sandbox = $this->fetch();
            $current = $sandbox['state'] ?? null;

            if ($current === $state || ($missingIsDone && ($current === null || $current === 'destroyed'))) {
                return;
            }

            if (in_array($current, self::FAILED, true)) {
                throw new ComputerUnavailable($this->clean("Daytona sandbox [{$this->sandboxName()}] is in state [{$current}]: ".($sandbox['errorReason'] ?? 'no reason given')));
            }

            throw_if($current === null || $current === 'destroyed', ComputerUnavailable::class, "Daytona sandbox [{$this->sandboxName()}] does not exist.");

            Sleep::for(1)->second();
        }

        throw new ComputerUnavailable("Daytona sandbox [{$this->sandboxName()}] did not reach state [{$state}] in time.");
    }

    private function sandboxPath(string $action): string
    {
        return rtrim('/sandbox/'.rawurlencode($this->sandboxName()).'/'.$action, '/');
    }

    private function toolbox(int $timeout = 30): PendingRequest
    {
        if (! $this->ready) {
            $this->boot();
        }

        return $this->toolboxClient($timeout);
    }

    private function toolboxClient(int $timeout = 30): PendingRequest
    {
        $base = rtrim((string) ($this->sandbox['toolboxProxyUrl'] ?? ''), '/');

        throw_if($base === '' || blank($this->sandbox['id'] ?? null), ComputerUnavailable::class, "Daytona sandbox [{$this->sandboxName()}] has no toolbox URL.");

        return $this->client("{$base}/{$this->sandbox['id']}", $timeout);
    }

    private function api(int $timeout = 30): PendingRequest
    {
        return $this->client($this->baseUrl(), $timeout);
    }

    private function client(string $url, int $timeout): PendingRequest
    {
        return Http::baseUrl($url)
            ->withToken((string) $this->config['key'])
            ->withHeaders(['X-Daytona-SDK-Version' => self::SDK_VERSION])
            ->acceptJson()
            ->timeout($timeout);
    }

    private function baseUrl(): string
    {
        return rtrim((string) (filled($this->config['url'] ?? null) ? $this->config['url'] : self::API), '/');
    }

    private function integer(string $key): ?int
    {
        return filled($this->config[$key] ?? null) ? (int) $this->config[$key] : null;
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
            throw new ComputerUnavailable("Daytona {$action} failed ({$response->status()}): ".substr($this->clean($response->body()), 0, 500));
        }
    }

    private function clean(string $message): string
    {
        return str_replace((string) $this->config['key'], '[redacted]', $this->redact($message));
    }
}
