<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

/**
 * Support ticket routing and escalation permissions (#2361). Idempotent and not auto-granted.
 */
return new class extends Migration
{
    private const PARENT = 'support_ticket';

    /** @var array<string, string> */
    private const CHILDREN = [
        'support_ticket.manage_routing' => 'Manage Support Ticket Routing Rules',
        'support_ticket.view_escalations' => 'View Support Ticket Escalations',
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
    }
};
