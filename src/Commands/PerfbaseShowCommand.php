<?php

namespace Perfbase\Laravel\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Perfbase\Laravel\Buffer\TraceBuffer;
use Perfbase\Laravel\Profiling\AbstractProfiler;
use Perfbase\Laravel\Support\TraceText;
use Symfony\Component\Console\Output\OutputInterface;

class PerfbaseShowCommand extends Command
{
    protected $signature = 'perfbase:show
        {--run= : Run this command, print its trace and send nothing}';

    protected $description = 'Print what a trace holds, without sending it';

    public function handle(): int
    {
        if (!function_exists('perfbase_decode')) {
            $this->error('The installed Perfbase extension cannot print traces. Update it, then try again.');
            return 1;
        }

        $command = $this->option('run');
        $status = 0;

        if (is_string($command) && $command !== '') {
            $traces = AbstractProfiler::capture(function () use ($command, &$status): void {
                $status = Artisan::call($command, [], $this->output);
            });
            if ($traces === []) {
                $this->error('Nothing was recorded. See "enabled", "include" and "exclude" in config/perfbase.php.');
                return 1;
            }
        } else {
            $buffer = TraceBuffer::make();
            if ($buffer === null) {
                $this->error('Traces are sent at once, so none is waiting. Name a command: perfbase:show --run="..."');
                return 1;
            }
            $newest = $buffer->newest();
            if ($newest === null) {
                $this->info('No trace is waiting.');
                return 0;
            }
            $traces = [$newest];
        }

        foreach ($traces as $payload) {
            $trace = perfbase_decode($payload);
            if ($trace === false) {
                $this->error('The trace is damaged.');
                return 1;
            }
            foreach (TraceText::lines($trace) as $line) {
                // Raw: a trace may hold what looks like a colour tag.
                $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
            }
        }

        return $status;
    }
}
