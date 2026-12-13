<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Pelamar lowongan kerja (T6D-PR1, #1391).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $job_vacancy_id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property int|null $resume_upload_id
 * @property string|null $resume_path
 * @property string|null $source
 * @property string $stage
 * @property Carbon $applied_at
 * @property string|null $notes
 * @property int|null $converted_employee_id
 */
class JobApplicant extends Model
{
    use HasFactory, HasPublicUlid;

    public const STAGE_APPLIED = 'applied';

    public const STAGE_SCREENING = 'screening';

    public const STAGE_INTERVIEW = 'interview';

    public const STAGE_OFFER = 'offer';

    public const STAGE_HIRED = 'hired';

    public const STAGE_REJECTED = 'rejected';

    public const STAGE_WITHDRAWN = 'withdrawn';

    /** @var list<string> */
    public const STAGES = [
        self::STAGE_APPLIED,
        self::STAGE_SCREENING,
        self::STAGE_INTERVIEW,
        self::STAGE_OFFER,
        self::STAGE_HIRED,
        self::STAGE_REJECTED,
        self::STAGE_WITHDRAWN,
    ];

    /** Tahap akhir: tidak dapat diubah lagi. */
    public const TERMINAL_STAGES = [self::STAGE_HIRED, self::STAGE_REJECTED, self::STAGE_WITHDRAWN];

    /**
     * Matriks transisi tahap pipeline. Tahap non-terminal boleh mundur ke `screening`/`applied`
     * sesuai kebutuhan rekrutmen, sedangkan tahap terminal tidak punya transisi keluar.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        self::STAGE_APPLIED => [self::STAGE_SCREENING, self::STAGE_REJECTED, self::STAGE_WITHDRAWN],
        self::STAGE_SCREENING => [self::STAGE_APPLIED, self::STAGE_INTERVIEW, self::STAGE_REJECTED, self::STAGE_WITHDRAWN],
        self::STAGE_INTERVIEW => [self::STAGE_SCREENING, self::STAGE_OFFER, self::STAGE_REJECTED, self::STAGE_WITHDRAWN],
        self::STAGE_OFFER => [self::STAGE_INTERVIEW, self::STAGE_HIRED, self::STAGE_REJECTED, self::STAGE_WITHDRAWN],
        self::STAGE_HIRED => [],
        self::STAGE_REJECTED => [],
        self::STAGE_WITHDRAWN => [],
    ];

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'branch_id',
        'job_vacancy_id',
        'name',
        'email',
        'phone',
        'resume_upload_id',
        'resume_path',
        'source',
        'applied_at',
        'notes',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'applied_at' => 'datetime',
    ];

    public function isTerminal(): bool
    {
        return in_array($this->stage, self::TERMINAL_STAGES, true);
    }

    public function canTransitionTo(string $target): bool
    {
        return in_array($target, self::TRANSITIONS[$this->stage] ?? [], true);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(JobVacancy::class, 'job_vacancy_id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(JobOffer::class);
    }

    public function convertedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'converted_employee_id');
    }

    /** Entitas baru: hanya ULID yang diterima di URL (tanpa fallback id numerik). */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
