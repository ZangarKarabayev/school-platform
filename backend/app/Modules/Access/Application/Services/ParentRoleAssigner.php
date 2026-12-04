<?php

namespace App\Modules\Access\Application\Services;

use App\Models\StudentParent;
use App\Models\User;
use App\Modules\Access\Enums\RoleCode;
use App\Modules\Access\Models\Role;

class ParentRoleAssigner
{
    public function assign(User $user): void
    {
        $hasContact = StudentParent::query()->where('phone', $user->phone)
            ->whereHas('student')
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
            ->exists();

        if (! $hasContact) {
            return;
        }

        $role = Role::query()->firstOrCreate(
            ['code' => RoleCode::Parent->value],
            ['name' => 'Родитель', 'is_system' => true],
        );
        $user->roles()->syncWithoutDetaching([$role->id]);
        $user->unsetRelation('roles');
    }
}
