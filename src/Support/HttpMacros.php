<?php

declare(strict_types=1);

namespace Eznix86\Computer\Support;

use Eznix86\Computer\Drivers\DaytonaComputer;
use Eznix86\Computer\Drivers\DigitalOceanComputer;
use Eznix86\Computer\Drivers\FlyComputer;
use Eznix86\Computer\Drivers\SpritesComputer;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class HttpMacros
{
    public static function register(): void
    {
        Factory::macro('daytona', fn (array $config, int $timeout = 30, ?string $url = null): PendingRequest => Http::baseUrl($url ?? DaytonaComputer::endpoint($config))
            ->withToken((string) $config['key'])
            ->withHeaders(['X-Daytona-SDK-Version' => DaytonaComputer::SDK_VERSION])
            ->acceptJson()
            ->timeout($timeout));

        Factory::macro('sprites', fn (array $config, int $timeout = 30): PendingRequest => Http::baseUrl(rtrim((string) ($config['url'] ?? SpritesComputer::API), '/'))
            ->withToken((string) $config['token'])
            ->timeout($timeout));

        Factory::macro('fly', function (array $config, int $timeout = 30): PendingRequest {
            $token = (string) $config['token'];

            return Http::baseUrl(FlyComputer::API)
                ->withHeaders(['Authorization' => str_starts_with($token, 'FlyV1 ') ? $token : "Bearer {$token}"])
                ->acceptJson()
                ->timeout($timeout);
        });

        Factory::macro('digitalOcean', fn (array $config, int $timeout = 30): PendingRequest => Http::baseUrl(DigitalOceanComputer::API)
            ->withToken((string) $config['token'])
            ->acceptJson()
            ->timeout($timeout));
    }
}
