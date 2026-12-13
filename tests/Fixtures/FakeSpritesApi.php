<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Closure;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Drivers\SpritesComputer;
use Eznix86\Computer\Support\Script;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class FakeSpritesApi
{
    /** @var array<string, array<string, mixed>> */
    public array $sprites = [];

    public ?Closure $intercept = null;

    public bool $execConnectionDrops = false;

    public ?string $execConnectionError = null;

    public ?int $failWith = null;

    public ?string $failBody = null;

    public int $lingerPolls = 0;

    /** @var list<string> */
    public array $calls = [];

    /** @var list<int> */
    public array $timeouts = [];

    /** @var list<string> */
    public array $bases = [];

    /** @var list<string> */
    public array $modes = [];

    /** @var list<string> */
    public array $authorizations = [];

    public function __construct(public FakeMachine $machine = new FakeMachine(SpritesComputer::DEFAULT_ROOT), public string $token = 'sprites_secret') {}

    public static function install(FakeMachine $machine = new FakeMachine(SpritesComputer::DEFAULT_ROOT), string $token = 'sprites_secret'): self
    {
        $api = new self($machine, $token);

        Http::fake(fn (Request $request): mixed => $api->handle($request));

        return $api;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addSprite(string $name, array $attributes = []): void
    {
        $this->sprites[$name] = $attributes + ['name' => $name, 'status' => 'warm'];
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
        $this->authorizations[] = $request->header('Authorization')[0] ?? '';

        if (($request->header('Authorization')[0] ?? '') !== "Bearer {$this->token}") {
            return Http::response(['error' => 'unauthorized'], 401);
        }

        if ($this->failWith !== null) {
            return Http::response($this->failBody ?? ['error' => 'failed'], $this->failWith);
        }

        if ($path === '/v1/sprites') {
            return $method === 'GET' ? Http::response(['sprites' => array_values($this->sprites)]) : $this->create($request->data());
        }

        if (! preg_match('#^/v1/sprites/([^/]+)(?:/(.+))?$#', $path, $match)) {
            return Http::response(['error' => 'not found'], 404);
        }

        $name = rawurldecode($match[1]);

        if (! isset($this->sprites[$name])) {
            return Http::response(['error' => 'sprite not found'], 404);
        }

        return match ([$method, $match[2] ?? null]) {
            ['GET', null] => $this->show($name),
            ['DELETE', null] => $this->destroy($name),
            ['POST', 'exec'] => $this->exec($name, $this->query($request)),
            ['GET', 'fs/read'] => $this->read($this->query($request)),
            ['PUT', 'fs/write'] => $this->write($request, $this->query($request)),
            ['GET', 'fs/list'] => $this->list($this->query($request)),
            ['DELETE', 'fs/delete'] => $this->deleteFiles($request->data()),
            default => Http::response(['error' => 'unsupported'], 400),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function create(array $data): mixed
    {
        $name = (string) $data['name'];

        if (isset($this->sprites[$name])) {
            return Http::response(['error' => 'sprite already exists'], 409);
        }

        $this->addSprite($name, ['status' => 'running', 'runtime' => $data['runtime'] ?? null]);

        return Http::response($this->sprites[$name], 201);
    }

    private function show(string $name): mixed
    {
        if (($this->sprites[$name]['status'] ?? null) === 'deleting' && $this->lingerPolls-- <= 0) {
            unset($this->sprites[$name]);

            return Http::response(['error' => 'sprite not found'], 404);
        }

        return Http::response(['data' => $this->sprites[$name]] + $this->sprites[$name]);
    }

    private function destroy(string $name): mixed
    {
        if ($this->lingerPolls > 0) {
            $this->sprites[$name]['status'] = 'deleting';
        } else {
            unset($this->sprites[$name]);
        }

        return Http::response('', 204);
    }

    /**
     * @return array{query: array<string, string>, cmd: list<string>}
     */
    private function query(Request $request): array
    {
        $query = ['query' => [], 'cmd' => []];

        foreach (explode('&', (string) parse_url($request->url(), PHP_URL_QUERY)) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');

            if ($key === 'cmd') {
                $query['cmd'][] = rawurldecode($value);
            } else {
                $query['query'][urldecode($key)] = urldecode($value);
            }
        }

        return $query;
    }

    /**
     * @param  array{query: array<string, string>, cmd: list<string>}  $query
     */
    private function exec(string $name, array $query): mixed
    {
        if ($this->execConnectionError !== null) {
            return Http::failedConnection($this->execConnectionError);
        }

        if ($this->execConnectionDrops) {
            return Http::failedConnection('Operation timed out');
        }

        $this->sprites[$name]['status'] = 'running';
        $argv = $query['cmd'];

        if (($argv[2] ?? null) !== Script::contents('sprites-wrapper')) {
            return Http::response('', 200);
        }

        [$base, $timeout, $inner] = [$argv[4], $argv[5], array_slice($argv, 6)];
        $this->timeouts[] = (int) $timeout;
        $this->bases[] = $base;

        $result = $inner[0] === 'mkdir'
            ? new ProcessResult('', '', 0)
            : ($this->machine)($inner, $this->machine->files["{$base}.in"] ?? null);

        $this->machine->files["{$base}.out"] = $result->stdout;
        $this->machine->files["{$base}.err"] = $result->stderr;
        $this->machine->files["{$base}.code"] = $result->timedOut ? "124\n" : "{$result->exitCode}\n";

        return Http::response("\x03\x00", 200);
    }

    /**
     * @param  array{query: array<string, string>, cmd: list<string>}  $query
     */
    private function read(array $query): mixed
    {
        $path = $query['query']['path'];

        if (! isset($this->machine->files[$path])) {
            return Http::response(['error' => "open {$path}: no such file or directory", 'path' => $path], 404);
        }

        return Http::response($this->machine->files[$path], 200);
    }

    /**
     * @param  array{query: array<string, string>, cmd: list<string>}  $query
     */
    private function write(Request $request, array $query): mixed
    {
        $path = $query['query']['path'];
        $this->modes[] = $query['query']['mode'] ?? '';

        for ($dir = dirname($path); $dir !== '/' && $dir !== '.'; $dir = dirname($dir)) {
            $this->machine->directories[$dir] = true;
        }

        $this->machine->files[$path] = $request->body();

        return Http::response(['path' => $path, 'size' => strlen($request->body()), 'mode' => $query['query']['mode'] ?? '644']);
    }

    /**
     * @param  array{query: array<string, string>, cmd: list<string>}  $query
     */
    private function list(array $query): mixed
    {
        $path = $query['query']['path'];

        if (! isset($this->machine->directories[$path])) {
            return Http::response(['error' => "open {$path}: no such file or directory", 'path' => $path], 404);
        }

        $entries = [];

        foreach (array_keys($this->machine->directories) as $directory) {
            if ($directory !== $path && dirname($directory) === $path) {
                $entries[] = ['name' => basename($directory), 'path' => $directory, 'type' => 'directory', 'size' => 4096, 'isDir' => true];
            }
        }

        foreach ($this->machine->files as $file => $contents) {
            if (dirname($file) === $path) {
                $entries[] = ['name' => basename($file), 'path' => $file, 'type' => 'file', 'size' => strlen($contents), 'isDir' => false];
            }
        }

        return Http::response(['path' => $path, 'entries' => $entries === [] ? null : $entries, 'count' => count($entries)]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function deleteFiles(array $data): mixed
    {
        $path = (string) $data['path'];
        $prefix = str_ends_with($path, '*') ? substr($path, 0, -1) : null;
        $deleted = [];

        foreach ([&$this->machine->files, &$this->machine->directories] as &$bucket) {
            foreach (array_keys($bucket) as $entry) {
                if ($entry === $path || str_starts_with($entry, "{$path}/") || ($prefix !== null && str_starts_with($entry, $prefix))) {
                    unset($bucket[$entry]);
                    $deleted[] = $entry;
                }
            }
        }

        return Http::response(['deleted' => $deleted === [] ? null : $deleted, 'count' => count($deleted)]);
    }
}
