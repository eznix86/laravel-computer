<?php

declare(strict_types=1);

namespace Eznix86\Computer\Tests\Fixtures;

use Eznix86\Computer\Hosts\SshHost;
use phpseclib3\Net\SFTP;

class SftpSshHost extends SshHost
{
    public int $opened = 0;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, private readonly FakeSftp $sftp)
    {
        parent::__construct($config);
    }

    protected function openSftp(string $host, int $port, int $timeout): SFTP
    {
        $this->opened++;

        $this->sftp->alive = true;

        return $this->sftp;
    }
}
