<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ExecResult;
use Eznix86\Computer\Events\CommandExecuting;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Testing\ComputerFake;
use Eznix86\Computer\Testing\FakeComputer;
use Eznix86\Computer\Tools\ComputerTool;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;

function toolNamed(array $tools, string $name): ComputerTool
{
    foreach ($tools as $tool) {
        if (ToolNameResolver::resolve($tool) === $name) {
            return $tool;
        }
    }

    throw new RuntimeException("No tool named {$name}.");
}

function schemaOf(ComputerTool $tool): array
{
    return array_map(fn (Type $type): array => $type->toArray(), $tool->schema(new JsonSchemaTypeFactory));
}

it('gives the default computer the enabled tools with fixed names', function (): void {
    Computer::fake();

    expect(array_map(ToolNameResolver::resolve(...), Computer::tools()))
        ->toBe(['bash', 'read_file', 'write_file', 'list_files']);
});

it('prefixes names and appends the computer description', function (): void {
    Computer::fake();

    $tools = Computer::on('sandbox')->tools(as: 'laptop', description: 'This is the build box.');
    $bash = toolNamed($tools, 'laptop_bash');

    expect((string) $bash->description())->toEndWith('This is the build box.')
        ->and((string) $bash->description())->toContain('relative to the computer');
});

it('limits tools to a subset of the enabled ones', function (): void {
    Computer::fake();
    config()->set('computer.tools.enabled', ['bash', 'read_file']);

    expect(array_map(ToolNameResolver::resolve(...), Computer::on()->tools(only: ['read_file'])))->toBe(['read_file'])
        ->and(fn () => Computer::on()->tools(only: ['write_file']))->toThrow(ComputerException::class, 'not enabled');
});

it('rejects prefixes and labels that are not safe tool names', function (string $label): void {
    Computer::fake();

    Computer::on()->tools(as: $label);
})->throws(ComputerException::class)->with(['Laptop', '1box', 'has space', str_repeat('a', 32)]);

it('formats bash output with only the blocks that have content', function (): void {
    $fake = Computer::fake();
    $fake->expect('make', stdout: "built\n", stderr: "warning\n", exitCode: 2);
    $fake->expect('true');

    $bash = toolNamed(Computer::tools(), 'bash');

    expect((string) $bash->handle(new Request(['command' => 'make'])))->toBe("exit_code: 2\nstdout:\nbuilt\nstderr:\nwarning")
        ->and((string) $bash->handle(new Request(['command' => 'true'])))->toBe('exit_code: 0');
});

it('tells the model when a command timed out', function (): void {
    Computer::fake()->expect('sleep 100', timedOut: true);

    expect((string) toolNamed(Computer::tools(), 'bash')->handle(new Request(['command' => 'sleep 100'])))
        ->toStartWith("exit_code: 124\ntimed out");
});

it('passes the working directory to exec', function (): void {
    $fake = Computer::fake();

    toolNamed(Computer::tools(), 'bash')->handle(new Request(['command' => 'ls', 'cwd' => 'src']));

    $fake->assertExecuted(fn ($command, $computer, $options): bool => $options->cwd === 'src');
});

it('reports a rejected command to the model instead of failing the run', function (): void {
    Computer::fake();
    Event::listen(CommandExecuting::class, fn (): false => false);

    expect((string) toolNamed(Computer::tools(), 'bash')->handle(new Request(['command' => 'git push'])))
        ->toStartWith('Command rejected: ');
});

it('returns computer errors as text', function (): void {
    Computer::fake();
    $tools = Computer::tools();

    expect((string) toolNamed($tools, 'read_file')->handle(new Request(['path' => 'missing.txt'])))->toBe('Error: File [missing.txt] does not exist.')
        ->and((string) toolNamed($tools, 'read_file')->handle(new Request(['path' => '../etc/passwd'])))->toStartWith('Error: Path [../etc/passwd] is outside');
});

it('writes, reads and lists files', function (): void {
    Computer::fake();
    $tools = Computer::tools();

    expect((string) toolNamed($tools, 'write_file')->handle(new Request(['path' => 'src/app.php', 'content' => '<?php'])))->toBe('Wrote 5 bytes to src/app.php')
        ->and((string) toolNamed($tools, 'read_file')->handle(new Request(['path' => 'src/app.php'])))->toBe('<?php')
        ->and((string) toolNamed($tools, 'list_files')->handle(new Request([])))->toBe('src/')
        ->and((string) toolNamed($tools, 'list_files')->handle(new Request(['path' => 'src'])))->toBe('src/app.php');
});

it('does not send binary content to the model', function (): void {
    Computer::fake();
    Computer::on()->write('image.png', "\x89PNG\0\0");

    expect((string) toolNamed(Computer::tools(), 'read_file')->handle(new Request(['path' => 'image.png'])))->toBe('Binary file, 6 bytes');
});

it('truncates long output to the configured budget', function (): void {
    config()->set('computer.tools.max_output', 100);
    Computer::fake()->expect('cat big', stdout: str_repeat('x', 1000));

    $output = (string) toolNamed(Computer::tools(), 'bash')->handle(new Request(['command' => 'cat big']));

    expect($output)->toContain('[truncated')
        ->and(mb_strlen($output))->toBeLessThan(150);
});

it('routes multi-computer tools with a computer enum', function (): void {
    $fake = Computer::fake();
    $tools = Computer::tools(['laptop' => Computer::on('local', 'a'), 'server' => Computer::on('server', 'b')]);
    $bash = toolNamed($tools, 'bash');

    expect(schemaOf($bash)['computer'])->toMatchArray(['type' => 'string', 'enum' => ['laptop', 'server']])
        ->and((string) $bash->description())->toContain('laptop, server');

    $bash->handle(new Request(['computer' => 'server', 'command' => 'uptime']));

    $fake->assertExecuted(fn (string $command, FakeComputer $computer): bool => $command === 'uptime' && $computer->key() === 'server' && $computer->name() === 'b');

    expect((string) $bash->handle(new Request(['computer' => 'mars', 'command' => 'ls'])))->toStartWith('Error: Unknown computer [mars]');
});

it('marks required parameters in the schema', function (): void {
    Computer::fake();

    $schema = schemaOf(toolNamed(Computer::tools(), 'write_file'));

    expect(array_keys($schema))->toBe(['path', 'content'])
        ->and(schemaOf(toolNamed(Computer::tools(), 'bash')))->not->toHaveKey('computer');
});

it('supports separate tool names per computer by merging prefixed sets', function (): void {
    Computer::fake();

    $tools = [...Computer::on('local')->tools(as: 'laptop'), ...Computer::on('server')->tools(as: 'server')];

    expect(array_map(ToolNameResolver::resolve(...), $tools))->toContain('laptop_bash', 'server_read_file');
});

it('returns unavailable computers as an error, not an exception', function (): void {
    Computer::extend('down', fn (): FakeComputer => new class([], 'down', null) extends FakeComputer
    {
        public function __construct(array $config, ?string $key, ?string $name)
        {
            parent::__construct($config, $key, $name, new ComputerFake);
        }

        protected function run(string $command, ExecOptions $options): ExecResult
        {
            throw new ComputerUnavailable('Host is down.');
        }
    });
    config()->set('computer.computers.down', ['driver' => 'down']);

    expect((string) toolNamed(Computer::on('down')->tools(), 'bash')->handle(new Request(['command' => 'ls'])))->toBe('Error: Host is down.');
});

it('names the root of the computer in the tool descriptions, so the model writes inside it from the first call', function (): void {
    $single = toolNamed(Computer::build(['driver' => 'docker', 'image' => 'php:8.6-cli'], 'a')->tools(), 'write_file');
    $multiple = toolNamed(Computer::tools([
        'box' => Computer::build(['driver' => 'docker', 'image' => 'php:8.6-cli'], 'a'),
        'vm' => Computer::build(['driver' => 'docker', 'image' => 'php:8.6-cli', 'root' => '/srv/app'], 'b'),
    ]), 'write_file');

    expect((string) $single->description())->toContain('Paths are relative to /workspace. Keep every file inside it.')
        ->and((string) $multiple->description())->toContain("Paths are relative to each computer's root (box: /workspace, vm: /srv/app).");
});

it('scrubs invalid utf-8 bytes from bash tool output', function (): void {
    Computer::fake()->expect('cat bin', stdout: "ok\xff\xfe\x80done");

    $output = (string) toolNamed(Computer::tools(), 'bash')->handle(new Request(['command' => 'cat bin']));

    expect(mb_check_encoding($output, 'UTF-8'))->toBeTrue()
        ->and(json_encode($output))->not->toBeFalse()
        ->and($output)->toContain('ok', 'done');
});

it('passes and clamps optional bash timeout in exec options', function (): void {
    $fake = Computer::fake();
    $bash = toolNamed(Computer::tools(), 'bash');

    expect(schemaOf($bash)['timeout'])->toMatchArray(['type' => 'integer', 'minimum' => 1, 'maximum' => 300]);

    $bash->handle(new Request(['command' => 'default']));
    $bash->handle(new Request(['command' => 'bounded', 'timeout' => 45]));
    $bash->handle(new Request(['command' => 'too-low', 'timeout' => 0]));
    $bash->handle(new Request(['command' => 'too-high', 'timeout' => 999]));

    $fake->assertExecuted(fn (string $command, FakeComputer $computer, ExecOptions $options): bool => $command === 'default' && $options->timeout === null);
    $fake->assertExecuted(fn (string $command, FakeComputer $computer, ExecOptions $options): bool => $command === 'bounded' && $options->timeout === 45);
    $fake->assertExecuted(fn (string $command, FakeComputer $computer, ExecOptions $options): bool => $command === 'too-low' && $options->timeout === 1);
    $fake->assertExecuted(fn (string $command, FakeComputer $computer, ExecOptions $options): bool => $command === 'too-high' && $options->timeout === 300);
});

it('reads line slices with optional offset and limit', function (): void {
    Computer::fake();
    Computer::on()->write('lines.txt', "line 1\nline 2\nline 3\nline 4\nline 5");

    $read = toolNamed(Computer::tools(), 'read_file');

    expect(schemaOf($read))->toHaveKeys(['path', 'offset', 'limit'])
        ->and((string) $read->handle(new Request(['path' => 'lines.txt', 'offset' => 2, 'limit' => 2])))->toBe("line 2\nline 3")
        ->and((string) $read->handle(new Request(['path' => 'lines.txt', 'offset' => 4])))->toBe("line 4\nline 5")
        ->and((string) $read->handle(new Request(['path' => 'lines.txt', 'limit' => 2])))->toBe("line 1\nline 2")
        ->and((string) $read->handle(new Request(['path' => 'lines.txt', 'offset' => 99])))->toBeEmpty()
        ->and((string) $read->handle(new Request(['path' => 'lines.txt'])))->toBe("line 1\nline 2\nline 3\nline 4\nline 5");
});

it('returns invalid argument exceptions as error text', function (): void {
    Computer::fake();
    Computer::on()->write('lines.txt', "a\nb");

    $read = toolNamed(Computer::tools(), 'read_file');

    expect((string) $read->handle(new Request(['path' => 'lines.txt', 'offset' => 0])))->toBe('Error: Parameter [offset] must be an integer greater than 0.')
        ->and((string) $read->handle(new Request(['path' => 'lines.txt', 'limit' => -1])))->toBe('Error: Parameter [limit] must be an integer greater than 0.');
});

it('deletes a file through the enabled delete_file tool and refuses a path outside the root', function (): void {
    $fake = Computer::fake();
    $computer = Computer::on();
    $computer->write('tmp/old.txt', 'bye');

    config()->set('computer.tools.enabled', ['bash', 'read_file', 'write_file', 'list_files', 'delete_file']);

    $tools = $computer->tools();
    $delete = toolNamed($tools, 'delete_file');

    expect(array_keys(schemaOf($delete)))->toBe(['path'])
        ->and((string) $delete->handle(new Request(['path' => 'tmp/old.txt'])))->toBe('Deleted tmp/old.txt')
        ->and($computer->exists('tmp/old.txt'))->toBeFalse()
        ->and((string) $delete->handle(new Request(['path' => '../etc/passwd'])))->toStartWith('Error: Path [../etc/passwd] is outside');

    $fake->assertDeleted('tmp/old.txt');
});
