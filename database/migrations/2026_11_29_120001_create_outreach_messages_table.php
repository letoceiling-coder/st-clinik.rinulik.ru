<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outreach_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_recipient_id')->nullable()->constrained('campaign_recipients')->nullOnDelete();
            $table->foreignId('offer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('clinic_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 16);
            $table->string('account_id')->nullable();
            $table->string('direction', 8);
            $table->string('sent_id')->nullable()->index();
            $table->string('chat_id')->nullable();
            $table->string('message_id')->nullable();
            $table->string('recipient')->nullable();
            $table->text('text')->nullable();
            $table->string('status', 16);
            $table->string('error')->nullable();
            $table->timestamp('track_until')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['channel', 'chat_id']);
            $table->index('campaign_recipient_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outreach_messages');
    }
};
