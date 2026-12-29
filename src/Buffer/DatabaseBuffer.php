<?php

namespace Perfbase\Laravel\Buffer;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * One row per trace. Every step is a single statement: no transaction and no
 * lock is held while a trace is sent.
 */
class DatabaseBuffer extends TraceBuffer
{
    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    protected function isolated(Closure $store): void
    {
        $connection = (new PendingTrace())->getConnection();

        if ($connection->transactionLevel() === 0) {
            $store();
            return;
        }

        // A savepoint: on PostgreSQL a failed statement would otherwise spoil the app's transaction.
        $connection->transaction(function () use ($store): void {
            $store();
        });
    }

    protected function write(array $header, string $payload): void
    {
        PendingTrace::query()->insert([
            'uuid' => $header['id'],
            // Text, because a MySQL BLOB holds only 64 kB and PostgreSQL returns streams.
            'payload' => base64_encode($payload),
            'extension_version' => $header['v'],
            'wire_version' => $header['w'],
            'created_at' => $header['t'],
            'size' => strlen($payload),
        ]);
    }

    public function count(): int
    {
        return PendingTrace::query()->count();
    }

    public function bytes(): int
    {
        return (int) PendingTrace::query()->sum('size');
    }

    public function newest(): ?string
    {
        $row = PendingTrace::query()->orderByDesc('created_at')->orderByDesc('id')->first();
        $payload = $row instanceof PendingTrace ? base64_decode((string) $row->getAttribute('payload'), true) : false;

        return $payload === false ? null : $payload;
    }

    public function claim(string $token): ?array
    {
        $now = time();
        /** @var \Illuminate\Database\Eloquent\Collection<int, PendingTrace> $candidates */
        $candidates = PendingTrace::query()->where($this->free($now))->orderBy('created_at')->orderBy('id')
            ->limit(self::BATCH_TRACES)->get(['id', 'size']);

        if ($candidates->isEmpty()) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int) $row->getAttribute('size');
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $ids[] = $groups[$group][] = $row->getKey();
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        PendingTrace::query()->where($this->free($now))->whereIn('id', $ids)
            ->update(['claim' => $token, 'claimed_until' => $now + self::CLAIM_SECONDS]);

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            /** @var \Illuminate\Database\Eloquent\Collection<int, PendingTrace> $rows */
            $rows = PendingTrace::query()->whereIn('id', $group)->where('claim', $token)
                ->orderBy('created_at')->orderBy('id')->get();

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = $rows->shift()) instanceof PendingTrace) {
                $payload = base64_decode((string) $row->getAttribute('payload'), true);

                $trace = [
                    'key' => $row->getKey(),
                    'id' => (string) $row->getAttribute('uuid'),
                    'w' => (int) $row->getAttribute('wire_version'),
                    'v' => (string) $row->getAttribute('extension_version'),
                    't' => (string) $row->getAttribute('created_at'),
                    'payload' => $payload,
                ];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int) $row->getAttribute('size')
                    || $trace['id'] === ''
                    || $trace['v'] === ''
                    || $trace['w'] <= 0
                    || self::header($trace) === null
                ) {
                    $damaged[] = $row->getKey();
                    continue;
                }

                $traces[] = $trace;
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        PendingTrace::query()->where('claim', $token)->update(['claim' => null, 'claimed_until' => null]);
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            PendingTrace::query()->whereIn('id', $keys)->delete();
        }
    }

    public function expire(int $before): int
    {
        return (int) PendingTrace::query()->where($this->free(time()))
            ->where('created_at', '<', gmdate('Y-m-d\TH:i:s\Z', $before))->delete();
    }

    public function clear(): int
    {
        return (int) PendingTrace::query()->delete();
    }

    /** The condition for a row that no run holds. */
    private function free(int $now): Closure
    {
        return function (Builder $query) use ($now): void {
            $query->whereNull('claim')->orWhere('claimed_until', '<=', $now);
        };
    }
}
