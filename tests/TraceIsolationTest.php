<?php

namespace Tests;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Mockery;
use Orchestra\Testbench\TestCase;
use Perfbase\Laravel\Middleware\PerfbaseMiddleware;
use Perfbase\Laravel\PerfbaseServiceProvider;
use Perfbase\Laravel\Support\PerfbaseConfig;
use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\Perfbase as PerfbaseClient;
use Perfbase\SDK\SubmitResult;
use RuntimeException;

/** Keeps everything it collects until reset(), as the real extension does. */
class CollectingExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public bool $failNextAttribute = false;

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
    }

    public function stopSpan(string $spanName): void
    {
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        if ($this->failNextAttribute) {
            $this->failNextAttribute = false;
            throw new RuntimeException('Attribute refused');
        }

        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->attributes = [];
    }
}

class ScriptedHttpClient implements HttpClientInterface
{
    /** @var array<int, array{calls: array<int, string>, attributes: array<string, string>}> */
    public array $traces = [];

    /** @var array<int, int|\Throwable> Outcome of each upload in turn; 202 once used up. */
    public array $outcomes = [];

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->traces[] = json_decode($options['body'], true);
        $outcome = array_shift($this->outcomes) ?? 202;

        if ($outcome instanceof \Throwable) {
            throw $outcome;
        }

        return $outcome === 202
            ? SubmitResult::success(202)
            : SubmitResult::retryableFailure($outcome, 'Refused');
    }
}

class TraceIsolationTest extends TestCase
{
    private CollectingExtension $extension;
    private ScriptedHttpClient $http;

    protected function getPackageProviders($app): array
    {
        return [PerfbaseServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('perfbase.enabled', true);
        $app['config']->set('perfbase.api_key', 'test-key');
        $app['config']->set('perfbase.sample_rate', 1.0);
        $app['config']->set('perfbase.debug', false);
        $app['config']->set('perfbase.log_errors', false);
        $app['config']->set('perfbase.include.http', ['*']);
        $app['config']->set('perfbase.include.jobs', ['*']);
        $app['config']->set('perfbase.exclude.http', []);
        $app['config']->set('perfbase.exclude.jobs', []);
        $app['config']->set('app.version', '1.0.0');
    }

    protected function setUp(): void
    {
        parent::setUp();
        PerfbaseConfig::clearCache();

        $this->extension = new CollectingExtension();
        $this->http = new ScriptedHttpClient();

        $config = Config::new('test-key', 0);
        $this->app->instance(
            PerfbaseClient::class,
            new PerfbaseClient($config, $this->extension, new ApiClient($config, $this->http))
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testRefusedUploadDoesNotReachTheNextTrace(): void
    {
        $this->http->outcomes = [429];

        $this->runJob('App\\Jobs\\First', 'firstCall', new RuntimeException('boom'));
        $this->runJob('App\\Jobs\\Second', 'secondCall');

        $this->assertSecondTraceIsClean();
    }

    public function testThrowingUploadDoesNotReachTheNextTrace(): void
    {
        $this->http->outcomes = [new RuntimeException('Network down')];

        $this->runJob('App\\Jobs\\First', 'firstCall', new RuntimeException('boom'));
        $this->assertNothingHeld();
        $this->runJob('App\\Jobs\\Second', 'secondCall');

        $this->assertSecondTraceIsClean();
    }

    public function testFailedAttributeLeavesNothingBehind(): void
    {
        $job = $this->job('App\\Jobs\\First');
        Event::dispatch(new JobProcessing('database', $job));
        $this->extension->calls[] = 'firstCall';
        $this->extension->failNextAttribute = true;
        Event::dispatch(new JobProcessed('database', $job));

        $this->assertNothingHeld();
        $this->runJob('App\\Jobs\\Second', 'secondCall');
        $this->assertSame(['secondCall'], $this->http->traces[0]['calls']);
    }

    public function testSpanThatCannotBeStoppedLeavesNothingBehind(): void
    {
        $job = $this->job('App\\Jobs\\First');
        Event::dispatch(new JobProcessing('database', $job));
        $this->extension->calls[] = 'firstCall';
        // Application code clears the trace, then records something of its own.
        $this->app->make(PerfbaseClient::class)->reset();
        $this->extension->calls[] = 'lateCall';
        Event::dispatch(new JobProcessed('database', $job));

        $this->assertNothingHeld();
    }

    public function testProfileThatFailsToStartLeavesNothingBehind(): void
    {
        // A null version makes recording the default attributes throw.
        config(['app.version' => null]);
        (new PerfbaseMiddleware())->handle(Request::create('/orders'), function (): Response {
            return new Response('ok');
        });
        config(['app.version' => '1.0.0']);

        $this->runJob('App\\Jobs\\Second', 'secondCall');

        $this->assertCount(1, $this->http->traces);
        $this->assertSame('jobs', $this->http->traces[0]['attributes']['source']);
    }

    public function testJobExceptionRecordsTheClassOnly(): void
    {
        $this->runJob('App\\Jobs\\Failing', 'call', $this->personalException());

        $this->assertNoPersonalData();
    }

    public function testRequestExceptionRecordsTheClassOnly(): void
    {
        try {
            (new PerfbaseMiddleware())->handle(Request::create('/orders'), function (): Response {
                throw $this->personalException();
            });
            $this->fail('The application exception must be rethrown.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('markerA1', $e->getMessage());
        }

        $this->assertNoPersonalData();
    }

    public function testSyncJobInsideARequestDoesNotClearTheRequestTrace(): void
    {
        (new PerfbaseMiddleware())->handle(Request::create('/orders'), function (): Response {
            $this->extension->calls[] = 'beforeJob';
            $this->runJob('App\\Jobs\\Inner', 'jobCall', null, 'sync');
            $this->extension->calls[] = 'afterJob';

            return new Response('ok');
        });

        $this->assertCount(1, $this->http->traces);
        $this->assertSame(['beforeJob', 'jobCall', 'afterJob'], $this->http->traces[0]['calls']);
        $this->assertSame('http', $this->http->traces[0]['attributes']['source']);
        $this->assertArrayNotHasKey('queue', $this->http->traces[0]['attributes']);
        $this->assertNothingHeld();
    }

    public function testSyncJobInsideASyncJobStillFinishesTheOuterJob(): void
    {
        // Sync jobs all report an empty job ID.
        $outer = $this->job('App\\Jobs\\Outer', '');
        Event::dispatch(new JobProcessing('sync', $outer));
        $this->extension->calls[] = 'outerCall';
        $this->runJob('App\\Jobs\\Inner', 'innerCall', null, 'sync', '');
        Event::dispatch(new JobProcessed('sync', $outer));

        $this->assertCount(1, $this->http->traces);
        $this->assertSame(['outerCall', 'innerCall'], $this->http->traces[0]['calls']);
        $this->assertSame('App\\Jobs\\Outer', $this->http->traces[0]['attributes']['action']);
        $this->assertNothingHeld();
    }

    public function testLifecycleThatNeverStoppedInsideARequestIsCleared(): void
    {
        (new PerfbaseMiddleware())->handle(Request::create('/orders'), function (): Response {
            Event::dispatch(new JobProcessing('sync', $this->job('App\\Jobs\\Lost')));

            return new Response('ok');
        });

        $this->runJob('App\\Jobs\\Second', 'secondCall');

        $this->assertCount(2, $this->http->traces);
        $this->assertSame(['secondCall'], $this->http->traces[1]['calls']);
    }

    private function runJob(
        string $name,
        string $call,
        ?\Throwable $exception = null,
        string $connection = 'database',
        ?string $id = null
    ): void {
        $job = $this->job($name, $id);
        Event::dispatch(new JobProcessing($connection, $job));
        $this->extension->calls[] = $call;
        Event::dispatch($exception === null
            ? new JobProcessed($connection, $job)
            : new JobExceptionOccurred($connection, $job, $exception));
    }

    private function job(string $name, ?string $id = null): Job
    {
        $job = Mockery::mock(Job::class);
        $job->allows('getJobId')->andReturns($id ?? $name);
        $job->allows('getQueue')->andReturns('default');
        $job->allows('payload')->andReturns(['displayName' => $name]);

        return $job;
    }

    private function personalException(): RuntimeException
    {
        return new RuntimeException('No account for markerA1@example.test, token tok_markerB2abc');
    }

    private function assertSecondTraceIsClean(): void
    {
        $this->assertCount(2, $this->http->traces);
        $second = $this->http->traces[1];
        $this->assertSame(['secondCall'], $second['calls']);
        $this->assertSame('App\\Jobs\\Second', $second['attributes']['action']);
        $this->assertArrayNotHasKey('exception', $second['attributes']);
        $this->assertNothingHeld();
    }

    private function assertNoPersonalData(): void
    {
        $this->assertCount(1, $this->http->traces);
        $attributes = $this->http->traces[0]['attributes'];

        foreach ($attributes as $value) {
            $this->assertStringNotContainsString('markerA1', $value);
            $this->assertStringNotContainsString('markerB2', $value);
        }

        $this->assertSame(RuntimeException::class, $attributes['exception']);
    }

    private function assertNothingHeld(): void
    {
        $this->assertSame([], $this->extension->calls);
        $this->assertSame([], $this->extension->attributes);
    }
}
