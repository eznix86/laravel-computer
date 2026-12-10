<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;

it('runs commands with separate stdout, stderr and exit code', function (): void {
    $result = Computer::on()->exec('echo out; echo err >&2; exit 3');

    expect($result->stdout)->toBe("out\n")
        ->and($result->stderr)->toBe("err\n")
        ->and($result->exitCode)->toBe(3);
});

it('runs in the root, or in the given cwd, with per-call env', function (): void {
    $computer = Computer::on('local', 'cwd');
    $computer->write('src/a.txt', 'a');

    expect($computer->exec('ls')->stdout)->toContain('src')
        ->and($computer->exec('ls', new ExecOptions(cwd: 'src'))->stdout)->toBe("a.txt\n")
        ->and($computer->exec('echo $TOKEN', new ExecOptions(env: ['TOKEN' => 'secret']))->stdout)->toBe("secret\n")
        ->and($computer->exec('echo "[$TOKEN]"')->stdout)->toBe("[]\n");
});

it('shares files between the file API and commands', function (): void {
    $computer = Computer::on();

    $computer->write('/notes/today.md', 'hello');
    $computer->exec('echo world > notes/tomorrow.md');

    expect($computer->exec('cat notes/today.md')->stdout)->toBe('hello')
        ->and($computer->read('notes/tomorrow.md'))->toBe("world\n")
        ->and(array_map(fn (FileEntry $e): string => $e->path, $computer->list('notes')))->toBe(['notes/today.md', 'notes/tomorrow.md'])
        ->and($computer->list('notes')[0]->size)->toBe(5);
});

it('keeps hidden files with a leading dot', function (): void {
    $computer = Computer::on();
    $computer->write('.env.example', 'A=1');

    expect($computer->read('.env.example'))->toBe('A=1')
        ->and($computer->exec('cat .env.example')->stdout)->toBe('A=1');
});

it('isolates named instances in their own folder', function (): void {
    Computer::on('local', 'team-1')->write('secret.txt', 'one');

    expect(Computer::on('local', 'team-2')->exists('secret.txt'))->toBeFalse()
        ->and(file_get_contents($this->scratch.'/bashbox/team-1/secret.txt'))->toBe('one');
});

it('persists read-write instances across processes', function (): void {
    Computer::on('local', 'durable')->write('kept.txt', 'yes');
    Computer::forgetInstances();

    expect(Computer::on('local', 'durable')->read('kept.txt'))->toBe('yes');
});

it('forgets memory instances when the computer object goes away', function (): void {
    $config = ComputerConfigFactory::new()->bashbox($this->scratch.'/mem', 'memory')->make();

    $first = Computer::build($config, 'scratch');
    $first->write('tmp.txt', 'gone');

    expect($first->read('tmp.txt'))->toBe('gone')
        ->and(Computer::build($config, 'scratch')->exists('tmp.txt'))->toBeFalse()
        ->and($this->scratch.'/mem')->not->toBeDirectory();
});

it('shares the in-memory filesystem when withEnv or withSecrets is called before first use', function (): void {
    $computer = Computer::build(ComputerConfigFactory::new()->bashbox($this->scratch.'/mem', 'memory')->make());

    $withEnv = $computer->withEnv(['APP_ENV' => 'test']);
    $withSecrets = $computer->withSecrets(['TOKEN' => 'secret']);

    $withEnv->write('from-env.txt', 'one');
    $withSecrets->write('from-secrets.txt', 'two');

    expect($computer->read('from-env.txt'))->toBe('one')
        ->and($computer->read('from-secrets.txt'))->toBe('two')
        ->and($withEnv->read('from-secrets.txt'))->toBe('two');
});

it('shares the overlay upper layer when withEnv is called before first use', function (): void {
    mkdir($lower = $this->scratch.'/lower-clone');
    file_put_contents("{$lower}/README.md", 'base');
    $computer = Computer::build(ComputerConfigFactory::new()->bashbox($this->scratch.'/x', 'overlay')->make(['overlay' => $lower]));

    $scoped = $computer->withEnv(['APP_ENV' => 'test']);
    $scoped->write('README.md', 'updated');

    expect($computer->read('README.md'))->toBe('updated');
});

it('does not create the read-write root directory when withEnv is called before first use', function (): void {
    $computer = Computer::on('local', 'lazy-root');
    $computer->withEnv(['APP_ENV' => 'test']);

    expect($computer->status())->toBe(Status::Missing);
});

it('reads from the overlay directory and keeps writes in memory', function (): void {
    mkdir($lower = $this->scratch.'/lower');
    file_put_contents("{$lower}/README.md", 'base');
    $computer = Computer::build(ComputerConfigFactory::new()->bashbox($this->scratch.'/x', 'overlay')->make(['overlay' => $lower]));

    $computer->write('README.md', 'changed');

    expect($computer->read('README.md'))->toBe('changed')
        ->and(file_get_contents("{$lower}/README.md"))->toBe('base');
});

it('requires an existing overlay directory', function (): void {
    Computer::build(ComputerConfigFactory::new()->bashbox($this->scratch, 'overlay')->make())->exec('ls');
})->throws(ComputerException::class, "needs an existing 'overlay' directory");

it('rejects paths that escape the root', function (string $path): void {
    Computer::on()->read($path);
})->throws(InvalidPath::class)->with(['../outside.txt', '/../../etc/passwd', 'a/../../b']);

it('does not follow a symlink out of a read-write root', function (): void {
    $computer = Computer::on('local', 'links');
    $computer->write('inside.txt', 'in');
    file_put_contents($this->scratch.'/outside.txt', 'secret');
    symlink($this->scratch.'/outside.txt', $this->scratch.'/bashbox/links/escape');

    expect(fn () => $computer->read('escape'))->toThrow(ComputerException::class)
        ->and($computer->exec('cat escape')->stdout)->not->toContain('secret');
});

it('throws a clear error for missing files and ignores deleting them', function (): void {
    $computer = Computer::on();

    $computer->delete('nothing-here');

    expect(fn () => $computer->read('nothing-here'))->toThrow(ComputerException::class, 'File [nothing-here] does not exist.');
});

it('turns limit violations into a failed result', function (): void {
    config()->set('computer.computers.local.limits.max_loop_iterations', 5);

    $result = Computer::on('local', 'limits')->exec('for i in 1 2 3 4 5 6 7 8 9 10; do echo $i; done');

    expect($result->failed())->toBeTrue();
});

it('reports lifecycle status and refuses to destroy the shared root', function (): void {
    $computer = Computer::on('local', 'lifecycle');

    expect($computer->status())->toBe(Status::Missing);

    $computer->write('a.txt', 'a');

    expect($computer->status())->toBe(Status::Running);

    $computer->destroy();

    expect($computer->status())->toBe(Status::Missing)
        ->and(fn () => Computer::on()->destroy())->toThrow(ComputerException::class, 'Refusing to destroy');
});
