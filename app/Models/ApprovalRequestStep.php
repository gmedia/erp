<?php

namespace App\Models;

use App\Domain\ApprovalDelegations\ApprovalDelegationAccess;
use Database\Factories\ApprovalRequestStepFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $approval_request_id
 * @property int $approval_flow_step_id
 * @property int $step_order
 * @property string $status
 * @property int|null $acted_by
 * @property int|null $delegated_from
 * @property string|null $action
 * @property string|null $comments
 * @property Carbon|null $acted_at
 * @property Carbon|null $due_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $actor
 * @property-read User|null $delegator
 * @property-read ApprovalFlowStep $flowStep
 * @property-read ApprovalRequest $request
 *
 * @method static Builder<static>|ApprovalRequestStep assignedToUser(int $userId)
 * @method static Builder<static>|ApprovalRequestStep currentRequestStep()
 * @method static \Database\Factories\ApprovalRequestStepFactory factory($count = null, $state = [])
 * @method static Builder<static>|ApprovalRequestStep forActiveRequests()
 * @method static Builder<static>|ApprovalRequestStep newModelQuery()
 * @method static Builder<static>|ApprovalRequestStep newQuery()
 * @method static Builder<static>|ApprovalRequestStep pendingInboxForUser(int $userId)
 * @method static Builder<static>|ApprovalRequestStep query()
 * @method static Builder<static>|ApprovalRequestStep whereActedAt($value)
 * @method static Builder<static>|ApprovalRequestStep whereActedBy($value)
 * @method static Builder<static>|ApprovalRequestStep whereAction($value)
 * @method static Builder<static>|ApprovalRequestStep whereApprovalFlowStepId($value)
 * @method static Builder<static>|ApprovalRequestStep whereApprovalRequestId($value)
 * @method static Builder<static>|ApprovalRequestStep whereComments($value)
 * @method static Builder<static>|ApprovalRequestStep whereCreatedAt($value)
 * @method static Builder<static>|ApprovalRequestStep whereDelegatedFrom($value)
 * @method static Builder<static>|ApprovalRequestStep whereDueAt($value)
 * @method static Builder<static>|ApprovalRequestStep whereId($value)
 * @method static Builder<static>|ApprovalRequestStep whereStatus($value)
 * @method static Builder<static>|ApprovalRequestStep whereStepOrder($value)
 * @method static Builder<static>|ApprovalRequestStep whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class ApprovalRequestStep extends Model
{
    /** @use HasFactory<ApprovalRequestStepFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'approval_request_id', 'approval_flow_step_id', 'step_order', 'status',
        'acted_by', 'delegated_from', 'action', 'comments', 'acted_at', 'due_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'acted_at' => 'datetime',
        'due_at' => 'datetime',
    ];

    /**
     * @var list<string>
     */
    protected $appends = ['is_self_approval'];

    /**
     * Active delegations to $userId grouped by delegator. A null document-type list means all types.
     *
     * @return array<int, list<string>|null>
     */
    private static function activeDelegationsFor(int $userId): array
    {
        $grouped = [];

        ApprovalDelegation::query()
            ->activeForDelegate($userId)
            ->get(['delegator_user_id', 'delegate_user_id', 'approvable_type'])
            // Konsisten dengan ResolveApprovalStepActorAction::delegatorIdsFor(): delegasi lintas perusahaan
            // tidak efektif, sehingga tidak boleh membocorkan inbox perusahaan lain (CWE-200/863).
            ->filter(fn (ApprovalDelegation $delegation): bool => app(ApprovalDelegationAccess::class)->isEffective($delegation, null))
            ->each(function (ApprovalDelegation $delegation) use (&$grouped): void {
                $delegatorId = (int) $delegation->delegator_user_id;

                // A null scope (all document types) wins over any narrower scope for the same delegator.
                if ($delegation->approvable_type === null) {
                    $grouped[$delegatorId] = null;

                    return;
                }

                if (! array_key_exists($delegatorId, $grouped)) {
                    $grouped[$delegatorId] = [];
                }

                if ($grouped[$delegatorId] !== null) {
                    $grouped[$delegatorId][] = $delegation->approvable_type;
                }
            });

        return $grouped;
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }

    public function flowStep(): BelongsTo
    {
        return $this->belongsTo(ApprovalFlowStep::class, 'approval_flow_step_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }

    public function delegator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegated_from');
    }

    public function scopeAssignedToUser(Builder $query, int $userId): Builder
    {
        return $query->whereHas('flowStep', function (Builder $flowStepQuery) use ($userId) {
            $flowStepQuery->where('approver_type', 'user')
                ->where('approver_user_id', $userId);
        });
    }

    public function scopeForActiveRequests(Builder $query): Builder
    {
        return $query->whereHas('request', function (Builder $requestQuery) {
            $requestQuery->whereIn('status', ['pending', 'in_progress']);
        });
    }

    public function scopeCurrentRequestStep(Builder $query): Builder
    {
        return $query->whereHas('request', function (Builder $requestQuery) {
            $requestQuery->whereColumn(
                'approval_requests.current_step_order',
                'approval_request_steps.step_order',
            );
        });
    }

    /**
     * Steps the user can act on right now. Mirrors ResolveApprovalStepActorAction:
     * the submitter may approve their own request when they are the step's approver
     * (self-approval, issue #858), and delegated steps respect the delegation's
     * document-type scope.
     */
    public function scopePendingInboxForUser(Builder $query, int $userId): Builder
    {
        $delegations = self::activeDelegationsFor($userId);

        return $query->where('status', 'pending')
            ->whereHas('request', function (Builder $requestQuery) {
                $requestQuery->whereIn('status', ['pending', 'in_progress'])
                    ->whereColumn(
                        'approval_requests.current_step_order',
                        'approval_request_steps.step_order',
                    );
            })
            ->where(function (Builder $actorQuery) use ($userId, $delegations): void {
                $actorQuery->whereHas('flowStep', function (Builder $flowStepQuery) use ($userId): void {
                    $flowStepQuery->where('approver_type', 'user')
                        ->where('approver_user_id', $userId);
                });

                foreach ($delegations as $delegatorId => $documentTypes) {
                    $actorQuery->orWhere(function (Builder $delegatedQuery) use ($delegatorId, $documentTypes): void {
                        $delegatedQuery->whereHas(
                            'flowStep',
                            fn (Builder $flowStepQuery) => $flowStepQuery
                                ->where('approver_type', 'user')
                                ->where('approver_user_id', $delegatorId),
                        );

                        if ($documentTypes !== null) {
                            $delegatedQuery->whereHas(
                                'request',
                                fn (Builder $requestQuery) => $requestQuery->whereIn('approvable_type', $documentTypes),
                            );
                        }
                    });
                }
            })
            // SoD (EnforcesApprovalSoD): sembunyikan step yang dilarang bagi user ini.
            // Hanya model kontrak yang difilter; model lain tetap memakai perilaku #858.
            // PETUGAS: forbidsSelfApprovalUserIds() tidak bisa diterjemahkan ke SQL secara generik,
            // jadi setiap model kontrak baru WAJIB menambah klausa setara di sini (lihat
            // ResolveApprovalStepActorAction::forbidsSelfApproval sebagai sumber kebenaran).
            ->whereDoesntHave('request', function (Builder $requestQuery) use ($userId): void {
                $requestQuery->where('approvable_type', PettyCashTransaction::class)
                    ->where(function (Builder $sodQuery) use ($userId): void {
                        $sodQuery->where('submitted_by', $userId)
                            ->orWhereIn('approvable_id', PettyCashTransaction::query()
                                ->select('id')
                                ->where('created_by', $userId));
                    });
            })
            // SoD #1093: IntercompanyTransaction dilarang bagi pengaju dan pembuat dokumen.
            ->whereDoesntHave('request', function (Builder $requestQuery) use ($userId): void {
                $requestQuery->where('approvable_type', IntercompanyTransaction::class)
                    ->where(function (Builder $sodQuery) use ($userId): void {
                        $sodQuery->where('submitted_by', $userId)
                            ->orWhereIn('approvable_id', IntercompanyTransaction::query()
                                ->select('intercompany_transactions.id')
                                ->where('intercompany_transactions.created_by', $userId)
                                ->orWhere('intercompany_transactions.submitted_by', $userId));
                    });
            })
            // SoD #1049: CashAdvance & ExpenseClaim juga dilarang bagi pembuat dan karyawan pemohon.
            ->whereDoesntHave('request', function (Builder $requestQuery) use ($userId): void {
                $requestQuery->whereIn('approvable_type', [CashAdvance::class, ExpenseClaim::class])
                    ->where(function (Builder $sodQuery) use ($userId): void {
                        $sodQuery->where('submitted_by', $userId)
                            ->orWhere(function (Builder $inner) use ($userId): void {
                                $inner->where('approvable_type', CashAdvance::class)
                                    ->whereIn('approvable_id', CashAdvance::query()
                                        ->select('cash_advances.id')
                                        ->where('cash_advances.created_by', $userId)
                                        ->orWhereIn('cash_advances.employee_id', Employee::query()
                                            ->select('id')
                                            ->where('user_id', $userId)));
                            })
                            ->orWhere(function (Builder $inner) use ($userId): void {
                                $inner->where('approvable_type', ExpenseClaim::class)
                                    ->whereIn('approvable_id', ExpenseClaim::query()
                                        ->select('expense_claims.id')
                                        ->where('expense_claims.created_by', $userId)
                                        ->orWhereIn('expense_claims.employee_id', Employee::query()
                                            ->select('id')
                                            ->where('user_id', $userId)));
                            });
                    });
            })
            // SoD #1055: PayrollRun dilarang bagi pengaju (request/run) dan karyawan yang dibayar di run tersebut
            // (cocok dengan PayrollRun::forbidsSelfApprovalUserIds()).
            ->whereDoesntHave('request', function (Builder $requestQuery) use ($userId): void {
                $requestQuery->where('approvable_type', PayrollRun::class)
                    ->where(function (Builder $sodQuery) use ($userId): void {
                        $sodQuery->where('submitted_by', $userId)
                            ->orWhereIn('approvable_id', PayrollRun::query()
                                ->select('payroll_runs.id')
                                ->where('payroll_runs.submitted_by', $userId))
                            ->orWhereIn('approvable_id', PayrollItem::query()
                                ->select('payroll_items.payroll_run_id')
                                ->whereIn('payroll_items.employee_id', Employee::query()
                                    ->select('id')
                                    ->where('user_id', $userId)));
                    });
            })
            // SoD #1084: ProductionOrder dilarang bagi pengaju (request/order) dan pembuat order
            // (cocok dengan ProductionOrder::forbidsSelfApprovalUserIds()).
            ->whereDoesntHave('request', function (Builder $requestQuery) use ($userId): void {
                $requestQuery->where('approvable_type', ProductionOrder::class)
                    ->where(function (Builder $sodQuery) use ($userId): void {
                        $sodQuery->where('submitted_by', $userId)
                            ->orWhereIn('approvable_id', ProductionOrder::query()
                                ->select('production_orders.id')
                                ->where('production_orders.submitted_by', $userId)
                                ->orWhere('production_orders.created_by', $userId));
                    });
            })
            // SoD #1180: LeaveRequest & OvertimeRequest dilarang bagi pengaju, pembuat, dan karyawan pemohon
            // (cocok dengan forbidsSelfApprovalUserIds() kedua model).
            ->whereDoesntHave('request', function (Builder $requestQuery) use ($userId): void {
                $requestQuery->whereIn('approvable_type', [LeaveRequest::class, OvertimeRequest::class])
                    ->where(function (Builder $sodQuery) use ($userId): void {
                        $sodQuery->where('submitted_by', $userId);

                        foreach ([LeaveRequest::class => 'leave_requests', OvertimeRequest::class => 'overtime_requests'] as $modelClass => $table) {
                            $sodQuery->orWhere(function (Builder $inner) use ($userId, $modelClass, $table): void {
                                $inner->where('approvable_type', $modelClass)
                                    ->whereIn('approvable_id', $modelClass::query()
                                        ->select("{$table}.id")
                                        ->where("{$table}.created_by", $userId)
                                        ->orWhereIn("{$table}.employee_id", Employee::query()
                                            ->select('id')
                                            ->where('user_id', $userId)));
                            });
                        }
                    });
            })
            // SoD #1083: timesheet proyek dilarang bagi pengaju dan karyawan pemilik timesheet.
            ->whereDoesntHave('request', function (Builder $requestQuery) use ($userId): void {
                $requestQuery->where('approvable_type', ProjectTimesheet::class)
                    ->where(function (Builder $sodQuery) use ($userId): void {
                        $sodQuery->where('submitted_by', $userId)
                            ->orWhereIn('approvable_id', ProjectTimesheet::query()
                                ->select('project_timesheets.id')
                                ->where('project_timesheets.submitted_by', $userId)
                                ->orWhereIn('project_timesheets.employee_id', Employee::query()
                                    ->select('id')
                                    ->where('user_id', $userId)));
                    });
            });
    }

    protected function isSelfApproval(): Attribute
    {
        return Attribute::get(function (): bool {
            if ($this->acted_by === null) {
                return false;
            }

            // Lazy-load the parent request when the caller did not eager-load it
            // (e.g. the approval history endpoint), so the flag is correct everywhere.
            return (int) $this->acted_by === (int) $this->request->submitted_by;
        });
    }
}
