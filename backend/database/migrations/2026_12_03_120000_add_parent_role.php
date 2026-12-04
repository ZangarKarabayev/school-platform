<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('roles')->insertOrIgnore([
            'code' => 'parent', 'name' => 'Родитель', 'is_system' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $roleId = DB::table('roles')->where('code', 'parent')->value('id');

        DB::table('users')->whereIn('id', DB::table('parents')->select('user_id')->whereNotNull('user_id'))
            ->select('id')->orderBy('id')->chunkById(500, function ($users) use ($roleId, $now): void {
                DB::table('user_role_assignments')->insertOrIgnore($users->map(fn ($user): array => [
                    'user_id' => $user->id, 'role_id' => $roleId,
                    'created_at' => $now, 'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        DB::table('roles')->where('code', 'parent')->delete();
    }
};
