<?php

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Support\JailsHostPaths;
use Eznix86\Computer\Support\PathGuard;
use Eznix86\Computer\Support\Shell;

class SshComputer extends Driver implements Diagnosable
{
    use JailsHostPaths;

    private bool $prepared = false;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name, private readonly Host $host)
    {
        parent::__construct($config, $key, $name);
    }

    public function diagnose(): array
    {
        return [Check::command($this->host, 'ssh', ['true'], 'Connected, but could not run a command.')];
    }

    protected function run(string $command, ExecOptions $options): ExecResult
    {
        $this->prepare();

        $started = microtime(true);
        $shell = array_values(array_filter(explode(' ', (string) ($this->config['shell'] ?? '/bin/bash -lc'))));
        $script = Shell::script(PathGuard::join($this->workspace(), $this->cwd($options)), $options->env, $command);

        $result = $this->host->run([...$shell, Shell::FROM_STDIN], $script, $this->timeout($options));
        $duration = microtime(true) - $started;

        return $result->timedOut
            ? ExecResult::timedOut($result->stdout, $result->stderr, $duration)
            : new ExecResult($result->stdout, $result->stderr, $result->exitCode, $duration);
    }

    protected function host(): Host
    {
        return $this->host;
    }

    public function commandRoot(): ?string
    {
        return str_starts_with($this->workspace(), '/') ? $this->workspace() : null;
    }

    protected function workspace(): string
    {
        return $this->instanceRoot((string) ($this->config['root'] ?? '~/computer'));
    }

    private function prepare(): void
    {
        if (! $this->prepared) {
            $this->host->makeDirectory($this->workspace());
            $this->prepared = true;
        }
    }
}
