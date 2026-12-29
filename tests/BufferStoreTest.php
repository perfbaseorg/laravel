<?php

namespace Tests;

require_once __DIR__ . '/BufferTestCase.php';

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Perfbase\Laravel\Buffer\FileBuffer;
use Perfbase\Laravel\Buffer\PendingTrace;
use Perfbase\Laravel\Buffer\TraceBuffer;
use Perfbase\Laravel\Lifecycle\ConsoleTraceLifecycle;
use Perfbase\Laravel\Middleware\PerfbaseMiddleware;
use Perfbase\Laravel\PerfbaseServiceProvider;
use Perfbase\Laravel\Support\PerfbaseConfig;
use ReflectionProperty;
use RuntimeException;

class BufferStoreTest extends BufferTestCase
{
    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testFinishedTraceIsStoredAndNotSent(string $mode): void
    {
        $this->useMode($mode);
        $this->runJob('App\\Jobs\\First', 'firstCall');

        $this->assertSame([], $this->sdkHttp->traces);
        $this->assertSame([], $this->extension->calls);
        $this->assertSame([], $this->extension->openSpans);

        $traces = $this->waiting();
        $this->assertCount(1, $traces);
        $this->assertMatchesUuid($traces[0]['id']);
        $this->assertSame(1, $traces[0]['w']);
        $this->assertSame('1.0.0', $traces[0]['v']);
        $this->assertSame(1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $traces[0]['t']));

        $data = json_decode($traces[0]['payload'], true);
        $this->assertSame(['firstCall'], $data['calls']);
        $this->assertSame('0', $data['attributes']['feature_flags']);
        $this->assertSame('App\\Jobs\\First', $data['attributes']['action']);
        // A file also holds the header line.
        $this->assertGreaterThanOrEqual(strlen($traces[0]['payload']), $this->buffer()->bytes());
    }

    /**
     * @dataProvider modes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modes')]
    public function testSecondJobHoldsNothingOfTheFirst(string $mode): void
    {
        $this->useMode($mode);
        $this->runJob('App\\Jobs\\First', 'firstCall', new RuntimeException('boom'));
        $this->runJob('App\\Jobs\\Second', 'secondCall');

        $second = $mode === 'sync'
            ? $this->sdkHttp->traces[1]
            : json_decode($this->waiting()[1]['payload'], true);

        $this->assertSame(['secondCall'], $second['calls']);
        $this->assertArrayNotHasKey('exception', $second['attributes']);
        $this->assertSame([], $this->extension->calls);
    }

    /**
     * @dataProvider modes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modes')]
    public function testPersonalDataOfAnExceptionIsInNoTraceAndNoLog(string $mode): void
    {
        $this->useMode($mode);
        $this->sdkHttp->outcomes = [429];
        $exception = new RuntimeException('No account for markerA1@example.test, token tok_markerB2abc');

        $this->runJob('App\\Jobs\\Failing', 'call', $exception);

        $stored = $mode === 'sync'
            ? (string) json_encode($this->sdkHttp->traces)
            : $this->waiting()[0]['payload'];
        $this->assertStringContainsString('RuntimeException', $stored);
        foreach (array_merge([$stored], $this->logs) as $text) {
            $this->assertStringNotContainsString('markerA1', $text);
            $this->assertStringNotContainsString('markerB2', $text);
        }
    }

    public function testStorageThatFailsNeitherBreaksTheAppNorLogsTheTrace(): void
    {
        Schema::drop('perfbase_traces');

        $response = $this->request('markerC3Call');

        $this->assertSame('ok', $response->getContent());
        $this->assertCount(1, $this->logs);
        $this->assertStringContainsString('trace could not be stored', $this->logs[0]);
        $this->assertStringNotContainsString('markerC3', $this->logs[0]);
        $this->assertStringNotContainsString(substr(base64_encode('{"calls":["markerC3Call"'), 0, 20), $this->logs[0]);
        $this->assertSame([], $this->extension->calls);
    }

    public function testTraceIsStoredInsideAnOpenTransaction(): void
    {
        DB::transaction(function (): void {
            $this->request('call');
        });

        $this->assertSame(1, $this->buffer()->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testFullBufferDropsTheTraceAndLogsOnce(string $mode): void
    {
        $this->useMode($mode);
        config(['perfbase.sending.max_megabytes' => 0.00001]);

        $this->request('one');
        $this->request('two');

        $this->assertSame(0, $this->buffer()->count());
        $this->assertCount(1, $this->logs);
        $this->assertStringContainsString('full', $this->logs[0]);
    }

    public function testSizeIsNotAddedUpOnEveryRequest(): void
    {
        $this->request('one');

        DB::enableQueryLog();
        $this->request('two');

        $queries = array_column(DB::getQueryLog(), 'query');
        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('insert', $queries[0]);
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testCacheThatIsDownDoesNotMatter(string $mode): void
    {
        $this->useMode($mode);
        Cache::shouldReceive('remember', 'add', 'put')->andThrow(new RuntimeException('cache down'));

        $this->request('one');
        $this->assertSame(1, $this->buffer()->count());

        config(['perfbase.sending.max_megabytes' => 0.00001]);
        $this->request('two');
        $this->assertSame(1, $this->buffer()->count());
    }

    public function testFilesAreReadableByTheirOwnerOnly(): void
    {
        $this->useMode('file');
        $this->request('one');

        clearstatcache();
        $path = $this->directory . '/buffer';
        $files = glob($path . '/*.trace');
        $this->assertSame(0700, fileperms($path) & 0777);
        $this->assertCount(1, $files);
        $this->assertSame(0600, fileperms($files[0]) & 0777);
        $this->assertSame([], glob($path . '/*.tmp'));
    }

    public function testDiskThatFillsUpLeavesNoPartOfATrace(): void
    {
        $this->useMode('file');
        File::partialMock()->shouldReceive('put')->andReturnUsing(function (string $path): int {
            file_put_contents($path, 'par');

            return 3;
        });

        $response = $this->request('one');

        $this->assertSame('ok', $response->getContent());
        $this->assertSame(0, $this->buffer()->count());
        $this->assertSame([], glob($this->directory . '/buffer/*.tmp'));
        $this->assertCount(1, $this->logs);
    }

    /** Set PERFBASE_TEST_TINY_DIR to a folder on a very small file system. */
    public function testRealFullDisk(): void
    {
        $tiny = getenv('PERFBASE_TEST_TINY_DIR');
        if (!$tiny) {
            $this->markTestSkipped('No small file system given.');
        }

        $this->useMode('file');
        config(['perfbase.sending.file.path' => $tiny . '/buffer']);
        for ($i = 0; $i < 40; $i++) {
            $this->assertSame('ok', $this->request(str_repeat('x', 10000))->getContent());
        }

        $stored = $this->buffer()->count();
        $this->assertGreaterThan(0, $stored);
        $this->assertLessThan(40, $stored);
        $this->assertSame([], glob($tiny . '/buffer/*.tmp'));
        $this->assertCount($stored, $this->waiting());
        $this->assertNotEmpty($this->logs);
        $this->buffer()->clear();
    }

    public function testSyncSendsAsBefore(): void
    {
        $this->useMode('sync');
        $this->runJob('App\\Jobs\\First', 'firstCall');

        $this->assertCount(1, $this->sdkHttp->traces);
        $this->assertSame(0, PendingTrace::query()->count());
    }

    public function testUnknownModeIsReportedOnceAndSendsAtOnce(): void
    {
        $reported = new ReflectionProperty(TraceBuffer::class, 'unknownModeReported');
        if (PHP_VERSION_ID < 80100) {
            $reported->setAccessible(true);
        }
        $reported->setValue(null, false);
        $this->useMode('carrier-pigeon');

        $this->runJob('App\\Jobs\\First', 'firstCall');
        $this->runJob('App\\Jobs\\Second', 'secondCall');

        $this->assertCount(2, $this->sdkHttp->traces);
        $this->assertCount(1, $this->logs, implode("\n", $this->logs));
        $this->assertStringContainsString('sending.mode', $this->logs[0]);
    }

    public function testConfigPublishedBeforeSendingExistedKeepsWorking(): void
    {
        $published = require __DIR__ . '/../config/perfbase.php';
        unset($published['sending']);
        config(['perfbase' => ['enabled' => true, 'api_key' => 'test-key', 'sample_rate' => 1.0] + $published]);
        PerfbaseConfig::clearCache();
        (new PerfbaseServiceProvider($this->app))->register();

        $this->assertSame('sync', config('perfbase.sending.mode'));
        // register() binds the config and the client again; put the test ones back.
        $this->useFakes();

        // And with the key gone altogether, as in an old cached config.
        config(['perfbase.sending' => null]);
        $this->assertNull(TraceBuffer::make());
        $this->runJob('App\\Jobs\\First', 'firstCall');
        $this->assertCount(1, $this->sdkHttp->traces);
    }

    public function testSyncIsScheduledOnlyWhenBuffering(): void
    {
        $this->assertSame(['*/1 * * * *'], $this->scheduled(['perfbase.sending.mode' => 'database']));
        $this->assertSame(['*/5 * * * *'], $this->scheduled([
            'perfbase.sending.mode' => 'file',
            'perfbase.sending.every_minutes' => '5',
        ]));
        $this->assertSame([], $this->scheduled(['perfbase.sending.mode' => 'sync']));
        $this->assertSame([], $this->scheduled(['perfbase.sending.every_minutes' => 0]));
        $this->assertSame([], $this->scheduled(['perfbase.sending.every_minutes' => null]));
    }

    public function testOnlyItsOwnTemporaryFilesAreDeleted(): void
    {
        $this->useMode('file');
        $folder = $this->directory . '/buffer';
        mkdir($folder, 0700, true);
        $uuid = '0b0e7c1a-5d2f-4a6b-9c3d-1e2f3a4b5c6d';
        $foreign = ['something.tmp', "upload-$uuid.tmp", "$uuid.tmp.tmp", 'cafe-1.tmp'];
        $make = function (string $name) use ($folder): void {
            touch("$folder/$name", time() - 7200);
        };

        array_map($make, array_merge($foreign, ["$uuid.tmp"]));
        $this->buffer()->expire(time() - 86400);
        $this->assertSame($this->sorted($foreign), $this->sorted(array_diff((array) scandir($folder), ['.', '..'])));

        $make("$uuid.tmp");
        $this->buffer()->clear();
        $this->assertSame($this->sorted($foreign), $this->sorted(array_diff((array) scandir($folder), ['.', '..'])));
    }

    public function testServersSharingACacheEachCountTheirOwnFolder(): void
    {
        config(['perfbase.sending.max_megabytes' => 1]);
        $this->useMode('file');

        config(['perfbase.sending.file.path' => $this->directory . '/first']);
        $this->buffer()->store(str_repeat('x', 1000000), '1.0.0', 1);
        $this->buffer()->renewCachedBytes();

        config(['perfbase.sending.file.path' => $this->directory . '/second']);
        $this->buffer()->store(str_repeat('y', 100000), '1.0.0', 1);
        $this->assertSame(1, $this->buffer()->count(), 'The other folder must not fill this one.');

        // Servers usually have the same path, so the host name has to tell them apart.
        config(['perfbase.sending.file.path' => $this->directory . '/first']);
        $elsewhere = new class extends FileBuffer {
            protected function host(): string
            {
                return 'another-server';
            }
        };
        // Only the other server's figure is cached when this one stores next.
        Cache::flush();
        $elsewhere->renewCachedBytes();
        $this->buffer()->clear();
        $this->buffer()->store(str_repeat('z', 100000), '1.0.0', 1);
        $this->assertSame(1, $this->buffer()->count(), 'Another server must not fill this one.');
    }

    /**
     * @param array<int|string, string> $names
     * @return array<int, string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    public function testServersSharingACacheDoNotLockEachOtherOutOfTheirFiles(): void
    {
        // The overlap lock is named after the command and lives in the cache, which servers may share.
        $this->assertStringContainsString((string) gethostname(), $this->scheduledCommand('file'));
        $this->assertStringNotContainsString((string) gethostname(), $this->scheduledCommand('database'));

        // The command takes the option that the schedule gives it.
        config(['perfbase.sending.mode' => 'file']);
        $this->assertSame(0, $this->app->make(Kernel::class)->call('perfbase:sync', ['--host' => 'web-1', '--dry-run' => true]));
    }

    private function scheduledCommand(string $mode): string
    {
        $this->scheduled(['perfbase.sending.mode' => $mode]);

        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (strpos((string) $event->command, 'perfbase:sync') !== false) {
                return (string) $event->command;
            }
        }

        $this->fail('perfbase:sync is not scheduled');
    }

    public function testMigrationIsLoadedOnlyForTheDatabaseAndCanBePublished(): void
    {
        $this->assertTrue(Schema::hasTable('perfbase_traces'));

        $this->bootConfig = ['perfbase.sending.mode' => 'file'];
        $this->refreshApplication();
        $this->app['db']->purge();
        $this->assertSame([], array_filter($this->app['migrator']->paths(), function (string $path): bool {
            return strpos($path, dirname(__DIR__) . '/src/../database') === 0;
        }));
        $this->assertNotEmpty(ServiceProvider::pathsToPublish(PerfbaseServiceProvider::class, 'perfbase-migrations'));
    }

    public function testOwnCommandsAreNeverProfiled(): void
    {
        foreach (['perfbase:sync', 'perfbase:clear'] as $command) {
            $lifecycle = new ConsoleTraceLifecycle($command);
            $lifecycle->startProfiling();
            $this->assertSame([], $this->extension->openSpans);
        }
    }

    private function request(string $call): Response
    {
        return (new PerfbaseMiddleware())->handle(Request::create('/orders'), function () use ($call): Response {
            $this->extension->calls[] = $call;

            return new Response('ok');
        });
    }

    private function assertMatchesUuid(string $id): void
    {
        $this->assertSame(1, preg_match('/^[0-9a-f]{8}-([0-9a-f]{4}-){3}[0-9a-f]{12}$/', $id), $id);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<int, string> Cron expressions of the scheduled perfbase:sync
     */
    private function scheduled(array $config): array
    {
        $this->bootConfig = $config;
        $this->refreshApplication();

        $expressions = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (strpos((string) $event->command, 'perfbase:sync') !== false) {
                $this->assertTrue($event->withoutOverlapping);
                $this->assertSame(2, $event->expiresAt);
                $expressions[] = $event->expression;
            }
        }

        return $expressions;
    }
}
