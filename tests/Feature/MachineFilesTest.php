<?php

use Eznix86\Computer\Contracts\Computer as ComputerContract;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Drivers\MachineDriver;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeDocker;
use Eznix86\Computer\Tests\Fixtures\FakeFlyApi;
use Eznix86\Computer\Tests\Fixtures\FakeHost;
use Eznix86\Computer\Tests\Fixtures\FakeKubectl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

dataset('machines', [
    'docker' => function () {
        Computer::extendHost('fake', fn (): FakeHost => new FakeHost(new FakeDocker));

        return Computer::build(ComputerConfigFactory::new()->docker()->make(['host' => ['type' => 'fake']]), 'files');
    },
    'kubernetes' => function () {
        Computer::extendHost('fake', fn (): FakeHost => new FakeHost(new FakeKubectl));

        return Computer::build(ComputerConfigFactory::new()->kubernetes()->make(['host' => ['type' => 'fake']]), 'files');
    },
    'fly' => function () {
        FakeFlyApi::install();

        return Computer::build(ComputerConfigFactory::new()->fly()->make(), 'files');
    },
]);

it('round-trips text and binary files', function (ComputerContract $computer): void {
    $binary = random_bytes(300);

    $computer->write('/workspace/src/app.php', "<?php\necho 'hi';\n");
    $computer->write('img/logo.png', $binary);

    expect($computer->read('src/app.php'))->toBe("<?php\necho 'hi';\n")
        ->and($computer->read('img/logo.png'))->toBe($binary);
})->with('machines');

it('lists, checks and deletes files', function (ComputerContract $computer): void {
    $computer->write('src/a.php', 'a');
    $computer->write('src/b.php', 'bb');
    $computer->write('.env', 'X=1');

    expect(array_map(fn (FileEntry $e): array => [$e->path, $e->type, $e->size], $computer->list()))->toBe([
        ['.env', 'file', 3],
        ['src', 'directory', null],
    ])->and(array_map(fn (FileEntry $e): string => $e->path, $computer->list('src')))->toBe(['src/a.php', 'src/b.php'])
        ->and($computer->exists('src/b.php'))->toBeTrue();

    $computer->delete('src');

    expect($computer->exists('src/b.php'))->toBeFalse()
        ->and(fn (): array => $computer->list('src'))->toThrow(ComputerException::class, 'Directory [src] does not exist.')
        ->and(fn (): string => $computer->read('src/a.php'))->toThrow(ComputerException::class, 'File [src/a.php] does not exist.');
})->with('machines');

it('keeps paths inside the root', function (ComputerContract $computer): void {
    $computer->read('../../etc/shadow');
})->with('machines')->throws(InvalidPath::class);

it('reads an exact byte count and checks the size, because a pod exec can see end of input early', function (ComputerContract $computer): void {
    $computer->write('a.txt', 'hello');
    $writeScript = view('computer::scripts.machine.write')->render();

    expect($writeScript)->toContain('head -c "$2"')
        ->and($writeScript)->toContain('= "$3" ]')
        ->and($computer->read('a.txt'))->toBe('hello');
})->with('machines');

it('accepts the absolute paths a model sees in pwd, because they point inside the root', function (Closure $make): void {
    $computer = $make();

    $computer->write('/workspace/primes.pl', 'print 2;');

    expect($computer->read('primes.pl'))->toBe('print 2;')
        ->and($computer->exists('/workspace/primes.pl'))->toBeTrue()
        ->and(array_map(fn ($entry): string => $entry->path, $computer->list('/workspace')))->toBe(['primes.pl']);
})->with('machines');

it('refuses an absolute path outside the root, so the model learns where its file went', function (Closure $make): void {
    $computer = $make();

    expect(fn () => $computer->write('/tmp/primes.pl', 'x'))->toThrow(InvalidPath::class, "Path [/tmp/primes.pl] is outside the computer's root [/workspace]. Use a path inside it.")
        ->and(fn () => $computer->read('/workspaces/a.txt'))->toThrow(InvalidPath::class)
        ->and($computer->list())->toBe([]);
})->with('machines');

it('moves files between the app, a disk and the computer', function (ComputerContract $computer): void {
    Storage::fake('exports');
    $pdf = UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.7\n".random_bytes(200));

    $computer->upload($pdf, 'inbox/report.pdf');
    $computer->copyToDisk('inbox/report.pdf', 'exports', 'archive/report.pdf');
    $computer->copyFromDisk('exports', 'archive/report.pdf', 'restored.pdf');

    expect($computer->read('restored.pdf'))->toBe($pdf->getContent())
        ->and(Storage::disk('exports')->get('archive/report.pdf'))->toBe($pdf->getContent())
        ->and($computer->download('restored.pdf')->getContent())->toBe($pdf->getContent());
})->with('machines');

it('moves a file larger than the exec limits of Fly in parts, and leaves no part behind', function (ComputerContract $computer): void {
    $video = random_bytes(5 * 1024 * 1024 + 7);

    $computer->write('inbox/video.mp4', $video);

    expect($computer->read('inbox/video.mp4'))->toBe($video)
        ->and(array_map(fn (FileEntry $entry): string => $entry->path, $computer->list('inbox')))->toBe(['inbox/video.mp4']);
})->with('machines');

it('throws when a chunked read returns fewer bytes than expected', function (): void {
    $host = new FakeHost(new FakeDocker);
    Computer::extendHost('fake', fn (): FakeHost => $host);

    $computer = new class(ComputerConfigFactory::new()->docker()->make(['host' => ['type' => 'fake']]), 'chunked', 'test') extends MachineDriver
    {
        protected function chunkBytes(): int
        {
            return 4;
        }

        protected function execute(array $command, ?string $input, int $timeout): ProcessResult
        {
            if ($command[0] === 'sh' && $command[2] === view('computer::scripts.machine.size')->render()) {
                return new ProcessResult("10\n", '', 0);
            }

            if ($command[0] === 'sh' && $command[2] === view('computer::scripts.machine.chunk')->render()) {
                return new ProcessResult(base64_encode('ab'), '', 0);
            }

            return new ProcessResult('', '', 0);
        }

        protected function provision(): void {}

        protected function currentStatus(): Status
        {
            return Status::Running;
        }

        protected function resume(): void {}

        protected function remove(): void {}
    };

    expect(fn (): string => $computer->read('truncated.bin'))
        ->toThrow(ComputerException::class, 'Could not read [truncated.bin]: expected 10 bytes, got 6.');
});

it('includes stderr when readFile fails for a reason other than a missing file', function (): void {
    $docker = new FakeDocker;
    $host = new FakeHost(function (array $argv, ?string $input, int $timeout, FakeHost $host) use ($docker): ProcessResult {
        if (in_array('base64', $argv, true)) {
            return new ProcessResult('', "base64: /workspace/secret.txt: Permission denied\n", 1);
        }

        return ($docker)($argv, $input, $timeout, $host);
    });
    Computer::extendHost('fake', fn (): FakeHost => $host);

    $computer = Computer::build(ComputerConfigFactory::new()->docker()->make(['host' => ['type' => 'fake']]), 'files');

    expect(fn (): string => $computer->read('secret.txt'))
        ->toThrow(ComputerException::class, 'Could not read [secret.txt]: base64: /workspace/secret.txt: Permission denied');
});

it('throws when deletePath fails with a non-zero exit code', function (): void {
    $docker = new FakeDocker;
    $host = new FakeHost(function (array $argv, ?string $input, int $timeout, FakeHost $host) use ($docker): ProcessResult {
        if (in_array('rm', $argv, true)) {
            return new ProcessResult('', "rm: cannot remove '/workspace/locked': Permission denied\n", 1);
        }

        return ($docker)($argv, $input, $timeout, $host);
    });
    Computer::extendHost('fake', fn (): FakeHost => $host);

    $computer = Computer::build(ComputerConfigFactory::new()->docker()->make(['host' => ['type' => 'fake']]), 'files');

    expect(fn () => $computer->delete('locked'))
        ->toThrow(ComputerException::class, "Could not delete [locked]: rm: cannot remove '/workspace/locked': Permission denied (exit code 1).");
});

it('lists filenames containing newlines and dangling symlinks cleanly', function (): void {
    $docker = new FakeDocker;
    Computer::extendHost('fake', fn (): FakeHost => new FakeHost($docker));

    $computer = Computer::build(ComputerConfigFactory::new()->docker()->make(['host' => ['type' => 'fake']]), 'files');
    $computer->write("line1\nline2.txt", 'abc');

    expect(array_map(fn (FileEntry $e): array => [$e->path, $e->type, $e->size], $computer->list()))
        ->toBe([["line1\nline2.txt", 'file', 3]]);

    $dir = $this->scratch.'/list-script-'.bin2hex(random_bytes(4));
    mkdir($dir, 0755, true);
    file_put_contents("{$dir}/line1\nline2.txt", 'abc');
    symlink("{$dir}/does-not-exist", "{$dir}/dangling");

    $process = new Process(['sh', '-c', view('computer::scripts.machine.list')->render(), 'sh', $dir]);
    $process->run();

    expect($process->isSuccessful())->toBeTrue()
        ->and($process->getErrorOutput())->toBeEmpty()
        ->and(array_values(array_filter(explode("\0", $process->getOutput()), fn (string $r): bool => $r !== '')))
        ->toBe(["f\t0\tdangling", "f\t3\tline1\nline2.txt"]);
});
