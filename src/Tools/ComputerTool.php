<?php

namespace Eznix86\Computer\Tools;

use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Support\OutputTruncator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

abstract class ComputerTool implements Tool
{
    /**
     * @param  array<string, Computer>  $computers
     */
    public function __construct(
        protected array $computers,
        protected bool $multiple = false,
        protected ?string $prefix = null,
        protected ?string $about = null,
        protected int $maxOutput = 20_000,
    ) {}

    abstract protected function toolName(): string;

    abstract protected function summary(): string;

    /**
     * @return array<string, Type>
     */
    abstract protected function parameters(JsonSchema $schema): array;

    abstract protected function perform(Computer $computer, Request $request): string;

    public function name(): string
    {
        return $this->prefix === null ? $this->toolName() : "{$this->prefix}_{$this->toolName()}";
    }

    public function description(): Stringable|string
    {
        $description = $this->summary().' '.$this->paths();

        if ($this->multiple) {
            $description .= ' Choose the computer with the "computer" parameter: '.implode(', ', $this->labels()).'.';
        }

        return $this->about === null ? $description : "{$description} {$this->about}";
    }

    public function schema(JsonSchema $schema): array
    {
        $parameters = $this->parameters($schema);

        if ($this->multiple) {
            $parameters = [
                'computer' => $schema->string()->enum($this->labels())->description('The computer to use.')->required(),
                ...$parameters,
            ];
        }

        return $parameters;
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            $computer = $this->computer($request);
            $output = $computer->redact($this->perform($computer, $request));
        } catch (ComputerException $computerException) {
            $output = isset($computer) ? $computer->redact($this->error($computerException)) : $this->error($computerException);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $message = 'Error: '.$invalidArgumentException->getMessage();
            $output = isset($computer) ? $computer->redact($message) : $message;
        }

        return OutputTruncator::truncate($output, $this->maxOutput);
    }

    protected function error(ComputerException $e): string
    {
        return 'Error: '.$e->getMessage();
    }

    private function paths(): string
    {
        $roots = array_filter(array_map(fn (Computer $computer): ?string => $computer->commandRoot(), $this->computers));

        if ($roots === []) {
            return "Paths are relative to the computer's working directory.";
        }

        if (! $this->multiple) {
            return 'Paths are relative to '.reset($roots).'. Keep every file inside it.';
        }

        $named = array_map(fn (string $label, string $root): string => "{$label}: {$root}", array_keys($roots), $roots);

        return "Paths are relative to each computer's root (".implode(', ', $named).'). Keep every file inside it.';
    }

    /**
     * @return list<string>
     */
    protected function labels(): array
    {
        return array_map(strval(...), array_keys($this->computers));
    }

    private function computer(Request $request): Computer
    {
        if (! $this->multiple) {
            return reset($this->computers) ?: throw new ComputerException('No computer is configured for this tool.');
        }

        $label = (string) $request->string('computer');

        return $this->computers[$label]
            ?? throw new ComputerException("Unknown computer [{$label}]. Use one of: ".implode(', ', $this->labels()).'.');
    }
}
