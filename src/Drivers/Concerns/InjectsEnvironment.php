<?php

declare(strict_types=1);

namespace Eznix86\Computer\Drivers\Concerns;

use Closure;
use Eznix86\Computer\Data\ExecOptions;

trait InjectsEnvironment
{
    /**
     * @var array<string, string>
     */
    private array $env = [];

    /**
     * @var array<string, string|Closure(): string>
     */
    private array $secrets = [];

    /**
     * @var array<string, string>|null
     */
    private ?array $resolvedSecrets = null;

    /**
     * @param  array<string, string>  $env
     */
    public function withEnv(array $env): static
    {
        $computer = clone $this;
        $computer->env = [...$this->env, ...$env];

        return $computer;
    }

    /**
     * @param  array<string, string|Closure(): string>  $secrets
     */
    public function withSecrets(array $secrets): static
    {
        $computer = clone $this;
        $computer->secrets = [...$this->secrets, ...$secrets];
        $computer->resolvedSecrets = null;

        return $computer;
    }

    public function redact(string $text): string
    {
        $values = array_filter($this->secretValues(), fn (string $value): bool => $value !== '');

        return $values === [] ? $text : str_replace($values, '[redacted]', $text);
    }

    protected function withInstanceEnv(ExecOptions $options): ExecOptions
    {
        return new ExecOptions($options->cwd, [...$this->env, ...$options->env], $options->timeout);
    }

    protected function withSecretEnv(ExecOptions $options): ExecOptions
    {
        return $this->secrets === [] ? $options : new ExecOptions($options->cwd, [...$this->secretValues(), ...$options->env], $options->timeout);
    }

    /**
     * @return array<string, string>
     */
    private function secretValues(): array
    {
        return $this->resolvedSecrets ??= array_map(
            fn (string|Closure $value): string => (string) value($value),
            $this->secrets,
        );
    }
}
