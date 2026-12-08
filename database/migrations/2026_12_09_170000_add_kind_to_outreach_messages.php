<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outreach_messages', function (Blueprint $table) {
            $table->string('kind', 32)->nullable();
            $table->index(['clinic_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('outreach_messages', function (Blueprint $table) {
            $table->dropIndex(['clinic_id', 'kind']);
            $table->dropColumn('kind');
        });
    }
};
