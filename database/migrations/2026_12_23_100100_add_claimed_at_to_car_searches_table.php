<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('car_searches', function (Blueprint $table) {
            // Set when the background runner claims the query.
            $table->timestamp('claimed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('car_searches', function (Blueprint $table) {
            $table->dropColumn('claimed_at');
        });
    }
};
