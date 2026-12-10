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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

class SpritesComputer extends MachineDriver implements Diagnosable, HasLifecycle
{
    use StartsAndStops;

    public const string API = 'https://api.sprites.dev';

    public const string DEFAULT_ROOT = '/home/sprite';

    public const array RUNTIMES = ['default', 'dev', 'dedicated'];

    public const string WRAPPER = 'b=$1; t=$2; shift 2; i=/dev/null; [ -f "$b.in" ] && i=$b.in; timeout -s KILL "$t" "$@" <"$i" >"$b.out" 2>"$b.err"; echo $? >"$b.code"';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name)
    {
        throw_if(blank($config['token'] ?? null), ComputerException::class, "The sprites driver needs a 'token'.");

        $runtime = $config['runtime'] ?? null;

        throw_if(filled($runtime) && ! in_array($runtime, self::RUNTIMES, true), ComputerException::class, 'The sprites runtime must be one of: '.implode(', ', self::RUNTIMES).'.');

        parent::__construct($config, $key, $name);
    }

    public function diagnose(): array
    {
        try {
            $response = $this->api(15)->get('/v1/sprites');
        } catch (ConnectionException $connectionException) {
            return [Check::fail('sprites api', $this->clean("Could not reach the Sprites API: {$connectionException->getMessage()}"))];
        }

        return [match (true) {
            $response->successful() => Check::pass('sprites api', 'token accepted'),
            in_array($response->status(), [401, 403], true) => Check::fail('sprites api', "The Sprites API refused the token ({$response->status()}). Check 'token'."),
            default => Check::fail('sprites api', "The Sprites API answered {$response->status()}."),
        }];
    }

    public function spriteName(): string
    {
        return $this->resourceName();
    }

    protected function root(): string
    {
        return rtrim((string) ($this->config['root'] ?? self::DEFAULT_ROOT), '/') ?: '/';
    }

    protected function execute(array $command, ?string $input, int $timeout): ProcessResult
    {
        $base = '/tmp/.computer-'.bin2hex(random_bytes(8));

        try {
            if ($input !== null) {
                $this->put("{$base}.in", $input, '0600');
            }

            try {
                $response = $this->api($timeout + 15)->post($this->spritePath('exec').'?'.$this->commandQuery($command, $base, $timeout));
            } catch (ConnectionException $connectionException) {
                if ($this->isTimeout($connectionException)) {
                    return new ProcessResult('', '', 124, true);
                }

                throw new ComputerUnavailable($this->clean("Sprites exec failed: {$connectionException->getMessage()}"), previous: $connectionException);
            }

            $this->ensureOk($response, 'exec');

            $code = $this->fetch("{$base}.code");

            throw_if($code === null, ComputerUnavailable::class, 'Sprites exec did not report an exit code.');

            $exitCode = (int) trim($code);
            $stdout = $this->fetch("{$base}.out") ?? '';
            $stderr = $this->fetch("{$base}.err") ?? '';

            return new ProcessResult($stdout, $stderr, $exitCode, $exitCode === 124);
        } finally {
            $this->cleanup($base);
        }
    }

    protected function provision(): void
    {
        $response = $this->api()->post('/v1/sprites', array_filter([
            'name' => $this->spriteName(),
            'runtime' => $this->config['runtime'] ?? null,
        ], filled(...)));

        if ($response->status() !== 409) {
            $this->ensureOk($response, 'create sprite');
        }

        if ($this->root() !== self::DEFAULT_ROOT) {
            $result = $this->execute(['mkdir', '-p', $this->root()], null, 30);

            throw_unless($result->successful(), ComputerUnavailable::class, "Could not create the root [{$this->root()}] on the sprite.");
        }
    }

    protected function currentStatus(): Status
    {
        return $this->statusOf($this->sprite());
    }

    protected function resume(): void
    {
        $sprite = $this->sprite();

        throw_if(($sprite['status'] ?? null) === 'error', ComputerUnavailable::class, "Sprite [{$this->spriteName()}] is in an error state.");

        $this->ensureOk($this->api(60)->post($this->spritePath('exec').'?cmd=true'), 'start');
    }

    protected function halt(): void {}

    protected function remove(): void
    {
        $response = $this->api()->delete($this->spritePath(''));

        if ($response->status() !== 404) {
            $this->ensureOk($response, 'delete sprite');
        }

        for ($attempt = 0; $attempt < 30 && $this->sprite() !== null; $attempt++) {
            Sleep::sleep(1);
        }

        throw_if($this->sprite() !== null, ComputerUnavailable::class, "Sprite [{$this->spriteName()}] is still there after delete.");
    }

    protected function readFile(string $path): string
    {
        $this->ensureReady();

        $contents = $this->fetch($this->machinePath($path));

        throw_if($contents === null, ComputerException::class, "File [{$path}] does not exist.");

        return $contents;
    }

    protected function writeFile(string $path, string $contents): void
    {
        $this->ensureReady();

        $this->put($this->machinePath($path), $contents);
    }

    protected function listDirectory(string $path): array
    {
        $this->ensureReady();

        $entries = $this->entries($this->machinePath($path));

        throw_if($entries === null, ComputerException::class, "Directory [{$path}] does not exist.");

        return array_map(fn (array $entry): FileEntry => ($entry['type'] ?? null) === 'directory'
            ? new FileEntry($this->joinPath($path, (string) $entry['name']), FileEntry::DIRECTORY)
            : new FileEntry($this->joinPath($path, (string) $entry['name']), FileEntry::FILE, (int) ($entry['size'] ?? 0)), $entries);
    }

    protected function pathExists(string $path): bool
    {
        $this->ensureReady();

        if ($path === '.') {
            return $this->entries($this->machinePath($path)) !== null;
        }

        $entries = $this->entries(dirname($this->machinePath($path)));

        return in_array(basename($path), array_column($entries ?? [], 'name'), true);
    }

    protected function deletePath(string $path): void
    {
        $this->ensureReady();

        $response = $this->api()->delete($this->spritePath('fs/delete'), ['path' => $this->machinePath($path), 'recursive' => true]);

        if ($response->status() !== 404) {
            $this->ensureOk($response, 'delete');
        }
    }

    private function ensureReady(): void
    {
        if (! $this->ready) {
            $this->boot();
        }
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function entries(string $directory): ?array
    {
        $response = $this->api()->get($this->spritePath('fs/list'), ['path' => $directory]);

        if ($response->status() === 404) {
            return null;
        }

        $this->ensureOk($response, 'list');

        return array_values((array) ($response->json('entries') ?? []));
    }

    private function fetch(string $path): ?string
    {
        $response = $this->api(120)->get($this->spritePath('fs/read'), ['path' => $path]);

        if ($response->status() === 404) {
            return null;
        }

        $this->ensureOk($response, 'read');

        return $response->body();
    }

    private function put(string $path, string $contents, ?string $mode = null): void
    {
        $response = $this->api(120)
            ->withBody($contents, 'application/octet-stream')
            ->put($this->spritePath('fs/write').'?'.http_build_query(array_filter(['path' => $path, 'mode' => $mode])));

        $this->ensureOk($response, 'write');

        throw_unless((int) $response->json('size', -1) === strlen($contents), ComputerException::class, "Could not write [{$path}]: the size on the sprite does not match.");
    }

    private function cleanup(string $base): void
    {
        try {
            $this->api(15)->delete($this->spritePath('fs/delete'), ['path' => "{$base}.*"]);
        } catch (ConnectionException) {
        }
    }

    /**
     * @param  list<string>  $command
     */
    private function commandQuery(array $command, string $base, int $timeout): string
    {
        $argv = ['sh', '-c', self::WRAPPER, 'sh', $base, (string) max($timeout, 1), ...$command];

        return implode('&', array_map(fn (string $arg): string => 'cmd='.rawurlencode($arg), $argv));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sprite(): ?array
    {
        $response = $this->api()->get($this->spritePath(''));

        if ($response->status() === 404) {
            return null;
        }

        $this->ensureOk($response, 'get sprite');

        return (array) ($response->json('data') ?? $response->json());
    }

    /**
     * @param  array<string, mixed>|null  $sprite
     */
    private function statusOf(?array $sprite): Status
    {
        return match ($sprite['status'] ?? null) {
            null, 'deleting' => Status::Missing,
            'running', 'warm', 'cold' => Status::Running,
            'suspended' => Status::Suspended,
            default => Status::Stopped,
        };
    }

    private function spritePath(string $path): string
    {
        return rtrim('/v1/sprites/'.rawurlencode($this->spriteName()).'/'.$path, '/');
    }

    private function api(int $timeout = 30): PendingRequest
    {
        return Http::baseUrl(rtrim((string) ($this->config['url'] ?? self::API), '/'))
            ->withToken((string) $this->config['token'])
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
            throw new ComputerUnavailable("Sprites {$action} failed ({$response->status()}): ".substr($this->clean($response->body()), 0, 500));
        }
    }

    private function clean(string $message): string
    {
        return str_replace((string) $this->config['token'], '[redacted]', $this->redact($message));
    }
}
