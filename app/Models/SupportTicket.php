<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Customer support ticket (#2291). Public routes bind strictly on `ulid`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $ticket_number
 * @property int|null $customer_id
 * @property int|null $customer_invoice_id
 * @property int|null $sales_order_id
 * @property int|null $assigned_to_user_id
 * @property int|null $created_by_user_id
 * @property int|null $portal_account_id
 * @property int|null $assignment_rule_id
 * @property int $escalation_level
 * @property Carbon|null $escalated_at
 * @property string $subject
 * @property string $description
 * @property string $category
 * @property string $priority
 * @property string $status
 * @property Carbon $first_response_due_at
 * @property Carbon $resolution_due_at
 * @property Carbon|null $first_responded_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $closed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read Customer|null $customer
 * @property-read CustomerInvoice|null $customerInvoice
 * @property-read SalesOrder|null $salesOrder
 * @property-read User|null $assignee
 * @property-read User|null $creator
 * @property-read PortalAccount|null $portalAccount
 * @property-read SupportTicketAssignmentRule|null $assignmentRule
 * @property-read Collection<int, SupportTicketEscalation> $escalations
 * @property-read Collection<int, SupportTicketComment> $comments
 * @property-read Collection<int, SupportTicketComment> $publicComments
 *
 * @mixin \Eloquent
 */
class SupportTicket extends Model
{
    use HasPublicUlid;

    public const CATEGORY_BILLING = 'billing';

    public const CATEGORY_DELIVERY = 'delivery';

    public const CATEGORY_PRODUCT = 'product';

    public const CATEGORY_TECHNICAL = 'technical';

    public const CATEGORY_GENERAL = 'general';

    /** @var list<string> */
    public const CATEGORIES = [
        self::CATEGORY_BILLING,
        self::CATEGORY_DELIVERY,
        self::CATEGORY_PRODUCT,
        self::CATEGORY_TECHNICAL,
        self::CATEGORY_GENERAL,
    ];

    public const PRIORITY_LOW = 'low';

    public const PRIORITY_NORMAL = 'normal';

    public const PRIORITY_HIGH = 'high';

    public const PRIORITY_URGENT = 'urgent';

    /** @var list<string> */
    public const PRIORITIES = [
        self::PRIORITY_LOW,
        self::PRIORITY_NORMAL,
        self::PRIORITY_HIGH,
        self::PRIORITY_URGENT,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_WAITING_CUSTOMER = 'waiting_customer';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_CLOSED = 'closed';

    /** @var list<string> */
    public const OPEN_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_PROGRESS,
        self::STATUS_WAITING_CUSTOMER,
    ];

    /** @var list<string> */
    public const TERMINAL_STATUSES = [
        self::STATUS_RESOLVED,
        self::STATUS_CLOSED,
    ];

    /** @var list<string> */
    public const STATUSES = [
        ...self::OPEN_STATUSES,
        ...self::TERMINAL_STATUSES,
    ];

    public const SLA_ON_TRACK = 'on_track';

    public const SLA_APPROACHING = 'approaching';

    public const SLA_OVERDUE = 'overdue';

    public const SLA_MET = 'met';

    /** @var list<string> */
    public const SLA_STATES = [
        self::SLA_ON_TRACK,
        self::SLA_APPROACHING,
        self::SLA_OVERDUE,
        self::SLA_MET,
    ];

    /** @var array<string, array{first_response: int, resolution: int}> */
    public const SLA_HOURS = [
        self::PRIORITY_URGENT => ['first_response' => 2, 'resolution' => 8],
        self::PRIORITY_HIGH => ['first_response' => 4, 'resolution' => 24],
        self::PRIORITY_NORMAL => ['first_response' => 8, 'resolution' => 48],
        self::PRIORITY_LOW => ['first_response' => 24, 'resolution' => 72],
    ];

    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        self::STATUS_OPEN => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_WAITING_CUSTOMER,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
        ],
        self::STATUS_IN_PROGRESS => [
            self::STATUS_WAITING_CUSTOMER,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
        ],
        self::STATUS_WAITING_CUSTOMER => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
        ],
        self::STATUS_RESOLVED => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_CLOSED,
        ],
        self::STATUS_CLOSED => [],
    ];

    /** @var list<string> */
    public const RESOURCE_RELATIONS = [
        'branch:id,name',
        'customer:id,ulid,name',
        'customerInvoice:id,ulid,invoice_number',
        'salesOrder:id,ulid,order_number',
        'assignee:id,name',
        'creator:id,name',
        'portalAccount:id,name,email',
        'assignmentRule:id,ulid,name',
    ];

    /** @var list<string> */
    public const DETAIL_RELATIONS = [
        ...self::RESOURCE_RELATIONS,
        'comments.authorUser:id,name',
        'comments.portalAccount:id,name,email',
    ];

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'branch_id',
        'ticket_number',
        'customer_id',
        'customer_invoice_id',
        'sales_order_id',
        'assigned_to_user_id',
        'created_by_user_id',
        'portal_account_id',
        'assignment_rule_id',
        'escalation_level',
        'escalated_at',
        'subject',
        'description',
        'category',
        'priority',
        'status',
        'first_response_due_at',
        'resolution_due_at',
        'first_responded_at',
        'resolved_at',
        'closed_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'branch_id' => 'integer',
        'customer_id' => 'integer',
        'customer_invoice_id' => 'integer',
        'sales_order_id' => 'integer',
        'assigned_to_user_id' => 'integer',
        'created_by_user_id' => 'integer',
        'portal_account_id' => 'integer',
        'assignment_rule_id' => 'integer',
        'escalation_level' => 'integer',
        'escalated_at' => 'datetime',
        'first_response_due_at' => 'datetime',
        'resolution_due_at' => 'datetime',
        'first_responded_at' => 'datetime',
        'resolved_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    /**
     * @return array{first_response_due_at: Carbon, resolution_due_at: Carbon}
     */
    public static function computeSlaDeadlines(string $priority, Carbon $from): array
    {
        $hours = self::SLA_HOURS[$priority] ?? self::SLA_HOURS[self::PRIORITY_NORMAL];

        return [
            'first_response_due_at' => $from->copy()->addHours($hours['first_response']),
            'resolution_due_at' => $from->copy()->addHours($hours['resolution']),
        ];
    }

    public function canTransitionTo(string $targetStatus): bool
    {
        return in_array($targetStatus, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function isResolvedOrClosed(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function slaState(?Carbon $now = null): string
    {
        $now ??= now();

        if ($this->isResolvedOrClosed()) {
            $completedAt = $this->resolved_at ?? $this->closed_at;
            $firstResponseOk = $this->first_responded_at === null || $this->first_responded_at->lte($this->first_response_due_at);
            $resolutionOk = $completedAt !== null && $completedAt->lte($this->resolution_due_at);

            return $firstResponseOk && $resolutionOk ? self::SLA_MET : self::SLA_OVERDUE;
        }

        if ($now->gt($this->resolution_due_at)) {
            return self::SLA_OVERDUE;
        }

        $hours = self::SLA_HOURS[$this->priority] ?? self::SLA_HOURS[self::PRIORITY_NORMAL];
        $targetDue = $this->first_responded_at === null ? $this->first_response_due_at : $this->resolution_due_at;
        $targetHours = $this->first_responded_at === null ? $hours['first_response'] : $hours['resolution'];

        if ($now->gt($targetDue)) {
            return self::SLA_OVERDUE;
        }

        $approachingMinutes = (int) round($targetHours * 60 * 0.25);

        if ($now->gte($targetDue->copy()->subMinutes($approachingMinutes))) {
            return self::SLA_APPROACHING;
        }

        return self::SLA_ON_TRACK;
    }

    /**
     * Filter tickets matching a computed SLA state using portable SQL predicates.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInSlaState(Builder $query, string $state, ?Carbon $now = null): void
    {
        $now ??= now();

        if ($state === self::SLA_MET) {
            $query->whereIn('status', self::TERMINAL_STATUSES)
                ->where(fn (Builder $q) => $q->whereNull('first_responded_at')->orWhereColumn('first_responded_at', '<=', 'first_response_due_at'))
                ->whereRaw('COALESCE(resolved_at, closed_at) <= resolution_due_at');

            return;
        }

        if ($state === self::SLA_OVERDUE) {
            $query->where(function (Builder $outer) use ($now): void {
                $outer->where(function (Builder $open) use ($now): void {
                    $open->whereIn('status', self::OPEN_STATUSES)
                        ->where(fn (Builder $q) => $q
                            ->where('resolution_due_at', '<', $now)
                            ->orWhere(fn (Builder $fr) => $fr->whereNull('first_responded_at')->where('first_response_due_at', '<', $now)));
                })->orWhere(function (Builder $done): void {
                    $done->whereIn('status', self::TERMINAL_STATUSES)
                        ->where(fn (Builder $q) => $q
                            ->whereRaw('COALESCE(resolved_at, closed_at) > resolution_due_at')
                            ->orWhere(fn (Builder $fr) => $fr->whereNotNull('first_responded_at')->whereColumn('first_responded_at', '>', 'first_response_due_at')));
                });
            });

            return;
        }

        if ($state === self::SLA_APPROACHING) {
            $query->whereIn('status', self::OPEN_STATUSES)
                ->where('resolution_due_at', '>=', $now)
                ->where(fn (Builder $q) => $q->whereNotNull('first_responded_at')->orWhere('first_response_due_at', '>=', $now))
                ->where(function (Builder $perPriority) use ($now): void {
                    foreach (self::SLA_HOURS as $priority => $hours) {
                        $frCutoff = $now->copy()->addMinutes((int) round($hours['first_response'] * 60 * 0.25));
                        $resCutoff = $now->copy()->addMinutes((int) round($hours['resolution'] * 60 * 0.25));

                        $perPriority->orWhere(fn (Builder $p) => $p
                            ->where('priority', $priority)
                            ->where(fn (Builder $target) => $target
                                ->where(fn (Builder $fr) => $fr->whereNull('first_responded_at')->where('first_response_due_at', '<=', $frCutoff))
                                ->orWhere(fn (Builder $res) => $res->whereNotNull('first_responded_at')->where('resolution_due_at', '<=', $resCutoff))));
                    }
                });

            return;
        }

        if ($state === self::SLA_ON_TRACK) {
            $query->whereIn('status', self::OPEN_STATUSES)
                ->where('resolution_due_at', '>=', $now)
                ->where(function (Builder $perPriority) use ($now): void {
                    foreach (self::SLA_HOURS as $priority => $hours) {
                        $frCutoff = $now->copy()->addMinutes((int) round($hours['first_response'] * 60 * 0.25));
                        $resCutoff = $now->copy()->addMinutes((int) round($hours['resolution'] * 60 * 0.25));

                        $perPriority->orWhere(fn (Builder $p) => $p
                            ->where('priority', $priority)
                            ->where(fn (Builder $target) => $target
                                ->where(fn (Builder $fr) => $fr->whereNull('first_responded_at')->where('first_response_due_at', '>', $frCutoff))
                                ->orWhere(fn (Builder $res) => $res->whereNotNull('first_responded_at')->where('resolution_due_at', '>', $resCutoff))));
                    }
                });
        }
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function portalAccount(): BelongsTo
    {
        return $this->belongsTo(PortalAccount::class);
    }

    public function assignmentRule(): BelongsTo
    {
        return $this->belongsTo(SupportTicketAssignmentRule::class, 'assignment_rule_id');
    }

    public function escalations(): HasMany
    {
        return $this->hasMany(SupportTicketEscalation::class)->orderBy('id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(SupportTicketComment::class)->orderBy('id');
    }

    public function publicComments(): HasMany
    {
        return $this->hasMany(SupportTicketComment::class)
            ->where('is_internal', false)
            ->orderBy('id');
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
