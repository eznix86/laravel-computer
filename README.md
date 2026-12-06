<p align="center">
  <img src="art/banner.png" alt="Laravel Computer" />
</p>

# Laravel Computer

[![Latest Version on Packagist](https://img.shields.io/packagist/v/eznix86/laravel-computer.svg?style=flat-square)](https://packagist.org/packages/eznix86/laravel-computer)
[![Tests](https://img.shields.io/github/actions/workflow/status/eznix86/laravel-computer/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/eznix86/laravel-computer/actions/workflows/run-tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/eznix86/laravel-computer.svg?style=flat-square)](https://packagist.org/packages/eznix86/laravel-computer)

**Give your AI agents a computer.**

Laravel Computer lets an agent run commands and read and write files in a real environment. You pick where that environment runs in `config/computer.php`, the same way you pick a filesystem disk. Your code and your agents use one API everywhere.

```php
use Eznix86\Computer\Facades\Computer;

$computer = Computer::on('local', "user-{$user->id}");

$computer->write('sales.csv', $request->file('sales')->get());

$top = $computer->exec('sort -t, -k3 -nr sales.csv | head -5')->stdout;
```

| Driver | Runs on | Good for |
| --- | --- | --- |
| [`bashbox`](https://github.com/shipfastlabs/bashbox) | Pure PHP, nothing to install | Scratch work, tests, a safe default |
| [`unkernel`](https://github.com/pithings/unkernel) | Real Linux in WebAssembly (Node 24+) | Isolated Linux on any machine |
| `ssh` | A server you already have | Working on an existing box |
| `docker` | A container per name | Isolated workspaces on your own hosts |
| `kubernetes` | A pod per name | Workspaces in your cluster |
| [`fly`](https://fly.io) | A Fly Machine per name | Persistent cloud workspaces |
| `digitalocean` | A DigitalOcean Droplet per name | Full VMs you pay for by the hour |
| [`daytona`](https://www.daytona.io) | A Daytona sandbox per name | Fast cloud sandboxes from an image or snapshot |
| [`sprites`](https://sprites.dev) | A Sprite per name | Persistent cloud workspaces that sleep when idle |

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Quick Start](#quick-start)
- [Usage](#usage)
- [Drivers](#drivers)
- [Hosts](#hosts)
- [Lifecycle](#lifecycle)
- [Idle Auto-Stop](#idle-auto-stop)
- [Dynamic Computer Configurations](#dynamic-computer-configurations)
- [Checking Your Setup](#checking-your-setup)
- [Events](#events)
- [Testing](#testing)
- [Extending](#extending)
- [Security](#security)
- [Contributing](#contributing)

## Requirements

- PHP 8.4+
- Laravel 13
- Linux or macOS

Some features need an extra package:

| Package | Needed for |
| --- | --- |
| `laravel/ai` | `Computer::tools()` and `->tools()` for agents |
| `phpseclib/phpseclib:^3.0` | The `ssh` and `digitalocean` drivers, and `ssh` hosts |

## Installation

Install the package with Composer:

```bash
composer require eznix86/laravel-computer
```

Publish the config file:

```bash
php artisan vendor:publish --tag=computer-config
```

To give computers to your agents, also install [Laravel AI](https://github.com/laravel/ai):

```bash
composer require laravel/ai
```

The default computer is `local`, a PHP sandbox that needs no setup. Set `COMPUTER` in `.env` to change the default:

```env
COMPUTER=daytona
```

Check that each computer has what it needs:

```bash
php artisan computer:doctor
```

See [Checking Your Setup](#checking-your-setup) for what each driver checks.

## Quick Start

Give an agent the computer tools:

```php
namespace App\Ai\Agents;

use Eznix86\Computer\Facades\Computer;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

#[MaxSteps(30)]
class Coder implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a careful engineer. Use the computer to do the work.';
    }

    public function tools(): iterable
    {
        return Computer::tools();
    }
}
```

Then prompt it:

```php
$response = (new Coder)->prompt('Create a hello.php that prints "hi", then run it.');
```

The agent gets four tools:

| Tool | Does |
| --- | --- |
| `bash` | Runs a shell command |
| `read_file` | Reads a file |
| `write_file` | Writes a file |
| `list_files` | Lists a directory |

Output sent back to the model is cut at `computer.tools.max_output` characters (20,000 by default). Disable tools with `computer.tools.enabled`.

Agents that use a computer often need more steps than the laravel/ai default of 6. Set a higher limit with `#[MaxSteps]`.

## Usage

### Running Commands

You do not need an agent. Use the facade directly:

```php
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Facades\Computer;

$result = Computer::exec('ls -la');

$result->stdout;
$result->stderr;
$result->exitCode;
$result->duration;   // seconds
$result->timedOut;

$result->successful();
$result->failed();
$result->throw();    // throws when the command failed

Computer::exec('npm test', new ExecOptions(
    cwd: 'app',
    env: ['CI' => '1'],
    timeout: 120,
));
```

### Working With Files

```php
Computer::write('notes/todo.md', '- ship it');

Computer::read('notes/todo.md');

Computer::list('notes');      // list of FileEntry

Computer::exists('notes/todo.md');

Computer::delete('notes');
```

All paths are relative to the computer's root. On a driver with an absolute root, such as `/workspace`, `/workspace/src/a.php` and `src/a.php` are the same file, and an absolute path outside the root, such as `/tmp/a.php`, throws `InvalidPath`. The tool descriptions name the root, so the model writes inside it. A path that leaves the root with `..` throws `InvalidPath`. On `ssh` and `unkernel`, where files live on a host, symbolic links that point outside the root are refused too.

### Moving Files In and Out

```php
use Eznix86\Computer\Facades\Computer;

$computer = Computer::on('docker', "user-{$user->id}");

$computer->upload($request->file('report'), 'inbox/report.pdf');   // an UploadedFile or a local path

$computer->copyFromDisk('s3', 'uploads/data.csv', 'inbox/data.csv');

$computer->copyToDisk('out/site.zip', 's3', 'exports/site.zip');

return $computer->download('out/site.zip');                         // a download response
```

Large files go in parts on drivers whose API limits the size of one call: 2 MB on `fly`. A 20 MB file takes about 15 seconds each way on Fly.

For big files on a computer with network, let the computer fetch the file itself through a temporary URL:

```php
$computer->copyFromDisk('s3', 'uploads/video.mp4', 'inbox/video.mp4', viaUrl: true);

$computer->copyToDisk('out/site.zip', 's3', 'exports/site.zip', viaUrl: true);
```

- The disk must make temporary URLs: `s3` does, and so does `local` with `'serve' => true` if the computer can reach your app.
- The computer needs `curl`, or `wget` for downloads only.
- The URL lasts 15 minutes. It goes in as a secret, so it never shows in events, process lists or errors.
- The byte count is checked on both ends, so an error page or an upload the server did not store fails instead of passing.

A named computer keeps its files between prompts until you destroy it. See [Lifecycle](#lifecycle).

To give a command a file that the agent must not keep, such as credentials, use `withFile()`. The file is deleted when the callback returns or throws:

```php
$computer->withFile('.netrc', $credentials, fn ($computer) => $computer->exec('git push'));
```

### Environment Variables and Secrets

Give every command an environment, from your own code:

```php
$computer = Computer::on('fly', "user-{$user->id}")
    ->withEnv(['APP_ENV' => 'sandbox'])
    ->withSecrets(['GITHUB_TOKEN' => fn () => $user->github_token]);  // an encrypted cast works here
```

- Both return a copy. The shared instance from `Computer::on()` never holds them.
- A secret closure runs once, the first time a command needs it.
- The tools replace secret values with `[redacted]` in the output they send to the model.
- Event listeners see `withEnv()` values but never secrets.
- A per-command `ExecOptions` env wins over both.
- The script and its env go to the computer on stdin, so they never show in a process list on the host or the server.

Redaction keeps a secret out of the transcript. It does not stop an agent that wants the secret: a command can print it in base64. When only your code needs a secret, run that command yourself after the agent is done:

```php
$computer->exec('git push origin main', new ExecOptions(env: ['GIT_TOKEN' => $token]));
```

### Choosing a Computer

```php
Computer::on();                               // the default computer
Computer::on('sandbox');                      // a computer from config/computer.php
Computer::on('sandbox', "user-{$user->id}");  // one computer per name
```

A name gives each user, team, project or conversation its own computer. What a name maps to is up to the driver: a folder, a disk image, a container, a machine or a pod. Which names you use is up to your app.

Names are normalized so they are safe for every driver. When normalizing changes a name, a short hash is added, so `Acme Corp` and `acme-corp` never share a computer.

### Building a Computer at Runtime

Use `Computer::build()` for a computer that is not in the config file:

```php
Computer::build([
    'driver' => 'ssh',
    'host' => $server->ip,
    'username' => 'forge',
    'key' => $server->private_key,
    'fingerprint' => $server->fingerprint,
    'root' => '/home/forge/agent',
], "server-{$server->id}");
```

### Several Computers for One Agent

Give one set of tools that can reach several computers. The model picks one with the `computer` argument:

```php
public function tools(): iterable
{
    return Computer::tools([
        'laptop' => Computer::on('local'),
        'server' => Computer::on('server', 'acme'),
    ]);
}
```

Or give each computer its own tool names, such as `laptop_bash` and `server_bash`:

```php
public function tools(): iterable
{
    return [
        ...Computer::on('local')->tools(as: 'laptop', description: 'Scratch space.'),
        ...Computer::on('server', 'acme')->tools(as: 'server', description: 'The production box.'),
    ];
}
```

Limit a computer to some tools with `only`. It can only narrow `computer.tools.enabled`:

```php
Computer::on('local')->tools(only: ['bash']);
```

## Drivers

Each computer in `config/computer.php` names a driver. The published config has a working example for every driver.

### Bashbox

A fake shell written in PHP, from [shipfastlabs/bashbox](https://github.com/shipfastlabs/bashbox). It has about 35 commands and no `git`. Nothing to install.

```php
'local' => [
    'driver' => 'bashbox',
    'root' => storage_path('computer/bashbox'),
    'filesystem' => 'read-write', // memory | overlay | read-write
],
```

| `filesystem` | Files live |
| --- | --- |
| `read-write` | In `root/{name}` on disk |
| `memory` | In the PHP process only |
| `overlay` | Read from the `overlay` folder, writes kept in memory |

There is no real wall clock, so `timeout` has no effect. Use `limits` to stop runaway scripts.

### Unkernel

Real Linux (Alpine or Debian) in WebAssembly, through the [`unkernel`](https://github.com/pithings/unkernel) CLI. Needs Node.js 24+ on the host.

```env
UNKERNEL_BINARY="npx --yes unkernel@0.3.0-261202-b033dc7"
```

Each name gets a disk image and a workspace folder mounted at `/workspace`:

```text
{path}/{name}.img
{path}/{name}/
```

- Every `exec` boots the machine: about 1 to 2 seconds, about 4 seconds the first time.
- The working directory persists between commands. Exported variables and background processes do not.
- Without `network`, `apk add` cannot work. Use an image with your tools baked in through `distro`.
- `keep_state` is not supported yet and throws when set to `true`.

### SSH

A server you can already SSH into. Each name works in `root/{name}`, and paths cannot leave it, symbolic links included.

```env
COMPUTER_SSH_HOST=203.0.113.10
COMPUTER_SSH_USER=forge
COMPUTER_SSH_KEY_PATH=/home/forge/.ssh/id_ed25519
COMPUTER_SSH_FINGERPRINT=SHA256:...
```

Pin the host key with `fingerprint`. Get it with `ssh-keygen -lf /path/to/known_hosts`. Without a fingerprint, the package connects and logs a warning.

All names share one Unix user, so commands can reach other names' folders. Use `docker`, `unkernel` or another isolated driver when names must not see each other.

### Docker

One container per name, named `computer-{key}-{name}` and started with `sleep infinity` on first use.

```php
'docker' => [
    'driver' => 'docker',
    'host' => 'local',          // or a remote host, see Hosts
    'image' => 'ubuntu:26.04',
    'network' => 'none',        // none | bridge | a network name
    'memory' => '1g',
    'cpus' => 1,
],
```

`stop()` runs `docker stop` and keeps the files. `destroy()` removes the container.

### Kubernetes

One pod per name, through `kubectl` on the host.

```env
COMPUTER_KUBECONFIG=/path/to/kubeconfig   # leave empty to use the pod's service account
COMPUTER_K8S_NAMESPACE=computers
```

- `kubectl` must be installed on the host. The first command throws `ComputerUnavailable` if it is missing. Set `binary` to use another path.
- When `kubeconfig` is empty, `kubectl` uses the service account of the pod your app runs in. Add `kubectl` to your app image.
- The workspace is an `emptyDir`. `destroy()` deletes the pod and its files.

The identity only needs these rights in the namespace:

```yaml
rules:
  - apiGroups: [""]
    resources: ["pods"]
    verbs: ["get", "create", "delete"]
  - apiGroups: [""]
    resources: ["pods/exec"]
    verbs: ["get", "create"]
```

### Fly.io

One Fly Machine per name in your app, created on first use, with an optional volume mounted at `root`.

```env
FLY_API_TOKEN="FlyV1 fm2_..."
FLY_COMPUTER_APP=my-computers
FLY_COMPUTER_REGION=jnb
FLY_COMPUTER_ORG=           # optional, see below
```

- **The app.** Create it once with `fly apps create my-computers`. Or set `FLY_COMPUTER_ORG` (for example `personal`) and the driver creates the app before the first machine. That needs a token with org rights, because a deploy token is limited to one app. Without an org, a missing app is an error, so a typo never creates a new app.
- **Stop.** `stop()` suspends the machine by default: Fly keeps its memory and volume, and the next use wakes it. `status()` then returns `Status::Suspended`. Set `'stop' => 'stop'` for a full stop.
- **Destroy.** `destroy()` deletes the machine and its volume, not the app.
- **One fixed machine.** Set `FLY_COMPUTER_MACHINE_ID` to use one existing machine for every name. The package never creates or destroys it.

### DigitalOcean

One Droplet per name, created on first use. DigitalOcean has no API to run commands, so the driver connects over SSH as `root`.

```env
DIGITALOCEAN_TOKEN=dop_v1_...
DIGITALOCEAN_COMPUTER_SSH_KEY=/path/to/id_ed25519
DIGITALOCEAN_COMPUTER_REGION=fra1
```

- **The key.** Give the private key. On first use the driver adds its public key to your account, then puts it on each Droplet.
- **The firewall.** The driver makes one Cloud Firewall per computer and attaches it with a tag. It opens port 22 only to the addresses in `ssh_from`, and allows all outbound traffic. Set `ssh_from` to your app's IP. Set it to `false` to manage the firewall yourself. Cloud Firewalls are free.
- **Private Droplets.** Set `'public_networking' => false` and `vpc_uuid` for a Droplet with no public IP. The driver then connects to the private IP, so your app must run in the same VPC. For outbound internet, the VPC needs a NAT gateway, which DigitalOcean bills at $40 a month.
- **Power actions.** `action_timeout` (default `360` seconds) is how long a power action may take. An action sent in the first 30 seconds after boot can stay in progress for about 300 seconds.
- **Stop.** `stop()` powers the Droplet off. DigitalOcean still bills a Droplet that is off. Only `destroy()` stops the bill.
- **Destroy.** `destroy()` deletes the Droplet and waits until it is gone. When no other Droplet carries the computer's tag, it also deletes the firewall, the tag and the account key. It deletes the key only if the driver added it (its name starts with `laravel-computer `).

### Daytona

One Daytona sandbox per name, created on first use.

```env
DAYTONA_API_KEY=dtn_...
DAYTONA_API_URL=https://app.daytona.io/api
DAYTONA_TARGET=             # optional region
```

- **Image or snapshot.** Set `image` and the driver builds it from `FROM <image>` on the first create. That is slow. Set `snapshot` to use a prebuilt one and skip the build. Setting both throws.
- **Commands.** Each command runs through its own Daytona session. Standard input goes through a `0600` temp file.
- **Size.** `cpu`, `memory` and `disk` apply when the sandbox is created. `auto_stop` sets the idle minutes before it stops.
- **Stop.** `stop()` stops the sandbox and keeps its disk. `destroy()` deletes it.

### Sprites

One Sprite per name on [sprites.dev](https://sprites.dev), created on first use.

```env
SPRITES_API_TOKEN=...
SPRITES_API_URL=https://api.sprites.dev
```

- **No image.** There is no image setting. `runtime` picks `default`, `dev` or `dedicated`.
- **Stop.** There is no stop call. A Sprite sleeps on its own when idle and wakes on the next request.
- **Requests.** A command costs 4 to 6 HTTP requests, because the exec response body cannot be parsed safely. The driver reads output and exit code back from files.
- **Timeouts.** A command that really exits with `124` is reported as timed out.
- **Root.** `root` defaults to `/home/sprite`.

## Hosts

The `unkernel`, `docker` and `kubernetes` drivers run their commands on a host. A host is infrastructure for a driver. It is never given to an agent.

```php
'computers' => [
    'remote-sandbox' => [
        'driver' => 'unkernel',
        'host' => 'vps',          // a key in 'hosts', or an inline array
        'binary' => 'unkernel',
        'path' => '/srv/computers',
    ],
],

'hosts' => [
    'vps' => [
        'type' => 'ssh',          // local | ssh
        'host' => env('COMPUTER_VPS_HOST'),
        'username' => env('COMPUTER_VPS_USER', 'forge'),
        'key' => env('COMPUTER_VPS_KEY_PATH'),
        'fingerprint' => env('COMPUTER_VPS_FINGERPRINT'),
    ],
],
```

This runs Docker containers or unkernel machines on a remote server, one per name.

## Lifecycle

Every computer is created on first use. `exec`, `read`, `write`, `list`, `exists` and `delete` create or wake it when needed. Laravel Computer never stops or destroys a computer on its own.

Drivers that create something implement `Disposable`. Drivers whose `stop()` keeps the files also implement `HasLifecycle`:

| Driver | `status()`, `destroy()` | `start()`, `stop()` |
| --- | --- | --- |
| `bashbox` | Yes | |
| `unkernel` | Yes | |
| `ssh` | | |
| `docker` | Yes | Yes, files kept |
| `kubernetes` | Yes | |
| `fly` | Yes | Yes, volume kept |
| `digitalocean` | Yes | Yes, disk kept |
| `daytona` | Yes | Yes, disk kept |
| `sprites` | Yes | Yes, disk kept |

```php
use Eznix86\Computer\Contracts\Disposable;
use Eznix86\Computer\Contracts\HasLifecycle;

$computer = Computer::on('fly', 'project-7');

if ($computer instanceof HasLifecycle) {
    $computer->start();   // create it, or wake it up
    $computer->stop();    // Status::Suspended or Status::Stopped
}

if ($computer instanceof Disposable) {
    $computer->status();  // Running, Stopped, Suspended or Missing
    $computer->destroy();
}
```

A common pattern is to destroy a computer in a listener when its owner is deleted.

## Idle Auto-Stop

Laravel Computer can stop a computer that nobody uses. It is off by default. Set `idle_stop` (seconds) on a computer:

```php
'docker' => [
    'driver' => 'docker',
    // ...
    'idle_stop' => 900,   // stop after 15 minutes without activity, null to keep it running
],
```

- It needs a queue worker. The stop runs as a delayed `StopIdleComputer` job.
- Only drivers with `stop()` use it: `docker`, `fly`, `digitalocean`, `daytona` and `sprites`. Other drivers ignore the setting.
- Every `exec` and file operation counts as activity. `start()` does not.
- The first activity queues one job, delayed by `idle_stop`. More activity does not queue more jobs.
- When the job runs, it stops the computer if it was idle for `idle_stop`. If it was used meanwhile, the job queues itself again for the time that is left.
- A computer that is already stopped or missing is skipped. If `stop()` throws, the job fails and the next activity queues a new one.
- `stop()` and `destroy()` clear the tracking. Computers from `Computer::build()` have no name in the config, so they are not tracked.
- With `idle_stop` off, no cache or queue call is made.

The queue, connection and cache store come from `config/computer.php`:

```php
'idle' => [
    'queue' => env('COMPUTER_IDLE_QUEUE'),
    'connection' => env('COMPUTER_IDLE_CONNECTION'),
    'cache' => env('COMPUTER_IDLE_CACHE'),   // null for the default store
],
```

Use a cache store that all workers share, such as Redis or database.

## Dynamic Computer Configurations

Use `configureUsing()` when settings depend on the name: a bigger machine for a paid plan, another region, another image. Register it once, for example in `AppServiceProvider::boot()`:

```php
use Eznix86\Computer\Facades\Computer;

Computer::configureUsing('fly', fn (string $name, array $config): array => [
    'guest' => ['memory_mb' => Plan::forComputer($name)->memory_mb],
]);

Computer::on('fly', 'project-7');   // uses that memory
```

- The callback gets the normalized name and the config. It returns the settings to merge.
- Nested arrays are merged, so `guest.cpus` stays when you change `guest.memory_mb`.
- The resource name does not change, so a name always gets the same machine.
- It cannot change `driver` or `root`.
- A computer used without a name keeps its config.

Some settings only apply when the resource is created: the Fly guest size, Docker memory and CPU limits, Kubernetes resources. To apply them to an existing computer, `destroy()` it. The next use creates it again.

## Checking Your Setup

```bash
php artisan computer:doctor            # every computer
php artisan computer:doctor docker     # only these
```

| Driver | Checks |
| --- | --- |
| `unkernel` | Node.js 24+ and the binary on the host |
| `ssh` | Connects and runs a command |
| `docker` | The Docker daemon answers |
| `kubernetes` | `kubectl` is installed |
| `fly` | The API accepts the token and app |
| `digitalocean` | The API accepts the token, and the SSH key loads |
| `daytona` | The API accepts the key |
| `sprites` | The API accepts the token |

It also checks that `laravel/ai` is installed. A computer that cannot be built, for example because its host is missing, shows a failed `setup` line, and the other computers are still checked. The command exits with `1` when a check fails, so you can run it in a deploy script.

## Events

| Event | When |
| --- | --- |
| `CommandExecuting` | Before every `exec`. Return `false` to reject the command. |
| `CommandExecuted` | After every `exec`, with the result. |
| `FileWritten` | After every `write`. |

Each event has `$event->computer`, so listeners can read `key()` and `name()`. Use them for logging, auditing, limits or approvals.

```php
use Eznix86\Computer\Events\CommandExecuting;
use Illuminate\Support\Facades\Event;

Event::listen(function (CommandExecuting $event) {
    if (str_contains($event->command, 'git push')) {
        return false;
    }
});
```

A rejected command throws `CommandRejected`. Through the `bash` tool, the model gets `Command rejected: ...` instead, and the agent run continues.

## Testing

Fake computers in your tests. Nothing real starts:

```php
use App\Ai\Agents\Coder;
use Eznix86\Computer\Facades\Computer;
use Laravel\Ai\Responses\Data\ToolCall;

it('runs the test suite', function () {
    $fake = Computer::fake();             // or Computer::fake(['sandbox'])

    $fake->expect('composer test', stdout: 'OK (12 tests)');
    $fake->expect('/^npm /', stdout: 'ok', exitCode: 1);
    $fake->strict();                      // unexpected commands throw

    Coder::fake([                         // Laravel AI scripts the model's tool calls
        new ToolCall('1', 'bash', ['command' => 'composer test']),
        new ToolCall('2', 'write_file', ['path' => 'notes.md', 'content' => 'hello']),
        'All tests pass.',
    ]);

    (new Coder)->prompt('Run the tests.');

    $fake->assertExecuted('composer test');
    $fake->assertExecuted(fn (string $command) => str_contains($command, 'composer'));
    $fake->assertNotExecuted('rm -rf /');
    $fake->assertWritten('notes.md', 'hello');
});
```

Use `$fake->assertNothingExecuted()` to check that nothing ran. Fakes keep files in memory, dispatch the same events, and work with the agent tools.

## Extending

### Custom Drivers and Hosts

```php
use Eznix86\Computer\Facades\Computer;

Computer::extend('e2b', fn ($app, array $config, ?string $name, $host) => new E2bComputer($config, $name));

Computer::extendHost('nomad', fn ($app, array $config) => new NomadHost($config));
```

A driver implements `Eznix86\Computer\Contracts\Computer`. Extend one of these to get the shared behaviour:

| Base class | Gives you |
| --- | --- |
| `Eznix86\Computer\Drivers\Driver` | Path checks, events and agent tools |
| `Eznix86\Computer\Drivers\MachineDriver` | All of the above, plus files through commands, when the computer can only be reached by running commands in it. Implements `Disposable`. |

If your `stop()` keeps the files, implement `HasLifecycle` and use the `Eznix86\Computer\Drivers\Concerns\StartsAndStops` trait, which needs a `halt()` method.

### Diagnostics

Implement `Diagnosable` to add your driver to `computer:doctor`:

```php
use Eznix86\Computer\Contracts\Diagnosable;
use Eznix86\Computer\Doctor\Check;
use Eznix86\Computer\Drivers\Driver;

class E2bComputer extends Driver implements Diagnosable
{
    public function diagnose(): array
    {
        return [
            filled($this->config['key'] ?? null)
                ? Check::pass('key')
                : Check::fail('key', 'Set E2B_API_KEY in your .env.'),
        ];
    }
}
```

`Check::command($host, 'label', ['binary', '--version'], 'how to fix')` runs a command on a host and passes when it succeeds.

## Security

Computers run commands chosen by a model. Treat everything in a computer as visible to that model.

- **Build computers from your own data.** Never take hosts, keys or paths from model output.
- **Keep secrets out of files.** Pass them per command with `new ExecOptions(env: ['API_KEY' => $secret])`, or to every command with `withSecrets()`. Redaction hides a secret from the transcript, not from the agent. See [Environment Variables and Secrets](#environment-variables-and-secrets).
- **Keep the network off** unless the work needs it. The `bashbox`, `unkernel` and `docker` examples keep it off.
- **Pin SSH host keys** with `fingerprint`.
- **Pick an isolated driver** when names must not see each other: `ssh` names share one Unix user.

## Contributing

```bash
composer test       # Pest
composer analyse    # PHPStan
composer lint       # Pint
composer refactor   # Rector
```

### Integration Tests

The tests in `tests/Integration` use real systems. Copy `.env.example` to `.env` and fill in the groups you want. `.env` is git-ignored and `tests/Pest.php` loads it. A group with empty variables is skipped. Tests that start containers need Docker running.

| Driver | Run with | Cost |
| --- | --- | --- |
| Unkernel | `COMPUTER_TEST_UNKERNEL=1` (Node.js 24+) | Free |
| Docker, SSH, remote Unkernel | Docker running (the tests start their own containers) | Free |
| Kubernetes | `COMPUTER_TEST_KUBECONFIG=...` | Free with kind |
| Fly | `COMPUTER_TEST_FLY_TOKEN=...` and `COMPUTER_TEST_FLY_APP=...` | A few cents a run |
| DigitalOcean | `COMPUTER_TEST_DO_TOKEN=...` and `COMPUTER_TEST_DO_KEY=/path/to/key` | A few cents a run |
| Daytona | `COMPUTER_TEST_DAYTONA_KEY=...` (optional `COMPUTER_TEST_DAYTONA_URL`, `COMPUTER_TEST_DAYTONA_TARGET`) | A few cents a run |
| Sprites | `COMPUTER_TEST_SPRITES_TOKEN=...` | A few cents a run |

**Kubernetes with [kind](https://kind.sigs.k8s.io):**

```bash
kind create cluster --name laravel-computer --kubeconfig /tmp/kind.kubeconfig
COMPUTER_TEST_KUBECONFIG=/tmp/kind.kubeconfig vendor/bin/pest tests/Integration/KubernetesIntegrationTest.php
kind delete cluster --name laravel-computer
```

The test uses the `computer-test` namespace and `alpine:3.25`. Set `COMPUTER_TEST_K8S_IMAGE` to try another image. Point the kubeconfig at a throwaway kind cluster, never a real one.

**Fly:** the test creates a machine (shared CPU, 256 MB) with a 1 GB volume, then destroys both.

```bash
fly apps create laravel-computer-test
fly tokens create deploy -a laravel-computer-test

COMPUTER_TEST_FLY_TOKEN="FlyV1 fm2_..." COMPUTER_TEST_FLY_APP=laravel-computer-test \
    vendor/bin/pest tests/Integration/FlyIntegrationTest.php
```

Set `COMPUTER_TEST_FLY_REGION` to use another region than `jnb`. Destroyed volumes can stay listed for a few minutes.

The `viaUrl` test needs an S3 bucket the Fly machine can reach. Set `COMPUTER_TEST_S3_ENDPOINT`, `COMPUTER_TEST_S3_KEY`, `COMPUTER_TEST_S3_SECRET` and `COMPUTER_TEST_S3_BUCKET`. Or set `COMPUTER_TEST_TUNNEL=w-share`: the test starts RustFS in Docker and a `w-share` tunnel to it. This exposes the local RustFS to the internet for the length of the test.

## Changelog

See [CHANGELOG](CHANGELOG.md) for what changed recently.

## License

The MIT License (MIT). See [License File](LICENSE.md) for more information.
