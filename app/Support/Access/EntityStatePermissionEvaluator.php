<?php

namespace App\Support\Access;

use App\Models\User;

/**
 * Menentukan apakah user boleh mengakses endpoint pipeline/entity-state suatu entity.
 *
 * Aturan: izin `pipeline`, ATAU izin modul dokumen yang terkait entity (mis. purchase_order).
 * Izin per-transisi (required_permission) tetap ditegakkan oleh EntityStateController.
 */
class EntityStatePermissionEvaluator
{
    /**
     * Entity type yang endpoint pipeline-nya juga bisa diakses lewat izin modul dokumen.
     *
     * @var array<string, string>
     */
    private const DOCUMENT_MODULE_PERMISSIONS = [
        'purchase_order' => 'purchase_order',
        'purchase_request' => 'purchase_request',
        'leave_request' => 'hr_leave',
        'overtime_request' => 'hr_overtime',
        'payroll_run' => 'hr_payroll',
        'production_order' => 'production_order',
    ];

    public function canAccess(?User $user, string $entityType): bool
    {
        $employee = $user?->employee;

        if ($employee === null) {
            return false;
        }

        if ($employee->hasPermission('pipeline')) {
            return true;
        }

        return isset(self::DOCUMENT_MODULE_PERMISSIONS[$entityType])
            && $employee->hasPermission(self::DOCUMENT_MODULE_PERMISSIONS[$entityType]);
    }
}
