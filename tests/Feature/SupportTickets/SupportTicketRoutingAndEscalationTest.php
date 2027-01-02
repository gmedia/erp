<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PortalAccount;
use App\Models\SupportTicket;
use App\Models\SupportTicketAssignmentRule;
use App\Models\SupportTicketEscalation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('support-tickets');

/**
 * @param  list<string>  $permissions
 */
function routingStaffUser(Company $company, ?Branch $branch, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create([
        'user_id' => $user->id,
        'name' => $user->name,
        'email' => $user->email,
    ]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
    ]);

    $permissionIds = collect($permissions)
        ->map(fn (string $name): int => Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id)
        ->all();

    $employee->permissions()->sync($permissionIds);

    return $user;
}

/**
 * @return array{
 *     company: Company,
 *     branch_a: Branch,
 *     branch_b: Branch,
 *     customer_a: Customer,
 *     manager: User,
 *     assignee: User,
 *     escalation_target: User,
 *     branch_a_staff: User,
 * }
 */
function routingWorld(): array
{
    $company = Company::factory()->create([
        'is_active' => true,
        'is_default' => false,
        'portal_enabled' => true,
    ]);
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $customerA = Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
    ]);

    $manager = routingStaffUser($company, null, [
        'support_ticket',
        'support_ticket.create',
        'support_ticket.manage',
        'support_ticket.manage_routing',
        'support_ticket.view_escalations',
    ]);
    $assignee = routingStaffUser($company, $branchA, ['support_ticket']);
    $escalationTarget = routingStaffUser($company, $branchA, ['support_ticket']);
    $branchAStaff = routingStaffUser($company, $branchA, [
        'support_ticket',
        'support_ticket.create',
        'support_ticket.manage',
        'support_ticket.manage_routing',
        'support_ticket.view_escalations',
    ]);

    return [
        'company' => $company,
        'branch_a' => $branchA,
        'branch_b' => $branchB,
        'customer_a' => $customerA,
        'manager' => $manager,
        'assignee' => $assignee,
        'escalation_target' => $escalationTarget,
        'branch_a_staff' => $branchAStaff,
    ];
}

function routingRulePayload(array $overrides): array
{
    return [
        'name' => 'Routing rule',
        'branch_id' => null,
        'category' => null,
        'priority' => null,
        'assignee_id' => null,
        'escalation_target_id' => null,
        'sort_order' => 100,
        'is_active' => true,
        ...$overrides,
    ];
}

afterEach(function (): void {
    Carbon::setTestNow();
});

test('routing rule CRUD enforces permissions and ULID-only binding', function (): void {
    $world = routingWorld();
    Sanctum::actingAs($world['manager'], ['*']);

    $created = postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Billing urgent',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'urgent',
        'assignee_id' => $world['assignee']->id,
        'escalation_target_id' => $world['escalation_target']->id,
        'sort_order' => 10,
    ]))->assertCreated();

    $ulid = $created->json('data.ulid');
    $id = $created->json('data.id');

    expect($ulid)->toBeString()->toHaveLength(26)
        ->and($created->json('data.assignee.name'))->toBe($world['assignee']->name)
        ->and($created->json('data.escalation_target.name'))->toBe($world['escalation_target']->name);

    putJson("/api/support-tickets/assignment-rules/{$ulid}", ['sort_order' => null])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['sort_order']);

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'assignee_id' => $world['assignee']->id,
        'sort_order' => null,
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['sort_order']);

    getJson('/api/support-tickets/assignment-rules')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $ulid);

    getJson("/api/support-tickets/assignment-rules/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.name', 'Billing urgent');

    getJson("/api/support-tickets/assignment-rules/{$id}")->assertNotFound();
    putJson("/api/support-tickets/assignment-rules/{$id}", ['name' => 'Nope'])->assertNotFound();
    deleteJson("/api/support-tickets/assignment-rules/{$id}")->assertNotFound();

    putJson("/api/support-tickets/assignment-rules/{$ulid}", [
        'name' => 'Billing urgent updated',
        'priority' => 'high',
        'is_active' => false,
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Billing urgent updated')
        ->assertJsonPath('data.is_active', false);

    deleteJson("/api/support-tickets/assignment-rules/{$ulid}")->assertOk();
    getJson('/api/support-tickets/assignment-rules')->assertOk()->assertJsonCount(0, 'data');

    $viewer = routingStaffUser($world['company'], null, ['support_ticket']);
    Sanctum::actingAs($viewer, ['*']);
    getJson('/api/support-tickets/assignment-rules')->assertForbidden();
    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'assignee_id' => $world['assignee']->id,
    ]))->assertForbidden();
    getJson('/api/support-tickets/escalations')->assertForbidden();

    $escalationViewer = routingStaffUser($world['company'], null, [
        'support_ticket',
        'support_ticket.view_escalations',
    ]);
    Sanctum::actingAs($escalationViewer, ['*']);
    getJson('/api/support-tickets/escalations')->assertOk();
    getJson('/api/support-tickets/assignment-rules')->assertForbidden();
    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'assignee_id' => $world['assignee']->id,
    ]))->assertForbidden();
});

test('routing rules isolate companies and branches and reject foreign users before validation', function (): void {
    $worldA = routingWorld();
    $worldB = routingWorld();

    Sanctum::actingAs($worldA['manager'], ['*']);

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Foreign branch',
        'branch_id' => $worldB['branch_a']->id,
        'assignee_id' => $worldA['assignee']->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/support-tickets/assignment-rules', [
        'assignee_id' => $worldB['assignee']->id,
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Foreign escalation target',
        'assignee_id' => $worldA['assignee']->id,
        'escalation_target_id' => $worldB['escalation_target']->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    Sanctum::actingAs($worldB['manager'], ['*']);
    $ruleBUlid = postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Company B rule',
        'assignee_id' => $worldB['assignee']->id,
    ]))->assertCreated()->json('data.ulid');

    Sanctum::actingAs($worldA['manager'], ['*']);
    getJson('/api/support-tickets/assignment-rules')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/support-tickets/assignment-rules/{$ruleBUlid}")->assertNotFound();
    putJson("/api/support-tickets/assignment-rules/{$ruleBUlid}", ['name' => 'Hijack'])->assertNotFound();
    deleteJson("/api/support-tickets/assignment-rules/{$ruleBUlid}")->assertNotFound();

    $branchBAssignee = routingStaffUser($worldA['company'], $worldA['branch_b'], ['support_ticket']);
    $branchRuleBUlid = postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Branch B rule',
        'branch_id' => $worldA['branch_b']->id,
        'assignee_id' => $branchBAssignee->id,
    ]))->assertCreated()->json('data.ulid');

    Sanctum::actingAs($worldA['branch_a_staff'], ['*']);
    getJson('/api/support-tickets/assignment-rules')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/support-tickets/assignment-rules/{$branchRuleBUlid}")->assertNotFound();
    putJson("/api/support-tickets/assignment-rules/{$branchRuleBUlid}", ['name' => 'Nope'])->assertNotFound();
    deleteJson("/api/support-tickets/assignment-rules/{$branchRuleBUlid}")->assertNotFound();

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Cross branch',
        'branch_id' => $worldA['branch_b']->id,
        'assignee_id' => $worldA['assignee']->id,
    ]))->assertNotFound();

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Branch B user blocked',
        'assignee_id' => $branchBAssignee->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Own branch',
        'assignee_id' => $worldA['assignee']->id,
    ]))->assertCreated()->assertJsonPath('data.branch_id', $worldA['branch_a']->id);
});

test('auto-assignment honors precedence, sort order, manual assignee, portal tickets, and skips ineligible assignees', function (): void {
    $world = routingWorld();
    $company = $world['company'];

    $wildcardUser = routingStaffUser($company, null, ['support_ticket']);
    $branchOnlyUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);
    $specificUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);
    $tieEarlyUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);
    $tieLateUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);
    $idFirstUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);
    $idSecondUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);
    $goneUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);
    $fallbackUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);

    Sanctum::actingAs($world['manager'], ['*']);

    $createRule = function (array $payload) use ($world): SupportTicketAssignmentRule {
        $ulid = postJson('/api/support-tickets/assignment-rules', routingRulePayload([
            'assignee_id' => $world['assignee']->id,
            ...$payload,
        ]))->assertCreated()->json('data.ulid');

        return SupportTicketAssignmentRule::query()->where('ulid', $ulid)->firstOrFail();
    };

    $createRule([
        'name' => 'Wildcard',
        'assignee_id' => $wildcardUser->id,
        'sort_order' => 1,
    ]);
    $createRule([
        'name' => 'Branch only',
        'branch_id' => $world['branch_a']->id,
        'assignee_id' => $branchOnlyUser->id,
        'sort_order' => 1,
    ]);
    $specificRule = $createRule([
        'name' => 'Branch billing high',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'high',
        'assignee_id' => $specificUser->id,
        'sort_order' => 100,
    ]);

    // Same specificity: lower sort_order wins.
    $createRule([
        'name' => 'Technical late',
        'branch_id' => $world['branch_a']->id,
        'category' => 'technical',
        'priority' => 'normal',
        'assignee_id' => $tieLateUser->id,
        'sort_order' => 20,
    ]);
    $createRule([
        'name' => 'Technical early',
        'branch_id' => $world['branch_a']->id,
        'category' => 'technical',
        'priority' => 'normal',
        'assignee_id' => $tieEarlyUser->id,
        'sort_order' => 10,
    ]);

    // Same specificity and sort_order: lower id wins.
    $createRule([
        'name' => 'Delivery first',
        'branch_id' => $world['branch_a']->id,
        'category' => 'delivery',
        'priority' => 'normal',
        'assignee_id' => $idFirstUser->id,
        'sort_order' => 30,
    ]);
    $createRule([
        'name' => 'Delivery second',
        'branch_id' => $world['branch_a']->id,
        'category' => 'delivery',
        'priority' => 'normal',
        'assignee_id' => $idSecondUser->id,
        'sort_order' => 30,
    ]);

    $createRule([
        'name' => 'Product high ineligible',
        'branch_id' => $world['branch_a']->id,
        'category' => 'product',
        'priority' => 'high',
        'assignee_id' => $goneUser->id,
        'sort_order' => 1,
    ]);
    $createRule([
        'name' => 'Product high fallback',
        'branch_id' => $world['branch_a']->id,
        'category' => 'product',
        'priority' => 'high',
        'assignee_id' => $fallbackUser->id,
        'sort_order' => 200,
    ]);

    // Most specific rule wins even with a higher sort_order.
    $ticketUlid = postJson('/api/support-tickets', [
        'subject' => 'Billing outage',
        'description' => 'Invoice totals are wrong.',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'high',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    $ticket = SupportTicket::query()->where('ulid', $ticketUlid)->firstOrFail();
    expect($ticket->assigned_to_user_id)->toBe($specificUser->id)
        ->and($ticket->assignment_rule_id)->toBe($specificRule->id);

    // sort_order tie-break.
    $tieUlid = postJson('/api/support-tickets', [
        'subject' => 'Technical question',
        'description' => 'How do I export?',
        'branch_id' => $world['branch_a']->id,
        'category' => 'technical',
        'priority' => 'normal',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');
    expect(SupportTicket::query()->where('ulid', $tieUlid)->value('assigned_to_user_id'))->toBe($tieEarlyUser->id);

    // id tie-break.
    $idTieUlid = postJson('/api/support-tickets', [
        'subject' => 'Delivery delay',
        'description' => 'Shipment is late.',
        'branch_id' => $world['branch_a']->id,
        'category' => 'delivery',
        'priority' => 'normal',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');
    expect(SupportTicket::query()->where('ulid', $idTieUlid)->value('assigned_to_user_id'))->toBe($idFirstUser->id);

    // Manual assignee is never overridden.
    $manualUlid = postJson('/api/support-tickets', [
        'subject' => 'Manual assignment',
        'description' => 'Assigned by staff.',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'high',
        'assigned_to_user_id' => $world['assignee']->id,
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');
    $manual = SupportTicket::query()->where('ulid', $manualUlid)->firstOrFail();
    expect($manual->assigned_to_user_id)->toBe($world['assignee']->id)
        ->and($manual->assignment_rule_id)->toBeNull();

    // Rule whose assignee lost eligibility is skipped in favor of the next match.
    $goneEmployee = Employee::query()->where('user_id', $goneUser->id)->firstOrFail();
    Employment::query()->where('employee_id', $goneEmployee->id)->update(['is_current' => false]);

    $fallbackUlid = postJson('/api/support-tickets', [
        'subject' => 'Product defect',
        'description' => 'Item arrived damaged.',
        'branch_id' => $world['branch_a']->id,
        'category' => 'product',
        'priority' => 'high',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');
    expect(SupportTicket::query()->where('ulid', $fallbackUlid)->value('assigned_to_user_id'))->toBe($fallbackUser->id);

    // Customer portal ticket is auto-assigned too.
    $portalAccount = PortalAccount::query()->create([
        'company_id' => $company->id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => $world['customer_a']->id,
        'supplier_id' => null,
        'name' => 'Contact ' . $world['customer_a']->name,
        'email' => 'portal-' . Str::lower(Str::random(8)) . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    app('auth')->forgetGuards();
    $token = postJson('/api/portal/v1/auth/login', [
        'company_code' => $company->code,
        'email' => $portalAccount->email,
        'password' => 'password',
    ])->assertOk()->json('access_token');

    app('auth')->forgetGuards();
    $portalUlid = postJson('/api/portal/v1/customer/support-tickets', [
        'subject' => 'Portal billing issue',
        'description' => 'Invoice copy requested.',
        'category' => 'billing',
        'priority' => 'high',
    ], ['Authorization' => 'Bearer ' . $token])->assertCreated()->json('data.ulid');

    $portalTicket = SupportTicket::query()->where('ulid', $portalUlid)->firstOrFail();
    expect($portalTicket->assigned_to_user_id)->toBe($specificUser->id)
        ->and($portalTicket->assignment_rule_id)->toBe($specificRule->id);
});

test('auto-assignment skips assignees moved to another branch in favor of next eligible rule or fallback', function (): void {
    $world = routingWorld();
    $company = $world['company'];

    $movedUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);
    $fallbackUser = routingStaffUser($company, $world['branch_a'], ['support_ticket']);

    Sanctum::actingAs($world['manager'], ['*']);

    $createRule = function (array $payload) use ($world): SupportTicketAssignmentRule {
        $ulid = postJson('/api/support-tickets/assignment-rules', routingRulePayload([
            'assignee_id' => $world['assignee']->id,
            ...$payload,
        ]))->assertCreated()->json('data.ulid');

        return SupportTicketAssignmentRule::query()->where('ulid', $ulid)->firstOrFail();
    };

    $movedBillingRule = $createRule([
        'name' => 'Billing moved assignee',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'high',
        'assignee_id' => $movedUser->id,
        'sort_order' => 1,
    ]);
    $fallbackBillingRule = $createRule([
        'name' => 'Billing fallback assignee',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'high',
        'assignee_id' => $fallbackUser->id,
        'sort_order' => 200,
    ]);
    $movedTechnicalRule = $createRule([
        'name' => 'Technical moved assignee',
        'branch_id' => $world['branch_a']->id,
        'category' => 'technical',
        'priority' => 'normal',
        'assignee_id' => $movedUser->id,
        'sort_order' => 1,
    ]);

    $movedEmployee = Employee::query()->where('user_id', $movedUser->id)->firstOrFail();
    Employment::query()
        ->where('employee_id', $movedEmployee->id)
        ->where('is_current', true)
        ->update(['branch_id' => $world['branch_b']->id]);

    $billingUlid = postJson('/api/support-tickets', [
        'subject' => 'Branch A billing after transfer',
        'description' => 'Should skip the transferred assignee.',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'high',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    $billingTicket = SupportTicket::query()->where('ulid', $billingUlid)->firstOrFail();
    expect($billingTicket->assigned_to_user_id)->toBe($fallbackUser->id)
        ->and($billingTicket->assignment_rule_id)->toBe($fallbackBillingRule->id)
        ->and($billingTicket->assignment_rule_id)->not->toBe($movedBillingRule->id);

    $technicalUlid = postJson('/api/support-tickets', [
        'subject' => 'Branch A technical after transfer',
        'description' => 'No eligible rule remains.',
        'branch_id' => $world['branch_a']->id,
        'category' => 'technical',
        'priority' => 'normal',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    $technicalTicket = SupportTicket::query()->where('ulid', $technicalUlid)->firstOrFail();
    expect($technicalTicket->assigned_to_user_id)->toBeNull()
        ->and($technicalTicket->assignment_rule_id)->toBeNull()
        ->and($technicalTicket->assignment_rule_id)->not->toBe($movedTechnicalRule->id);
});

test('SLA escalation creates warning and breach records with priority bump, notification, and idempotent reruns', function (): void {
    $t0 = Carbon::parse('2027-02-01 09:00:00');
    Carbon::setTestNow($t0);

    $world = routingWorld();
    Sanctum::actingAs($world['manager'], ['*']);

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Billing normal routing',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'normal',
        'assignee_id' => $world['assignee']->id,
        'escalation_target_id' => $world['escalation_target']->id,
    ]))->assertCreated();

    $ticketUlid = postJson('/api/support-tickets', [
        'subject' => 'Invoice mismatch',
        'description' => 'Invoice total differs from order.',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'normal',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    $ticket = SupportTicket::query()->where('ulid', $ticketUlid)->firstOrFail();
    expect($ticket->assignment_rule_id)->not->toBeNull()
        ->and($ticket->assigned_to_user_id)->toBe($world['assignee']->id);

    // 80% of the 8h first-response SLA.
    Carbon::setTestNow($t0->copy()->addMinutes(384));
    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();

    $warning = SupportTicketEscalation::query()->where('support_ticket_id', $ticket->id)->firstOrFail();
    expect($warning->sla_type)->toBe('response')
        ->and($warning->level)->toBe('warning')
        ->and($warning->escalated_to_user_id)->toBe($world['escalation_target']->id)
        ->and($warning->previous_priority)->toBeNull()
        ->and($warning->new_priority)->toBeNull()
        ->and($warning->idempotency_key)->toBe(sprintf('%d:%d:response:warning', $world['company']->id, $ticket->id));

    $ticket->refresh();
    expect($ticket->escalation_level)->toBe(0)
        ->and($ticket->escalated_at)->toBeNull()
        ->and($ticket->priority)->toBe('normal');

    $targetNotifications = DatabaseNotification::query()
        ->where('notifiable_id', $world['escalation_target']->id)
        ->where('notifiable_type', User::class)
        ->get();
    expect($targetNotifications)->toHaveCount(1)
        ->and($targetNotifications->first()->data['target_url'])->toBe('/support-tickets/' . $ticketUlid);

    // First response deadline breached.
    Carbon::setTestNow($t0->copy()->addHours(8));
    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();

    $breach = SupportTicketEscalation::query()
        ->where('support_ticket_id', $ticket->id)
        ->where('level', 'breach')
        ->where('sla_type', 'response')
        ->firstOrFail();

    expect($breach->previous_priority)->toBe('normal')
        ->and($breach->new_priority)->toBe('high')
        ->and($breach->escalated_to_user_id)->toBe($world['escalation_target']->id)
        ->and($breach->idempotency_key)->toBe(sprintf('%d:%d:response:breach', $world['company']->id, $ticket->id));

    $ticket->refresh();
    expect($ticket->escalation_level)->toBe(1)
        ->and($ticket->priority)->toBe('high')
        ->and($ticket->escalated_at)->not->toBeNull();

    expect(SupportTicketEscalation::query()->where('support_ticket_id', $ticket->id)->count())->toBe(2);
    expect(DatabaseNotification::query()->where('notifiable_id', $world['escalation_target']->id)->count())->toBe(2);

    // Re-run is idempotent.
    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();
    expect(SupportTicketEscalation::query()->where('support_ticket_id', $ticket->id)->count())->toBe(2)
        ->and(DatabaseNotification::query()->where('notifiable_id', $world['escalation_target']->id)->count())->toBe(2);
    expect($ticket->fresh()->escalation_level)->toBe(1);

    // Resolution warning at 80% of the 48h resolution SLA, then breach at 48h.
    Carbon::setTestNow($t0->copy()->addMinutes(2304));
    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();
    expect(SupportTicketEscalation::query()
        ->where('support_ticket_id', $ticket->id)
        ->where('sla_type', 'resolution')
        ->where('level', 'warning')
        ->exists())->toBeTrue();

    Carbon::setTestNow($t0->copy()->addHours(48));
    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();

    $resolutionBreach = SupportTicketEscalation::query()
        ->where('support_ticket_id', $ticket->id)
        ->where('sla_type', 'resolution')
        ->where('level', 'breach')
        ->firstOrFail();
    expect($resolutionBreach->previous_priority)->toBe('high')
        ->and($resolutionBreach->new_priority)->toBe('urgent');

    $ticket->refresh();
    expect($ticket->escalation_level)->toBe(2)
        ->and($ticket->priority)->toBe('urgent');

    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();
    expect(SupportTicketEscalation::query()->where('support_ticket_id', $ticket->id)->count())->toBe(4)
        ->and(DatabaseNotification::query()->where('notifiable_id', $world['escalation_target']->id)->count())->toBe(4);
});

test('SLA escalation resolves manual ticket notification target before bumping priority', function (): void {
    $t0 = Carbon::parse('2027-04-01 09:00:00');
    Carbon::setTestNow($t0);

    $world = routingWorld();
    $targetNormal = routingStaffUser($world['company'], $world['branch_a'], ['support_ticket']);
    $targetHigh = routingStaffUser($world['company'], $world['branch_a'], ['support_ticket']);

    Sanctum::actingAs($world['manager'], ['*']);

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Billing normal target',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'normal',
        'assignee_id' => $world['assignee']->id,
        'escalation_target_id' => $targetNormal->id,
        'sort_order' => 10,
    ]))->assertCreated();

    postJson('/api/support-tickets/assignment-rules', routingRulePayload([
        'name' => 'Billing high target',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'high',
        'assignee_id' => $world['assignee']->id,
        'escalation_target_id' => $targetHigh->id,
        'sort_order' => 10,
    ]))->assertCreated();

    $ticketUlid = postJson('/api/support-tickets', [
        'subject' => 'Manual billing ticket',
        'description' => 'Assigned manually before routing rules apply.',
        'branch_id' => $world['branch_a']->id,
        'category' => 'billing',
        'priority' => 'normal',
        'assigned_to_user_id' => $world['assignee']->id,
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    $ticket = SupportTicket::query()->where('ulid', $ticketUlid)->firstOrFail();
    expect($ticket->assignment_rule_id)->toBeNull()
        ->and($ticket->assigned_to_user_id)->toBe($world['assignee']->id);

    Carbon::setTestNow($t0->copy()->addHours(8));
    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();

    $breach = SupportTicketEscalation::query()
        ->where('support_ticket_id', $ticket->id)
        ->where('sla_type', 'response')
        ->where('level', 'breach')
        ->firstOrFail();

    expect($breach->escalated_to_user_id)->toBe($targetNormal->id)
        ->and($breach->previous_priority)->toBe('normal')
        ->and($breach->new_priority)->toBe('high')
        ->and($ticket->fresh()->priority)->toBe('high');
});

test('deleting an escalated ticket is blocked while non-escalated open tickets remain deletable', function (): void {
    $t0 = Carbon::parse('2027-05-01 09:00:00');
    Carbon::setTestNow($t0);

    $world = routingWorld();
    Sanctum::actingAs($world['manager'], ['*']);

    $escalatedUlid = postJson('/api/support-tickets', [
        'subject' => 'Escalated ticket',
        'description' => 'Has SLA escalation history.',
        'branch_id' => $world['branch_a']->id,
        'priority' => 'normal',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    $ticket = SupportTicket::query()->where('ulid', $escalatedUlid)->firstOrFail();

    Carbon::setTestNow($t0->copy()->addHours(8));
    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();

    $escalation = SupportTicketEscalation::query()->where('support_ticket_id', $ticket->id)->firstOrFail();

    deleteJson("/api/support-tickets/{$escalatedUlid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'support_ticket.has_escalations');

    expect(SupportTicket::query()->whereKey($ticket->id)->exists())->toBeTrue()
        ->and(SupportTicketEscalation::query()->whereKey($escalation->id)->exists())->toBeTrue();

    $plainUlid = postJson('/api/support-tickets', [
        'subject' => 'Plain open ticket',
        'description' => 'No escalation history.',
        'branch_id' => $world['branch_a']->id,
        'priority' => 'normal',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    deleteJson("/api/support-tickets/{$plainUlid}")->assertOk();
    expect(SupportTicket::query()->where('ulid', $plainUlid)->exists())->toBeFalse();
});

test('SLA escalation skips resolved and closed tickets, supports dry-run and company filter', function (): void {
    $t0 = Carbon::parse('2027-03-01 08:00:00');
    Carbon::setTestNow($t0);

    $worldA = routingWorld();
    $worldB = routingWorld();

    Sanctum::actingAs($worldA['manager'], ['*']);
    $resolvedUlid = postJson('/api/support-tickets', [
        'subject' => 'Resolved before breach',
        'description' => 'Already handled.',
        'priority' => 'normal',
    ])->assertCreated()->json('data.ulid');

    $closedUlid = postJson('/api/support-tickets', [
        'subject' => 'Closed before breach',
        'description' => 'Already closed.',
        'priority' => 'normal',
    ])->assertCreated()->json('data.ulid');

    $openAUlid = postJson('/api/support-tickets', [
        'subject' => 'Open company A',
        'description' => 'Still open.',
        'priority' => 'normal',
    ])->assertCreated()->json('data.ulid');

    postJson("/api/support-tickets/{$resolvedUlid}/transition", ['status' => 'resolved'])->assertOk();
    postJson("/api/support-tickets/{$closedUlid}/transition", ['status' => 'closed'])->assertOk();

    Sanctum::actingAs($worldB['manager'], ['*']);
    $openBUlid = postJson('/api/support-tickets', [
        'subject' => 'Open company B',
        'description' => 'Still open in company B.',
        'priority' => 'normal',
    ])->assertCreated()->json('data.ulid');

    Carbon::setTestNow($t0->copy()->addHours(10));

    $resolved = SupportTicket::query()->where('ulid', $resolvedUlid)->firstOrFail();
    $closed = SupportTicket::query()->where('ulid', $closedUlid)->firstOrFail();
    $openA = SupportTicket::query()->where('ulid', $openAUlid)->firstOrFail();
    $openB = SupportTicket::query()->where('ulid', $openBUlid)->firstOrFail();

    $this->artisan('support-tickets:escalate-sla', ['--dry-run' => true])->assertSuccessful();

    expect(SupportTicketEscalation::query()->count())->toBe(0)
        ->and($openA->fresh()->escalation_level)->toBe(0)
        ->and($openB->fresh()->escalation_level)->toBe(0)
        ->and(DatabaseNotification::query()->count())->toBe(0);

    $this->artisan('support-tickets:escalate-sla', ['--company' => (string) $worldA['company']->id])
        ->assertSuccessful();

    expect(SupportTicketEscalation::query()->where('support_ticket_id', $resolved->id)->count())->toBe(0)
        ->and(SupportTicketEscalation::query()->where('support_ticket_id', $closed->id)->count())->toBe(0)
        ->and(SupportTicketEscalation::query()->where('support_ticket_id', $openA->id)->count())->toBe(1)
        ->and(SupportTicketEscalation::query()->where('support_ticket_id', $openB->id)->count())->toBe(0)
        ->and($openA->fresh()->escalation_level)->toBe(1)
        ->and($openB->fresh()->escalation_level)->toBe(0);

    $this->artisan('support-tickets:escalate-sla')->assertSuccessful();
    expect(SupportTicketEscalation::query()->where('support_ticket_id', $openB->id)->count())->toBe(1)
        ->and($openB->fresh()->escalation_level)->toBe(1);

    $this->artisan('support-tickets:escalate-sla', ['--company' => 'invalid'])->assertExitCode(1);
});
