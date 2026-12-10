<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeHost;
use Eznix86\Computer\Tests\Fixtures\FakeKubectl;

beforeEach(function (): void {
    $this->host = new FakeHost($this->kubectl = new FakeKubectl);
    Computer::extendHost('fake', fn () => $this->host);
    config()->set('computer.computers.kubernetes', ComputerConfigFactory::new()->kubernetes()->make([
        'host' => ['type' => 'fake'],
        'namespace' => 'computers',
        'kubeconfig' => '/etc/kube/config',
        'runtime_class' => 'gvisor',
        'timeout' => 30,
    ]));
});

it('creates a labelled pod per name and waits for it', function (): void {
    Computer::on('kubernetes', 'team-1')->exec('ls');

    $manifest = $this->kubectl->manifests['computer-kubernetes-team-1'];
    $commands = $this->host->commands();

    expect($manifest['metadata']['labels'])->toBe(['app' => 'laravel-computer', 'computer-key' => 'kubernetes', 'computer-name' => 'team-1'])
        ->and($manifest['spec']['runtimeClassName'])->toBe('gvisor')
        ->and($manifest['spec']['containers'][0]['resources'])->toBe(['limits' => ['cpu' => '1', 'memory' => '1Gi']])
        ->and($manifest['spec']['containers'][0]['securityContext'])->toBe([
            'allowPrivilegeEscalation' => false,
            'capabilities' => ['drop' => ['ALL']],
        ])
        ->and($manifest['spec']['automountServiceAccountToken'])->toBeFalse()
        ->and($commands[2])->toBe(['kubectl', '--kubeconfig', '/etc/kube/config', '-n', 'computers', 'apply', '-f', '-'])
        ->and($commands[3])->toBe(['kubectl', '--kubeconfig', '/etc/kube/config', '-n', 'computers', 'wait', '--for=condition=Ready', 'pod/computer-kubernetes-team-1', '--timeout=120s']);
});

it('runs commands through kubectl exec', function (): void {
    $this->kubectl->machine->respond('whoami', stdout: "root\n");

    $result = Computer::on('kubernetes', 'team-1')->exec('whoami', new ExecOptions(cwd: 'src'));

    expect(end($this->host->runs)['command'])->toBe([
        'kubectl', '--kubeconfig', '/etc/kube/config', '-n', 'computers',
        'exec', '-i', 'computer-kubernetes-team-1', '--', 'sh', '-lc', 'eval "$(cat)"',
    ])->and(end($this->host->runs)['input'])->toBe("cd '/workspace/src' || exit 1\nwhoami")
        ->and($result->stdout)->toBe("root\n");
});

it('removes the exit code line kubectl adds to stderr', function (): void {
    $this->kubectl->machine->respond('make', stderr: "boom\n", exitCode: 2);

    $result = Computer::on('kubernetes')->exec('make');

    expect($result->stderr)->toBe("boom\n")->and($result->exitCode)->toBe(2);
});

it('leaves out the kubeconfig flag for the in-cluster service account', function (): void {
    config()->set('computer.computers.kubernetes.kubeconfig');

    Computer::on('kubernetes')->exec('ls');

    expect($this->host->commands()[1])->toBe(['kubectl', '-n', 'computers', 'get', 'pod', 'computer-kubernetes-default', '-o', 'jsonpath={.status.phase}']);
});

it('waits for a pending pod instead of creating another', function (): void {
    $this->kubectl->pods['computer-kubernetes-default'] = 'Pending';

    Computer::on('kubernetes')->exec('ls');

    expect($this->kubectl->manifests)->toBe([]);
});

it('deletes the pod on destroy', function (): void {
    $computer = Computer::on('kubernetes', 'life');
    $computer->exec('ls');

    expect($computer->status())->toBe(Status::Running);

    $computer->destroy();

    expect($computer->status())->toBe(Status::Missing);
});

it('checks kubectl once per computer before its first command', function (): void {
    $computer = Computer::on('kubernetes');
    $computer->exec('ls');
    $computer->exec('pwd');

    expect(array_filter($this->host->commands(), fn (array $command): bool => $command === ['kubectl', 'version', '--client']))->toHaveCount(1)
        ->and($this->host->commands()[0])->toBe(['kubectl', 'version', '--client']);
});

it('throws when kubectl is not installed on the host', function (): void {
    $this->kubectl->installed = false;

    Computer::on('kubernetes')->exec('ls');
})->throws(ComputerUnavailable::class, 'kubectl was not found on the host as [kubectl].');

it('allows configuring emptyDir sizeLimit', function (): void {
    config()->set('computer.computers.kubernetes.empty_dir_size', '5Gi');

    Computer::on('kubernetes', 'big')->exec('ls');

    expect($this->kubectl->manifests['computer-kubernetes-big']['spec']['volumes'][0]['emptyDir'])
        ->toBe(['sizeLimit' => '5Gi']);
});

it('throws when kubectl get fails with an auth or cluster error instead of reporting missing', function (): void {
    $this->host->handle(fn (array $argv): ProcessResult => ($argv[1] ?? null) === 'version'
        ? new ProcessResult("Client Version: v1.37.3\n", '', 0)
        : new ProcessResult('', 'Error from server (Forbidden): pods is forbidden', 1));

    Computer::on('kubernetes')->status();
})->throws(ComputerUnavailable::class, 'Error from server (Forbidden)');

it('recreates a pod in Succeeded phase instead of waiting on it', function (): void {
    $this->kubectl->pods['computer-kubernetes-default'] = 'Succeeded';

    Computer::on('kubernetes')->exec('ls');

    expect($this->kubectl->manifests)->toHaveKey('computer-kubernetes-default')
        ->and($this->kubectl->pods['computer-kubernetes-default'])->toBe('Running')
        ->and($this->host->commands())->toContain(['kubectl', '--kubeconfig', '/etc/kube/config', '-n', 'computers', 'delete', 'pod', 'computer-kubernetes-default', '--ignore-not-found', '--grace-period=1']);
});

it('throws instead of recreating a pod in Failed phase', function (): void {
    $this->kubectl->pods['computer-kubernetes-default'] = 'Failed';

    expect(fn () => Computer::on('kubernetes')->exec('ls'))->toThrow(ComputerUnavailable::class, 'failed')
        ->and($this->kubectl->manifests)->not->toHaveKey('computer-kubernetes-default');
});

it('sets no emptyDir sizeLimit unless empty_dir_size is configured', function (): void {
    config()->set('computer.computers.kubernetes.disk', '10Gi');

    Computer::on('kubernetes', 'plain')->exec('ls');

    expect($this->kubectl->manifests['computer-kubernetes-plain']['spec']['volumes'][0]['emptyDir'])->toBeEmpty();
});
