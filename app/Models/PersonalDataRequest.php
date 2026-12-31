<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Support\Privacy\PersonalDataRequestSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Permintaan data pribadi: akses, perbaikan, atau penghapusan (#2263).
 *
 * Tidak memakai LogsFinancialActivity: pelaku dan waktu setiap langkah ada di baris ini, dan audit log tidak boleh
 * menyimpan salinan kedua nama dan kontak pemohon.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $request_number
 * @property string $type
 * @property string $subject_type
 * @property int $subject_id
 * @property string $subject_ulid
 * @property string $status
 * @property string $requester_relation
 * @property string|null $requester_name
 * @property string|null $requester_contact
 * @property string|null $description
 * @property Carbon $received_at
 * @property Carbon $due_at
 * @property int|null $registered_by
 * @property Carbon|null $verified_at
 * @property int|null $verified_by
 * @property string|null $verification_note
 * @property Carbon|null $approved_at
 * @property int|null $approved_by
 * @property bool $documents_archived
 * @property Carbon|null $exported_at
 * @property int|null $exported_by
 * @property Carbon|null $completed_at
 * @property int|null $completed_by
 * @property string|null $completion_note
 * @property Carbon|null $rejected_at
 * @property int|null $rejected_by
 * @property string|null $rejection_reason
 * @property Carbon|null $notified_at
 * @property int|null $notified_by
 * @property array<string, mixed>|null $result
 * @property list<array{disk: string, path: string}>|null $pending_files
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read User|null $registrar
 * @property-read User|null $verifier
 * @property-read User|null $approver
 * @property-read User|null $exporter
 * @property-read User|null $completer
 * @property-read User|null $rejecter
 * @property-read User|null $notifier
 */
class PersonalDataRequest extends Model
{
    use HasPublicUlid;

    public const TYPE_ACCESS = 'access';

    public const TYPE_CORRECTION = 'correction';

    public const TYPE_DELETION = 'deletion';

    /** @var list<string> */
    public const TYPES = [self::TYPE_ACCESS, self::TYPE_CORRECTION, self::TYPE_DELETION];

    public const STATUS_RECEIVED = 'received';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_REJECTED = 'rejected';

    /** @var list<string> */
    public const OPEN_STATUSES = [self::STATUS_RECEIVED, self::STATUS_VERIFIED, self::STATUS_APPROVED];

    /** @var list<string> */
    public const STATUSES = [...self::OPEN_STATUSES, self::STATUS_COMPLETED, self::STATUS_REJECTED];

    /** Pemohon: orangnya sendiri, orang tua atau wali, atau penerima kuasa. @var list<string> */
    public const REQUESTER_RELATIONS = ['self', 'guardian', 'attorney'];

    /** @var list<string> */
    public const RESOURCE_RELATIONS = [
        'registrar:id,name', 'verifier:id,name', 'approver:id,name', 'exporter:id,name', 'completer:id,name',
        'rejecter:id,name', 'notifier:id,name',
    ];

    /** Nama subjek saat ini, diisi pemanggil untuk ditampilkan. Tidak pernah disimpan di permintaan. */
    public ?string $subjectName = null;

    /** @var list<string> */
    protected $fillable = [
        'company_id', 'branch_id', 'request_number', 'type', 'subject_type', 'subject_id', 'subject_ulid', 'status',
        'requester_relation', 'requester_name', 'requester_contact', 'description',
        'received_at', 'due_at', 'registered_by', 'verified_at', 'verified_by', 'verification_note',
        'approved_at', 'approved_by', 'documents_archived', 'exported_at', 'exported_by',
        'completed_at', 'completed_by', 'completion_note', 'rejected_at', 'rejected_by', 'rejection_reason',
        'notified_at', 'notified_by', 'result', 'pending_files',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'received_at' => 'datetime',
        'due_at' => 'datetime',
        'verified_at' => 'datetime',
        'approved_at' => 'datetime',
        'documents_archived' => 'boolean',
        'exported_at' => 'datetime',
        'completed_at' => 'datetime',
        'rejected_at' => 'datetime',
        'notified_at' => 'datetime',
        'result' => 'array',
        'pending_files' => 'array',
    ];

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /**
     * Salinan nama dan kontak pemohon hanya disimpan selama masih dibutuhkan untuk menghubunginya: dihapus setelah akses
     * atau perbaikan selesai, atau setelah pemberitahuan penolakan maupun penghapusan dicatat.
     */
    public function forgetRequesterWhenDone(): void
    {
        $answered = $this->status === self::STATUS_COMPLETED && $this->type !== self::TYPE_DELETION;

        if ($answered || (! $this->isOpen() && $this->isNotifiedAbout($this->completed_at ?? $this->rejected_at))) {
            $this->requester_name = null;
            $this->requester_contact = null;
        }
    }

    /**
     * Pemberitahuan yang dibuat lebih dari 3 x 24 jam sebelum hasilnya belum menggugurkan kewajiban, jadi kontak pemohon
     * masih dibutuhkan.
     */
    public function isNotifiedAbout(?Carbon $outcomeAt): bool
    {
        return $this->notified_at !== null
            && $outcomeAt !== null
            && $this->notified_at->gte($outcomeAt->copy()->subHours(PersonalDataRequestSettings::NOTIFICATION_HOURS));
    }

    /**
     * `overdue`, `due_soon`, atau null bila masih lama atau sudah ditutup.
     */
    public function deadlineState(): ?string
    {
        return match (true) {
            ! $this->isOpen() => null,
            $this->due_at->isPast() => 'overdue',
            $this->due_at->lte(now()->addHours(PersonalDataRequestSettings::DUE_SOON_HOURS)) => 'due_soon',
            default => null,
        };
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeInDeadlineState(Builder $query, string $state): void
    {
        $query->whereIn('status', self::OPEN_STATUSES);
        $soon = now()->addHours(PersonalDataRequestSettings::DUE_SOON_HOURS);

        if ($state === 'overdue') {
            $query->where('due_at', '<', now());
        } else {
            $query->where('due_at', '>=', now())->where('due_at', '<=', $soon);
        }
    }

    /**
     * Pemberitahuan wajib untuk penolakan dan penghapusan: `recorded`, `missing`, `outside_window`, atau null bila
     * belum atau tidak diperlukan.
     */
    public function notificationState(): ?string
    {
        $deleted = $this->type === self::TYPE_DELETION && $this->status === self::STATUS_COMPLETED;

        if (! $deleted && $this->status !== self::STATUS_REJECTED) {
            return $this->notified_at !== null ? 'recorded' : null;
        }

        if ($this->notified_at === null) {
            return 'missing';
        }

        $hours = $this->completed_at?->diffInHours($this->notified_at, true);

        return $deleted && $hours > PersonalDataRequestSettings::NOTIFICATION_HOURS ? 'outside_window' : 'recorded';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function exporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exported_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function notifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'notified_by');
    }

    /** Entitas baru: hanya ULID yang diterima di URL. */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
