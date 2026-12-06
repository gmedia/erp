<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asisten AI F2 (T2D-PR4, #1010): simpan draft aksi (pratinjau prefill formulir)
 * pada pesan asisten. Aditif dan nullable; draft TIDAK pernah ditulis ke tabel bisnis.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('assistant_messages', 'draft_actions')) {
            return;
        }

        Schema::table('assistant_messages', function (Blueprint $table): void {
            $table->json('draft_actions')->nullable()->after('error_code');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('assistant_messages', 'draft_actions')) {
            return;
        }

        Schema::table('assistant_messages', function (Blueprint $table): void {
            $table->dropColumn('draft_actions');
        });
    }
};
