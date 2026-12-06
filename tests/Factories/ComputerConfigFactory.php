<?php

declare(strict_types=1);

namespace Eznix86\Computer\Tests\Factories;

/**
 * @extends Factory<array<string, mixed>>
 */
class ComputerConfigFactory extends Factory
{
    protected function definition(): array
    {
        return ['timeout' => $this->faker->numberBetween(10, 120)];
    }

    public function bashbox(string $root, string $filesystem = 'read-write'): static
    {
        return $this->state(['driver' => 'bashbox', 'root' => $root, 'filesystem' => $filesystem]);
    }

    public function unkernel(): static
    {
        return $this->state([
            'driver' => 'unkernel',
            'host' => 'local',
            'binary' => 'npx --yes unkernel@0.3.0-261202-b033dc7',
            'path' => '/srv/'.$this->faker->slug(2),
            'distro' => $this->faker->randomElement(['alpine', 'debian']),
            'memory' => $this->faker->randomElement([256, 512, 1024]),
            'network' => false,
        ]);
    }

    public function ssh(): static
    {
        return $this->state([
            'driver' => 'ssh',
            'host' => $this->faker->domainName(),
            'port' => 22,
            'username' => $this->faker->userName(),
            'key' => '/keys/'.$this->faker->slug(1),
            'root' => '/home/'.$this->faker->userName().'/computer',
            'shell' => '/bin/bash -lc',
        ]);
    }

    public function docker(): static
    {
        return $this->state([
            'driver' => 'docker',
            'host' => 'local',
            'image' => $this->faker->randomElement(['ubuntu:26.04', 'alpine:3.21']),
            'root' => '/workspace',
            'network' => 'none',
            'memory' => '1g',
            'cpus' => 1,
        ]);
    }

    public function kubernetes(): static
    {
        return $this->state([
            'driver' => 'kubernetes',
            'host' => 'local',
            'kubeconfig' => null,
            'namespace' => $this->faker->slug(1),
            'image' => 'ubuntu:26.04',
            'runtime_class' => null,
            'resources' => ['limits' => ['cpu' => '1', 'memory' => '1Gi']],
            'root' => '/workspace',
        ]);
    }

    public function fly(): static
    {
        return $this->state([
            'driver' => 'fly',
            'token' => 'fo1_'.$this->faker->sha1(),
            'app' => $this->faker->slug(2),
            'machine_id' => null,
            'image' => 'ubuntu:26.04',
            'region' => $this->faker->randomElement(['jnb', 'ams', 'iad']),
            'guest' => ['cpu_kind' => 'shared', 'cpus' => 1, 'memory_mb' => 1024],
            'volume_gb' => 1,
            'root' => '/workspace',
            'stop' => 'suspend',
        ]);
    }

    public function daytona(): static
    {
        return $this->state([
            'driver' => 'daytona',
            'key' => 'dtn_'.$this->faker->sha1(),
            'url' => 'https://app.daytona.io/api',
            'target' => $this->faker->randomElement(['us', 'eu']),
            'snapshot' => null,
            'image' => null,
            'root' => '/home/daytona/workspace',
        ]);
    }

    public function sprites(): static
    {
        return $this->state([
            'driver' => 'sprites',
            'token' => 'sprites_'.$this->faker->sha1(),
            'url' => 'https://api.sprites.dev',
            'runtime' => $this->faker->randomElement(['default', 'dev', 'dedicated']),
            'root' => '/home/sprite',
        ]);
    }

    public function digitalocean(string $key): static
    {
        return $this->state([
            'driver' => 'digitalocean',
            'token' => 'dop_v1_'.$this->faker->sha256(),
            'key' => $key,
            'region' => $this->faker->randomElement(['fra1', 'ams3', 'nyc3']),
            'size' => 's-1vcpu-1gb',
            'image' => 'ubuntu-26-04-x64',
            'ssh_from' => ['203.0.113.7/32'],
            'public_networking' => true,
            'vpc_uuid' => null,
            'root' => '/workspace',
            'boot_timeout' => 180,
            'action_timeout' => 360,
        ]);
    }

    protected function build(array $attributes): array
    {
        return $attributes;
    }
}
