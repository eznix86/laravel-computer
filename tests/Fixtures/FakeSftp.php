<?php

namespace Eznix86\Computer\Tests\Fixtures;

use phpseclib3\Net\SFTP;

class FakeSftp extends SFTP
{
    public bool $alive = true;

    public bool $dropsOnExec = false;

    public bool $timesOut = false;

    public string $output = '';

    public string $errorOutput = '';

    public int|false $status = 0;

    public int $disconnects = 0;

    public ?int $lastTimeout = null;

    public string|false $serverKey = 'ssh-ed25519 AAAA';

    public bool $deleteSucceeds = true;

    /** @var list<string> */
    public array $existing = [];

    /** @var list<string> */
    public array $links = [];

    /** @var list<string> */
    public array $directories = [];

    /** @var array<string, array<string, mixed>> */
    public array $listing = [];

    public function __construct() {}

    public function disableStatCache()
    {
        return null;
    }

    public function login($username, ...$args)
    {
        return true;
    }

    public function getServerPublicHostKey()
    {
        return $this->serverKey;
    }

    public function isConnected($level = 0)
    {
        return $this->alive;
    }

    public function setTimeout($timeout): void
    {
        $this->lastTimeout = $timeout;
    }

    public function enableQuietMode() {}

    public function exec($command, $callback = null)
    {
        $this->alive = ! $this->dropsOnExec;

        return $this->output;
    }

    public function getStdError()
    {
        return $this->errorOutput;
    }

    public function isTimeout()
    {
        return $this->timesOut;
    }

    public function getExitStatus()
    {
        return $this->status;
    }

    public function disconnect(): void
    {
        $this->disconnects++;
        $this->alive = false;
    }

    public function file_exists($path)
    {
        return in_array($path, $this->existing, true);
    }

    public function delete($path, $recursive = true)
    {
        return $this->deleteSucceeds;
    }

    public function is_link($path)
    {
        return in_array($path, $this->links, true);
    }

    public function is_dir($path)
    {
        return in_array($path, $this->directories, true);
    }

    public function rawlist($dir = '.', $recursive = false)
    {
        return $this->listing[$dir] ?? false;
    }
}
