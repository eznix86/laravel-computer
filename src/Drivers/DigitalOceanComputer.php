<?php

declare(strict_types=1);

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Contracts\HasLifecycle;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Drivers\Concerns\StartsAndStops;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Exceptions\MissingDependency;
use Eznix86\Computer\Hosts\SshConnector;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\Common\PublicKey;
use phpseclib3\Crypt\PublicKeyLoader;
use Throwable;

class DigitalOceanComputer extends MachineDriver implements Diagnosable, HasLifecycle
{
    use StartsAndStops;

    public const string API = 'https://api.digitalocean.com/v2';

    public const array ANYWHERE = ['0.0.0.0/0', '::/0'];

    private ?int $dropletId = null;

    private ?Host $connection = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $cached = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name, private readonly SshConnector $ssh)
    {
        foreach (['token', 'key'] as $required) {
            throw_if(blank($config[$required] ?? null), ComputerException::class, "The digitalocean driver needs a '{$required}'.");
        }

        throw_unless(class_exists(PublicKeyLoader::class), MissingDependency::package('phpseclib/phpseclib:^3.0', 'DigitalOcean computers'));

        parent::__construct($config, $key, $name);
    }

    public function diagnose(): array
    {
        return [$this->keyCheck(), $this->apiCheck()];
    }

    public function dropletName(): string
    {
        return $this->resourceName();
    }

    public function tag(): string
    {
        return substr('computer-'.preg_replace('/[^a-z0-9-]/', '-', strtolower($this->key ?? 'inline')), 0, 255);
    }

    protected function execute(array $command, ?string $input, int $timeout): ProcessResult
    {
        return $this->connection()->run($command, $input, $timeout);
    }

    protected function provision(): void
    {
        $this->ensureTag();
        $this->ensureFirewall();

        $response = $this->api()->post('/droplets', array_filter([
            'name' => $this->dropletName(),
            'region' => (string) ($this->config['region'] ?? 'fra1'),
            'size' => (string) ($this->config['size'] ?? 's-1vcpu-1gb'),
            'image' => (string) ($this->config['image'] ?? 'ubuntu-26-04-x64'),
            'ssh_keys' => [$this->ensureSshKey()],
            'tags' => [$this->tag()],
            'vpc_uuid' => $this->config['vpc_uuid'] ?? null,
            'public_networking' => $this->publicNetworking() ? null : false,
            'monitoring' => false,
        ], fn (mixed $value): bool => $value !== null));

        $this->ensureOk($response, 'create droplet');
        $this->dropletId = (int) $response->json('droplet.id');

        try {
            $this->waitFor('active');
            $this->waitForSsh();

            $mkdir = $this->connection()->run(['mkdir', '-p', $this->root()]);

            throw_unless($mkdir->successful(), ComputerUnavailable::class, $this->clean("Could not create the root [{$this->root()}] on droplet [{$this->dropletName()}]."));
        } catch (Throwable $throwable) {
            $this->discardDroplet($this->dropletId);

            throw $throwable;
        }
    }

    protected function currentStatus(): Status
    {
        return match ($this->droplet(fresh: true)['status'] ?? null) {
            null => Status::Missing,
            'new', 'active' => Status::Running,
            default => Status::Stopped,
        };
    }

    protected function resume(): void
    {
        $this->action('power_on', 'active');
        $this->waitForSsh();
    }

    protected function halt(): void
    {
        $this->action('power_off', 'off');
        $this->connection = null;
    }

    protected function remove(): void
    {
        $id = $this->id();
        $this->ensureOk($this->api()->delete("/droplets/{$id}"), 'destroy');
        $this->dropletId = null;
        $this->cached = null;
        $this->connection = null;

        if ($this->waitForGone($id) !== []) {
            return;
        }

        $this->removeFirewall();
        $this->ensureOk($this->api()->delete('/tags/'.rawurlencode($this->tag())), 'delete tag');
        $this->removeSshKey();
    }

    private function apiCheck(): Check
    {
        try {
            $response = $this->api(15)->get('/account');
        } catch (ConnectionException $connectionException) {
            return Check::fail('digitalocean api', $this->clean("Could not reach the DigitalOcean API: {$connectionException->getMessage()}"));
        }

        return $response->successful()
            ? Check::pass('digitalocean api', 'account ['.$response->json('account.email').']')
            : Check::fail('digitalocean api', "The DigitalOcean API answered {$response->status()}. Check 'token'.");
    }

    private function keyCheck(): Check
    {
        try {
            return Check::pass('digitalocean key', 'fingerprint ['.$this->publicKey()->getFingerprint('md5').']');
        } catch (Throwable $throwable) {
            return Check::fail('digitalocean key', "Could not load the private key in 'key': {$throwable->getMessage()}");
        }
    }

    private function connection(): Host
    {
        return $this->connection ??= $this->ssh->connect([
            'host' => $this->address(),
            'port' => 22,
            'username' => 'root',
            'key' => $this->config['key'],
            'passphrase' => $this->config['passphrase'] ?? null,
            'connect_timeout' => 10,
        ]);
    }

    private function address(): string
    {
        $type = $this->publicNetworking() ? 'public' : 'private';

        foreach ((array) ($this->droplet()['networks']['v4'] ?? []) as $network) {
            if (($network['type'] ?? null) === $type) {
                return (string) $network['ip_address'];
            }
        }

        throw new ComputerUnavailable("Droplet [{$this->dropletName()}] has no {$type} IPv4 address.");
    }

    private function waitForSsh(): void
    {
        $deadline = Date::now()->addSeconds($this->bootTimeout());

        while (true) {
            try {
                if ($this->connection()->run(['true'], timeout: 10)->successful()) {
                    return;
                }
            } catch (ComputerUnavailable $computerUnavailable) {
                $this->connection = null;

                throw_if(Date::now()->greaterThanOrEqualTo($deadline), ComputerUnavailable::class, "Droplet [{$this->dropletName()}] did not accept SSH: {$computerUnavailable->getMessage()}");
            }

            throw_if(Date::now()->greaterThanOrEqualTo($deadline), ComputerUnavailable::class, "Droplet [{$this->dropletName()}] did not accept SSH in time.");

            Sleep::for(3)->seconds();
        }
    }

    private function waitFor(string $status): void
    {
        $deadline = Date::now()->addSeconds($this->bootTimeout());

        while (($this->droplet(fresh: true)['status'] ?? null) !== $status) {
            throw_if(Date::now()->greaterThanOrEqualTo($deadline), ComputerUnavailable::class, "Droplet [{$this->dropletName()}] did not reach [{$status}] in time.");

            Sleep::for(3)->seconds();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function waitForGone(int $id): array
    {
        $deadline = Date::now()->addSeconds($this->bootTimeout());

        while (true) {
            $response = $this->api()->get('/droplets', ['tag_name' => $this->tag(), 'per_page' => 200]);
            $this->ensureOk($response, 'list droplets');
            $droplets = array_values((array) $response->json('droplets'));

            if (! in_array($id, array_column($droplets, 'id'), true)) {
                return $droplets;
            }

            throw_if(Date::now()->greaterThanOrEqualTo($deadline), ComputerUnavailable::class, "Droplet [{$this->dropletName()}] did not go away in time.");

            Sleep::for(3)->seconds();
        }
    }

    private function removeFirewall(): void
    {
        $id = $this->firewallId();

        if ($id !== null) {
            $this->ensureOk($this->api()->delete("/firewalls/{$id}"), 'delete firewall');
        }
    }

    private function discardDroplet(int $id): void
    {
        $this->dropletId = null;
        $this->cached = null;
        $this->connection = null;

        try {
            $this->api()->delete("/droplets/{$id}");
        } catch (Throwable) {
        }
    }

    private function removeSshKey(): void
    {
        $fingerprint = (string) $this->publicKey()->getFingerprint('md5');
        $response = $this->api()->get("/account/keys/{$fingerprint}");

        if ($response->successful() && (string) $response->json('ssh_key.name') === $this->sshKeyName($fingerprint)) {
            $this->ensureOk($this->api()->delete("/account/keys/{$fingerprint}"), 'delete ssh key');
        }
    }

    private function action(string $type, string $expected): void
    {
        $response = $this->api()->post("/droplets/{$this->id()}/actions", ['type' => $type]);
        $this->ensureOk($response, $type);

        $actionId = (int) $response->json('action.id');
        $started = Date::now();
        $deadline = $started->copy()->addSeconds($this->actionTimeout());

        while (true) {
            $poll = $this->api()->get("/actions/{$actionId}");
            $this->ensureOk($poll, "{$type} status");
            $status = (string) $poll->json('action.status');

            if ($status === 'completed') {
                break;
            }

            $elapsed = (int) $started->diffInSeconds(Date::now());

            throw_if($status === 'errored', ComputerUnavailable::class, "Droplet [{$this->dropletName()}] action [{$type}] ended with status [errored].");
            throw_if(Date::now()->greaterThanOrEqualTo($deadline), ComputerUnavailable::class, "Droplet [{$this->dropletName()}] action [{$type}] did not finish in time after {$elapsed} seconds.");

            Sleep::for(3)->seconds();
        }

        $actual = $this->droplet(fresh: true)['status'] ?? null;

        while ($actual !== $expected && Date::now()->lessThan($deadline)) {
            Sleep::for(2)->seconds();
            $actual = $this->droplet(fresh: true)['status'] ?? null;
        }

        throw_if($actual !== $expected, ComputerUnavailable::class, "Droplet [{$this->dropletName()}] is [{$actual}] after [{$type}], expected [{$expected}].");
    }

    /**
     * @return array<string, mixed>
     */
    private function droplet(bool $fresh = false): array
    {
        if ($this->cached !== null && ! $fresh) {
            return $this->cached;
        }

        if ($this->dropletId !== null) {
            $response = $this->api()->get("/droplets/{$this->dropletId}");

            if ($response->status() === 404) {
                $this->dropletId = null;

                return $this->cached = [];
            }

            $this->ensureOk($response, 'get droplet');

            return $this->cached = (array) $response->json('droplet');
        }

        $response = $this->api()->get('/droplets', ['tag_name' => $this->tag(), 'per_page' => 200]);
        $this->ensureOk($response, 'list droplets');

        foreach ((array) $response->json('droplets') as $droplet) {
            if (($droplet['name'] ?? null) === $this->dropletName()) {
                $this->dropletId = (int) $droplet['id'];

                return $this->cached = $droplet;
            }
        }

        return $this->cached = [];
    }

    private function id(): int
    {
        return $this->dropletId ?? (int) ($this->droplet()['id'] ?? throw new ComputerUnavailable("Droplet [{$this->dropletName()}] does not exist."));
    }

    private function ensureSshKey(): string
    {
        $public = $this->publicKey();
        $fingerprint = (string) $public->getFingerprint('md5');

        if ($this->api()->get("/account/keys/{$fingerprint}")->successful()) {
            return $fingerprint;
        }

        $response = $this->api()->post('/account/keys', [
            'name' => $this->sshKeyName($fingerprint),
            'public_key' => (string) $public->toString('OpenSSH'),
        ]);

        if ($response->status() !== 422) {
            $this->ensureOk($response, 'add ssh key');
        }

        return $fingerprint;
    }

    private function publicKey(): PublicKey
    {
        $contents = (string) $this->config['key'];
        $passphrase = $this->config['passphrase'] ?? null;
        $key = PublicKeyLoader::load(is_file($contents) ? (string) file_get_contents($contents) : $contents, is_string($passphrase) ? $passphrase : false);

        throw_unless($key instanceof PrivateKey, ComputerException::class, "The digitalocean driver needs a private key in 'key'.");

        return $key->getPublicKey();
    }

    private function ensureTag(): void
    {
        $response = $this->api()->post('/tags', ['name' => $this->tag()]);

        if ($response->status() !== 422) {
            $this->ensureOk($response, 'create tag');
        }
    }

    private function ensureFirewall(): void
    {
        $sources = $this->config['ssh_from'] ?? self::ANYWHERE;

        if ($sources === false) {
            return;
        }

        $everywhere = ['addresses' => self::ANYWHERE];
        $body = [
            'name' => $this->tag(),
            'tags' => [$this->tag()],
            'inbound_rules' => [
                ['protocol' => 'tcp', 'ports' => '22', 'sources' => ['addresses' => array_values((array) $sources)]],
            ],
            'outbound_rules' => [
                ['protocol' => 'tcp', 'ports' => '0', 'destinations' => $everywhere],
                ['protocol' => 'udp', 'ports' => '0', 'destinations' => $everywhere],
                ['protocol' => 'icmp', 'destinations' => $everywhere],
            ],
        ];

        $id = $this->firewallId();

        $this->ensureOk(
            $id === null ? $this->api()->post('/firewalls', $body) : $this->api()->put("/firewalls/{$id}", $body),
            $id === null ? 'create firewall' : 'update firewall',
        );
    }

    private function firewallId(): ?string
    {
        $response = $this->api()->get('/firewalls', ['per_page' => 200]);
        $this->ensureOk($response, 'list firewalls');

        foreach ((array) $response->json('firewalls') as $firewall) {
            if (($firewall['name'] ?? null) === $this->tag()) {
                return (string) $firewall['id'];
            }
        }

        return null;
    }

    private function publicNetworking(): bool
    {
        return (bool) ($this->config['public_networking'] ?? true);
    }

    private function actionTimeout(): int
    {
        return (int) ($this->config['action_timeout'] ?? 360);
    }

    private function bootTimeout(): int
    {
        return (int) ($this->config['boot_timeout'] ?? 180);
    }

    private function api(int $timeout = 30): PendingRequest
    {
        return Http::baseUrl(self::API)
            ->withToken((string) $this->config['token'])
            ->acceptJson()
            ->timeout($timeout);
    }

    private function sshKeyName(string $fingerprint): string
    {
        return substr("laravel-computer {$this->tag()}", 0, 255 - strlen($fingerprint) - 1)." {$fingerprint}";
    }

    private function ensureOk(Response $response, string $action): void
    {
        if ($response->failed()) {
            throw new ComputerUnavailable("DigitalOcean {$action} failed ({$response->status()}): ".substr($this->clean($response->body()), 0, 500));
        }
    }

    private function clean(string $message): string
    {
        $values = array_values(array_filter(
            [(string) $this->config['token'], $this->config['passphrase'] ?? null],
            fn (mixed $value): bool => is_string($value) && $value !== '',
        ));

        return str_replace($values, '[redacted]', $this->redact($message));
    }
}
