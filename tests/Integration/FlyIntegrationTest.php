<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Facades\Computer;
use Illuminate\Support\Facades\Storage;

use function Eznix86\PestPluginTestContainers\rustfs;

beforeEach(function (): void {
    requiresEnv('COMPUTER_TEST_FLY_TOKEN', 'COMPUTER_TEST_FLY_APP');

    config()->set('computer.computers.fly', [
        'driver' => 'fly',
        'token' => getenv('COMPUTER_TEST_FLY_TOKEN'),
        'app' => getenv('COMPUTER_TEST_FLY_APP'),
        'image' => 'ubuntu:26.04',
        'region' => getenv('COMPUTER_TEST_FLY_REGION') ?: 'jnb',
        'guest' => ['cpu_kind' => 'shared', 'cpus' => 1, 'memory_mb' => 256],
        'volume_gb' => 1,
        'root' => '/workspace',
        'stop' => 'suspend',
        'timeout' => 30,
    ]);
});

it('creates a machine, runs commands, moves files and keeps them after a suspend', function (): void {
    withComputer(Computer::on('fly', 'it-'.bin2hex(random_bytes(3))), function ($computer): void {
        $result = $computer->exec('pwd; echo "$X"; echo err >&2; exit 3', new ExecOptions(env: ['X' => 'y']));

        expect($result->stdout)->toBe("/workspace\ny\n")
            ->and($result->stderr)->toBe("err\n")
            ->and($result->exitCode)->toBe(3);

        $binary = random_bytes(200_000);
        $computer->write('src/a.txt', 'hello');
        $computer->write('bin/blob', $binary);

        expect($computer->read('bin/blob'))->toBe($binary)
            ->and($computer->exec('cat a.txt', new ExecOptions(cwd: 'src'))->stdout)->toBe('hello')
            ->and(array_map(fn (FileEntry $e): string => $e->path, $computer->list()))->toBe(['bin', 'src']);

        $computer->stop();

        expect($computer->status())->toBe(Status::Suspended);

        $computer->start();

        expect($computer->read('src/a.txt'))->toBe('hello');
    });
});

it('moves 5 MiB of random bytes in chunks and gets them back unchanged', function (): void {
    withComputer(Computer::on('fly', 'it-big-'.bin2hex(random_bytes(3))), function ($computer): void {
        $binary = random_bytes(5 * 1024 * 1024);

        $computer->write('big.bin', $binary);

        expect($computer->read('big.bin'))->toBe($binary);
    });
});

it('reports a command that runs past its timeout after a normal command succeeded', function (): void {
    withComputer(Computer::on('fly', 'it-timeout-'.bin2hex(random_bytes(3))), fn ($computer) => expectRealTimeout($computer));
});

it('gives secrets to the command on stdin and redacts them from the tools', function (): void {
    withComputer(Computer::on('fly', 'it-secret-'.bin2hex(random_bytes(3))), fn ($computer) => expectSecretsRedacted($computer, 'ghp_fly_integration'));
});

it('moves files between an S3 bucket and the machine through temporary URLs', function (): void {
    $process = null;

    try {
        if ((string) getenv('COMPUTER_TEST_S3_ENDPOINT') !== '') {
            requiresEnv('COMPUTER_TEST_S3_KEY', 'COMPUTER_TEST_S3_SECRET', 'COMPUTER_TEST_S3_BUCKET');

            config()->set('filesystems.disks.s3it', [
                'driver' => 's3',
                'endpoint' => getenv('COMPUTER_TEST_S3_ENDPOINT'),
                'key' => getenv('COMPUTER_TEST_S3_KEY'),
                'secret' => getenv('COMPUTER_TEST_S3_SECRET'),
                'bucket' => getenv('COMPUTER_TEST_S3_BUCKET'),
                'region' => getenv('COMPUTER_TEST_S3_REGION') ?: 'us-east-1',
                'use_path_style_endpoint' => true,
                'throw' => true,
            ]);
        } else {
            if (getenv('COMPUTER_TEST_TUNNEL') !== 'w-share') {
                test()->markTestSkipped('Set COMPUTER_TEST_S3_* or COMPUTER_TEST_TUNNEL=w-share to run this test.');
            }

            requiresDocker();

            $rustfs = rustfs()
                ->asStorage('s3it')
                ->start();
            [$url, $process] = startTunnel($rustfs->mappedPort(9000));

            config()->set('filesystems.disks.s3it.endpoint', $url);
            config()->set('filesystems.disks.s3it.throw', true);
        }

        $disk = Storage::disk('s3it');
        $payload = random_bytes(300_000);
        $disk->put('uploads/fly.bin', $payload);

        config()->set('computer.computers.fly.image', 'alpine:3.25');

        withComputer(Computer::on('fly', 'it-url-'.bin2hex(random_bytes(3))), function ($computer) use ($disk, $payload): void {
            expect($computer->exec('apk add --no-cache curl > /dev/null', new ExecOptions(timeout: 120))->exitCode)->toBe(0);

            $computer->copyFromDisk('s3it', 'uploads/fly.bin', 'inbox/fly.bin', viaUrl: true);
            $computer->copyToDisk('inbox/fly.bin', 's3it', 'exports/fly.bin', viaUrl: true);

            expect($computer->read('inbox/fly.bin'))->toBe($payload)
                ->and($disk->get('exports/fly.bin'))->toBe($payload);
        });
    } finally {
        $process?->stop();
    }
});
