<?php

use App\Services\Imports\ImportStatusBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('csv_imports', function (Blueprint $table) {
            $table->string('status', 16)->default('queued')->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('finished_at')->nullable();
        });

        app(ImportStatusBackfill::class)->run();
    }

    public function down(): void
    {
        Schema::table('csv_imports', function (Blueprint $table) {
            // SQLite refuses to drop a column that is still indexed.
            $table->dropIndex(['status']);
        });

        Schema::table('csv_imports', function (Blueprint $table) {
            $table->dropColumn(['status', 'started_at', 'paused_at', 'cancelled_at', 'finished_at']);
        });
    }
};
