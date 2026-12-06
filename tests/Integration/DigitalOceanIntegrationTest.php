<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\PhpseclibConnector;
use Eznix86\Computer\Hosts\SshConnector;
use Illuminate\Support\Facades\Storage;

use function Eznix86\PestPluginTestContainers\rustfs;

beforeEach(function (): void {
    requiresEnv('COMPUTER_TEST_DO_TOKEN', 'COMPUTER_TEST_DO_KEY');

    $this->app->instance(SshConnector::class, new PhpseclibConnector);

    $sshFrom = (string) getenv('COMPUTER_TEST_DO_SSH_FROM');

    config()->set('computer.computers.do', [
        'driver' => 'digitalocean',
        'token' => getenv('COMPUTER_TEST_DO_TOKEN'),
        'key' => getenv('COMPUTER_TEST_DO_KEY'),
        'region' => getenv('COMPUTER_TEST_DO_REGION') ?: 'ams3',
        'size' => 's-1vcpu-512mb-10gb',
        'image' => 'ubuntu-26-04-x64',
        'ssh_from' => $sshFrom === '' ? ['0.0.0.0/0', '::/0'] : explode(',', $sshFrom),
        'root' => '/workspace',
        'boot_timeout' => 240,
        'timeout' => 30,
    ]);
});

it('creates a droplet, runs commands, moves files and keeps them after a power cycle', function (): void {
    $computer = Computer::on('do', 'it-'.bin2hex(random_bytes(3)));

    try {
        $result = $computer->exec('pwd; echo "$X"; echo err >&2; exit 3', new ExecOptions(env: ['X' => 'y']));

        expect($result->stdout)->toBe("/workspace\ny\n")
            ->and($result->stderr)->toBe("err\n")
            ->and($result->exitCode)->toBe(3)
            ->and($computer->exec('getent hosts deb.debian.org')->successful())->toBeTrue();

        $binary = random_bytes(200_000);
        $computer->write('src/a.txt', 'hello');
        $computer->write('bin/blob', $binary);

        expect($computer->read('bin/blob'))->toBe($binary)
            ->and($computer->exec('cat a.txt', new ExecOptions(cwd: 'src'))->stdout)->toBe('hello')
            ->and(array_map(fn (FileEntry $e): string => $e->path, $computer->list()))->toBe(['bin', 'src']);

        expectRealTimeout($computer);

        $computer->stop();

        expect($computer->status())->toBe(Status::Stopped);

        $computer->start();

        expect($computer->read('src/a.txt'))->toBe('hello');
    } finally {
        $computer->destroy();
    }

    waitUntilMissing($computer, 120);
});

it('gives secrets to the command on stdin, redacts them from the tools and refuses paths outside the root', function (): void {
    $computer = Computer::on('do', 'it-sec-'.bin2hex(random_bytes(3)));

    try {
        expectSecretsRedacted($computer, 'ghp_do_integration');

        $computer->write('inside.txt', 'ok');

        expect(fn () => $computer->read('/etc/passwd'))->toThrow(InvalidPath::class)
            ->and(fn () => $computer->read('../etc/passwd'))->toThrow(InvalidPath::class)
            ->and(fn () => $computer->write('a/../../escape.txt', 'x'))->toThrow(InvalidPath::class)
            ->and($computer->exists('/workspace/inside.txt'))->toBeTrue()
            ->and($computer->exec('test -e /escape.txt')->successful())->toBeFalse();
    } finally {
        $computer->destroy();
    }

    waitUntilMissing($computer, 120);
});

it('moves files between an S3 bucket and the droplet through temporary URLs', function (): void {
    if (getenv('COMPUTER_TEST_TUNNEL') !== 'w-share') {
        test()->markTestSkipped('Set COMPUTER_TEST_TUNNEL=w-share to run this test.');
    }

    requiresDocker();

    $process = null;

    try {
        $rustfs = rustfs()->asStorage('s3it')->start();
        [$url, $process] = startTunnel($rustfs->mappedPort(9000));

        config()->set('filesystems.disks.s3it.endpoint', $url);
        config()->set('filesystems.disks.s3it.throw', true);

        $disk = Storage::disk('s3it');
        $payload = random_bytes(300_000);
        $disk->put('uploads/do.bin', $payload);

        $computer = Computer::on('do', 'it-url-'.bin2hex(random_bytes(3)));

        try {
            $computer->copyFromDisk('s3it', 'uploads/do.bin', 'inbox/do.bin', viaUrl: true);
            $computer->copyToDisk('inbox/do.bin', 's3it', 'exports/do.bin', viaUrl: true);

            expect($computer->read('inbox/do.bin'))->toBe($payload)
                ->and($disk->get('exports/do.bin'))->toBe($payload);
        } finally {
            $computer->destroy();
        }

        waitUntilMissing($computer, 120);
    } finally {
        $process?->stop();
    }
});

it('creates a private droplet with no public address and reaches it over the VPC', function (): void {
    $vpc = (string) getenv('COMPUTER_TEST_DO_VPC');

    if ($vpc === '') {
        $this->markTestSkipped('Set COMPUTER_TEST_DO_VPC to run the private droplet test. It must run on a machine inside that VPC.');
    }

    config()->set('computer.computers.do-private', [
        ...config('computer.computers.do'),
        'public_networking' => false,
        'vpc_uuid' => $vpc,
    ]);

    $computer = Computer::on('do-private', 'it-'.bin2hex(random_bytes(3)));

    try {
        $result = $computer->exec('pwd; ip -4 -o addr show scope global | wc -l');

        expect($result->stdout)->toBe("/workspace\n1\n")
            ->and($result->exitCode)->toBe(0);

        $computer->write('a.txt', 'hello');

        expect($computer->read('a.txt'))->toBe('hello');
    } finally {
        $computer->destroy();
    }

    waitUntilMissing($computer, 120);
});
