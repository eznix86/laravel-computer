<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeDocker;
use Eznix86\Computer\Tests\Fixtures\FakeHost;

beforeEach(function (): void {
    $this->host = new FakeHost($this->docker = new FakeDocker);
    Computer::extendHost('fake', fn () => $this->host);
    config()->set('computer.computers.docker', ComputerConfigFactory::new()->docker()->make([
        'host' => ['type' => 'fake'],
        'image' => 'ubuntu:26.04',
        'timeout' => 45,
    ]));
});

it('creates one container per name on first use', function (): void {
    Computer::on('docker', 'team-1')->exec('ls');

    expect($this->docker->created['computer-docker-team-1'])->toBe([
        'run', '-d',
        '--name', 'computer-docker-team-1',
        '--label', 'laravel-computer=1',
        '--network', 'none',
        '--memory', '1g',
        '--cpus', '1',
        '-w', '/workspace',
        'ubuntu:26.04',
        'sleep', 'infinity',
    ]);
});

it('runs the command through docker exec in the working directory, with the script on stdin so env never shows in the host process list', function (): void {
    $this->docker->machine->respond('make test', stdout: "ok\n", stderr: "warn\n", exitCode: 2);

    $result = Computer::on('docker', 'team-1')->exec('make test', new ExecOptions(cwd: 'app', env: ['CI' => 'true']));
    $exec = end($this->host->runs);

    expect($exec['command'])->toBe(['docker', 'exec', '-i', 'computer-docker-team-1', 'sh', '-lc', 'eval "$(cat)"'])
        ->and($exec['input'])->toBe("cd '/workspace/app' || exit 1\nexport CI='true'\nmake test")
        ->and($exec['timeout'])->toBe(45)
        ->and([$result->stdout, $result->stderr, $result->exitCode])->toBe(["ok\n", "warn\n", 2]);
});

it('reports a host timeout as a timed out result', function (): void {
    $this->docker->machine->respond('sleep 999', timedOut: true);

    expect(Computer::on('docker')->exec('sleep 999')->timedOut)->toBeTrue();
});

it('starts a stopped container instead of creating a new one', function (): void {
    $this->docker->containers['computer-docker-team-1'] = 'exited';

    Computer::on('docker', 'team-1')->exec('ls');

    expect($this->docker->created)->toBe([])
        ->and($this->docker->containers['computer-docker-team-1'])->toBe('running');
});

it('maps lifecycle onto docker commands', function (): void {
    $computer = Computer::on('docker', 'life');

    expect($computer->status())->toBe(Status::Missing);

    $computer->start();
    $computer->start();

    expect($computer->status())->toBe(Status::Running)
        ->and($this->docker->created)->toHaveCount(1);

    $computer->stop();

    expect($computer->status())->toBe(Status::Stopped);

    $computer->destroy();

    expect($computer->status())->toBe(Status::Missing);
});

it('fails clearly when docker cannot create the container', function (): void {
    $this->host->handle(fn (array $argv): ProcessResult => $argv[1] === 'inspect'
        ? new ProcessResult('', 'No such object', 1)
        : new ProcessResult('', 'Unable to find image', 125));

    Computer::on('docker')->exec('ls');
})->throws(ComputerUnavailable::class, 'docker run failed for [computer-docker-default]: Unable to find image');

it('sends file contents over stdin', function (): void {
    Computer::on('docker')->write('a.txt', 'hello');

    $write = end($this->host->runs);

    expect($write['command'])->toContain('-i')
        ->and(base64_decode((string) $write['input']))->toBe('hello');
});

it('runs in the root when the cwd is the absolute root path a model sees in pwd', function (): void {
    Computer::on('docker')->exec('ls', new ExecOptions(cwd: '/workspace/src'));

    expect(end($this->host->runs)['input'])->toBe("cd '/workspace/src' || exit 1\nls");
});
