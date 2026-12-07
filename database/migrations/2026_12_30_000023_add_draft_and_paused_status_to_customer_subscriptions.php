<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Siklus hidup langganan (T4A-PR2a, #1079): tambah status `draft` dan `paused` pada enum
 * `customer_subscriptions.status`. Nilai V2 lama dipertahankan; default baru `draft` agar langganan
 * baru tidak langsung aktif. Down: baris `draft` -> `trial`, `paused` -> `active`, default kembali `active`.
 *
 * `MODIFY ... ENUM` adalah sintaks MySQL/MariaDB. Pada driver lain (mis. SQLite) kolom enum Laravel berupa
 * `varchar` + CHECK constraint sehingga ALTER dilewati; data tetap dinormalisasi pada `down()`.
 */
return new class extends Migration
{
    private const WITH_LIFECYCLE = ['draft', 'trial', 'active', 'paused', 'past_due', 'cancelled', 'expired'];

    private const LEGACY = ['trial', 'active', 'past_due', 'cancelled', 'expired'];

    public function up(): void
    {
        $this->setEnum(self::WITH_LIFECYCLE, 'draft');
    }

    public function down(): void
    {
        DB::table('customer_subscriptions')->where('status', 'draft')->update(['status' => 'trial']);
        DB::table('customer_subscriptions')->where('status', 'paused')->update(['status' => 'active']);

        $this->setEnum(self::LEGACY, 'active');
    }

    /**
     * @param  list<string>  $statuses
     */
    private function setEnum(array $statuses, string $default): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $list = implode(',', array_map(fn (string $status): string => "'{$status}'", $statuses));

        DB::statement("ALTER TABLE customer_subscriptions MODIFY status ENUM({$list}) NOT NULL DEFAULT '{$default}'");
    }
};
