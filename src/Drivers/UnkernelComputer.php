<?php

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Contracts\Disposable;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Support\JailsHostPaths;
use Eznix86\Computer\Support\PathGuard;
use Eznix86\Computer\Support\Shell;

class UnkernelComputer extends Driver implements Diagnosable, Disposable
{
    use JailsHostPaths;

    public const string CONTROL = '.computer';

    public const string GUEST_ROOT = '/workspace';

    public const string BOOT_INPUT = 'until [ -f /workspace/.computer/run.sh ]; do sleep 0.1; done; sh /workspace/.computer/run.sh; sync; sudo poweroff -f\n';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, ?string $key, ?string $name, private readonly Host $host)
    {
        throw_if($config['keep_state'] ?? false, ComputerException::class, "The unkernel 'keep_state' option is not supported yet. Set it to false.");

        parent::__construct($config, $key, $name);
    }

    public function diagnose(): array
    {
        $node = $this->host->run(['node', '--version'], timeout: 15);
        $version = trim($node->stdout);
        $binary = explode(' ', trim((string) ($this->config['binary'] ?? 'unkernel')))[0];

        return [
            $node->successful() && (int) ltrim($version, 'v') >= 24
                ? Check::pass('node', $version)
                : Check::fail('node', 'Node 24 or newer is needed. Install it from https://nodejs.org'),
            Check::command($this->host, $binary, ['sh', '-c', 'command -v "$1"', 'sh', $binary], "[{$binary}] was not found on the host. Check 'binary' in the computer config."),
        ];
    }

    protected function run(string $command, ExecOptions $options): ExecResult
    {
        $started = microtime(true);
        $control = $this->control();

        $this->host->makeDirectory($control);

        foreach (['out', 'err', 'code'] as $file) {
            $this->host->delete("{$control}/{$file}");
        }

        $this->host->put("{$control}/run.sh", $this->script($command, $this->execCwd($options), $options->env));

        $timeout = $this->timeout($options);

        try {
            $process = $this->host->run($this->argv($timeout), timeout: $timeout + 30);
        } finally {
            $this->host->delete("{$control}/run.sh");
        }

        $duration = microtime(true) - $started;

        if ($this->host->exists("{$control}/code")) {
            return new ExecResult(
                $this->controlFile('out'),
                $this->controlFile('err'),
                (int) trim($this->host->get("{$control}/code")),
                $duration,
            );
        }

        if ($process->timedOut || $process->exitCode === 124) {
            return ExecResult::timedOut($this->controlFile('out'), $this->controlFile('err'), $duration);
        }

        throw new ComputerUnavailable("unkernel exited with code {$process->exitCode}:\n".$this->tail($process));
    }

    public function status(): Status
    {
        return $this->host->exists($this->image()) ? Status::Stopped : Status::Missing;
    }

    public function destroy(): void
    {
        $this->host->delete($this->image());
        $this->host->delete($this->workspace());
    }

    protected function host(): Host
    {
        return $this->host;
    }

    public function commandRoot(): string
    {
        return self::GUEST_ROOT;
    }

    protected function workspace(): string
    {
        return "{$this->path()}/{$this->instance()}";
    }

    protected function reserved(): array
    {
        return [self::CONTROL];
    }

    private function execCwd(ExecOptions $options): string
    {
        if ($options->cwd !== null) {
            return $this->cwd($options);
        }

        $saved = "{$this->control()}/cwd";

        if (! $this->host->exists($saved)) {
            return '.';
        }

        return PathGuard::relative(trim($this->host->get($saved)), $this->reserved());
    }

    /**
     * @param  array<string, string>  $env
     */
    private function script(string $command, string $cwd, array $env): string
    {
        $guest = self::GUEST_ROOT;
        $control = $guest.'/'.self::CONTROL;
        $exports = Shell::exports($env);

        return implode("\n", [
            'cd '.Shell::quote(PathGuard::join($guest, $cwd))." 2> {$control}/err || {",
            "    echo 1 > {$control}/code",
            "    echo . > {$control}/cwd",
            '    exit 0',
            '}',
            ...($exports === '' ? [] : [$exports]),
            '__computer_exit() {',
            '    __c=$?',
            "    echo \"\$__c\" > {$control}/code",
            '    __p=$(pwd)',
            '    case "$__p" in',
            "        {$guest}) echo . ;;",
            "        {$guest}/*) echo \"\${__p#{$guest}/}\" ;;",
            '        *) echo . ;;',
            "    esac > {$control}/cwd",
            '}',
            'trap __computer_exit EXIT',
            "exec > {$control}/out 2> {$control}/err < /dev/null",
            $command,
        ]);
    }

    /**
     * @return list<string>
     */
    private function argv(int $timeout): array
    {
        $binary = array_values(array_filter(explode(' ', (string) ($this->config['binary'] ?? 'unkernel'))));

        return [
            ...$binary,
            '--distro', (string) ($this->config['distro'] ?? 'alpine'),
            '--mem', (string) ($this->config['memory'] ?? 512),
            ...(($this->config['network'] ?? false) ? [] : ['--no-net']),
            '--data', $this->image(),
            '--mount', $this->workspace().':'.self::GUEST_ROOT,
            '--timeout', (string) $timeout,
            '--input', self::BOOT_INPUT,
        ];
    }

    private function controlFile(string $file): string
    {
        $path = "{$this->control()}/{$file}";

        return $this->host->exists($path) ? $this->host->get($path) : '';
    }

    private function tail(ProcessResult $process): string
    {
        $output = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $process->stdout."\n".$process->stderr);
        $lines = array_filter(explode("\n", $output), fn (string $line): bool => trim($line) !== '');

        return implode("\n", array_slice($lines, -20));
    }

    private function control(): string
    {
        return $this->workspace().'/'.self::CONTROL;
    }

    private function image(): string
    {
        return "{$this->path()}/{$this->instance()}.img";
    }

    private function path(): string
    {
        return rtrim((string) ($this->config['path'] ?? storage_path('computer/unkernel')), '/');
    }
}
