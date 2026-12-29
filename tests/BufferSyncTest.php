<?php

namespace Tests;

require_once __DIR__ . '/BufferTestCase.php';

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Perfbase\Laravel\Buffer\PendingTrace;
use RuntimeException;

class BufferSyncTest extends BufferTestCase
{
    /** @var array<int, array<int, array{header: array<string, mixed>, payload: string}>> */
    private array $requests = [];

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testSendsOldestFirstInRequestsOfAHundred(string $mode): void
    {
        $this->useMode($mode);
        $this->seedTraces(250);
        $this->fakeIngest();

        $this->assertSame(0, $this->sync());

        $this->assertSame([100, 100, 50], array_map('count', $this->requests));
        $payloads = array_column(array_merge(...$this->requests), 'payload');
        $this->assertSame('trace-0', $payloads[0]);
        $this->assertSame('trace-249', $payloads[249]);
        $this->assertSame(['id', 'w', 'v', 't'], array_keys($this->requests[0][0]['header']));
        $this->assertSame(0, $this->buffer()->count());
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://ingest.test/v1/submit'
                && $request->method() === 'POST'
                && $request->header('Authorization') === ['Bearer test-key']
                && $request->header('Content-Type') === ['application/vnd.perfbase.batch'];
        });
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testARequestHoldsAtMostSixteenMegabytes(string $mode): void
    {
        $this->useMode($mode);
        // The fake keeps every request and this test reads each back.
        ini_set('memory_limit', '512M');
        foreach (['a', 'b', 'c'] as $letter) {
            $this->buffer()->store(str_repeat($letter, 7 * 1048576), '1.0.0', 1);
        }
        $this->fakeIngest();

        $this->assertSame(0, $this->sync());
        $this->assertSame([2, 1], array_map('count', $this->requests));
    }

    public function testTheBulkRequestHasAMinuteAndTheSetTimeoutIsForConnecting(): void
    {
        // Config::new above set a timeout of 5 seconds.
        $this->seedTraces(1);
        $options = [];
        Http::fake(function (Request $request, array $sent) use (&$options) {
            $options = $sent;

            return Http::response('', 500);
        });

        $this->sync();

        $this->assertSame(60, $options['timeout']);
        $this->assertSame(5, $options['connect_timeout']);
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testNothingWaitingAndDryRun(string $mode): void
    {
        $this->useMode($mode);
        $this->fakeIngest();

        $this->assertSame(0, $this->sync());

        $this->seedTraces(2);
        $this->assertSame(0, $this->sync(['--dry-run' => true]));
        $this->assertStringContainsString('2 traces waiting (', $this->app[Kernel::class]->output());
        $this->assertSame(2, $this->buffer()->count());
        Http::assertNothingSent();
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testEachTraceIsKeptOrDeletedByItsAnswer(string $mode): void
    {
        $this->useMode($mode);
        $this->seedTraces(8);
        // In order of the traces; null means the answer does not name it.
        $statuses = [202, 400, 413, 415, 422, 429, 503, null];
        $this->fakeIngest(function (array $trace) use ($statuses): ?int {
            return $statuses[(int) substr($trace['payload'], 6)];
        });

        $this->assertSame(0, $this->sync());

        $this->assertSame(['trace-5', 'trace-6', 'trace-7'], array_column($this->waiting(), 'payload'));
        $this->assertCount(4, $this->logs);
        $this->assertStringNotContainsString('trace-1', implode('', $this->logs));
    }

    /** @return array<string, array{string, int}> */
    public static function outages(): array
    {
        $cases = [];
        foreach (['database', 'file'] as $mode) {
            foreach (['no answer' => 0, 'server error' => 500, 'month full' => 429, 'key refused' => 401, 'forbidden' => 403] as $name => $status) {
                $cases["$mode, $name"] = [$mode, $status];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider outages
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('outages')]
    public function testRequestThatFailsKeepsEverythingAndStops(string $mode, int $status): void
    {
        $this->useMode($mode);
        $this->seedTraces(150);
        $calls = 0;
        Http::fake(function () use ($status, &$calls) {
            $calls++;
            if ($status === 0) {
                throw new RuntimeException('Connection refused');
            }

            return Http::response('nope', $status);
        });

        $this->assertSame(1, $this->sync());

        $this->assertSame(1, $calls);
        $this->assertCount(150, $this->waiting());
        $this->assertCount(1, $this->logs);
    }

    public function testAnswerThatTakesNoTraceStopsTheRun(): void
    {
        $this->seedTraces(150);
        $this->fakeIngest(function (): int {
            return 429;
        });

        $this->assertSame(1, $this->sync());
        $this->assertCount(1, $this->requests);
        $this->assertCount(150, $this->waiting());
    }

    public function testAnswerWithoutResultsKeepsEverything(): void
    {
        $this->seedTraces(2);
        Http::fake(['*' => Http::response('<html>hello</html>', 200)]);

        $this->assertSame(1, $this->sync());
        $this->assertCount(2, $this->waiting());
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testOldTracesAreDeletedUnsent(string $mode): void
    {
        $this->useMode($mode);
        $this->seedTraces(3);
        $this->fakeIngest();
        config(['perfbase.sending.max_age_hours' => 1]);

        if ($mode === 'database') {
            PendingTrace::query()->where('id', '<=', 2)->update(['created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200)]);
        } else {
            foreach (array_slice($this->files(), 0, 2) as $file) {
                rename($file, dirname($file) . '/' . (time() - 7200) . '000000' . substr(basename($file), 16));
            }
        }

        $this->assertSame(0, $this->sync());

        $this->assertSame(['trace-2'], array_column($this->requests[0], 'payload'));
        $this->assertStringContainsString('deleted 2 traces', $this->logs[0]);
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testDamagedRowsAreRemovedAndTheOthersSent(): void
    {
        $this->seedTraces(4);
        PendingTrace::query()->where('id', 1)->update(['payload' => '!!!']);
        PendingTrace::query()->where('id', 2)->update(['size' => 999]);
        PendingTrace::query()->where('id', 3)->update(['wire_version' => 0]);
        $this->fakeIngest();

        $this->assertSame(0, $this->sync());

        $this->assertSame(['trace-3'], array_column($this->requests[0], 'payload'));
        $this->assertStringContainsString('removed 3 damaged', $this->logs[0]);
        $this->assertSame(0, PendingTrace::query()->count());
    }

    public function testDamagedFilesAreRemovedAndTheOthersSent(): void
    {
        $this->useMode('file');
        $this->seedTraces(4);
        $files = $this->files();
        file_put_contents($files[0], '');
        file_put_contents($files[1], "not json\nabc");
        file_put_contents($files[2], substr((string) file_get_contents($files[2]), 0, -2));
        $this->fakeIngest();

        $this->assertSame(0, $this->sync());

        $this->assertSame(['trace-3'], array_column($this->requests[0], 'payload'));
        $this->assertStringContainsString('removed 3 damaged', $this->logs[0]);
        $this->assertSame([], $this->files());
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testClaimOfADeadRunRunsOut(string $mode): void
    {
        $this->useMode($mode);
        $this->seedTraces(2);
        $this->buffer()->claim('dead');
        $this->fakeIngest();

        $this->assertSame(0, $this->sync());
        Http::assertNothingSent();

        if ($mode === 'database') {
            $this->assertEqualsWithDelta(time() + 120, (int) PendingTrace::query()->value('claimed_until'), 5);
            PendingTrace::query()->update(['claimed_until' => time() - 1]);
        } else {
            foreach ($this->files() as $file) {
                rename($file, preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        }

        $this->assertSame(0, $this->sync());
        $this->assertCount(2, $this->requests[0]);
        $this->assertSame(0, $this->buffer()->count());
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testClearAsksUnlessForced(string $mode): void
    {
        $this->useMode($mode);
        $this->seedTraces(3);

        $this->artisan('perfbase:clear')
            ->expectsConfirmation('Delete 3 waiting traces unsent?', 'no')
            ->assertExitCode(0)
            ->run();
        $this->assertSame(3, $this->buffer()->count());

        $this->artisan('perfbase:clear', ['--force' => true])->assertExitCode(0)->run();
        $this->assertSame(0, $this->buffer()->count());
    }

    private function seedTraces(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->buffer()->store("trace-$i", '1.0.0', 1);
        }
        $this->assertSame($count, $this->buffer()->count());
    }

    /** @return array<int, string> */
    private function files(): array
    {
        return glob($this->directory . '/buffer/*.trace*') ?: [];
    }

    /** @param array<string, mixed> $parameters */
    private function sync(array $parameters = []): int
    {
        return $this->app[Kernel::class]->call('perfbase:sync', $parameters);
    }

    private function fakeIngest(?callable $status = null): void
    {
        Http::fake(function (Request $request) use ($status) {
            $this->requests[] = $traces = self::parseBatch($request->body());
            $results = [];
            foreach ($traces as $trace) {
                $code = $status === null ? 202 : $status($trace);
                if ($code !== null) {
                    $results[] = ['id' => $trace['header']['id'], 'status' => $code];
                }
            }

            return Http::response(['results' => $results], 200);
        });
    }
}
