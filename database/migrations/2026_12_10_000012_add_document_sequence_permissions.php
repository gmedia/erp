<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Menambah permission Nomor Dokumen (#959):
 * - `document_sequence`        : melihat definisi dan memakai pratinjau nomor.
 * - `document_sequence.create` : membuat definisi baru.
 * - `document_sequence.edit`   : mengubah definisi.
 * - `document_sequence.delete` : menghapus definisi.
 *
 * Idempoten. Tidak diberikan ke siapa pun di sini; admin memberikannya lewat halaman Permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => 'document_sequence'],
            ['display_name' => 'Document Sequence', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'document_sequence.create'],
            ['display_name' => 'Create Document Sequence', 'parent_id' => $parent->id],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'document_sequence.edit'],
            ['display_name' => 'Edit Document Sequence', 'parent_id' => $parent->id],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'document_sequence.delete'],
            ['display_name' => 'Delete Document Sequence', 'parent_id' => $parent->id],
        );
    }

    public function down(): void
    {
        Permission::query()
            ->whereIn('name', ['document_sequence.create', 'document_sequence.edit', 'document_sequence.delete'])
            ->delete();

        Permission::query()
            ->where('name', 'document_sequence')
            ->whereNotIn('id', Permission::query()->whereNotNull('parent_id')->select('parent_id'))
            ->delete();
    }
};
