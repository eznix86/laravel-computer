<?php

use Eznix86\Computer\Contracts\Computer as ComputerContract;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Drivers\MachineDriver;
use Eznix86\Computer\Events\CommandExecuting;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Testing\FakeComputer;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Computer::fake();
    $this->computer = Computer::on('sandbox', 'files');
});

it('sends a download with the file name, its type and a safe fallback name', function (): void {
    $this->computer->write('out/site.zip', "PK\x03\x04".str_repeat("\0", 30));

    $response = $this->computer->download('out/site.zip', 'Résumé 2026.zip');

    expect($response->headers->get('Content-Type'))->toBe('application/zip')
        ->and($response->headers->get('Content-Disposition'))->toBe("attachment; filename=\"R_sum_ 2026.zip\"; filename*=utf-8''R%C3%A9sum%C3%A9%202026.zip");
});

it('names the file after its source when no target is given', function (): void {
    Storage::fake('exports');
    $this->computer->write('out/report.pdf', 'pdf');

    expect($this->computer->copyToDisk('out/report.pdf', 'exports'))->toBe('report.pdf')
        ->and(Storage::disk('exports')->get('report.pdf'))->toBe('pdf')
        ->and($this->computer->copyFromDisk('exports', 'report.pdf'))->toBe('report.pdf');
});

it('uploads a local path', function (): void {
    $local = tempnam(sys_get_temp_dir(), 'computer');
    file_put_contents($local, 'data');

    $this->computer->upload($local, 'in/data.txt');

    expect($this->computer->read('in/data.txt'))->toBe('data');
    File::delete($local);
});

it('refuses a local file that does not exist, and a disk file that does not exist', function (): void {
    Storage::fake('exports');

    expect(fn () => $this->computer->upload('/nope/missing.pdf', 'a.pdf'))->toThrow(ComputerException::class, 'Local file [/nope/missing.pdf] cannot be read.')
        ->and(fn () => $this->computer->copyFromDisk('exports', 'missing.pdf'))->toThrow(ComputerException::class, 'File [missing.pdf] does not exist on disk [exports].');
});

it('removes a file given with withFile once the callback is done, even when it throws', function (): void {
    $seen = $this->computer->withFile('.netrc', 'machine github.com', fn (ComputerContract $computer): string => $computer->read('.netrc'));

    expect($seen)->toBe('machine github.com')
        ->and($this->computer->exists('.netrc'))->toBeFalse()
        ->and(fn () => $this->computer->withFile('.netrc', 'x', fn (): never => throw new RuntimeException('push failed')))->toThrow(RuntimeException::class, 'push failed')
        ->and($this->computer->exists('.netrc'))->toBeFalse();
});

it('downloads a disk file in the computer through a temporary URL that only travels as a secret', function (): void {
    $fake = Computer::fake();
    Storage::fake('s3')->buildTemporaryUrlsUsing(fn (string $path): string => "https://files.test/{$path}?signature=s3cr3t-signature");
    Storage::disk('s3')->put('uploads/video.mp4', str_repeat('v', 42));
    Event::fake([CommandExecuting::class]);

    expect(Computer::on('sandbox', 'files')->copyFromDisk('s3', 'uploads/video.mp4', 'inbox/video.mp4', viaUrl: true))->toBe('inbox/video.mp4');

    $fake->assertExecuted(fn (string $command, FakeComputer $computer, ExecOptions $options): bool => str_contains($command, 'curl -fsSL --retry 2 -o "$COMPUTER_TRANSFER_PART" "$COMPUTER_TRANSFER_URL"')
        && str_contains($command, 'mv -f "$COMPUTER_TRANSFER_PART" "$COMPUTER_TRANSFER_FILE"')
        && ! str_contains($command, 'inbox/video.mp4')
        && $options->env['COMPUTER_TRANSFER_FILE'] === 'inbox/video.mp4'
        && $options->env['COMPUTER_TRANSFER_PART'] === 'inbox/video.mp4.part'
        && $options->env['COMPUTER_TRANSFER_SIZE'] === '42'
        && $options->env['COMPUTER_TRANSFER_URL'] === 'https://files.test/uploads/video.mp4?signature=s3cr3t-signature');
    Event::assertDispatched(fn (CommandExecuting $event): bool => ! str_contains(serialize($event->options), 's3cr3t-signature') && ! str_contains($event->command, 's3cr3t-signature'));
});

it('uploads a computer file to a disk through a temporary upload URL with its signed headers', function (): void {
    $fake = Computer::fake()->expect('/wc -c/', stdout: "12\n");
    Storage::fake('s3')->buildTemporaryUploadUrlsUsing(fn (string $path): array => [
        'url' => "https://files.test/{$path}?signature=s3cr3t-signature",
        'headers' => ['Host' => ['files.test'], 'x-amz-security-token' => 'secret-header-token'],
    ]);
    Storage::disk('s3')->put('exports/site.zip', str_repeat('z', 12));
    Event::fake([CommandExecuting::class]);

    expect(Computer::on('sandbox', 'files')->copyToDisk('out/site.zip', 's3', 'exports/site.zip', viaUrl: true))->toBe('exports/site.zip');

    $fake->assertExecuted(fn (string $command, FakeComputer $computer, ExecOptions $options): bool => str_contains($command, 'curl -fsS --retry 2 -o /dev/null -X PUT -T "$COMPUTER_TRANSFER_PATH" "$@" "$COMPUTER_TRANSFER_URL"')
        && ! str_contains($command, 'out/site.zip')
        && ! str_contains($command, 'secret-header-token')
        && $options->env['COMPUTER_TRANSFER_PATH'] === 'out/site.zip'
        && $options->env['COMPUTER_TRANSFER_HEADER_COUNT'] === '2'
        && $options->env['COMPUTER_TRANSFER_URL'] === 'https://files.test/exports/site.zip?signature=s3cr3t-signature'
        && $options->env['COMPUTER_TRANSFER_HEADER_0'] === 'Host: files.test'
        && $options->env['COMPUTER_TRANSFER_HEADER_1'] === 'x-amz-security-token: secret-header-token');
    Event::assertDispatched(fn (CommandExecuting $event): bool => ! str_contains(serialize($event->options), 'secret-header-token')
        && ! str_contains($event->command, 'secret-header-token')
        && ! str_contains($event->command, 's3cr3t-signature'));
});

it('reads the uploaded byte count even when a secret is a digit of it', function (): void {
    Computer::fake()->expect('/wc -c/', stdout: "12\n");
    Storage::fake('s3')->buildTemporaryUploadUrlsUsing(fn (string $path): array => ['url' => "https://files.test/{$path}", 'headers' => []]);
    Storage::disk('s3')->put('exports/site.zip', str_repeat('z', 12));

    $computer = Computer::on('sandbox', 'files')->withSecrets(['PIN' => '1']);

    expect($computer->copyToDisk('out/site.zip', 's3', 'exports/site.zip', viaUrl: true))->toBe('exports/site.zip');
});

it('fails with the computer error and keeps the temporary URL out of it', function (): void {
    Computer::fake()->expect('/curl/', stderr: 'wget: server returned error: HTTP/1.1 403 Forbidden for https://files.test/a.pdf?signature=s3cr3t-signature', exitCode: 8);
    Storage::fake('s3')->buildTemporaryUrlsUsing(fn (string $path): string => "https://files.test/{$path}?signature=s3cr3t-signature");
    Storage::disk('s3')->put('a.pdf', 'pdf');

    expect(fn () => Computer::on('sandbox', 'files')->copyFromDisk('s3', 'a.pdf', viaUrl: true))
        ->toThrow(ComputerException::class, 'Could not download [a.pdf] from disk [s3]: wget: server returned error: HTTP/1.1 403 Forbidden for [redacted]');
});

it('keeps a URL transfer inside the root', function (): void {
    Computer::fake();
    Storage::fake('s3')->buildTemporaryUrlsUsing(fn (string $path): string => "https://files.test/{$path}");

    Computer::on('docker', 'files')->copyFromDisk('s3', 'a.pdf', '../../etc/cron.d/a', viaUrl: true);
})->throws(InvalidPath::class);

it('refuses an upload the server accepted but did not store, and a download whose source is missing', function (): void {
    Computer::fake()->expect('/wc -c/', stdout: "12\n");
    Storage::fake('s3')->buildTemporaryUploadUrlsUsing(fn (string $path): array => ['url' => "https://files.test/{$path}", 'headers' => []]);

    expect(fn () => Computer::on('sandbox', 'files')->copyToDisk('out/site.zip', 's3', viaUrl: true))
        ->toThrow(ComputerException::class, 'Could not upload [out/site.zip] to disk [s3]: sent 12 bytes, but the disk has no file.')
        ->and(fn () => Computer::on('sandbox', 'files')->copyFromDisk('s3', 'missing.pdf', viaUrl: true))
        ->toThrow(ComputerException::class, 'File [missing.pdf] does not exist on disk [s3].');
});

it('executes the transfer download script cleanly in POSIX sh', function (): void {
    $dir = $this->scratch.'/transfer-dl-'.bin2hex(random_bytes(4));
    $bin = "{$dir}/bin";
    mkdir($bin, 0755, true);

    file_put_contents("{$bin}/curl", "#!/bin/sh\nout=\"\"\nwhile [ \$# -gt 0 ]; do\n    if [ \"\$1\" = \"-o\" ]; then out=\"\$2\"; shift 2; else shift; fi\ndone\nprintf 'hello world' > \"\$out\"\n");
    chmod("{$bin}/curl", 0755);

    $target = "{$dir}/nested/file.txt";
    $process = new Process(['sh', '-c', MachineDriver::TRANSFER_DOWNLOAD_SCRIPT], null, [
        'PATH' => "{$bin}:".getenv('PATH'),
        'COMPUTER_TRANSFER_URL' => 'https://files.test/file.txt?sig=1',
        'COMPUTER_TRANSFER_FILE' => $target,
        'COMPUTER_TRANSFER_PART' => "{$target}.part",
        'COMPUTER_TRANSFER_SIZE' => '11',
    ]);
    $process->run();

    expect($process->isSuccessful())->toBeTrue()
        ->and(file_get_contents($target))->toBe('hello world')
        ->and(file_exists("{$target}.part"))->toBeFalse();
});

it('executes the transfer upload script and passes indexed headers cleanly in POSIX sh', function (): void {
    $dir = $this->scratch.'/transfer-ul-'.bin2hex(random_bytes(4));
    $bin = "{$dir}/bin";
    mkdir($bin, 0755, true);

    $argsFile = "{$dir}/curl-args.txt";
    file_put_contents("{$bin}/curl", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > ".escapeshellarg($argsFile)."\n");
    chmod("{$bin}/curl", 0755);

    $source = "{$dir}/payload.bin";
    file_put_contents($source, '0123456789ab');

    $process = new Process(['sh', '-c', MachineDriver::TRANSFER_UPLOAD_SCRIPT], null, [
        'PATH' => "{$bin}:".getenv('PATH'),
        'COMPUTER_TRANSFER_URL' => 'https://files.test/upload?sig=1',
        'COMPUTER_TRANSFER_PATH' => $source,
        'COMPUTER_TRANSFER_HEADER_COUNT' => '2',
        'COMPUTER_TRANSFER_HEADER_0' => 'Host: files.test',
        'COMPUTER_TRANSFER_HEADER_1' => 'X-Token: a b \'c\' $(nope)',
    ]);
    $process->run();

    expect($process->isSuccessful())->toBeTrue()
        ->and(explode("\n", rtrim((string) file_get_contents($argsFile), "\n")))->toBe([
            '-fsS',
            '--retry',
            '2',
            '-o',
            '/dev/null',
            '-X',
            'PUT',
            '-T',
            $source,
            '-H',
            'Host: files.test',
            '-H',
            'X-Token: a b \'c\' $(nope)',
            'https://files.test/upload?sig=1',
        ]);
});
