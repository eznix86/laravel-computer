<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\PhpseclibConnector;
use Eznix86\Computer\Hosts\SshConnector;

use function Eznix86\PestPluginTestContainers\container;

beforeEach(function (): void {
    requiresDocker();

    $this->vps = container('node:26-trixie-slim')
        ->ports([22])
        ->command(['sh', '-c', implode(' && ', [
            'apt-get update -qq',
            'apt-get install -y -qq --no-install-recommends openssh-server > /dev/null',
            'npm install -g --silent unkernel@0.3.0-261202-b033dc7',
            'useradd -m -s /bin/bash computer',
            'echo computer:secret | chpasswd',
            'mkdir -p /run/sshd /srv/computers',
            'chown computer /srv/computers',
            'exec /usr/sbin/sshd -D -e',
        ])])
        ->waitForLog('Server listening on', timeoutSeconds: 300)
        ->start();

    $this->app->instance(SshConnector::class, new PhpseclibConnector);
    config()->set('computer.computers.remote', [
        'driver' => 'unkernel',
        'host' => ['type' => 'ssh', 'host' => $this->vps->host(), 'port' => $this->vps->mappedPort(22), 'username' => 'computer', 'password' => 'secret'],
        'binary' => 'unkernel',
        'path' => '/srv/computers',
        'distro' => 'alpine',
        'memory' => 512,
        'network' => false,
        'timeout' => 60,
    ]);
});

it('boots a machine on an SSH host, runs commands with secrets, shares files, times out and cleans up', function (): void {
    withComputer(Computer::on('remote', 'it')->withSecrets(['TOKEN' => 'ghp_remote_unkernel']), function ($computer): void {
        $computer->write('in.txt', 'from app');

        $result = $computer->exec('cat in.txt > out.txt; echo "len=${#TOKEN}"; ls /nope');

        expect($result->stdout)->toBe("len=19\n")
            ->and($result->stderr)->toContain('/nope')
            ->and($result->exitCode)->toBe(1)
            ->and($computer->read('out.txt'))->toBe('from app')
            ->and($this->vps->exec(['sh', '-c', 'grep -rl ghp_remote_unkernel /srv/computers/it || true'])->output)->toBe('')
            ->and($this->vps->exec(['sh', '-c', 'ls /srv/computers/it/.computer'])->output)->not->toContain('run.sh')
            ->and(fn () => $computer->read('.computer/out'))->toThrow(InvalidPath::class);

        $timedOut = $computer->exec('sleep 30', new ExecOptions(timeout: 3));

        expect($timedOut->timedOut)->toBeTrue()
            ->and($timedOut->exitCode)->toBe(124);
    });
});
