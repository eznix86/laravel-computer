<?php

use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\PhpseclibConnector;
use Eznix86\Computer\Hosts\SshConnector;

use function Eznix86\PestPluginTestContainers\container;

beforeEach(function (): void {
    requiresDocker();

    $this->sshd = container('lscr.io/linuxserver/openssh-server:version-10.3_p1-r2')
        ->env(['USER_NAME' => 'computer', 'USER_PASSWORD' => 'secret', 'PASSWORD_ACCESS' => 'true'])
        ->ports([2222])
        ->waitForLog('[ls.io-init] done.', timeoutSeconds: 60)
        ->start();

    $this->app->instance(SshConnector::class, new PhpseclibConnector);
    config()->set('computer.computers.server', [
        'driver' => 'ssh',
        'host' => $this->sshd->host(),
        'port' => $this->sshd->mappedPort(2222),
        'username' => 'computer',
        'password' => 'secret',
        'root' => '/tmp/computer',
        'shell' => '/bin/sh -c',
        'timeout' => 20,
    ]);
});

it('runs commands jailed in the instance root', function (): void {
    $result = Computer::on('server', 'acme')->exec('pwd; echo err >&2; exit 3');

    expect(trim($result->stdout))->toBe('/tmp/computer/acme')
        ->and($result->stderr)->toBe("err\n")
        ->and($result->exitCode)->toBe(3);
});

it('rejects a host key that does not match the pinned fingerprint', function (): void {
    config()->set('computer.computers.server.fingerprint', 'SHA256:'.str_repeat('A', 43));

    Computer::on('server', 'pinned')->exec('true');
})->throws(ComputerUnavailable::class, 'does not match');

it('sends the script and its secrets on stdin, so the server process list never shows them', function (): void {
    $computer = Computer::on('server', 'acme')->withSecrets(['TOKEN' => 'ghp_integration_secret']);

    $result = $computer->exec('ps -o args | grep -c "[g]hp_integration_secret"; echo "len=${#TOKEN}"; cat; echo stdin-done');

    expect($result->stdout)->toBe("0\nlen=22\nstdin-done\n");
});

it('sends a script far larger than a command line allows', function (): void {
    $result = Computer::on('server', 'acme')->exec("printf %s '".str_repeat('x', 300_000)."' | wc -c");

    expect(trim($result->stdout))->toBe('300000');
});

it('reports a command that runs past its timeout after a normal command succeeded', function (): void {
    expectRealTimeout(Computer::on('server', 'acme'));
});

it('follows links on the server, so no read, write or listing leaves the root through one', function (): void {
    $computer = Computer::on('server', 'acme');
    $computer->write('notes/a.md', 'hello');
    $computer->exec('ln -sf /etc notes/etc && ln -sf /etc/passwd notes/passwd && ln -sf .. notes/self');
    $computer->write('notes/self/inside.txt', 'ok');

    expect($computer->read('notes/a.md'))->toBe('hello')
        ->and(fn () => $computer->write('notes/etc/evil.conf', 'x'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->read('notes/passwd'))->toThrow(InvalidPath::class)
        ->and(fn () => $computer->list('notes/etc'))->toThrow(InvalidPath::class)
        ->and($computer->read('inside.txt'))->toBe('ok');
});
