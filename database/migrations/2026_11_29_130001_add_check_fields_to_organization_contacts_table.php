<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_contacts', function (Blueprint $table) {
            $table->string('check_status', 16)->nullable()->after('do_not_contact');
            $table->string('check_note', 255)->nullable()->after('check_status');
            $table->timestamp('checked_at')->nullable()->after('check_note');
            $table->json('presence')->nullable()->after('checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('organization_contacts', function (Blueprint $table) {
            $table->dropColumn(['check_status', 'check_note', 'checked_at', 'presence']);
        });
    }
};
