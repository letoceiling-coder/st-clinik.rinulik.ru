<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_photos', function (Blueprint $table) {
            $table->string('source_url', 512)->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('clinic_photos', function (Blueprint $table) {
            $table->dropColumn('source_url');
        });
    }
};
