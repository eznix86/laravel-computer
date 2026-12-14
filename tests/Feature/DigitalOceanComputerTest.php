<?php

use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Data\Status;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Doctor\Doctor;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Exceptions\InvalidPath;
use Eznix86\Computer\Facades\Computer;
use Eznix86\Computer\Hosts\SshConnector;
use Eznix86\Computer\Tests\Factories\ComputerConfigFactory;
use Eznix86\Computer\Tests\Fixtures\FakeDigitalOceanApi;
use Eznix86\Computer\Tests\Fixtures\FakeMachine;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use phpseclib3\Crypt\EC;

beforeEach(function (): void {
    Sleep::fake(syncWithCarbon: true);
    $this->do = FakeDigitalOceanApi::install();
    $this->privateKey = EC::createKey('Ed25519');
    $this->config = ComputerConfigFactory::new()->digitalocean($this->privateKey->toString('OpenSSH'))->make(['region' => 'fra1']);
    config()->set('computer.computers.do', $this->config);

    $this->connector = app(SshConnector::class);
    $this->machine = new FakeMachine;
    $this->connector->host->handle(fn (array $command, ?string $input): ProcessResult => in_array($command[0], ['true', 'mkdir'], true)
        ? new ProcessResult('', '', 0)
        : ($this->machine)($command, $input));
});

it('creates a tagged droplet with the account key on first use, then makes the root folder', function (): void {
    Computer::on('do', 'team-1')->exec('ls');

    expect($this->do->created)->toHaveCount(1)
        ->and($this->do->created[0])->toMatchArray([
            'name' => 'computer-do-team-1',
            'region' => 'fra1',
            'size' => 's-1vcpu-1gb',
            'image' => 'ubuntu-26-04-x64',
            'tags' => ['computer-do'],
            'ssh_keys' => [$this->privateKey->getPublicKey()->getFingerprint('md5')],
        ])
        ->and($this->do->created[0])->not->toHaveKey('public_networking')
        ->and($this->connector->host->commands())->toContain(['mkdir', '-p', '/workspace']);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', "Bearer {$this->config['token']}"));
});

it('adds the public key to the account once, and reuses a key the account already has', function (): void {
    Computer::on('do', 'a')->exec('ls');
    $fingerprint = $this->privateKey->getPublicKey()->getFingerprint('md5');

    expect($this->do->keys)->toHaveCount(1)
        ->and(array_values($this->do->keys)[0]['public_key'])->toBe($this->privateKey->getPublicKey()->toString('OpenSSH'));

    $this->do->keys = [$fingerprint => ['fingerprint' => $fingerprint]];
    Computer::on('do', 'b')->exec('ls');

    expect($this->do->keys)->toHaveCount(1);
});

it('connects as root to the public address by default', function (): void {
    Computer::on('do', 'team-1')->exec('ls');

    expect($this->connector->connections[0])->toMatchArray(['host' => '203.0.113.'.(1000 % 250), 'username' => 'root', 'port' => 22]);
});

it('asks for a private droplet in the VPC and connects to its private address when public_networking is false', function (): void {
    config()->set('computer.computers.do.public_networking', false);
    config()->set('computer.computers.do.vpc_uuid', 'vpc-123');

    Computer::on('do', 'team-1')->exec('ls');

    expect($this->do->created[0])->toMatchArray(['public_networking' => false, 'vpc_uuid' => 'vpc-123'])
        ->and($this->connector->connections[0]['host'])->toBe('10.110.0.'.(1000 % 250));
});

it('opens port 22 only to ssh_from and lets the droplet reach the internet', function (): void {
    Computer::on('do', 'team-1')->exec('ls');

    $firewall = $this->do->firewalls[0];

    expect($firewall['name'])->toBe('computer-do')
        ->and($firewall['tags'])->toBe(['computer-do'])
        ->and($firewall['inbound_rules'])->toBe([['protocol' => 'tcp', 'ports' => '22', 'sources' => ['addresses' => ['203.0.113.7/32']]]])
        ->and(array_column($firewall['outbound_rules'], 'protocol'))->toBe(['tcp', 'udp', 'icmp']);
});

it('creates one firewall per computer, not one per droplet', function (): void {
    Computer::on('do', 'a')->exec('ls');
    Computer::on('do', 'b')->exec('ls');

    expect($this->do->firewalls)->toHaveCount(1)
        ->and($this->do->droplets)->toHaveCount(2);
});

it('creates no firewall when ssh_from is false', function (): void {
    config()->set('computer.computers.do.ssh_from', false);

    Computer::on('do')->exec('ls');

    expect($this->do->firewalls)->toBe([]);
});

it('runs commands over SSH in the root folder', function (): void {
    $this->machine->respond('uname', stdout: "Linux\n");

    expect(Computer::on('do', 'team-1')->exec('uname')->stdout)->toBe("Linux\n")
        ->and($this->machine->scripts[0])->toStartWith("cd '/workspace'");
});

it('finds an existing droplet by name and powers it on when it is off', function (): void {
    $id = $this->do->addDroplet(['name' => 'computer-do-team-1', 'tags' => ['computer-do'], 'status' => 'off']);

    Computer::on('do', 'team-1')->exec('ls');

    expect($this->do->created)->toBe([])
        ->and($this->do->actions)->toBe(['power_on'])
        ->and($this->do->droplets[$id]['status'])->toBe('active');
});

it('waits for the droplet to become active and for SSH to answer', function (): void {
    $this->do->pollsUntilActive = 3;
    $attempts = 0;
    $this->connector->host->handle(function (array $command) use (&$attempts): ProcessResult {
        throw_if($command === ['true'] && ++$attempts < 3, ComputerUnavailable::class, 'Connection refused');

        return new ProcessResult('', '', 0);
    });

    Computer::on('do')->exec('ls');

    expect($attempts)->toBe(3)
        ->and(array_values($this->do->droplets)[0]['status'])->toBe('active');
});

it('gives up when the droplet never becomes active within boot_timeout', function (): void {
    $this->do->pollsUntilActive = PHP_INT_MAX;

    Computer::on('do', 'slow')->exec('ls');
})->throws(ComputerUnavailable::class, 'Droplet [computer-do-slow] did not reach [active] in time.');

it('powers the droplet off on stop and on again on start', function (): void {
    $computer = Computer::on('do', 'life');
    $computer->start();

    $computer->stop();

    expect($computer->status())->toBe(Status::Stopped);

    $computer->start();

    expect($computer->status())->toBe(Status::Running)
        ->and($this->do->actions)->toBe(['power_off', 'power_on']);
});

it('waits for a power action that stays in progress before it completes', function (): void {
    $this->do->actionPolls = 40;
    $computer = Computer::on('do', 'life');
    $computer->start();

    $computer->stop();

    expect($computer->status())->toBe(Status::Stopped)
        ->and($this->do->actions)->toBe(['power_off']);
});

it('waits for the droplet to report the new status after the action completes', function (): void {
    $computer = Computer::on('do', 'life');
    $computer->start();

    $this->do->statusLagReads = 3;
    $computer->stop();

    expect($computer->status())->toBe(Status::Stopped);
});

it('throws when the droplet never reports the expected status within action_timeout', function (): void {
    $computer = Computer::on('do', 'life');
    $computer->start();

    $this->do->statusLagReads = 1000;
    $computer->stop();
})->throws(ComputerUnavailable::class, 'is [active] after [power_off], expected [off].');

it('throws when a power action errors', function (): void {
    $computer = Computer::on('do', 'life');
    $computer->start();

    $this->do->actionOutcome = 'errored';

    $computer->stop();
})->throws(ComputerUnavailable::class, 'Droplet [computer-do-life] action [power_off] ended with status [errored].');

it('throws when a power action does not finish within action_timeout', function (): void {
    $computer = Computer::on('do', 'life');
    $computer->start();

    $this->do->actionOutcome = 'stuck';

    $computer->stop();
})->throws(ComputerUnavailable::class, 'action [power_off] did not finish in time after');

it('honours a custom action_timeout', function (): void {
    config()->set('computer.computers.do.action_timeout', 10);
    $computer = Computer::on('do', 'life');
    $computer->start();

    $this->do->actionOutcome = 'stuck';

    $computer->stop();
})->throws(ComputerUnavailable::class, 'after 12 seconds');

it('deletes the droplet on destroy', function (): void {
    $computer = Computer::on('do', 'life');
    $computer->start();

    $computer->destroy();

    expect($this->do->droplets)->toBe([])
        ->and($computer->status())->toBe(Status::Missing);
});

it('removes the firewall, the tag and the key it added once no droplet is left', function (): void {
    $computer = Computer::on('do', 'life');
    $computer->start();

    $computer->destroy();

    expect($this->do->firewalls)->toBe([])
        ->and($this->do->tags)->toBe([])
        ->and($this->do->keys)->toBe([]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/tags/computer-do'));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/firewalls/'));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/account/keys/'));
});

it('keeps the firewall, the tag and the key while another droplet carries the tag', function (): void {
    Computer::on('do', 'a')->start();
    $b = Computer::on('do', 'b');
    $b->start();

    $b->destroy();

    expect($this->do->droplets)->toHaveCount(1)
        ->and($this->do->firewalls)->toHaveCount(1)
        ->and($this->do->tags)->toBe(['computer-do'])
        ->and($this->do->keys)->toHaveCount(1);
});

it('leaves an account key it did not add', function (): void {
    $fingerprint = $this->privateKey->getPublicKey()->getFingerprint('md5');
    $this->do->keys = [$fingerprint => ['fingerprint' => $fingerprint, 'name' => 'my laptop']];
    $computer = Computer::on('do', 'life');
    $computer->start();

    $computer->destroy();

    expect($this->do->keys)->toHaveCount(1);
});

it('removes a key that an earlier version named laravel-computer and the fingerprint', function (): void {
    $fingerprint = $this->privateKey->getPublicKey()->getFingerprint('md5');
    $this->do->keys = [$fingerprint => ['fingerprint' => $fingerprint, 'name' => "laravel-computer {$fingerprint}"]];
    $computer = Computer::on('do', 'life');
    $computer->start();

    $computer->destroy();

    expect($this->do->keys)->toBeEmpty();
});

it('updates the existing firewall when ssh_from changed', function (): void {
    Computer::on('do', 'a')->exec('ls');
    config()->set('computer.computers.do.ssh_from', ['198.51.100.9/32']);

    Computer::on('do', 'b')->exec('ls');

    expect($this->do->firewalls)->toHaveCount(1)
        ->and($this->do->firewalls[0]['inbound_rules'][0]['sources'])->toBe(['addresses' => ['198.51.100.9/32']]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_contains($request->url(), '/firewalls/'));
});

it('requires a token and a key', function (array $config, string $missing): void {
    expect(fn () => Computer::build(['driver' => 'digitalocean', ...$config]))->toThrow(ComputerException::class, "needs a '{$missing}'");
})->with([[['key' => 'x'], 'token'], [['token' => 'x'], 'key']]);

it('surfaces API errors', function (): void {
    $this->do->failWith = 401;

    Computer::on('do')->exec('ls');
})->throws(ComputerUnavailable::class, 'DigitalOcean list droplets failed (401)');

it('tells the doctor whether the key loads and the token works', function (): void {
    $fingerprint = $this->privateKey->getPublicKey()->getFingerprint('md5');

    expect(app(Doctor::class)->check(config('computer.computers.do')))
        ->toEqual([Check::pass('digitalocean key', "fingerprint [{$fingerprint}]"), Check::pass('digitalocean api', 'account [ops@example.com]')]);

    $this->do->failWith = 401;

    expect(app(Doctor::class)->check(config('computer.computers.do')))
        ->toEqual([Check::pass('digitalocean key', "fingerprint [{$fingerprint}]"), Check::fail('digitalocean api', "The DigitalOcean API answered 401. Check 'token'.")]);
});

it('tells the doctor when the key is not a private key', function (): void {
    config()->set('computer.computers.do.key', 'not a key');

    $checks = app(Doctor::class)->check(config('computer.computers.do'));

    expect($checks[0]->passed)->toBeFalse()
        ->and($checks[0]->label)->toBe('digitalocean key');
});

it('reports a command that runs past its timeout as a timeout', function (): void {
    $this->machine->respond('sleep 999', timedOut: true);

    $result = Computer::on('do')->exec('sleep 999', new ExecOptions(timeout: 2));

    expect($result->timedOut)->toBeTrue()->and($result->exitCode)->toBe(124);
});

it('sends secrets to the command on stdin and redacts them from the tools', function (): void {
    $computer = Computer::on('do', 'life')->withSecrets(['TOKEN' => 'ghp_do_secret']);
    $computer->exec('true');

    expect($this->machine->scripts[0])->toContain('ghp_do_secret')
        ->and($this->connector->host->commands())->each(fn ($command) => $command->not->toContain('ghp_do_secret'))
        ->and($computer->redact('token=ghp_do_secret'))->toBe('token=[redacted]');
});

it('refuses paths outside the root', function (string $path): void {
    expect(fn () => Computer::on('do')->read($path))->toThrow(InvalidPath::class);
})->with(['/etc/passwd', '../etc/passwd', 'a/../../etc/passwd']);

it('reports its root as the command root', function (): void {
    expect(Computer::on('do')->commandRoot())->toBe('/workspace');
});

it('treats a droplet that is being created or active as running, and any other state as stopped', function (string $state, Status $status): void {
    $this->do->addDroplet(['name' => 'computer-do-life', 'tags' => ['computer-do'], 'status' => $state]);

    expect(Computer::on('do', 'life')->status())->toBe($status);
})->with([['new', Status::Running], ['active', Status::Running], ['off', Status::Stopped], ['archive', Status::Stopped]]);

it('redacts the API token and secrets and truncates long HTTP error bodies', function (): void {
    $this->do->failWith = 500;
    $this->do->failBody = "boom {$this->config['token']} ghp_do_secret ".str_repeat('x', 800);

    try {
        Computer::on('do')->withSecrets(['TOKEN' => 'ghp_do_secret'])->exec('ls');
    } catch (ComputerUnavailable $computerUnavailable) {
        expect($computerUnavailable->getMessage())
            ->toContain('DigitalOcean list droplets failed (500): boom [redacted] [redacted] ')
            ->not->toContain($this->config['token'])
            ->not->toContain('ghp_do_secret')
            ->and(strlen($computerUnavailable->getMessage()))->toBeLessThan(600);

        return;
    }

    $this->fail('No exception was thrown.');
});

it('fails and discards the droplet when creating the root folder fails', function (): void {
    $this->connector->host->handle(fn (array $command): ProcessResult => $command[0] === 'mkdir'
        ? new ProcessResult('', 'Permission denied', 1)
        : new ProcessResult('', '', 0));

    expect(fn () => Computer::on('do', 'team-1')->exec('ls'))
        ->toThrow(ComputerUnavailable::class, 'Could not create the root [/workspace] on droplet [computer-do-team-1].')
        ->and($this->do->droplets)->toBe([]);
});

it('discards the newly created droplet when waiting for active times out', function (): void {
    $this->do->pollsUntilActive = PHP_INT_MAX;

    expect(fn () => Computer::on('do', 'slow')->exec('ls'))
        ->toThrow(ComputerUnavailable::class, 'Droplet [computer-do-slow] did not reach [active] in time.')
        ->and($this->do->droplets)->toBe([]);
});

it('preserves the original provision error when discarding a failed droplet also fails', function (): void {
    $this->do->pollsUntilActive = PHP_INT_MAX;
    $this->do->failDropletDelete = true;

    Computer::on('do', 'slow')->exec('ls');
})->throws(ComputerUnavailable::class, 'Droplet [computer-do-slow] did not reach [active] in time.');

it('discards the newly created droplet when SSH never accepts connections', function (): void {
    $this->connector->host->handle(function (): ProcessResult {
        throw new ComputerUnavailable('Connection refused');
    });

    expect(fn () => Computer::on('do', 'unreachable')->exec('ls'))
        ->toThrow(ComputerUnavailable::class, 'Droplet [computer-do-unreachable] did not accept SSH:')
        ->and($this->do->droplets)->toBe([]);
});

it('leaves an SSH key added by another computer config when destroying its own droplets', function (): void {
    config()->set('computer.computers.do-other', $this->config);

    Computer::on('do', 'a')->start();
    $other = Computer::on('do-other', 'b');
    $other->start();

    $other->destroy();

    expect($this->do->keys)->toHaveCount(1);
});
