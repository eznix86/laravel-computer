<?php

namespace Eznix86\Computer\Tests\Factories;

use Eznix86\Computer\Data\ExecResult;

/**
 * @extends Factory<ExecResult>
 */
class ExecResultFactory extends Factory
{
    protected function definition(): array
    {
        return [
            'stdout' => $this->faker->sentence()."\n",
            'stderr' => '',
            'exitCode' => 0,
            'duration' => $this->faker->randomFloat(3, 0, 2),
            'timedOut' => false,
        ];
    }

    public function failed(int $exitCode = 1): static
    {
        return $this->state(['stdout' => '', 'stderr' => $this->faker->sentence()."\n", 'exitCode' => $exitCode]);
    }

    public function timedOut(): static
    {
        return $this->state(['exitCode' => 124, 'timedOut' => true]);
    }

    protected function build(array $attributes): ExecResult
    {
        return new ExecResult(...$attributes);
    }
}
