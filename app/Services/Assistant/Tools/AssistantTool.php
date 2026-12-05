<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Kontrak satu tool yang dapat dipanggil Asisten AI (function calling).
 *
 * Tool hanya memproyeksikan data yang sudah diotorisasi. Pemanggilan selalu
 * melewati ToolRegistry, yang mengecek ulang izin dan skema argumen.
 */
interface AssistantTool
{
    /** Nama tool stabil (snake_case). */
    public function name(): string;

    /** Deskripsi bahasa Inggris untuk model; tidak di-i18n. */
    public function description(): string;

    /**
     * JSON Schema argumen. WAJIB memuat 'additionalProperties' => false.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /**
     * Daftar izin (semantik OR). Kosong hanya bila requiresAuthOnly() true.
     *
     * @return list<string>
     */
    public function permissionsAny(): array;

    /** Tool cukup butuh pengguna terautentikasi tanpa izin khusus. */
    public function requiresAuthOnly(): bool;

    /** Mode cakupan data: 'none' | 'branch' | 'owner'. */
    public function scopeMode(): string;

    /** Apakah pengguna boleh memakai tool ini. */
    public function authorize(User $user): bool;

    /** @param  array<string, mixed>  $args  Argumen yang sudah divalidasi skema. */
    public function invoke(User $user, array $args): ToolInvocationResult;
}
