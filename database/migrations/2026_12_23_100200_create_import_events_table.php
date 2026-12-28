<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('csv_import_id')->constrained('csv_imports')->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('message');
            $table->json('details')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_events');
    }
};
