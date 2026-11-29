<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            // Просьба оценить приём: когда отправили и когда напомнили (не больше одного напоминания).
            $table->timestamp('review_requested_at')->nullable();
            $table->timestamp('review_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn(['review_requested_at', 'review_reminded_at']);
        });
    }
};
