<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table) {
            $table->timestamp('public_data_consent_at')->nullable()->after('outreach_opt_out_at');
        });

        DB::table('clinics')
            ->whereIn('organization_id', function ($query) {
                $query->select('id')->from('organizations')->whereNotNull('owner_id');
            })
            ->update(['public_data_consent_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table) {
            $table->dropColumn('public_data_consent_at');
        });
    }
};
