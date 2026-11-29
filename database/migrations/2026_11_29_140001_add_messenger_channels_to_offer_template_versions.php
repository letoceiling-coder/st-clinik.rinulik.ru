<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offer_template_versions', function (Blueprint $table) {
            $table->text('telegram_text')->nullable();
            $table->text('max_text')->nullable();
            $table->text('vk_text')->nullable();
            $table->string('email_preheader', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offer_template_versions', function (Blueprint $table) {
            $table->dropColumn(['telegram_text', 'max_text', 'vk_text', 'email_preheader']);
        });
    }
};
