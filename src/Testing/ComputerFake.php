<?php

namespace Eznix86\Computer\Testing;

use Closure;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Support\PathGuard;
use PHPUnit\Framework\Assert;

class ComputerFake
{
    /**
     * @var list<array{pattern: string, result: Closure(string, ExecOptions): ExecResult|ExecResult}>
     */
    protected array $expectations = [];

    /**
     * @var list<array{command: string, computer: FakeComputer, options: ExecOptions}>
     */
    protected array $executed = [];

    /**
     * @var list<array{path: string, contents: string, computer: FakeComputer}>
     */
    protected array $written = [];

    /**
     * @var list<array{path: string, computer: FakeComputer}>
     */
    protected array $deleted = [];

    protected bool $strict = false;

    /**
     * @param  list<string>  $computers
     */
    public function __construct(protected array $computers = []) {}

    public function fakes(?string $key): bool
    {
        return $this->computers === [] || ($key !== null && in_array($key, $this->computers, true));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function computer(?string $key, ?string $name, array $config = []): FakeComputer
    {
        return new FakeComputer($config, $key, $name, $this);
    }

    /**
     * @param  Closure(string, ExecOptions): ExecResult|ExecResult|string  $stdout
     */
    public function expect(string $command, Closure|ExecResult|string $stdout = '', string $stderr = '', int $exitCode = 0, bool $timedOut = false): static
    {
        $result = match (true) {
            $stdout instanceof Closure, $stdout instanceof ExecResult => $stdout,
            default => new ExecResult($stdout, $stderr, $timedOut ? 124 : $exitCode, 0.0, $timedOut),
        };

        $this->expectations[] = [
            'pattern' => $command,
            'result' => $result,
        ];

        return $this;
    }

    public function strict(bool $strict = true): static
    {
        $this->strict = $strict;

        return $this;
    }

    public function respond(FakeComputer $computer, string $command, ExecOptions $options): ExecResult
    {
        $this->executed[] = ['command' => $command, 'computer' => $computer, 'options' => $options];

        foreach ($this->expectations as $expectation) {
            if ($this->matches($expectation['pattern'], $command)) {
                $result = $expectation['result'];

                return $result instanceof Closure ? $result($command, $options) : $result;
            }
        }

        throw_if($this->strict, ComputerException::class, "No fake response for command [{$command}].");

        return new ExecResult('', '', 0, 0.0);
    }

    public function recordWrite(FakeComputer $computer, string $path, string $contents): void
    {
        $this->written[] = ['path' => $path, 'contents' => $contents, 'computer' => $computer];
    }

    public function recordDelete(FakeComputer $computer, string $path): void
    {
        $this->deleted[] = ['path' => $path, 'computer' => $computer];
    }

    public function assertExecuted(string|Closure $command, ?int $times = null): void
    {
        $count = count($this->executedMatching($command));
        $label = is_string($command) ? "[{$command}]" : 'matching the callback';

        if ($times === null) {
            Assert::assertGreaterThan(0, $count, "The command {$label} was not executed.");
        } else {
            Assert::assertSame($times, $count, "The command {$label} ran {$count} times instead of {$times}.");
        }
    }

    public function assertNotExecuted(string|Closure $command): void
    {
        $label = is_string($command) ? "[{$command}]" : 'matching the callback';

        Assert::assertCount(0, $this->executedMatching($command), "The command {$label} was executed.");
    }

    public function assertNothingExecuted(): void
    {
        $commands = array_column($this->executed, 'command');

        Assert::assertSame([], $commands, 'Commands were executed: '.implode(', ', $commands));
    }

    public function assertWritten(string $path, ?string $contents = null): void
    {
        $normalized = PathGuard::file($path);
        $matches = array_filter(
            $this->written,
            fn (array $write): bool => $write['path'] === $normalized && ($contents === null || $write['contents'] === $contents),
        );

        Assert::assertNotEmpty($matches, "The file [{$path}] was not written".($contents === null ? '.' : ' with the expected contents.'));
    }

    public function assertNotWritten(string $path): void
    {
        $normalized = PathGuard::file($path);
        $matches = array_filter(
            $this->written,
            fn (array $write): bool => $write['path'] === $normalized,
        );

        Assert::assertEmpty($matches, "The file [{$path}] was written.");
    }

    public function assertDeleted(string $path): void
    {
        $normalized = PathGuard::file($path);
        $matches = array_filter(
            $this->deleted,
            fn (array $delete): bool => $delete['path'] === $normalized,
        );

        Assert::assertNotEmpty($matches, "The path [{$path}] was not deleted.");
    }

    /**
     * @return list<string>
     */
    public function executed(): array
    {
        return array_column($this->executed, 'command');
    }

    /**
     * @return list<array{command: string, computer: FakeComputer, options: ExecOptions}>
     */
    protected function executedMatching(string|Closure $command): array
    {
        return array_values(array_filter($this->executed, fn (array $record): bool => is_string($command)
            ? $this->matches($command, $record['command'])
            : (bool) $command($record['command'], $record['computer'], $record['options'])));
    }

    protected function matches(string $pattern, string $command): bool
    {
        if (str_starts_with($pattern, '/') && @preg_match($pattern, '') !== false) {
            return (bool) preg_match($pattern, $command);
        }

        return $pattern === $command;
    }
}
