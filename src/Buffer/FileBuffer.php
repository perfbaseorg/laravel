<?php

namespace Perfbase\Laravel\Buffer;

use Illuminate\Support\Facades\File;

/**
 * One file per trace: a JSON header line, then the payload.
 *
 * The name starts with the time in microseconds. A run claims a file by
 * renaming it to `<name>.claim-<until>-<token>`, which only one run can do.
 */
class FileBuffer extends TraceBuffer
{
    private const NAME = '/^((\d{16})-[0-9a-f-]+\.trace)(?:\.claim-(\d+)-(\w+))?$/';

    /** What write() names a file before it is complete: the trace's id and `.tmp`. */
    private const TEMPORARY = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\.tmp\z/';

    /** Each server has a folder of its own, so its size is cached under its own key. */
    protected function bytesKey(): string
    {
        return 'perfbase:buffer-bytes:file:' . sha1($this->host() . '|' . $this->directory());
    }

    protected function host(): string
    {
        return (string) gethostname();
    }

    protected function write(array $header, string $payload): void
    {
        $directory = $this->directory();
        $this->createDirectory($directory);

        $data = json_encode($header + ['s' => strlen($payload)]) . "\n" . $payload;
        $temporary = $directory . '/' . $header['id'] . '.tmp';
        $name = number_format(microtime(true), 6, '', '') . '-' . $header['id'] . '.trace';

        try {
            if (File::put($temporary, $data) !== strlen($data)) {
                throw new BufferException('Short write');
            }
            File::chmod($temporary, 0600);
            File::move($temporary, $directory . '/' . $name);
        } finally {
            // Still there only if something above failed.
            if (File::exists($temporary)) {
                File::delete($temporary);
            }
        }
    }

    public function count(): int
    {
        return count($this->files());
    }

    public function bytes(): int
    {
        $bytes = 0;
        foreach (array_keys($this->files()) as $path) {
            // Another run may have taken it in the meantime.
            $bytes += (int) @filesize($path);
        }

        return $bytes;
    }

    public function newest(): ?string
    {
        $path = array_key_last($this->files());
        $content = $path === null ? false : @file_get_contents($path);
        $header = $content === false ? false : strpos($content, "\n");

        return $content === false || $header === false ? null : (string) substr($content, $header + 1);
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $traces = [];
        $damaged = 0;
        $bytes = self::BODY_BYTES;
        $claimed = 0;

        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token || $file['until'] > $now) {
                continue;
            }

            // The file's size, a little more than its payload's.
            $bytes += self::bytesInRequest((int) @filesize($path));
            if ($claimed === self::BATCH_TRACES || ($claimed > 0 && $bytes > self::BATCH_BYTES)) {
                break;
            }

            $mine = $this->directory() . '/' . $file['name'] . '.claim-' . ($now + self::CLAIM_SECONDS) . '-' . $token;
            if (!@rename($path, $mine)) {
                continue;
            }
            $claimed++;

            $handle = @fopen($mine, 'rb');
            if ($handle === false) {
                continue; // Unreadable is not damaged: leave it.
            }

            // Read in two parts, so that the payload is in memory once.
            $header = json_decode((string) fgets($handle), true);
            $payload = (string) stream_get_contents($handle);
            fclose($handle);

            if (
                !is_array($header)
                || !is_string($header['id'] ?? null)
                || !is_int($header['w'] ?? null)
                || !is_string($header['v'] ?? null)
                || !is_string($header['t'] ?? null)
                || $payload === ''
                || ($header['s'] ?? null) !== strlen($payload)
                || self::header($header) === null
            ) {
                File::delete($mine);
                $damaged++;
                continue;
            }

            $traces[] = ['key' => $mine, 'payload' => $payload] + $header;
        }

        return $claimed === 0 ? null : ['traces' => $traces, 'damaged' => $damaged];
    }

    public function release(string $token): void
    {
        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token) {
                @rename($path, $this->directory() . '/' . $file['name']);
            }
        }
    }

    public function delete(array $keys): void
    {
        File::delete(array_map('strval', $keys));
    }

    public function expire(int $before): int
    {
        $expired = 0;
        foreach ($this->files() as $path => $file) {
            if ($file['until'] <= time() && $file['time'] < $before && @unlink($path)) {
                $expired++;
            }
        }

        // Left behind by a process that was killed while writing.
        foreach ($this->temporaryFiles() as $path) {
            if ((int) @filemtime($path) < time() - 3600) {
                @unlink($path);
            }
        }

        return $expired;
    }

    public function clear(): int
    {
        $cleared = 0;
        foreach (array_keys($this->files()) as $path) {
            $cleared += @unlink($path) ? 1 : 0;
        }
        File::delete($this->temporaryFiles());

        return $cleared;
    }

    private function directory(): string
    {
        $path = config('perfbase.sending.file.path');

        return rtrim(is_string($path) && $path !== '' ? $path : storage_path('perfbase'), '/');
    }

    private function createDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        // Another request may create it at the same moment.
        if (!@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new BufferException('Cannot create the trace folder');
        }

        @chmod($directory, 0700);
        @file_put_contents($directory . '/.gitignore', "*\n");
    }

    /**
     * Waiting traces, oldest first, keyed by path.
     *
     * @return array<string, array{name: string, time: int, until: int, token: string}>
     */
    private function files(): array
    {
        $directory = $this->directory();

        if (!is_dir($directory)) {
            return [];
        }

        $names = @scandir($directory);
        if ($names === false) {
            throw new BufferException('Cannot read the trace folder. Run perfbase:sync as the user of your app.');
        }

        $files = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name, $match) === 1) {
                $files[$directory . '/' . $name] = [
                    'name' => $match[1],
                    'time' => (int) substr($match[2], 0, -6),
                    'until' => (int) ($match[3] ?? 0),
                    'token' => $match[4] ?? '',
                ];
            }
        }

        return $files;
    }

    /**
     * Only our own: the folder may be shared with something else.
     *
     * @return array<int, string>
     */
    private function temporaryFiles(): array
    {
        $directory = $this->directory();
        $names = is_dir($directory) ? (@scandir($directory) ?: []) : [];

        return array_map(function (string $name) use ($directory): string {
            return $directory . '/' . $name;
        }, array_values(preg_grep(self::TEMPORARY, $names) ?: []));
    }
}
