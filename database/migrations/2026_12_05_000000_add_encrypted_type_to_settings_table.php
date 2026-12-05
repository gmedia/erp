<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Menambah nilai enum `encrypted` pada kolom `settings.type` (dipakai untuk rahasia
 * seperti API key asisten). Nilai disimpan terenkripsi oleh `Setting`.
 *
 * Idempoten: ALTER ENUM hanya dijalankan bila nilai `encrypted` belum ada.
 */
return new class extends Migration
{
    private const TYPES = ['string', 'integer', 'boolean', 'json'];

    public function up(): void
    {
        if ($this->hasEncryptedType()) {
            return;
        }

        $this->setEnum([...self::TYPES, 'encrypted']);
    }

    public function down(): void
    {
        DB::table('settings')->where('type', 'encrypted')->update(['type' => 'string', 'value' => null]);

        $this->setEnum(self::TYPES);
    }

    private function hasEncryptedType(): bool
    {
        $column = DB::selectOne(
            "SELECT COLUMN_TYPE AS column_type FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings' AND COLUMN_NAME = 'type'",
        );

        return $column !== null && str_contains((string) $column->column_type, "'encrypted'");
    }

    /**
     * @param  list<string>  $types
     */
    private function setEnum(array $types): void
    {
        $list = implode(',', array_map(fn (string $type): string => "'{$type}'", $types));

        DB::statement("ALTER TABLE settings MODIFY type ENUM({$list}) NOT NULL DEFAULT 'string'");
    }
};
