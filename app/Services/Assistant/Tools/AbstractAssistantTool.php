<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Base opsional: authorize() default memakai requiresAuthOnly() atau salah satu
 * permissionsAny() pada employee pengguna. Subclass cukup mengisi metadata.
 */
abstract class AbstractAssistantTool implements AssistantTool
{
    public function requiresAuthOnly(): bool
    {
        return false;
    }

    public function scopeMode(): string
    {
        return 'none';
    }

    public function authorize(User $user): bool
    {
        if ($this->requiresAuthOnly()) {
            return true;
        }

        $employee = $user->employee;

        if ($employee === null) {
            return false;
        }

        foreach ($this->permissionsAny() as $permission) {
            if ($employee->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }
}
