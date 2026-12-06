<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;

beforeEach(function (): void {
    requiresEnv('COMPUTER_TEST_UNKERNEL');

    if (version_compare(ltrim(trim((string) shell_exec('node --version 2>/dev/null')), 'v'), '24.0.0', '<')) {
        $this->markTestSkipped('Use Node 24+ to run unkernel integration tests.');
    }

    config()->set('computer.computers.sandbox.path', $this->scratch.'/unkernel');
});

it('separates stdout, stderr and exit codes', function (): void {
    withComputer(Computer::on('sandbox', 'it'), function ($computer): void {
        $result = $computer->exec('echo out; ls /nope');

        expect($result->exitCode)->toBe(1)
            ->and($result->stdout)->toBe("out\n")
            ->and($result->stderr)->toContain('/nope');
    });
});

it('shares files between host and guest and keeps them between execs', function (): void {
    withComputer(Computer::on('sandbox', 'it'), function ($computer): void {
        $computer->write('in.txt', 'from host');

        $computer->exec('cat in.txt > out.txt; mkdir -p src');
        $computer->exec('cd src');

        expect($computer->read('out.txt'))->toBe('from host')
            ->and(trim($computer->exec('pwd')->stdout))->toBe('/workspace/src')
            ->and($computer->exec('echo "[$X]"', new ExecOptions(env: ['X' => 'set']))->stdout)->toBe("[set]\n")
            ->and($computer->exec('echo "[$X]"')->stdout)->toBe("[]\n")
            ->and(fn () => $computer->read('.computer/run.sh'))->toThrow(InvalidPath::class);
    });
});

it('times out with exit code 124', function (): void {
    withComputer(Computer::on('sandbox', 'it'), function ($computer): void {
        $result = $computer->exec('sleep 30', new ExecOptions(timeout: 3));

        expect($result->timedOut)->toBeTrue()->and($result->exitCode)->toBe(124);
    });
});
