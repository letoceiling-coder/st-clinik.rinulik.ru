<?php

use App\Support\RegionTimezones;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('regions', function (Blueprint $table) {
            $table->string('timezone', 40)->nullable()->after('slug');
        });

        DB::table('regions')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('regions')->where('id', $row->id)->update([
                    'timezone' => RegionTimezones::forRegionName($row->name),
                ]);
            }
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('strategy', 16)->default('manual')->after('status');
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->unsignedSmallInteger('chain_position')->nullable()->after('attempts');
            $table->timestamp('available_at')->nullable()->after('chain_position');
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropUnique(['campaign_id', 'clinic_id', 'channel']);
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->unique(['campaign_id', 'clinic_id', 'channel', 'contact']);
            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropIndex(['status', 'available_at']);
            $table->dropUnique(['campaign_id', 'clinic_id', 'channel', 'contact']);
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropColumn(['chain_position', 'available_at']);
            $table->unique(['campaign_id', 'clinic_id', 'channel']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('strategy');
        });

        Schema::table('regions', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
