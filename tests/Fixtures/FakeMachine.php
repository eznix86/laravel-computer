<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Drivers\MachineDriver;
use Eznix86\Computer\Support\Shell;

class FakeMachine
{
    /** @var array<string, string> */
    public array $files = [];

    /** @var array<string, true> */
    public array $directories = [];

    /** @var list<string> */
    public array $scripts = [];

    /** @var array<string, ProcessResult> */
    private array $responses = [];

    public function __construct(public string $root = '/workspace')
    {
        $this->directories[$root] = true;
    }

    public function respond(string $command, string $stdout = '', string $stderr = '', int $exitCode = 0, bool $timedOut = false): static
    {
        $this->responses[$command] = new ProcessResult($stdout, $stderr, $timedOut ? 124 : $exitCode, $timedOut);

        return $this;
    }

    /**
     * @param  list<string>  $argv
     */
    public function __invoke(array $argv, ?string $input = null): ProcessResult
    {
        if ($argv[0] === 'base64') {
            return isset($this->files[$argv[1]])
                ? new ProcessResult(chunk_split(base64_encode($this->files[$argv[1]]), 76, "\n"), '', 0)
                : new ProcessResult('', "base64: {$argv[1]}: No such file or directory\n", 1);
        }

        if ($argv[0] === 'rm') {
            $this->delete($argv[3]);

            return new ProcessResult('', '', 0);
        }

        if ($argv[0] === 'sh' && $argv[1] === '-c') {
            return match ($argv[2]) {
                view('computer::scripts.machine.write')->render() => $this->write($argv[4], base64_decode(substr((string) $input, 0, (int) $argv[5])), (int) $argv[6]),
                view('computer::scripts.machine.list')->render() => $this->list($argv[4]),
                MachineDriver::EXISTS_SCRIPT => new ProcessResult('', '', $this->exists($argv[4]) ? 0 : 1),
                view('computer::scripts.machine.append')->render() => $this->write($argv[4], ($this->files[$argv[4]] ?? '').base64_decode(substr((string) $input, 0, (int) $argv[5]))),
                view('computer::scripts.machine.commit')->render() => $this->commit($argv[4], (int) $argv[5], $argv[6]),
                view('computer::scripts.machine.size')->render() => isset($this->files[$argv[4]]) ? new ProcessResult(strlen($this->files[$argv[4]])."\n", '', 0) : new ProcessResult('', '', 1),
                view('computer::scripts.machine.chunk')->render() => new ProcessResult(chunk_split(base64_encode(substr($this->files[$argv[4]], (int) $argv[5] - 1, (int) $argv[6])), 76, "\n"), '', 0),
            };
        }

        if ($argv[0] === 'sh' && $argv[1] === '-lc' && $argv[2] === Shell::FROM_STDIN) {
            $script = (string) $input;
            $this->scripts[] = $script;

            foreach ($this->responses as $command => $result) {
                if (str_ends_with($script, "\n{$command}")) {
                    return $result;
                }
            }

            return new ProcessResult('', '', 0);
        }

        return new ProcessResult('', 'unknown command: '.implode(' ', $argv), 127);
    }

    private function commit(string $part, int $expected, string $path): ProcessResult
    {
        $contents = $this->files[$part] ?? '';
        unset($this->files[$part]);

        return $this->write($path, $contents, $expected);
    }

    private function write(string $path, string $contents, ?int $expected = null): ProcessResult
    {
        if ($expected !== null && strlen($contents) !== $expected) {
            return new ProcessResult('', '', 1);
        }

        for ($dir = dirname($path); $dir !== '/' && $dir !== '.'; $dir = dirname($dir)) {
            $this->directories[$dir] = true;
        }

        $this->files[$path] = $contents;

        return new ProcessResult('', '', 0);
    }

    private function list(string $path): ProcessResult
    {
        if (! isset($this->directories[$path])) {
            return new ProcessResult('', '', 2);
        }

        $lines = [];

        foreach (array_keys($this->directories) as $dir) {
            if ($dir !== $path && dirname($dir) === $path) {
                $lines[basename($dir)] = "d\t0\t".basename($dir);
            }
        }

        foreach ($this->files as $file => $contents) {
            if (dirname($file) === $path) {
                $lines[basename($file)] = "f\t".strlen($contents)."\t".basename($file);
            }
        }

        ksort($lines);

        return new ProcessResult(implode("\0", $lines).($lines === [] ? '' : "\0"), '', 0);
    }

    private function exists(string $path): bool
    {
        return isset($this->files[$path]) || isset($this->directories[$path]);
    }

    private function delete(string $path): void
    {
        foreach ([&$this->files, &$this->directories] as &$bucket) {
            foreach (array_keys($bucket) as $entry) {
                if ($entry === $path || str_starts_with($entry, "{$path}/")) {
                    unset($bucket[$entry]);
                }
            }
        }
    }
}
