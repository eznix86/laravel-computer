<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class FakeFlyApi
{
    /** @var array<string, array<string, mixed>> */
    public array $machines = [];

    /** @var array<string, array<string, mixed>> */
    public array $volumes = [];

    public bool $execTimesOut = false;

    public bool $execConnectionDrops = false;

    public ?string $execConnectionError = null;

    public ?int $failWith = null;

    public ?string $failBody = null;

    /** @var list<string> */
    public array $calls = [];

    public bool $failMachineCreate = false;

    public bool $failVolumeDelete = false;

    /** @var list<string>|null */
    public ?array $apps = null;

    /** @var list<array<string, mixed>> */
    public array $createdApps = [];

    public function __construct(public FakeMachine $machine = new FakeMachine) {}

    public static function install(FakeMachine $machine = new FakeMachine): self
    {
        $api = new self($machine);

        Http::fake(fn (Request $request): mixed => $api->handle($request));

        return $api;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addMachine(array $attributes): string
    {
        $id = $attributes['id'] ?? bin2hex(random_bytes(7));
        $this->machines[$id] = $attributes + ['id' => $id, 'state' => 'started', 'config' => []];

        return $id;
    }

    public function handle(Request $request): mixed
    {
        if ($this->failWith !== null) {
            return Http::response($this->failBody ?? ['error' => 'failed'], $this->failWith);
        }

        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $method = $request->method();
        $this->calls[] = "{$method} {$path}";

        if ($path === '/v1/apps' && $method === 'POST') {
            $this->createdApps[] = $request->data();
            $this->apps[] = (string) $request->data()['app_name'];

            return Http::response(['id' => bin2hex(random_bytes(8)), 'created_at' => time() * 1000], 201);
        }

        if (preg_match('#^/v1/apps/([^/]+)#', $path, $app) && $this->apps !== null && ! in_array(rawurldecode($app[1]), $this->apps, true)) {
            return Http::response(['error' => 'app not found'], 404);
        }

        if (preg_match('#^/v1/apps/([^/]+)$#', $path, $app)) {
            return Http::response(['name' => rawurldecode($app[1]), 'status' => 'deployed']);
        }

        if (! preg_match('#^/v1/apps/([^/]+)/(machines|volumes)(?:/([^/]+))?(?:/([^/?]+))?$#', $path, $m)) {
            return Http::response(['error' => 'not found'], 404);
        }

        [$resource, $id, $action] = [$m[2], $m[3] ?? null, $m[4] ?? null];

        if ($resource === 'volumes') {
            if ($method === 'POST') {
                $volume = 'vol_'.bin2hex(random_bytes(6));
                $this->volumes[$volume] = $request->data() + ['id' => $volume];

                return Http::response($this->volumes[$volume]);
            }

            if ($this->failVolumeDelete) {
                return Http::response(['error' => 'volume busy'], 500);
            }

            unset($this->volumes[$id]);

            return Http::response(['id' => $id, 'state' => 'destroyed']);
        }

        if ($id === null) {
            if ($method === 'GET') {
                return Http::response(array_values($this->machines));
            }

            if ($this->failMachineCreate) {
                return Http::response(['error' => 'no capacity'], 500);
            }

            $data = $request->data();
            $machineId = $this->addMachine(['name' => $data['name'], 'region' => $data['region'] ?? null, 'config' => $data['config'], 'state' => 'created']);

            return Http::response($this->machines[$machineId]);
        }

        if (! isset($this->machines[$id])) {
            return Http::response(['error' => 'machine not found'], 404);
        }

        return match ([$method, $action]) {
            ['GET', null] => Http::response($this->machines[$id]),
            ['GET', 'wait'] => $this->transition($id, (string) ($request->data()['state'] ?? 'started')),
            ['POST', 'start'] => $this->transition($id, 'started'),
            ['POST', 'stop'] => $this->transition($id, 'stopped'),
            ['POST', 'suspend'] => $this->transition($id, 'suspended'),
            ['DELETE', null] => $this->destroy($id),
            ['POST', 'exec'] => $this->exec($id, $request->data()),
            default => Http::response(['error' => 'unsupported'], 400),
        };
    }

    private function transition(string $id, string $state): mixed
    {
        $this->machines[$id]['state'] = $state;

        return Http::response(['ok' => true]);
    }

    private function destroy(string $id): mixed
    {
        unset($this->machines[$id]);

        return Http::response(['ok' => true]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function exec(string $id, array $data): mixed
    {
        if ($this->machines[$id]['state'] !== 'started') {
            return Http::response(['error' => 'machine is not running'], 412);
        }

        if ($this->execTimesOut) {
            return Http::response(['error' => 'deadline_exceeded: Post "http://unix/v1/exec": net/http: request canceled (Client.Timeout exceeded while awaiting headers)'], 408);
        }

        if ($this->execConnectionError !== null) {
            return Http::failedConnection($this->execConnectionError);
        }

        if ($this->execConnectionDrops) {
            return Http::failedConnection('Operation timed out');
        }

        $result = ($this->machine)($data['command'], $data['stdin'] ?? null);

        return Http::response(['stdout' => $result->stdout, 'stderr' => $result->stderr, 'exit_code' => $result->exitCode]);
    }
}
