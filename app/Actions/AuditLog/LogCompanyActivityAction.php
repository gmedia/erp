<?php

namespace App\Actions\AuditLog;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\EmployeeHrProfile;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Support\Company\DocumentCompanyQueryScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Actions\LogActivityAction;

/**
 * Mencatat perusahaan pemilik di setiap baris log audit baru (#2017), supaya daftar per perusahaan memakai indeks.
 *
 * Data yang punya perusahaan memakai perusahaannya sendiri, bukan perusahaan aktif: jurnal antar perusahaan bisa dibuat
 * dari perusahaan lain. Data bersama dan catatan tanpa data memakai perusahaan aktif request. Bila tidak ada yang pasti,
 * kolomnya dibiarkan NULL dan IndexAuditLogAction memakai aturan baris lama.
 *
 * Dipasang lewat `activitylog.actions.log_activity`, bukan event model, karena mode buffer menyimpan tanpa event.
 */
class LogCompanyActivityAction extends LogActivityAction
{
    /** Hanya diingat bila kolomnya sudah ada; dikosongkan setiap migrasi dimulai (AppServiceProvider). */
    private static bool $columnExists = false;

    /**
     * Pemiliknya bisa berpindah (mengikuti penempatan karyawan) atau lebih dari satu, jadi selalu dihitung saat dibaca.
     *
     * @var list<class-string<Model>>
     */
    public const UNRECORDED_SUBJECT_TYPES = [
        EmployeeHrProfile::class,
        IntercompanyTransaction::class,
        User::class,
    ];

    /**
     * Baris anak tanpa `company_id`; perusahaannya mengikuti relasi induk ini.
     *
     * @var array<class-string<Model>, string>
     */
    private const PARENT_RELATIONS = [
        ...DocumentCompanyQueryScope::PARENT_RELATIONS,
        JournalEntryLine::class => 'journalEntry',
    ];

    public function __construct(private readonly CompanyScopeResolver $companies) {}

    public static function forgetColumn(): void
    {
        self::$columnExists = false;
    }

    /**
     * Migrasi lama ikut membuat data ber-audit sebelum kolom ini ada (mis. template Coretax).
     */
    private static function columnExists(Model $activity): bool
    {
        return self::$columnExists = self::$columnExists || Schema::hasColumn($activity->getTable(), 'company_id');
    }

    protected function save(Model $activity): void
    {
        $companyId = $this->companyIdFor($activity);

        if ($companyId !== null && self::columnExists($activity)) {
            $activity->setAttribute('company_id', $companyId);
        }

        parent::save($activity);
    }

    private function companyIdFor(Model $activity): ?int
    {
        $type = $activity->getAttribute('subject_type');

        if (in_array($type, self::UNRECORDED_SUBJECT_TYPES, true)) {
            return null;
        }

        $subject = $activity->getAttribute('subject');
        $attributes = $subject instanceof Model ? $subject->getAttributes() : [];

        if ($subject instanceof Model && isset(self::PARENT_RELATIONS[$type])) {
            $companyId = $this->parentCompanyId($subject, self::PARENT_RELATIONS[$type]);
        } elseif (array_key_exists('company_id', $attributes) || in_array($type, IndexAuditLogAction::COMPANY_SUBJECT_TYPES, true)) {
            // Data berperusahaan yang kolomnya kosong tidak boleh jatuh ke perusahaan aktif.
            $companyId = $attributes['company_id'] ?? null;
        } else {
            $companyId = $this->companies->activeCompanyId();
        }

        return $companyId !== null ? (int) $companyId : null;
    }

    private function parentCompanyId(Model $subject, string $relation): mixed
    {
        $parent = $subject->relationLoaded($relation) ? $subject->getRelation($relation) : null;

        return $parent?->getAttributes()['company_id']
            ?? $subject->{$relation}()->withoutGlobalScopes()->value('company_id');
    }
}
