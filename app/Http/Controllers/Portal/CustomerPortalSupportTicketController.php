<?php

namespace App\Http\Controllers\Portal;

use App\Actions\SupportTickets\SupportTicketAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InteractsWithCustomerPortal;
use App\Http\Requests\Portal\StoreCustomerPortalTicketCommentRequest;
use App\Http\Requests\Portal\StoreCustomerPortalTicketRequest;
use App\Models\Customer;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Customer portal support ticket endpoints (#2291).
 *
 * Strictly scoped to `(company_id, customer_id)` of the authenticated PortalAccount.
 * Internal comments (`is_internal = true`) and internal staff identifiers are never returned.
 */
class CustomerPortalSupportTicketController extends Controller
{
    use InteractsWithCustomerPortal;

    public function __construct(
        private readonly SupportTicketAction $tickets,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->portalCompanyId($request);
        $customerId = $this->portalCustomerId($request);
        $status = $request->query('status');
        $search = $request->query('search');

        $tickets = SupportTicket::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->with(['customerInvoice:id,ulid,invoice_number', 'salesOrder:id,ulid,order_number'])
            ->withCount('publicComments')
            ->when(
                is_string($status) && in_array($status, SupportTicket::STATUSES, true),
                fn (Builder $q) => $q->where('status', $status),
            )
            ->when(
                is_string($search) && trim($search) !== '',
                function (Builder $q) use ($search): void {
                    $term = '%' . addcslashes(trim($search), '%_\\') . '%';
                    $q->where(fn (Builder $sub) => $sub
                        ->where('ticket_number', 'like', $term)
                        ->orWhere('subject', 'like', $term));
                },
            )
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json([
            ...$tickets->toArray(),
            'data' => $tickets->getCollection()
                ->map(fn (SupportTicket $ticket): array => $this->serializeTicket($ticket, includeComments: false))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, string $supportTicketUlid): JsonResponse
    {
        $ticket = $this->resolvePortalTicket($request, $supportTicketUlid);
        $ticket->load([
            'customerInvoice:id,ulid,invoice_number',
            'salesOrder:id,ulid,order_number',
            'publicComments.authorUser:id,name',
            'publicComments.portalAccount:id,name',
        ]);

        return response()->json([
            'data' => $this->serializeTicket($ticket, includeComments: true),
        ]);
    }

    public function store(StoreCustomerPortalTicketRequest $request): JsonResponse
    {
        $account = $this->portalAccount($request);
        $companyId = $this->portalCompanyId($request);
        $customerId = $this->portalCustomerId($request);
        $validated = $request->validated();

        $invoiceId = null;
        if (! empty($validated['customer_invoice_ulid'])) {
            $invoiceId = $this->resolvePortalInvoice($request, (string) $validated['customer_invoice_ulid'])->id;
        }

        $salesOrderId = null;
        if (! empty($validated['sales_order_ulid'])) {
            $salesOrderId = $this->resolvePortalSalesOrder($request, (string) $validated['sales_order_ulid'])->id;
        }

        $branchId = Customer::query()->whereKey($customerId)->value('branch_id');

        $ticket = $this->tickets->create(
            data: [
                'customer_id' => $customerId,
                'customer_invoice_id' => $invoiceId,
                'sales_order_id' => $salesOrderId,
                'subject' => $validated['subject'],
                'description' => $validated['description'],
                'category' => $validated['category'] ?? SupportTicket::CATEGORY_GENERAL,
                'priority' => $validated['priority'] ?? SupportTicket::PRIORITY_NORMAL,
            ],
            companyId: $companyId,
            branchId: $branchId !== null ? (int) $branchId : null,
            portalAccount: $account,
        );

        $ticket->load([
            'customerInvoice:id,ulid,invoice_number',
            'salesOrder:id,ulid,order_number',
            'publicComments',
        ]);

        return response()->json([
            'data' => $this->serializeTicket($ticket, includeComments: true),
        ], 201);
    }

    public function storeComment(StoreCustomerPortalTicketCommentRequest $request, string $supportTicketUlid): JsonResponse
    {
        $ticket = $this->resolvePortalTicket($request, $supportTicketUlid);
        $account = $this->portalAccount($request);

        $comment = $this->tickets->addCustomerComment(
            ticket: $ticket,
            account: $account,
            body: (string) $request->validated('body'),
        );
        $comment->load('portalAccount:id,name');

        return response()->json([
            'data' => $this->serializeComment($comment),
        ], 201);
    }

    private function resolvePortalTicket(Request $request, string $supportTicketUlid): SupportTicket
    {
        $ulid = strtolower(trim($supportTicketUlid));

        if (! Str::isUlid($ulid)) {
            throw $this->portalNotFound();
        }

        $ticket = SupportTicket::query()
            ->where('company_id', $this->portalCompanyId($request))
            ->where('customer_id', $this->portalCustomerId($request))
            ->where('ulid', $ulid)
            ->first();

        if ($ticket === null) {
            throw $this->portalNotFound();
        }

        return $ticket;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTicket(SupportTicket $ticket, bool $includeComments): array
    {
        $data = [
            'ulid' => $ticket->ulid,
            'ticket_number' => $ticket->ticket_number,
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'category' => $ticket->category,
            'priority' => $ticket->priority,
            'status' => $ticket->status,
            'sla_state' => $ticket->slaState(),
            'first_response_due_at' => $ticket->first_response_due_at->toIso8601String(),
            'resolution_due_at' => $ticket->resolution_due_at->toIso8601String(),
            'first_responded_at' => $ticket->first_responded_at?->toIso8601String(),
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'closed_at' => $ticket->closed_at?->toIso8601String(),
            'customer_invoice' => $ticket->customerInvoice ? [
                'ulid' => $ticket->customerInvoice->ulid,
                'invoice_number' => $ticket->customerInvoice->invoice_number,
            ] : null,
            'sales_order' => $ticket->salesOrder ? [
                'ulid' => $ticket->salesOrder->ulid,
                'order_number' => $ticket->salesOrder->order_number,
            ] : null,
            'comments_count' => $includeComments
                ? $ticket->publicComments->count()
                : (int) ($ticket->getAttribute('public_comments_count') ?? 0),
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
        ];

        if ($includeComments) {
            $data['comments'] = $ticket->publicComments
                ->map(fn (SupportTicketComment $comment): array => $this->serializeComment($comment))
                ->values()
                ->all();
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeComment(SupportTicketComment $comment): array
    {
        return [
            'ulid' => $comment->ulid,
            'author_type' => $comment->author_type,
            'author_name' => $comment->author_type === SupportTicketComment::AUTHOR_STAFF
                ? $comment->authorUser?->name
                : $comment->portalAccount?->name,
            'body' => $comment->body,
            'created_at' => $comment->created_at?->toIso8601String(),
        ];
    }
}
