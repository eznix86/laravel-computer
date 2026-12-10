<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\SshConnector;
use Eznix86\Computer\Hosts\SshHost;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Illuminate\Support\Facades\Log;
use phpseclib3\Net\SFTP;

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

it('refuses dangling symlinks on an SSH host', function (): void {
    $computer = Computer::on('server', 'acme');
    $computer->write('a.txt', 'a');

    $this->host->symlink('/home/forge/computer/acme/escape', '/home/forge/.ssh/authorized_keys');

    expect(fn () => $computer->write('escape', 'ssh-ed25519 ...'))->toThrow(InvalidPath::class);
});

it('warns once per unpinned SSH host instead of once globally', function (): void {
    Log::spy();
    $sftp = Mockery::mock(SFTP::class);
    $sftp->shouldReceive('getServerPublicHostKey')->andReturn('ssh-ed25519 AAAA');

    $host = new SshHost(['host' => 'alpha.test', 'username' => 'root', 'password' => 'x']);
    $verify = fn (string $name) => $this->verifyHostKey($sftp, $name);

    $verify->call($host, 'alpha.test');
    $verify->call($host, 'alpha.test');
    $verify->call($host, 'beta.test');

    Log::shouldHaveReceived('warning')->with("SSH host [alpha.test] is not pinned. Set a 'fingerprint' to verify its host key.")->once();
    Log::shouldHaveReceived('warning')->with("SSH host [beta.test] is not pinned. Set a 'fingerprint' to verify its host key.")->once();
});

it('disconnects on timeout and never turns a missing exit status into exit code 0', function (): void {
    $timeoutSftp = Mockery::mock(SFTP::class);
    $timeoutSftp->shouldReceive('isConnected')->andReturn(true);
    $timeoutSftp->shouldReceive('setTimeout')->once()->with(5);
    $timeoutSftp->shouldReceive('enableQuietMode')->once();
    $timeoutSftp->shouldReceive('exec')->once()->andReturn('partial');
    $timeoutSftp->shouldReceive('getStdError')->once()->andReturn('');
    $timeoutSftp->shouldReceive('isTimeout')->once()->andReturn(true);
    $timeoutSftp->shouldReceive('disconnect')->once();

    $host = new SshHost(['host' => 'example.test', 'username' => 'root', 'password' => 'x']);
    (fn () => $this->connection = $timeoutSftp)->call($host);

    $timedOut = $host->run(['sleep', '10'], timeout: 5);

    expect($timedOut->timedOut)->toBeTrue()
        ->and($timedOut->exitCode)->toBe(124)
        ->and((fn (): ?SFTP => $this->connection)->call($host))->toBeNull();

    $unknownExitSftp = Mockery::mock(SFTP::class);
    $unknownExitSftp->shouldReceive('isConnected')->andReturn(true);
    $unknownExitSftp->shouldReceive('setTimeout')->once();
    $unknownExitSftp->shouldReceive('enableQuietMode')->once();
    $unknownExitSftp->shouldReceive('exec')->once()->andReturn('');
    $unknownExitSftp->shouldReceive('getStdError')->once()->andReturn('err');
    $unknownExitSftp->shouldReceive('isTimeout')->once()->andReturn(false);
    $unknownExitSftp->shouldReceive('getExitStatus')->once()->andReturn(false);

    (fn () => $this->connection = $unknownExitSftp)->call($host);

    expect($host->run(['false'])->exitCode)->toBe(1);

    $droppedSftp = Mockery::mock(SFTP::class);
    $droppedSftp->shouldReceive('isConnected')->andReturn(true, false);
    $droppedSftp->shouldReceive('setTimeout')->once();
    $droppedSftp->shouldReceive('enableQuietMode')->once();
    $droppedSftp->shouldReceive('exec')->once()->andReturn('');
    $droppedSftp->shouldReceive('getStdError')->once()->andReturn('');
    $droppedSftp->shouldReceive('isTimeout')->once()->andReturn(false);
    $droppedSftp->shouldReceive('getExitStatus')->once()->andReturn(false);

    (fn () => $this->connection = $droppedSftp)->call($host);

    expect(fn (): ProcessResult => $host->run(['true']))->toThrow(ComputerUnavailable::class)
        ->and((fn (): ?SFTP => $this->connection)->call($host))->toBeNull();
});

it('throws when SFTP delete fails and classifies symlinked directories in list', function (): void {
    $sftp = Mockery::mock(SFTP::class);
    $sftp->shouldReceive('isConnected')->andReturn(true);
    $sftp->shouldReceive('file_exists')->with('/tmp/locked')->andReturn(true);
    $sftp->shouldReceive('delete')->with('/tmp/locked', true)->andReturn(false);
    $sftp->shouldReceive('is_link')->with('/tmp/link')->andReturn(true);
    $sftp->shouldReceive('rawlist')->with('/tmp')->andReturn([
        '.' => ['type' => 2],
        '..' => ['type' => 2],
        'dir-link' => ['type' => 3, 'size' => 10],
        'file-link' => ['type' => 3, 'size' => 20],
    ]);
    $sftp->shouldReceive('is_dir')->with('/tmp/dir-link')->andReturn(true);
    $sftp->shouldReceive('is_dir')->with('/tmp/file-link')->andReturn(false);

    $host = new SshHost(['host' => 'example.test', 'username' => 'root', 'password' => 'x']);
    (fn () => $this->connection = $sftp)->call($host);

    expect($host->isLink('/tmp/link'))->toBeTrue()
        ->and(fn () => $host->delete('/tmp/locked'))->toThrow(ComputerException::class, 'Could not delete [/tmp/locked] over SFTP.');

    $entries = $host->list('/tmp');

    expect($entries)->toHaveCount(2)
        ->and($entries[0])->toEqual(new FileEntry('dir-link', FileEntry::DIRECTORY))
        ->and($entries[1])->toEqual(new FileEntry('file-link', FileEntry::FILE, 20));
});
