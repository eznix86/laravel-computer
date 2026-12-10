<?php

namespace Eznix86\Computer\Tests\Fixtures;

use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Support\Shell;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;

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
            return $this->runScript($argv[2], array_slice($argv, 4), $input);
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

    /**
     * @param  list<string>  $arguments
     */
    private function runScript(string $script, array $arguments, ?string $input): ProcessResult
    {
        $sandbox = sys_get_temp_dir().'/fake-machine-'.bin2hex(random_bytes(6));
        $this->materialize($sandbox);

        $paths = array_map(fn (string $argument): string => str_starts_with($argument, '/') ? $sandbox.$argument : $argument, $arguments);
        $process = new Process(['sh', '-c', $script, 'sh', ...$paths], null, null, $input);
        $process->run();

        $this->collect($sandbox);
        File::deleteDirectory($sandbox);

        return new ProcessResult($process->getOutput(), $process->getErrorOutput(), (int) $process->getExitCode());
    }

    private function materialize(string $sandbox): void
    {
        foreach (array_keys($this->directories) as $directory) {
            File::ensureDirectoryExists($sandbox.$directory);
        }

        foreach ($this->files as $path => $contents) {
            File::ensureDirectoryExists(dirname($sandbox.$path));
            file_put_contents($sandbox.$path, $contents);
        }
    }

    private function collect(string $sandbox): void
    {
        $this->files = [];
        $this->directories = [$this->root => true];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sandbox, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            $path = substr($entry->getPathname(), strlen($sandbox));

            if ($entry->isDir()) {
                $this->directories[$path] = true;
            } else {
                $this->files[$path] = (string) file_get_contents($entry->getPathname());
            }
        }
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
