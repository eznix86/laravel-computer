<?php

namespace Eznix86\Computer\Hosts;

use Eznix86\Computer\Contracts\DetectsLinks;
use Eznix86\Computer\Contracts\Host;
use Eznix86\Computer\Data\FileEntry;
use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Eznix86\Computer\Support\Shell;
use Illuminate\Support\Facades\Log;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;
use RuntimeException;

class SshHost implements DetectsLinks, Host
{
    private const int SFTP_DIRECTORY = 2;

    private const int SFTP_SYMLINK = 3;

    /**
     * @var array<string, true>
     */
    private static array $warnedHosts = [];

    private ?SFTP $connection = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config) {}

    public function run(array $command, ?string $input = null, int $timeout = 60): ProcessResult
    {
        $ssh = $this->connection();
        $ssh->setTimeout($timeout);
        $ssh->enableQuietMode();

        $stdout = $input === null ? (string) $ssh->exec(Shell::join($command)) : $this->execWithInput($ssh, Shell::join($command), $input);
        $stderr = (string) $ssh->getStdError();
        $timedOut = $ssh->isTimeout();

        if ($timedOut) {
            $ssh->disconnect();
            $this->connection = null;

            return new ProcessResult($stdout, $stderr, 124, true);
        }

        $exitStatus = $ssh->getExitStatus();

        if ($exitStatus === false) {
            if (! $ssh->isConnected()) {
                $this->connection = null;

                throw new ComputerUnavailable('SSH connection closed before the command returned an exit status.');
            }

            return new ProcessResult($stdout, $stderr, 1);
        }

        return new ProcessResult($stdout, $stderr, (int) $exitStatus);
    }

    private function execWithInput(SSH2 $ssh, string $line, string $input): string
    {
        $ssh->exec($line, false); // @phpstan-ignore argument.type (phpseclib documents false as "return at once" but types callable|null)
        $ssh->write($input, SSH2::CHANNEL_EXEC);
        $ssh->sendEOF(SSH2::CHANNEL_EXEC);

        $stdout = '';

        while (is_string($chunk = $ssh->read('', SSH2::READ_NEXT, SSH2::CHANNEL_EXEC))) {
            $stdout .= $chunk;
        }

        return $stdout;
    }

    public function put(string $path, string $contents): void
    {
        $this->makeDirectory(dirname($path));

        throw_unless($this->connection()->put($path, $contents), ComputerException::class, "Could not write [{$path}] over SFTP.");
    }

    public function get(string $path): string
    {
        $sftp = $this->connection();

        throw_unless($sftp->is_file($path), ComputerException::class, "File [{$path}] does not exist on the SSH host.");

        $contents = $sftp->get($path);

        throw_unless(is_string($contents), ComputerException::class, "Could not read [{$path}] over SFTP.");

        return $contents;
    }

    public function exists(string $path): bool
    {
        return $this->connection()->file_exists($path) || $this->connection()->is_link($path);
    }

    public function delete(string $path): void
    {
        if ($this->exists($path)) {
            throw_unless($this->connection()->delete($path, true), ComputerException::class, "Could not delete [{$path}] over SFTP.");
        }
    }

    public function list(string $path): array
    {
        $sftp = $this->connection();
        $listing = $sftp->rawlist($path);

        throw_unless(is_array($listing), ComputerException::class, "Directory [{$path}] does not exist on the SSH host.");

        $entries = [];

        foreach ($listing as $name => $attributes) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $type = $attributes['type'] ?? null;
            $isDirectory = $type === self::SFTP_DIRECTORY
                || ($type === self::SFTP_SYMLINK && $sftp->is_dir(rtrim($path, '/').'/'.$name));
            $entries[] = $isDirectory
                ? new FileEntry((string) $name, FileEntry::DIRECTORY)
                : new FileEntry((string) $name, FileEntry::FILE, isset($attributes['size']) ? (int) $attributes['size'] : null);
        }

        return $entries;
    }

    public function makeDirectory(string $path): void
    {
        $sftp = $this->connection();

        throw_if(! $sftp->is_dir($path) && ! $sftp->mkdir($path, -1, true), ComputerException::class, "Could not create [{$path}] over SFTP.");
    }

    public function realpath(string $path): ?string
    {
        $result = $this->run(['readlink', '-f', '--', $path]);
        $real = rtrim($result->stdout, "\n");

        return $result->successful() && $real !== '' && $this->exists($real) ? $real : null;
    }

    public function isLink(string $path): bool
    {
        return $this->connection()->is_link($path);
    }

    private function connection(): SFTP
    {
        if ($this->connection?->isConnected()) {
            return $this->connection;
        }

        $host = (string) ($this->config['host'] ?? '');

        throw_if($host === '', ComputerUnavailable::class, 'SSH connection needs a host.');

        $connectTimeout = (int) ($this->config['connect_timeout'] ?? 10);
        $sftp = $this->openSftp($host, (int) ($this->config['port'] ?? 22), $connectTimeout);
        $sftp->disableStatCache();
        $sftp->setTimeout($connectTimeout);

        try {
            $this->verifyHostKey($sftp, $host);
        } catch (ComputerException $computerException) {
            throw $computerException;
        } catch (RuntimeException $runtimeException) {
            throw new ComputerUnavailable("SSH host [{$host}] is not answering: {$runtimeException->getMessage()}", previous: $runtimeException);
        }

        throw_unless($sftp->login((string) ($this->config['username'] ?? ''), $this->credential()), ComputerUnavailable::class, "SSH login to [{$host}] failed.");

        return $this->connection = $sftp;
    }

    protected function openSftp(string $host, int $port, int $timeout): SFTP
    {
        return new SFTP($host, $port, $timeout);
    }

    private function verifyHostKey(SFTP $sftp, string $host): void
    {
        $expected = $this->config['fingerprint'] ?? null;
        $key = $sftp->getServerPublicHostKey();

        throw_if($key === false, ComputerUnavailable::class, "Could not reach SSH host [{$host}].");

        if (blank($expected)) {
            if (! isset(self::$warnedHosts[$host])) {
                self::$warnedHosts[$host] = true;
                Log::warning("SSH host [{$host}] is not pinned. Set a 'fingerprint' to verify its host key.");
            }

            return;
        }

        $actual = self::fingerprint($key);

        throw_unless(hash_equals($this->stripPrefix((string) $expected), $actual), ComputerUnavailable::class, "SSH host key for [{$host}] does not match the pinned fingerprint.");
    }

    public static function fingerprint(string $publicKey): string
    {
        $parts = explode(' ', $publicKey);
        $blob = base64_decode($parts[1] ?? $parts[0], true) ?: $publicKey;

        return rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    private function stripPrefix(string $fingerprint): string
    {
        return rtrim(str_starts_with($fingerprint, 'SHA256:') ? substr($fingerprint, 7) : $fingerprint, '=');
    }

    private function credential(): mixed
    {
        $key = $this->config['key'] ?? null;

        if (is_string($key) && $key !== '') {
            $contents = is_file($key) ? (string) file_get_contents($key) : $key;
            $passphrase = $this->config['passphrase'] ?? null;

            return PublicKeyLoader::load($contents, is_string($passphrase) ? $passphrase : false);
        }

        return (string) ($this->config['password'] ?? '');
    }
}
