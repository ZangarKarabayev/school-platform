<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('school_id')->nullable()->constrained('schools')->nullOnDelete();
            $table->string('school_bin')->nullable();
            $table->index(['school_id', 'order_date']);
        });

        $this->restoreSqliteActiveOrderIndex();

        // Freeze the student's current school, including archived students and orders.
        // Query Builder deliberately bypasses model events and updated_at changes.
        DB::table('orders')->select('id')->orderBy('id')->chunkById(1000, function ($orders): void {
            DB::table('orders')->whereIn('id', $orders->pluck('id'))->update([
                'school_id' => DB::raw('(SELECT students.school_id FROM students WHERE students.id = orders.student_id)'),
                'school_bin' => DB::raw('(SELECT schools.bin FROM schools INNER JOIN students ON students.school_id = schools.id WHERE students.id = orders.student_id)'),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['school_id']);
            $table->dropIndex(['school_id', 'order_date']);
            $table->dropColumn(['school_id', 'school_bin']);
        });

        $this->restoreSqliteActiveOrderIndex();
    }

    private function restoreSqliteActiveOrderIndex(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite table rebuilds do not preserve the WHERE clause of partial indexes.
            DB::statement('DROP INDEX IF EXISTS orders_student_date_active_unique');
            DB::statement('CREATE UNIQUE INDEX orders_student_date_active_unique ON orders (student_id, order_date) WHERE deleted_at IS NULL');
        }
    }
};
