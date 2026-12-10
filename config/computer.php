<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Computer
    |--------------------------------------------------------------------------
    |
    | The computer used by Computer::tools(), Computer::exec(), etc. when no
    | computer is named.
    |
    */

    'default' => env('COMPUTER', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Computers
    |--------------------------------------------------------------------------
    |
    | A computer is a driver plus how to reach it. Agents get exec, read and
    | write on it; nothing else.
    |
    |   Computer::on('fly')               the computer as configured
    |   Computer::on('fly', 'team-42')    a named instance on that driver
    |   Computer::build([...])            a computer from config at runtime
    |
    | What a name maps to is the driver's business (a folder, a disk image,
    | a machine, a pod). Who gets which name is your app's business. Whether
    | a computer is ephemeral or persistent is how the provider behaves.
    |
    | Drivers: "bashbox", "unkernel", "ssh", "docker", "fly", "kubernetes",
    |          "digitalocean", "daytona", "sprites"
    |
    */

    'computers' => [

        // Pure PHP sandbox. No processes, no binaries, nothing to install.
        // Fake shell (≈35 commands, no git). Great for scratch work and tests.
        'local' => [
            'driver' => 'bashbox',
            'root' => storage_path('computer/bashbox'),
            'filesystem' => 'read-write', // memory | overlay | read-write
            'network' => [
                'enabled' => false,
                'allow' => [],
            ],
            'limits' => [
                'max_command_count' => 1000,
                'max_loop_iterations' => 10_000,
                'max_output_size' => 1024 * 1024,
            ],
        ],

        // Real Linux (Alpine) in WebAssembly. Needs Node 24+ on the host.
        // Each name gets its own disk image, workspace folder and snapshot.
        'sandbox' => [
            'driver' => 'unkernel',
            'host' => 'local',
            'binary' => env('UNKERNEL_BINARY', 'npx --yes unkernel@0.3.0-261202-b033dc7'),
            'path' => storage_path('computer/unkernel'), // {name}.img, {name}.snap, {name}/
            'distro' => 'alpine',     // alpine | debian | path to an image with your tools baked in
            'memory' => 512,          // MiB
            'network' => false,
            'keep_state' => false,    // snapshot after each exec to keep cwd/env (slower)
            'timeout' => 60,
        ],

        // Same driver, run on a VPS instead of this machine.
        'remote-sandbox' => [
            'driver' => 'unkernel',
            'host' => 'vps',
            'binary' => 'unkernel',
            'path' => '/srv/computers',
            'distro' => 'alpine',
            'memory' => 512,
            'network' => true,
            'timeout' => 120,
        ],

        // An existing machine you can SSH into. File operations are jailed to root; shell commands start in root.
        'server' => [
            'driver' => 'ssh',
            'host' => env('COMPUTER_SSH_HOST'),
            'port' => env('COMPUTER_SSH_PORT', 22),
            'username' => env('COMPUTER_SSH_USER', 'forge'),
            'key' => env('COMPUTER_SSH_KEY_PATH'),
            'passphrase' => env('COMPUTER_SSH_KEY_PASSPHRASE'),
            'fingerprint' => env('COMPUTER_SSH_FINGERPRINT'), // pin the host key
            'root' => '/home/forge/computer',
            'shell' => '/bin/bash -lc',
            'timeout' => 60,
        ],

        // One container per name, on this machine or a remote Docker host.
        'docker' => [
            'driver' => 'docker',
            'host' => 'local',
            'image' => 'ubuntu:26.04',
            'root' => '/workspace',
            'network' => 'none',      // none | bridge | a network name
            'memory' => '1g',
            'cpus' => 1,
            'pids_limit' => 256,      // max processes in the container, null for no limit
            'cap_drop' => ['ALL'],    // Linux capabilities to drop, [] to keep the image defaults
            'no_new_privileges' => true, // block setuid binaries from gaining privileges
            'idle_stop' => null,      // seconds without activity before stop(), null to keep it running
            'timeout' => 60,
        ],

        // A Fly Machine per name, created on first use.
        'fly' => [
            'driver' => 'fly',
            'token' => env('FLY_API_TOKEN'),
            'app' => env('FLY_COMPUTER_APP'),
            'org' => env('FLY_COMPUTER_ORG'), // set to create the app when it does not exist (needs an org token)
            'machine_id' => env('FLY_COMPUTER_MACHINE_ID'), // set to use one existing machine
            'image' => env('FLY_COMPUTER_IMAGE', 'ubuntu:26.04'),
            'region' => env('FLY_COMPUTER_REGION', 'jnb'),
            'guest' => [
                'cpu_kind' => 'shared',
                'cpus' => 1,
                'memory_mb' => 1024,
            ],
            'volume_gb' => 1,         // null for no volume
            'root' => '/workspace',
            'stop' => 'suspend',      // what stop() does: suspend | stop
            'timeout' => 60,
        ],

        // A droplet per name, created on first use. Reached over SSH as root.
        'digitalocean' => [
            'driver' => 'digitalocean',
            'token' => env('DIGITALOCEAN_TOKEN'),
            'key' => env('DIGITALOCEAN_COMPUTER_SSH_KEY'), // private key path or contents, added to your account on first use
            'region' => env('DIGITALOCEAN_COMPUTER_REGION', 'fra1'),
            'size' => 's-1vcpu-1gb',
            'image' => 'ubuntu-26-04-x64',
            'ssh_from' => ['0.0.0.0/0', '::/0'], // who may reach port 22; false for no firewall
            'public_networking' => true, // false for a private droplet: the app must run in the same VPC
            'vpc_uuid' => null,
            'root' => '/workspace',
            'boot_timeout' => 180,
            'action_timeout' => 360,  // seconds a power action may take
            'timeout' => 60,
        ],

        // A Daytona sandbox per name, created on first use.
        'daytona' => [
            'driver' => 'daytona',
            'key' => env('DAYTONA_API_KEY'),
            'url' => env('DAYTONA_API_URL', 'https://app.daytona.io/api'),
            'target' => env('DAYTONA_TARGET'), // region, null for your default
            'snapshot' => null,       // a prebuilt snapshot, skips the image build
            'image' => null,          // built on first create (slow), not with a snapshot
            'cpu' => null,
            'memory' => null,         // GiB
            'disk' => null,           // GiB
            'auto_stop' => null,      // idle minutes before it stops, 0 to never
            'root' => '/home/daytona/workspace',
            'timeout' => 60,
        ],

        // A Sprite per name, created on first use. It sleeps on its own when idle.
        'sprites' => [
            'driver' => 'sprites',
            'token' => env('SPRITES_API_TOKEN'),
            'url' => env('SPRITES_API_URL', 'https://api.sprites.dev'),
            'runtime' => 'default',   // default | dev | dedicated
            'root' => '/home/sprite',
            'timeout' => 60,
        ],

        // A pod per name. Only needs pods + pods/exec rights in the namespace.
        'kubernetes' => [
            'driver' => 'kubernetes',
            'kubeconfig' => env('COMPUTER_KUBECONFIG'), // null = in-cluster service account
            'namespace' => env('COMPUTER_K8S_NAMESPACE', 'computers'),
            'image' => 'ubuntu:26.04',
            'runtime_class' => null,  // e.g. gvisor or kata
            'resources' => [
                'limits' => ['cpu' => '1', 'memory' => '1Gi'],
            ],
            'empty_dir_size' => '1Gi', // workspace size limit, null for no limit (the pod is evicted above it)
            'security_context' => [   // container securityContext, replaces the default below
                'allowPrivilegeEscalation' => false,
                'capabilities' => ['drop' => ['ALL']],
            ],
            'root' => '/workspace',
            'timeout' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Idle Auto-Stop
    |--------------------------------------------------------------------------
    |
    | A computer with an "idle_stop" (seconds) is stopped by a queued job after
    | that long without exec or file activity. Needs a queue worker and a
    | driver with stop(). Leave "idle_stop" out of a computer to keep it on.
    |
    */

    'idle' => [
        'queue' => env('COMPUTER_IDLE_QUEUE'),
        'connection' => env('COMPUTER_IDLE_CONNECTION'),
        'cache' => env('COMPUTER_IDLE_CACHE'), // cache store, null for the default
    ],

    /*
    |--------------------------------------------------------------------------
    | Hosts
    |--------------------------------------------------------------------------
    |
    | Where drivers that launch something (unkernel, docker) run their
    | commands. Hosts are infrastructure for drivers, never given to agents.
    | A computer's "host" may be one of these names or an inline array.
    |
    | Types: "local", "ssh"
    |
    */

    'hosts' => [

        'local' => [
            'type' => 'local',
        ],

        'vps' => [
            'type' => 'ssh',
            'host' => env('COMPUTER_VPS_HOST'),
            'port' => env('COMPUTER_VPS_PORT', 22),
            'username' => env('COMPUTER_VPS_USER', 'forge'),
            'key' => env('COMPUTER_VPS_KEY_PATH'),
            'fingerprint' => env('COMPUTER_VPS_FINGERPRINT'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | AI Tools
    |--------------------------------------------------------------------------
    |
    | The laravel/ai tools returned by ->tools() and Computer::tools([...]).
    |
    */

    'tools' => [
        'enabled' => ['bash', 'read_file', 'write_file', 'list_files'],
        'max_output' => 20_000, // characters returned to the model per call
    ],

];
