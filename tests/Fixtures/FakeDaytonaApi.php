<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class FakeDaytonaApi
{
    public const string TOOLBOX = 'https://proxy.daytona.test/toolbox';

    /** @var array<string, array<string, mixed>> */
    public array $sandboxes = [];

    /** @var array<string, string> */
    public array $files = [];

    /** @var array<string, true> */
    public array $directories = [];

    /** @var list<array<string, mixed>> */
    public array $executions = [];

    /** @var array<string, array{0: string, 1: string, 2: int|null}> */
    public array $responses = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    public array $sessions = [];

    /** @var list<string> */
    public array $deletedSessions = [];

    /** @var array<string, string> */
    public array $modes = [];

    public bool $failExec = false;

    /** @var list<string> */
    public array $uploadedTo = [];

    public bool $plainLogs = false;

    /** @var list<string> */
    public array $calls = [];

    /** @var list<array<string, string>> */
    public array $headers = [];

    public int $pollsBeforeSettled = 0;

    public bool $execConnectionDrops = false;

    public ?string $execConnectionError = null;

    public ?int $failPollWith = null;

    public int $failPollTimes = PHP_INT_MAX;

    public bool $failRootFolder = false;

    public ?Closure $intercept = null;

    public ?int $failWith = null;

    public ?int $failToolboxWith = null;

    public bool $failCreate = false;

    public ?string $failBody = null;

    public ?string $connectionFails = null;

    public string $prefix = '/api';

    public string $startOutcome = 'started';

    public bool $neverSettles = false;

    public static function install(): self
    {
        $api = new self;

        Http::fake(fn (Request $request): mixed => $api->handle($request));

        return $api;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addSandbox(array $attributes): string
    {
        $id = $attributes['id'] ?? bin2hex(random_bytes(8));
        $this->sandboxes[$id] = $attributes + ['id' => $id, 'state' => 'started', 'toolboxProxyUrl' => self::TOOLBOX, 'labels' => []];

        return $id;
    }

    public function respond(string $needle, string $stdout = '', int $exitCode = 0, string $stderr = ''): static
    {
        $this->responses[$needle] = [$stdout, $stderr, $exitCode];

        return $this;
    }

    public function hang(string $needle): static
    {
        $this->responses[$needle] = ['', '', null];

        return $this;
    }

    public function handle(Request $request): mixed
    {
        $intercepted = $this->intercept instanceof Closure ? ($this->intercept)($request) : null;

        if ($intercepted !== null) {
            return $intercepted;
        }

        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $method = $request->method();
        $this->calls[] = "{$method} {$path}";
        $this->headers[] = ['Authorization' => $request->header('Authorization')[0] ?? '', 'url' => $request->url()];

        if (str_starts_with($path, '/toolbox/')) {
            return $this->toolbox($request, $method, $path);
        }

        if ($this->connectionFails !== null) {
            return Http::failedConnection($this->connectionFails);
        }

        if ($this->failWith !== null) {
            return Http::response($this->failBody ?? ['message' => 'failed'], $this->failWith);
        }

        if (! preg_match('#^'.preg_quote($this->prefix, '#').'/sandbox(?:/([^/]+))?(?:/([^/]+))?$#', $path, $m)) {
            return Http::response(['message' => 'not found'], 404);
        }

        [$name, $action] = [isset($m[1]) ? rawurldecode($m[1]) : null, $m[2] ?? null];

        if ($name === null) {
            return $method === 'POST' ? $this->create($request->data()) : Http::response(['items' => array_values($this->sandboxes)]);
        }

        $id = $this->find($name);

        if ($id === null) {
            return Http::response(['message' => 'Sandbox not found'], 404);
        }

        return match ([$method, $action]) {
            ['GET', null] => $this->show($id),
            ['POST', 'start'] => $this->transition($id, 'started'),
            ['POST', 'stop'] => $this->transition($id, 'stopped'),
            ['DELETE', null] => $this->transition($id, 'destroyed'),
            default => Http::response(['message' => 'unsupported'], 400),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function create(array $data): mixed
    {
        if ($this->failCreate) {
            return Http::response(['message' => 'no capacity'], 500);
        }

        $id = $this->addSandbox($data + ['state' => 'creating']);
        $this->sandboxes[$id]['pending'] = ['started', $this->pollsBeforeSettled];

        return Http::response($this->sandboxes[$id]);
    }

    private function find(string $name): ?string
    {
        foreach ($this->sandboxes as $id => $sandbox) {
            if ($id === $name || ($sandbox['name'] ?? null) === $name) {
                return $id;
            }
        }

        return null;
    }

    private function show(string $id): mixed
    {
        $pending = $this->sandboxes[$id]['pending'] ?? null;

        if ($pending !== null && ! $this->neverSettles) {
            if ($pending[1] <= 0) {
                $this->sandboxes[$id]['state'] = $pending[0];
                unset($this->sandboxes[$id]['pending']);
            } else {
                $this->sandboxes[$id]['pending'][1]--;
            }
        }

        return Http::response($this->visible($id));
    }

    private function transition(string $id, string $state): mixed
    {
        $this->sandboxes[$id]['pending'] = [$state === 'started' ? $this->startOutcome : $state, $this->pollsBeforeSettled];
        $this->sandboxes[$id]['state'] = match ($state) {
            'started' => 'starting',
            'stopped' => 'stopping',
            default => 'destroying',
        };

        if ($state === 'destroyed' && $this->pollsBeforeSettled === 0) {
            unset($this->sandboxes[$id]);

            return Http::response(['ok' => true]);
        }

        return Http::response($this->visible($id));
    }

    /**
     * @return array<string, mixed>
     */
    private function visible(string $id): array
    {
        $sandbox = $this->sandboxes[$id];
        unset($sandbox['pending']);

        return $sandbox;
    }

    private function toolbox(Request $request, string $method, string $path): mixed
    {
        if ($this->failToolboxWith !== null) {
            return Http::response(['message' => 'toolbox failed', 'statusCode' => $this->failToolboxWith], $this->failToolboxWith);
        }

        if (! preg_match('#^/toolbox/([^/]+)(/.+)$#', $path, $m) || ! isset($this->sandboxes[$m[1]])) {
            return Http::response(['message' => 'sandbox not found'], 404);
        }

        if ($this->sandboxes[$m[1]]['state'] !== 'started') {
            return Http::response(['message' => 'sandbox is not running'], 400);
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $file = (string) ($query['path'] ?? '');

        if (preg_match('#^/process/session/([^/]+)(?:/exec|/command/([^/]+)(/logs)?)?$#', $m[2], $session)) {
            return $this->session($method, rawurldecode($session[1]), $session[2] ?? null, isset($session[3]), $m[2], $request->data());
        }

        return match ([$method, $m[2]]) {
            ['POST', '/process/session'] => $this->openSession((string) $request['sessionId']),
            ['GET', '/files/download'] => isset($this->files[$file]) ? Http::response($this->files[$file], 200, ['Content-Type' => 'application/octet-stream']) : Http::response(['message' => 'file not found'], 404),
            ['POST', '/files/upload-v2'] => $this->upload($request, $file),
            ['GET', '/files'] => $this->listing($file),
            ['GET', '/files/info'] => $this->exists($file) ? Http::response(['name' => basename($file), 'isDir' => isset($this->directories[$file]), 'size' => strlen($this->files[$file] ?? '')]) : Http::response(['message' => 'not found'], 404),
            ['DELETE', '/files'] => $this->remove($file),
            ['POST', '/files/folder'] => $this->folder($file, (string) ($query['mode'] ?? '')),
            default => Http::response(['message' => 'unsupported'], 400),
        };
    }

    private function openSession(string $id): mixed
    {
        $this->sessions[$id] = [];

        return Http::response('', 201);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function session(string $method, string $id, ?string $commandId, bool $logs, string $route, array $data): mixed
    {
        if ($method === 'DELETE') {
            unset($this->sessions[$id]);
            $this->deletedSessions[] = $id;

            return Http::response('', 204);
        }

        if (! isset($this->sessions[$id])) {
            return Http::response(['message' => 'session not found'], 404);
        }

        if (str_ends_with($route, '/exec')) {
            return $this->start($id, $data);
        }

        $command = $this->sessions[$id][$commandId] ?? null;

        if ($command === null) {
            return Http::response(['message' => 'command not found'], 404);
        }

        if (! $logs && $this->failPollWith !== null && $this->failPollTimes-- > 0) {
            return Http::response(['message' => 'poll failed'], $this->failPollWith);
        }

        if ($logs && $this->plainLogs) {
            return Http::response($command['stdout'].$command['stderr'], 200, ['Content-Type' => 'text/plain']);
        }

        return $logs
            ? Http::response(['output' => $command['stdout'].$command['stderr'], 'stdout' => $command['stdout'], 'stderr' => $command['stderr']])
            : Http::response(['id' => $commandId, 'command' => $command['command'], 'exitCode' => $command['exitCode']]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function start(string $id, array $data): mixed
    {
        if ($this->execConnectionError !== null) {
            return Http::failedConnection($this->execConnectionError);
        }

        if ($this->execConnectionDrops) {
            return Http::failedConnection('Operation timed out');
        }

        if ($this->failExec) {
            return Http::response(['message' => 'exec refused'], 500);
        }

        $command = (string) $data['command'];
        $stdin = preg_match("# < '([^']+)'; code=#", $command, $match) ? ($this->files[$match[1]] ?? null) : null;
        $this->executions[] = ['command' => $command, 'stdin' => $stdin, 'stdinPath' => $match[1] ?? null, 'async' => $data['runAsync'] ?? false];

        $outcome = ['', '', 0];

        foreach ($this->responses as $needle => $response) {
            if (str_contains($command."\n".$stdin, $needle)) {
                $outcome = $response;
            }
        }

        $commandId = bin2hex(random_bytes(4));
        $frame = str_contains($command, "printf '\\n'") ? "\n" : '';
        $this->sessions[$id][$commandId] = ['command' => $command, 'stdout' => $this->daemonLine($outcome[0].$frame), 'stderr' => $this->daemonLine($outcome[1].$frame), 'exitCode' => $outcome[2]];

        return Http::response(['cmdId' => $commandId], 202);
    }

    private function daemonLine(string $stream): string
    {
        return $stream === '' || str_ends_with($stream, "\n") ? $stream : $stream."\n";
    }

    private function upload(Request $request, string $file): mixed
    {
        $part = collect($request->data())->first(fn (array $part): bool => $part['name'] === 'file');

        $this->files[$file] = (string) $part['contents'];
        $this->uploadedTo[] = $file;
        $this->directories[dirname($file)] = true;

        return Http::response(['name' => basename($file), 'path' => $file, 'type' => 'file']);
    }

    private function listing(string $directory): mixed
    {
        if (! isset($this->directories[$directory])) {
            return Http::response(['message' => 'directory not found'], 404);
        }

        $entries = [];

        foreach ($this->directories as $path => $true) {
            if ($path !== $directory && dirname($path) === $directory) {
                $entries[basename($path)] = ['name' => basename($path), 'isDir' => true, 'size' => 0];
            }
        }

        foreach ($this->files as $path => $contents) {
            if (dirname($path) === $directory) {
                $entries[basename($path)] = ['name' => basename($path), 'isDir' => false, 'size' => strlen($contents)];
            }
        }

        return Http::response(array_values($entries));
    }

    private function exists(string $path): bool
    {
        return isset($this->files[$path]) || isset($this->directories[$path]);
    }

    private function remove(string $path): mixed
    {
        if (! $this->exists($path)) {
            return Http::response(['message' => 'not found'], 404);
        }

        foreach (array_keys($this->files) as $file) {
            if ($file === $path || str_starts_with($file, "{$path}/")) {
                unset($this->files[$file]);
            }
        }

        foreach (array_keys($this->directories) as $directory) {
            if ($directory === $path || str_starts_with($directory, "{$path}/")) {
                unset($this->directories[$directory]);
            }
        }

        return Http::response('', 204);
    }

    private function folder(string $path, string $mode): mixed
    {
        if ($this->failRootFolder && $mode === '0755') {
            return Http::response(['message' => 'cannot create folder'], 500);
        }

        $this->directories[$path] = true;
        $this->modes[$path] = $mode;

        return Http::response('', 201);
    }
}
