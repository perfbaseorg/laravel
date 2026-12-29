<?php

namespace Tests;

require_once __DIR__ . '/BufferTestCase.php';

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\Event;
use Perfbase\Laravel\Support\TraceText;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

class ShowCommandTest extends BufferTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $extension = $this->extension;
        $fired = false;
        Event::listen(CommandStarting::class, function (CommandStarting $event) use (&$fired): void {
            $fired = $fired || $event->command === 'orders:import';
        });
        // Registered this way because the console has already started here.
        $this->app[Kernel::class]->registerCommand(new ClosureCommand('orders:import {--limit=}', function () use ($extension, &$fired): int {
            // Laravel 8 fires these itself; newer ones do too, but not in a test.
            $byLaravel = $fired;
            $about = [new ArrayInput([]), new NullOutput()];
            if (!$byLaravel) {
                Event::dispatch(new CommandStarting('orders:import', ...$about));
            }
            $extension->calls[] = 'import of ' . $this->option('limit');
            $this->line('imported');
            if (!$byLaravel) {
                Event::dispatch(new CommandFinished('orders:import', $about[0], $about[1], 3));
            }
            $fired = false;

            return 3;
        }));
    }

    /**
     * @param array<string, string> $options
     * @return array{int, string}
     */
    private function show(array $options = [], bool $withDecoder = true): array
    {
        $GLOBALS['perfbase_test_no_decoder'] = !$withDecoder;
        require_once __DIR__ . '/fixtures/decode.php';

        $output = new BufferedOutput();
        $status = $this->app[Kernel::class]->call('perfbase:show', $options, $output);

        return [$status, $output->fetch()];
    }

    /**
     * @dataProvider modes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modes')]
    public function testRunsACommandAndPrintsItsTraceUnsent(string $mode): void
    {
        $this->useMode($mode);
        config(['perfbase.sample_rate' => 0.0]);

        [$status, $text] = $this->show(['--run' => 'orders:import --limit=5']);

        $this->assertSame(3, $status, 'The status of the command itself');
        $this->assertStringContainsString("imported\n", $text);
        $this->assertStringContainsString('calls: import of 5', $text);
        $this->assertStringContainsString('  action: orders:import', $text);
        $this->assertSame([], $this->sdkHttp->traces, 'Nothing is sent');
        if ($mode !== 'sync') {
            $this->assertSame(0, $this->buffer()->count(), 'Nothing is kept');
        }
        $this->assertSame([], $this->extension->calls, 'Nothing is left for the next trace');
    }

    public function testACommandThatIsLeftOutIsNamedAsSuch(): void
    {
        config(['perfbase.exclude.artisan' => ['orders:*']]);

        [$status, $text] = $this->show(['--run' => 'orders:import']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Nothing was recorded', $text);
    }

    public function testTracesAreSentAgainAfterwards(): void
    {
        $this->useMode('sync');
        $this->show(['--run' => 'orders:import']);
        $this->runJob('next', 'call of the next job');

        $this->assertCount(1, $this->sdkHttp->traces);
        $this->assertSame(['call of the next job'], $this->sdkHttp->traces[0]['calls']);
    }

    /**
     * @dataProvider stores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stores')]
    public function testPrintsTheNewestWaitingTraceAndLeavesIt(string $mode): void
    {
        $this->useMode($mode);
        $this->assertStringContainsString('No trace is waiting', $this->show()[1]);

        $this->runJob('first', 'older call');
        $this->travel(2)->seconds();
        usleep(2000);
        $this->runJob('second', 'newer call');

        [$status, $text] = $this->show();
        $this->assertSame(0, $status);
        $this->assertStringContainsString('newer call', $text);
        $this->assertStringNotContainsString('older call', $text);
        $this->assertSame(2, $this->buffer()->count());
    }

    public function testNothingWaitsWhenTracesAreSentAtOnce(): void
    {
        $this->useMode('sync');

        [$status, $text] = $this->show();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('--run=', $text);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testAnExtensionThatCannotDecodeIsNamed(): void
    {
        [$status, $text] = $this->show(['--run' => 'orders:import'], false);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Update it', $text);
        $this->assertStringNotContainsString('imported', $text);
    }

    public function testATraceOfTheInstalledExtensionReadsAsText(): void
    {
        if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
            $this->markTestSkipped('Needs an extension that can decode');
        }

        perfbase_enable('real');
        usleep(2000);
        perfbase_disable('real');
        $trace = perfbase_decode((string) perfbase_get_data());
        perfbase_reset();
        $this->assertIsArray($trace);

        $text = '';
        foreach (TraceText::lines($trace) as $line) {
            $text .= $line . "\n";
        }
        $this->assertStringContainsString('calls of "real":', $text);
        $this->assertStringContainsString('usleep', $text);
    }

    public function testATraceReadsAsText(): void
    {
        $lines = [];
        foreach (TraceText::lines([
            'formatVersion' => 2,
            'attributes' => ['action' => "GET /\e[31mx", 'empty' => ''],
            'exceptions' => ['count' => 1, 'samples' => [['class' => 'A', 'handled' => false, 'line' => null]]],
            'histogram' => ['timeMs' => [0, 25]],
            'processes' => [],
            'spans' => ['http' => [
                ['name' => 'main', 'depth' => 0],
                [
                    'name' => 'PDO::query', 'depth' => 1, 'callCount' => 2, 'totalWallTime' => 1500,
                    'details' => ['query' => 'SELECT <info>?</info>'],
                    'numbers' => ['rows' => ['count' => 2, 'sum' => 7]],
                    'callSite' => ['file' => '/app/a.php', 'line' => 3],
                ],
            ]],
        ]) as $line) {
            $lines[] = $line;
        }

        $this->assertSame([
            'formatVersion: 2',
            'attributes:',
            '  action: GET / [31mx',
            '  empty: ',
            'exceptions:',
            '  count: 1',
            '  samples:',
            '    0:',
            '      class: A',
            '      handled: no',
            '      line: none',
            'histogram:',
            '  timeMs: 0, 25',
            'processes:',
            '',
            'calls of "http":',
            '  main',
            '    PDO::query  2 x  1.500 ms',
            '        file: /app/a.php',
            '        line: 3',
            '        query: SELECT <info>?</info>',
            '        rows:',
            '          count: 2',
            '          sum: 7',
        ], $lines);
    }
}
