<?php

namespace Eznix86\Computer\Drivers;

use Eznix86\Computer\Contracts\Disposable;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Support\NameNormalizer;
use Eznix86\Computer\Support\PathGuard;
use Eznix86\Computer\Support\Shell;
use Illuminate\Support\Str;

abstract class MachineDriver extends Driver implements Disposable
{
    public const string WRITE_SCRIPT = <<<'SH'
        mkdir -p "$(dirname "$1")" || exit 1
        head -c "$2" | base64 -d > "$1" || exit 1
        [ "$(wc -c < "$1" | tr -d " ")" = "$3" ]
        SH;

    public const string LIST_SCRIPT = <<<'SH'
        [ -d "$1" ] || exit 2

        for f in "$1"/* "$1"/.[!.]* "$1"/..?*; do
            [ -e "$f" ] || [ -L "$f" ] || continue
            n=${f##*/}
            if [ -d "$f" ]; then
                printf "d\t0\t%s\0" "$n"
            elif [ -f "$f" ]; then
                printf "f\t%s\t%s\0" "$(wc -c < "$f" 2>/dev/null | tr -d " ")" "$n"
            else
                printf "f\t0\t%s\0" "$n"
            fi
        done
        SH;

    public const string APPEND_SCRIPT = <<<'SH'
        mkdir -p "$(dirname "$1")" || exit 1
        head -c "$2" | base64 -d >> "$1"
        SH;

    public const string COMMIT_SCRIPT = <<<'SH'
        if [ "$(wc -c < "$1" | tr -d " ")" = "$2" ]; then
            mv -f "$1" "$3"
        else
            rm -f "$1"
            exit 1
        fi
        SH;

    public const string SIZE_SCRIPT = <<<'SH'
        [ -f "$1" ] || exit 1
        wc -c < "$1" | tr -d " "
        SH;

    public const string CHUNK_SCRIPT = <<<'SH'
        tail -c +"$2" "$1" | head -c "$3" | base64
        SH;

    public const string EXISTS_SCRIPT = '[ -e "$1" ] || [ -L "$1" ]';

    protected bool $ready = false;

    /**
     * @param  list<string>  $command
     */
    abstract protected function execute(array $command, ?string $input, int $timeout): ProcessResult;

    abstract protected function provision(): void;

    abstract protected function currentStatus(): Status;

    abstract protected function resume(): void;

    abstract protected function remove(): void;

    protected function run(string $command, ExecOptions $options): ExecResult
    {
        $started = microtime(true);
        $script = Shell::script(PathGuard::join($this->root(), $this->cwd($options)), $options->env, $command);

        $result = $this->inMachine(['sh', '-lc', Shell::FROM_STDIN], $script, $this->timeout($options));
        $duration = microtime(true) - $started;

        return $result->timedOut
            ? ExecResult::timedOut($result->stdout, $result->stderr, $duration)
            : new ExecResult($result->stdout, $result->stderr, $result->exitCode, $duration);
    }

    protected function readFile(string $path): string
    {
        if ($this->chunkBytes() !== null) {
            return $this->readInChunks($path, $this->chunkBytes());
        }

        $result = $this->inMachine(['base64', $this->machinePath($path)]);

        if (! $result->successful()) {
            $stderr = trim($result->stderr);

            throw_if($stderr === '' || Str::contains($stderr, 'no such file', ignoreCase: true), ComputerException::class, "File [{$path}] does not exist.");

            throw new ComputerException("Could not read [{$path}]: {$stderr}");
        }

        return base64_decode($result->stdout);
    }

    protected function writeFile(string $path, string $contents): void
    {
        if ($this->chunkBytes() !== null && strlen($contents) > $this->chunkBytes()) {
            $this->writeInChunks($path, $contents, $this->chunkBytes());

            return;
        }

        $encoded = base64_encode($contents);
        $result = $this->inMachine(
            ['sh', '-c', self::WRITE_SCRIPT, 'sh', $this->machinePath($path), (string) strlen($encoded), (string) strlen($contents)],
            $encoded,
        );

        throw_unless($result->successful(), ComputerException::class, $this->writeFailure($path, $result));
    }

    protected function chunkBytes(): ?int
    {
        return null;
    }

    private function writeInChunks(string $path, string $contents, int $chunk): void
    {
        $part = $this->machinePath($path).'.part';
        $this->inMachine(['rm', '-f', '--', $part]);

        foreach (str_split($contents, $chunk) as $piece) {
            $encoded = base64_encode($piece);
            $result = $this->inMachine(['sh', '-c', self::APPEND_SCRIPT, 'sh', $part, (string) strlen($encoded)], $encoded);

            throw_unless($result->successful(), ComputerException::class, $this->writeFailure($path, $result));
        }

        $result = $this->inMachine(['sh', '-c', self::COMMIT_SCRIPT, 'sh', $part, (string) strlen($contents), $this->machinePath($path)]);

        throw_unless($result->successful(), ComputerException::class, $this->writeFailure($path, $result, 'the size on the computer does not match'));
    }

    private function writeFailure(string $path, ProcessResult $result, string $reason = ''): string
    {
        $detail = $reason !== '' ? $reason : trim($result->stderr);

        return "Could not write [{$path}]: ".($detail !== '' ? $detail : 'no error output').($result->timedOut ? ' (timed out)' : '')." (exit code {$result->exitCode}).";
    }

    private function readInChunks(string $path, int $chunk): string
    {
        $size = $this->inMachine(['sh', '-c', self::SIZE_SCRIPT, 'sh', $this->machinePath($path)]);

        throw_unless($size->successful(), ComputerException::class, "File [{$path}] does not exist.");

        $expected = (int) trim($size->stdout);
        $contents = '';

        for ($offset = 0; $offset < $expected; $offset += $chunk) {
            $result = $this->inMachine(['sh', '-c', self::CHUNK_SCRIPT, 'sh', $this->machinePath($path), (string) ($offset + 1), (string) $chunk]);

            throw_unless($result->successful(), ComputerException::class, "Could not read [{$path}]: ".trim($result->stderr));

            $contents .= base64_decode($result->stdout);
        }

        throw_if(
            strlen($contents) !== $expected,
            ComputerException::class,
            "Could not read [{$path}]: expected {$expected} bytes, got ".strlen($contents).'.',
        );

        return $contents;
    }

    protected function listDirectory(string $path): array
    {
        $result = $this->inMachine(['sh', '-c', self::LIST_SCRIPT, 'sh', $this->machinePath($path)]);

        throw_unless($result->successful(), ComputerException::class, "Directory [{$path}] does not exist.");

        $entries = [];

        foreach (array_filter(explode("\0", $result->stdout), fn (string $record): bool => $record !== '') as $record) {
            [$type, $size, $name] = explode("\t", $record, 3);
            $relative = $this->joinPath($path, $name);
            $entries[] = $type === 'd'
                ? new FileEntry($relative, FileEntry::DIRECTORY)
                : new FileEntry($relative, FileEntry::FILE, (int) $size);
        }

        return $entries;
    }

    protected function pathExists(string $path): bool
    {
        return $this->inMachine(['sh', '-c', self::EXISTS_SCRIPT, 'sh', $this->machinePath($path)])->successful();
    }

    protected function deletePath(string $path): void
    {
        $result = $this->inMachine(['rm', '-rf', '--', $this->machinePath($path)]);

        throw_unless(
            $result->successful(),
            ComputerException::class,
            "Could not delete [{$path}]: ".(trim($result->stderr) ?: 'no error output')." (exit code {$result->exitCode}).",
        );
    }

    public function status(): Status
    {
        return $this->currentStatus();
    }

    protected function boot(): void
    {
        match ($this->currentStatus()) {
            Status::Missing => $this->provision(),
            Status::Stopped, Status::Suspended => $this->resume(),
            Status::Running => null,
        };

        $this->ready = true;
    }

    public function destroy(): void
    {
        if ($this->currentStatus() !== Status::Missing) {
            $this->remove();
        }

        $this->ready = false;

        $this->forgetIdle();
    }

    /**
     * @param  list<string>  $command
     */
    protected function inMachine(array $command, ?string $input = null, int $timeout = 60): ProcessResult
    {
        if (! $this->ready) {
            $this->boot();
        }

        return $this->execute($command, $input, $timeout);
    }

    public function commandRoot(): string
    {
        return $this->root();
    }

    protected function root(): string
    {
        return rtrim((string) ($this->config['root'] ?? '/workspace'), '/') ?: '/';
    }

    protected function machinePath(string $relative): string
    {
        return PathGuard::join($this->root(), $relative);
    }

    protected function resourceName(): string
    {
        $name = 'computer-'.NameNormalizer::normalize($this->key ?? 'inline').'-'.$this->instance();

        return strlen($name) <= 63 ? $name : 'computer-'.substr(sha1($name), 0, 20);
    }
}
