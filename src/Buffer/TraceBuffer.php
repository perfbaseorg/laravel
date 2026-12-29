<?php

namespace Perfbase\Laravel\Buffer;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Perfbase\SDK\Exception\PerfbaseException;
use Throwable;

/**
 * Finished traces that wait for `php artisan perfbase:sync`.
 *
 * A trace is an array with `key` (how the store finds it again), `id`, `w`
 * (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    protected const BODY_BYTES = 4;

    /** The ingest refuses the whole request over a longer header. */
    private const HEADER_BYTES = 1024;

    /** Around each payload: two lengths of 4 bytes and the header. */
    private const FRAME_BYTES = self::HEADER_BYTES + 8;

    private static bool $unknownModeReported = false;

    private static int $fullLoggedAt = 0;

    /**
     * The configured mode, `sync` for anything unknown.
     */
    public static function mode(): string
    {
        $mode = config('perfbase.sending.mode', 'sync');

        return $mode === 'database' || $mode === 'file' ? $mode : 'sync';
    }

    /**
     * The store of the configured mode, or null when traces are sent at once.
     */
    public static function make(): ?self
    {
        $mode = self::mode();

        if ($mode === 'database') {
            return new DatabaseBuffer();
        }

        if ($mode === 'file') {
            return new FileBuffer();
        }

        $configured = config('perfbase.sending.mode', 'sync');

        if ($configured !== 'sync' && $configured !== null && $configured !== '' && !self::$unknownModeReported) {
            self::$unknownModeReported = true;
            $message = 'unknown perfbase.sending.mode, using sync. Use sync, database or file.';
            if (config('perfbase.debug', false)) {
                throw new PerfbaseException($message);
            }
            self::log($message);
        }

        return null;
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        try {
            $this->isolated(function () use ($payload, $extensionVersion, $wireVersion): void {
                if ($this->cachedBytes() + strlen($payload) > self::limit('max_megabytes', 100) * 1048576) {
                    $this->logFull();
                    return;
                }

                $this->write([
                    'id' => (string) Str::uuid(),
                    'w' => $wireVersion,
                    'v' => $extensionVersion,
                    't' => gmdate('Y-m-d\TH:i:s\Z'),
                ], $payload);
            });
        } catch (Throwable $e) {
            if (config('perfbase.debug', false)) {
                throw $e;
            }

            self::log(sprintf('a trace could not be stored (%s).', self::reason($e)));
        }
    }

    /**
     * The header of a trace in a request, or null when the ingest could never read it.
     *
     * @param array<string, mixed> $trace
     */
    public static function header(array $trace): ?string
    {
        $header = json_encode(['id' => $trace['id'], 'w' => $trace['w'], 'v' => $trace['v'], 't' => $trace['t']]);

        return $header === false || strlen($header) > self::HEADER_BYTES ? null : $header;
    }

    /** What may be said about a failure: a database error, for one, quotes the whole trace. */
    public static function reason(Throwable $e): string
    {
        return $e instanceof BufferException ? $e->getMessage() : get_class($e);
    }

    /** Run the storing of a trace so that its failure stays its own. */
    protected function isolated(Closure $store): void
    {
        $store();
    }

    /** What a trace adds to the body of a request, at most. */
    protected static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    public static function maxAgeSeconds(): int
    {
        return (int) (self::limit('max_age_hours', 24) * 3600);
    }

    public static function log(string $message): void
    {
        if (config('perfbase.log_errors', true)) {
            Log::warning('Perfbase: ' . $message);
        }
    }

    /** Add up the size again, so that requests see what was just sent. */
    public function renewCachedBytes(): void
    {
        try {
            Cache::put($this->bytesKey(), $this->bytes(), 10);
        } catch (Throwable $e) {
            // The cache only saves time.
        }
    }

    private function cachedBytes(): int
    {
        try {
            return (int) Cache::remember($this->bytesKey(), 10, function (): int {
                return $this->bytes();
            });
        } catch (Throwable $e) {
            return $this->bytes();
        }
    }

    protected function bytesKey(): string
    {
        return 'perfbase:buffer-bytes:' . static::class;
    }

    private function logFull(): void
    {
        try {
            $due = Cache::add('perfbase:buffer-full', true, 3600);
        } catch (Throwable $e) {
            $due = time() - self::$fullLoggedAt >= 3600;
        }

        if ($due) {
            self::$fullLoggedAt = time();
            self::log('the trace buffer is full, new traces are dropped. Is perfbase:sync running?');
        }
    }

    private static function limit(string $key, int $default): float
    {
        $value = config('perfbase.sending.' . $key, $default);

        return is_numeric($value) && $value > 0 ? (float) $value : $default;
    }

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    abstract protected function write(array $header, string $payload): void;

    abstract public function count(): int;

    abstract public function bytes(): int;

    /** The payload of the trace that came last, left where it is. */
    abstract public function newest(): ?string;

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    abstract public function claim(string $token): ?array;

    /** Free again whatever is still claimed with this token. */
    abstract public function release(string $token): void;

    /** @param array<int, int|string> $keys */
    abstract public function delete(array $keys): void;

    /** Delete unclaimed traces older than the given time, return how many. */
    abstract public function expire(int $before): int;

    abstract public function clear(): int;
}
