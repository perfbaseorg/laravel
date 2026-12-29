<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for Laravel</h3>
<p align="center">
  Laravel integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/laravel"><img src="https://img.shields.io/packagist/v/perfbase/laravel" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/laravel/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/laravel" alt="License"></a>
  <a href="https://github.com/perfbaseorg/laravel/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/laravel/ci.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-7.4%2B-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/laravel-8.x--13.x-blue" alt="Laravel Version">
</p>

This package is a thin adapter over [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk). It wires Laravel request, Artisan command, and queue job lifecycles into the SDK and leaves trace transport, submission, and extension handling to the shared SDK.

## What it profiles

- HTTP requests when the Perfbase middleware is installed
- Artisan commands through Laravel console events
- Queue jobs through Laravel queue events
- Manual custom spans through the `Perfbase` facade or injected SDK client

## Requirements

- PHP `7.4` to `8.6`
- Laravel `8.x`, `9.x`, `10.x`, `11.x`, `12.x`, or `13.x`
- `ext-json`
- `ext-zlib`
- `ext-perfbase`

## Installation

Install the package from Packagist:

```bash
composer require perfbase/laravel:^1.0
```

Install the native Perfbase extension if it is not already available:

```bash
bash -c "$(curl -fsSL https://cdn.perfbase.com/install.sh)"
```

Restart PHP-FPM, Octane workers, Horizon workers, or your web server after installing the extension.

Publish the config file:

```bash
php artisan vendor:publish --tag="perfbase-config"
```

Add the minimum environment variables:

```env
PERFBASE_ENABLED=true
PERFBASE_API_KEY=your_api_key_here
PERFBASE_SAMPLE_RATE=0.1
```

### HTTP middleware

HTTP profiling is enabled only when the middleware is present.

For Laravel 8 to 10, add it to `app/Http/Kernel.php`:

```php
protected $middleware = [
    // ...
    \Perfbase\Laravel\Middleware\PerfbaseMiddleware::class,
];
```

Or attach it to a middleware group:

```php
protected $middlewareGroups = [
    'web' => [
        // ...
        \Perfbase\Laravel\Middleware\PerfbaseMiddleware::class,
    ],
];
```

For Laravel 11+, register it in `bootstrap/app.php`:

```php
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Perfbase\Laravel\Middleware\PerfbaseMiddleware;

return Application::configure(dirname(__DIR__))
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(PerfbaseMiddleware::class);
    })
    ->create();
```

Artisan command and job profiling do not need middleware. They are wired through the package service provider.

## Configuration

Published config lives at `config/perfbase.php`.

```php
return [
    'enabled' => env('PERFBASE_ENABLED', false),
    'debug' => env('PERFBASE_DEBUG', false),
    'log_errors' => env('PERFBASE_LOG_ERRORS', true),
    'api_key' => env('PERFBASE_API_KEY'),
    'sample_rate' => env('PERFBASE_SAMPLE_RATE', 0.1),
    'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
    'timeout' => env('PERFBASE_TIMEOUT', 5),
    'proxy' => env('PERFBASE_PROXY'),
    'flags' => env('PERFBASE_FLAGS', \Perfbase\SDK\FeatureFlags::DefaultFlags),
    'include' => [
        'http' => ['.*'],
        'artisan' => ['.*'],
        'jobs' => ['.*'],
    ],
    'exclude' => [
        'http' => [],
        'artisan' => [
            'queue:work', 'queue:listen', 'horizon', 'horizon:*', 'schedule:work',
            'octane:*', 'reverb:start', 'pulse:check', 'pulse:work',
        ],
        'jobs' => [],
    ],
];
```

### Environment variables

| Variable | Default | Purpose |
| --- | --- | --- |
| `PERFBASE_ENABLED` | `false` | Global on/off switch |
| `PERFBASE_API_KEY` | `null` | Perfbase API key |
| `PERFBASE_SAMPLE_RATE` | `0.1` | Sampling rate from `0.0` to `1.0` |
| `PERFBASE_DEBUG` | `false` | Re-throw profiling exceptions |
| `PERFBASE_LOG_ERRORS` | `true` | Log profiling failures when debug is off |
| `PERFBASE_TIMEOUT` | `5` | Trace submission timeout in seconds |
| `PERFBASE_PROXY` | `null` | Optional outbound proxy |
| `PERFBASE_SENDING` | `sync` | `sync`, `database` or `file`, see [Sending](#sending) |
| `PERFBASE_SENDING_EVERY` | `1` | Minutes between `perfbase:sync` runs; `0` to schedule it yourself |
| `PERFBASE_BUFFER_MAX_MB` | `100` | Largest buffer |
| `PERFBASE_BUFFER_MAX_HOURS` | `24` | Oldest trace that is still sent |
| `PERFBASE_BUFFER_CONNECTION` | default connection | Database connection for `database` |
| `PERFBASE_FLAGS` | `FeatureFlags::DefaultFlags` | Perfbase extension feature flags |

`profile_http_status_codes` is configured in `config/perfbase.php`. The default `[...range(200, 299), ...range(500, 599)]` submits successful responses and server errors, while dropping common noisy client responses such as `404`. Add codes such as `404` if you want to keep them.

### Feature flags

```php
use Perfbase\SDK\FeatureFlags;

'flags' => FeatureFlags::DefaultFlags;
'flags' => FeatureFlags::AllFlags;
'flags' => FeatureFlags::TrackCpuTime | FeatureFlags::TrackPdo;
```

- `DefaultFlags` (the default): everything except `TrackCpuTime`, `TrackMemoryAllocation`, and `TrackProcessList`, the list of programs running on the server.
- `AllFlags` (`0`): the extension's default set, i.e. everything except the opt-in `UsePreciseClock`, `TrackCpuTime`, and `TrackProcessList`.
- A mask of only opt-in flags (`UsePreciseClock`, `TrackCpuTime`, `TrackProcessList`) adds them to the extension's default set; any other mask enables exactly the flags named.

Available flags: `UsePreciseClock`, `TrackCpuTime`, `TrackMemoryAllocation`, `TrackExceptions`, `TrackFileCompilation`, `TrackPdo`, `TrackMongodb`, `TrackElasticsearch`, `TrackCaches`, `TrackHttp`, `TrackMail`, `TrackFileOperations`, `TrackProc`, `TrackProcessList`, `TrackErrors`, `TrackMagicMethods`, `TrackOpcache`, `TrackStreams` (PHP 8.6+), `TrackHost` (a description of the server). See the [PHP SDK README](https://github.com/perfbaseorg/php-sdk#available-feature-flags) for what each one records.

`PERFBASE_FLAGS` in `.env` takes the integer value of the mask.

### Include and exclude filters

Filters are split by context: `http`, `artisan`, and `jobs`.

```php
'include' => [
    'http' => ['GET /api/*', 'POST /checkout', 'admin.users.*'],
    'artisan' => ['migrate*', 'app:*'],
    'jobs' => ['App\\Jobs\\Important*'],
],

'exclude' => [
    'http' => [
        '/up',
        '/sanctum/csrf-cookie',
        '/telescope',
        '/telescope/*',
        '/horizon',
        '/horizon/*',
        '/pulse',
        '/pulse/*',
        '/livewire',
        '/livewire/*',
        '/_ignition',
        '/_ignition/*',
        'OPTIONS *',
        'GET /health*',
    ],
    'artisan' => ['queue:work', 'horizon:*'],
    'jobs' => ['App\\Jobs\\NoisyDebugJob'],
],
```

Supported filter styles:

- Wildcards like `GET /api/*`
- Route names like `admin.users.*`
- Regex patterns like `/^POST \/checkout/`
- Command patterns like `queue:*`
- Job class patterns like `App\\Jobs\\*`
- Controller or action strings matched through Laravel's string matcher

The published config excludes common Laravel framework-noise routes by default: `/up`, `/sanctum/csrf-cookie`, `telescope/*`, `horizon/*`, `pulse/*`, `livewire/*`, `/_ignition/*`, and all `OPTIONS` requests. Remove any of those entries from `exclude.http` if you want to profile them.

## Sending

| `PERFBASE_SENDING` | What happens | Choose it when |
| --- | --- | --- |
| `sync` (default) | Each trace is sent when its request, command or job ends | You want no setup and can spare the upload time |
| `database` | The trace is saved as one row; `php artisan perfbase:sync` sends rows in bulk | Requests should wait for one database insert, not for an upload, or you have several servers |
| `file` | The trace is saved as one file in `storage/perfbase`; `php artisan perfbase:sync` sends them | Requests should wait for one local file write only, and you want no database writes |

For `database`, run `php artisan migrate` after setting the mode. To change the migration first, publish it:

```bash
php artisan vendor:publish --tag="perfbase-migrations"
```

The package adds `perfbase:sync` to Laravel's scheduler every minute, so your usual `schedule:run` cron entry is enough. To run it on your own terms, set `PERFBASE_SENDING_EVERY=0` and add it yourself:

```php
// routes/console.php (Laravel 11+), or app/Console/Kernel.php as $schedule->command(...)
Schedule::command('perfbase:sync')->everyFiveMinutes()->withoutOverlapping(2);
```

- `php artisan perfbase:sync --dry-run` shows how much is waiting.
- `php artisan perfbase:clear` deletes what is waiting. It asks first; `--force` does not.
- `php artisan perfbase:show` prints the newest waiting trace. See [Show what is sent](#show-what-is-sent).
- With `file`, only the owner can read the folder, so run the scheduler as the same user as your app. Each server has its own folder and needs its own scheduler.
- With `database`, a connection of its own (`PERFBASE_BUFFER_CONNECTION`) keeps traces out of your app's transactions.

### Limits

- Buffer full (100 MB): new traces are dropped, with at most one log line per hour. The size is checked about every 10 seconds, so it can run slightly over.
- Trace older than 24 hours: deleted unsent, and the number is logged.
- Ingest unreachable, key refused or monthly limit reached: everything waits for the next run.
- A trace the ingest will never accept (too large or malformed): deleted and logged.
- One upload may take 60 seconds; `PERFBASE_TIMEOUT` only limits how long connecting may take.
- A run stops after 50 seconds. A run that is killed loses nothing; its traces are free again after 2 minutes. A trace the ingest had already accepted may then be sent twice.

`Perfbase::submitTrace()`, which you call yourself for [manual spans](#manual-spans), always sends at once.

## Show what is sent

`perfbase:show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
php artisan perfbase:show --run="orders:import --limit=5"   # run a command and print its trace
php artisan perfbase:show                                   # the newest trace that waits (database or file)
```

`--run` really runs the command. It ignores the sample rate, but not your `include` and `exclude` lists. It needs an extension that has `perfbase_decode()`.

## How it behaves

### HTTP requests

`PerfbaseMiddleware` creates an `HttpTraceLifecycle` for the current request.

By default, only HTTP responses with a status code in `profile_http_status_codes` are submitted. The published config ships with `[...range(200, 299), ...range(500, 599)]`.

HTTP include/exclude filters can match Laravel route names as well as URIs and controller/action strings.

Recorded attributes include:

- `source=http`
- `action`
- `http_method`
- `http_url` (full URL; values of credential-looking query parameters such as `token`, `password`, `api_key` or `signature` are replaced with `REDACTED`)
- `http_status_code`
- `user_ip`
- `user_agent`
- `user_id` when available
- `environment`
- `app_version`
- `hostname`
- `php_version`

### Artisan commands

The service provider listens to Laravel console events and creates a `ConsoleTraceLifecycle`.

Recorded attributes include:

- `source=artisan`
- `action`
- `exit_code`
- `user_ip` set to the server IP address
- `environment`
- `app_version`
- `hostname`
- `php_version`

### Queue jobs

The service provider listens to queue worker events and creates a `QueueTraceLifecycle`.

Recorded attributes include:

- `source=jobs`
- `action`
- `queue`
- `connection`
- `exception` when present (the class name only, never the message)
- `user_ip` set to the server IP address
- `environment`
- `app_version`
- `hostname`
- `php_version`

### Failed uploads and nested work

A trace is cleared when its request, command or job ends, also when the upload fails, so it never ends up inside the next one. With the default `sync` sending, a trace that could not be sent is dropped. See [Sending](#sending) to keep it and try again.

Work that runs inside other profiled work (a `sync` job inside a request, a job's `Artisan::call()`) is sent as part of the outer trace, with the outer attributes. Its exceptions are not recorded separately.

A profile started during a queue job that is still open when the job ends is dropped and not sent. This happens on older Laravel when a command throws.

## Manual spans

Use the facade when you want custom spans inside your own application code:

```php
use Perfbase\Laravel\Facades\Perfbase;

Perfbase::startTraceSpan('custom-operation', [
    'operation_type' => 'data_processing',
    'record_count' => '1000',
]);

Perfbase::setAttribute('processing_method', 'batch');
Perfbase::setAttribute('memory_usage', (string) memory_get_usage());

try {
    processLargeDataset();
    Perfbase::setAttribute('status', 'success');
} catch (\Exception $e) {
    Perfbase::setAttribute('status', 'error');
    // Messages can hold personal data, so record the class only.
    Perfbase::setAttribute('error_class', get_class($e));
    throw $e;
} finally {
    Perfbase::stopTraceSpan('custom-operation');
}

$result = Perfbase::submitTrace();

if (!$result->isSuccess()) {
    logger()->warning('Perfbase trace submission failed', [
        'status' => $result->getStatus(),
        'message' => $result->getMessage(),
        'status_code' => $result->getStatusCode(),
    ]);

    // A failed upload keeps the trace. Clear it, or it joins the next one.
    Perfbase::reset();
}
```

Note that Perfbase trace attributes are string values. Cast integers and booleans before passing them to `setAttribute()`.

## Dependency injection

You can inject the SDK client directly:

```php
use Perfbase\SDK\Perfbase;

class DataProcessingService
{
    /** @var Perfbase */
    private $perfbase;

    public function __construct(Perfbase $perfbase)
    {
        $this->perfbase = $perfbase;
    }

    public function processData(array $data): array
    {
        $this->perfbase->startTraceSpan('data-processing', [
            'record_count' => (string) count($data),
            'data_type' => 'user_records',
        ]);

        try {
            $result = $this->performProcessing($data);
            $this->perfbase->setAttribute('processed_count', (string) count($result));
            return $result;
        } finally {
            $this->perfbase->stopTraceSpan('data-processing');
        }
    }
}
```

## User-specific request profiling

If your authenticated user model implements `Perfbase\Laravel\Interfaces\ProfiledUser`, HTTP request profiling will respect `shouldBeProfiled()`.

```php
use Perfbase\Laravel\Interfaces\ProfiledUser;

class User extends Authenticatable implements ProfiledUser
{
    public function shouldBeProfiled(): bool
    {
        return $this->isAdmin() || $this->isBetaTester();
    }
}
```

If the authenticated user does not implement `ProfiledUser`, the package falls back to normal request filtering rules.

## Facade methods

| Method | Description |
| --- | --- |
| `startTraceSpan($name, $attributes = [])` | Start a named span |
| `stopTraceSpan($name)` | Stop a named span |
| `setAttribute($key, $value)` | Add a string attribute to the current trace |
| `setFlags($flags)` | Change extension feature flags |
| `submitTrace()` | Submit trace data and return a `SubmitResult` |
| `getTraceData($spanName = '')` | Get raw trace data |
| `reset()` | Clear the current trace session |
| `isExtensionAvailable()` | Check whether the native extension is loaded |

## Error handling

The package is designed to fail open in normal operation. When profiling cannot start or trace submission fails, your Laravel request, command, or job should continue running.

Use `PERFBASE_DEBUG=true` if you want profiling exceptions to surface during local development.

## Testing

In application tests, it is often simplest to disable profiling:

```xml
<env name="PERFBASE_ENABLED" value="false"/>
```

You can also mock the facade:

```php
use Perfbase\Laravel\Facades\Perfbase;

public function test_something()
{
    Perfbase::shouldReceive('startTraceSpan')->once();
    Perfbase::shouldReceive('stopTraceSpan')->once();

    // ...
}
```

## Troubleshooting

### Extension not loaded

```bash
php -m | grep perfbase
php --ini
bash -c "$(curl -fsSL https://cdn.perfbase.com/install.sh)"
```

### High overhead

- Lower `PERFBASE_SAMPLE_RATE`
- Leave `TrackCpuTime` and `TrackMemoryAllocation` off unless you need them
- Disable other feature flags you do not need
- Narrow your `include` filters and expand your `exclude` filters

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/laravel/issues](https://github.com/perfbaseorg/laravel/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## License

Apache-2.0. See [LICENSE.txt](LICENSE.txt).
