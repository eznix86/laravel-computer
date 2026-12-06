<?php

declare(strict_types=1);

namespace Eznix86\Computer\Doctor;

use Eznix86\Computer\Contracts\Host;

final readonly class Check
{
    public function __construct(
        public string $label,
        public bool $passed,
        public string $detail = '',
    ) {}

    public static function pass(string $label, string $detail = ''): self
    {
        return new self($label, true, $detail);
    }

    public static function fail(string $label, string $detail): self
    {
        return new self($label, false, $detail);
    }

    /**
     * @param  list<string>  $command
     */
    public static function command(Host $host, string $label, array $command, string $hint): self
    {
        $result = $host->run($command, timeout: 15);

        return $result->successful()
            ? self::pass($label, strtok(trim($result->stdout), "\n") ?: '')
            : self::fail($label, $hint);
    }
}
