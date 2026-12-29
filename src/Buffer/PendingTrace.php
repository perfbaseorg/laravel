<?php

namespace Perfbase\Laravel\Buffer;

use Illuminate\Database\Eloquent\Model;

class PendingTrace extends Model
{
    public $timestamps = false;

    public function getTable(): string
    {
        $table = config('perfbase.sending.database.table');

        return is_string($table) && $table !== '' ? $table : 'perfbase_traces';
    }

    public function getConnectionName(): ?string
    {
        $connection = config('perfbase.sending.database.connection');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }
}
