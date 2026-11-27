<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_school_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_school_id')->nullable()->constrained('schools')->nullOnDelete();
            $table->foreignId('to_school_id')->nullable()->constrained('schools')->nullOnDelete();
            $table->foreignId('from_classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            $table->foreignId('to_classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            $table->string('from_school_year', 9)->nullable();
            $table->string('to_school_year', 9)->nullable();
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('transferred_at');
            $table->timestamps();
            $table->index(['student_id', 'transferred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_school_transfers');
    }
};
