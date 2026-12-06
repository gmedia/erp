<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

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

    /**
     * Format nominal sebagai string desimal dua digit (tanpa pemisah ribuan) agar stabil untuk model.
     */
    protected function formatMoney(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /**
     * Properti JSON Schema baku untuk filter cabang (dipakai ulang lintas tool agar tidak terjadi duplikasi).
     *
     * @return array<string, mixed>
     */
    protected function branchIdProperty(): array
    {
        return [
            'type' => 'integer',
            'description' => 'Branch to filter by. Must be the user\'s own branch unless the user can view all branches.',
        ];
    }

    /**
     * Properti JSON Schema baku untuk pencarian bebas dan filter status.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function searchStatusProperties(string $searchDescription, string $statusDescription): array
    {
        return [
            'search' => [
                'type' => 'string',
                'description' => $searchDescription,
            ],
            'status' => [
                'type' => 'string',
                'description' => $statusDescription,
            ],
        ];
    }

    /**
     * Validasi argumen 'branch_id' opsional: integer positif. ToolRegistry tidak memeriksa minimum,
     * sehingga 0 atau negatif harus ditolak di sini, sebelum cakupan cabang di-resolve.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException bila branch_id bukan integer positif
     */
    protected function assertPositiveBranchId(array $args): void
    {
        $validator = Validator::make($args, [
            'branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }

    /**
     * Validasi argumen 'limit' opsional (integer 1..$max) dan kembalikan nilainya.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException bila limit di luar rentang
     */
    protected function resolveLimit(array $args, int $default = 10, int $max = 50): int
    {
        $validator = Validator::make($args, [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:' . $max],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return (int) ($args['limit'] ?? $default);
    }
}
