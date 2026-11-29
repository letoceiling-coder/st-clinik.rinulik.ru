<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->timestamp('chat_replied_at')->nullable();
            $table->unsignedInteger('chat_reply_count')->default(0);
            $table->timestamp('chat_read_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropColumn(['chat_replied_at', 'chat_reply_count', 'chat_read_at']);
        });
    }
};
