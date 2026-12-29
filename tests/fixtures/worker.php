<?php

/*
 * A second process for the tests: boots an app from PERFBASE_WORKER (config as
 * JSON) and runs perfbase:sync.
 */

require __DIR__ . '/../../vendor/autoload.php';

$case = new class ('worker') extends Orchestra\Testbench\TestCase {
    protected function getPackageProviders($app): array
    {
        return [Perfbase\Laravel\PerfbaseServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        foreach (json_decode((string) getenv('PERFBASE_WORKER'), true) as $key => $value) {
            $app['config']->set($key, $value);
        }
    }
};

$app = $case->createApplication();

// The SDK only takes https; the test ingest speaks plain http.
$config = Mockery::mock(Perfbase\SDK\Config::class);
$config->allows('getApiUrl')->andReturns(config('perfbase.api_url'));
$config->allows('getApiKey')->andReturns(config('perfbase.api_key'));
$config->allows('getTimeout')->andReturns(60);
$config->allows('getProxy')->andReturns(null);
$app->instance(Perfbase\SDK\Config::class, $config);

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

// Booting takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_WORKER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

$app['events']->listen(Illuminate\Log\Events\MessageLogged::class, function ($logged): void {
    echo 'log: ' . $logged->message . "\n";
});

$before = memory_get_usage();
$code = $kernel->call('perfbase:sync');
echo $kernel->output();
// What sending needed on top of the booted app.
echo 'peak=' . (memory_get_peak_usage() - $before) . "\n";
exit($code);
