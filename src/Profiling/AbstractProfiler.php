<?php

namespace Perfbase\Laravel\Profiling;

use Illuminate\Contracts\Container\BindingResolutionException;
use Perfbase\Laravel\Buffer\TraceBuffer;
use Perfbase\Laravel\Support\PerfbaseErrorHandling;
use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\SDK\Exception\PerfbaseExtensionException;
use Perfbase\SDK\Exception\PerfbaseInvalidSpanException;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\Laravel\Support\PackageVersion;
use Perfbase\SDK\Perfbase as PerfbaseClient;
use RuntimeException;
use Throwable;

abstract class AbstractProfiler
{
    use PerfbaseErrorHandling;

    /** @var PerfbaseClient */
    protected PerfbaseClient $perfbase;

    /** @var array<string, string> */
    protected array $attributes = [];

    /** @var string */
    protected string $spanName;

    private bool $started = false;

    /**
     * The lifecycles currently profiling in this process, keyed by span name,
     * in the order they started.
     *
     * Lifecycles of the same kind share one span name ("artisan", "queue"),
     * so a nested one (Artisan::call() inside a command, a sync job inside a
     * job) must not touch the span its parent already owns. A nested one of
     * another kind (a sync job inside a request) runs its own span, but only
     * the outermost lifecycle submits and clears the trace.
     * @var array<string, self>
     */
    private static array $activeSpans = [];

    /** @var array<int, string>|null The traces of capture() while it runs. */
    private static ?array $captured = null;

    /** @var array<string, string> Hostname => resolved IP ('' when unresolvable), per process. */
    private static array $resolvedHostIps = [];

    /**
     * @throws BindingResolutionException
     */
    public function __construct(string $spanName)
    {
        $this->spanName = $spanName;
        $this->perfbase = $this->getPerfbaseClient();
    }

    /**
     * Get the Perfbase client instance
     *
     * @return PerfbaseClient
     * @throws BindingResolutionException
     */
    private function getPerfbaseClient(): PerfbaseClient
    {
        $client = app()->make(PerfbaseClient::class);

        if (!$client instanceof PerfbaseClient) {
            throw new RuntimeException('Perfbase client is not properly configured.');
        }

        return $client;
    }

    /**
     * Start profiling with the given context
     *
     * @throws PerfbaseExtensionException
     * @throws PerfbaseInvalidSpanException
     * @throws PerfbaseException
     */
    public function startProfiling(): void
    {
        // Check if profiling should occur
        if ((self::$captured === null && !$this->passesSampleRateCheck()) || !$this->shouldProfile()) {
            return;
        }

        if (self::isSpanOwned($this->spanName, $this->perfbase)) {
            return;
        }

        // Drop a stale entry first, so that the new one goes to the end.
        unset(self::$activeSpans[$this->spanName]);
        self::$activeSpans[$this->spanName] = $this;
        $this->started = true;

        try {
            $this->perfbase->startTraceSpan($this->spanName);
            $this->setDefaultAttributes();
        } catch (Throwable $e) {
            $this->discardProfiling();

            throw $e;
        }
    }

    /**
     * Stop profiling and submit the trace.
     *
     * The outermost lifecycle always leaves the extension empty, whether or
     * not the trace could be sent. A nested one stops its own span only, and
     * its calls are sent with the outer trace.
     *
     * On submission failure, the error is logged but not re-thrown
     * so profiling never disrupts the application.
     *
     * @throws PerfbaseException
     */
    public function stopProfiling(): void
    {
        if (!$this->started) {
            return;
        }

        // An outer lifecycle has already finished and cleared this one.
        if ((self::$activeSpans[$this->spanName] ?? null) !== $this) {
            $this->started = false;
            return;
        }

        if ($this->isNested()) {
            try {
                $this->perfbase->stopTraceSpan($this->spanName);
            } finally {
                $this->started = false;
                unset(self::$activeSpans[$this->spanName]);
            }

            return;
        }

        try {
            $this->finishProfiling();
        } finally {
            $this->discardProfiling();
        }
    }

    private function finishProfiling(): void
    {
        foreach ($this->attributes as $key => $value) {
            $this->perfbase->setAttribute($key, $value);
        }

        if (!$this->perfbase->stopTraceSpan($this->spanName) || !$this->shouldSubmitTrace()) {
            return;
        }

        if (self::$captured !== null) {
            self::$captured[] = $this->takeTrace()['payload'];
            return;
        }

        $buffer = TraceBuffer::make();
        if ($buffer !== null) {
            $trace = $this->takeTrace();
            $buffer->store($trace['payload'], $trace['version'], $trace['wire']);
            return;
        }

        $result = $this->perfbase->submitTrace();

        if (!$result->isSuccess()) {
            $this->handleProfilingError(
                new PerfbaseException(sprintf(
                    'Trace submission failed (%s): %s',
                    $result->getStatus(),
                    $result->getMessage()
                )),
                'submit'
            );
        }
    }

    /**
     * Run something and return its traces instead of sending them. Nothing is
     * left out by the sample rate.
     *
     * @internal
     * @return array<int, string>
     */
    public static function capture(callable $run): array
    {
        self::$captured = [];

        try {
            $run();

            return self::$captured ?? [];
        } finally {
            self::$captured = null;
        }
    }

    /**
     * Take the finished trace from the extension.
     *
     * @return array{payload: string, version: string, wire: int}
     */
    private function takeTrace(): array
    {
        /** @var ExtensionInterface $extension */
        $extension = app()->bound(ExtensionInterface::class)
            ? app(ExtensionInterface::class)
            : new PerfbaseExtension();

        try {
            // As submitTrace() does, so that both ways record the same.
            $this->perfbase->setAttribute('feature_flags', (string) $extension->getFlags());
            $payload = $this->perfbase->getTraceData();
            $version = $extension->getVersion();
            $wireVersion = $extension->getWireVersion();
        } finally {
            $this->perfbase->reset();
        }

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new PerfbaseException('Extension returned no usable trace');
        }

        return ['payload' => $payload, 'version' => $version, 'wire' => $wireVersion];
    }

    /**
     * Whether a lifecycle that started before this one, on the same client,
     * is still profiling.
     */
    private function isNested(): bool
    {
        foreach (self::$activeSpans as $lifecycle) {
            if ($lifecycle === $this) {
                return false;
            }

            if ($lifecycle->perfbase === $this->perfbase) {
                return true;
            }
        }

        return false;
    }

    /**
     * Give up this lifecycle. Unless it is nested, also clear the trace and
     * every lifecycle left inside it (one whose stop event never fired).
     */
    private function discardProfiling(): void
    {
        $nested = $this->isNested();
        $this->started = false;

        if ($nested) {
            unset(self::$activeSpans[$this->spanName]);
            return;
        }

        foreach (self::$activeSpans as $spanName => $lifecycle) {
            if ($lifecycle->perfbase === $this->perfbase) {
                unset(self::$activeSpans[$spanName]);
            }
        }

        $this->perfbase->reset();
    }

    private static function isSpanOwned(string $spanName, PerfbaseClient $client): bool
    {
        return isset(self::$activeSpans[$spanName]) && self::$activeSpans[$spanName]->perfbase === $client;
    }

    /**
     * The lifecycles profiling right now, in the order they started.
     *
     * @internal
     * @return array<int, self>
     */
    public static function activeProfiles(): array
    {
        return array_values(self::$activeSpans);
    }

    /**
     * Stop, without sending, every profile that is active now but is not in
     * $earlier. The trace is cleared unless an earlier profile still owns it.
     *
     * @internal
     * @param array<int, self> $earlier
     * @return array<int, self> The dropped lifecycles
     */
    public static function dropProfilesNotIn(array $earlier): array
    {
        $dropped = [];

        // Innermost first, so that each one still sees what surrounds it.
        foreach (array_reverse(self::activeProfiles()) as $lifecycle) {
            if (in_array($lifecycle, $earlier, true)) {
                continue;
            }

            // An outer one in this list may already have cleared it.
            if ((self::$activeSpans[$lifecycle->spanName] ?? null) !== $lifecycle) {
                continue;
            }

            try {
                $lifecycle->perfbase->stopTraceSpan($lifecycle->spanName);
            } finally {
                $lifecycle->discardProfiling();
                $dropped[] = $lifecycle;
            }
        }

        return $dropped;
    }

    /**
     * Set an attribute for the current trace
     */
    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * Set multiple attributes at once
     *
     * @param array<string, string> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }
    }

    /**
     * Set default attributes that should be included in every trace.
     * Subclasses should call parent and add context-specific attributes.
     */
    protected function setDefaultAttributes(): void
    {
        $environment = config('app.env', '');
        $appVersion = config('app.version', '');
        $hostname = gethostname() ?: '';
        $phpVersion = phpversion() ?: '';

        $this->setAttributes([
            'hostname' => $hostname,
            'user_ip' => $this->resolveServerIp($hostname),
            'environment' => $environment,
            'app_version' => $appVersion,
            'php_version' => $phpVersion,
            'perfbase.package' => 'laravel',
            'perfbase.version' => PackageVersion::current(),
        ]);
    }

    private function resolveServerIp(string $hostname): string
    {
        $serverAddr = $_SERVER['SERVER_ADDR'] ?? null;
        if (is_string($serverAddr) && filter_var($serverAddr, FILTER_VALIDATE_IP) !== false) {
            return $serverAddr;
        }

        if ($hostname === '') {
            return '';
        }

        // CLI (console, queue workers) never has SERVER_ADDR, and
        // gethostbyname() is a blocking resolver call. Resolve once per
        // process and hostname rather than at the start of every job.
        if (!array_key_exists($hostname, self::$resolvedHostIps)) {
            $resolvedIp = gethostbyname($hostname);
            self::$resolvedHostIps[$hostname] = $resolvedIp !== $hostname && filter_var($resolvedIp, FILTER_VALIDATE_IP) !== false
                ? $resolvedIp
                : '';
        }

        return self::$resolvedHostIps[$hostname];
    }

    /**
     * Check if the sample rate is met for the current trace
     */
    protected function passesSampleRateCheck(): bool
    {
        // Grab the sample rate from the configuration
        $sampleRate = config('perfbase.sample_rate');

        // Check if the sample rate is a valid decimal between 0.0 and 1.0
        if (!is_numeric($sampleRate) || $sampleRate < 0 || $sampleRate > 1) {
            throw new RuntimeException('Configured perfbase `sample_rate` must be a decimal between 0.0 and 1.0.');
        }

        $sampleRate = (float) $sampleRate;

        // Short-circuit the bounds: mt_rand() can return 0 (and exactly
        // mt_getrandmax()), so a plain comparison would occasionally sample
        // a request at a rate of 0.0, or skip one at 1.0.
        if ($sampleRate <= 0.0) {
            return false;
        }

        if ($sampleRate >= 1.0) {
            return true;
        }

        // Random decimal in [0.0, 1.0]; sample when it falls below the rate.
        return (mt_rand() / mt_getrandmax()) < $sampleRate;
    }

    /**
     * Set exception information for the current trace.
     *
     * Only the class name is recorded: a message can hold personal data.
     */
    public function setException(Throwable $exception): void
    {
        // An anonymous class name carries a file path after a null byte.
        $this->setAttribute('exception', explode("\0", get_class($exception))[0]);
    }

    /**
     * Set exit code for the current trace
     *
     * @param int $code
     */
    public function setExitCode(int $code): void
    {
        $this->setAttribute('exit_code', (string)$code);
    }

    /**
     * Determine if the current context should be profiled
     *
     * @return bool
     */
    abstract protected function shouldProfile(): bool;

    /**
     * Determine if the current trace should be submitted after it stops.
     */
    protected function shouldSubmitTrace(): bool
    {
        return true;
    }
}
