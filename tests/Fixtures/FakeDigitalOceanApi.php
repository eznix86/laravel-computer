<?php

declare(strict_types=1);

namespace Eznix86\Computer\Tests\Fixtures;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class FakeDigitalOceanApi
{
    /** @var array<int, array<string, mixed>> */
    public array $droplets = [];

    /** @var array<string, array<string, mixed>> */
    public array $keys = [];

    /** @var list<string> */
    public array $tags = [];

    /** @var list<array<string, mixed>> */
    public array $firewalls = [];

    /** @var list<array<string, mixed>> */
    public array $created = [];

    /** @var list<string> */
    public array $actions = [];

    public int $pollsUntilActive = 0;

    public int $actionPolls = 0;

    public int $statusLagReads = 0;

    /** @var array<int, array{status: string, reads: int}> */
    private array $pendingStatus = [];

    public string $actionOutcome = 'completed';

    /** @var array<int, int> */
    private array $actionPollCounts = [];

    private int $nextActionId = 5000;

    public ?int $failWith = null;

    public ?string $failBody = null;

    public bool $failDropletDelete = false;

    private int $nextId = 1000;

    public static function install(): self
    {
        $api = new self;

        Http::fake(fn (Request $request): mixed => $api->handle($request));

        return $api;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addDroplet(array $attributes): int
    {
        $id = $this->nextId++;
        $this->droplets[$id] = $attributes + ['id' => $id, 'status' => 'active', 'networks' => $this->networks($id)];

        return $id;
    }

    public function handle(Request $request): mixed
    {
        if ($this->failWith !== null) {
            return Http::response($this->failBody ?? ['id' => 'unauthorized', 'message' => 'Unable to authenticate you.'], $this->failWith);
        }

        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/v2'));
        $method = $request->method();
        $data = $request->data();

        return match (true) {
            $path === '/account' => Http::response(['account' => ['email' => 'ops@example.com', 'status' => 'active']]),
            $path === '/tags' && $method === 'POST' => $this->createTag((string) $data['name']),
            $path === '/firewalls' && $method === 'GET' => Http::response(['firewalls' => $this->firewalls]),
            $path === '/firewalls' && $method === 'POST' => $this->createFirewall($data),
            (bool) preg_match('#^/firewalls/([^/]+)$#', $path, $m) => $this->firewall($m[1], $method, $data),
            (bool) preg_match('#^/tags/([^/]+)$#', $path, $m) && $method === 'DELETE' => $this->deleteTag(rawurldecode($m[1])),
            str_starts_with($path, '/account/keys/') && $method === 'DELETE' => $this->deleteKey(rawurldecode(substr($path, 14))),
            $path === '/account/keys' && $method === 'POST' => $this->addKey($data),
            str_starts_with($path, '/account/keys/') => isset($this->keys[rawurldecode(substr($path, 14))])
                ? Http::response(['ssh_key' => $this->keys[rawurldecode(substr($path, 14))]])
                : Http::response(['id' => 'not_found'], 404),
            $path === '/droplets' && $method === 'GET' => Http::response(['droplets' => array_values(array_filter(
                $this->droplets,
                fn (array $droplet): bool => in_array($data['tag_name'] ?? null, $droplet['tags'] ?? [], true),
            ))]),
            $path === '/droplets' && $method === 'POST' => $this->createDroplet($data),
            (bool) preg_match('#^/actions/(\d+)$#', $path, $m) => $this->actionStatus((int) $m[1]),
            (bool) preg_match('#^/droplets/(\d+)/actions$#', $path, $m) => $this->action((int) $m[1], (string) $data['type']),
            (bool) preg_match('#^/droplets/(\d+)$#', $path, $m) => $this->droplet((int) $m[1], $method),
            default => Http::response(['id' => 'not_found'], 404),
        };
    }

    private function createTag(string $name): mixed
    {
        if (in_array($name, $this->tags, true)) {
            return Http::response(['id' => 'unprocessable_entity'], 422);
        }

        $this->tags[] = $name;

        return Http::response(['tag' => ['name' => $name]], 201);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createFirewall(array $data): mixed
    {
        $this->firewalls[] = $data + ['id' => bin2hex(random_bytes(8))];

        return Http::response(['firewall' => end($this->firewalls)], 202);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function firewall(string $id, string $method, array $data): mixed
    {
        foreach ($this->firewalls as $index => $firewall) {
            if ($firewall['id'] !== $id) {
                continue;
            }

            if ($method === 'DELETE') {
                array_splice($this->firewalls, $index, 1);

                return Http::response(null, 204);
            }

            $this->firewalls[$index] = $data + ['id' => $id];

            return Http::response(['firewall' => $this->firewalls[$index]]);
        }

        return Http::response(['id' => 'not_found'], 404);
    }

    private function deleteTag(string $name): mixed
    {
        $this->tags = array_values(array_diff($this->tags, [$name]));

        return Http::response(null, 204);
    }

    private function deleteKey(string $fingerprint): mixed
    {
        unset($this->keys[$fingerprint]);

        return Http::response(null, 204);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function addKey(array $data): mixed
    {
        $parts = explode(' ', (string) ($data['name'] ?? 'added-'.count($this->keys)));
        $fingerprint = end($parts);
        $this->keys[$fingerprint] = $data + ['fingerprint' => $fingerprint];

        return Http::response(['ssh_key' => $this->keys[$fingerprint]], 201);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createDroplet(array $data): mixed
    {
        $this->created[] = $data;
        $id = $this->addDroplet(['name' => $data['name'], 'tags' => $data['tags'] ?? [], 'status' => 'new']);

        return Http::response(['droplet' => $this->droplets[$id]], 202);
    }

    private function droplet(int $id, string $method): mixed
    {
        if (! isset($this->droplets[$id])) {
            return Http::response(['id' => 'not_found'], 404);
        }

        if ($method === 'DELETE') {
            if ($this->failDropletDelete) {
                return Http::failedConnection('Connection refused');
            }

            unset($this->droplets[$id]);

            return Http::response(null, 204);
        }

        if (isset($this->pendingStatus[$id]) && $this->pendingStatus[$id]['reads']-- <= 0) {
            $this->droplets[$id]['status'] = $this->pendingStatus[$id]['status'];
            unset($this->pendingStatus[$id]);
        }

        if ($this->droplets[$id]['status'] === 'new' && $this->pollsUntilActive-- <= 0) {
            $this->droplets[$id]['status'] = 'active';
        }

        return Http::response(['droplet' => $this->droplets[$id]]);
    }

    private function action(int $id, string $type): mixed
    {
        $this->actions[] = $type;
        $actionId = $this->nextActionId++;
        $this->actionPollCounts[$actionId] = 0;

        if ($this->actionOutcome === 'completed') {
            $target = $type === 'power_off' ? 'off' : 'active';

            if ($this->statusLagReads > 0) {
                $this->pendingStatus[$id] = ['status' => $target, 'reads' => $this->statusLagReads];
            } else {
                $this->droplets[$id]['status'] = $target;
            }
        }

        return Http::response(['action' => ['id' => $actionId, 'type' => $type, 'status' => 'in-progress']], 201);
    }

    private function actionStatus(int $id): mixed
    {
        $status = match (true) {
            $this->actionOutcome === 'stuck' => 'in-progress',
            $this->actionPolls > $this->actionPollCounts[$id]++ => 'in-progress',
            default => $this->actionOutcome,
        };

        return Http::response(['action' => ['id' => $id, 'status' => $status]]);
    }

    /**
     * @return array{v4: list<array{ip_address: string, type: string}>}
     */
    private function networks(int $id): array
    {
        return ['v4' => [
            ['ip_address' => '10.110.0.'.($id % 250), 'type' => 'private'],
            ['ip_address' => '203.0.113.'.($id % 250), 'type' => 'public'],
        ]];
    }
}
