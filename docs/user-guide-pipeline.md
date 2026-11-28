# Panduan: Pipeline

## Gambaran Umum

Panduan ini menjelaskan cara menyiapkan dan menggunakan fitur **Pipeline** pada sistem ERP, dengan fokus pada modul **Aset**. Pipeline mengatur **lifecycle (siklus hidup)** sebuah entitas -- dari status awal saat dibuat, melewati berbagai tahapan, hingga status akhir.

## Menu & Navigasi

| Menu | URL | Izin Akses / Fungsi |
|:---|:---|:---|
| Pengaturan > Pipeline | `/pipelines` | `pipeline` -- Mengelola pipeline, status, transisi, dan aksi |
| Dasbor Pipeline | `/pipeline-dashboard` | `pipeline_dashboard` -- Pemantauan pipeline secara visual |
| Jejak Audit Pipeline | `/pipeline-audit-trail` | `pipeline_audit_trail` -- Melihat log seluruh transisi status |

---

## 1. Konsep Dasar

### Apa itu Pipeline?

Pipeline adalah **alur kerja (workflow)** yang mengatur urutan status suatu entitas. Bayangkan seperti jalur pipa — data mengalir dari satu tahap ke tahap berikutnya sesuai aturan yang sudah ditetapkan.

### Komponen Pipeline

| Komponen | Penjelasan | Contoh |
|:---|:---|:---|
| **Pipeline** | Templat alur kerja untuk satu jenis entitas | "Asset Lifecycle" |
| **State (Status)** | Tahapan/kondisi yang valid dalam pipeline | Draft, Active, Disposed |
| **Transition (Transisi)** | Perpindahan dari satu status ke status lain | Draft → Active ("Activate") |
| **Action (Aksi)** | Efek otomatis saat transisi terjadi | Perbarui kolom `status`, kirim notifikasi |

### Tipe Status

| Tipe | Penjelasan |
|:---|:---|
| **Initial** | Status awal saat entitas pertama kali masuk pipeline. Hanya boleh **satu** per pipeline. |
| **Intermediate** | Status perantara selama lifecycle berlangsung. Bisa ada banyak. |
| **Final** | Status akhir yang menandakan lifecycle selesai. Entitas tidak bisa berpindah lagi dari sini. |

---

## 2. Akses Menu Pipeline

Manajemen Pipeline berada di bawah menu **Admin**:

> **Admin** → **Pipeline**

Untuk mengakses menu ini, pengguna harus memiliki izin akses `pipeline`.

---

## 3. Penyiapan Pipeline (Admin)

### 3.1 Membuat Pipeline Baru

1. Buka **Pengaturan → Pipeline**.
2. Klik tombol **Tambah** di bagian atas halaman.
3. Isi formulir berikut:

| Kolom | Keterangan | Contoh |
|:---|:---|:---|
| **Pipeline Name** | Nama deskriptif pipeline | `Asset Lifecycle` |
| **Code** | Kode unik (huruf kecil, garis bawah) | `asset_lifecycle` |
| **Entity Type** | Pilih jenis entitas yang dikelola | `Asset` |
| **Version** | Nomor versi (bawaan: 1) | `1` |
| **Description** | Deskripsi opsional | `Mengelola lifecycle aset dari draft hingga disposed` |
| **Conditions (JSON)** | Kondisi kapan pipeline berlaku (opsional) | `{"asset_type": "vehicle"}` |
| **Status** | Aktif / Tidak Aktif | `Active` |

4. Klik **Simpan** untuk menyimpan pipeline.

> [!NOTE]
> Kolom **Conditions** bisa dikosongkan jika pipeline berlaku untuk semua entitas dari tipe yang dipilih. Isi dengan format JSON jika ingin pipeline hanya berlaku untuk subset tertentu (misalnya aset kendaraan saja).

### 3.2 Menambahkan Status

Setelah pipeline disimpan, klik **Ubah** pada pipeline tersebut. Formulir akan menampilkan 3 tab: **Rincian**, **Status**, dan **Transisi**.

1. Klik tab **Status**.
2. Klik tombol **Tambah Status**.
3. Isi baris baru yang muncul di tabel:

| Kolom | Keterangan | Contoh |
|:---|:---|:---|
| **Code** | Kode status (huruf kecil) | `draft` |
| **Name** | Nama tampilan | `Draft` |
| **Type** | Pilih: Initial / Intermediate / Final | `Initial` |
| **Order** | Urutan tampilan di UI (angka) | `0` |
| **Color** | Warna HEX untuk lencana | `#6B7280` |
| **Icon** | Nama ikon dari Lucide Icons | `FileEdit` |

4. Klik ikon centang (centang hijau) untuk menyimpan status.
5. Ulangi untuk semua status yang diperlukan.

> [!IMPORTANT]
> - Setiap pipeline **wajib** memiliki tepat **satu status bertipe Initial**.
> - Pipeline harus memiliki **minimal satu status bertipe Final**.
> - Untuk mengubah status yang sudah ada, klik ikon ubah pada baris tersebut.
> - Untuk menghapus status, klik ikon hapus. **Hati-hati**: jangan hapus status yang sudah digunakan oleh entitas.

#### Referensi Warna yang Disarankan

| Status | Warna | Kode HEX |
|:---|:---|:---|
| Draft / Baru | Abu-abu | `#6B7280` |
| Active / Aktif | Hijau | `#10B981` |
| Maintenance / Perbaikan | Kuning | `#F59E0B` |
| Disposed / Dibuang | Merah | `#EF4444` |
| Lost / Hilang | Merah Tua | `#DC2626` |
| Cancelled / Dibatalkan | Abu-abu Terang | `#9CA3AF` |

#### Referensi Ikon yang Tersedia

Ikon menggunakan nama dari pustaka [Lucide Icons](https://lucide.dev/icons/). Beberapa contoh:

| Ikon | Nama |
|:---|:---|
| FileEdit | `FileEdit` |
| CircleCheck | `CircleCheck` |
| Wrench | `Wrench` |
| Trash2 | `Trash2` |
| XCircle | `XCircle` |
| Package | `Package` |
| AlertTriangle | `AlertTriangle` |

### 3.3 Menambahkan Transisi

Transisi mendefinisikan **perpindahan antar status** — tombol aksi apa yang muncul dan kapan.

1. Klik tab **Transisi** pada formulir Ubah Pipeline.
2. Klik tombol **Tambah Transisi**.
3. Akan muncul dialog formulir dengan dua tab: **Rincian** dan **Aksi**.

#### Tab Rincian

| Kolom | Keterangan | Contoh |
|:---|:---|:---|
| **From State** | Status asal | `Draft` |
| **To State** | Status tujuan | `Active` |
| **Name** | Label tombol aksi yang muncul di UI | `Activate` |
| **Code** | Kode unik transisi | `activate` |
| **Description** | Penjelasan opsional | `Mengaktifkan aset dari draft` |
| **Required Permission** | Izin akses yang diperlukan untuk menjalankan transisi | `assets.activate` |
| **Sort Order** | Urutan tampilan tombol | `10` |
| **Guard Conditions (JSON)** | Syarat tambahan agar transisi bisa dijalankan | `{"field_checks": [{"field": "purchase_cost", "operator": ">", "value": 0}]}` |

#### Pengaturan Boolean

| Kolom | Keterangan |
|:---|:---|
| **Confirmation** | Jika `Yes`, pengguna harus konfirmasi melalui dialog sebelum transisi dijalankan |
| **Comment** | Jika `Yes`, pengguna **wajib** mengisi komentar saat menjalankan transisi |
| **Approval** | Jika `Yes`, transisi akan memicu proses persetujuan berjenjang |
| **Aktif** | Apakah transisi ini aktif atau tidak |

4. Klik **Simpan Transisi** untuk menyimpan.

> [!TIP]
> - **Confirmation** cocok untuk aksi yang berdampak besar (misal: Dispose, Mark as Lost).
> - **Comment** cocok untuk aksi yang memerlukan alasan / catatan audit (misal: Dispose harus ada keterangan mengapa).
> - **Permission** memastikan hanya pengguna tertentu yang bisa menjalankan transisi. Jika dikosongkan, semua pengguna bisa menjalankan transisi.

### 3.4 Menambahkan Aksi pada Transisi

Aksi adalah **efek samping otomatis** yang dijalankan saat transisi berhasil. Misalnya: perbarui kolom `status`, kirim notifikasi, atau buat catatan baru.

1. Pada dialog formulir transisi, klik tab **Aksi**.
2. Klik tombol **Tambah Aksi**.
3. Untuk setiap aksi, isi:

| Kolom | Keterangan |
|:---|:---|
| **Action Type** | Jenis aksi (lihat tabel di bawah) |
| **Order** | Urutan eksekusi (angka, dijalankan dari yang terkecil) |
| **On Failure** | Apa yang terjadi jika aksi gagal: `Abort` (hentikan semua), `Continue` (lanjutkan), atau `Log & Continue` |
| **Configuration (JSON)** | Konfigurasi aksi dalam format JSON |

#### Jenis Tipe Aksi

| Action Type | Penjelasan | Contoh Configuration |
|:---|:---|:---|
| **Update Field** | Mengubah kolom di entitas | `{"field": "status", "value": "active"}` |
| **Create Record** | Membuat catatan baru di tabel lain | `{"model": "AssetMovement", "data": {"movement_type": "dispose"}}` |
| **Send Notification** | Mengirim notifikasi ke pengguna/peran | `{"channel": "database", "recipients": {"type": "role", "value": "asset-manager"}}` |
| **Dispatch Job** | Menjalankan tugas latar belakang | `{"job": "App\\Jobs\\CalculateDepreciation"}` |
| **Trigger Approval** | Memulai proses persetujuan | `{"approval_flow_code": "asset_disposal"}` |
| **Webhook** | Kirim permintaan HTTP ke sistem eksternal | `{"url": "https://api.example.com/webhook", "method": "POST"}` |
| **Custom** | Menjalankan kode khusus | `{"class": "App\\Actions\\Pipeline\\HandleDisposal", "method": "execute"}` |

> [!IMPORTANT]
> Aksi yang paling umum digunakan adalah **Update Field** — untuk menjaga agar kolom `status` di tabel entitas tetap sinkron dengan status pipeline. Pastikan setiap transisi memiliki aksi ini agar data konsisten.

---

## 4. Mengelola Pipeline

### Daftar Pipeline

Halaman **Pengaturan → Pipeline** menampilkan tabel daftar semua pipeline yang sudah dibuat. Kolom yang ditampilkan:

| Kolom | Penjelasan |
|:---|:---|
| **Name** | Nama pipeline |
| **Code** | Kode unik |
| **Entity** | Jenis entitas (Aset, Pesanan Pembelian, dll.) |
| **Version** | Nomor versi |
| **Creator** | Nama pengguna yang membuat |
| **Status** | Aktif / Tidak Aktif |

### Aksi yang Tersedia

- **Lihat** — Melihat rincian pipeline (hanya baca).
- **Ubah** — Mengubah pipeline beserta status dan transisi.
- **Hapus** — Menghapus pipeline. Hanya bisa dilakukan jika tidak ada entitas yang menggunakannya.
- **Ekspor** — Mengekspor daftar pipeline ke file Excel/CSV.
- **Pencarian** — Mencari pipeline berdasarkan nama atau kode.

### Menonaktifkan Pipeline

Jika pipeline tidak lagi digunakan tetapi masih ada data historis yang merujuk padanya:
1. Ubah pipeline → Tab **Rincian** → ubah **Status** menjadi `Inactive`.
2. Pipeline yang tidak aktif tidak akan ditetapkan ke entitas baru, tetapi entitas yang sudah menggunakannya tetap berjalan normal.

---

## 5. Penggunaan Sehari-hari (Pengguna)

Setelah pipeline disiapkan oleh admin, pengguna operasional berinteraksi dengan pipeline secara langsung melalui **halaman rincian entitas** — tanpa perlu membuka menu Manajemen Pipeline.

### 5.1 Melihat Status Pipeline di Aset

1. Buka halaman **Aset** dan klik salah satu aset untuk membuka halaman **Profil Aset**.
2. Di bagian atas (kanan atas), Anda akan melihat:
   - **Lencana Status** — Menampilkan status pipeline saat ini dengan warna dan ikon sesuai konfigurasi (contoh: lencana hijau bertuliskan "Active").
   - **Tombol Aksi** — Tombol-tombol yang tersedia berdasarkan status saat ini dan izin akses Anda.

### 5.2 Menjalankan Transisi (Aksi)

Tombol aksi muncul secara dinamis berdasarkan:
- **Status saat ini** — Hanya transisi yang valid dari status ini yang ditampilkan.
- **Izin akses pengguna** — Tombol hanya muncul jika pengguna memiliki izin akses yang diperlukan.
- **Guard conditions** — Jika syarat belum terpenuhi, tombol ditampilkan dalam keadaan **nonaktif** (tidak bisa diklik).

#### Menjalankan Aksi Langsung

Jika transisi **tidak memerlukan konfirmasi atau komentar**:
1. Klik tombol aksi (misal: **Activate**).
2. Transisi dijalankan langsung.
3. Lencana status akan berubah sesuai status tujuan.

#### Menjalankan Aksi dengan Konfirmasi

Jika transisi **memerlukan konfirmasi** (`requires_confirmation = Yes`):
1. Klik tombol aksi (misal: **Dispose**).
2. Muncul dialog konfirmasi:
   > *"Anda yakin ingin menjalankan 'Dispose'? Status akan berubah menjadi Disposed."*
3. Klik **Konfirmasi** untuk melanjutkan, atau **Batal** untuk membatalkan.

#### Menjalankan Aksi dengan Komentar Wajib

Jika transisi **memerlukan komentar** (`requires_comment = Yes`):
1. Klik tombol aksi (misal: **Mark as Lost**).
2. Muncul dialog dengan area masukan teks:
   > *"Berikan alasan atau komentar untuk tindakan ini. Kolom ini wajib diisi."*
3. Isi komentar (minimal 1 karakter).
4. Klik **Kirim** untuk menjalankan transisi.

> [!NOTE]
> Jika tombol aksi berwarna abu-abu (nonaktif), arahkan kursor ke tombol untuk melihat **tooltip** yang menjelaskan alasan mengapa transisi tidak bisa dijalankan (misal: "Purchase cost harus lebih dari 0").

### 5.3 Melihat Linimasa / Riwayat Status

1. Pada halaman **Profil Aset**, klik tab **Linimasa**.
2. Linimasa menampilkan riwayat lengkap setiap perubahan status secara kronologis (terbaru di atas), termasuk:
   - **Nama transisi** yang dijalankan (misal: "Activate", "Send to Maintenance").
   - **Status tujuan** ditampilkan sebagai lencana berwarna.
   - **Waktu** perubahan status.
   - **Nama pengguna** yang menjalankan transisi.
   - **Komentar** yang ditulis saat transisi (jika ada).
   - **Previous state** — Status sebelumnya.

3. Entri paling bawah adalah **"Assigned Initial State"** — menandakan saat pipeline pertama kali ditetapkan ke aset.

---

## 6. Contoh: Penyiapan Siklus Hidup Aset

Berikut contoh langkah lengkap untuk menyiapkan pipeline "Asset Lifecycle" dari awal.

### Langkah 1: Buat Pipeline

| Kolom | Nilai |
|:---|:---|
| Pipeline Name | `Asset Lifecycle` |
| Code | `asset_lifecycle` |
| Entity Type | `Asset` |
| Version | `1` |
| Status | `Active` |

### Langkah 2: Tambahkan Status

| Code | Name | Type | Color | Icon | Order |
|:---|:---|:---|:---|:---|:---|
| `draft` | Draft | **Initial** | `#6B7280` | `FileEdit` | 0 |
| `active` | Active | Intermediate | `#10B981` | `CircleCheck` | 10 |
| `maintenance` | In Maintenance | Intermediate | `#F59E0B` | `Wrench` | 20 |
| `disposed` | Disposed | **Final** | `#EF4444` | `Trash2` | 30 |
| `lost` | Lost | **Final** | `#DC2626` | `AlertTriangle` | 40 |
| `cancelled` | Cancelled | **Final** | `#9CA3AF` | `XCircle` | 50 |

### Langkah 3: Tambahkan Transisi

| Name | From → To | Code | Permission | Confirm | Comment |
|:---|:---|:---|:---|:---|:---|
| Activate | Draft → Active | `activate` | `assets.activate` | No | No |
| Cancel | Draft → Cancelled | `cancel` | `assets.cancel` | Yes | No |
| Send to Maintenance | Active → In Maintenance | `send_maintenance` | `assets.manage` | No | No |
| Return from Maintenance | In Maintenance → Active | `return_maintenance` | `assets.manage` | No | No |
| Dispose | Active → Disposed | `dispose` | `assets.dispose` | Yes | Yes |
| Mark as Lost | Active → Lost | `mark_lost` | `assets.manage` | Yes | Yes |

### Langkah 4: Tambahkan Aksi (pada setiap transisi)

Setiap transisi harus memiliki minimal satu aksi **Update Field** untuk menyinkronkan kolom `status` di tabel aset:

**Contoh aksi untuk transisi "Activate" (Draft → Active):**

| Kolom | Nilai |
|:---|:---|
| Action Type | `Update Field` |
| Order | `10` |
| On Failure | `Abort` |
| Configuration | `{"field": "status", "value": "active"}` |

**Contoh aksi untuk transisi "Dispose" (Active → Disposed):**

Transisi "Dispose" memiliki 2 aksi:

1. **Update Field:**
   ```json
   {"field": "status", "value": "disposed"}
   ```

2. **Create Record (membuat catatan mutasi):**
   ```json
   {"model": "AssetMovement", "data": {"movement_type": "dispose"}}
   ```

### Diagram Alur

```mermaid
stateDiagram-v2
    [*] --> Draft
    Draft --> Active : Activate
    Draft --> Cancelled : Cancel
    Active --> InMaintenance : Send to Maintenance
    InMaintenance --> Active : Return from Maintenance
    Active --> Disposed : Dispose
    Active --> Lost : Mark as Lost
    Disposed --> [*]
    Lost --> [*]
    Cancelled --> [*]
```

---

## FAQ & Tips

**Q: Apa yang terjadi jika pipeline belum disiapkan untuk aset?**
**J:** Jika belum ada pipeline yang aktif untuk tipe entitas `Asset`, maka:
- Komponen **EntityStateActions** tidak akan muncul di halaman aset (tombol aksi tidak ada).
- Tab **Linimasa** akan kosong.
- Aset masih bisa digunakan secara normal, hanya siklus hidupnya yang tidak dikelola oleh pipeline.

**Q: Bisakah satu jenis entitas memiliki lebih dari satu pipeline?**
**J:** Ya. Gunakan kolom **Conditions (JSON)** untuk membedakan kapan pipeline mana yang berlaku. Contoh:
- Pipeline A: `{"category": "vehicle"}` — untuk aset kendaraan.
- Pipeline B: tanpa conditions — untuk aset lainnya.

**Q: Apa bedanya Status di tabel Aset dengan Status di Pipeline?**
**J:**
- **Pipeline State**: Disimpan di tabel `pipeline_entity_states`, dikelola oleh pipeline engine.
- **Asset Status**: Kolom `status` di tabel `assets`, disinkronkan melalui aksi `Update Field`.

Keduanya harus selalu konsisten. Pastikan setiap transisi memiliki aksi Update Field yang menyesuaikan kolom `status`.

**Q: Apakah status yang sudah digunakan bisa dihapus?**
**J:** **Tidak disarankan.** Menghapus status yang sudah direferensi oleh data historis (log, entity state) akan merusak jejak audit. Jika status tidak lagi diperlukan, lebih baik hapus transisi dari/ke status tersebut sehingga tidak ada entitas baru yang bisa masuk ke status itu.

**Q: Bagaimana jika tombol aksi muncul tapi tidak bisa diklik (nonaktif)?**
**J:** Ini terjadi karena **guard conditions** pada transisi belum terpenuhi. Arahkan kursor ke tombol untuk melihat tooltip yang menjelaskan alasan spesifik. Contoh:
- *"Purchase cost harus lebih dari 0"*
- *"Pengguna tidak memiliki izin akses yang diperlukan"*

**Q: Bagaimana cara mengekspor data pipeline?**
**J:** Pada halaman **Pengaturan → Pipeline**, gunakan fitur **Ekspor** di bilah alat. Data akan diekspor dalam format Excel/CSV.

**Q: Apakah pipeline bisa dinonaktifkan sementara?**
**J:** Ya. Ubah **Status** pipeline menjadi `inactive` di formulir ubah. Pipeline yang tidak aktif tidak akan digunakan untuk entitas baru, tetapi entitas yang sudah berada dalam pipeline tersebut tetap dapat melanjutkan transisinya.

**Q: Bagaimana cara melihat riwayat transisi suatu entitas?**
**J:** Buka halaman rincian entitas (misalnya aset), lalu buka tab **Linimasa**. Tab ini menampilkan seluruh log transisi: dari status mana ke status mana, siapa yang melakukan, kapan, dan komentar yang disertakan.

---

## Panduan terkait

- [Dasbor Pipeline](./user-guide-pipeline-dashboard.md) — sebaran status dan entitas usang.
- [Jejak Audit Pipeline](./user-guide-pipeline-audit-trail.md) — riwayat perpindahan status.
