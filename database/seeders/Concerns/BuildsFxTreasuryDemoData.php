<?php

namespace Database\Seeders\Concerns;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Models\Account;
use App\Models\Company;
use App\Models\Employment;
use App\Models\User;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Pembantu bersama seeder demo FX, Treasury & Landed Cost (#1161).
 *
 * Seeder domain hanya menulis dokumen sebagai data demo: tidak ada baris stock_movements
 * maupun journal_entries yang dibuat, sehingga kolom `journal_entry_id` tetap kosong.
 */
trait BuildsFxTreasuryDemoData
{
    /** @var array<string, int> */
    private array $documentCounters = [];

    protected function resetDocumentCounters(): void
    {
        $this->documentCounters = [];
    }

    /**
     * Nomor dokumen berformat `{PREFIX}-{YYYY}-{SEQ6}`, urut per tahun mengikuti urutan pemanggilan.
     */
    protected function nextDemoNumber(string $prefix, Carbon $date): string
    {
        $key = $prefix . '-' . $date->year;
        $this->documentCounters[$key] = ($this->documentCounters[$key] ?? 0) + 1;

        return sprintf('%s-%d-%06d', $prefix, $date->year, $this->documentCounters[$key]);
    }

    /**
     * Tanggal pada bulan indeks jendela demo, dibatasi agar tidak melewati hari ini.
     */
    protected function demoDate(int $monthIndex, int $day): Carbon
    {
        $date = DemoCalendar::dateInMonth($monthIndex, $day)->startOfDay();
        $today = now()->startOfDay();

        return $date->greaterThan($today) ? $today : $date;
    }

    protected function demoCompanyId(): ?int
    {
        return Company::query()->orderBy('id')->value('id');
    }

    protected function demoAdminUserId(): ?int
    {
        return User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');
    }

    /**
     * Pembuat dokumen demo yang bukan Admin, agar Admin dapat menyetujui/memposting tanpa
     * terhalang pemisahan tugas (403 `*.self_approval_forbidden`).
     */
    protected function demoNonAdminUserId(): ?int
    {
        return User::query()
            ->when($this->demoAdminUserId() !== null, fn ($query) => $query->whereKeyNot($this->demoAdminUserId()))
            ->orderBy('id')
            ->value('id');
    }

    /**
     * Pemberi persetujuan selalu berbeda dari pembuat dokumen (pemisahan tugas).
     */
    protected function demoApproverUserId(?int $creatorId): ?int
    {
        return User::query()
            ->when($creatorId !== null, fn ($query) => $query->whereKeyNot($creatorId))
            ->orderBy('id')
            ->value('id');
    }

    protected function demoAccountId(string $code, ?string $entryDate = null): ?int
    {
        $coaVersionId = $entryDate !== null
            ? app(ResolveControlAccountAction::class)->resolveVersion($entryDate)->id
            : DemoCalendar::currentCoaVersionId();

        if ($coaVersionId === null) {
            return null;
        }

        return Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $code)
            ->value('id');
    }

    /**
     * Penempatan aktif karyawan NON-Admin: akun Admin tidak boleh menjadi pemohon dokumen yang
     * harus ia setujui (pemisahan tugas).
     *
     * @return Collection<int, Employment>
     */
    protected function demoEmployments(int $limit): Collection
    {
        $adminUserId = $this->demoAdminUserId();

        return Employment::query()
            ->with('employee:id,user_id')
            ->where('is_current', true)
            ->whereHas('employee', fn ($query) => $query->where(
                fn ($inner) => $inner->whereNull('user_id')->orWhere('user_id', '!=', $adminUserId ?? 0),
            ))
            ->orderBy('employee_id')
            ->limit($limit)
            ->get();
    }

    /**
     * Cap waktu dokumen mengikuti tanggal kejadiannya, bukan waktu seeder berjalan.
     */
    protected function stampAt(Model $model, Carbon $at): void
    {
        $moment = $at->copy()->setTime(9, 0);

        $model->timestamps = false;
        $model->forceFill(['created_at' => $moment, 'updated_at' => $moment])->saveQuietly();
        $model->timestamps = true;
    }
}
