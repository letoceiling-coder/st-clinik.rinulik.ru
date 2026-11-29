<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offer_templates', function (Blueprint $table): void {
            $table->string('presentation_path')->nullable();
            $table->string('presentation_name')->nullable();
            $table->unsignedInteger('presentation_size')->nullable();
            $table->boolean('attach_presentation')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('offer_templates', function (Blueprint $table): void {
            $table->dropColumn(['presentation_path', 'presentation_name', 'presentation_size', 'attach_presentation']);
        });
    }
};
