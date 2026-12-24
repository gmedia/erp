# Development Patterns Guide

> Referensi pola implementasi standar untuk developer yang membuat modul baru atau memodifikasi modul existing.
> Semua pattern di bawah sudah divalidasi dan konsisten di seluruh codebase.
> **Generated:** 2026-06-22

---

## Frontend: CRUD Module

### Page File

Setiap CRUD module hanya butuh 1 page file (6 lines):

```tsx
// resources/js/pages/{module-slug}/index.tsx
'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { xxxConfig } from '@/utils/entity-configs/xxx';

export default createEntityCrudPage(xxxConfig);
```

Jika module punya import feature, tambahkan `toolbarActions`:

```tsx
const config = {
    ...xxxConfig,
    toolbarActions: (
        <ImportDialog title="Import Xxx" importRoute="/api/xxx/import" templateHeaders={[...]} />
    ),
};
export default createEntityCrudPage(config);
```

### Entity Config

Registrasi di `resources/js/utils/entity-configs/{module}.ts` (satu file per entitas):

**Simple CRUD** (hanya name field):

```tsx
export const xxxConfig = createSimpleEntityConfig({
    entityName: 'Xxx',
    entityNamePlural: 'Xxxs',
    apiBase: 'xxxs',
    filterPlaceholder: 'Search xxxs...',
});
```

**Complex CRUD** (custom columns, filters, form, view modal):

```tsx
export const xxxConfig = createComplexEntityConfig<Xxx>({
    entityName: 'Xxx',
    entityNamePlural: 'Xxxs',
    apiEndpoint: '/api/xxxs',
    exportEndpoint: '/api/xxxs/export',
    queryKey: ['xxxs'],
    breadcrumbs: [{ title: 'Xxxs', href: '/xxxs' }],
    initialFilters: { search: '', status: '' },
    columns: xxxColumns,
    filterFields: createXxxFilterFields(),
    formComponent: XxxForm,
    formType: 'complex',
    entityNameForSearch: 'xxx',
    viewModalComponent: XxxViewModal,
    getDeleteMessage: (item) => `...delete ${item.name}...`,
});
```

### Form Component (menggunakan `useEntityForm` hook)

```tsx
// resources/js/components/{module}/XxxForm.tsx
import { useEntityForm } from '@/hooks/useEntityForm';
import EntityForm from '@/components/common/EntityForm';
import { xxxFormSchema, type XxxFormData } from '@/utils/schemas';

interface XxxFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: Xxx | null; // ← selalu gunakan 'entity' sebagai prop name
    onSubmit: (data: XxxFormData) => void;
    isLoading?: boolean;
}

const getDefaults = (entity?: Xxx | null): XxxFormData => ({
    name: entity?.name || '',
    // ... field defaults
});

export const XxxForm = memo<XxxFormProps>(function XxxForm({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}) {
    const form = useEntityForm<XxxFormData, Xxx>({
        schema: xxxFormSchema,
        getDefaults,
        entity,
    });

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={entity ? 'Edit Xxx' : 'Add New Xxx'}
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            {/* form fields here */}
        </EntityForm>
    );
});
```

### Field Tanggal (`DatePickerField`)

Semua field tanggal di form memakai `DatePickerField` dan schema `z.string()`, **bukan** `z.date()`.

- Required: `z.string().min(1, { message: '... is required.' })`
- Optional: `z.string().optional().nullable()`
- Default wajib string `yyyy-MM-dd` lewat `toDateInputValue()`:
  - required: `toDateInputValue(entity?.field ?? new Date())`
  - optional: `entity?.field ? toDateInputValue(entity.field) : null`
- `DatePickerField` menyimpan/mengirim string `yyyy-MM-dd`, dan mengirim `''` saat dikosongkan (Laravel mengubahnya menjadi `null`).
- Jangan mengirim objek `Date` ke API dan jangan menambahkan `z.date()`.

```tsx
import { toDateInputValue } from '@/utils/date-format';

const getDefaults = (entity?: Xxx | null): XxxFormData => ({
    purchase_date: toDateInputValue(entity?.purchase_date ?? new Date()),
    warranty_end_date: entity?.warranty_end_date
        ? toDateInputValue(entity.warranty_end_date)
        : null,
});
```

### ViewModal Component

```tsx
// resources/js/components/{module}/XxxViewModal.tsx
import { memo } from 'react';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { useTranslation } from '@/contexts/i18n-context';

export const XxxViewModal = memo<XxxViewModalProps>(function XxxViewModal({
    open,
    onClose,
    item,
}) {
    const { t } = useTranslation();
    if (!item) return null;

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title="View Xxx"
            description={t('common.view_details')}
        >
            <div className="space-y-4 py-4">
                <ViewField label="Name" value={item.name} />
                <ViewField label="Status" value={<Badge>...</Badge>} />
                {/* more fields */}
            </div>
        </ViewModalShell>
    );
});
```

### Sibling File Structure

Setiap complex CRUD module punya 4 sibling files:

```
resources/js/components/{module}/
├── XxxColumns.tsx      # Column definitions using createTextColumn, createSelectColumn, etc.
├── XxxFilters.tsx      # Filter field definitions using createTextFilterField, createAsyncSelectFilterField
├── XxxForm.tsx         # Form component using useEntityForm hook
└── XxxViewModal.tsx    # View modal using ViewField + ViewModalShell + memo
```

---

## Frontend: Report Page

```tsx
// resources/js/pages/reports/{report-slug}/index.tsx
import {
    createEmptyReportFilters,
    createReportBreadcrumbs,
    ReportDataTablePage,
} from '@/components/common/ReportDataTablePage';
import { xxxColumns } from '@/components/reports/{report-slug}/Columns';
import { createXxxFilterFields } from '@/components/reports/{report-slug}/Filters';

export default function XxxReportPage() {
    return (
        <ReportDataTablePage<XxxItem>
            title="Xxx Report"
            breadcrumbs={createReportBreadcrumbs('Xxx', '/reports/xxx')}
            columns={xxxColumns}
            filterFields={createXxxFilterFields()}
            initialFilters={createEmptyReportFilters([
                'field1',
                'field2',
            ] as const)}
            endpoint="/reports/xxx"
            queryKey={['xxx-report']}
            entityName="Xxx"
            exportEndpoint="/reports/xxx/export"
        />
    );
}
```

---

## Default Fiscal Year Auto-Select Pattern

> Setiap form atau report yang punya `fiscal_year_id` field harus auto-select FY paling relevan saat user buka form. Pola ini sudah landed di 7 financial report pages + 8 transaction forms.

Pola ini terdiri dari 3 lapisan terkoordinasi:

### 1. Backend Action (Source of Truth)

`app/Actions/FiscalYears/GetPreferredFiscalYearAction` punya satu method `execute(Collection $fiscalYears): ?FiscalYear` yang pure:

1. Pilih FY paling baru yang punya posted journal entry.
2. Fallback ke FY pertama dengan status `open`.
3. Fallback ke FY pertama di koleksi.

Jangan modifikasi action — pattern stabil. Cukup pass collection FY yang sudah difilter sesuai kebutuhan.

### 2. Backend Wiring (pilih satu)

**Untuk financial report pages**: pakai `App\Http\Controllers\Concerns\InteractsWithFinancialReportRequest` trait.

```php
use InteractsWithFinancialReportRequest;

public function index(Request $request): JsonResponse
{
    [
        'fiscalYears' => $fiscalYears,
        'selectedYearId' => $selectedYearId,
        'comparisonYearId' => $comparisonYearId,
    ] = $this->resolveFiscalYearContext($request, withComparison: true);

    // Build report from $selectedYearId / $comparisonYearId
}
```

Trait otomatis: kalau request tidak kirim `fiscal_year_id`, fallback ke preferred FY. Aman untuk single-year (`withComparison: false`) maupun comparison (`withComparison: true`).

**Untuk form yang fetch FY via `/api/fiscal-years`**: backend tidak perlu ada perubahan. `FiscalYearCollection` otomatis attach `meta.preferred_fiscal_year_id` di response. Mendukung filter `?status=open` agar preferred ID match dengan list yang difilter.

### 3. Frontend Wiring (Async Select dengan `preferredMetaKey`)

```tsx
// Standard pattern di transaction form
<AsyncSelectField
    name="fiscal_year_id"
    label="Fiscal Year"
    url="/api/fiscal-years"
    placeholder="Select fiscal year"
    preferredMetaKey="preferred_fiscal_year_id"
/>

// Atau dengan filter status (mis. period closing & bank reconciliation)
<AsyncSelectField
    name="fiscal_year_id"
    label="Fiscal Year"
    url="/api/fiscal-years?status=open"
    preferredMetaKey="preferred_fiscal_year_id"
/>

// Filter descriptor untuk report page (general-ledger / trial-balance-detailed)
{
    name: 'fiscal_year_id',
    label: 'Fiscal Year',
    component: (
        <AsyncSelect
            url="/api/fiscal-years"
            placeholder="Select fiscal year"
            preferredMetaKey="preferred_fiscal_year_id"
        />
    ),
}
```

`preferredMetaKey` membaca `response.data.meta[key]` lalu auto-emit `onValueChange` saat value masih kosong. Aman dipanggil ulang — flag `preferredResolved` mencegah override pilihan user.

### Checklist saat menambah FY field baru

- [ ] Form pakai `AsyncSelectField` (atau `AsyncSelect` di filter descriptor) dengan `url="/api/fiscal-years"`.
- [ ] Tambah `preferredMetaKey="preferred_fiscal_year_id"`.
- [ ] Jika butuh filter (`?status=open`), pakai filter — `FiscalYearCollection` otomatis hormati saat compute meta.
- [ ] Untuk report page baru di `Reports` controller, pakai trait `InteractsWithFinancialReportRequest`.
- [ ] Jangan duplikasi default-resolution logic di tempat lain.

### Regression test

`tests/e2e/fiscal-year-auto-select/fiscal-year-auto-select.spec.ts` covers 4 representative forms (AP Payment, AR Receipt, Period Closing, Bank Reconciliation) — one per backend filter shape. The spec opens each `Add` dialog, waits for `/api/fiscal-years`, and asserts the FY combobox no longer shows a `Select…` placeholder. If the wave 13 wiring regresses (backend stops attaching the meta key, or `AsyncSelectField` stops forwarding `preferredMetaKey`), every case fails.

Run via (E2E ramping: jalankan hanya spec yang ditambah/diubah):

```bash
bash scripts/e2e-full.sh tests/e2e/fiscal-year-auto-select/fiscal-year-auto-select.spec.ts
```

`scripts/e2e-full.sh` sudah menghentikan Vite dev, menghapus `public/hot`, dan build aset sendiri. Jangan menjalankan Playwright langsung tanpa script ini. Folder modul penuh dan suite besar dijalankan CI, bukan lokal.

---

## Backend: Model

```php
class Xxx extends Model
{
    /** @use HasFactory<\Database\Factories\XxxFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [...];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        // JANGAN include 'created_at' => 'datetime' atau 'updated_at' => 'datetime'
        // Eloquent sudah handle ini secara otomatis
    ];
}
```

---

## Backend: Controller

```php
class XxxController extends Controller
{
    use LoadsResourceRelations;  // jika perlu load relations di show/store/update

    public function show(Xxx $xxx): JsonResponse
    {
        return (new XxxResource($this->loadResourceRelations($xxx)))->response();
    }

    public function destroy(Xxx $xxx): JsonResponse
    {
        return $this->destroyModel($xxx);  // ← gunakan base helper, bukan manual delete
    }

    protected function resourceRelations(): array
    {
        return ['relation1', 'relation2'];
    }
}
```

**Exception**: Jika `destroy()` punya domain logic (guard, cascade, soft-cancel), tulis manual.

---

## Backend: Export (Declarative `columns()` Pattern)

```php
class XxxExport implements FromQuery, ShouldAutoSize, WithHeadings, WithMapping, WithStyles
{
    use InteractsWithExportFilters;

    protected array $filters;

    public function __construct(array $filters = [])
    {
        $this->filters = $filters;
    }

    public function query(): Builder
    {
        $query = Xxx::query()->with([...]);
        // apply filters + sorting
        return $query;
    }

    public function headings(): array
    {
        return $this->exportHeadings($this->columns());
    }

    public function map($item): array
    {
        return $this->mapExportRow($item, $this->columns());
    }

    /**
     * @return array<string, callable(mixed): mixed>
     */
    protected function columns(): array
    {
        return [
            'ID' => fn (Xxx $x): mixed => $x->id,
            'Name' => fn (Xxx $x): mixed => $x->name,
            'Relation' => fn (Xxx $x): mixed => $this->relatedAttribute($x, 'relation', 'name'),
            'Date' => fn (Xxx $x): mixed => $this->formatDateValue($x->some_date, 'Y-m-d'),
            'Created At' => fn (Xxx $x): mixed => $this->formatIso8601($x->created_at),
        ];
    }
}
```

**Benefit**: Tambah/hapus kolom = 1 line change. Headings dan mapping selalu sinkron.

---

## Unggah berkas

> **WAJIB (#813/#812).** Setiap fitur baru yang menerima berkas memakai chunk upload lewat backend. Alur: klien → API Laravel (potongan) → disk object storage aplikasi (`tmp/uploads/{ulid}`) → token → saat submit, backend memvalidasi token dan memindahkan berkas ke folder permanen (sekali pakai).

### Yang DILARANG

- `'file'`, `'mimes:…'`, atau `'max:…'` multipart langsung di FormRequest baru.
- Presigned URL atau unggah langsung dari klien ke object storage.
- Menerima berkas di body form submit selain token `upload_id`.

### Izin (permission)

- Endpoint upload generik (`POST api/uploads`, `PUT api/uploads/{upload}/chunks/{index}`, `POST api/uploads/{upload}/complete`) **dikecualikan** dari `NonGetRoutePermissionScanTest` dengan alasan: *unggah potongan milik akun sendiri; izin fitur ditegakkan saat token dipakai (UploadTokenRule) di endpoint ber-permission.* Sumber daya upload dibatasi `user_id` (`ownedUpload`), dan pengguna lain menerima 404 (`tests/Feature/Uploads/ChunkedUploadApiTest.php`).
- Karena itu, **endpoint bisnis yang menerima token `upload_id` WAJIB ber-permission** (`permission:{resource}.create|edit`). Izin tidak boleh hanya diandalkan pada endpoint upload.
- Jangan menambahkan permission palsu ke endpoint upload untuk lolos scan.

### Daftarkan purpose

Setiap purpose ditambahkan di `config/uploads.php` (`purposes`): `folder` tujuan permanen, `extensions`, `mimes` (dibaca dari isi berkas via `finfo`, bukan nama/klien), dan `max_kb`. Purpose awal hanya `test`; purpose modul ditambahkan di issue migrasi masing-masing.

### Backend: validasi token + pindah ke permanen

```php
// app/Http/Requests/Xxx/StoreXxxRequest.php
use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

class StoreXxxRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // Token dari POST /api/uploads/{id}/complete. Bukan berkas.
            'photo_upload_id' => ['required', 'string', new UploadTokenRule('xxx-photo')],
        ];
    }
}
```

```php
// app/Actions/Xxx/StoreXxxAction.php — di dalam transaksi bisnis yang sama
use App\Actions\Uploads\PromoteChunkedUploadAction;

DB::transaction(function () use ($data, $promote) {
    $xxx = Xxx::create([...]);
    $path = $promote->execute($data['photo_upload_id'], 'xxx-photo'); // sekali pakai, lockForUpdate
    $xxx->update(['photo_path' => $path]);
});
```

Jika transaksi gagal, status token tidak berubah dan pengguna bisa mencoba lagi. Cleanup terjadwal (`uploads:cleanup`, per jam) menghapus potongan dan token kedaluwarsa (>24 jam).

### Frontend: `ChunkedFileInput` (primitives shadcn)

```tsx
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { useState } from 'react';

const [photo, setPhoto] = useState<ChunkedUploadResult | null>(null);

<ChunkedFileInput
    purpose="xxx-photo"
    accept="image/jpeg,image/png"
    value={photo}
    onChange={setPhoto}
/>;

// Saat submit: kirim token, bukan berkas
submit({ name, photo_upload_id: photo?.uploadId ?? '' });
```

- Komponen memakai `Input`, `Button`, dan `Progress` dari `components/ui/`; teks lewat `useTranslation` (`chunkedUpload.*` di `lang/en.json` dan `lang/id.json`).
- Logika unggah (init, potongan berurutan, retry 5xx/jaringan, resume lewat `received_indexes`, batal) ada di hook `useChunkedUpload`. Jangan menulis ulang logika itu di komponen.
- `chunkSize` harus sama dengan `uploads.chunk_size` (default 1 MB).

### Satu lampiran per dokumen (#2075)

Jurnal dan faktur pelanggan memakai komponen yang sama. Untuk dokumen berikutnya, pakai ulang; jangan menyalin alurnya.

- Model: trait `HasDocumentAttachment` dan konstanta `ATTACHMENT_PURPOSE`. Kolom `attachment_path` dan `attachment_original_name` tidak masuk `$fillable`.
- Tulis: `SetDocumentAttachmentAction` (pasang, ganti, hapus, log audit). Tambahkan model baru ke tipe parameternya.
- Endpoint: trait controller `ManagesDocumentAttachment`; `POST`/`DELETE {resource}/{ulid}/attachment` wajib ber-permission `.edit`.
- UI: `DocumentAttachmentSection` di dialog rincian; daftarkan purpose dan izinnya di `RESOURCES`.

### Testing

- Pest group `uploads` (`tests/Feature/Uploads/ChunkedUploadApiTest.php`) mencakup init, chunk idempoten, resume, complete dengan MIME isi, kepemilikan, purpose, token sekali pakai, dan kedaluwarsa.
- Fitur baru menambah tes yang membuktikan token ditolak untuk pengguna lain, purpose salah, dan token yang sudah dipakai.

---
## Kunci URL publik (ULID)

> **WAJIB (#817/#819).** Entitas baru yang punya route API atau halaman detail memakai kolom publik `ulid` sebagai route key. PK `bigint` tetap untuk FK dan relasi. Keputusan cakupan dan transisi: #817 (komentar `<!-- decision -->`).

### Cakupan

- URL API dan SPA memakai `ulid`. JSON tetap memuat `id` dan `ulid`.
- Tetap numerik: FK di payload, AsyncSelect, impor/ekspor, laporan.
- Tabel internal/pivot tanpa route dan route non-model (`{slug}`, unduhan backup `{id}`) dikecualikan.
- ULID **bukan** kontrol akses. `show`, `update`, dan `destroy` tetap diotorisasi permission dan cabang.

### Model

Pakai trait `App\Models\Concerns\HasPublicUlid` (pola acuan: `app/Models/Asset.php`). Trait ini sudah mencakup `HasUlids`, `uniqueIds(): ['ulid']`, dan `getRouteKeyName(): 'ulid'`, sehingga tidak perlu diduplikasi di tiap model.

```php
use App\Models\Concerns\HasPublicUlid;

class Xxx extends Model
{
    use HasFactory, HasPublicUlid;

    /** @var list<string> */
    protected $fillable = ['ulid', /* ... */];
}
```

Transisi (#818): route binding menerima ulid. Id numerik masih diterima selama `config('ulid.numeric_route_fallback')` aktif (env `ULID_NUMERIC_ROUTE_FALLBACK`), dan setiap pemakaian dicatat ke log `ulid.numeric_route_fallback` sekali per request. Nilai bukan ulid dan bukan numerik menghasilkan 404.

Entitas lama yang belum punya kolom `ulid` dimigrasikan dengan `App\Support\Database\PublicUlidColumn::add('tabel')` di dalam migrasi (kolom nullable, backfill per chunk berdasar `created_at`, lalu unique dan not null).

### Migrasi tabel baru

```php
$table->id();
$table->ulid('ulid')->unique();
```

Kolom `ulid` wajib `unique`. Jangan menaruh `ulid` sebagai PK.

### Resource (API)

```php
return [
    'id' => $this->id,
    'ulid' => $this->ulid,
    // FK tetap numerik, contoh: 'branch_id' => $this->branch_id
];
```

### Tipe dan URL frontend

```ts
export interface Xxx {
    id: number;
    ulid: string;
    // ...
}
```

```tsx
// Benar
navigate(`/xxx/${item.ulid}`);
<a href={`/xxx/${item.ulid}`} />;

// DILARANG
navigate(`/xxx/${item.id}`);
```

- Kolom `viewPath` di Columns memakai `item.ulid` (lihat `.claude/skills/refactor-frontend/resources/Columns.tsx.template`).
- `targetUrl` notifikasi memakai URL ulid. Pengiriman ke AsyncSelect tetap `value: item.id`.

### Test Pest

```php
it('memakai ulid di route dan menolak id numerik acak', function () {
    Sanctum::actingAs($user);
    $xxx = Xxx::factory()->create();

    $this->getJson("/api/xxx/{$xxx->ulid}")->assertOk();
    $this->getJson("/api/xxx/{$xxx->id}")->assertNotFound();
    $this->getJson('/api/xxx/'.Str::ulid())->assertNotFound();
});
```

Tambahkan juga tes izin: pengguna tanpa permission atau dari cabang lain tetap ditolak meskipun ulid benar.

### Test E2E

- Assert URL setelah navigasi memakai pola ulid (26 karakter), bukan id numerik.
- Contoh: `await expect(page).toHaveURL(new RegExp('/xxx/[0-9A-HJKMNP-TV-Z]{26}$'));`

### Transisi tautan lama

Mengikuti keputusan #817: route binding menerima ulid atau id numerik selama 1–2 rilis, URL SPA numerik dialihkan ke URL ulid, dan akses numerik dicatat di log. Fallback numerik dimatikan setelah rilis APK ber-ulid. Jangan menambah fallback numerik baru di luar jalur transisi ini.

---
## Terjemahan per modul (lang/)

Issue #1364: root `lang/{en,id}.json` tidak lagi menampung key modul.

- **Key modul baru** (mis. `pos.terminal_name`, `wms.pick_wave.status`) ditaruh di `lang/en/<module>.json` **dan** `lang/id/<module>.json`, flat dotted, satu prefix per berkas.
- **Root** hanya untuk key generik, sentence key, dan grup bersarang (`common`, `menu`, `validation` bersarang, dsb.).
- Setiap key wajib ada di en dan id. Satu key tidak boleh ada di dua berkas (root atau modul).
- Akses di app: `__('pos.terminal_name')`. Backend dan endpoint `/api/locale/translations` membaca gabungan lewat `App\Support\I18n\LocaleCatalog`.
- Tes yang butuh seluruh peta: `translationsAll($locale)` (`tests/Support/Translations.php`). Jangan `json_decode` root saja.
- Guard: `tests/Feature/Locale/ModularTranslationFilesTest.php` dan `node scripts/check-backend-lang-keys.mjs`.

## Seeder modular (drop-in)

- `database/seeders/menus/*.php` dan `database/seeders/permissions/*.php` berisi daftar definisi yang digabung oleh `MenuSeeder`/`PermissionSeeder` lewat trait `LoadsModularDefinitions` (urut nama berkas, nama unik).
- `database/seeders/demo/<slug>.php` berisi drop-in demo seeder: berkas mengembalikan instance anonim `Illuminate\Database\Seeder` (`return new class extends Seeder { public function run(): void { ... } };`). `DatabaseSeeder` menjalankannya setelah seeder demo inti, sebelum perapian timestamp/penutupan periode, terurut berdasarkan nama berkas.
- Nama berkas `<slug>` wajib cocok `[a-z0-9][a-z0-9-]*\.php`; berkas tersembunyi dan subdirektori diabaikan. Seeder drop-in wajib idempoten (`updateOrCreate`/`firstOrCreate`) dan memakai placeholder/data netral perusahaan tanpa hardcode brand, domain, logo, atau tenant (ambil dari `Setting`/`config`/`.env`, lihat Rule 0).

## Checklist: Membuat Module Baru


### Frontend

- [ ] Config di `utils/entity-configs/{module}.ts` (simple atau complex)
- [ ] Page file di `pages/{module-slug}/index.tsx`
- [ ] Route di `app-routes.tsx`
- [ ] Sibling files: `Columns.tsx`, `Filters.tsx`, `Form.tsx` (pakai `useEntityForm`), `ViewModal.tsx` (pakai `ViewField` + `memo`)
- [ ] Form prop: selalu gunakan `entity` (bukan nama spesifik)
- [ ] `npm run types` clean

### Backend

- [ ] Model: `@use HasFactory`, `@var list<string>`, `@var array<string, string>`, no redundant timestamp casts
- [ ] Entitas dengan route/halaman detail: kolom `ulid` (unique), route key `ulid`, Resource mengekspos `ulid` (lihat **Kunci URL publik (ULID)**)
- [ ] Controller: `destroyModel()` di `destroy()`, `loadResourceRelations()` di `show()`
- [ ] Export: `ShouldAutoSize`, typed `$filters`, `columns()` pattern
- [ ] Request/Resource/Collection sesuai family (SimpleCrud\* atau custom)
- [ ] PHPStan clean
- [ ] Pest tests: Controller + Export + Model

### Testing

- [ ] Pest group: `->group('{module-slug}')` (kebab-case)
- [ ] E2E: `tests/e2e/{module-slug}/{module}.spec.ts`
- [ ] E2E field tanggal: ganti nilai lewat `changeDateFieldValue(page, dialog, label)` dan assert payload `yyyy-MM-dd`

---

## Format angka & tanggal

Satu pintu: `resources/js/utils/formatters.ts`. Jangan memanggil `Intl.NumberFormat`, `toLocaleString`, atau literal `'id-ID'` / `'IDR'` langsung di komponen.

Sumber nilai:
- **Pemisah angka, simbol & digit mata uang, pola tanggal** → pengaturan regional perusahaan (`currency`, `number_format_decimal`, `number_format_thousand`, `number_format_hide_decimal`, `date_format`). Dibagikan dari `/api/me` oleh `auth-context.tsx` ke `utils/number-format.ts` dan `utils/date-format.ts`.
- **Locale format tetap** `FORMAT_LOCALE = 'id-ID'` (dari `utils/formatters.ts`) dipakai untuk `formatNumber` dan `formatCurrency`. Ini hanya penentu posisi simbol; locale UI tidak dipakai.
- **Nama bulan / teks tanggal** (`formatMonth`, nama bulan di `formatDate`/`formatDateTime`) → locale UI (`getStoredLocale()` dari `lib/locale-storage.ts`).
- Locale UI **tidak** mengubah angka maupun simbol mata uang. Contoh: locale `en` dan `id` sama-sama menghasilkan `Rp 1.234.567`, bukan `IDR 1,234,567`.

API:

| Fungsi | Contoh hasil | Catatan |
| ------ | ------------ | ------- |
| `formatNumber(value, { minimumFractionDigits?, maximumFractionDigits? })` | `1.234,5` | Kosong / tidak valid → `-` |
| `formatCurrency(value, { currency?, maximumFractionDigits? })` | `Rp 1.500` | `currency` kosong di Setting → angka tanpa simbol (tanpa fallback IDR) |
| `formatDate(value, { fallback? })` | `26/11/2026` | Pola dari `date_format` |
| `formatDateTime(value)` | `26/11/2026 14:30` | Tanggal + jam 24 jam |
| `formatTime(value, { withSeconds? })` | `14:30` | |
| `formatMonth(value)` | `Nov 2026` | Nama bulan mengikuti locale UI |
| `formatRupiah(value)` | `Rp 2.000,00` (IDR) | **Deprecated**. Perilaku lama dikunci: locale `id-ID`, mata uang dari Setting, digit pecahan default mata uang. Tidak sama dengan `formatCurrency` (yang tanpa pecahan nol) |

Pemakaian:

```ts
import { formatCurrency, formatDate, formatNumber } from '@/utils/formatters';

formatCurrency(order.total);          // Setting currency + pemisah perusahaan
formatNumber(item.quantity, { maximumFractionDigits: 2 });
formatDate(order.created_at);
```

Test: pure function, tanpa page, di `tests/e2e/misc/format-helpers.spec.ts` (memakai `@playwright/test`, tanpa runner unit terpisah). Set Setting di test lewat `setRegionalNumberFormatSettings` / `setRegionalDateFormatSettings`.

Migrasi pemanggil dilakukan bertahap per modul (lihat issue #527).

---

## Helper Reference

| Helper                       | Location                                            | Purpose                                  |
| ---------------------------- | --------------------------------------------------- | ---------------------------------------- |
| `useEntityForm`              | `hooks/useEntityForm.ts`                            | Eliminates form setup boilerplate        |
| `createSimpleEntityConfig`   | `utils/entity-configs/shared.ts`                    | Config for name-only entities            |
| `createComplexEntityConfig`  | `utils/entity-configs/shared.ts`                    | Config for multi-field entities          |
| `createEntityCrudPage`       | `components/common/EntityCrudPage.tsx`              | Page factory from config                 |
| `ReportDataTablePage`        | `components/common/ReportDataTablePage.tsx`         | Report page shell                        |
| `ViewField`                  | `components/common/ViewField.tsx`                   | Consistent field display                 |
| `ViewModalShell`             | `components/common/ViewModalShell.tsx`              | Modal wrapper                            |
| `EntityForm`                 | `components/common/EntityForm.tsx`                  | Form dialog wrapper                      |
| `InteractsWithExportFilters` | `Exports/Concerns/InteractsWithExportFilters.php`   | Export helpers (columns, filters, dates) |
| `LoadsResourceRelations`     | `Controllers/Concerns/LoadsResourceRelations.php`   | Relation loading trait                   |
| `StoresItemsInTransaction`   | `Controllers/Concerns/StoresItemsInTransaction.php` | Transaction form pattern                 |
| `destroyModel()`             | `Controller.php` (base)                             | Standard delete response                 |
| `toDateInputValue`           | `utils/date-format.ts`                              | Normalisasi nilai tanggal ke `yyyy-MM-dd` |
| `changeDateFieldValue`       | `tests/e2e/helpers.ts`                              | Ganti nilai `DatePickerField` di E2E     |
