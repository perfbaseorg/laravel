<?php

namespace Tests;

require_once __DIR__ . '/TraceIsolationTest.php';

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\Event;
use Mockery;
use Orchestra\Testbench\TestCase;
use Perfbase\Laravel\Buffer\TraceBuffer;
use Perfbase\Laravel\PerfbaseServiceProvider;
use Perfbase\Laravel\Support\PerfbaseConfig;
use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase as PerfbaseClient;

abstract class BufferTestCase extends TestCase
{
    /** @var array<string, mixed> Extra config set before the app boots. */
    protected array $bootConfig = [];

    protected CollectingExtension $extension;
    protected ScriptedHttpClient $sdkHttp;
    protected string $directory;

    /** @var array<int, string> */
    protected array $logs = [];

    protected function getPackageProviders($app): array
    {
        return [PerfbaseServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $this->directory = $this->directory ?? sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));

        $config = $this->bootConfig + [
            'database.default' => 'buffer',
            'database.connections.buffer' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cache.default' => 'array',
            'perfbase.enabled' => true,
            'perfbase.api_key' => 'test-key',
            'perfbase.sample_rate' => 1.0,
            'perfbase.debug' => false,
            'perfbase.log_errors' => true,
            'perfbase.include.http' => ['*'],
            'perfbase.include.jobs' => ['*'],
            'perfbase.include.artisan' => ['*'],
            'perfbase.exclude.http' => [],
            'perfbase.exclude.jobs' => [],
            // Older Laravel also reports commands run from code, such as the migration below.
            'perfbase.exclude.artisan' => ['migrate'],
            'perfbase.sending.mode' => 'database',
            'perfbase.sending.file.path' => $this->directory . '/buffer',
            'app.version' => '1.0.0',
        ];

        foreach ($config as $key => $value) {
            $app['config']->set($key, $value);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        PerfbaseConfig::clearCache();
        $this->app[Kernel::class]->call('migrate');

        $this->useFakes();

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            // As a log file would hold it: exceptions with their stack trace.
            $line = $event->message;
            foreach ($event->context as $value) {
                $line .= ' ' . ($value instanceof \Throwable ? (string) $value : json_encode($value));
            }
            $this->logs[] = $line;
        });
    }

    protected function useFakes(): void
    {
        $this->extension = new CollectingExtension();
        $this->sdkHttp = new ScriptedHttpClient();
        $sdkConfig = Config::new('test-key', 0, 'https://ingest.test', null, 5);

        $this->app->instance(Config::class, $sdkConfig);
        $this->app->instance(ExtensionInterface::class, $this->extension);
        $this->app->instance(
            PerfbaseClient::class,
            new PerfbaseClient($sdkConfig, $this->extension, new ApiClient($sdkConfig, $this->sdkHttp))
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        self::remove($this->directory);
        parent::tearDown();
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    protected function useMode(string $mode): void
    {
        config(['perfbase.sending.mode' => $mode]);
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = TraceBuffer::make();
        $this->assertNotNull($buffer);

        return $buffer;
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    protected function runJob(string $name, string $call, ?\Throwable $exception = null): void
    {
        $job = Mockery::mock(DatabaseJob::class);
        $job->allows('getJobId')->andReturns($name);
        $job->allows('getQueue')->andReturns('default');
        $job->allows('payload')->andReturns(['displayName' => $name]);

        Event::dispatch(new JobProcessing('database', $job));
        $this->extension->calls[] = $call;
        Event::dispatch($exception === null
            ? new JobProcessed('database', $job)
            : new JobExceptionOccurred('database', $job, $exception));
    }

    /**
     * The request body, read back.
     *
     * @return array<int, array{header: array<string, mixed>, payload: string}>
     */
    public static function parseBatch(string $body): array
    {
        self::assertSame('PBB1', substr($body, 0, 4));
        $offset = 4;
        $next = function () use ($body, &$offset): string {
            $length = unpack('N', substr($body, $offset, 4))[1];
            $part = substr($body, $offset + 4, $length);
            self::assertSame($length, strlen($part));
            $offset += 4 + $length;

            return $part;
        };

        $traces = [];
        while ($offset < strlen($body)) {
            $traces[] = ['header' => json_decode($next(), true), 'payload' => $next()];
        }

        return $traces;
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['sync' => ['sync']] + self::stores();
    }
}
