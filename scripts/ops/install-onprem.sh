#!/usr/bin/env bash
# Installer idempoten stack produksi on-premise (docker/compose/docker-compose.prod.yml).
# Tidak pernah mencetak nilai .env.production atau rahasia apa pun.

set -euo pipefail
umask 077

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd -- "$SCRIPT_DIR/../.." && pwd)"
COMPOSE_FILE="$ROOT_DIR/docker/compose/docker-compose.prod.yml"
ENV_FILE="$ROOT_DIR/.env.production"
INIT_REFERENCE=0

usage() {
    cat <<'EOF'
Usage: scripts/ops/install-onprem.sh [--env-file <path>] [--init-reference]

Options:
  --env-file <path>  Berkas env produksi (default: <root>/.env.production).
  --init-reference   Setelah migrasi, semai hanya data referensi:
                     PermissionSeeder, MenuSeeder, dan
                     PermissionPresetSeeder (idempoten).
  --help             Tampilkan bantuan ini.

Prasyarat:
  - Docker Engine dan Docker Compose v2.
  - .env.production di root repo (salin dari .env.production.example lalu isi
    seluruh rahasia CHANGE_ME_*).
EOF
}

log() {
    printf '%s\n' "$*"
}

fail() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

while [ $# -gt 0 ]; do
    case "$1" in
        --env-file)
            [ $# -ge 2 ] || fail "Opsi --env-file membutuhkan nilai"
            ENV_FILE="$2"
            shift 2
            ;;
        --init-reference)
            INIT_REFERENCE=1
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            fail "Opsi tidak dikenal: $1"
            ;;
    esac
done

command -v docker >/dev/null 2>&1 || fail "docker tidak ditemukan"
docker compose version >/dev/null 2>&1 || fail "docker compose v2 tidak tersedia"
[ -f "$COMPOSE_FILE" ] || fail "Compose file tidak ditemukan: $COMPOSE_FILE"
[ -f "$ENV_FILE" ] || fail "Berkas env tidak ditemukan: $ENV_FILE; salin dari .env.production.example"
ENV_FILE_DIR="$(cd -- "$(dirname -- "$ENV_FILE")" && pwd)"
ENV_FILE="$ENV_FILE_DIR/$(basename -- "$ENV_FILE")"
export ERP_ENV_FILE="$ENV_FILE"

env_value() {
    local key="$1"
    local value
    value="$(grep -E "^[[:space:]]*${key}=" "$ENV_FILE" | tail -n 1 | cut -d= -f2- || true)"
    value="${value%$'\r'}"
    if [ "${#value}" -ge 2 ] && [[ "$value" == \"*\" && "$value" == *\" ]]; then
        value="${value:1:${#value}-2}"
    fi
    if [ "${#value}" -ge 2 ] && [[ "$value" == \'*\' && "$value" == *\' ]]; then
        value="${value:1:${#value}-2}"
    fi
    printf '%s' "$value"
}

is_truthy() {
    printf '%s' "$1" | grep -qiE '^(1|true|yes|on)$'
}

is_placeholder() {
    printf '%s' "$1" | grep -qi 'change_me'
}

require_present() {
    local key="$1"
    local value
    value="$(env_value "$key")"
    [ -n "$value" ] || fail "$key wajib diisi di .env.production"
    if is_placeholder "$value"; then
        fail "$key masih berisi placeholder CHANGE_ME"
    fi
}

require_secret() {
    local key="$1"
    local value
    local lowered
    value="$(env_value "$key")"
    [ -n "$value" ] || fail "$key wajib diisi di .env.production"
    if is_placeholder "$value"; then
        fail "$key masih berisi placeholder CHANGE_ME"
    fi
    lowered="$(printf '%s' "$value" | tr '[:upper:]' '[:lower:]')"
    case "$lowered" in
        password|secret|changeme|change-me|root|null|admin|123456|12345678|qwerty)
            fail "$key terlalu lemah; gunakan rahasia acak minimal 12 karakter"
            ;;
    esac
    if [ "${#value}" -lt 12 ]; then
        fail "$key minimal 12 karakter"
    fi
}

log "Memvalidasi .env.production..."
[ "$(env_value APP_ENV)" = "production" ] || fail "APP_ENV harus production"
if is_truthy "$(env_value APP_DEBUG)"; then
    fail "APP_DEBUG harus false di produksi"
fi
if is_truthy "$(env_value RUN_MIGRATIONS)"; then
    fail "RUN_MIGRATIONS harus false; migrasi dijalankan installer"
fi

require_present DB_DATABASE
require_present DB_USERNAME
require_present AWS_ACCESS_KEY_ID
require_secret DB_PASSWORD
require_secret DB_ROOT_PASSWORD
require_secret REDIS_PASSWORD
require_secret AWS_SECRET_ACCESS_KEY
require_secret BACKUP_ARCHIVE_PASSWORD

DB_DATABASE_VALUE="$(env_value DB_DATABASE)"
if ! [[ "$DB_DATABASE_VALUE" =~ ^[a-zA-Z0-9_]+$ ]]; then
    fail "DB_DATABASE hanya boleh berisi huruf, angka, dan underscore"
fi

PRIVATE_BUCKET="$(env_value AWS_PRIVATE_BUCKET)"
if [ -z "$PRIVATE_BUCKET" ]; then
    PRIVATE_BUCKET="$(env_value AWS_BUCKET)"
fi
if [ -z "$PRIVATE_BUCKET" ]; then
    fail "AWS_PRIVATE_BUCKET atau AWS_BUCKET wajib diisi di .env.production"
fi
if is_placeholder "$PRIVATE_BUCKET"; then
    fail "AWS_PRIVATE_BUCKET atau AWS_BUCKET masih berisi placeholder CHANGE_ME"
fi
PUBLIC_BUCKET="$(env_value AWS_PUBLIC_BUCKET)"
bucket_pattern='^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$'
if ! [[ "$PRIVATE_BUCKET" =~ $bucket_pattern ]]; then
    fail "AWS_PRIVATE_BUCKET/AWS_BUCKET tidak valid (3-63 karakter, huruf kecil/angka/titik/strip)"
fi
if [ -n "$PUBLIC_BUCKET" ] && ! [[ "$PUBLIC_BUCKET" =~ $bucket_pattern ]]; then
    fail "AWS_PUBLIC_BUCKET tidak valid"
fi

current_app_key="$(env_value APP_KEY)"
if [ -n "$current_app_key" ] && is_placeholder "$current_app_key"; then
    fail "APP_KEY masih berisi placeholder CHANGE_ME"
fi

compose() {
    docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"
}

compose config >/dev/null

ensure_minio_bucket() {
    local bucket="$1"
    local policy="$2"
    compose exec -T minio sh -eu -c '
        export HOME=/tmp/mc-home
        mkdir -p "$HOME"
        trap "rm -rf \"$HOME\"" EXIT
        mc alias set local http://127.0.0.1:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null
        mc mb --ignore-existing "local/$1" >/dev/null
        mc anonymous set "$2" "local/$1" >/dev/null
    ' sh "$bucket" "$policy"
}

log "Menarik image data tier (mariadb, valkey, minio)..."
compose pull mariadb valkey minio

log "Menyalakan data tier..."
compose up -d --wait --wait-timeout 180 mariadb valkey minio

log "Memastikan bucket MinIO..."
ensure_minio_bucket "$PRIVATE_BUCKET" none
log "Bucket privat '$PRIVATE_BUCKET' siap (akses anonim ditutup)."
if [ -n "$PUBLIC_BUCKET" ] && [ "$PUBLIC_BUCKET" != "$PRIVATE_BUCKET" ]; then
    ensure_minio_bucket "$PUBLIC_BUCKET" download
    log "Bucket publik '$PUBLIC_BUCKET' siap (unduh publik)."
fi

app_image="$(env_value APP_IMAGE)"
if [ -n "$app_image" ] && docker image inspect "$app_image" >/dev/null 2>&1; then
    log "Image aplikasi '$app_image' tersedia lokal; pull dilewati."
else
    if [ -n "$app_image" ]; then
        log "Menarik image aplikasi '$app_image'..."
    else
        log "Menarik image aplikasi..."
    fi
    compose pull app-1
fi

if [ -z "$current_app_key" ]; then
    log "APP_KEY kosong; membuat kunci aplikasi..."
    generated_key="$(compose run --rm --no-deps --entrypoint php app-1 artisan key:generate --show --no-interaction | tr -d '\r\n')"
    if [[ "$generated_key" != base64:* ]]; then
        fail "Gagal membuat APP_KEY dari image aplikasi"
    fi

    tmp_env="$(mktemp "${ENV_FILE}.XXXXXX")"
    chmod 600 "$tmp_env"
    if ! APP_KEY_VALUE="$generated_key" awk '
        BEGIN { updated = 0 }
        /^[[:space:]]*APP_KEY=/ { print "APP_KEY=" ENVIRON["APP_KEY_VALUE"]; updated = 1; next }
        { print }
        END { if (!updated) print "APP_KEY=" ENVIRON["APP_KEY_VALUE"] }
    ' "$ENV_FILE" > "$tmp_env"; then
        rm -f "$tmp_env"
        fail "Gagal menulis APP_KEY ke .env.production"
    fi
    mv "$tmp_env" "$ENV_FILE"
    chmod 600 "$ENV_FILE"
    log "APP_KEY dibuat dan disimpan ke .env.production (nilai tidak ditampilkan)."
else
    log "APP_KEY sudah terisi; dilewati."
fi

log "Menjalankan migrasi database..."
# Setara dengan `php artisan migrate --force` di container app-1, tanpa seed.
compose run --rm --no-deps --entrypoint php app-1 artisan migrate --force --no-interaction

if [ "$INIT_REFERENCE" -eq 1 ]; then
    log "Menyemai data referensi (PermissionSeeder, MenuSeeder, PermissionPresetSeeder)..."
    # PermissionPresetSeeder merujuk katalog izin, jadi harus setelah PermissionSeeder.
    for seeder in PermissionSeeder MenuSeeder PermissionPresetSeeder; do
        compose run --rm --no-deps --entrypoint php app-1 artisan db:seed --class="$seeder" --force --no-interaction
    done
    log "Untuk instalasi pilot/produksi baru, jalankan 'php artisan erp:bootstrap-company' guna menyiapkan perusahaan pertama (tanpa akun demo dan tanpa jurnal pembukaan fiktif)."
fi

log "Menyalakan seluruh layanan produksi..."
compose up -d --wait --wait-timeout 240

doctor_check_is_ok() {
    local check_code="$1"
    local report="$2"
    printf '%s\n' "$report" | awk -v code="$check_code" '
        index($0, "\"code\": \"" code "\"") { found = 1; next }
        found && index($0, "\"status\": \"ok\"") { ok = 1; exit }
        found && index($0, "\"status\":") { exit }
        END { exit ok ? 0 : 1 }
    '
}

bootstrap_queue_heartbeat() {
    log "Memicu heartbeat antrean dan menunggu worker memprosesnya (maks 30 detik)..."
    compose exec -T app-1 php artisan health:queue-check-heartbeat

    local report
    for _ in $(seq 1 15); do
        report="$(compose exec -T app-1 php artisan erp:doctor --json 2>/dev/null || true)"
        if doctor_check_is_ok queue_heartbeat "$report"; then
            log "Heartbeat antrean aktif."
            return 0
        fi
        sleep 2
    done

    fail "Heartbeat antrean tidak diproses worker dalam 30 detik"
}

bootstrap_scheduler_heartbeat() {
    compose exec -T scheduler php artisan health:schedule-check-heartbeat
    log "Heartbeat scheduler diisi."
}

bootstrap_initial_backup() {
    log "Menjalankan backup database perdana (terenkripsi ke bucket privat)..."
    compose exec -T scheduler php artisan backup:run --only-db --no-interaction
    log "Backup database perdana selesai."
}

bootstrap_system_health() {
    log "Menyimpan hasil pemeriksaan kesehatan sistem perdana (system-health:run)..."
    compose exec -T app-1 php artisan system-health:run
    log "Hasil pemeriksaan kesehatan sistem tersimpan."
}

available_commands="$(compose exec -T app-1 php artisan list --raw 2>/dev/null || true)"
if printf '%s\n' "$available_commands" | awk '$1 == "erp:doctor" { found = 1 } END { exit found ? 0 : 1 }'; then
    bootstrap_queue_heartbeat
    bootstrap_scheduler_heartbeat
    bootstrap_initial_backup
    bootstrap_system_health
    log "Menjalankan erp:doctor --strict..."
    compose exec -T app-1 php artisan erp:doctor --strict
else
    log "Perintah erp:doctor tidak tersedia di image ini; pemeriksaan dokter dilewati."
fi

host_ip="$(env_value HOST_IP)"
host_ip="${host_ip:-127.0.0.1}"
http_port="$(env_value HTTP_PORT)"
http_port="${http_port:-8080}"
if ! [[ "$http_port" =~ ^[0-9]{1,5}$ ]]; then
    fail "HTTP_PORT tidak valid"
fi
if [ "$host_ip" = "0.0.0.0" ] || [ "$host_ip" = "::" ]; then
    probe_host="127.0.0.1"
else
    probe_host="$host_ip"
fi

log "Memeriksa endpoint /up melalui nginx..."
up_ok=0
for _ in $(seq 1 12); do
    if command -v curl >/dev/null 2>&1; then
        if curl --fail --silent --show-error --max-time 10 "http://${probe_host}:${http_port}/up" >/dev/null 2>&1; then
            up_ok=1
            break
        fi
    elif compose exec -T nginx wget -q -O /dev/null http://127.0.0.1/up >/dev/null 2>&1; then
        up_ok=1
        break
    fi
    sleep 5
done

if [ "$up_ok" -ne 1 ]; then
    fail "Healthcheck /up gagal"
fi

log "Selesai: stack produksi berjalan dan endpoint /up sehat."
