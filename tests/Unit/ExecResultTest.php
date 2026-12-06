<?php

use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Tests\Factories\ExecResultFactory;

it('returns itself from throw when the command succeeded', function (): void {
    $result = ExecResultFactory::new()->make();

    expect($result->throw())->toBe($result);
});

it('throws with the exit code and stderr when the command failed', function (): void {
    ExecResultFactory::new()->failed(2)->make(['stderr' => "no such file\n"])->throw();
})->throws(ComputerException::class, 'Command failed with exit code 2: no such file');

it('reports a timeout as a failure', function (): void {
    $result = ExecResultFactory::new()->timedOut()->make();

    expect($result->failed())->toBeTrue()
        ->and(fn () => $result->throw())->toThrow(ComputerException::class, 'Command timed out');
});
