---
name: feature-import
description: Workflow untuk menambahkan fitur import data melalui file Excel pada modul CRUD existing.
---

# Feature Import Excel

Skill ini digunakan untuk menambahkan fitur **Import** (biasanya via `.xlsx`, `.xls`, `.csv`) pada modul CRUD yang sudah ada. Arsitektur fitur import ini mengadopsi pola yang digunakan pada modul `Employee` dan `Supplier`.

## 1. Persiapan & Analisis

Sebelum membuat file, pelajari modul target:
1. Pahami struktur tabel dan kolom mandatory.
2. Identifikasi _Foreign Key_ (FK) referensi yang diperlukan. Misalnya, field `department_id` mereferensikan tabel `departments`. Di excel, user akan mengisi _Nama Department_, bukan ID.
3. Identifikasi _Unique Key_ untuk kebutuhan _Upsert_ (Insert atau Update). Misalnya email pada _Employee_, email/nama pada _Supplier_, atau kode pada _Asset_.

## 2. Struktur Backend

> **Berkas import wajib chunk upload (#813/#812/#847).** Jangan memakai `'file'`/`mimes:`/`max:` multipart dan jangan memakai `$request->file('file')`. Semua modul import memakai satu purpose bersama `import_spreadsheet` (sudah terdaftar di `config/uploads.php`: ekstensi xlsx/xls/csv, maks 10 MB) — tidak perlu purpose baru per modul. Frontend memakai `useChunkedUpload` + `ChunkedFileInput` (via `resources/js/components/common/ImportDialog.tsx`) dan form hanya mengirim `upload_id`. Backend memvalidasi token dengan `UploadTokenRule` (`App\Support\Uploads\UploadTokenRule`) dan mengonsumsinya lewat `ConsumeImportSpreadsheetAction` (yang memanggil `PromoteChunkedUploadAction` di dalam transaksi). Detail: `docs/development-patterns.md` → **Unggah berkas**.

Fitur import membutuhkan 4 komponen utama di backend:

### A. Importer Class (`app/Imports/{Module}Import.php`)

Gunakan library `Maatwebsite\Excel`.
- Harus meng-implement: `ToCollection`, `WithHeadingRow`, `SkipsEmptyRows`.
- Class ini bertugas memvalidasi, memetakan FK, dan melakukan upsert baris per baris.
- **Penting:** _Load_ semua kemungkinan FK lookup di `__construct()` menggunakan `pluck('id', 'name')` untuk mencegah query `N+1` di dalam looping import.
- Format laporan return: simpan jumlah `importedCount`, `skippedCount`, dan detail `errors` (array assoc dengan keys `row`, `field`, `message`).

### B. Action Class (`app/Actions/{Modules}/Import{Modules}Action.php`)

Class logika yang meng-orkestrasikan proses import.
- Menerima `UploadedFile` sementara (dari `ConsumeImportSpreadsheetAction`, bukan dari multipart request).
- Menjalankan `Excel::import(new {Module}Import, $file)`.
- Mengembalikan array associative summary (`imported`, `skipped`, `errors`) yang diambil dari class Importer.

### C. Form Request (`app/Http/Requests/{Modules}/Import{Module}Request.php`)

Memvalidasi token unggah. Cukup extend base class yang sudah ada (rule `'upload_id' => ['required', 'string', new UploadTokenRule('import_spreadsheet')]` sudah ada di sana):

```php
use App\Http\Requests\ImportSpreadsheetUploadRequest;

class Import{Module}Request extends ImportSpreadsheetUploadRequest
{
    // Intentionally empty. Behavior is inherited from the base class.
}
```

Referensi: `app/Http/Requests/Suppliers/ImportSupplierRequest.php`, `app/Http/Requests/ImportSpreadsheetUploadRequest.php`.

### D. Controller & Route

1. Buka `{Module}Controller.php`. Tambahkan method (referensi: `SupplierController::import`):
   ```php
   use App\Actions\{Modules}\Import{Modules}Action;
   use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
   use App\Http\Requests\{Modules}\Import{Module}Request;
   use Illuminate\Http\JsonResponse;
   use Illuminate\Http\UploadedFile;

   public function import(Import{Module}Request $request, ConsumeImportSpreadsheetAction $consume): JsonResponse
   {
       $summary = $consume->executeFromRequest(
           $request,
           fn (UploadedFile $file): array => (new Import{Modules}Action)->execute($file),
       );

       return response()->json($summary);
   }
   ```
   Gunakan import di header file. Jangan tulis FQCN seperti `\App\Actions\...` atau `\Illuminate\...` langsung di body method. Untuk modul multi-perusahaan, teruskan `$this->activeCompanyId($request)` ke Action seperti `SupplierController`.
2. Buka `routes/api/{module}.php` (bukan `routes/api.php`, yang hanya loader). Tambahkan route `POST`:
   ```php
   Route::post('{slug}/import', [Controller::class, 'import'])
       ->name('{slug}.import')
       ->middleware('permission:{slug}.create,true');
   ```

## 3. Struktur Frontend

1. **Komponen Dialog:** Re-use generic `resources/js/components/common/ImportDialog.tsx` (sudah memakai `useChunkedUpload` + `ChunkedFileInput` dengan purpose `import_spreadsheet`); buat `Import{Module}Dialog.tsx` hanya bila perlu perilaku khusus, dan tetap memakai kedua primitive tersebut.
   - Input berkas wajib `ChunkedFileInput` (bukan `<input type=file>` polos); payload ke `/api/{slug}/import` hanya `{ upload_id }`.
   - Harus terdapat tombol **Download Template**. Template ini bisa sekadar file excel statis `.xlsx` kosong yang hanya berisi _Heading_ sesuai format _Import_, diletakkan pada folder `/public/templates/` (misal `/templates/import_{module}.xlsx`), atau di-generate *on the fly* di backend/frontend (jika diminta spesifik).
   - Tampilkan _progress state_ (loading) selama request.
   - Punya komponen untuk merender hasil (Success count, Skipped count, dan tabel/list Error).
2. **Tombol Trigger:** Tambahkan tombol **Import** bersebelahan dengan tombol **Export** di halaman `{module}/index.tsx`.
3. Gunakan state management via React Query (atau wrapper internal seperti `useMutation`) dengan endpoint `/api/{slug}/import`.

## 4. Testing (Pest & Playwright)

### Pest (`tests/Feature/{Modules}/{Module}ImportTest.php`)
- Group annotation: `->group('{slug}')` wajib ada di level atas (pest file).
- Test upload valid data.
- Test missing/invalid fields (mengembalikan validation error custom di array _summary_ baris).
- Test foreign key tidak valid (mengembalikan error _not found_ di baris).
- Test duplicate / Upsert logic.
- Test endpoint mereturn `422` jika `upload_id` hilang/tidak valid (dan multipart `file` langsung ditolak).
- Test token unggah: `upload_id` milik pengguna lain, purpose salah, sudah dipakai, dan kedaluwarsa ditolak (#813).
- Import `Sanctum`, `Storage`, `Excel`, `Carbon`, dan model terkait di header file. Hindari FQCN seperti `\Laravel\Sanctum\Sanctum::actingAs(...)` atau `\Illuminate\Support\Facades\Storage::fake(...)` di body test.

### Playwright (`tests/e2e/{slug}/{module}.spec.ts`)
- Tambahkan test untuk men-trigger open modal import.
- (Opsional) simulasi file upload dan verifikasi API response ter-render di tabel summary hasil import.
