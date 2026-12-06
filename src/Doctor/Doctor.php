<?php

declare(strict_types=1);

namespace Eznix86\Computer\Doctor;

use Eznix86\Computer\ComputerManager;
use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Exceptions\ComputerException;
use Laravel\Ai\Contracts\Tool;

class Doctor
{
    public function __construct(protected ComputerManager $computers) {}

    /**
     * @return list<Check>
     */
    public function tools(): array
    {
        return [interface_exists(Tool::class)
            ? Check::pass('laravel/ai')
            : Check::fail('laravel/ai', 'Computer::tools() needs laravel/ai. Run: composer require laravel/ai')];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<Check>
     */
    public function check(array $config): array
    {
        try {
            $computer = $this->computers->build($config);

            return $computer instanceof Diagnosable ? $computer->diagnose() : [];
        } catch (ComputerException $computerException) {
            return [Check::fail('setup', $computerException->getMessage())];
        }
    }
}
