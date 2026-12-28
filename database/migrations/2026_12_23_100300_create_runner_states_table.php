<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Holds a single row, id 1.
        Schema::create('runner_states', function (Blueprint $table) {
            $table->id();
            $table->timestamp('last_ran_at')->nullable();
            $table->timestamp('blocked_until')->nullable();
            $table->timestamp('blocked_since')->nullable();
            $table->timestamp('block_alert_sent_at')->nullable();
            $table->timestamp('stall_alert_sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('runner_states');
    }
};
