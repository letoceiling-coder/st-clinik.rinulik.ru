<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deletion_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('parsed_organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('offer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('clinic_name');
            $table->string('source', 16);
            $table->string('status', 16)->default('pending');
            $table->text('comment')->nullable();
            $table->string('reply_contact')->nullable();
            $table->timestamp('execute_after');
            $table->timestamp('executed_at')->nullable();
            $table->string('result_note')->nullable();
            $table->timestamps();

            $table->index(['status', 'execute_after']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deletion_requests');
    }
};
