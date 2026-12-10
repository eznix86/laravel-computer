<?php

namespace Eznix86\Computer;

use Closure;
use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Drivers\BashboxComputer;
use Eznix86\Computer\Drivers\DaytonaComputer;
use Eznix86\Computer\Drivers\DigitalOceanComputer;
use Eznix86\Computer\Drivers\DockerComputer;
use Eznix86\Computer\Drivers\FlyComputer;
use Eznix86\Computer\Drivers\KubernetesComputer;
use Eznix86\Computer\Drivers\SpritesComputer;
use Eznix86\Computer\Drivers\SshComputer;
use Eznix86\Computer\Drivers\UnkernelComputer;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\DriverNotFound;
use Eznix86\Computer\Exceptions\HostNotFound;
use Eznix86\Computer\Hosts\LocalHost;
use Eznix86\Computer\Hosts\SshConnector;
use Eznix86\Computer\Support\NameNormalizer;
use Eznix86\Computer\Testing\ComputerFake;
use Eznix86\Computer\Tools\ComputerTools;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Laravel\Ai\Contracts\Tool;

/**
 * @mixin Computer
 */
class ComputerManager
{
    /**
     * @var array<string, Computer>
     */
    protected array $instances = [];

    /**
     * @var array<string, Closure>
     */
    protected array $drivers = [];

    /**
     * @var array<string, Closure>
     */
    protected array $hostTypes = [];

    /**
     * @var array<string, Closure(string, array<string, mixed>): array<string, mixed>>
     */
    protected array $configurators = [];

    protected ?ComputerFake $fake = null;

    public function __construct(protected Application $app) {}

    public function on(?string $computer = null, ?string $name = null): Computer
    {
        $key = $computer ?? $this->defaultComputer();
        $name = $name === null ? null : NameNormalizer::normalize($name);

        return $this->instances[$key.'|'.$name] ??= $this->resolve($key, $name);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function build(array $config, ?string $name = null): Computer
    {
        $name = $name === null ? null : NameNormalizer::normalize($name);

        if ($this->fake?->fakes(null)) {
            return $this->fake->computer(null, $name, $config);
        }

        return $this->make($config, null, $name);
    }

    /**
     * @param  array<string, Computer>  $computers
     * @return list<Tool>
     */
    public function tools(array $computers = []): array
    {
        return $computers === [] ? $this->on()->tools() : ComputerTools::forComputers($computers);
    }

    /**
     * @param  Closure(string, array<string, mixed>): array<string, mixed>  $callback
     */
    public function configureUsing(string $computer, Closure $callback): static
    {
        $this->configurators[$computer] = $callback;
        $this->forgetInstances();

        return $this;
    }

    public function extend(string $driver, Closure $factory): static
    {
        $this->drivers[$driver] = $factory;

        return $this;
    }

    public function extendHost(string $type, Closure $factory): static
    {
        $this->hostTypes[$type] = $factory;

        return $this;
    }

    /**
     * @param  string|array<string, mixed>  $host
     */
    public function host(string|array $host): Host
    {
        if (is_string($host)) {
            $config = $this->app->make(Repository::class)->get("computer.hosts.{$host}");

            throw_unless(is_array($config), HostNotFound::class, "Host [{$host}] is not configured.");

            $host = $config;
        }

        $type = (string) ($host['type'] ?? 'local');

        if (isset($this->hostTypes[$type])) {
            return $this->hostTypes[$type]($this->app, $host);
        }

        return match ($type) {
            'local' => new LocalHost,
            'ssh' => $this->app->make(SshConnector::class)->connect($host),
            default => throw new HostNotFound("Host type [{$type}] is not supported."),
        };
    }

    /**
     * @param  list<string>  $computers
     */
    public function fake(array $computers = []): ComputerFake
    {
        $this->forgetInstances();

        return $this->fake = new ComputerFake($computers);
    }

    public function forgetInstances(): static
    {
        $this->instances = [];

        return $this;
    }

    public function defaultComputer(): string
    {
        return (string) $this->app->make(Repository::class)->get('computer.default', 'local');
    }

    protected function resolve(string $key, ?string $name): Computer
    {
        $config = $this->app->make(Repository::class)->get("computer.computers.{$key}");

        throw_unless(is_array($config), ComputerException::class, "Computer [{$key}] is not configured.");

        if ($name !== null && isset($this->configurators[$key])) {
            $config = $this->configure($key, $name, $config);
        }

        if ($this->fake?->fakes($key)) {
            return $this->fake->computer($key, $name, $config);
        }

        return $this->make($config, $key, $name);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function configure(string $key, string $name, array $config): array
    {
        $settings = ($this->configurators[$key])($name, $config);

        foreach (['driver', 'root'] as $locked) {
            throw_if(array_key_exists($locked, $settings), ComputerException::class, "configureUsing() for computer [{$key}] cannot change '{$locked}'.");
        }

        return $this->mergeConfig($config, $settings);
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function mergeConfig(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && ! array_is_list($value) && ! array_is_list($base[$key])) {
                /** @var array<string, mixed> $baseNested */
                $baseNested = $base[$key];
                /** @var array<string, mixed> $overrideNested */
                $overrideNested = $value;
                $base[$key] = $this->mergeConfig($baseNested, $overrideNested);

                continue;
            }

            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function make(array $config, ?string $key, ?string $name): Computer
    {
        $driver = (string) ($config['driver'] ?? throw new DriverNotFound('A computer needs a driver.'));

        if (isset($this->drivers[$driver])) {
            $host = isset($config['host']) && $driver !== 'ssh' ? $this->host($config['host']) : null;

            return $this->drivers[$driver]($this->app, $config, $name, $host);
        }

        return match ($driver) {
            'bashbox' => new BashboxComputer($config, $key, $name),
            'unkernel' => new UnkernelComputer($config, $key, $name, $this->host($config['host'] ?? 'local')),
            'ssh' => new SshComputer($config, $key, $name, $this->app->make(SshConnector::class)->connect($config)),
            'docker' => new DockerComputer($config, $key, $name, $this->host($config['host'] ?? 'local')),
            'kubernetes' => new KubernetesComputer($config, $key, $name, $this->host($config['host'] ?? 'local')),
            'fly' => new FlyComputer($config, $key, $name),
            'daytona' => new DaytonaComputer($config, $key, $name),
            'sprites' => new SpritesComputer($config, $key, $name),
            'digitalocean' => new DigitalOceanComputer($config, $key, $name, $this->app->make(SshConnector::class)),
            default => throw new DriverNotFound("Computer driver [{$driver}] is not supported."),
        };
    }

    /**
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->on()->{$method}(...$parameters);
    }
}
