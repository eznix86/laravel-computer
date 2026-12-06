<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Illuminate\Support\Facades\Storage;

use function Eznix86\PestPluginTestContainers\rustfs;

beforeEach(function (): void {
    requiresDocker();

    $this->computer = Computer::build([
        'driver' => 'docker',
        'image' => 'alpine:3.25',
        'network' => 'host',
        'memory' => '256m',
        'timeout' => 60,
    ], 'it-'.bin2hex(random_bytes(3)));
});

afterEach(function (): void {
    if (isset($this->computer)) {
        $this->computer->destroy();
    }
});

it('runs commands in the root with separate output, exit codes and a working directory', function (): void {
    $this->computer->write('src/app.txt', 'x');

    $result = $this->computer->exec('pwd; ls; echo err >&2; exit 3', new ExecOptions(cwd: '/workspace/src'));

    expect($result->stdout)->toBe("/workspace/src\napp.txt\n")
        ->and($result->stderr)->toBe("err\n")
        ->and($result->exitCode)->toBe(3);
});

it('round-trips binary files of 20 MB and refuses paths outside the root', function (): void {
    $binary = random_bytes(20 * 1024 * 1024);

    $this->computer->write('/workspace/big.bin', $binary);

    expect($this->computer->read('big.bin'))->toBe($binary)
        ->and(array_map(fn (FileEntry $entry): array => [$entry->path, $entry->size], $this->computer->list()))->toBe([['big.bin', 20 * 1024 * 1024]])
        ->and(fn () => $this->computer->write('/tmp/a.txt', 'x'))->toThrow(InvalidPath::class)
        ->and(fn () => $this->computer->read('../../etc/passwd'))->toThrow(InvalidPath::class);
});

it('gives secrets to the command on stdin, closes stdin, and redacts them from the tools', function (): void {
    expectSecretsRedacted($this->computer, 'ghp_docker_integration');
});

it('keeps files across stop and start, and removes the container on destroy', function (): void {
    $this->computer->write('kept.txt', 'kept');

    $this->computer->stop();

    expect($this->computer->status())->toBe(Status::Stopped);

    $this->computer->start();

    expect($this->computer->read('kept.txt'))->toBe('kept');

    $this->computer->destroy();

    expect($this->computer->status())->toBe(Status::Missing);
});

it('moves files between an S3 bucket and the computer through temporary URLs, checking bytes on both ends', function (): void {
    rustfs()->asStorage('s3it')->start();
    $disk = Storage::disk('s3it');
    $video = random_bytes(12 * 1024 * 1024);
    $disk->put('uploads/video.mp4', $video);

    expect($this->computer->exec('apk add --no-cache curl > /dev/null')->exitCode)->toBe(0);

    $this->computer->copyFromDisk('s3it', 'uploads/video.mp4', 'inbox/video.mp4', viaUrl: true);
    $this->computer->exec('tar czf site.tgz inbox');
    $this->computer->copyToDisk('site.tgz', 's3it', 'exports/site.tgz', viaUrl: true);

    expect($this->computer->read('inbox/video.mp4'))->toBe($video)
        ->and($this->computer->list('inbox'))->toHaveCount(1)
        ->and($disk->get('exports/site.tgz'))->toBe($this->computer->read('site.tgz'))
        ->and(fn () => $this->computer->copyFromDisk('s3it', 'uploads/missing.mp4', viaUrl: true))->toThrow(ComputerException::class, 'does not exist on disk [s3it]');
});

it('moves files between an S3 bucket and the computer through the driver when there is no network', function (): void {
    rustfs()->asStorage('s3it')->start();
    $disk = Storage::disk('s3it');
    $disk->put('uploads/report.pdf', '%PDF-1.7 report');

    $computer = Computer::build(['driver' => 'docker', 'image' => 'alpine:3.25', 'network' => 'none'], 'it-offline-'.bin2hex(random_bytes(3)));

    withComputer($computer, function ($computer) use ($disk): void {
        expect(fn () => $computer->copyFromDisk('s3it', 'uploads/report.pdf', 'inbox/viaurl.pdf', viaUrl: true))->toThrow(ComputerException::class, 'Could not download');

        $computer->copyFromDisk('s3it', 'uploads/report.pdf', 'inbox/report.pdf');
        $computer->copyToDisk('inbox/report.pdf', 's3it', 'exports/report.pdf');

        expect($computer->exists('inbox/viaurl.pdf'))->toBeFalse()
            ->and($disk->get('exports/report.pdf'))->toBe('%PDF-1.7 report');
    });
});
