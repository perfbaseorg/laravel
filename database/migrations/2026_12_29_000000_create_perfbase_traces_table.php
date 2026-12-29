<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Perfbase\Laravel\Buffer\PendingTrace;

return new class extends Migration
{
    public function up(): void
    {
        $trace = new PendingTrace();

        Schema::connection($trace->getConnectionName())->create($trace->getTable(), function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('uuid', 36);
            $table->longText('payload');
            $table->string('extension_version', 64);
            $table->unsignedSmallInteger('wire_version');
            $table->string('created_at', 20);
            $table->unsignedInteger('size');
            $table->string('claim', 32)->nullable()->index();
            $table->unsignedBigInteger('claimed_until')->nullable();

            // The order of sending.
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        $trace = new PendingTrace();

        Schema::connection($trace->getConnectionName())->dropIfExists($trace->getTable());
    }
};
