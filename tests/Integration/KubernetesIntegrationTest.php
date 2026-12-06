<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\LocalHost;

const K8S_TEST_NAMESPACE = 'computer-test';

beforeEach(function (): void {
    requiresEnv('COMPUTER_TEST_KUBECONFIG');

    $this->kubeconfig = (string) getenv('COMPUTER_TEST_KUBECONFIG');

    $this->kubectl = fn (array $arguments, ?string $input = null): ProcessResult => (new LocalHost)->run(['kubectl', '--kubeconfig', $this->kubeconfig, ...$arguments], $input);
    ($this->kubectl)(['create', 'namespace', K8S_TEST_NAMESPACE]);

    config()->set('computer.computers.kubernetes', [
        'driver' => 'kubernetes',
        'host' => 'local',
        'kubeconfig' => $this->kubeconfig,
        'namespace' => K8S_TEST_NAMESPACE,
        'image' => getenv('COMPUTER_TEST_K8S_IMAGE') ?: 'alpine:3.25',
        'runtime_class' => null,
        'resources' => ['limits' => ['cpu' => '500m', 'memory' => '256Mi']],
        'root' => '/workspace',
        'ready_timeout' => 180,
        'timeout' => 30,
    ]);
});

it('creates a pod, runs commands and moves files', function (): void {
    withComputer(Computer::on('kubernetes', 'it-'.bin2hex(random_bytes(3))), function ($computer): void {
        $result = $computer->exec('pwd; echo "$X"; echo err >&2; exit 3', new ExecOptions(env: ['X' => 'y']));

        expect($result->stdout)->toBe("/workspace\ny\n")
            ->and($result->stderr)->toBe("err\n")
            ->and($result->exitCode)->toBe(3)
            ->and($computer->status())->toBe(Status::Running);

        $binary = random_bytes(100_000);
        $computer->write('src/a.txt', 'hello');
        $computer->write('bin/blob', $binary);

        expect($computer->read('src/a.txt'))->toBe('hello')
            ->and($computer->read('bin/blob'))->toBe($binary)
            ->and($computer->exec('cat a.txt', new ExecOptions(cwd: 'src'))->stdout)->toBe('hello')
            ->and(array_map(fn (FileEntry $e): string => $e->path, $computer->list()))->toBe(['bin', 'src'])
            ->and($computer->list('src')[0]->size)->toBe(5);

        $computer->delete('src');

        expect($computer->exists('src/a.txt'))->toBeFalse();
    });
});

it('reports a command that runs past its timeout after a normal command succeeded', function (): void {
    withComputer(Computer::on('kubernetes', 'it-timeout-'.bin2hex(random_bytes(3))), fn ($computer) => expectRealTimeout($computer, 3));
});
