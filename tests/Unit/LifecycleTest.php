<?php

use Eznix86\Computer\Contracts\Disposable;
use Eznix86\Computer\Contracts\HasLifecycle;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;

dataset('drivers', [
    'bashbox' => [fn (): array => ['driver' => 'bashbox', 'root' => test()->scratch.'/bashbox'], false],
    'unkernel' => [fn (): array => ['driver' => 'unkernel', 'path' => test()->scratch.'/unkernel'], false],
    'docker' => [fn (): array => ComputerConfigFactory::new()->docker()->make(), true],
    'kubernetes' => [fn (): array => ComputerConfigFactory::new()->kubernetes()->make(), false],
    'fly' => [fn (): array => ComputerConfigFactory::new()->fly()->make(), true],
    'daytona' => [fn (): array => ComputerConfigFactory::new()->daytona()->make(), true],
    'sprites' => [fn (): array => ComputerConfigFactory::new()->sprites()->make(), true],
]);

it('lets only drivers whose stop keeps the files be stopped and started again', function (array $config, bool $startsAndStops): void {
    $computer = Computer::build($config, 'lifecycle');

    expect($computer)->toBeInstanceOf(Disposable::class)
        ->and($computer instanceof HasLifecycle)->toBe($startsAndStops);
})->with('drivers');

it('gives the ssh driver no lifecycle, because it creates nothing', function (): void {
    expect(Computer::on('server') instanceof Disposable)->toBeFalse();
});
