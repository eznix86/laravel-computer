<?php

namespace Eznix86\Computer\Tools;

use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\MissingDependency;
use Laravel\Ai\Contracts\Tool;

final class ComputerTools
{
    public const string LABEL_PATTERN = '/^[a-z][a-z0-9_-]{0,30}$/';

    /**
     * @var array<string, class-string<ComputerTool>>
     */
    public const array TOOLS = [
        'bash' => BashTool::class,
        'read_file' => ReadFileTool::class,
        'write_file' => WriteFileTool::class,
        'list_files' => ListFilesTool::class,
        'delete_file' => DeleteFileTool::class,
    ];

    /**
     * @param  list<string>|null  $only
     * @return list<Tool>
     */
    public static function forComputer(Computer $computer, ?string $as = null, ?string $description = null, ?array $only = null): array
    {
        if ($as !== null) {
            self::assertLabel($as);
        }

        return self::build(['' => $computer], $as, $description, $only, multiple: false);
    }

    /**
     * @param  array<array-key, mixed>  $computers
     * @return list<Tool>
     */
    public static function forComputers(array $computers): array
    {
        throw_if($computers === [], ComputerException::class, 'Give at least one computer.');

        foreach ($computers as $label => $computer) {
            self::assertLabel((string) $label);

            throw_unless($computer instanceof Computer, ComputerException::class, "Tool label [{$label}] must map to a Computer.");
        }

        return self::build($computers, null, null, null, multiple: true);
    }

    /**
     * @param  array<string, Computer>  $computers
     * @param  list<string>|null  $only
     * @return list<Tool>
     */
    private static function build(array $computers, ?string $as, ?string $description, ?array $only, bool $multiple): array
    {
        if (! interface_exists(Tool::class)) {
            throw MissingDependency::package('laravel/ai', 'Computer tools');
        }

        $enabled = array_values((array) config('computer.tools.enabled', array_keys(self::TOOLS)));
        $names = $only ?? $enabled;

        $unknown = array_diff($names, $enabled);

        if ($unknown !== []) {
            throw new ComputerException('Tools ['.implode(', ', $unknown).'] are not enabled in computer.tools.enabled.');
        }

        $maxOutput = (int) config('computer.tools.max_output', 20_000);

        return array_map(function (string $tool) use ($computers, $as, $description, $multiple, $maxOutput): ComputerTool {
            $class = self::TOOLS[$tool] ?? throw new ComputerException("Tool [{$tool}] does not exist.");

            return new $class($computers, $multiple, $as, $description, $maxOutput);
        }, $names);
    }

    private static function assertLabel(string $label): void
    {
        throw_unless(preg_match(self::LABEL_PATTERN, $label), ComputerException::class, "Computer label [{$label}] must match ".self::LABEL_PATTERN.'.');
    }
}
