<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Агрегатная статистика карточки клиники без персональных данных (без user_id, IP, session) — cookie consent не требуется.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_stat_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->string('event', 20);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['clinic_id', 'event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_stat_events');
    }
};
