#!/usr/bin/env bash
# Diagnostik pra-upgrade read-only (hanya-baca) untuk stack produksi on-premise
# (docker/compose/docker-compose.prod.yml) sebelum menjalankan upgrade-onprem.sh.
#
# Kontrak keras:
# - Tidak pernah mengubah skema/isian database, container, atau berkas env produksi.
# - Satu-satunya penulisan berkas adalah laporan opsional lewat --output (mode 600).
# - Tidak mencetak rahasia apa pun (kunci aplikasi, kata sandi DB/mail/object storage,
#   maupun password arsip cadangan); mail hanya mencetak nama transport.
# - Laporan memuat alamat email login untuk kontak operator (ditandai di laporan).
# - Kompatibel dijalankan pada database v3.7.x maupun v3.8.0: tidak pernah menanyakan
#   tabel atau model uang muka pelanggan yang baru dibuat setelah upgrade.

set -euo pipefail
umask 077

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
DEFAULT_ROOT_DIR="$(cd -- "$SCRIPT_DIR/../.." && pwd)"

ROOT_DIR="$DEFAULT_ROOT_DIR"
COMPOSE_FILE="$ROOT_DIR/docker/compose/docker-compose.prod.yml"
ENV_FILE="$ROOT_DIR/.env.production"
OUTPUT_FILE=""

ROOT_OVERRIDE=""
ENV_FILE_ARG=""
OUTPUT_ARG=""
OUTPUT_SEEN=0
FORCE_OUTPUT=0
DRY_RUN=0
SELF_TEST=0

REPORT_BUFFER=""
REPORT_ERROR=""
LAST_SNIPPET_FILTERED=""
LAST_SNIPPET_RC=0

usage() {
    cat <<'EOF'
Usage: bash scripts/ops/pre-upgrade-check.sh [opsi]

Diagnostik pra-upgrade read-only (hanya-baca) untuk stack produksi on-premise.
Aman dijalankan pada instalasi v3.7.x maupun v3.8.0 sebelum upgrade ke rilis berikutnya.

Opsi:
  --env-file <path>     Berkas env produksi untuk docker compose (default:
                        <root>/.env.production). Hanya APP_IMAGE yang dibaca
                        dari berkas ini oleh script.
  --root <path>         Direktori root yang berisi docker/compose/docker-compose.prod.yml
                        dan default .env.production (default: root repo dari lokasi script).
  --output <path>       Tulis laporan ke berkas <path> dengan mode 600 (selain tetap
                        ditampilkan di layar). Ditolak bila berkas sudah ada kecuali
                        --force-output ikut diberikan.
  --force-output        Izinkan menimpa berkas --output yang sudah ada (tetap mode 600).
                        Hanya berlaku bersama --output.
  --dry-run             Validasi argumen CLI dan cetak rencana pemeriksaan tanpa
                        memanggil docker, tanpa membaca isi env, dan tanpa menulis berkas.
  --self-test           Jalankan uji internal murni bash atas fungsi helper, lalu exit
                        (berjalan sebelum pemeriksaan docker/env apa pun).
  -h, --help            Tampilkan bantuan ini tanpa membutuhkan docker.

Kontrak read-only dan kerahasiaan:
  - Script ini read-only (hanya-baca): tidak menjalankan perubahan skema/isian database,
    tidak mengubah/menghidupkan/mematikan container, dan tidak menulis .env produksi
    maupun berkas state. Satu-satunya penulisan berkas adalah --output (mode 600).
  - Script tidak mencetak nilai rahasia apa pun. Mail hanya dilaporkan sebagai nama
    transport (mis. smtp, log, array), bukan host/kredensialnya.
  - Laporan MEMUAT alamat email login pengguna (untuk kontak operator soal 2FA dan izin).
    Tinjau laporan sebelum membagikannya di luar perusahaan.

Kode exit (exit codes):
  0  Laporan selesai. Tetap 0 meskipun ada butir [WARN] — [WARN] bersifat advisori dan
     merupakan daftar periksa yang harus ditinjau operator sebelum upgrade.
  1  Pemeriksaan tidak dapat dijalankan: konfigurasi compose tidak valid, container
     app-1 tidak berjalan/tidak dapat dihubungi, docker tidak tersedia, atau database
     tidak dapat dihubungi dari app-1.
  2  Pemakaian CLI tidak valid: opsi tidak dikenal, nilai opsi kurang atau kosong,
     opsi diberikan lebih dari sekali, --force-output tanpa --output, direktori
     --output tidak ada, atau --output sudah ada tanpa --force-output.

Contoh netral:
  bash scripts/ops/pre-upgrade-check.sh --dry-run
  bash scripts/ops/pre-upgrade-check.sh --root /opt/erp --output /tmp/pre-upgrade-report.txt
EOF
}

reset_cli_options() {
    ROOT_DIR="$DEFAULT_ROOT_DIR"
    COMPOSE_FILE="$ROOT_DIR/docker/compose/docker-compose.prod.yml"
    ENV_FILE="$ROOT_DIR/.env.production"
    OUTPUT_FILE=""
    ROOT_OVERRIDE=""
    ENV_FILE_ARG=""
    OUTPUT_ARG=""
    OUTPUT_SEEN=0
    FORCE_OUTPUT=0
    DRY_RUN=0
    SELF_TEST=0
}

usage_error() {
    printf 'ERROR: %s\n' "$*" >&2
    printf 'Gunakan --help untuk bantuan.\n' >&2
    exit 2
}

parse_args() {
    while [ $# -gt 0 ]; do
        case "$1" in
            --env-file)
                [ $# -ge 2 ] || usage_error "Opsi --env-file membutuhkan nilai"
                [ -z "$ENV_FILE_ARG" ] || usage_error "Opsi --env-file hanya boleh diberikan sekali"
                [ -n "$2" ] || usage_error "Nilai --env-file tidak boleh kosong"
                ENV_FILE_ARG="$2"
                shift 2
                ;;
            --root)
                [ $# -ge 2 ] || usage_error "Opsi --root membutuhkan nilai"
                [ -z "$ROOT_OVERRIDE" ] || usage_error "Opsi --root hanya boleh diberikan sekali"
                [ -n "$2" ] || usage_error "Nilai --root tidak boleh kosong"
                ROOT_OVERRIDE="$2"
                shift 2
                ;;
            --output)
                [ $# -ge 2 ] || usage_error "Opsi --output membutuhkan nilai"
                [ "$OUTPUT_SEEN" -eq 0 ] || usage_error "Opsi --output hanya boleh diberikan sekali"
                [ -n "$2" ] || usage_error "Nilai --output tidak boleh kosong"
                OUTPUT_ARG="$2"
                OUTPUT_SEEN=1
                shift 2
                ;;
            --force-output)
                FORCE_OUTPUT=1
                shift
                ;;
            --dry-run)
                DRY_RUN=1
                shift
                ;;
            --self-test)
                SELF_TEST=1
                shift
                ;;
            -h|--help)
                usage
                exit 0
                ;;
            *)
                usage_error "Opsi tidak dikenal: $1"
                ;;
        esac
    done

    ROOT_DIR="${ROOT_OVERRIDE:-$DEFAULT_ROOT_DIR}"
    COMPOSE_FILE="$ROOT_DIR/docker/compose/docker-compose.prod.yml"
    ENV_FILE="${ENV_FILE_ARG:-$ROOT_DIR/.env.production}"
    OUTPUT_FILE="$OUTPUT_ARG"
}

validate_cli_constraints() {
    if [ "$FORCE_OUTPUT" -eq 1 ] && [ -z "$OUTPUT_FILE" ]; then
        usage_error "Opsi --force-output hanya boleh dipakai bersama --output"
    fi

    if [ -n "$OUTPUT_FILE" ]; then
        local out_dir
        out_dir="$(dirname -- "$OUTPUT_FILE")"
        [ -d "$out_dir" ] || usage_error "Direktori tujuan --output tidak ditemukan: $out_dir"
        [ -w "$out_dir" ] || usage_error "Direktori tujuan --output tidak dapat ditulis: $out_dir"
        if [ -e "$OUTPUT_FILE" ]; then
            [ "$FORCE_OUTPUT" -eq 1 ] || usage_error "Berkas --output sudah ada: $OUTPUT_FILE (tambahkan --force-output untuk menimpa)"
            [ -w "$OUTPUT_FILE" ] || usage_error "Berkas --output tidak dapat ditulis: $OUTPUT_FILE"
        fi
    fi
}

compose() { docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"; }

env_value() {
    local key="${1:-}"
    if [ "$key" != "APP_IMAGE" ] || [ ! -f "$ENV_FILE" ]; then
        return 0
    fi

    local value
    value="$(grep -E '^[[:space:]]*APP_IMAGE=' "$ENV_FILE" | tail -n 1 | cut -d= -f2- || true)"
    value="${value%$'\r'}"
    if [ "${#value}" -ge 2 ] && [[ "$value" == \"*\" && "$value" == *\" ]]; then
        value="${value:1:${#value}-2}"
    fi
    if [ "${#value}" -ge 2 ] && [[ "$value" == \'*\' && "$value" == *\' ]]; then
        value="${value:1:${#value}-2}"
    fi
    printf '%s' "$value"
}

migration_guide_line() {
    local count="${1:-}"
    if ! [[ "$count" =~ ^[0-9]+$ ]]; then
        printf '%s' "Jumlah migrasi tidak dapat dibaca sebagai angka; periksa tabel migrations secara manual."
        return 0
    fi

    if [ "$count" -lt 391 ]; then
        printf '%s' "Database masih di bawah skema v3.8.0 (${count} migrasi): upgrade ke v3.8.0 terlebih dahulu via docs/upgrade/v3.7-to-v3.8.md, lalu lanjut ke v3.9.0 via docs/upgrade/v3.8-to-v3.9.md."
    elif [ "$count" -eq 391 ]; then
        printf '%s' "Database sesuai skema v3.8.0 (391 migrasi): lanjut langsung ke v3.9.0 via docs/upgrade/v3.8-to-v3.9.md."
    elif [ "$count" -lt 397 ]; then
        printf '%s' "Jumlah migrasi (${count}) berada di antara v3.8.0 (391) dan v3.9.0 (397): periksa kemungkinan upgrade sebelumnya terhenti sebagian, lalu baca docs/upgrade/v3.8-to-v3.9.md."
    else
        printf '%s' "Skema database sudah setara level target v3.9.0 (${count} migrasi, >=397); periksa apakah image aplikasi yang berjalan sudah diperbarui ke v3.9.0 (docs/upgrade/v3.8-to-v3.9.md)."
    fi
}

count_prefixed_lines() {
    local prefix="$1" text="$2" line count=0
    while IFS= read -r line; do
        case "$line" in
            "$prefix"*) count=$((count + 1)) ;;
        esac
    done <<< "$text"
    printf '%s' "$count"
}

format_summary() {
    local warn_count="$1" info_count="$2"
    printf 'Ringkasan: %s peringatan, %s info — baca panduan yang dirujuk sebelum upgrade' "$warn_count" "$info_count"
}

emit() {
    if [ -z "$REPORT_BUFFER" ]; then
        REPORT_BUFFER="$1"
    else
        REPORT_BUFFER="$REPORT_BUFFER"$'\n'"$1"
    fi
}

report_fail() {
    REPORT_ERROR="$1"
    emit "GAGAL: $REPORT_ERROR"
    return 1
}

run_tinker_snippet() {
    local snippet="$1"
    local output rc=0 line
    LAST_SNIPPET_FILTERED=""
    LAST_SNIPPET_RC=0

    output="$(compose exec -T app-1 php artisan tinker --execute="$snippet" 2>/dev/null)" || rc=$?
    LAST_SNIPPET_RC="$rc"

    while IFS= read -r raw_line; do
        line="${raw_line%$'\r'}"
        case "$line" in
            "[OK] "*|"[INFO] "*|"[WARN] "*)
                emit "$line"
                if [ -z "$LAST_SNIPPET_FILTERED" ]; then
                    LAST_SNIPPET_FILTERED="$line"
                else
                    LAST_SNIPPET_FILTERED="$LAST_SNIPPET_FILTERED"$'\n'"$line"
                fi
                ;;
        esac
    done <<< "$output"

    return 0
}

probe_up_endpoint() {
    local service="$1"
    local code rc=0
    code="$(compose exec -T "$service" php -r '$ctx = stream_context_create(["http" => ["timeout" => 5, "ignore_errors" => true]]); @file_get_contents("http://127.0.0.1/up", false, $ctx); $status = 0; if (isset($http_response_header[0]) && preg_match("/\s(\d{3})(?:\s|$)/", $http_response_header[0], $m)) { $status = (int) $m[1]; } echo $status;' 2>/dev/null)" || rc=$?

    if [ "$rc" -ne 0 ] || ! [[ "$code" =~ ^[0-9]{3}$ ]]; then
        emit "[WARN] Probe HTTP /up pada $service gagal atau timeout (service mungkin tidak berjalan)."
    elif [ "$code" = "200" ]; then
        emit "[OK] Probe HTTP /up pada $service merespons status 200."
    else
        emit "[WARN] Probe HTTP /up pada $service merespons status $code (bukan 200); periksa kesiapan node sebelum upgrade."
    fi
}

snippet_migrations() {
    cat <<'PHP'
try {
    $migrationsCount = Illuminate\Support\Facades\DB::table('migrations')->count();
    echo "[INFO] migrations_count=" . $migrationsCount . " — jumlah migrasi terpasang pada tabel migrations\n";
} catch (\Throwable $e) {
    echo "[WARN] Tidak dapat membaca tabel migrations (" . get_class($e) . "); pastikan koneksi database sehat.\n";
}
PHP
}

snippet_two_factor() {
    cat <<'PHP'
try {
    $twoFaUsers = App\Models\User::query()
        ->whereNotNull('two_factor_secret')
        ->whereNotNull('two_factor_confirmed_at')
        ->orderBy('email')
        ->get(['id', 'email']);
    $count = $twoFaUsers->count();
    if ($count > 0) {
        echo "[WARN] Ada " . $count . " akun dengan 2FA terkonfirmasi: setelah upgrade ke v3.8.0+ login kata sandi mewajibkan TOTP. Hubungi pengguna di bawah untuk memastikan authenticator atau kode pemulihan mereka masih tersedia (docs/upgrade/v3.7-to-v3.8.md).\n";
        foreach ($twoFaUsers as $user2fa) {
            echo "[INFO]   Email akun 2FA terkonfirmasi: " . $user2fa->email . "\n";
        }
    } else {
        echo "[OK] Tidak ada akun dengan 2FA terkonfirmasi (0 akun).\n";
    }
} catch (\Throwable $e) {
    echo "[WARN] Pemeriksaan akun 2FA terkonfirmasi gagal (" . get_class($e) . "); periksa manual sebelum upgrade ke v3.8.0.\n";
}
PHP
}

snippet_reset_two_factor() {
    cat <<'PHP'
try {
    $p = App\Models\Permission::query()->where('name', 'user.reset_two_factor')->first();
    if ($p === null) {
        echo "[WARN] Izin user.reset_two_factor belum ada di database (baru dibuat migrasi v3.8.0 dengan 0 pemegang). Berikan minimal kepada dua administrator (docs/upgrade/v3.7-to-v3.8.md §6); tanpa pemegang, tidak ada yang bisa mereset 2FA pengguna.\n";
    } else {
        $holders = $p->employees()->with('user:id,email')->get(['employees.id', 'employees.email', 'employees.user_id']);
        $holderCount = $holders->count();
        if ($holderCount < 2) {
            $reason = $holderCount === 0 ? '0 pemegang' : 'hanya 1 pemegang';
            echo "[WARN] Izin user.reset_two_factor ada tetapi " . $reason . " (" . $holderCount . " pemegang). Berikan kepada minimal dua administrator (docs/upgrade/v3.7-to-v3.8.md §6): tidak ada yang bisa mereset 2FA akunnya sendiri di halaman Pengguna, dan pemberian pertama lewat UI mensyaratkan pelaku memiliki izin itu.\n";
        } else {
            echo "[OK] Izin user.reset_two_factor sudah ada dan dipegang " . $holderCount . " karyawan (>= 2 pemegang).\n";
        }
        foreach ($holders as $employeeHolder) {
            $loginEmail = $employeeHolder->user?->email;
            if ($loginEmail !== null && $loginEmail !== '') {
                echo "[INFO]   Pemegang user.reset_two_factor (email login): " . $loginEmail . "\n";
            } else {
                echo "[INFO]   Pemegang user.reset_two_factor (email karyawan, tanpa akun login tertaut): " . $employeeHolder->email . "\n";
            }
        }
    }
} catch (\Throwable $e) {
    echo "[WARN] Pemeriksaan izin user.reset_two_factor gagal (" . get_class($e) . "); periksa manual mengikuti docs/upgrade/v3.7-to-v3.8.md §6.\n";
}
PHP
}

snippet_dp_permissions() {
    cat <<'PHP'
try {
    $dpNames = [
        'customer_down_payment',
        'customer_down_payment.create',
        'customer_down_payment.edit',
        'customer_down_payment.delete',
    ];
    $existingDp = App\Models\Permission::query()->whereIn('name', $dpNames)->pluck('name')->all();
    $dpCount = count($existingDp);
    $totalPermissions = App\Models\Permission::query()->count();

    if ($dpCount === 0) {
        echo "[INFO] Izin customer_down_payment saat ini 0/4 (wajar untuk pra-upgrade v3.7.x/v3.8.0): keempat izin akan dibuat oleh migrasi setelah upgrade dengan 0 pemegang dan wajib diberikan manual kepada admin/karyawan terpilih (docs/upgrade/v3.8-to-v3.9.md §6.1).\n";
    } elseif ($dpCount === 4) {
        echo "[INFO] Keempat izin customer_down_payment (induk, .create, .edit, .delete) sudah ada (4/4) di database.\n";
    } else {
        echo "[INFO] Izin customer_down_payment yang sudah ada saat ini " . $dpCount . "/4 (" . implode(', ', $existingDp) . "); migrasi upgrade memastikan keempatnya tersedia.\n";
    }
    echo "[INFO] Total baris permissions saat ini: " . $totalPermissions . " (konteks referensi: 636 pada v3.8.0, 640 pada v3.9.0 setelah katalog lengkap).\n";
} catch (\Throwable $e) {
    echo "[WARN] Pemeriksaan izin customer_down_payment gagal (" . get_class($e) . "); periksa tabel permissions secara manual.\n";
}
PHP
}

snippet_coa_21320() {
    cat <<'PHP'
try {
    $totalCoaVersions = App\Models\CoaVersion::query()->count();
    $versionsWith21000 = App\Models\Account::query()->where('code', '21000')->distinct()->count('coa_version_id');
    $versionsWith21000Liability = App\Models\Account::query()->where('code', '21000')->where('type', 'liability')->distinct()->count('coa_version_id');
    echo "[INFO] Versi COA dengan akun kode 21000: " . $versionsWith21000 . " dari " . $totalCoaVersions . " versi COA (bertipe liability: " . $versionsWith21000Liability . ").\n";
} catch (\Throwable $e) {
    echo "[WARN] Tidak dapat menghitung versi COA berkode 21000 (" . get_class($e) . ").\n";
}

try {
    $coaVersion = app(App\Actions\AccountingPosting\ResolveControlAccountAction::class)->resolveVersion(now()->toDateString());
    echo "[INFO] Versi COA aktif yang berlaku hari ini (resolveVersion): id=" . $coaVersion->id . ", nama=" . $coaVersion->name . ".\n";

    $acc21320 = App\Models\Account::query()
        ->where('coa_version_id', $coaVersion->id)
        ->where('code', '21320')
        ->first();

    if ($acc21320 === null) {
        $parent21000 = App\Models\Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', '21000')
            ->where('type', 'liability')
            ->first();
        if ($parent21000 !== null) {
            echo "[OK] Kode 21320 belum ada di COA aktif: akan dibuat oleh migrasi di bawah induk 21000 (akun 21000 leaf/posting tanpa jurnal posted tetap syarat migrasi).\n";
        } else {
            echo "[WARN] Kode 21320 belum ada dan induk 21000 bertipe liability tidak ditemukan di COA aktif id=" . $coaVersion->id . "; migrasi dapat melewati versi COA ini dan admin harus mengatur customer_down_payment_account_id manual setelah upgrade.\n";
        }
    } else {
        $hasChildren = $acc21320->children()->exists();
        $parentCode = $acc21320->parent_id !== null ? (string) App\Models\Account::query()->whereKey($acc21320->parent_id)->value('code') : '';
        if ($acc21320->type === 'liability' && (bool) $acc21320->is_active && ! $hasChildren && $parentCode === '21000') {
            echo "[OK] Akun 21320 sudah ada di COA aktif sebagai liabilitas leaf aktif di bawah 21000 (id=" . $acc21320->id . "); migrasi dapat menggunakannya untuk menghubungkan setting bila setting masih kosong.\n";
        } else {
            echo "[WARN] Akun 21320 sudah ada di COA aktif (id=" . $acc21320->id . ") tetapi type=" . $acc21320->type . ", is_active=" . ((bool) $acc21320->is_active ? '1' : '0') . ", punya_anak=" . ($hasChildren ? 'ya' : 'tidak') . ", kode_induk=" . ($parentCode !== '' ? $parentCode : '(kosong)') . ". Migrasi melewati akun yang sudah ada dan admin harus mengatur customer_down_payment_account_id manual ke akun liabilitas leaf yang sesuai setelah upgrade.\n";
        }
    }
} catch (\Throwable $e) {
    echo "[WARN] Tidak dapat menentukan slot 21320 pada COA aktif (" . get_class($e) . ": tidak ada COA aktif atau COA aktif ambigu); periksa tiap COA aktif secara manual.\n";
}

try {
    $dpSetting = App\Models\Setting::get('customer_down_payment_account_id');
    if ($dpSetting === null || trim((string) $dpSetting) === '') {
        echo "[INFO] Setting customer_down_payment_account_id belum diisi (migrasi mengisinya hanya bila menemukan akun 21320 leaf liabilitas aktif di COA aktif).\n";
    } else {
        echo "[INFO] Setting customer_down_payment_account_id sudah diisi dengan id akun: " . trim((string) $dpSetting) . ".\n";
    }
} catch (\Throwable $e) {
    echo "[INFO] Setting customer_down_payment_account_id belum dapat dibaca (" . get_class($e) . "); lanjutkan karena kunci setting ini memang boleh belum ada sebelum upgrade.\n";
}
PHP
}

snippet_smtp() {
    cat <<'PHP'
try {
    App\Support\Mail\OutgoingMailSettings::apply();
    $mailTransport = (string) config('mail.default');
    $canDeliver = App\Support\Mail\OutgoingMailSettings::canDeliver();
    if ($canDeliver) {
        echo "[OK] SMTP siap mengirim (OutgoingMailSettings::canDeliver = true, transport: " . $mailTransport . ").\n";
    } else {
        echo "[WARN] SMTP belum siap (OutgoingMailSettings::canDeliver = false, transport: " . $mailTransport . "). Email persetujuan/notifikasi pada v3.9.0 akan dilewati (dicatat dengan warning di log, bukan masuk failed_jobs) sampai SMTP dikonfigurasi dengan benar di Pengaturan aplikasi (docs/upgrade/v3.8-to-v3.9.md §2.1).\n";
    }
} catch (\Throwable $e) {
    echo "[WARN] Pemeriksaan kesiapan SMTP gagal (" . get_class($e) . "); verifikasi SMTP di Pengaturan aplikasi sebelum upgrade.\n";
}
PHP
}

snippet_baseline() {
    cat <<'PHP'
try {
    $failedJobsCount = Illuminate\Support\Facades\DB::table('failed_jobs')->count();
    if ($failedJobsCount > 0) {
        echo "[WARN] failed_jobs berisi " . $failedJobsCount . " baris; periksa dan tuntaskan antrean gagal (queue) sebelum upgrade.\n";
    } else {
        echo "[OK] failed_jobs kosong (0 baris).\n";
    }
} catch (\Throwable $e) {
    echo "[WARN] Tidak dapat membaca tabel failed_jobs (" . get_class($e) . ").\n";
}

try {
    $appEnv = (string) config('app.env');
    $appDebug = (bool) config('app.debug');
    if ($appDebug || $appEnv !== 'production') {
        echo "[WARN] Konfigurasi runtime aplikasi: app.env=" . $appEnv . ", app.debug=" . ($appDebug ? 'true' : 'false') . " (produksi idealnya app.env=production dan app.debug=false).\n";
    } else {
        echo "[INFO] Konfigurasi runtime aplikasi: app.env=" . $appEnv . ", app.debug=false.\n";
    }
} catch (\Throwable $e) {
    echo "[WARN] Tidak dapat membaca konfigurasi app.env / app.debug (" . get_class($e) . ").\n";
}
PHP
}

snippet_doctor() {
    cat <<'PHP'
try {
    Illuminate\Support\Facades\Artisan::call('erp:doctor', ['--json' => true]);
    $doctorRaw = Illuminate\Support\Facades\Artisan::output();
    $jsonStart = strpos($doctorRaw, '{');
    $jsonEnd = strrpos($doctorRaw, '}');
    $doctorData = null;
    if ($jsonStart !== false && $jsonEnd !== false && $jsonEnd >= $jsonStart) {
        $doctorData = json_decode(substr($doctorRaw, $jsonStart, $jsonEnd - $jsonStart + 1), true);
    }
    if (is_array($doctorData) && isset($doctorData['summary']) && is_array($doctorData['summary'])) {
        $summaryDoctor = $doctorData['summary'];
        $okCount = (int) ($summaryDoctor['ok'] ?? 0);
        $warnCount = (int) ($summaryDoctor['warning'] ?? 0);
        $failedCount = (int) ($summaryDoctor['failed'] ?? 0);
        $totalCount = (int) ($summaryDoctor['total'] ?? ($okCount + $warnCount + $failedCount));
        echo "[INFO] erp:doctor ringkasan: " . $okCount . " ok, " . $warnCount . " warn, " . $failedCount . " failed (total " . $totalCount . ").\n";
        if ($warnCount > 0 || $failedCount > 0) {
            echo "[WARN] erp:doctor mencatat butir warning/failed; jalankan php artisan erp:doctor --strict di dalam container app-1 untuk melihat detail tersensor sebelum upgrade.\n";
        }
    } else {
        echo "[INFO] Ringkasan JSON erp:doctor tidak tersedia dari output perintah; jalankan php artisan erp:doctor --strict di dalam container app-1 bila diperlukan.\n";
    }
} catch (\Throwable $e) {
    echo "[WARN] Menjalankan erp:doctor gagal (" . get_class($e) . "); lanjutkan pemeriksaan lainnya.\n";
}
PHP
}

run_dry_run() {
    local output_target="${OUTPUT_FILE:-(stdout saja, tidak menulis berkas)}"
    cat <<EOF
[dry-run] Mode: diagnostik pra-upgrade read-only (tidak memanggil docker dan tidak menulis berkas)
[dry-run] ROOT_DIR: $ROOT_DIR
[dry-run] COMPOSE_FILE: $COMPOSE_FILE
[dry-run] ENV_FILE: $ENV_FILE (isi berkas tidak dibaca pada dry-run)
[dry-run] OUTPUT_FILE: $output_target (saat dijalankan nyata: mode 600, email login tercetak di dalamnya)
[dry-run] Subperintah compose yang akan dipakai: config --quiet, ps, dan exec -T app-1 / exec -T app-2; serta docker inspect baca image container app-1.
[dry-run] Service compose yang diperiksa:
  - app-1: validasi konfigurasi, status container, image berjalan, semua snippet diagnostik tinker, dan probe HTTP /up
  - app-2: probe HTTP /up saja
[dry-run] Kelompok pemeriksaan yang akan dijalankan:
  1. Validasi konfigurasi compose (config --quiet), container app-1 berjalan, dan image berjalan (docker inspect) vs APP_IMAGE
  2. Probe HTTP /up pada app-1 dan app-2 (timeout 5 detik)
  3. Jumlah migrasi pada tabel migrations dan pemetaan panduan upgrade (v3.7 -> v3.8 -> v3.9)
  4. Akun dengan 2FA terkonfirmasi dan daftar email loginnya (users)
  5. Izin user.reset_two_factor, jumlah pemegang, dan email pemegang (permissions / employee_permission / employees)
  6. Empat izin customer_down_payment dan total izin (permissions)
  7. Slot akun COA 21320, induk 21000 pada COA aktif, dan setting customer_down_payment_account_id (coa_versions / accounts)
  8. Kesiapan SMTP lewat Pengaturan (OutgoingMailSettings::apply + canDeliver + nama transport mail.default saja)
  9. Baseline failed_jobs, app.env/app.debug, dan ringkasan erp:doctor --json (di dalam container)
[dry-run] Kontrak: read-only, tanpa rahasia tercetak. Exit 0 walau hasil nyata nanti berisi [WARN] (advisori).
EOF
}

write_report_output() {
    [ -n "$OUTPUT_FILE" ] || return 0

    ( umask 077; printf '%s\n' "$REPORT_BUFFER" > "$OUTPUT_FILE" ) || return 1
    chmod 600 "$OUTPUT_FILE" || return 1

    return 0
}

run_report() {
    REPORT_BUFFER=""
    REPORT_ERROR=""

    emit "=== Laporan Diagnostik Pra-Upgrade (read-only) ==="
    emit "Waktu UTC: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    emit "ENV_FILE: $ENV_FILE"
    emit "Catatan: laporan ini memuat alamat email login pengguna untuk kontak operator; tinjau sebelum membagikannya di luar perusahaan."

    command -v docker >/dev/null 2>&1 || { report_fail "docker tidak ditemukan di host ini."; return 1; }
    [ -f "$COMPOSE_FILE" ] || { report_fail "Compose file tidak ditemukan: $COMPOSE_FILE (periksa --root)."; return 1; }
    [ -f "$ENV_FILE" ] || { report_fail "Berkas env tidak ditemukan: $ENV_FILE (periksa --env-file)."; return 1; }

    if ! compose config --quiet >/dev/null 2>&1; then
        report_fail "Konfigurasi docker compose tidak valid (periksa pasangan --env-file dan compose file)."
        return 1
    fi
    emit "[OK] Konfigurasi docker compose valid (config --quiet, isi config tidak dicetak)."

    local app1_cid app1_running running_image env_image
    app1_cid="$(compose ps -q app-1 2>/dev/null | head -n 1 || true)"
    if [ -z "$app1_cid" ]; then
        report_fail "Service app-1 tidak berjalan atau tidak ditemukan oleh compose ps."
        return 1
    fi

    app1_running="$(docker inspect --format '{{.State.Running}}' "$app1_cid" 2>/dev/null || true)"
    if [ "$app1_running" != "true" ]; then
        report_fail "Container app-1 ditemukan tetapi statusnya tidak running."
        return 1
    fi

    running_image="$(docker inspect --format '{{.Config.Image}}' "$app1_cid" 2>/dev/null || true)"
    env_image="$(env_value APP_IMAGE)"
    emit "[INFO] Image container app-1 yang sedang berjalan: ${running_image:-(tidak dapat dibaca)}"
    emit "[INFO] APP_IMAGE yang tercatat di env file: ${env_image:-(tidak diset)}"

    emit "=== Probe HTTP /up ==="
    probe_up_endpoint app-1
    probe_up_endpoint app-2

    emit "=== (a) Jumlah migrasi dan panduan upgrade ==="
    run_tinker_snippet "$(snippet_migrations)"
    local migrations_count=""
    if [[ "$LAST_SNIPPET_FILTERED" =~ migrations_count=([0-9]+) ]]; then
        migrations_count="${BASH_REMATCH[1]}"
    fi
    if [ -z "$migrations_count" ]; then
        report_fail "Database tidak dapat dihubungi dari app-1 atau tabel migrations tidak dapat dibaca melalui tinker."
        return 1
    fi
    emit "[INFO] Panduan yang dirujuk: $(migration_guide_line "$migrations_count")"

    emit "=== (b) Akun dengan 2FA terkonfirmasi ==="
    run_tinker_snippet "$(snippet_two_factor)"
    [ -n "$LAST_SNIPPET_FILTERED" ] || emit "[WARN] Pemeriksaan 2FA tidak menghasilkan baris laporan (periksa container app-1)."

    emit "=== (c) Izin user.reset_two_factor ==="
    run_tinker_snippet "$(snippet_reset_two_factor)"
    [ -n "$LAST_SNIPPET_FILTERED" ] || emit "[WARN] Pemeriksaan user.reset_two_factor tidak menghasilkan baris laporan."

    emit "=== (d) Izin customer_down_payment ==="
    run_tinker_snippet "$(snippet_dp_permissions)"
    [ -n "$LAST_SNIPPET_FILTERED" ] || emit "[WARN] Pemeriksaan izin customer_down_payment tidak menghasilkan baris laporan."

    emit "=== (e) Slot akun COA 21320 dan setting ==="
    run_tinker_snippet "$(snippet_coa_21320)"
    [ -n "$LAST_SNIPPET_FILTERED" ] || emit "[WARN] Pemeriksaan slot akun 21320 tidak menghasilkan baris laporan."

    emit "=== (f) Kesiapan SMTP ==="
    run_tinker_snippet "$(snippet_smtp)"
    [ -n "$LAST_SNIPPET_FILTERED" ] || emit "[WARN] Pemeriksaan SMTP tidak menghasilkan baris laporan."

    emit "=== (g) Baseline antrean dan konfigurasi aplikasi ==="
    run_tinker_snippet "$(snippet_baseline)"
    [ -n "$LAST_SNIPPET_FILTERED" ] || emit "[WARN] Pemeriksaan baseline tidak menghasilkan baris laporan."

    emit "=== Ringkasan erp:doctor ==="
    run_tinker_snippet "$(snippet_doctor)"
    [ -n "$LAST_SNIPPET_FILTERED" ] || emit "[WARN] Ringkasan erp:doctor tidak diperoleh; jalankan manual php artisan erp:doctor --strict di app-1."

    local warn_count info_count
    warn_count="$(count_prefixed_lines '[WARN] ' "$REPORT_BUFFER")"
    info_count="$(count_prefixed_lines '[INFO] ' "$REPORT_BUFFER")"
    emit "$(format_summary "$warn_count" "$info_count")"
    emit "Catatan akhir: exit code script adalah 0 walau ada [WARN]; [WARN] adalah daftar periksa pra-upgrade yang wajib ditinjau."

    return 0
}

run_self_test() {
    local failures=0
    check_eq() {
        local label="$1" expected="$2" actual="$3"
        if [ "$expected" != "$actual" ]; then
            printf 'SELF-TEST GAGAL: %s (diharapkan=%q, aktual=%q)\n' "$label" "$expected" "$actual" >&2
            failures=$((failures + 1))
        fi
    }
    check_substr() {
        local label="$1" needle="$2" haystack="$3"
        case "$haystack" in
            *"$needle"*) ;;
            *)
                printf 'SELF-TEST GAGAL: %s (substring %q tidak ditemukan)\n' "$label" "$needle" >&2
                failures=$((failures + 1))
                ;;
        esac
    }
    check_not_substr() {
        local label="$1" needle="$2" haystack="$3"
        case "$haystack" in
            *"$needle"*)
                printf 'SELF-TEST GAGAL: %s (substring %q tidak boleh ada)\n' "$label" "$needle" >&2
                failures=$((failures + 1))
                ;;
        esac
    }

    check_substr "panduan <391 memuat v3.7->v3.8" "docs/upgrade/v3.7-to-v3.8.md" "$(migration_guide_line 388)"
    check_substr "panduan <391 memuat v3.8->v3.9" "docs/upgrade/v3.8-to-v3.9.md" "$(migration_guide_line 388)"
    check_substr "panduan 390 via dua tahap" "v3.8.0 terlebih dahulu" "$(migration_guide_line 390)"
    check_substr "panduan 391 memuat v3.8->v3.9" "docs/upgrade/v3.8-to-v3.9.md" "$(migration_guide_line 391)"
    check_not_substr "panduan 391 tidak memaksa v3.7->v3.8" "v3.7-to-v3.8.md" "$(migration_guide_line 391)"
    check_substr "panduan >=397 menyebut skema target" "sudah setara level target v3.9.0" "$(migration_guide_line 397)"
    check_substr "panduan >397 memeriksa image" "sudah diperbarui ke v3.9.0" "$(migration_guide_line 405)"
    check_substr "panduan 392-396 peringatan parsial" "terhenti sebagian" "$(migration_guide_line 394)"
    check_substr "panduan non-angka aman" "tidak dapat dibaca" "$(migration_guide_line 'abc')"

    local sample_lines
    sample_lines=$'[WARN] satu\n[INFO] satu info\n[OK] ok satu\n[INFO] info dua\n[WARN] dua'
    check_eq "hitung [WARN]" "2" "$(count_prefixed_lines '[WARN] ' "$sample_lines")"
    check_eq "hitung [INFO]" "2" "$(count_prefixed_lines '[INFO] ' "$sample_lines")"
    check_eq "format ringkasan" "Ringkasan: 4 peringatan, 9 info — baca panduan yang dirujuk sebelum upgrade" "$(format_summary 4 9)"

    local rc=0
    ( reset_cli_options; parse_args --opsi-ngawur >/dev/null 2>&1 ) || rc=$?
    check_eq "opsi tidak dikenal exit 2" "2" "$rc"

    rc=0
    ( reset_cli_options; parse_args --env-file >/dev/null 2>&1 ) || rc=$?
    check_eq "opsi tanpa nilai exit 2" "2" "$rc"

    rc=0
    ( reset_cli_options; parse_args --output a --output b >/dev/null 2>&1 ) || rc=$?
    check_eq "opsi ganda exit 2" "2" "$rc"

    rc=0
    ( reset_cli_options; parse_args --dry-run --env-file /tmp/nonexistent-pre-upgrade.env --root /tmp/pre-upgrade-root --self-test >/dev/null 2>&1 ) || rc=$?
    check_eq "kombinasi opsi valid exit 0" "0" "$rc"

    ( reset_cli_options; parse_args --dry-run --env-file /tmp/nonexistent-pre-upgrade.env --root /tmp/pre-upgrade-root >/dev/null 2>&1 && [ "$ENV_FILE" = "/tmp/nonexistent-pre-upgrade.env" ] && [ "$COMPOSE_FILE" = "/tmp/pre-upgrade-root/docker/compose/docker-compose.prod.yml" ] ) || { printf 'SELF-TEST GAGAL: derivasi path --root/--env-file\n' >&2; failures=$((failures + 1)); }

    rc=0
    ( reset_cli_options; parse_args --force-output >/dev/null 2>&1; validate_cli_constraints >/dev/null 2>&1 ) || rc=$?
    check_eq "--force-output tanpa --output exit 2" "2" "$rc"

    rc=0
    ( reset_cli_options; parse_args --output /dev/null >/dev/null 2>&1; validate_cli_constraints >/dev/null 2>&1 ) || rc=$?
    check_eq "--output sudah ada tanpa --force-output exit 2" "2" "$rc"

    if [ "$failures" -ne 0 ]; then
        printf 'Self-test gagal: %s assertion tidak lolos.\n' "$failures" >&2
        return 1
    fi

    printf 'Self-test berhasil: seluruh assertion helper bash lolos (tanpa docker/database).\n'
    return 0
}

main() {
    reset_cli_options
    parse_args "$@"

    if [ "$SELF_TEST" -eq 1 ]; then
        run_self_test
        exit $?
    fi

    validate_cli_constraints

    if [ "$DRY_RUN" -eq 1 ]; then
        run_dry_run
        exit 0
    fi

    local report_rc=0
    run_report || report_rc=$?

    printf '%s\n' "$REPORT_BUFFER"

    if [ -n "$REPORT_ERROR" ]; then
        printf 'ERROR: %s\n' "$REPORT_ERROR" >&2
        exit 1
    fi

    if [ -n "$OUTPUT_FILE" ]; then
        if ! write_report_output; then
            printf 'ERROR: Gagal menulis berkas laporan ke %s\n' "$OUTPUT_FILE" >&2
            exit 1
        fi
        printf 'Laporan tersimpan di %s (mode 600).\n' "$OUTPUT_FILE"
    fi

    printf 'Catatan privasi: laporan memuat email login pengguna; tinjau sebelum membagikannya di luar perusahaan.\n'
    printf 'Selesai: laporan pra-upgrade selesai dijalankan (exit 0; tinjau semua baris [WARN] sebelum upgrade-onprem.sh --dry-run).\n'

    exit "$report_rc"
}

main "$@"
