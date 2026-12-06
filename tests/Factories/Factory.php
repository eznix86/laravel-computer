<?php

namespace Eznix86\Computer\Tests\Factories;

use Faker\Factory as Faker;
use Faker\Generator;

/**
 * @template TModel
 */
abstract class Factory
{
    /** @var list<array<string, mixed>> */
    private array $states = [];

    protected Generator $faker;

    final public function __construct()
    {
        $this->faker = Faker::create();
    }

    public static function new(): static
    {
        return new static;
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function definition(): array;

    /**
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    abstract protected function build(array $attributes): mixed;

    /**
     * @param  array<string, mixed>  $state
     */
    public function state(array $state): static
    {
        $clone = clone $this;
        $clone->states[] = $state;

        return $clone;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    public function make(array $attributes = []): mixed
    {
        return $this->build(array_replace_recursive($this->definition(), ...$this->states, ...[$attributes]));
    }
}
