<?php

namespace Perfbase\Laravel\Commands;

use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Perfbase\Laravel\Buffer\TraceBuffer;
use Perfbase\SDK\Config;
use RuntimeException;
use Throwable;

class PerfbaseSyncCommand extends Command
{
    private const RUN_SECONDS = 50;

    /** A request holds up to 16 MB. With the run above it stays within the claim. */
    private const UPLOAD_SECONDS = 60;

    /** The ingest will never take such a trace, so it is not kept. */
    private const REFUSED = [400, 413, 415, 422];

    protected $signature = 'perfbase:sync
        {--dry-run : Show what is waiting and send nothing}
        {--host= : Set by the schedule in file mode, so each server has its own lock}';

    protected $description = 'Send the buffered traces to Perfbase';

    public function handle(): int
    {
        $buffer = TraceBuffer::make();

        if ($buffer === null) {
            $this->info('Traces are sent at once (sending mode "sync"), nothing is buffered.');
            return 0;
        }

        try {
            if ($this->option('dry-run')) {
                $this->info(sprintf('%d traces waiting (%d bytes).', $buffer->count(), $buffer->bytes()));
                return 0;
            }

            return $this->send($buffer);
        } catch (Throwable $e) {
            return $this->failed(sprintf('sending failed (%s), the traces are kept.', get_class($e)));
        }
    }

    private function send(TraceBuffer $buffer): int
    {
        $started = time();
        $token = Str::random(32);
        $sent = 0;

        $expired = $buffer->expire(time() - TraceBuffer::maxAgeSeconds());
        if ($expired > 0) {
            TraceBuffer::log(sprintf('deleted %d traces that were too old to send.', $expired));
        }

        try {
            while (time() - $started < self::RUN_SECONDS && ($batch = $buffer->claim($token)) !== null) {
                if ($batch['damaged'] > 0) {
                    TraceBuffer::log(sprintf('removed %d damaged traces.', $batch['damaged']));
                }

                // Move, do not copy: sendBatch() frees each payload as it goes.
                $traces = $batch['traces'];
                unset($batch);

                if ($traces === []) {
                    continue;
                }

                $done = $this->sendBatch($buffer, $traces);
                if ($done === null) {
                    return 1;
                }
                $sent += $done;
            }
        } finally {
            // What was not accepted waits for the next run.
            $buffer->release($token);
            $buffer->renewCachedBytes();
        }

        $this->info(sprintf('Sent %d traces.', $sent));

        return 0;
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     * @return int|null Accepted traces, or null when the run has to stop
     */
    private function sendBatch(TraceBuffer $buffer, array &$traces): ?int
    {
        /** @var Config $config */
        $config = app(Config::class);

        $body = $this->body($traces);

        // The configured timeout is made for one trace: here it bounds the connecting only.
        // The body goes straight to Guzzle: withBody() of older Laravel reads it as a query string.
        $options = ['allow_redirects' => false, 'connect_timeout' => $config->getTimeout(), 'body' => $body];
        if ($config->getProxy() !== null) {
            $options['proxy'] = $config->getProxy();
        }

        try {
            $response = Http::withToken((string) $config->getApiKey())
                ->withOptions($options)
                ->timeout(self::UPLOAD_SECONDS)
                ->bodyFormat('none')
                ->contentType('application/vnd.perfbase.batch')
                ->send('POST', rtrim($config->getApiUrl(), '/') . '/v1/submit');
        } catch (Throwable $e) {
            $this->failed('no answer from the ingest, the traces are kept.');
            return null;
        }

        $results = $response->status() === 200 ? $response->json('results') : null;

        // A trace too large even on its own can never be sent, and would block the rest.
        if ($response->status() === 413 && count($traces) === 1) {
            $results = [['id' => array_values($traces)[0]['id'], 'status' => 413]];
        }

        if (!is_array($results)) {
            $this->failed(sprintf('the ingest answered %d, the traces are kept.', $response->status()));
            return null;
        }

        $statuses = array_column($results, 'status', 'id');
        $accepted = [];
        $refused = [];

        foreach ($traces as $trace) {
            $status = $statuses[$trace['id']] ?? null;

            if ($status === 202) {
                $accepted[] = $trace['key'];
            } elseif (in_array($status, self::REFUSED, true)) {
                $refused[] = $trace['key'];
                TraceBuffer::log(sprintf('the ingest refused trace %s (%d), it is deleted.', $trace['id'], $status));
            }
        }

        $buffer->delete(array_merge($accepted, $refused));

        // Nothing got through: more requests would only get the same answer.
        if ($accepted === [] && $refused === []) {
            $this->failed('the ingest took no trace, they are kept.');
            return null;
        }

        return count($accepted);
    }

    /**
     * The request body, in a stream that goes to disk beyond 2 MB. Each payload
     * is let go once written, so it is never held twice.
     *
     * @param array<int, array<string, mixed>> $traces
     */
    private function body(array &$traces): Stream
    {
        $body = new Stream(Utils::tryFopen('php://temp', 'w+b'));
        $write = function (string $bytes) use ($body): void {
            if ($body->write($bytes) !== strlen($bytes)) {
                throw new RuntimeException('No room to build the request');
            }
        };

        $write('PBB1');
        foreach ($traces as $i => $trace) {
            $header = (string) json_encode([
                'id' => $trace['id'],
                'w' => $trace['w'],
                'v' => $trace['v'],
                't' => $trace['t'],
            ]);
            $write(pack('N', strlen($header)) . $header . pack('N', strlen($trace['payload'])));
            $write($trace['payload']);
            unset($traces[$i]['payload'], $trace);
        }
        $body->rewind();

        return $body;
    }

    private function failed(string $message): int
    {
        TraceBuffer::log($message);
        $this->error('Perfbase: ' . $message);

        return 1;
    }
}
