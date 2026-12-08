<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table) {
            $table->string('outreach_status', 24)->default('unchecked')->after('outreach_opt_out_at')->index();
            $table->timestamp('outreach_status_at')->nullable()->after('outreach_status');
        });
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table) {
            $table->dropColumn(['outreach_status', 'outreach_status_at']);
        });
    }
};
