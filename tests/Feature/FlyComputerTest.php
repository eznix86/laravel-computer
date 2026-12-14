<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Doctor\Doctor;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeFlyApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->fly = FakeFlyApi::install();
    $this->config = ComputerConfigFactory::new()->fly()->make(['app' => 'agents', 'region' => 'jnb', 'token' => 'fo1_secret']);
    config()->set('computer.computers.fly', $this->config);
});

it('creates a machine with a volume, metadata and a command that keeps it running', function (): void {
    Computer::on('fly', 'team-1')->exec('ls');

    $machine = array_values($this->fly->machines)[0];
    $volume = array_values($this->fly->volumes)[0];

    expect($machine['name'])->toBe('computer-fly-team-1')
        ->and($machine['region'])->toBe('jnb')
        ->and($machine['state'])->toBe('started')
        ->and($machine['config']['metadata'])->toBe(['computer_key' => 'fly', 'computer_name' => 'team-1'])
        ->and($machine['config']['init'])->toBe(['exec' => ['sleep', 'inf']])
        ->and($machine['config']['mounts'])->toBe([['volume' => $volume['id'], 'path' => '/workspace']])
        ->and($volume)->toMatchArray(['name' => 'computer_fly_team_1', 'size_gb' => 1, 'region' => 'jnb']);

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer fo1_secret'));
});

it('keeps volume names within 30 characters and distinct for long names sharing a prefix', function (): void {
    $prefix = str_repeat('a', 25);
    Computer::on('fly', $prefix.'-one')->exec('ls');
    Computer::on('fly', $prefix.'-two')->exec('ls');

    $names = array_column($this->fly->volumes, 'name');

    expect($names)->toHaveCount(2)
        ->and($names[0])->not->toBe($names[1])
        ->and($names)->each->toMatch('/^[a-z0-9_]{1,30}$/');
});

it('creates no volume when volume_gb is null', function (): void {
    config()->set('computer.computers.fly.volume_gb');

    Computer::on('fly')->exec('ls');

    expect($this->fly->volumes)->toBe([])
        ->and(array_values($this->fly->machines)[0]['config'])->not->toHaveKey('mounts');
});

it('finds an existing machine by name instead of creating one', function (): void {
    $id = $this->fly->addMachine(['name' => 'computer-fly-team-1', 'state' => 'suspended']);

    Computer::on('fly', 'team-1')->exec('ls');

    expect($this->fly->machines)->toHaveCount(1)
        ->and($this->fly->machines[$id]['state'])->toBe('started');
});

it('runs commands through the exec endpoint', function (): void {
    $this->fly->machine->respond('uname', stdout: "Linux\n");

    $result = Computer::on('fly', 'team-1')->exec('uname');

    expect($result->stdout)->toBe("Linux\n");

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/exec')
        && $request['command'][0] === 'sh'
        && $request['timeout'] === $this->config['timeout']);
});

it('caps the exec timeout at the API maximum of 600 seconds', function (): void {
    Computer::on('fly')->exec('make', new ExecOptions(timeout: 3600));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/exec') && $request['timeout'] === 600);
});

it('reports the 408 Fly sends when a command runs past its timeout as a timeout', function (): void {
    $this->fly->execTimesOut = true;

    $result = Computer::on('fly')->exec('sleep 999');

    expect($result->timedOut)->toBeTrue()->and($result->exitCode)->toBe(124);
});

it('hides the lost+found folder of the volume', function (): void {
    $computer = Computer::on('fly');
    $computer->exec('true');
    $this->fly->machine->directories['/workspace/lost+found'] = true;
    $computer->write('src/a.txt', 'a');

    expect(array_map(fn (FileEntry $entry): string => $entry->path, $computer->list()))->toBe(['src']);
});

it('reports a dropped exec connection as a timeout', function (): void {
    $this->fly->execConnectionDrops = true;

    expect(Computer::on('fly')->exec('sleep 999')->timedOut)->toBeTrue();
});

it('uses one fixed machine when machine_id is set and never destroys it', function (): void {
    $id = $this->fly->addMachine(['name' => 'shared']);
    config()->set('computer.computers.fly.machine_id', $id);

    $computer = Computer::on('fly', 'ignored');
    $computer->exec('ls');

    expect($this->fly->machines)->toHaveCount(1)
        ->and(fn () => $computer->destroy())->toThrow(ComputerException::class, 'Refusing to destroy');
});

it('fails when the fixed machine does not exist', function (): void {
    config()->set('computer.computers.fly.machine_id', 'nope');

    Computer::on('fly')->exec('ls');
})->throws(ComputerUnavailable::class, 'Fly machine [nope] does not exist.');

it('suspends or stops on stop, as configured', function (string $mode, string $state, Status $status): void {
    config()->set('computer.computers.fly.stop', $mode);
    $computer = Computer::on('fly', 'life');
    $computer->start();

    $computer->stop();

    expect(array_values($this->fly->machines)[0]['state'])->toBe($state)
        ->and($computer->status())->toBe($status);

    $computer->start();

    expect($computer->status())->toBe(Status::Running);
})->with([['suspend', 'suspended', Status::Suspended], ['stop', 'stopped', Status::Stopped]]);

it('deletes the machine and its volume on destroy', function (): void {
    $computer = Computer::on('fly', 'life');
    $computer->start();

    $computer->destroy();

    expect($this->fly->machines)->toBe([])
        ->and($this->fly->volumes)->toBe([])
        ->and($computer->status())->toBe(Status::Missing);
});

it('deletes the volume when the machine cannot be created, and still reports the machine error', function (): void {
    $this->fly->failMachineCreate = true;

    expect(fn () => Computer::on('fly', 'life')->exec('ls'))->toThrow(ComputerUnavailable::class, 'Fly create machine failed (500)')
        ->and($this->fly->volumes)->toBe([]);
});

it('reports the machine error even when the volume cannot be deleted either', function (): void {
    $this->fly->failMachineCreate = true;
    $this->fly->failVolumeDelete = true;

    Computer::on('fly', 'life')->exec('ls');
})->throws(ComputerUnavailable::class, 'Fly create machine failed (500)');

it('waits for the machine to be destroyed before it deletes the volume', function (): void {
    $computer = Computer::on('fly', 'life');
    $computer->start();

    $this->fly->calls = [];

    $computer->destroy();

    $position = fn (string $suffix): int|false => array_search(true, array_map(fn (string $call): bool => str_contains($call, $suffix), $this->fly->calls), true);

    expect($position('DELETE /v1/apps/agents/machines/'))->toBeLessThan($position('/wait'))
        ->and($position('/wait'))->toBeLessThan($position('/volumes/'));
});

it('waits for the machine to be suspended before returning from stop', function (): void {
    $computer = Computer::on('fly', 'life');
    $computer->start();

    $computer->stop();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/wait') && $request['state'] === 'suspended');
});

it('sends the script and its secrets in the stdin field, never in the command', function (): void {
    Computer::on('fly', 'life')->withSecrets(['TOKEN' => 'ghp_fly_secret'])->exec('true');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/exec')
        && str_contains((string) $request['stdin'], 'ghp_fly_secret')
        && ! str_contains(json_encode($request['command']), 'ghp_fly_secret'));
});

it('requires a token and an app', function (): void {
    Computer::build(['driver' => 'fly', 'app' => 'x']);
})->throws(ComputerException::class, "needs a 'token'");

it('surfaces API errors', function (): void {
    $this->fly->failWith = 401;

    Computer::on('fly')->exec('ls');
})->throws(ComputerUnavailable::class, 'Fly list machines failed (401)');

it('creates the app first when org is set and the app does not exist', function (): void {
    config()->set('computer.computers.fly.org', 'personal');
    $this->fly->apps = [];

    Computer::on('fly', 'team-1')->exec('ls');

    expect($this->fly->createdApps)->toBe([['app_name' => $this->config['app'], 'org_slug' => 'personal']])
        ->and($this->fly->machines)->toHaveCount(1);
});

it('leaves an existing app alone when org is set', function (): void {
    config()->set('computer.computers.fly.org', 'personal');
    $this->fly->apps = [$this->config['app']];

    Computer::on('fly', 'team-1')->exec('ls');

    expect($this->fly->createdApps)->toBe([]);
});

it('never creates an app without org, so a typo in app fails instead of creating a new one', function (): void {
    $this->fly->apps = [];

    Computer::on('fly', 'team-1')->exec('ls');
})->throws(ComputerUnavailable::class, 'Fly list machines failed (404)');

it('creates one app per name when configureUsing picks the app', function (): void {
    config()->set('computer.computers.fly.org', 'personal');
    $this->fly->apps = [];
    Computer::configureUsing('fly', fn (string $name): array => ['app' => "computers-{$name}"]);

    Computer::on('fly', 'a')->exec('ls');
    Computer::on('fly', 'b')->exec('ls');

    expect(array_column($this->fly->createdApps, 'app_name'))->toBe(['computers-a', 'computers-b']);
});

it('tells the doctor an app that does not exist yet will be created when org is set', function (): void {
    config()->set('computer.computers.fly.org', 'personal');
    $this->fly->apps = [];

    expect(app(Doctor::class)->check(config('computer.computers.fly')))
        ->toEqual([Check::pass('fly api', "app [{$this->config['app']}] will be created in org [personal] on first use")]);
});

it('redacts the API token and secrets and truncates long HTTP error bodies', function (): void {
    $this->fly->failWith = 500;
    $this->fly->failBody = 'boom fo1_secret ghp_fly_secret '.str_repeat('x', 800);

    try {
        Computer::on('fly')->withSecrets(['TOKEN' => 'ghp_fly_secret'])->exec('ls');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())
            ->toContain('Fly list machines failed (500): boom [redacted] [redacted] ')
            ->not->toContain('fo1_secret')
            ->not->toContain('ghp_fly_secret')
            ->and(strlen($computerUnavailable->getMessage()))->toBeLessThan(600);

        return;
    }

    $this->fail('No exception was thrown.');
});

it('throws ComputerUnavailable on non-timeout network failures during exec', function (): void {
    $computer = Computer::on('fly');
    $computer->start();

    $this->fly->execConnectionError = 'cURL error 6: Could not resolve host api.machines.dev fo1_secret';

    try {
        $computer->exec('ls');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())
            ->toContain('Fly exec failed:')
            ->toContain('Could not resolve host')
            ->not->toContain('fo1_secret');

        return;
    }

    $this->fail('No exception was thrown.');
});

it('reports cURL error 28 during exec as a timeout', function (): void {
    $computer = Computer::on('fly');
    $computer->start();

    $this->fly->execConnectionError = 'cURL error 28: Resolving timed out after 45000 milliseconds';

    $result = $computer->exec('sleep 999');

    expect($result->timedOut)->toBeTrue()->and($result->exitCode)->toBe(124);
});
