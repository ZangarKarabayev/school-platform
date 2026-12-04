<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_photo_syncs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('terminal_device_id', 64);
            $table->string('message_id')->unique();
            $table->string('photo_path');
            $table->timestamp('photo_updated_at')->nullable();
            $table->string('status', 20)->default('not_sent');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->string('response_code', 32)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['student_id', 'terminal_device_id', 'id'], 'student_photo_sync_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_photo_syncs');
    }
};
