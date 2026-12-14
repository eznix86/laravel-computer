<?php

declare(strict_types=1);

namespace Eznix86\Computer\Drivers\Concerns;

use Eznix86\Computer\Data\ProcessResult;
use Eznix86\Computer\Exceptions\ComputerUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

trait CallsApi
{
    abstract public function redact(string $text): string;

    abstract protected function apiName(): string;

    /**
     * @return list<mixed>
     */
    abstract protected function apiSecrets(): array;

    protected function isTimeout(ConnectionException $exception): bool
    {
        return Str::contains($exception->getMessage(), ['curl error 28', 'timed out', 'timeout'], ignoreCase: true);
    }

    protected function timeoutOrFail(ConnectionException $exception): ProcessResult
    {
        if ($this->isTimeout($exception)) {
            return new ProcessResult('', '', 124, true);
        }

        throw new ComputerUnavailable($this->clean("{$this->apiName()} exec failed: {$exception->getMessage()}"), previous: $exception);
    }

    protected function ensureOk(Response $response, string $action): void
    {
        if ($response->failed()) {
            throw new ComputerUnavailable("{$this->apiName()} {$action} failed ({$response->status()}): ".substr($this->clean($response->body()), 0, 500));
        }
    }

    protected function ensureOkUnlessMissing(Response $response, string $action): void
    {
        if (! $response->notFound()) {
            $this->ensureOk($response, $action);
        }
    }

    protected function clean(string $message): string
    {
        $values = array_values(array_filter(
            $this->apiSecrets(),
            fn (mixed $value): bool => is_string($value) && $value !== '',
        ));

        return $values === []
            ? $this->redact($message)
            : str_replace($values, '[redacted]', $this->redact($message));
    }
}
