<?php

namespace Perfbase\Laravel\Commands;

use Illuminate\Console\Command;
use Perfbase\Laravel\Buffer\TraceBuffer;

class PerfbaseClearCommand extends Command
{
    protected $signature = 'perfbase:clear {--force : Do not ask first}';

    protected $description = 'Delete the buffered traces without sending them';

    public function handle(): int
    {
        $buffer = TraceBuffer::make();

        if ($buffer === null) {
            $this->info('Traces are sent at once (sending mode "sync"), nothing is buffered.');
            return 0;
        }

        $waiting = $buffer->count();

        if ($waiting === 0 || (!$this->option('force') && !$this->confirm("Delete $waiting waiting traces unsent?"))) {
            $this->info('Nothing was deleted.');
            return 0;
        }

        $this->info(sprintf('Deleted %d traces.', $buffer->clear()));
        $buffer->renewCachedBytes();

        return 0;
    }
}
