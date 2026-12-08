<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_photos', function (Blueprint $table) {
            $table->string('source', 16)->default('upload')->after('path');
            $table->string('style', 16)->nullable()->after('source');
            $table->string('disk', 16)->nullable()->after('style');
            $table->index('source');
        });

        Schema::table('clinics', function (Blueprint $table) {
            $table->string('photo_style', 16)->nullable()->after('art_seed');
        });

        DB::table('clinic_photos')
            ->where('path', 'like', 'clinic-photos/%/yandex-%')
            ->update(['source' => 'yandex']);
    }

    public function down(): void
    {
        Schema::table('clinic_photos', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropColumn(['source', 'style', 'disk']);
        });

        Schema::table('clinics', function (Blueprint $table) {
            $table->dropColumn('photo_style');
        });
    }
};
