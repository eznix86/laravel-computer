<?php

namespace Eznix86\Computer\Data;

use Eznix86\Computer\Exceptions\ComputerException;

final readonly class ExecResult
{
    public function __construct(
        public string $stdout,
        public string $stderr,
        public int $exitCode,
        public float $duration = 0.0,
        public bool $timedOut = false,
    ) {}

    public static function timedOut(string $stdout, string $stderr, float $duration): self
    {
        return new self($stdout, $stderr, 124, $duration, true);
    }

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    public function failed(): bool
    {
        return ! $this->successful();
    }

    public function throw(): static
    {
        if ($this->successful()) {
            return $this;
        }

        $reason = $this->timedOut ? 'timed out' : "failed with exit code {$this->exitCode}";
        $stderr = trim($this->stderr);

        throw new ComputerException("Command {$reason}".($stderr === '' ? '.' : ": {$stderr}"));
    }
}
