<?php

namespace Perfbase\Laravel;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\Job as WorkerJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Perfbase\Laravel\Buffer\TraceBuffer;
use Perfbase\Laravel\Commands\PerfbaseClearCommand;
use Perfbase\Laravel\Commands\PerfbaseShowCommand;
use Perfbase\Laravel\Commands\PerfbaseSyncCommand;
use Perfbase\Laravel\Lifecycle\ConsoleTraceLifecycle;
use Perfbase\Laravel\Lifecycle\QueueTraceLifecycle;
use Perfbase\Laravel\Profiling\AbstractProfiler;
use Perfbase\Laravel\Support\PerfbaseConfig;
use Perfbase\Laravel\Support\PerfbaseErrorHandling;
use Perfbase\SDK\Config;
use Perfbase\SDK\Config as SdkConfig;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\Perfbase as PerfbaseClient;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\FeatureFlags;

class PerfbaseServiceProvider extends ServiceProvider
{
    use PerfbaseErrorHandling;

    /**
     * Active profiler instances keyed by span ID.
     * @var array<string, AbstractProfiler>
     */
    private array $spans = [];

    /**
     * Queue job span IDs keyed by job ID.
     * @var array<string, string>
     */
    private array $queueSpanIds = [];

    /**
     * Console command span IDs keyed by command name.
     * @var array<string, string>
     */
    private array $consoleSpanIds = [];

    /**
     * Running queue jobs, outermost first, each with the profiles that were
     * already active when it started.
     * @var array<int, array{job: string, earlier: array<int, AbstractProfiler>}>
     */
    private array $jobFrames = [];

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/perfbase.php' => config_path('perfbase.php'),
            ], 'perfbase-config');
            $this->publishes([
                __DIR__ . '/../database/migrations' => database_path('migrations'),
            ], 'perfbase-migrations');
        }

        $this->registerBuffering();

        if (PerfbaseConfig::enabled()) {
            $this->registerEventListeners();
        }
    }

    private function registerBuffering(): void
    {
        $this->commands([PerfbaseSyncCommand::class, PerfbaseClearCommand::class, PerfbaseShowCommand::class]);

        $mode = TraceBuffer::mode();

        if ($mode === 'database') {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        }

        $minutes = (int) config('perfbase.sending.every_minutes', 1);

        if ($mode !== 'sync' && $minutes > 0) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($mode, $minutes): void {
                // The lock of a killed run must not stop sending for a day.
                // Each server has its own files, so its own lock even when the cache is shared.
                $schedule->command('perfbase:sync', $mode === 'file' ? ['--host' => (string) gethostname()] : [])
                    ->cron($minutes < 60 ? "*/$minutes * * * *" : '0 * * * *')
                    ->withoutOverlapping(2);
            });
        }
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/perfbase.php', 'perfbase');

        $this->app->bind(Config::class, function (Application $app) {
            /** @var array<string, mixed> $config */
            $config = $app['config'];

            // Values sourced from env() arrive as strings (or '' for an empty
            // variable); the SDK's Config is strict about types, so normalise.
            return Config::fromArray([
                'api_key' => self::stringOrNull($config['perfbase.api_key']),
                'api_url' => self::stringOrNull($config['perfbase.api_url']) ?? 'https://ingress.perfbase.cloud',
                'flags' => self::intOrDefault($config['perfbase.flags'], FeatureFlags::DefaultFlags),
                'proxy' => self::stringOrNull($config['perfbase.proxy']),
                'timeout' => self::intOrDefault($config['perfbase.timeout'], 5),
            ]);
        });

        $this->app->singleton(Perfbase::class, function (Application $app) {
            /** @var SdkConfig $config */
            $config = $app->make(SdkConfig::class);

            $extension = $app->bound(ExtensionInterface::class)
                ? $app->make(ExtensionInterface::class)
                : null;

            return new PerfbaseClient($config, $extension);
        });
    }

    /**
     * @param mixed $value
     */
    private static function stringOrNull($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param mixed $value
     */
    private static function intOrDefault($value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
            return (int) $value;
        }

        return $default;
    }

    private function registerEventListeners(): void
    {
        // Before the queue lifecycle starts, so that it counts as the job's own.
        Event::listen(JobProcessing::class, function (JobProcessing $event) {
            try {
                $this->openJobFrame($event->job);
            } catch (\Throwable $e) {
                $this->handleProfilingError($e, 'job_start');
            }
        });

        // Queue: JobProcessing → start, JobProcessed/JobExceptionOccurred → stop
        $this->registerEventPair(
            JobProcessing::class,
            JobProcessed::class,
            JobExceptionOccurred::class,
            fn($event) => $this->createQueueLifecycle($event)
        );

        // Console: CommandStarting → start, CommandFinished → stop
        $this->registerEventPair(
            CommandStarting::class,
            CommandFinished::class,
            null,
            fn($event) => $this->createConsoleLifecycle($event)
        );

        // After the queue lifecycle has stopped, drop what the job left open.
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], function ($event) {
            try {
                $this->closeJobFrame($event->job);
            } catch (\Throwable $e) {
                $this->handleProfilingError($e, 'job_end');
            }
        });
    }

    private function openJobFrame(Job $job): void
    {
        // A worker only picks up a new job once the last one is over, so
        // anything still open from it lost its end event. A sync job runs
        // inside the current work and leaves it alone.
        if ($job instanceof WorkerJob && !$job instanceof SyncJob && $this->jobFrames !== []) {
            $earlier = $this->jobFrames[0]['earlier'];
            $this->jobFrames = [];
            $this->dropProfiles($earlier);
        }

        $this->jobFrames[] = [
            'job' => $this->queueJobKey($job),
            'earlier' => AbstractProfiler::activeProfiles(),
        ];
    }

    /**
     * A command that throws may never report that it finished (older Laravel),
     * so a profile that began during a job ends with the job.
     */
    private function closeJobFrame(Job $job): void
    {
        $key = $this->queueJobKey($job);

        for ($i = count($this->jobFrames) - 1; $i >= 0; $i--) {
            if ($this->jobFrames[$i]['job'] === $key) {
                $earlier = $this->jobFrames[$i]['earlier'];
                $this->jobFrames = array_slice($this->jobFrames, 0, $i);
                $this->dropProfiles($earlier);
                return;
            }
        }
    }

    /** @param array<int, AbstractProfiler> $earlier */
    private function dropProfiles(array $earlier): void
    {
        foreach (AbstractProfiler::dropProfilesNotIn($earlier) as $lifecycle) {
            $spanId = array_search($lifecycle, $this->spans, true);

            if ($spanId !== false) {
                unset($this->spans[$spanId]);
            }
        }
    }

    private function registerEventPair(
        string $startEvent,
        string $stopEvent,
        ?string $errorEvent,
        callable $lifecycleFactory
    ): void {
        Event::listen($startEvent, function ($event) use ($lifecycleFactory) {
            try {
                $spanId = uniqid('span_', true);
                $lifecycle = $lifecycleFactory($event);

                if ($lifecycle) {
                    $this->spans[$spanId] = $lifecycle;
                    $this->storeSpanId($event, $spanId);
                    $lifecycle->startProfiling();
                }
            } catch (\Throwable $e) {
                $this->handleProfilingError($e, 'event_start');
            }
        });

        Event::listen($stopEvent, function ($event) {
            try {
                $spanId = $this->getSpanId($event);
                if ($spanId && isset($this->spans[$spanId])) {
                    $this->finishSpan($event, $spanId);
                }
            } catch (\Throwable $e) {
                $this->handleProfilingError($e, 'event_stop');
            }
        });

        if ($errorEvent) {
            Event::listen($errorEvent, function ($event) {
                try {
                    $spanId = $this->getSpanId($event);
                    if ($spanId && isset($this->spans[$spanId])) {
                        $this->finishSpan($event, $spanId);
                    }
                } catch (\Throwable $e) {
                    $this->handleProfilingError($e, 'event_error');
                }
            });
        }
    }

    /** @param JobProcessed|JobExceptionOccurred|CommandFinished $event */
    private function finishSpan(object $event, string $spanId): void
    {
        $lifecycle = $this->spans[$spanId];
        unset($this->spans[$spanId]);

        try {
            $this->handleEventData($event, $lifecycle);
        } finally {
            $lifecycle->stopProfiling();
        }
    }

    private function createQueueLifecycle(JobProcessing $event): QueueTraceLifecycle
    {
        $jobName = $this->getJobDisplayName($event->job);

        return new QueueTraceLifecycle(
            $jobName,
            $event->job->getQueue(),
            $event->connectionName
        );
    }

    private function createConsoleLifecycle(CommandStarting $event): ?ConsoleTraceLifecycle
    {
        if (!$event->command) {
            return null;
        }

        return new ConsoleTraceLifecycle($event->command);
    }

    private function queueJobKey(Job $job): string
    {
        // Sync jobs all have an empty ID, so a job run inside another would
        // take over its parent's entry.
        return (string) ($job->getJobId() ?: spl_object_hash($job));
    }

    /** @param JobProcessing|CommandStarting $event */
    private function storeSpanId(object $event, string $spanId): void
    {
        if ($event instanceof JobProcessing) {
            $this->queueSpanIds[$this->queueJobKey($event->job)] = $spanId;
        } elseif ($event instanceof CommandStarting && $event->command) {
            $this->consoleSpanIds[$event->command] = $spanId;
        }
    }

    /** @param JobProcessed|JobExceptionOccurred|CommandFinished $event */
    private function getSpanId(object $event): ?string
    {
        if ($event instanceof JobProcessed || $event instanceof JobExceptionOccurred) {
            $jobId = $this->queueJobKey($event->job);
            $spanId = $this->queueSpanIds[$jobId] ?? null;
            unset($this->queueSpanIds[$jobId]);
            return $spanId;
        }

        if ($event instanceof CommandFinished && $event->command) {
            $spanId = $this->consoleSpanIds[$event->command] ?? null;
            unset($this->consoleSpanIds[$event->command]);
            return $spanId;
        }

        return null;
    }

    /** @param JobProcessed|JobExceptionOccurred|CommandFinished $event */
    private function handleEventData(object $event, AbstractProfiler $lifecycle): void
    {
        if ($event instanceof JobExceptionOccurred) {
            $lifecycle->setException($event->exception);
        } elseif ($event instanceof CommandFinished) {
            $lifecycle->setExitCode($event->exitCode);
        }
    }

    private function getJobDisplayName(Job $job): string
    {
        $payload = $job->payload();

        if (isset($payload['displayName'])) {
            return $payload['displayName'];
        }

        if (isset($payload['data']['commandName'])) {
            return $payload['data']['commandName'];
        }

        if (isset($payload['data']['command'])) {
            $command = $payload['data']['command'];
            // Read the class name from the serialized object header instead of
            // unserialize(): that would run __wakeup() and restore
            // SerializesModels relations (database queries) just for a label.
            if (is_string($command) && preg_match('/^O:\d+:"([^"]+)"/', $command, $matches) === 1) {
                return $matches[1];
            }
        }

        if (isset($payload['job'])) {
            return $payload['job'];
        }

        return 'unknown';
    }
}
