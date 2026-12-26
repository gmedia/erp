#!/usr/bin/env bash
# Upgrade rolling tanpa downtime dan rollback image untuk stack produksi on-premise
# (docker/compose/docker-compose.prod.yml).
#
# Alur upgrade: backup database terenkripsi -> pull image target -> migrasi database
# sekali -> recreate app-1 + verifikasi /up + reload nginx -> recreate app-2 +
# verifikasi /up + reload nginx -> recreate queue/scheduler (+ assistant-queue bila
# aktif atau --with-assistant) -> refresh heartbeat antrean/scheduler -> gerbang
# doctor produksi -> persist APP_IMAGE secara atomik ke .env.production.
#
# Tidak pernah mencetak nilai .env.production atau rahasia apa pun.

set -euo pipefail
set -E
umask 077

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd -- "$SCRIPT_DIR/../.." && pwd)"
COMPOSE_FILE="$ROOT_DIR/docker/compose/docker-compose.prod.yml"
ENV_FILE="$ROOT_DIR/.env.production"
STATE_FILE="${XDG_STATE_HOME:-$HOME/.local/state}/erp/last-upgrade-prev-image"

TO_IMAGE=""
ROLLBACK_IMAGE=""
TARGET_IMAGE=""
ROLLBACK=0
SKIP_BACKUP=0
ALLOW_LOCAL=0
DRY_RUN=0
HAS_ASSISTANT=0
WITH_ASSISTANT=0
PREV_IMAGE=""
CONTAINERS_UPDATED=0
APP_IMAGE_PERSISTED=0
CURRENT_STEP="init"

usage() {
    cat <<'EOF'
Usage: scripts/ops/upgrade-onprem.sh --to <image_ref> [options]
       scripts/ops/upgrade-onprem.sh --rollback-to <image_ref> [options]

Opsi:
  --to <image_ref>        Image OCI target upgrade (wajib kecuali --rollback-to).
  --rollback-to <ref>     Rollback layanan aplikasi ke image sebelumnya; tidak
                          menjalankan migrasi dan mencetak peringatan kompatibilitas
                          skema database (lihat scripts/ops/backup-restore-drill.sh).
  --env-file <path>       Berkas env produksi (default: <root>/.env.production).
  --skip-backup           Lewati backup database pra-upgrade (opt-out lab/legacy
                          pre-v3.1.1; default backup wajib).
  --allow-local           Lewati pull bila image target sudah ada lokal.
  --with-assistant        Start dan perbarui service worker assistant-queue
                          (profile assistant) setelah upgrade walau sebelumnya
                          tidak berjalan.
  --dry-run               Validasi dan cetak rencana tersensor tanpa mengubah
                          container, database, atau .env.production.
  -h, --help              Tampilkan bantuan ini.

Prasyarat:
  - Docker Engine dan Docker Compose v2.
  - .env.production berisi APP_ENV=production, APP_DEBUG=false,
    RUN_MIGRATIONS=false, dan rahasia produksi yang valid.
EOF
}

log() {
    printf '%s\n' "$*"
}

fail() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

on_error() {
    local exit_code="${1:-1}"
    trap - ERR
    set +e
    printf 'ERROR: Proses upgrade/rollback gagal (exit %s).\n' "$exit_code" >&2
    if [ "${CONTAINERS_UPDATED:-0}" -eq 1 ] && [ "${APP_IMAGE_PERSISTED:-0}" -eq 0 ]; then
        local current_env_image=""
        if declare -F env_value >/dev/null 2>&1; then
            current_env_image="$(env_value APP_IMAGE 2>/dev/null || true)"
        fi
        if [ "$current_env_image" != "${TARGET_IMAGE:-}" ]; then
            printf 'SPLIT-BRAIN WARNING: proses gagal pada langkah "%s"; container aplikasi/worker mungkin sudah memakai image target "%s" (sebelumnya PREV_IMAGE="%s"), sementara APP_IMAGE di %s masih bernilai "%s".\n' "${CURRENT_STEP:-init}" "$TARGET_IMAGE" "$PREV_IMAGE" "$ENV_FILE" "${current_env_image:-(tidak diset)}" >&2
            if [ -n "${PREV_IMAGE:-}" ]; then
                printf 'SPLIT-BRAIN WARNING: rollback image eksplisit: bash scripts/ops/upgrade-onprem.sh --rollback-to "%s" --env-file "%s" --skip-backup\n' "$PREV_IMAGE" "$ENV_FILE" >&2
            fi
            printf 'SPLIT-BRAIN WARNING: bila kegagalan hanya konfigurasi non-image, perbaiki konfigurasi lalu jalankan ulang upgrade atau verifikasi/perbarui APP_IMAGE di %s agar sesuai container yang berjalan.\n' "$ENV_FILE" >&2
        elif [ "${ROLLBACK:-0}" -eq 1 ]; then
            printf 'INFO: proses rollback gagal pada langkah "%s"; APP_IMAGE di %s sudah cocok dengan image target rollback "%s". Perbaiki penyebab kegagalan lalu jalankan ulang rollback, atau pulihkan image sebelumnya melalui perintah rollback di bawah bila diperlukan.\n' "${CURRENT_STEP:-init}" "$ENV_FILE" "$TARGET_IMAGE" >&2
        else
            printf 'INFO: proses upgrade gagal pada langkah "%s"; APP_IMAGE di %s sudah cocok dengan image target "%s". Perbaiki penyebab kegagalan lalu jalankan ulang upgrade atau verifikasi container yang berjalan.\n' "${CURRENT_STEP:-init}" "$ENV_FILE" "$TARGET_IMAGE" >&2
        fi
    fi
    if [ -n "${PREV_IMAGE:-}" ]; then
        printf 'Rollback non-destruktif ke image sebelumnya:\n' >&2
        printf '  bash scripts/ops/upgrade-onprem.sh --rollback-to "%s" --env-file "%s" --skip-backup\n' "$PREV_IMAGE" "$ENV_FILE" >&2
    fi
    printf 'PERINGATAN: migrasi skema database TIDAK di-rollback otomatis. Bila skema dari versi sebelumnya tidak kompatibel, pulihkan arsip backup terenkripsi (lihat scripts/ops/backup-restore-drill.sh).\n' >&2
    exit "$exit_code"
}

runtime_fail() {
    printf 'ERROR: %s\n' "$*" >&2
    on_error 1
}

while [ $# -gt 0 ]; do
    case "$1" in
        --to)
            [ $# -ge 2 ] || fail "Opsi --to membutuhkan nilai"
            [ -z "$TO_IMAGE" ] || fail "Opsi --to hanya boleh diberikan sekali"
            TO_IMAGE="$2"
            shift 2
            ;;
        --rollback-to)
            [ $# -ge 2 ] || fail "Opsi --rollback-to membutuhkan nilai"
            [ -z "$ROLLBACK_IMAGE" ] || fail "Opsi --rollback-to hanya boleh diberikan sekali"
            ROLLBACK_IMAGE="$2"
            shift 2
            ;;
        --env-file)
            [ $# -ge 2 ] || fail "Opsi --env-file membutuhkan nilai"
            ENV_FILE="$2"
            shift 2
            ;;
        --skip-backup)
            SKIP_BACKUP=1
            shift
            ;;
        --allow-local)
            ALLOW_LOCAL=1
            shift
            ;;
        --with-assistant)
            WITH_ASSISTANT=1
            shift
            ;;
        --dry-run)
            DRY_RUN=1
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

if [ -n "$TO_IMAGE" ] && [ -n "$ROLLBACK_IMAGE" ]; then
    fail "Opsi --to dan --rollback-to saling eksklusif"
fi
if [ -n "$TO_IMAGE" ]; then
    TARGET_IMAGE="$TO_IMAGE"
    ROLLBACK=0
elif [ -n "$ROLLBACK_IMAGE" ]; then
    TARGET_IMAGE="$ROLLBACK_IMAGE"
    ROLLBACK=1
else
    fail "Wajib menentukan --to <image_ref> atau --rollback-to <image_ref>"
fi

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
    [ -n "$value" ] || fail "$key wajib diisi di $ENV_FILE"
    if is_placeholder "$value"; then
        fail "$key masih berisi placeholder CHANGE_ME"
    fi
}

require_secret() {
    local key="$1"
    local value
    local lowered
    value="$(env_value "$key")"
    [ -n "$value" ] || fail "$key wajib diisi di $ENV_FILE"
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

validate_image_ref() {
    local ref="$1"
    if [ -z "$ref" ]; then
        fail "Referensi image wajib diisi"
    fi
    if ! [[ "$ref" =~ ^[a-zA-Z0-9][a-zA-Z0-9._/:@-]{0,254}$ ]]; then
        fail "Referensi image tidak valid: $ref"
    fi
    case "$ref" in
        *..*)
            fail "Referensi image tidak boleh mengandung '..': $ref"
            ;;
    esac
}

CURRENT_STEP="preflight"
log "Memvalidasi $ENV_FILE..."
[ "$(env_value APP_ENV)" = "production" ] || fail "APP_ENV harus production"
if is_truthy "$(env_value APP_DEBUG)"; then
    fail "APP_DEBUG harus false di produksi"
fi
if is_truthy "$(env_value RUN_MIGRATIONS)"; then
    fail "RUN_MIGRATIONS harus false; migrasi dijalankan oleh script upgrade"
fi

require_present DB_DATABASE
require_present DB_USERNAME
require_present AWS_ACCESS_KEY_ID
require_secret DB_PASSWORD
require_secret DB_ROOT_PASSWORD
require_secret REDIS_PASSWORD
require_secret AWS_SECRET_ACCESS_KEY

if [ "$SKIP_BACKUP" -eq 0 ]; then
    require_secret BACKUP_ARCHIVE_PASSWORD
fi

DB_DATABASE_VALUE="$(env_value DB_DATABASE)"
if ! [[ "$DB_DATABASE_VALUE" =~ ^[a-zA-Z0-9_]+$ ]]; then
    fail "DB_DATABASE hanya boleh berisi huruf, angka, dan underscore"
fi

current_app_key="$(env_value APP_KEY)"
if [ -n "$current_app_key" ] && is_placeholder "$current_app_key"; then
    fail "APP_KEY masih berisi placeholder CHANGE_ME"
fi

validate_image_ref "$TARGET_IMAGE"

compose() {
    docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"
}

compose_target() {
    APP_IMAGE="$TARGET_IMAGE" docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"
}

compose config >/dev/null || fail "Konfigurasi docker compose tidak valid"

snapshot_prev_image() {
    local container_id current
    container_id="$(compose ps -q app-1 2>/dev/null | head -n 1 || true)"
    if [ -n "$container_id" ]; then
        current="$(docker inspect --format '{{.Config.Image}}' "$container_id" 2>/dev/null || true)"
    else
        current=""
    fi
    if [ -z "$current" ]; then
        current="$(env_value APP_IMAGE)"
    fi
    if [ -z "$current" ]; then
        fail "Tidak dapat menentukan image sebelumnya dari app-1 atau APP_IMAGE di $ENV_FILE"
    fi
    validate_image_ref "$current"
    printf '%s' "$current"
}

PREV_IMAGE="$(snapshot_prev_image)"

detect_assistant_queue() {
    local running
    running="$(compose ps --services --status running 2>/dev/null || true)"
    if printf '%s\n' "$running" | grep -qx 'assistant-queue'; then
        HAS_ASSISTANT=1
        return 0
    fi
    if compose --profile assistant ps --services --status running 2>/dev/null | grep -qx 'assistant-queue'; then
        HAS_ASSISTANT=1
    fi
}

detect_assistant_queue

if [ "$WITH_ASSISTANT" -eq 1 ]; then
    HAS_ASSISTANT=1
fi

if [ "$SKIP_BACKUP" -eq 1 ]; then
    log "PERINGATAN: --skip-backup dipakai; backup database pra-upgrade dilewati (hanya untuk lab/legacy)."
fi
if [ "$ROLLBACK" -eq 1 ]; then
    log "PERINGATAN: Mode --rollback-to hanya mengganti image aplikasi; migrasi skema database TIDAK dijalankan dan TIDAK di-rollback otomatis."
    log "Jika skema dari versi target rollback tidak kompatibel, pulihkan arsip backup terenkripsi (lihat scripts/ops/backup-restore-drill.sh)."
    if [ "$SKIP_BACKUP" -eq 1 ]; then
        log "PERINGATAN: Rollback dengan --skip-backup; backup pra-rollback dilewati."
    fi
fi

write_state_file() {
    if [ "$ROLLBACK" -eq 1 ]; then
        return 0
    fi
    local state_dir tmp_state captured_at
    state_dir="$(dirname -- "$STATE_FILE")"
    mkdir -p "$state_dir"
    chmod 700 "$state_dir"
    tmp_state="$(mktemp "${state_dir}/.last-upgrade-prev-image.XXXXXX")"
    chmod 600 "$tmp_state"
    captured_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf 'PREV_IMAGE=%s\nTIMESTAMP=%s\n' "$PREV_IMAGE" "$captured_at" > "$tmp_state"
    mv "$tmp_state" "$STATE_FILE"
    chmod 600 "$STATE_FILE"
    log "State upgrade sebelumnya disimpan di $STATE_FILE (mode 0600)."
}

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

print_dry_run_plan() {
    local mode="upgrade"
    if [ "$ROLLBACK" -eq 1 ]; then
        mode="rollback"
    fi

    log "[dry-run] Mode: $mode"
    log "[dry-run] PREV_IMAGE: $PREV_IMAGE"
    log "[dry-run] TARGET_IMAGE: $TARGET_IMAGE"
    log "[dry-run] ENV_FILE: $ENV_FILE"
    log "[dry-run] COMPOSE_FILE: $COMPOSE_FILE"
    log "[dry-run] HAS_ASSISTANT: $HAS_ASSISTANT"
    log "[dry-run] Rencana (tidak mengubah container, database, atau $ENV_FILE):"
    if [ "$SKIP_BACKUP" -eq 1 ]; then
        log "[dry-run]   1. Backup database terenkripsi: dilewati (--skip-backup)"
    else
        log "[dry-run]   1. Backup database terenkripsi: compose exec -T scheduler php artisan backup:run --only-db --no-interaction"
    fi
    if [ "$ALLOW_LOCAL" -eq 1 ] && docker image inspect "$TARGET_IMAGE" >/dev/null 2>&1; then
        log "[dry-run]   2. Pull image: compose_target pull app-1 (APP_IMAGE target; dilewati karena image lokal tersedia)"
    else
        log "[dry-run]   2. Pull image: compose_target pull app-1 (APP_IMAGE target)"
    fi
    if [ "$ROLLBACK" -eq 1 ]; then
        log "[dry-run]   3. Migrasi database: dilewati (--rollback-to; skema tidak di-rollback otomatis)"
    else
        log "[dry-run]   3. Migrasi database: compose_target run --rm --no-deps --entrypoint php app-1 artisan migrate --force --no-interaction"
    fi
    log "[dry-run]   4. Rolling app-1: compose_target up -d --no-deps --wait --wait-timeout 180 app-1"
    log "[dry-run]   5. Verifikasi app-1 /up: compose exec -T app-1 curl -sf http://127.0.0.1/up"
    log "[dry-run]   6. Reload nginx: compose exec -T nginx nginx -s reload"
    log "[dry-run]   7. Rolling app-2: compose_target up -d --no-deps --wait --wait-timeout 180 app-2"
    log "[dry-run]   8. Verifikasi app-2 /up: compose exec -T app-2 curl -sf http://127.0.0.1/up"
    log "[dry-run]   9. Reload nginx: compose exec -T nginx nginx -s reload"
    log "[dry-run]  10. Worker: compose_target up -d --no-deps --wait --wait-timeout 120 queue scheduler"
    if [ "$HAS_ASSISTANT" -eq 1 ]; then
        log "[dry-run]  11. Worker asisten: compose_target --profile assistant up -d --no-deps --wait --wait-timeout 120 assistant-queue"
    else
        log "[dry-run]  11. Worker asisten: dilewati (assistant-queue tidak aktif; gunakan --with-assistant untuk memulainya)"
    fi
    log "[dry-run]  12. Refresh heartbeat: compose exec -T app-1 php artisan health:queue-check-heartbeat; poll erp:doctor --json (maks 30 detik) hingga queue_heartbeat ok; compose exec -T scheduler php artisan health:schedule-check-heartbeat"
    log "[dry-run]  13. Verifikasi: compose exec -T app-1 php artisan erp:doctor --strict"
    log "[dry-run]  14. Persist APP_IMAGE target secara atomik ke $ENV_FILE"
    log "[dry-run] Rollback non-destruktif: bash scripts/ops/upgrade-onprem.sh --rollback-to \"$PREV_IMAGE\" --env-file \"$ENV_FILE\" --skip-backup"
    log "[dry-run] PERINGATAN: migrasi skema database tidak di-rollback otomatis; lihat scripts/ops/backup-restore-drill.sh."
}

if [ "$DRY_RUN" -eq 1 ]; then
    print_dry_run_plan
    exit 0
fi

trap 'on_error $?' ERR

write_state_file

if [ "$ROLLBACK" -eq 0 ]; then
    log "Memulai upgrade rolling: $PREV_IMAGE -> $TARGET_IMAGE"
else
    log "Memulai rollback rolling: $PREV_IMAGE -> $TARGET_IMAGE"
fi

if [ "$SKIP_BACKUP" -eq 0 ]; then
    log "Menjalankan backup database terenkripsi pra-upgrade..."
    compose exec -T scheduler php artisan backup:run --only-db --no-interaction
    log "Backup database selesai."
else
    log "Backup database pra-upgrade dilewati (--skip-backup)."
fi

CURRENT_STEP="pull"
if [ "$ALLOW_LOCAL" -eq 1 ] && docker image inspect "$TARGET_IMAGE" >/dev/null 2>&1; then
    log "Image target '$TARGET_IMAGE' tersedia lokal; pull dilewati (--allow-local)."
else
    log "Menarik image target '$TARGET_IMAGE'..."
    compose_target pull app-1
fi

CURRENT_STEP="migrate"
if [ "$ROLLBACK" -eq 1 ]; then
    log "Mode rollback: migrasi database dilewati (tidak dijalankan dan tidak di-rollback otomatis)."
    log "PERINGATAN: pastikan skema database kompatibel dengan image '$TARGET_IMAGE'; jika tidak, pulihkan arsip backup terenkripsi (lihat scripts/ops/backup-restore-drill.sh)."
else
    log "Menjalankan migrasi database sekali dari image target..."
    compose_target run --rm --no-deps --entrypoint php app-1 artisan migrate --force --no-interaction
fi

CURRENT_STEP="rolling-recreate"
log "Rolling recreate app-1..."
CONTAINERS_UPDATED=1
compose_target up -d --no-deps --wait --wait-timeout 180 app-1
log "Memverifikasi /up pada app-1..."
if compose exec -T app-1 sh -c 'command -v curl >/dev/null 2>&1'; then
    compose exec -T app-1 curl -sf http://127.0.0.1/up >/dev/null || runtime_fail "Healthcheck /up gagal pada app-1"
else
    compose exec -T app-1 php -r 'exit(@file_get_contents("http://127.0.0.1/up") === false ? 1 : 0);' || runtime_fail "Healthcheck /up (PHP probe) gagal pada app-1"
fi
log "Reload nginx (upstream IP app-1)..."
compose exec -T nginx nginx -s reload

log "Rolling recreate app-2..."
compose_target up -d --no-deps --wait --wait-timeout 180 app-2
log "Memverifikasi /up pada app-2..."
if compose exec -T app-2 sh -c 'command -v curl >/dev/null 2>&1'; then
    compose exec -T app-2 curl -sf http://127.0.0.1/up >/dev/null || runtime_fail "Healthcheck /up gagal pada app-2"
else
    compose exec -T app-2 php -r 'exit(@file_get_contents("http://127.0.0.1/up") === false ? 1 : 0);' || runtime_fail "Healthcheck /up (PHP probe) gagal pada app-2"
fi
log "Reload nginx (upstream IP app-2)..."
compose exec -T nginx nginx -s reload

log "Recreate worker queue dan scheduler..."
compose_target up -d --no-deps --wait --wait-timeout 120 queue scheduler
if [ "$HAS_ASSISTANT" -eq 1 ]; then
    log "Recreate worker assistant-queue..."
    compose_target --profile assistant up -d --no-deps --wait --wait-timeout 120 assistant-queue
else
    log "assistant-queue tidak aktif; dilewati. Bila mode AI assistant 'llm' diaktifkan, jalankan upgrade dengan --with-assistant (atau: docker compose --profile assistant up -d assistant-queue)."
fi

log "Memicu heartbeat antrean dan menunggu worker memprosesnya (maks 30 detik)..."
compose exec -T app-1 php artisan health:queue-check-heartbeat
queue_heartbeat_ok=0
doctor_report=""
for _ in $(seq 1 15); do
    doctor_report="$(compose exec -T app-1 php artisan erp:doctor --json 2>/dev/null || true)"
    if doctor_check_is_ok queue_heartbeat "$doctor_report"; then
        queue_heartbeat_ok=1
        break
    fi
    sleep 2
done
if [ "$queue_heartbeat_ok" -ne 1 ]; then
    runtime_fail "Heartbeat antrean tidak diproses worker dalam 30 detik"
fi
log "Heartbeat antrean aktif."
compose exec -T scheduler php artisan health:schedule-check-heartbeat
log "Heartbeat scheduler diisi."

CURRENT_STEP="doctor"
log "Menjalankan erp:doctor --strict..."
compose exec -T app-1 php artisan erp:doctor --strict || runtime_fail "erp:doctor --strict gagal"

CURRENT_STEP="persist-env"
log "Memperbarui APP_IMAGE di $ENV_FILE secara atomik..."
tmp_env="$(mktemp "${ENV_FILE}.XXXXXX")"
chmod 600 "$tmp_env"
if ! APP_IMAGE_VALUE="$TARGET_IMAGE" awk '
    BEGIN { updated = 0 }
    /^[[:space:]]*APP_IMAGE=/ {
        if (!updated) { print "APP_IMAGE=" ENVIRON["APP_IMAGE_VALUE"]; updated = 1 }
        next
    }
    /^[[:space:]]*#[[:space:]]*APP_IMAGE=/ {
        if (!updated) { print "APP_IMAGE=" ENVIRON["APP_IMAGE_VALUE"]; updated = 1 }
        next
    }
    { print }
    END { if (!updated) print "APP_IMAGE=" ENVIRON["APP_IMAGE_VALUE"] }
' "$ENV_FILE" > "$tmp_env"; then
    rm -f "$tmp_env"
    runtime_fail "Gagal menulis APP_IMAGE ke $ENV_FILE"
fi
mv "$tmp_env" "$ENV_FILE"
chmod 600 "$ENV_FILE"
APP_IMAGE_PERSISTED=1
CURRENT_STEP="done"
log "APP_IMAGE=$TARGET_IMAGE tersimpan di $ENV_FILE."

if [ "$ROLLBACK" -eq 1 ]; then
    log "Selesai: rollback berhasil."
else
    log "Selesai: upgrade berhasil."
fi
log "Ringkasan: $PREV_IMAGE -> $TARGET_IMAGE"
log "erp:doctor --strict: OK"
log "Rollback non-destruktif: bash scripts/ops/upgrade-onprem.sh --rollback-to \"$PREV_IMAGE\" --env-file \"$ENV_FILE\" --skip-backup"
log "PERINGATAN: migrasi skema database tidak di-rollback otomatis; lihat scripts/ops/backup-restore-drill.sh."
