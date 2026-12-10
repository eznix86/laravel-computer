<?php

declare(strict_types=1);

namespace Eznix86\Computer\Drivers\Concerns;

use Closure;
use Eznix86\Computer\Contracts\Computer;
use Eznix86\Computer\Data\ExecOptions;
use Eznix86\Computer\Exceptions\ComputerException;
use Eznix86\Computer\Support\Shell;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use SplFileInfo;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\Mime\MimeTypes;

trait TransfersFiles
{
    private const int TRANSFER_URL_MINUTES = 15;

    private const int TRANSFER_TIMEOUT = 600;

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
        $file = Shell::quote($path);
        $part = Shell::quote("{$path}.part");

        $this->transferThroughUrl($url, "download [{$source}] from disk [{$disk}]", implode('; ', [
            'mkdir -p "$(dirname '.$file.')" || exit 1',
            'if command -v curl > /dev/null 2>&1; then curl -fsSL --retry 2 -o '.$part.' "$COMPUTER_TRANSFER_URL"; elif command -v wget > /dev/null 2>&1; then wget -q -O '.$part.' "$COMPUTER_TRANSFER_URL"; else echo "curl or wget is needed in the computer to download through a URL." >&2; false; fi',
            'status=$?',
            'if [ "$status" -eq 0 ] && [ "$(wc -c < '.$part.' | tr -d " ")" != "'.$size.'" ]; then echo "Received $(wc -c < '.$part.' | tr -d " ") bytes, but the disk has '.$size.'." >&2; status=1; fi',
            'if [ "$status" -eq 0 ]; then mv -f '.$part.' '.$file.'; else rm -f '.$part.'; exit "$status"; fi',
        ]));
    }

    private function uploadThroughUrl(string $path, string $disk, string $target): void
    {
        ['url' => $url, 'headers' => $headers] = Storage::disk($disk)->temporaryUploadUrl($target, now()->addMinutes(self::TRANSFER_URL_MINUTES));

        $headerArguments = [];
        $headerSecrets = [];
        $index = 0;

        foreach ($headers as $name => $value) {
            $envName = "COMPUTER_TRANSFER_HEADER_{$index}";
            $headerSecrets[$envName] = "{$name}: ".implode(', ', (array) $value);
            $headerArguments[] = "-H \"\${$envName}\"";
            $index++;
        }

        $sent = $this->transferThroughUrl($url, "upload [{$path}] to disk [{$disk}]", implode('; ', [
            'command -v curl > /dev/null 2>&1 || { echo "curl is needed in the computer to upload through a URL." >&2; exit 127; }',
            'wc -c < '.Shell::quote($path).' | tr -d " " || exit 1',
            implode(' ', ['curl -fsS --retry 2 -o /dev/null -X PUT -T', Shell::quote($path), ...$headerArguments, '"$COMPUTER_TRANSFER_URL"']),
        ]), $headerSecrets);

        $stored = $this->diskSize($disk, $target);

        throw_unless($stored === (int) trim($sent), ComputerException::class, "Could not upload [{$path}] to disk [{$disk}]: sent ".trim($sent).' bytes, but the disk has '.($stored ?? 'no file').'.');
    }

    /**
     * @param  array<string, string>  $secrets
     */
    private function transferThroughUrl(string $url, string $action, string $command, array $secrets = []): string
    {
        $computer = $this->withSecrets(['COMPUTER_TRANSFER_URL' => $url, ...$secrets]);
        $result = $computer->exec($command, new ExecOptions(timeout: self::TRANSFER_TIMEOUT));

        throw_unless($result->successful(), ComputerException::class, "Could not {$action}: ".$computer->redact(trim($result->stderr ?: $result->stdout)));

        return $result->stdout;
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
