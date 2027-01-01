<?php

namespace App\Actions\AccountingPosting;

use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\CoaVersion;
use App\Models\Setting;
use Illuminate\Validation\ValidationException;

class ResolveControlAccountAction
{
    /**
     * Resolve akun kontrol dari COA version yang berlaku untuk tanggal jurnal (#357).
     *
     * Aturan:
     * 1. Tepat satu COA aktif tertaut ke tahun fiskal yang memuat $entryDate: pakai itu.
     * 2. Tidak ada COA aktif tertaut ke tahun itu, dan tepat satu COA aktif di seluruh
     *    sistem: pakai itu (satu COA boleh melayani beberapa tahun fiskal).
     * 3. Selain itu: 422, agar tidak menebak akun yang salah.
     */
    public function execute(string $accountCode, string $entryDate): Account
    {
        $coaVersion = $this->resolveVersion($entryDate);

        $account = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', $accountCode)
            ->where('is_active', true)
            ->first();

        if ($account !== null) {
            return $account;
        }

        $counterpart = $this->resolveControlThroughMapping($accountCode, $coaVersion);

        if ($counterpart === null) {
            throw ValidationException::withMessages([
                'account' => __('accounting_posting.control_account_missing', ['code' => $accountCode]),
            ]);
        }

        return $counterpart;
    }

    /**
     * Resolusi akun GL pajak (blueprint T1A §5.1) untuk jurnal pada $entryDate.
     *
     * Akun primer adalah `tax_rules.account_id` ($accountId). Bila akun itu tidak aktif di
     * CoA yang berlaku, telusuri padanan lintas CoaVersion lewat resolveThroughMapping (satu-
     * satunya jalur account_mappings yang diizinkan untuk pajak). Bila $accountId null, pakai
     * Setting default ($settingKey). Tidak ada tebakan kode akun pajak di sini.
     */
    public function resolveTaxAccount(?int $accountId, string $settingKey, string $entryDate): Account
    {
        $coaVersion = $this->resolveVersion($entryDate);

        $primary = $this->findPrimaryTaxAccount($accountId, $settingKey);

        if ($primary === null) {
            throw ValidationException::withMessages([
                'account' => __('accounting_posting.control_account_missing', ['code' => $settingKey]),
            ]);
        }

        // Akun aktif di CoA berlaku, lalu kode sama (rollover tahunan), lalu account_mappings dua arah.
        return $this->mapToVersion($primary, $coaVersion)
            ?? throw ValidationException::withMessages([
                'account' => __('accounting_posting.control_account_missing', ['code' => $primary->code]),
            ]);
    }

    /**
     * Resolusi akun GL selisih kurs (T2A-PR4, #1020) dari Setting $settingKey untuk $entryDate.
     *
     * Fail-closed: setting kosong, akun tidak ada, atau tidak aktif tanpa padanan tunggal -> 422
     * fx.gl_account_not_configured. Tidak ada tebakan kode akun.
     */
    public function resolveFxAccount(string $settingKey, string $entryDate): Account
    {
        return $this->resolveEntryDateSettingAccount($settingKey, $entryDate, 'fx.gl_account_not_configured');
    }

    /**
     * Resolusi akun GL dari Setting $settingKey (akun id) untuk jurnal pada $entryDate.
     *
     * Jalur yang sama dengan resolveTaxAccount: akun aktif di CoA berlaku, lalu kode sama, lalu
     * account_mappings. Fail-closed: bila tidak ada hasil tunggal, 422 dengan $errorCode
     * (juga kunci terjemahan, dengan parameter :setting). Tidak ada tebakan kode akun.
     */
    public function resolveEntryDateSettingAccount(string $settingKey, string $entryDate, string $errorCode): Account
    {
        $accountId = $this->parseSettingAccountId(Setting::get($settingKey));
        $primary = $accountId !== null ? Account::query()->find($accountId) : null;

        if ($primary === null) {
            throw $this->entryDateSettingNotConfigured($settingKey, $errorCode);
        }

        $resolved = $this->resolveSettingCounterpart($primary, $this->resolveVersion($entryDate));

        // Fail-closed: akun kelompok (punya anak) tidak boleh menerima jurnal.
        if ($resolved === null || $resolved->children()->exists()) {
            throw $this->entryDateSettingNotConfigured($settingKey, $errorCode);
        }

        return $resolved;
    }

    /**
     * Resolusi generik akun GL dari Setting $settingKey (T4D-PR1, #1069), fail-closed.
     *
     * Urutan: (1) Setting berisi id akun; (2) bila kosong dan $fallbackCode diberikan, akun aktif
     * dengan kode itu di COA yang berlaku. Akun yang dipilih lalu dipetakan ke COA yang berlaku
     * (aktif langsung, kode sama, lalu account_mappings tunggal). Gagal -> 422
     * `accounting.gl_setting_not_configured`; tidak ada tebakan akun.
     *
     * $coaVersionId null = COA aktif yang berlaku pada hari ini (resolveVersion).
     */
    public function resolveSettingAccount(string $settingKey, ?string $fallbackCode = null, ?int $coaVersionId = null): Account
    {
        $coaVersion = $coaVersionId !== null
            ? CoaVersion::query()->find($coaVersionId)
            : $this->resolveVersion(now()->toDateString());

        if ($coaVersion === null) {
            throw $this->settingAccountNotConfigured($settingKey);
        }

        $settingValue = Setting::get($settingKey);

        // Fallback kode HANYA bila setting benar-benar kosong. Nilai yang rusak (`abc`, `-1`) atau
        // dangling (akun terhapus) fail-closed: tidak boleh diam-diam diganti akun lain.
        if ($settingValue === null || (is_scalar($settingValue) && trim((string) $settingValue) === '')) {
            return $this->resolveSettingFallback($settingKey, $fallbackCode, $coaVersion);
        }

        $accountId = is_scalar($settingValue) && ! is_bool($settingValue) && ctype_digit((string) $settingValue)
            ? (int) $settingValue
            : 0;
        $primary = $accountId > 0 ? Account::query()->find($accountId) : null;

        if ($primary === null) {
            throw $this->settingAccountNotConfigured($settingKey);
        }

        // Akun posting harus leaf: akun grup/parent ditolak di setiap langkah resolusi.
        return $this->mapToVersion($primary, $coaVersion, requireLeaf: true)
            ?? throw $this->settingAccountNotConfigured($settingKey);
    }

    /**
     * Padanan leaf aktif akun $primary di COA yang berlaku pada $entryDate: akun itu sendiri bila aktif di COA tsb,
     * lalu kode sama, lalu account_mappings tunggal. Null bila tidak ada (pemanggil wajib fail-closed). Dipakai
     * untuk akun override per dokumen/paket (bukan Setting) agar tetap benar saat rollover COA tahunan.
     */
    public function resolveLeafCounterpart(Account $primary, string $entryDate): ?Account
    {
        return $this->mapToVersion($primary, $this->resolveVersion($entryDate), requireLeaf: true);
    }

    /**
     * Padanan aktif akun $primary di CoaVersion $coaVersion lewat kode sama lalu account_mappings,
     * tanpa mewajibkan daun (baris jurnal boleh memakai akun kelompok pada jalur penutupan/pembalik).
     * Dipakai validasi baris jurnal agar akun dari COA aktif lain (mis. COA tahun lalu yang masih
     * aktif saat rollover) dipetakan ke COA tanggal jurnal; pemanggil tetap memeriksa status COA sumber.
     */
    public function resolveCounterpartInVersion(Account $primary, CoaVersion $coaVersion): ?Account
    {
        return $this->mapToVersion($primary, $coaVersion);
    }

    /**
     * COA version aktif yang berlaku untuk tanggal jurnal. Dipakai juga oleh
     * validasi baris jurnal agar seluruh akun berasal dari COA yang sama.
     */
    public function resolveVersion(string $entryDate): CoaVersion
    {
        $linked = CoaVersion::query()
            ->where('status', 'active')
            ->whereHas('fiscalYear', fn ($query) => $query
                ->where('start_date', '<=', $entryDate)
                ->where('end_date', '>=', $entryDate))
            ->get();

        if ($linked->count() === 1) {
            return $linked->first();
        }

        if ($linked->count() > 1) {
            throw $this->ambiguous($entryDate);
        }

        $all = CoaVersion::query()->where('status', 'active')->limit(2)->get();

        if ($all->count() === 1) {
            return $all->first();
        }

        if ($all->isEmpty()) {
            throw ValidationException::withMessages([
                'coa_version' => __('accounting_posting.coa_none_active', ['date' => $entryDate]),
            ]);
        }

        throw $this->ambiguous($entryDate);
    }

    private function resolveSettingFallback(string $settingKey, ?string $fallbackCode, CoaVersion $coaVersion): Account
    {
        $fallback = $fallbackCode !== null && $fallbackCode !== ''
            ? Account::query()
                ->where('coa_version_id', $coaVersion->id)
                ->where('code', $fallbackCode)
                ->where('is_active', true)
                ->whereDoesntHave('children')
                ->first()
            : null;

        return $fallback ?? throw $this->settingAccountNotConfigured($settingKey);
    }

    private function settingAccountNotConfigured(string $settingKey): ApiErrorException
    {
        return $this->entryDateSettingNotConfigured($settingKey, 'accounting.gl_setting_not_configured');
    }

    /**
     * Akun primer di CoA berlaku: langsung bila aktif, lalu kode sama, lalu account_mappings.
     * Akun CoA lama yang diarsipkan tetap bisa lolos lewat sameCode / account_mappings.
     */
    private function resolveSettingCounterpart(Account $primary, CoaVersion $coaVersion): ?Account
    {
        if ($primary->coa_version_id === $coaVersion->id && $primary->is_active) {
            return $primary;
        }

        $sameCode = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', $primary->code)
            ->where('is_active', true)
            ->first();

        return $sameCode ?? $this->resolveThroughMapping($primary, $coaVersion);
    }

    /**
     * Nilai setting akun yang sah: integer positif atau string digit desimal tanpa nol di depan.
     * Nilai cacat ("12abc", "1e3", "0", spasi internal, array) ditolak, bukan di-cast.
     */
    private function parseSettingAccountId(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }

        if (is_string($raw) && preg_match('/\A[1-9]\d{0,17}\z/', trim($raw)) === 1) {
            return (int) trim($raw);
        }

        return null;
    }

    private function entryDateSettingNotConfigured(string $settingKey, string $errorCode): ApiErrorException
    {
        return ApiErrorException::translated(422, $errorCode, $errorCode, [
            'setting' => $settingKey,
        ]);
    }

    /**
     * Akun primer pajak: $accountId dari tax_rules. Bila null, pakai Setting $settingKey.
     */
    private function findPrimaryTaxAccount(?int $accountId, string $settingKey): ?Account
    {
        $id = $accountId ?? (int) Setting::get($settingKey);

        if ($id <= 0) {
            return null;
        }

        return Account::query()->find($id);
    }

    /**
     * Padanan akun primer $primary di COA version $coaVersion lewat account_mappings (#571).
     *
     * Arah kanonis ERP: source_account_id = akun COA lama, target_account_id = akun COA baru.
     * - Maju:  source = $primary, target aktif di $coaVersion (rule lama dipakai di CoA baru).
     * - Balik: target = $primary, source aktif di $coaVersion (aturan baru pada dokumen
     *          backdated yang berada di CoA lama).
     * Hanya padanan tunggal yang diterima; nol atau lebih dari satu dianggap tidak ada
     * (null), agar tidak menebak akun yang salah.
     */
    private function resolveThroughMapping(Account $primary, CoaVersion $coaVersion, bool $requireLeaf = false): ?Account
    {
        $forwardIds = AccountMapping::query()
            ->where('source_account_id', $primary->id)
            ->pluck('target_account_id');

        $backwardIds = AccountMapping::query()
            ->where('target_account_id', $primary->id)
            ->pluck('source_account_id');

        $candidateIds = $forwardIds->merge($backwardIds)->unique()->values();

        if ($candidateIds->isEmpty()) {
            return null;
        }

        $accounts = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->whereIn('id', $candidateIds)
            ->where('is_active', true)
            ->when($requireLeaf, fn ($query) => $query->whereDoesntHave('children'))
            ->get();

        return $accounts->count() === 1 ? $accounts->first() : null;
    }

    /**
     * Petakan akun primer ke COA yang berlaku (dipakai resolveTaxAccount/resolveFxAccount/
     * resolveSettingAccount): (a) akun primer sendiri bila aktif di COA tsb, (b) akun aktif
     * dengan kode sama, (c) padanan tunggal lewat account_mappings. Dengan $requireLeaf, setiap
     * kandidat yang punya anak (akun grup) dilewati. Null bila tidak ada kandidat sah.
     */
    private function mapToVersion(Account $primary, CoaVersion $coaVersion, bool $requireLeaf = false): ?Account
    {
        if ($primary->coa_version_id === $coaVersion->id && $primary->is_active
            && (! $requireLeaf || ! $primary->children()->exists())) {
            return $primary;
        }

        $sameCode = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', $primary->code)
            ->where('is_active', true)
            ->when($requireLeaf, fn ($query) => $query->whereDoesntHave('children'))
            ->first();

        return $sameCode ?? $this->resolveThroughMapping($primary, $coaVersion, $requireLeaf);
    }

    /**
     * Jalur kode kontrol (#571): kode dari versi COA terbaru dicari sebagai target mapping di
     * versi lain, lalu sumbernya di $coaVersion. Hanya padanan tunggal yang diterima.
     */
    private function resolveControlThroughMapping(string $accountCode, CoaVersion $coaVersion): ?Account
    {
        $targetIds = Account::query()
            ->where('code', $accountCode)
            ->where('is_active', true)
            ->where('coa_version_id', '!=', $coaVersion->id)
            ->pluck('id');

        if ($targetIds->isEmpty()) {
            return null;
        }

        $sourceIds = AccountMapping::query()
            ->whereIn('target_account_id', $targetIds)
            ->pluck('source_account_id');

        $accounts = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->whereIn('id', $sourceIds)
            ->where('is_active', true)
            ->get();

        return $accounts->count() === 1 ? $accounts->first() : null;
    }

    private function ambiguous(string $entryDate): ValidationException
    {
        return ValidationException::withMessages([
            'coa_version' => __('accounting_posting.coa_ambiguous', ['date' => $entryDate]),
        ]);
    }
}
