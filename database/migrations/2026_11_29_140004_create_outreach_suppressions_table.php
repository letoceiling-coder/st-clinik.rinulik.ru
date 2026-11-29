<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outreach_suppressions', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->string('value_hash', 64);
            $table->string('reason', 32);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['kind', 'value_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outreach_suppressions');
    }
};
