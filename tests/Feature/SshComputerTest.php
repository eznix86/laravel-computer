<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\SshConnector;
use Eznix86\Computer\Hosts\SshHost;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;

beforeEach(function (): void {
    $this->connector = app(SshConnector::class);
    $this->host = $this->connector->host;
    $this->config = ComputerConfigFactory::new()->ssh()->make(['root' => '/home/forge/computer', 'timeout' => 30]);
    config()->set('computer.computers.server', $this->config);
});

it('connects with the computer config', function (): void {
    Computer::on('server', 'acme')->exec('ls');

    expect($this->connector->connections[0]['host'])->toBe($this->config['host'])
        ->and($this->connector->connections[0]['username'])->toBe($this->config['username']);
});

it('runs commands jailed in the instance root through the configured shell, with the script on stdin so env never shows in the remote process list', function (): void {
    $this->host->handle(fn (): ProcessResult => new ProcessResult("out\n", "err\n", 2));

    $result = Computer::on('server', 'acme')->exec('make test', new ExecOptions(cwd: 'app', env: ['CI' => '1']));

    expect($this->host->runs[0]['command'])->toBe(['/bin/bash', '-lc', 'eval "$(cat)"'])
        ->and($this->host->runs[0]['input'])->toBe("cd '/home/forge/computer/acme/app' || exit 1\nexport CI='1'\nmake test")
        ->and($this->host->runs[0]['timeout'])->toBe(30)
        ->and($result->stdout)->toBe("out\n")
        ->and($result->stderr)->toBe("err\n")
        ->and($result->exitCode)->toBe(2)
        ->and($this->host->exists('/home/forge/computer/acme'))->toBeTrue();
});

it('turns a host timeout into a timed out result', function (): void {
    $this->host->handle(fn (): ProcessResult => new ProcessResult('', '', 124, true));

    $result = Computer::on('server')->exec('sleep 100');

    expect($result->timedOut)->toBeTrue()->and($result->exitCode)->toBe(124);
});

it('moves files over the host inside the instance root', function (): void {
    $computer = Computer::on('server', 'acme');

    $computer->write('notes.md', 'hi');

    expect($this->host->files['/home/forge/computer/acme/notes.md'])->toBe('hi')
        ->and($computer->read('notes.md'))->toBe('hi')
        ->and($computer->exists('notes.md'))->toBeTrue();

    $computer->delete('notes.md');

    expect($computer->exists('notes.md'))->toBeFalse();
});

it('refuses a server-side symlink that escapes the root', function (): void {
    $computer = Computer::on('server', 'acme');
    $computer->write('a.txt', 'a');

    $this->host->put('/home/forge/.ssh/id_rsa', 'private');
    $this->host->symlink('/home/forge/computer/acme/keys', '/home/forge/.ssh');

    $computer->read('keys/id_rsa');
})->throws(InvalidPath::class);

it('reports a host that refuses the connection as unavailable, so callers can wait and retry', function (): void {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    new SshHost(['host' => '127.0.0.1', 'port' => $port, 'username' => 'root', 'password' => 'x', 'connect_timeout' => 2])->run(['true']);
})->throws(ComputerUnavailable::class, 'Connection refused');

it('reports a host that accepts the connection but never sends the SSH banner as unavailable', function (): void {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    $socketTimeout = ini_set('default_socket_timeout', '1');

    try {
        new SshHost(['host' => '127.0.0.1', 'port' => $port, 'username' => 'root', 'password' => 'x', 'connect_timeout' => 1])->run(['true']);
    } finally {
        ini_set('default_socket_timeout', (string) $socketTimeout);
        fclose($socket);
    }
})->throws(ComputerUnavailable::class, 'is not answering');

it('computes OpenSSH style SHA256 fingerprints', function (): void {
    $blob = random_bytes(51);
    $expected = rtrim(base64_encode(hash('sha256', $blob, true)), '=');

    expect(SshHost::fingerprint('ssh-ed25519 '.base64_encode($blob)))->toBe($expected);
});

it('accepts absolute paths inside an absolute root and refuses the rest', function (): void {
    $computer = Computer::on('server', 'acme');

    $computer->write('/home/forge/computer/acme/a.txt', 'a');

    expect($computer->read('a.txt'))->toBe('a')
        ->and(fn () => $computer->read('/home/forge/.ssh/id_ed25519'))->toThrow(InvalidPath::class, "outside the computer's root [/home/forge/computer/acme]");
});
