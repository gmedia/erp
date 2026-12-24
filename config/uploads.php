<?php

// Konfigurasi chunk upload (#813). Setiap purpose mendefinisikan ekstensi, MIME hasil
// deteksi isi berkas (finfo), ukuran maksimum, dan folder permanen tujuan. Purpose
// modul nyata ditambahkan di issue migrasi masing-masing (U1–U5).
return [

    /*
    |--------------------------------------------------------------------------
    | Disk
    |--------------------------------------------------------------------------
    |
    | Disk object storage aplikasi. Berkas hasil gabungan disimpan di
    | `tmp/uploads/{ulid}` lalu dipindah ke folder permanen saat dipakai.
    |
    */

    'disk' => env('UPLOADS_DISK', env('FILESYSTEM_DISK', 'local')),

    /*
    |--------------------------------------------------------------------------
    | Potongan sementara
    |--------------------------------------------------------------------------
    |
    | Potongan disimpan di disk lokal sementara sebelum digabung. Penggabungan
    | dilakukan secara streaming, tidak pernah memuat seluruh berkas ke memori.
    |
    */

    'chunks_disk' => env('UPLOADS_CHUNKS_DISK', 'local'),

    'chunk_directory' => 'chunks',

    'temp_directory' => 'tmp/uploads',

    'chunk_size' => 1024 * 1024,

    /*
    |--------------------------------------------------------------------------
    | Masa berlaku & pembersihan
    |--------------------------------------------------------------------------
    */

    'expires_after_hours' => 24,

    /*
    |--------------------------------------------------------------------------
    | Purpose
    |--------------------------------------------------------------------------
    |
    | `folder` = folder permanen pada disk tujuan (dengan nama berkas acak).
    | `disk` (opsional) = `export` untuk memakai disk ekspor (`ExportStorage`);
    |   tanpa `disk` memakai `uploads.disk`.
    | `extensions` dan `mimes` adalah whitelist; MIME dibaca dari isi berkas.
    | `max_kb` adalah ukuran maksimum dalam kilobyte.
    |
    */

    'purposes' => [
        'test' => [
            'folder' => 'test-uploads',
            'extensions' => ['txt', 'jpg', 'png'],
            'mimes' => ['text/plain', 'image/jpeg', 'image/png'],
            'max_kb' => 1024,
        ],

        // Foto peminjaman kendaraan (#826, U1). Folder permanen sama dengan
        // sebelumnya agar berkas lama tetap terbaca. Batas ukuran satu sumber:
        // `vehicle_loan.photo_max_mb` (dibaca di kedua berkas config dari env yang sama).
        'vehicle_loan_selfie' => [
            'folder' => 'vehicle-loans/pickups',
            'extensions' => ['jpg', 'jpeg', 'png'],
            'mimes' => ['image/jpeg', 'image/png'],
            'max_kb' => (int) env('VEHICLE_LOAN_PHOTO_MAX_MB', 20) * 1024,
        ],
        'vehicle_loan_handover_photo' => [
            'folder' => 'vehicle-loans/returns',
            'extensions' => ['jpg', 'jpeg', 'png'],
            'mimes' => ['image/jpeg', 'image/png'],
            'max_kb' => (int) env('VEHICLE_LOAN_PHOTO_MAX_MB', 20) * 1024,
        ],
        'vehicle_loan_condition_photo' => [
            'folder' => 'vehicle-loans/returns',
            'extensions' => ['jpg', 'jpeg', 'png'],
            'mimes' => ['image/jpeg', 'image/png'],
            'max_kb' => (int) env('VEHICLE_LOAN_PHOTO_MAX_MB', 20) * 1024,
        ],

        // Rilis APK aplikasi mobile (#836, U3). Folder permanen sama dengan sebelumnya
        // agar rilis lama tetap dapat diunduh. Batas 150 MB mengikuti default lama
        // `mobile_app_max_upload_mb`; tidak dinaikkan.
        'mobile_app_release_apk' => [
            'folder' => 'mobile-app-releases',
            'extensions' => ['apk'],
            'mimes' => [
                'application/vnd.android.package-archive',
                'application/zip',
                'application/x-zip-compressed',
                'application/octet-stream',
            ],
            'max_kb' => (int) env('MOBILE_APP_MAX_UPLOAD_MB', 150) * 1024,
        ],

        // Logo & favicon perusahaan (#835, U4). Folder dan batas ukuran sama dengan
        // unggahan multipart sebelumnya (AdminSettingRequest::LOGO_MAX_KB,
        // CompanyFaviconRequest::MAX_KB) agar berkas lama tetap terbaca.
        'company_logo' => [
            'disk' => 'branding',
            'folder' => 'branding/logos',
            'extensions' => ['svg'],
            'mimes' => ['image/svg+xml', 'text/plain'],
            'max_kb' => 2048,
        ],
        // Logo entitas perusahaan (T4D-PR1, #1069). Terpisah dari `company_logo` (branding global,
        // SVG saja) karena logo entitas boleh berformat raster.
        'company_entity_logo' => [
            'disk' => 'branding',
            'folder' => 'companies/logos',
            'extensions' => ['png', 'jpg', 'jpeg', 'webp', 'svg'],
            'mimes' => ['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml', 'text/plain'],
            'max_kb' => 2048,
        ],
        // Gambar tanda tangan penanda tangan dokumen PDF perusahaan (#2074). Format dan batas sama dengan logo entitas,
        // tetapi di disk privat: berkasnya hanya dibaca server untuk disisipkan ke PDF, tidak pernah lewat URL (#2081).
        'company_signature' => [
            'disk' => 'export_private',
            'folder' => 'companies/signatures',
            'extensions' => ['png', 'jpg', 'jpeg', 'webp', 'svg'],
            'mimes' => ['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml', 'text/plain'],
            'max_kb' => 2048,
        ],
        'company_favicon' => [
            'disk' => 'branding',
            'folder' => 'branding/favicons',
            'extensions' => ['png', 'ico', 'svg', 'webp'],
            'mimes' => ['image/png', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/svg+xml', 'image/webp'],
            'max_kb' => 512,
        ],

        // Dokumen pendukung mutasi aset (#834, U2). Aturan ekstensi dan batas 5 MB
        // sama dengan aturan multipart lama. Folder dan disk sama dengan
        // ExportStorage agar berkas lama dan baru dibaca dari tempat yang sama.
        // Berkas CV/resume pelamar recruitment (T6D-PR1, #1391). Dokumen saja; batas 5 MB.
        'recruitment_resume' => [
            'folder' => 'recruitment/resumes',
            'extensions' => ['pdf', 'doc', 'docx'],
            'mimes' => [
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ],
            'max_kb' => 5120,
        ],

        'asset_movement_document' => [
            'folder' => 'asset-movements/documents',
            'disk' => 'export',
            'extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
            'max_kb' => 5120,
        ],

        // Bukti kwitansi kas kecil (T3B-PR1, #1036). Disk export agar berkas dapat diunduh
        // lewat jalur ExportStorage yang sama dengan dokumen lain.
        'expense_receipt' => [
            'folder' => 'treasury/expense-receipts',
            'disk' => 'export',
            'extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
            'max_kb' => 5120,
        ],

        // Lampiran voucher kas kecil (T3B-PR1, #1036), disk dan batas sama dengan kwitansi.
        'petty_cash_voucher' => [
            'folder' => 'treasury/petty-cash-vouchers',
            'disk' => 'export',
            'extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
            'max_kb' => 5120,
        ],

        // Bukti bayar non-tunai POS (T6C-POS-PR3, #1250): foto struk EDC/transfer. Disk ekspor (privat),
        // batas 5 MB. Dipakai kasir lewat token terbatas `pos:operate` (hanya purpose ini yang diizinkan).
        'pos_payment_proof' => [
            'folder' => 'pos-payment-proofs',
            'disk' => 'export',
            'extensions' => ['jpg', 'jpeg', 'png', 'pdf'],
            'mimes' => ['image/jpeg', 'image/png', 'application/pdf'],
            'max_kb' => 5120,
        ],

        // Lampiran tagihan vendor dari portal (T5B-PR4, #1295). Disk ekspor privat: berkas hanya
        // boleh diakses staf internal lewat jalur terautentikasi, bukan URL publik. Batas 10 MB.
        'vendor_portal_bill_attachment' => [
            'folder' => 'portal/supplier-bills',
            'disk' => 'export_private',
            'extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
            'max_kb' => 10240,
        ],

        // Lampiran pendukung jurnal dan faktur pelanggan (#2075): bukti transfer, faktur pajak, memo.
        // Disk ekspor privat; hanya diunduh lewat endpoint ber-izin. Batas 10 MB.
        'journal_entry_attachment' => [
            'folder' => 'accounting/journal-entries',
            'disk' => 'export_private',
            'extensions' => ['pdf', 'jpg', 'jpeg', 'png', 'webp'],
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
            'max_kb' => 10240,
        ],
        'customer_invoice_attachment' => [
            'folder' => 'receivables/customer-invoices',
            'disk' => 'export_private',
            'extensions' => ['pdf', 'jpg', 'jpeg', 'png', 'webp'],
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
            'max_kb' => 10240,
        ],

        // Foto kunjungan Field Sales (T6C-FS-PR2, #1457). Koordinat/foto kunjungan adalah data
        // pribadi (UU PDP), jadi disk privat tanpa URL publik. Batas 10 MB untuk foto kamera.
        'field_sales_visit_photo' => [
            'folder' => 'field-sales/visit-photos',
            'disk' => 'export_private',
            'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
            'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            'max_kb' => 10240,
        ],

        // Lampiran balasan omnichannel (issue #1489). Disk privat: berkas hanya dibaca
        // server untuk dilampirkan ke email atau diunggah ke penyedia pesan, tidak
        // pernah diakses lewat URL publik. Batas 10 MB.
        'omnichannel_attachment' => [
            'folder' => 'omnichannel/attachments',
            'disk' => 'export_private',
            'extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx'],
            'mimes' => [
                'application/pdf',
                'image/png',
                'image/jpeg',
                'image/webp',
                'text/plain',
                'text/csv',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/x-ole-storage',
                'application/CDFV2',
            ],
            'max_kb' => 10240,
        ],

        // Lampiran proyek (T4C-PR1, #1073): kontrak, SOW, dan dokumen pendukung. Disk ekspor, batas 10 MB.
        'project_attachment' => [
            'folder' => 'projects/attachments',
            'disk' => 'export',
            'extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'doc', 'docx', 'xls', 'xlsx'],
            'mimes' => [
                'application/pdf',
                'image/png',
                'image/jpeg',
                'image/webp',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/x-ole-storage',
                'application/CDFV2',
            ],
            'max_kb' => 10240,
        ],

        // Lampiran cuti karyawan (#1046, T3A-PR3a). Disk ekspor agar berkas dapat diunduh
        // lewat URL yang sama dengan dokumen pendukung lain. Batas 5 MB.
        'leave_attachment' => [
            'folder' => 'hr/leave-attachments',
            'disk' => 'export',
            'extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
            'max_kb' => 5120,
        ],

        // Spreadsheet import massal (#847, U5 PR 1). Ekstensi dan batas 10 MB sama dengan
        // aturan multipart `ImportFileRequest` (mimes:xlsx,xls,csv,txt; max:10240).
        // Berkas hanya dibaca sementara oleh importer dan dihapus setelah impor selesai.
        'import_spreadsheet' => [
            'folder' => 'imports/spreadsheets',
            'extensions' => ['xlsx', 'xls', 'csv', 'txt'],
            // finfo mendeteksi .xlsx sebagai kontainer ZIP dan .xls sebagai OLE (CFB).
            // CSV/TXT terbaca sebagai text/plain atau text/csv.
            'mimes' => [
                'application/zip',
                'application/vnd.ms-excel',
                'application/x-ole-storage',
                'application/CDFV2',
                'text/csv',
                'text/plain',
            ],
            'max_kb' => 10240,
        ],

        // Spreadsheet cutover migrasi data (T7A-PR1, #1577). Berisi saldo awal/neraca calon
        // pelanggan sehingga disimpan di disk privat `export_private` tanpa URL publik.
        // Hanya xlsx/csv/txt; legacy `.xls` (BIFF/OLE) sengaja ditolak di ekstensi dan MIME.
        'migration_cutover_spreadsheet' => [
            'folder' => 'migration-cutover',
            'disk' => 'export_private',
            'extensions' => ['xlsx', 'csv', 'txt'],
            'mimes' => [
                'application/zip',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'text/csv',
                'text/plain',
                'text/x-csv',
                'application/csv',
            ],
            'max_kb' => 51200,
        ],

        // Impor mutasi bank (T5B-PR8, #1300). Berkas statement disimpan privat di
        // `banking/statements` sebagai bukti impor; hanya CSV/TXT yang diterima.
        // `application/octet-stream` sengaja tidak diizinkan agar biner tak dikenal ditolak.
        'bank_statement_import' => [
            'folder' => 'banking/statements',
            'extensions' => ['csv', 'txt'],
            'mimes' => [
                'text/csv',
                'text/plain',
                'text/x-csv',
                'application/csv',
                'application/vnd.ms-excel',
            ],
            'max_kb' => 10240,
        ],

        // Lampiran Bill of Materials (T4B-PR1, #1071): gambar kerja, spesifikasi, DXF, dan daftar material.
        // finfo mendeteksi .xlsx sebagai kontainer ZIP, serta .dxf (ASCII) dan .csv sebagai teks biasa.
        // `application/octet-stream` sengaja TIDAK diizinkan agar biner tak dikenal ditolak.
        'bom_attachment' => [
            'folder' => 'manufacturing/boms',
            'extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'dxf', 'csv', 'xlsx'],
            'mimes' => [
                'application/pdf',
                'image/png',
                'image/jpeg',
                'image/webp',
                'image/vnd.dxf',
                'image/x-dxf',
                'application/dxf',
                'text/csv',
                'text/plain',
                'application/zip',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
            'max_kb' => 10240,
        ],

        // PDF sumber e-Meterai (T7B2-PR4, #1623). Dokumen legal yang akan dimeteraikan
        // penyedia (Peruri/generic HTTPS) disimpan di disk privat tanpa URL publik. Batas 10 MB.
        'emeterai_source_pdf' => [
            'folder' => 'emeterai/sources',
            'disk' => 'export_private',
            'extensions' => ['pdf'],
            'mimes' => ['application/pdf'],
            'max_kb' => 10240,
        ],

        // Dokumen sumber AP OCR (T8A-PR3b, #1650). Tagihan pemasok yang akan diekstrak
        // disimpan di disk privat tanpa URL publik. Batas 10 MB; `application/octet-stream`
        // sengaja tidak diizinkan agar biner tak dikenal ditolak.
        'supplier_bill_ocr_document' => [
            'folder' => 'ap-ocr/documents',
            'disk' => 'export_private',
            'extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'webp'],
            'mimes' => ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'],
            'max_kb' => 10240,
        ],
    ],

];
