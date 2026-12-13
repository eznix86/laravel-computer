<?php

declare(strict_types=1);

namespace Eznix86\Computer\Drivers\Concerns;

use Closure;
use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Support\Script;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use SplFileInfo;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\Mime\MimeTypes;

trait TransfersFiles
{
    private const int TRANSFER_URL_MINUTES = 15;

    private const int TRANSFER_TIMEOUT = 600;

    private const string TRANSFER_SIZE_COMMAND = 'wc -c < "$COMPUTER_TRANSFER_PATH" | tr -d " "';

    abstract public function read(string $path): string;

    abstract public function write(string $path, string $contents): void;

    abstract public function delete(string $path): void;

    abstract protected function filePath(string $path): string;

    public function upload(SplFileInfo|string $file, string $path): void
    {
        $local = $file instanceof SplFileInfo ? $file->getPathname() : $file;

        throw_unless(is_file($local) && is_readable($local), ComputerException::class, "Local file [{$local}] cannot be read.");

        $this->write($path, (string) file_get_contents($local));
    }

    public function download(string $path, ?string $name = null): Response
    {
        $contents = $this->read($path);
        $name ??= basename($path);

        return new Response($contents, 200, [
            'Content-Type' => MimeTypes::getDefault()->getMimeTypes(pathinfo($name, PATHINFO_EXTENSION))[0] ?? 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, $this->asciiFallback($name)),
        ]);
    }

    public function copyToDisk(string $path, string $disk, ?string $target = null, bool $viaUrl = false): string
    {
        $target ??= basename($path);

        if ($viaUrl) {
            $this->uploadThroughUrl($this->filePath($path), $disk, $target);

            return $target;
        }

        throw_unless(Storage::disk($disk)->put($target, $this->read($path)), ComputerException::class, "Could not write [{$target}] to disk [{$disk}].");

        return $target;
    }

    public function copyFromDisk(string $disk, string $source, ?string $path = null, bool $viaUrl = false): string
    {
        $path ??= basename($source);

        if ($viaUrl) {
            $this->downloadThroughUrl($disk, $source, $this->filePath($path));

            return $path;
        }

        $contents = Storage::disk($disk)->get($source) ?? throw new ComputerException("File [{$source}] does not exist on disk [{$disk}].");

        $this->write($path, $contents);

        return $path;
    }

    /**
     * @template TResult
     *
     * @param  Closure(Computer): TResult  $callback
     * @return TResult
     */
    public function withFile(string $path, string $contents, Closure $callback): mixed
    {
        $this->write($path, $contents);

        try {
            return $callback($this);
        } finally {
            $this->delete($path);
        }
    }

    private function downloadThroughUrl(string $disk, string $source, string $path): void
    {
        $size = $this->diskSize($disk, $source) ?? throw new ComputerException("File [{$source}] does not exist on disk [{$disk}].");
        $url = Storage::disk($disk)->temporaryUrl($source, now()->addMinutes(self::TRANSFER_URL_MINUTES));

        $this->transferThroughUrl(
            $url,
            "download [{$source}] from disk [{$disk}]",
            Script::contents('transfer-download'),
            env: [
                'COMPUTER_TRANSFER_FILE' => $path,
                'COMPUTER_TRANSFER_PART' => "{$path}.part",
                'COMPUTER_TRANSFER_SIZE' => (string) $size,
            ],
        );
    }

    private function uploadThroughUrl(string $path, string $disk, string $target): void
    {
        /** @var array{url: string, headers: array<string, mixed>} $upload */
        $upload = Storage::disk($disk)->temporaryUploadUrl($target, now()->addMinutes(self::TRANSFER_URL_MINUTES));

        $headerSecrets = [];

        foreach ($upload['headers'] as $name => $value) {
            $headerSecrets['COMPUTER_TRANSFER_HEADER_'.count($headerSecrets)] = "{$name}: ".implode(', ', Arr::wrap($value));
        }

        $sent = $this->uploadedBytes($path);

        $this->transferThroughUrl(
            $upload['url'],
            "upload [{$path}] to disk [{$disk}]",
            Script::contents('transfer-upload'),
            env: [
                'COMPUTER_TRANSFER_PATH' => $path,
                'COMPUTER_TRANSFER_HEADER_COUNT' => (string) count($headerSecrets),
            ],
            secrets: $headerSecrets,
        );

        $stored = $this->diskSize($disk, $target);

        throw_unless($stored === $sent, ComputerException::class, "Could not upload [{$path}] to disk [{$disk}]: sent {$sent} bytes, but the disk has ".($stored ?? 'no file').'.');
    }

    private function uploadedBytes(string $path): int
    {
        $result = $this->run(self::TRANSFER_SIZE_COMMAND, new ExecOptions(env: ['COMPUTER_TRANSFER_PATH' => $path]));

        throw_unless($result->successful(), ComputerException::class, "Could not read the size of [{$path}]: ".trim($result->stderr ?: $result->stdout));

        return (int) trim($result->stdout);
    }

    /**
     * @param  array<string, string>  $env
     * @param  array<string, string>  $secrets
     */
    private function transferThroughUrl(string $url, string $action, string $command, array $env = [], array $secrets = []): void
    {
        $computer = $this
            ->withEnv($env)
            ->withSecrets(['COMPUTER_TRANSFER_URL' => $url, ...$secrets]);
        $result = $computer->exec($command, new ExecOptions(timeout: self::TRANSFER_TIMEOUT));

        throw_unless($result->successful(), ComputerException::class, "Could not {$action}: ".$computer->redact(trim($result->stderr ?: $result->stdout)));
    }

    private function diskSize(string $disk, string $path): ?int
    {
        return Storage::disk($disk)->exists($path) ? Storage::disk($disk)->size($path) : null;
    }

    private function asciiFallback(string $name): string
    {
        return preg_replace('/[^\x20-\x7e]|[%\/\\\\]/u', '_', $name) ?? 'download';
    }
}
