<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Support ticket permissions (#2291). Idempotent and not auto-granted to any role or preset.
 */
return new class extends Migration
{
    private const PARENT = 'support_ticket';

    /** @var array<string, string> */
    private const CHILDREN = [
        'support_ticket.create' => 'Create Support Tickets',
        'support_ticket.manage' => 'Manage Support Tickets',
    ];

    public function up(): void
    {
        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PARENT],
            ['display_name' => 'Support Tickets', 'parent_id' => null],
        );

        foreach (self::CHILDREN as $name => $displayName) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $displayName, 'parent_id' => $parent->id],
            );
        }
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_keys(self::CHILDREN))->delete();
        Permission::query()->where('name', self::PARENT)->delete();
    }
};
