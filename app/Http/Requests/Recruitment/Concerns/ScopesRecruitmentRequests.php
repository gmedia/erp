<?php

namespace App\Http\Requests\Recruitment\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Pola bersama FormRequest recruitment (T6D-PR1, #1391): otorisasi scope record + cabang,
 * mode update (`sometimes`) vs create (`required`), dan pembacaan integer opsional.
 *
 * Wajib dipakai bersama {@see ValidatesRecruitmentScope}, yang menyediakan aturan scope dan
 * assert perusahaan. Perilaku 404/422 tidak berubah dari versi sebelum ekstraksi.
 */
trait ScopesRecruitmentRequests
{
    use ValidatesRecruitmentScope;

    /**
     * Otorisasi scope: record route-bound harus milik perusahaan aktif (404 bila tidak),
     * dan cabang payload pada method tidak aman harus berada dalam scope cabang pengguna.
     *
     * @param  string  $routeKey  nama parameter route (mis. `job_vacancy`)
     */
    protected function authorizeRecruitmentScope(string $routeKey): bool
    {
        $current = $this->route($routeKey);

        if ($current instanceof Model) {
            $this->assertRecruitmentRecordAccessible($current);
        }

        if (! $this->isMethodSafe()) {
            $this->assertBranchWithinUserScope($this->integerOrNull('branch_id'));
        }

        return true;
    }

    /**
     * Aturan `required` untuk create, `sometimes` untuk update (PUT/PATCH).
     */
    protected function requiredUnlessUpdate(): string
    {
        return $this->isMethod('put') || $this->isMethod('patch') ? 'sometimes' : 'required';
    }

    protected function integerOrNull(string $key): ?int
    {
        $value = $this->input($key);

        return is_numeric($value) ? (int) $value : null;
    }
}
