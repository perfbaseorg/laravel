<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Perfbase Configuration
    |--------------------------------------------------------------------------
    |
    | This file is for configuring the Perfbase APM integration for Laravel.
    | You can enable/disable profiling, set sampling rates, and configure
    | which routes, jobs, and commands should be profiled.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Enable/Disable Profiling - Used to control the profiler state.
    |--------------------------------------------------------------------------
    |
    | This option allows you to enable or disable the profiler. When disabled,
    | the profiler will not collect any data. This is useful when you want to
    | disable the profiler in production or specific environments.
    |
    */
    'enabled' => env('PERFBASE_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Debug Mode
    |--------------------------------------------------------------------------
    */
    'debug' => env('PERFBASE_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Log Errors
    |--------------------------------------------------------------------------
    */
    'log_errors' => env('PERFBASE_LOG_ERRORS', true),

    /*
    |--------------------------------------------------------------------------
    | API Key - Required - Used to authenticate your project with Perfbase.
    |--------------------------------------------------------------------------
    |
    | This is for your Perfbase API key assigned to your project.
    | You can find your API key in the project settings on the Perfbase console.
    |
    */
    'api_key' => env('PERFBASE_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | API URL - Optional endpoint override for self-hosted or staging receivers.
    |--------------------------------------------------------------------------
    */
    'api_url' => env('PERFBASE_API_URL', 'https://ingress.perfbase.cloud'),

    /*
    |--------------------------------------------------------------------------
    | Sample Rate - Required - Used to control the sampling rate of the profiler.
    |--------------------------------------------------------------------------
    |
    | The sample_rate setting determines the proportion of traces that will be captured
    | and sent to Perfbase. The value should be a decimal between 0.0 and 1.0.
    |
    | For example, a sample_rate of 0.1 will capture 10% of traces.
    | A sample_rate of 1.0 will capture all traces.
    | A sample_rate of 0.0 will capture no traces.
    |
    */
    'sample_rate' => env('PERFBASE_SAMPLE_RATE', 0.1),

    /*
    |--------------------------------------------------------------------------
    | HTTP Status Codes To Profile
    |--------------------------------------------------------------------------
    |
    | Only HTTP responses with a status code in this allowlist will be
    | submitted to Perfbase. By default, the package submits successful 2xx
    | responses plus server-error 5xx responses, while dropping common noisy
    | client responses such as 404s.
    |
    | Examples:
    | - Keep the default successful and server-error responses:
    |     [...range(200, 299), ...range(500, 599)]
    | - Include 404 responses as well:
    |     [...range(200, 299), ...range(500, 599), 404]
    | - Disable HTTP trace submission entirely:
    |     []
    |
    */
    'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeout - Timeout in seconds for API requests.
    |--------------------------------------------------------------------------
    */
    'timeout' => env('PERFBASE_TIMEOUT', 5),

    /*
    |--------------------------------------------------------------------------
    | HTTP Proxy - Optional proxy for API requests.
    |--------------------------------------------------------------------------
    */
    'proxy' => env('PERFBASE_PROXY'),

    /*
    |--------------------------------------------------------------------------
    | Sending - When and how finished traces are sent.
    |--------------------------------------------------------------------------
    |
    | mode: 'sync' sends each trace as soon as it is finished. 'database' and
    | 'file' keep it, and `php artisan perfbase:sync` sends the waiting traces
    | in bulk.
    |
    | every_minutes: how often the package schedules perfbase:sync (1 to 59).
    | Set it to null or 0 to schedule the command yourself.
    |
    | max_megabytes: a fuller buffer drops new traces.
    | max_age_hours: older traces are deleted unsent.
    |
    | database: run `php artisan migrate` after choosing this mode. The default
    | connection is used unless you name one.
    |
    | file: the folder is readable by its owner only, so run the scheduler as
    | the same user as your app.
    |
    */
    'sending' => [
        'mode' => env('PERFBASE_SENDING', 'sync'),
        'every_minutes' => env('PERFBASE_SENDING_EVERY', 1),
        'max_megabytes' => env('PERFBASE_BUFFER_MAX_MB', 100),
        'max_age_hours' => env('PERFBASE_BUFFER_MAX_HOURS', 24),
        'database' => [
            'connection' => env('PERFBASE_BUFFER_CONNECTION'),
            'table' => 'perfbase_traces',
        ],
        'file' => [
            'path' => storage_path('perfbase'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Profiler Flags - Used to control the profiler features.
    |--------------------------------------------------------------------------
    |
    | This config allows you to control different features within the profiler.
    | You can enable or disable specific features based on your requirements.
    |
    | Note: Some features will cause a performance overhead. Use with caution.
    | The README.md contains all the details about each feature.
    |
    */
    'flags' => env('PERFBASE_FLAGS', \Perfbase\SDK\FeatureFlags::DefaultFlags),

    /*
    |--------------------------------------------------------------------------
    | Route Include List - Used to control which routes are profiled.
    |--------------------------------------------------------------------------
    |
    | This configuration determines which actions are included for profiling
    | when Perfbase profiling is enabled. Specify actions using exact matches,
    | wildcards, route names, namespaces, controller names, methods, or regular
    | expressions.
    |
    | Matching Rules:
    | - **Disable Profiling:** Leave the list empty ([]).
    | - **Match All Actions:** Use ['.*'] or ['*'].
    | - **HTTP Verb & URI:**
    |     - Exact Match: 'GET /'
    |     - URI Match: '/api/example'
    |     - Wildcard Match: 'POST /api/*'
    | - **Route Names:**
    |     - Exact Match: 'admin.users.index'
    |     - Wildcard Match: 'api.orders.*'
    | - **Namespace & Controllers:**
    |     - Namespace Prefix: 'App\Http\Controllers\.*'
    |     - Specific Controller: 'UserController'
    | - **Methods:**
    |     - Specific Method: 'getUsers'
    | - **Controller-Method Combination:**
    |     - 'App\Http\Controllers\UserController@getUsers'
    | - **Regular Expressions:**
    |     - '/^App\\Http\\Controllers\\.*$/'
    |     - '/^POST \/users\/([0-9]+)\//'
    |
    | Examples:
    | - Include all actions:
    |     ['.*']
    |
    | - Profile a root GET request:
    |     ['GET /']
    |
    | - Profile all POST requests under `/api/`:
    |     ['POST /api/*']
    |
    | - Profile routes by Laravel route name:
    |     ['admin.users.*', 'api.orders.show']
    |
    | - Profile all controllers in a namespace:
    |     ['App\Http\Controllers\.*']
    |
    | - Profile a specific controller:
    |     ['UserController']
    |
    | - Profile a specific method:
    |     ['getUsers']
    |
    | - Profile a specific controller and method:
    |     ['App\Http\Controllers\UserController@getUsers']
    |
    | - Combine multiple rules:
    |     [
    |         'GET /',
    |         'POST /api/*',
    |         'App\Http\Controllers\UserController@getUsers'
    |     ]
    |
    | - Use regex for complex patterns:
    |     ['^App\\Http\\Controllers\\.*$']
    |
    */
    'include' => [
        'http' => ['.*'],
        'artisan' => ['.*'],
        'jobs' => ['.*'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Route Exclude List - Used to control which routes are not profiled.
    |--------------------------------------------------------------------------
    |
    | If profiling is enabled, this option controls which actions are excluded.
    | See above `include` section for notes on supported values. The default
    | HTTP exclusions skip common Laravel framework noise and `OPTIONS`
    | preflight traffic.
    |
    */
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
        ],
        // Long-running daemons: they either run jobs in-process (each job is
        // traced on its own) or never finish, so a command-level trace would
        // grow without bound.
        'artisan' => [
            'queue:work',
            'queue:listen',
            'horizon',
            'horizon:*',
            'schedule:work',
            'octane:*',
            'reverb:start',
            'pulse:check',
            'pulse:work',
        ],
        'jobs' => [],
    ],

];
