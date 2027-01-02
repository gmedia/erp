<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\PortalAccount;
use App\Models\SalesOrder;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
function supportTicketStaff(Company $company, ?Branch $branch, array $permissions): User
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
 *     customer_b: Customer,
 *     fiscal_year: FiscalYear,
 *     warehouse_a: Warehouse,
 *     staff: User,
 * }
 */
function supportTicketWorld(bool $portalEnabled = true): array
{
    $company = Company::factory()->create([
        'is_active' => true,
        'is_default' => false,
        'portal_enabled' => $portalEnabled,
    ]);
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $customerA = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
    $customerB = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branchB->id]);
    $fiscalYear = FiscalYear::factory()->create();
    $warehouseA = Warehouse::factory()->create(['branch_id' => $branchA->id]);
    $staff = supportTicketStaff($company, null, [
        'support_ticket',
        'support_ticket.create',
        'support_ticket.manage',
    ]);

    return [
        'company' => $company,
        'branch_a' => $branchA,
        'branch_b' => $branchB,
        'customer_a' => $customerA,
        'customer_b' => $customerB,
        'fiscal_year' => $fiscalYear,
        'warehouse_a' => $warehouseA,
        'staff' => $staff,
    ];
}

function supportTicketPortalAccount(Company $company, Customer $customer): PortalAccount
{
    return PortalAccount::query()->create([
        'company_id' => $company->id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => $customer->id,
        'supplier_id' => null,
        'name' => 'Contact ' . $customer->name,
        'email' => 'portal-' . Str::lower(Str::random(8)) . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);
}

function supportTicketPortalToken(Company $company, PortalAccount $account): string
{
    app('auth')->forgetGuards();

    return postJson('/api/portal/v1/auth/login', [
        'company_code' => $company->code,
        'email' => $account->email,
        'password' => 'password',
    ])->assertOk()->json('access_token');
}

function supportTicketInvoiceFor(Company $company, Branch $branch, FiscalYear $fiscalYear, Customer $customer, string $status = 'sent'): CustomerInvoice
{
    return CustomerInvoice::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-' . strtoupper(Str::random(8)),
        'status' => $status,
        'invoice_date' => now()->subDays(2)->toDateString(),
        'due_date' => now()->addDays(10)->toDateString(),
        'currency' => 'IDR',
        'subtotal' => '100000.00',
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => '100000.00',
        'amount_received' => '0.00',
        'credit_note_amount' => '0.00',
        'amount_due' => '100000.00',
    ]);
}

function supportTicketOrderFor(Company $company, Branch $branch, Warehouse $warehouse, Customer $customer, string $status = SalesOrder::STATUS_CONFIRMED): SalesOrder
{
    return SalesOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'default_warehouse_id' => $warehouse->id,
        'order_number' => 'SO-' . strtoupper(Str::random(8)),
        'order_date' => now()->subDays(1)->toDateString(),
        'status' => $status,
        'currency' => 'IDR',
        'subtotal' => '200000.00',
        'discount_amount' => '0.00',
        'tax_amount' => '0.00',
        'grand_total' => '200000.00',
        'billed_amount' => '0.00',
    ]);
}

afterEach(function (): void {
    Carbon::setTestNow();
});

test('enforces support ticket permissions for view, create, and manage', function (): void {
    $world = supportTicketWorld();

    // Unauthenticated
    getJson('/api/support-tickets')->assertUnauthorized();

    // No permissions
    $noPerm = supportTicketStaff($world['company'], null, []);
    Sanctum::actingAs($noPerm, ['*']);
    getJson('/api/support-tickets')->assertForbidden();
    postJson('/api/support-tickets', ['subject' => 'Test', 'description' => 'Desc'])->assertForbidden();

    // Create with full staff
    Sanctum::actingAs($world['staff'], ['*']);
    $ulid = postJson('/api/support-tickets', [
        'subject' => 'Billing question',
        'description' => 'Need clarification on invoice line.',
        'category' => 'billing',
        'priority' => 'high',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    // View-only user
    $viewer = supportTicketStaff($world['company'], null, ['support_ticket']);
    Sanctum::actingAs($viewer, ['*']);
    getJson('/api/support-tickets')->assertOk()->assertJsonCount(1, 'data');
    getJson("/api/support-tickets/{$ulid}")->assertOk();
    postJson('/api/support-tickets', ['subject' => 'Blocked', 'description' => 'Blocked'])->assertForbidden();
    putJson("/api/support-tickets/{$ulid}", ['subject' => 'Blocked'])->assertForbidden();
    deleteJson("/api/support-tickets/{$ulid}")->assertForbidden();
    postJson("/api/support-tickets/{$ulid}/transition", ['status' => 'in_progress'])->assertForbidden();
    postJson("/api/support-tickets/{$ulid}/comments", ['body' => 'Blocked'])->assertForbidden();

    // Create-only user
    $creator = supportTicketStaff($world['company'], null, ['support_ticket', 'support_ticket.create']);
    Sanctum::actingAs($creator, ['*']);
    $secondUlid = postJson('/api/support-tickets', [
        'subject' => 'Order delivery issue',
        'description' => 'Package delayed.',
        'category' => 'delivery',
    ])->assertCreated()->json('data.ulid');

    putJson("/api/support-tickets/{$secondUlid}", ['subject' => 'Blocked'])->assertForbidden();
    postJson("/api/support-tickets/{$secondUlid}/comments", ['body' => 'Blocked'])->assertForbidden();
});

test('binds staff support ticket routes strictly by ULID without numeric fallback', function (): void {
    $world = supportTicketWorld();
    Sanctum::actingAs($world['staff'], ['*']);

    $response = postJson('/api/support-tickets', [
        'subject' => 'ULID binding check',
        'description' => 'Numeric id must return 404.',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated();

    $id = $response->json('data.id');
    $ulid = $response->json('data.ulid');

    expect($ulid)->toBeString()->toHaveLength(26);
    getJson("/api/support-tickets/{$ulid}")->assertOk();
    getJson("/api/support-tickets/{$id}")->assertNotFound();
    putJson("/api/support-tickets/{$id}", ['subject' => 'Nope'])->assertNotFound();
    deleteJson("/api/support-tickets/{$id}")->assertNotFound();
});

test('isolates tickets across companies and rejects foreign write references before validation', function (): void {
    $worldA = supportTicketWorld();
    $worldB = supportTicketWorld();

    $invoiceB = supportTicketInvoiceFor($worldB['company'], $worldB['branch_a'], $worldB['fiscal_year'], $worldB['customer_a']);
    $orderB = supportTicketOrderFor($worldB['company'], $worldB['branch_a'], $worldB['warehouse_a'], $worldB['customer_a']);

    // Create ticket in company B
    Sanctum::actingAs($worldB['staff'], ['*']);
    $ticketBUlid = postJson('/api/support-tickets', [
        'subject' => 'Company B Ticket',
        'description' => 'Should stay invisible to Company A.',
        'customer_id' => $worldB['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    // Switch to company A
    Sanctum::actingAs($worldA['staff'], ['*']);
    getJson('/api/support-tickets')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/support-tickets/{$ticketBUlid}")->assertNotFound();
    putJson("/api/support-tickets/{$ticketBUlid}", ['subject' => 'Hijack'])->assertNotFound();
    deleteJson("/api/support-tickets/{$ticketBUlid}")->assertNotFound();
    postJson("/api/support-tickets/{$ticketBUlid}/transition", ['status' => 'closed'])->assertNotFound();
    postJson("/api/support-tickets/{$ticketBUlid}/comments", ['body' => 'Nope'])->assertNotFound();

    // Anti-oracle 403 before validation on foreign references (even with empty subject)
    postJson('/api/support-tickets', ['customer_id' => $worldB['customer_a']->id])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/support-tickets', ['customer_invoice_id' => $invoiceB->id])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/support-tickets', ['sales_order_id' => $orderB->id])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/support-tickets', ['assigned_to_user_id' => $worldB['staff']->id])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('isolates tickets across branches for branch-scoped staff', function (): void {
    $world = supportTicketWorld();
    $branchAStaff = supportTicketStaff($world['company'], $world['branch_a'], [
        'support_ticket',
        'support_ticket.create',
        'support_ticket.manage',
    ]);

    Sanctum::actingAs($world['staff'], ['*']);
    $ticketBUlid = postJson('/api/support-tickets', [
        'subject' => 'Branch B Ticket',
        'description' => 'Hidden from branch A staff.',
        'branch_id' => $world['branch_b']->id,
        'customer_id' => $world['customer_b']->id,
    ])->assertCreated()->json('data.ulid');

    Sanctum::actingAs($branchAStaff, ['*']);
    getJson('/api/support-tickets')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/support-tickets/{$ticketBUlid}")->assertNotFound();
    postJson('/api/support-tickets', [
        'branch_id' => $world['branch_b']->id,
        'subject' => 'Cross branch',
        'description' => 'Must 404.',
    ])->assertNotFound();

    postJson('/api/support-tickets', [
        'customer_id' => $world['customer_b']->id,
        'subject' => 'Cross branch customer',
        'description' => 'Must 422.',
    ])->assertUnprocessable()->assertJsonValidationErrors(['customer_id']);

    $ticketAUlid = postJson('/api/support-tickets', [
        'subject' => 'Branch A Ticket',
        'description' => 'Visible in branch A.',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->assertJsonPath('data.branch_id', $world['branch_a']->id)->json('data.ulid');

    getJson('/api/support-tickets')->assertOk()->assertJsonCount(1, 'data');
    getJson("/api/support-tickets/{$ticketAUlid}")->assertOk();
});

test('rejects assignee outside company or branch and users without employee records', function (): void {
    $world = supportTicketWorld();
    $branchAStaff = supportTicketStaff($world['company'], $world['branch_a'], [
        'support_ticket',
        'support_ticket.create',
        'support_ticket.manage',
    ]);
    $sameBranchUser = supportTicketStaff($world['company'], $world['branch_a'], ['support_ticket']);
    $otherBranchUser = supportTicketStaff($world['company'], $world['branch_b'], ['support_ticket']);
    $noEmployeeUser = User::factory()->create();
    $allBranchesStaff = supportTicketStaff($world['company'], $world['branch_a'], [
        'support_ticket',
        'support_ticket.create',
        'support_ticket.manage',
        'view_all_branches',
    ]);

    Sanctum::actingAs($branchAStaff, ['*']);

    foreach ([$noEmployeeUser, $otherBranchUser] as $assignee) {
        postJson('/api/support-tickets', [
            'subject' => 'Blocked assignee',
            'description' => 'Assignee must be visible to the active company and branch.',
            'assigned_to_user_id' => $assignee->id,
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    postJson('/api/support-tickets', [
        'subject' => 'Same branch assignee',
        'description' => 'Allowed.',
        'assigned_to_user_id' => $sameBranchUser->id,
    ])->assertCreated();

    Sanctum::actingAs($allBranchesStaff, ['*']);

    postJson('/api/support-tickets', [
        'subject' => 'All branches assignee',
        'description' => 'Allowed for view_all_branches.',
        'assigned_to_user_id' => $otherBranchUser->id,
    ])->assertCreated();
});

test('validates invoice and order customer consistency and auto-fills customer when omitted', function (): void {
    $world = supportTicketWorld();
    $otherCustomer = Customer::factory()->create(['company_id' => $world['company']->id, 'branch_id' => $world['branch_a']->id]);
    $invoiceA = supportTicketInvoiceFor($world['company'], $world['branch_a'], $world['fiscal_year'], $world['customer_a']);
    $orderA = supportTicketOrderFor($world['company'], $world['branch_a'], $world['warehouse_a'], $world['customer_a']);

    Sanctum::actingAs($world['staff'], ['*']);

    postJson('/api/support-tickets', [
        'subject' => 'Mismatch invoice',
        'description' => 'Should fail validation.',
        'customer_id' => $otherCustomer->id,
        'customer_invoice_id' => $invoiceA->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['customer_invoice_id']);

    postJson('/api/support-tickets', [
        'subject' => 'Mismatch order',
        'description' => 'Should fail validation.',
        'customer_id' => $otherCustomer->id,
        'sales_order_id' => $orderA->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['sales_order_id']);

    postJson('/api/support-tickets', [
        'subject' => 'Auto-fill from invoice',
        'description' => 'Customer derived from linked invoice.',
        'customer_invoice_id' => $invoiceA->id,
    ])->assertCreated()->assertJsonPath('data.customer_id', $world['customer_a']->id);
});

test('computes SLA deadlines by priority, SLA states, and SQL filters accurately', function (): void {
    $baseTime = Carbon::parse('2027-01-10 09:00:00');
    Carbon::setTestNow($baseTime);

    $world = supportTicketWorld();
    Sanctum::actingAs($world['staff'], ['*']);

    $expectedHours = [
        'urgent' => [2, 8],
        'high' => [4, 24],
        'normal' => [8, 48],
        'low' => [24, 72],
    ];

    $ulids = [];
    foreach ($expectedHours as $priority => [$frHours, $resHours]) {
        $resp = postJson('/api/support-tickets', [
            'subject' => "Priority {$priority}",
            'description' => 'SLA check',
            'priority' => $priority,
            'customer_id' => $world['customer_a']->id,
        ])->assertCreated();

        expect(Carbon::parse($resp->json('data.first_response_due_at'))->equalTo($baseTime->copy()->addHours($frHours)))->toBeTrue();
        expect(Carbon::parse($resp->json('data.resolution_due_at'))->equalTo($baseTime->copy()->addHours($resHours)))->toBeTrue();
        expect($resp->json('data.sla_state'))->toBe('on_track');

        $ulids[$priority] = $resp->json('data.ulid');
    }

    // Move +90m: urgent (2h FR) has 30m remaining = 25% => approaching; others still on_track
    Carbon::setTestNow($baseTime->copy()->addMinutes(90));
    getJson("/api/support-tickets/{$ulids['urgent']}")->assertOk()->assertJsonPath('data.sla_state', 'approaching');
    getJson('/api/support-tickets?sla_state=approaching')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/support-tickets?sla_state=on_track')->assertOk()->assertJsonCount(3, 'data');

    // Reply publicly to urgent ticket -> first_responded_at set, now tracking 8h resolution (6.5h left = on_track)
    postJson("/api/support-tickets/{$ulids['urgent']}/comments", [
        'body' => 'We are investigating this right away.',
        'is_internal' => false,
    ])->assertCreated();
    getJson("/api/support-tickets/{$ulids['urgent']}")->assertOk()->assertJsonPath('data.sla_state', 'on_track');

    // Resolve urgent ticket before 8h -> met
    postJson("/api/support-tickets/{$ulids['urgent']}/transition", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('data.sla_state', 'met');
    getJson('/api/support-tickets?sla_state=met')->assertOk()->assertJsonCount(1, 'data');

    // Move +5h: high (4h FR, unresponded) is overdue
    Carbon::setTestNow($baseTime->copy()->addHours(5));
    getJson("/api/support-tickets/{$ulids['high']}")->assertOk()->assertJsonPath('data.sla_state', 'overdue');
    getJson('/api/support-tickets?sla_state=overdue')->assertOk()->assertJsonCount(1, 'data');
});

test('records first_responded_at only on the first non-internal staff reply', function (): void {
    $t0 = Carbon::parse('2027-01-12 08:00:00');
    Carbon::setTestNow($t0);

    $world = supportTicketWorld();
    Sanctum::actingAs($world['staff'], ['*']);

    $ulid = postJson('/api/support-tickets', [
        'subject' => 'Reply timing test',
        'description' => 'Check internal vs public replies.',
        'customer_id' => $world['customer_a']->id,
    ])->assertCreated()->json('data.ulid');

    // Internal note does NOT set first_responded_at
    Carbon::setTestNow($t0->copy()->addMinutes(15));
    postJson("/api/support-tickets/{$ulid}/comments", [
        'body' => 'Internal triage note.',
        'is_internal' => true,
    ])->assertCreated()->assertJsonPath('data.is_internal', true);

    getJson("/api/support-tickets/{$ulid}")->assertOk()->assertJsonPath('data.first_responded_at', null);

    // First public reply DOES set first_responded_at
    $firstReplyAt = $t0->copy()->addMinutes(45);
    Carbon::setTestNow($firstReplyAt);
    postJson("/api/support-tickets/{$ulid}/comments", [
        'body' => 'Public response #1.',
        'is_internal' => false,
    ])->assertCreated();

    $recorded = getJson("/api/support-tickets/{$ulid}")->assertOk()->json('data.first_responded_at');
    expect(Carbon::parse($recorded)->equalTo($firstReplyAt))->toBeTrue();

    // Second public reply does NOT overwrite first_responded_at
    Carbon::setTestNow($t0->copy()->addHours(2));
    postJson("/api/support-tickets/{$ulid}/comments", [
        'body' => 'Public response #2.',
        'is_internal' => false,
    ])->assertCreated();

    $stillSame = getJson("/api/support-tickets/{$ulid}")->assertOk()->json('data.first_responded_at');
    expect(Carbon::parse($stillSame)->equalTo($firstReplyAt))->toBeTrue();
});

test('enforces ticket lifecycle transitions, open-only deletion, and closed immutability', function (): void {
    $world = supportTicketWorld();
    Sanctum::actingAs($world['staff'], ['*']);

    // Open ticket can be deleted
    $deletableUlid = postJson('/api/support-tickets', [
        'subject' => 'Delete me',
        'description' => 'Still open.',
    ])->assertCreated()->json('data.ulid');
    deleteJson("/api/support-tickets/{$deletableUlid}")->assertOk();
    expect(SupportTicket::query()->where('ulid', $deletableUlid)->exists())->toBeFalse();

    // Main lifecycle ticket
    $ulid = postJson('/api/support-tickets', [
        'subject' => 'Lifecycle test',
        'description' => 'Step through states.',
    ])->assertCreated()->json('data.ulid');

    postJson("/api/support-tickets/{$ulid}/transition", ['status' => 'open'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'support_ticket.invalid_transition');

    postJson("/api/support-tickets/{$ulid}/transition", ['status' => 'in_progress'])
        ->assertOk()
        ->assertJsonPath('data.status', 'in_progress');

    deleteJson("/api/support-tickets/{$ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'support_ticket.only_open_deletable');

    postJson("/api/support-tickets/{$ulid}/transition", ['status' => 'waiting_customer'])
        ->assertOk()
        ->assertJsonPath('data.status', 'waiting_customer');

    $resolved = postJson("/api/support-tickets/{$ulid}/transition", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('data.status', 'resolved');
    expect($resolved->json('data.resolved_at'))->not->toBeNull();

    // Reopen clears resolved_at
    $reopened = postJson("/api/support-tickets/{$ulid}/transition", ['status' => 'in_progress'])
        ->assertOk()
        ->assertJsonPath('data.status', 'in_progress');
    expect($reopened->json('data.resolved_at'))->toBeNull();

    // Close locks edits, replies, and further transitions
    $closed = postJson("/api/support-tickets/{$ulid}/transition", ['status' => 'closed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'closed');
    expect($closed->json('data.closed_at'))->not->toBeNull();
    expect($closed->json('data.resolved_at'))->not->toBeNull();

    postJson("/api/support-tickets/{$ulid}/transition", ['status' => 'in_progress'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'support_ticket.invalid_transition');

    putJson("/api/support-tickets/{$ulid}", ['subject' => 'Nope'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'support_ticket.closed');

    postJson("/api/support-tickets/{$ulid}/comments", ['body' => 'Nope'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'support_ticket.closed');
});

test('scopes customer portal tickets strictly and never leaks internal notes or other customers', function (): void {
    $world = supportTicketWorld();
    $accountA = supportTicketPortalAccount($world['company'], $world['customer_a']);
    $accountB = supportTicketPortalAccount($world['company'], $world['customer_b']);
    $invoiceA = supportTicketInvoiceFor($world['company'], $world['branch_a'], $world['fiscal_year'], $world['customer_a']);
    $invoiceB = supportTicketInvoiceFor($world['company'], $world['branch_b'], $world['fiscal_year'], $world['customer_b']);
    $orderA = supportTicketOrderFor($world['company'], $world['branch_a'], $world['warehouse_a'], $world['customer_a']);

    // Staff token cannot access portal ticket endpoints
    $staffPat = $world['staff']->createToken('internal', ['*']);
    getJson('/api/portal/v1/customer/support-tickets', ['Authorization' => 'Bearer ' . $staffPat->plainTextToken])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'portal.external_account_required');

    // Customer A creates ticket via portal linked to own invoice and sales order
    $tokenA = supportTicketPortalToken($world['company'], $accountA);
    $headersA = ['Authorization' => 'Bearer ' . $tokenA];

    // Customer A cannot link Customer B's invoice
    postJson('/api/portal/v1/customer/support-tickets', [
        'subject' => 'Wrong invoice',
        'description' => 'Cross customer attempt.',
        'customer_invoice_ulid' => $invoiceB->ulid,
    ], $headersA)->assertNotFound();

    // Portal token rejected on staff endpoint
    app('auth')->forgetGuards();
    getJson('/api/support-tickets', $headersA)->assertForbidden();

    app('auth')->forgetGuards();
    $created = postJson('/api/portal/v1/customer/support-tickets', [
        'subject' => 'Invoice copy needed',
        'description' => 'Please share receipt details.',
        'category' => 'billing',
        'priority' => 'high',
        'customer_invoice_ulid' => $invoiceA->ulid,
        'sales_order_ulid' => $orderA->ulid,
    ], $headersA)->assertCreated();

    $ticketUlid = $created->json('data.ulid');
    expect($created->json('data.customer_invoice.ulid'))->toBe($invoiceA->ulid);
    expect($created->json('data.sales_order.ulid'))->toBe($orderA->ulid);
    expect($created->json('data'))->not->toHaveKey('assigned_to_user_id');

    // Customer reply does not set first_responded_at and ignores any is_internal flag
    postJson("/api/portal/v1/customer/support-tickets/{$ticketUlid}/comments", [
        'body' => 'Adding follow-up info.',
        'is_internal' => true,
    ], $headersA)->assertCreated()->assertJsonMissingPath('data.is_internal');

    $ticket = SupportTicket::query()->where('ulid', $ticketUlid)->firstOrFail();
    expect($ticket->first_responded_at)->toBeNull();
    expect($ticket->comments()->firstOrFail()->is_internal)->toBeFalse();

    // Staff adds internal note and public reply
    app('auth')->forgetGuards();
    Sanctum::actingAs($world['staff'], ['*']);
    postJson("/api/support-tickets/{$ticketUlid}/comments", [
        'body' => 'SECRET_INTERNAL_NOTE_DO_NOT_LEAK',
        'is_internal' => true,
    ])->assertCreated();
    postJson("/api/support-tickets/{$ticketUlid}/comments", [
        'body' => 'Visible staff reply.',
        'is_internal' => false,
    ])->assertCreated();

    // Portal customer A sees public reply + own reply, NEVER internal note
    app('auth')->forgetGuards();
    $portalDetail = getJson("/api/portal/v1/customer/support-tickets/{$ticketUlid}", $headersA)->assertOk();
    $bodies = collect($portalDetail->json('data.comments'))->pluck('body')->all();
    expect($bodies)->toBe(['Adding follow-up info.', 'Visible staff reply.']);
    expect($portalDetail->json('data.comments_count'))->toBe(2);
    expect(json_encode($portalDetail->json()))->not->toContain('SECRET_INTERNAL_NOTE_DO_NOT_LEAK');
    expect($portalDetail->json('data.comments.0'))->not->toHaveKey('is_internal');
    expect($portalDetail->json('data.comments.1'))->not->toHaveKey('author_user_id');

    // Numeric id rejected on portal
    getJson("/api/portal/v1/customer/support-tickets/{$ticket->id}", $headersA)->assertNotFound();

    // Customer B cannot see or reply to Customer A's ticket
    $tokenB = supportTicketPortalToken($world['company'], $accountB);
    $headersB = ['Authorization' => 'Bearer ' . $tokenB];
    getJson('/api/portal/v1/customer/support-tickets', $headersB)->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/portal/v1/customer/support-tickets/{$ticketUlid}", $headersB)->assertNotFound();
    postJson("/api/portal/v1/customer/support-tickets/{$ticketUlid}/comments", ['body' => 'Intrude'], $headersB)->assertNotFound();
});
