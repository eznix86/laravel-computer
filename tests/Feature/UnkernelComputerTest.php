<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Drivers\UnkernelComputer;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeHost;
use Eznix86\Computer\Tests\Fixtures\FakeUnkernel;
use Eznix86\Computer\Tests\Fixtures\PlainHost;

function runGuestScript(string $scratch, string $script): string
{
    $guest = $scratch.'/unkernel-guest-'.bin2hex(random_bytes(4));
    mkdir("{$guest}/.computer", 0755, true);
    mkdir("{$guest}/sub", 0755, true);

    $scriptPath = "{$guest}/.computer/run.sh";
    file_put_contents($scriptPath, str_replace(UnkernelComputer::GUEST_ROOT, $guest, $script));
    exec('sh '.escapeshellarg($scriptPath).' 2>/dev/null');

    return $guest;
}

beforeEach(function (): void {
    $this->host = new FakeHost($this->unkernel = new FakeUnkernel);
    Computer::extendHost('fake', fn () => $this->host);

    $this->config = ComputerConfigFactory::new()->unkernel()->make([
        'host' => ['type' => 'fake'],
        'path' => '/srv/computers',
        'distro' => 'alpine',
        'memory' => 512,
        'timeout' => 60,
    ]);
    config()->set('computer.computers.sandbox', $this->config);
});

it('boots unkernel with the pinned binary, disk, mount and timeout', function (): void {
    Computer::on('sandbox', 'demo')->exec('ls');

    expect($this->host->runs[0]['command'])->toBe([
        'npx', '--yes', 'unkernel@0.3.0-261202-b033dc7',
        '--distro', 'alpine',
        '--mem', '512',
        '--no-net',
        '--data', '/srv/computers/demo.img',
        '--mount', '/srv/computers/demo:/workspace',
        '--timeout', '60',
        '--input', UnkernelComputer::BOOT_INPUT,
    ])->and($this->host->runs[0]['timeout'])->toBe(90);
});

it('enables the network only when configured', function (): void {
    config()->set('computer.computers.sandbox.network', true);

    Computer::on('sandbox')->exec('ls');

    expect($this->host->runs[0]['command'])->not->toContain('--no-net')
        ->and($this->host->runs[0]['command'])->toContain('/srv/computers/default.img');
});

it('returns stdout, stderr and exit code from the control files, not the console', function (): void {
    $this->unkernel->respond('ls /nope', stderr: "ls: /nope: No such file or directory\n", exitCode: 1);

    $result = Computer::on('sandbox', 'demo')->exec('ls /nope');

    expect($result->exitCode)->toBe(1)
        ->and($result->stderr)->toContain('No such file')
        ->and($result->stdout)->toBeEmpty();
});

it('writes the command verbatim into a script with per-call env', function (): void {
    Computer::on('sandbox', 'demo')->exec('echo "{$HOME}" \'q\'', new ExecOptions(env: ['API_KEY' => "it's"]));

    $script = $this->unkernel->boots[0]['script'];

    expect($this->unkernel->boots[0]['command'])->toBe('echo "{$HOME}" \'q\'')
        ->and($script)->toStartWith("cd '/workspace' 2> /workspace/.computer/err")
        ->and($script)->toContain("export API_KEY='it'\\''s'")
        ->and($script)->toContain('echo "$__c" > /workspace/.computer/code')
        ->and($script)->toContain('trap __computer_exit EXIT');
});

it('rejects unsafe environment variable names', function (): void {
    Computer::on('sandbox')->exec('ls', new ExecOptions(env: ['BAD-NAME' => 'x']));
})->throws(ComputerException::class, 'Environment variable name [BAD-NAME] is not valid.');

it('keeps the working directory between execs unless one is given', function (): void {
    $this->unkernel->respond('cd src', cwd: 'src');
    $computer = Computer::on('sandbox', 'demo');

    $computer->exec('cd src');
    $computer->exec('pwd');
    $computer->exec('pwd', new ExecOptions(cwd: 'docs'));

    expect($this->unkernel->boots[1]['script'])->toStartWith("cd '/workspace/src'")
        ->and($this->unkernel->boots[2]['script'])->toStartWith("cd '/workspace/docs'");
});

it('clears stale results before each run', function (): void {
    $this->unkernel->respond('first', stdout: 'one');
    $computer = Computer::on('sandbox', 'demo');
    $computer->exec('first');

    $this->unkernel->hang();

    expect($computer->exec('second')->stdout)->toBe('partial');
});

it('reports a timeout with exit code 124', function (): void {
    $this->unkernel->hang();

    $result = Computer::on('sandbox')->exec('sleep 999', new ExecOptions(timeout: 5));

    expect($result->timedOut)->toBeTrue()
        ->and($result->exitCode)->toBe(124)
        ->and($this->host->runs[0]['command'])->toContain('5');
});

it('throws when the machine fails to boot, with the cleaned console tail', function (): void {
    $this->unkernel->crash(253, "\e[31mKernel panic\e[0m - not syncing");

    expect(fn () => Computer::on('sandbox')->exec('ls'))
        ->toThrow(ComputerUnavailable::class, "unkernel exited with code 253:\nKernel panic - not syncing");
});

it('works on files through the host without booting', function (): void {
    $computer = Computer::on('sandbox', 'demo');

    $computer->write('src/app.php', '<?php');

    expect($this->host->files['/srv/computers/demo/src/app.php'])->toBe('<?php')
        ->and($computer->read('src/app.php'))->toBe('<?php')
        ->and($computer->list('src')[0]->path)->toBe('src/app.php')
        ->and($this->host->runs)->toBe([]);
});

it('hides the control directory from the file API', function (): void {
    $computer = Computer::on('sandbox', 'demo');
    $computer->exec('ls');
    $computer->write('a.txt', 'a');

    expect(array_map(fn (FileEntry $e): string => $e->path, $computer->list()))->toBe(['a.txt'])
        ->and(fn () => $computer->read('.computer/run.sh'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->delete('/.computer'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->exec('ls', new ExecOptions(cwd: '.computer')))->toThrow(InvalidPath::class);
});

it('refuses symlinks that point outside the workspace', function (): void {
    $computer = Computer::on('sandbox', 'demo');
    $computer->write('ok.txt', 'ok');

    $this->host->put('/etc/passwd', 'root:x:0:0');
    $this->host->symlink('/srv/computers/demo/passwd', '/etc/passwd');

    $computer->read('passwd');
})->throws(InvalidPath::class);

it('refuses dangling symlinks at the leaf or in an intermediate directory', function (): void {
    $computer = Computer::on('sandbox', 'demo');
    $computer->write('ok.txt', 'ok');

    $this->host->symlink('/srv/computers/demo/dangling', '/etc/cron.d/evil');
    $this->host->symlink('/srv/computers/demo/dangling-dir', '/etc/nonexistent');

    expect(fn () => $computer->write('dangling', 'evil'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->read('dangling'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->write('dangling-dir/file.txt', 'evil'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->exists('dangling-dir/file.txt'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->delete('dangling'))->toThrow(InvalidPath::class);
});

it('maps lifecycle onto the disk image', function (): void {
    $computer = Computer::on('sandbox', 'demo');

    expect($computer->status())->toBe(Status::Missing);

    $computer->exec('ls');

    expect($computer->status())->toBe(Status::Stopped);

    $computer->destroy();

    expect($computer->status())->toBe(Status::Missing)
        ->and($this->host->exists('/srv/computers/demo'))->toBeFalse();
});

it('refuses keep_state until snapshots are supported', function (): void {
    config()->set('computer.computers.sandbox.keep_state', true);

    Computer::on('sandbox');
})->throws(ComputerException::class, 'keep_state');

it('maps /workspace, the root the guest sees, to the workspace on the host', function (): void {
    $computer = Computer::on('sandbox', 'demo');

    $computer->write('/workspace/src/app.php', '<?php');

    expect($this->host->files['/srv/computers/demo/src/app.php'])->toBe('<?php');
});

it('deletes the script with its env from the host once the run ends, even when the machine fails', function (): void {
    $computer = Computer::on('sandbox', 'demo');

    $computer->exec('echo $TOKEN', new ExecOptions(env: ['TOKEN' => 'ghp_secret_value']));

    expect($this->host->exists('/srv/computers/demo/.computer/run.sh'))->toBeFalse();

    $this->unkernel->crash(253, 'Kernel panic');

    expect(fn () => $computer->exec('echo $TOKEN', new ExecOptions(env: ['TOKEN' => 'ghp_secret_value'])))->toThrow(ComputerUnavailable::class)
        ->and($this->host->exists('/srv/computers/demo/.computer/run.sh'))->toBeFalse();
});

it('records exit code, cwd and output when the command calls exit', function (string $command, int $expectedCode, string $expectedCwd, string $expectedStdout): void {
    Computer::on('sandbox', 'demo')->exec($command);

    $guest = runGuestScript($this->scratch, $this->unkernel->boots[0]['script']);

    expect((int) trim((string) file_get_contents("{$guest}/.computer/code")))->toBe($expectedCode)
        ->and(trim((string) file_get_contents("{$guest}/.computer/cwd")))->toBe($expectedCwd)
        ->and((string) file_get_contents("{$guest}/.computer/out"))->toBe($expectedStdout);
})->with([
    'exit 0' => ['echo ok; exit 0', 0, '.', "ok\n"],
    'exit 1 after cd' => ['cd sub; echo done; exit 7', 7, 'sub', "done\n"],
]);

it('records a failing exit code and the error when the command has an unmatched brace', function (): void {
    Computer::on('sandbox', 'demo')->exec('}');

    $guest = runGuestScript($this->scratch, $this->unkernel->boots[0]['script']);

    expect((int) trim((string) file_get_contents("{$guest}/.computer/code")))->not->toBe(0)
        ->and(trim((string) file_get_contents("{$guest}/.computer/err")))->not->toBeEmpty()
        ->and(trim((string) file_get_contents("{$guest}/.computer/cwd")))->toBe('.');
});

it('works with a custom host that implements only the Host contract', function (): void {
    Computer::extendHost('plain', fn (): PlainHost => new PlainHost($this->host));
    config()->set('computer.computers.sandbox.host', ['type' => 'plain']);

    $computer = Computer::on('sandbox', 'demo');
    $computer->write('notes.md', 'hi');

    expect($computer->read('notes.md'))->toBe('hi');
});
