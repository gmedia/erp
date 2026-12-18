# OpenTelemetry Observability Runbook

> **Status:** Operasional kanonis untuk observability OpenTelemetry (`T9C-PR3` #1678 dan `T9C-PR4` #1699).
> **Baseline kode:** `config/opentelemetry.php`, `app/Support/Telemetry/*`, `AppServiceProvider`, `routes/api/telemetry-status.php`, dan `app/Http/Controllers/TelemetryStatus/TelemetryStatusController.php`.
> **Cakupan:** exporter OTLP/HTTP JSON opsional, proteksi SSRF, redaksi otomatis, status read-only `/api/telemetry-status`, kartu status di `/system-health`, dan contoh setup collector.

Dokumen ini untuk tim operasi on-premise. ERP mengirim trace dan metrik kesehatan sistem melalui **OTLP/HTTP JSON** ke collector yang Anda kelola sendiri. Tidak ada vendor SDK yang dikunci: collector bisa OpenTelemetry Collector, Jaeger, Tempo, SigNoz, atau backend lain yang menerima OTLP/HTTP.

## 1. Prinsip zero-overhead

- Default `OTEL_ENABLED=false`. Saat nonaktif, middleware request langsung meneruskan request tanpa membuat span, tanpa header `traceparent`, tanpa listener database/queue, dan tanpa panggilan HTTP keluar. Tidak ada overhead jaringan maupun penyimpanan span.
- Saat diaktifkan, exporter bersifat **best-effort**: kegagalan collector tidak pernah menggagalkan transaksi bisnis. Peringatan dicatat maksimal sekali per 60 detik.
- Semua konfigurasi endpoint dan header hanya dibaca dari `config/opentelemetry.php` (environment), tidak pernah dari input request/pengguna.

## 2. Variabel lingkungan

Contoh nilai memakai placeholder netral (`perusahaan.contoh`, `example.com`). Ganti dengan milik instalasi Anda.

| Variabel | Default | Keterangan |
|---|---|---|
| `OTEL_ENABLED` | `false` | Saklar utama. `false` = zero overhead; `true` = middleware dan listener runtime aktif. |
| `OTEL_SERVICE_NAME` | `APP_NAME` atau `erp` | Nama service pada atribut resource `service.name`. |
| `OTEL_ENVIRONMENT` | `APP_ENV` atau `production` | Atribut `deployment.environment`. |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | kosong | Endpoint dasar collector, mis. `https://otel.perusahaan.contoh:4318` (tanpa query/fragment/userinfo). Exporter menambahkan suffix sinyal `/v1/traces` dan `/v1/metrics`, sehingga URL trace menjadi `https://otel.perusahaan.contoh:4318/v1/traces`. |
| `OTEL_EXPORTER_OTLP_HEADERS` | kosong | Header autentikasi collector, format `Authorization=Bearer <token>,X-Api-Key=<kunci>`. Nilai header **tidak pernah** dikembalikan oleh `/api/telemetry-status`; hanya nama header yang ditampilkan. |
| `OTEL_ALLOW_PRIVATE_ENDPOINT` | `true` (saat mode on-premise) | Mengizinkan endpoint di loopback/RFC1918/IPv6 ULA melalui `OnPremiseEndpointUrlGuard`. Set `false` untuk memaksa mode publik HTTPS (privat/loopback ditolak). |
| `OTEL_ALLOW_CLOUD_ENDPOINT` | `false` (atau `true` bila `OTEL_ALLOW_PRIVATE_ENDPOINT=false`) | Mode publik/cloud: wajib `https`, alamat internal/metadata selalu ditolak. |
| `OTEL_TRACES_SAMPLER_ARG` | `1.0` | Rasio sampling `0.0`–`1.0` yang dilaporkan sebagai `sample_rate` pada status. |
| `OTEL_MAX_SPANS_PER_BATCH` | `128` | Batas keras ring buffer span per request/proses. Nilai di atas `128` di-clamp ke `128`. |
| `OTEL_CONNECT_TIMEOUT` | `0.5` | Timeout koneksi (detik), di-clamp maksimal `0.5`. |
| `OTEL_TIMEOUT` | `1.5` | Timeout total request (detik), di-clamp maksimal `1.5`. |
| `OTEL_SLOW_QUERY_MS` | `50.0` | Ambang query lambat yang dicatat sebagai span `db.query`. |

Contoh `.env` produksi on-premise:

```dotenv
OTEL_ENABLED=true
OTEL_SERVICE_NAME=erp
OTEL_EXPORTER_OTLP_ENDPOINT=https://otel.perusahaan.contoh:4318
OTEL_EXPORTER_OTLP_HEADERS=Authorization=Bearer <token-rahasia>,X-Api-Key=<kunci-rahasia>
OTEL_ALLOW_PRIVATE_ENDPOINT=true
OTEL_TRACES_SAMPLER_ARG=1.0
```

> Untuk collector di jaringan privat tanpa TLS internal, gunakan `http://10.0.0.10:4318` dengan `OTEL_ALLOW_PRIVATE_ENDPOINT=true`. Jangan menaruh token di URL; gunakan `OTEL_EXPORTER_OTLP_HEADERS` agar nilainya diredaksi.

## 3. Siklus hidup Octane-safe (`$app->scoped`)

- `TelemetrySpanContext` dan `OtlpJsonExporter` didaftarkan dengan `$app->scoped(...)` di `AppServiceProvider`, sehingga state span terisolasi per request/job dan tidak bocor antar request pada worker Swoole/Octane.
- Buffer span di-reset pada batas lifecycle:
  - `OperationTerminated` / `RequestTerminated` (Octane) — request selesai/dihentikan.
  - `JobProcessed` (`Queue::after`) — job antrean selesai.
  - `JobFailed` (`Queue::failing`) — job antrean gagal.
- Tidak ada mutable static state. Setiap request memulai trace baru atau melanjutkan `traceparent` W3C yang valid; `traceparent` malformed/all-zero diganti dengan ID baru yang valid.

## 4. Batas kapasitas dan proteksi SSRF

- **Ring buffer 128 span.** `TelemetrySpanContext::addSpan()` menolak span setelah `max_spans_per_batch` (maksimal `128`) tercapai dan menghitung `droppedSpanCount`. Ini mencegah lonjakan memori pada request berat.
- **Proteksi SSRF `OnPremiseEndpointUrlGuard`.** Sebelum setiap ekspor, exporter memvalidasi endpoint konfigurasi:
  - Menolak URL kosong, terlalu panjang, karakter kontrol/backslash, userinfo, query string, dan fragment.
  - Hanya mengizinkan skema `http`/`https` (mode cloud wajib `https`).
  - Me-resolve seluruh alamat A/AAAA; setiap alamat wajib lolos. Metadata cloud (`169.254.169.254`, `metadata*`, `*.internal`) dan link-local selalu ditolak.
  - Mode on-premise hanya mengizinkan loopback, RFC1918, dan IPv6 ULA. Mode cloud menolak seluruh alamat internal/loopback/metadata.
  - IP pertama di-pin lewat `CURLOPT_RESOLVE`, redirect dimatikan (`CURLOPT_MAXREDIRS=0`), dan protokol dibatasi ke skema terpilih.
  - Timeout koneksi/total di-clamp ke `0.5s`/`1.5s`.

## 5. Redaksi otomatis

`TelemetryRedactor` memastikan data sensitif tidak keluar dari proses:

- **Query string & fragment URL** dibuang sebelum menjadi atribut `url.path` atau pesan log.
- **Binding SQL tidak pernah dikumpulkan.** Span `db.query` hanya memuat `db.statement` yang sudah dinormalisasi (komentar SQL dibuang, whitespace dirapatkan) tanpa nilai binding.
- **Header sensitif** (`Authorization`, `Cookie`, `Set-Cookie`, `X-Api-Key`, `X-XSRF-Token`, `X-CSRF-Token`, serta nama yang mengandung `secret`, `token`, `key`, `password`, atau `auth`) diganti `[REDACTED]`.
- **Header OTLP** dimasking oleh `TelemetryRedactor::maskOtlpHeaders()`; endpoint status hanya mengembalikan nama header.

## 6. Endpoint status read-only dan kartu `/system-health`

`GET /api/telemetry-status` dilindungi autentikasi Sanctum dan izin `system_health` (izin yang sama dengan `/api/system-health`; tidak ada izin/migrasi baru).

Respons selalu teredaksi dan berisi:

- `enabled`, `service_name`, `exporter_protocol` (`otlp_http_json`)
- `endpoint_configured`, `endpoint_host` (hanya scheme + host + port + path; query/fragment/userinfo dibuang)
- `allow_private_network`, `sample_rate`
- `max_spans_per_batch`, `connect_timeout_seconds`, `timeout_seconds`
- `configured_header_names` (nama header saja, tanpa nilai)
- `octane_safe: true`, `redaction_rules: ['url_query_string', 'sql_bindings', 'sensitive_headers']`

Halaman `/system-health` menampilkan kartu **OpenTelemetry Observability** (`data-testid="system-health-otel-card"`) dengan badge `Enabled` / `Disabled (Zero Overhead)`, nama service, protokol, endpoint tersanitasi atau `Not configured`, batas span, timeout, sample rate, dan status `$app->scoped`. Kartu dimuat non-blocking sehingga cek kesehatan sistem lain tetap tampil meskipun status telemetri masih dimuat.

Verifikasi cepat:

```bash
curl -s -H "Authorization: Bearer <token-admin>" \
  https://erp.perusahaan.contoh/api/telemetry-status | jq .
```

## 7. Setup collector (tanpa lock-in vendor)

Contoh minimal OpenTelemetry Collector (`otel-collector.yaml`) yang menerima OTLP/HTTP JSON di port `4318` lalu meneruskan ke backend pilihan:

```yaml
receivers:
  otlp:
    protocols:
      http:
        endpoint: 0.0.0.0:4318

processors:
  batch: {}

exporters:
  # Pilih salah satu atau lebih backend di bawah.
  otlphttp/jaeger:
    endpoint: http://jaeger.perusahaan.contoh:4318
  # otlp/tempo:
  #   endpoint: tempo.perusahaan.contoh:4317
  #   tls:
  #     insecure: false
  # otlp/signoz:
  #   endpoint: signoz-otel-collector.perusahaan.contoh:4317

service:
  pipelines:
    traces:
      receivers: [otlp]
      processors: [batch]
      exporters: [otlphttp/jaeger]
    metrics:
      receivers: [otlp]
      processors: [batch]
      exporters: [otlphttp/jaeger]
```

Jalankan collector di jaringan yang sama dengan aplikasi (atau di belakang TLS reverse proxy), lalu arahkan `OTEL_EXPORTER_OTLP_ENDPOINT` ke collector tersebut.

- **Jaeger:** gunakan endpoint OTLP HTTP collector Jaeger (biasanya `http://jaeger.perusahaan.contoh:4318`), lalu buka UI Jaeger untuk trace.
- **Grafana Tempo:** kirim OTLP dari collector ke distributor Tempo, kueri trace dari Grafana.
- **SigNoz:** kirim OTLP ke collector SigNoz, lihat trace/metric di UI SigNoz.
- **Tanpa vendor SDK:** aplikasi hanya mengirim JSON OTLP standar; mengganti backend cukup mengubah exporter collector, bukan kode aplikasi.

## 8. Troubleshooting

| Gejala | Penyebab umum | Tindakan |
|---|---|---|
| `/system-health` menampilkan `Disabled (Zero Overhead)` | `OTEL_ENABLED=false` | Set `OTEL_ENABLED=true`, lalu `php artisan config:clear` (atau `config:cache` ulang). |
| `endpoint_host` menampilkan `Not configured` | `OTEL_EXPORTER_OTLP_ENDPOINT` kosong | Isi endpoint dasar collector, mis. `https://otel.perusahaan.contoh:4318`. |
| Log `opentelemetry.export_failed` dengan `endpoint_not_allowed` | Endpoint memakai IP/host yang diblokir guard, atau mengandung userinfo/query | Gunakan endpoint bersih tanpa kredensial di URL; untuk collector privat pastikan `OTEL_ALLOW_PRIVATE_ENDPOINT=true` dan alamat berada di loopback/RFC1918/ULA. |
| Request ke collector timeout | Collector tidak dapat dijangkau atau lambat | Cek konektivitas dari container aplikasi; batas keras `0.5s`/`1.5s` sengaja kecil agar transaksi tidak tertahan. |
| `/api/telemetry-status` mengembalikan `401`/`403` | Belum login atau pengguna tidak punya izin `system_health` | Gunakan token pengguna dengan izin `system_health`. |
| Trace tidak muncul di backend | Pipeline collector tidak meneruskan sinyal atau sampling | Periksa log collector, pastikan pipeline `traces`/`metrics` aktif dan `OTEL_ENABLED=true`. |

## 9. Verifikasi perubahan

```bash
./vendor/bin/sail test tests/Feature/TelemetryStatus/TelemetryStatusApiTest.php
./vendor/bin/sail test tests/Feature/Telemetry/OpenTelemetryExporterTest.php
```
