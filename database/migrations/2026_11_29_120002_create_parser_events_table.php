<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parser_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->unique();
            $table->unsignedBigInteger('seq')->nullable();
            $table->string('type', 64)->index();
            $table->string('source', 16);
            $table->json('payload');
            $table->timestamp('processed_at')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parser_events');
    }
};
