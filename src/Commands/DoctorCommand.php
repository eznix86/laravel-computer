<?php

declare(strict_types=1);

namespace Eznix86\Computer\Commands;

use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Doctor\Doctor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Check that each computer has what it needs on its host')]
#[Signature('computer:doctor {computer?* : Only check these computers}')]
class DoctorCommand extends Command
{
    public function handle(Doctor $doctor): int
    {
        /** @var array<string, array<string, mixed>> $computers */
        $computers = (array) config('computer.computers', []);
        $names = (array) $this->argument('computer');

        foreach (array_diff($names, array_keys($computers)) as $missing) {
            $this->components->error("Computer [{$missing}] is not configured.");

            return self::FAILURE;
        }

        $failed = $this->report('tools', $doctor->tools());

        foreach ($names === [] ? $computers : array_intersect_key($computers, array_flip($names)) as $key => $config) {
            $failed = $this->report("{$key} ({$config['driver']})", $doctor->check($config)) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<Check>  $checks
     */
    private function report(string $title, array $checks): bool
    {
        $this->components->twoColumnDetail("<fg=white;options=bold>{$title}</>");

        if ($checks === []) {
            $this->components->twoColumnDetail('nothing to install', '<fg=green>✓</>');
        }

        foreach ($checks as $check) {
            $this->components->twoColumnDetail(
                $check->label.($check->detail === '' ? '' : " <fg=gray>{$check->detail}</>"),
                $check->passed ? '<fg=green>✓</>' : '<fg=red>✗</>',
            );
        }

        return in_array(false, array_map(fn (Check $check): bool => $check->passed, $checks), true);
    }
}
