#!/usr/bin/env bash
# Drill backup/restore non-destruktif untuk database MariaDB.
#
# Alur: dump database sumber -> (opsional) enkripsi AES-256-CBC + PBKDF2 ->
# dekripsi -> restore ke database drill terisolasi -> verifikasi paritas jumlah
# tabel dan baris tabel migrations -> bersihkan database drill dan direktori temp
# lewat trap.
#
# Mode:
# - Compose (default): menjalankan mariadb-dump/mariadb di dalam container service
#   MariaDB melalui `docker compose exec`. Password dibaca dari environment container
#   dan hanya diteruskan lewat MYSQL_PWD.
# - TCP langsung (--host atau MYSQL_HOST): memakai klien mariadb di host, mis. untuk
#   GitHub Actions `services: mariadb`. Password hanya lewat env MYSQL_PWD.
#
# Rahasia tidak pernah dicetak dan tidak pernah menjadi argumen CLI.

set -euo pipefail
umask 077

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd -- "$SCRIPT_DIR/../.." && pwd)"

COMPOSE_FILE="${COMPOSE_FILE:-$ROOT_DIR/docker/compose/docker-compose.prod.yml}"
ENV_FILE="${ENV_FILE:-$ROOT_DIR/.env.production}"
SERVICE="${DB_SERVICE:-mariadb}"
DIRECT_HOST="${MYSQL_HOST:-}"
DIRECT_PORT="${MYSQL_PORT:-${DB_PORT:-3306}}"
DB_USER="${DB_USER:-${MYSQL_USER:-root}}"
SOURCE_DB="${DB_DATABASE:-${MYSQL_DATABASE:-}}"
DRILL_DB="${DRILL_DB:-erp_restore_drill}"
ENCRYPT=0

usage() {
    cat <<'EOF'
Usage: scripts/ops/backup-restore-drill.sh [options]

Options:
  --host HOST        Mode TCP langsung ke MariaDB [env: MYSQL_HOST]
  --port PORT        Port MariaDB mode TCP langsung [env: MYSQL_PORT, DB_PORT]
  --compose-file F   File compose untuk mode container
                     [default: docker/compose/docker-compose.prod.yml]
  --env-file F       File env untuk mode container [default: .env.production]
  --service NAME     Nama service MariaDB di compose [default: mariadb]
  --database NAME    Database sumber [env: DB_DATABASE, MYSQL_DATABASE]
  --user USER        User MariaDB [env: MYSQL_USER] (default root).
                     Wajib memiliki hak CREATE/DROP pada DRILL_DB; user
                     aplikasi biasanya tidak punya CREATE DATABASE dan
                     gagal dengan ERROR 1044.
  --drill-db NAME    Database drill terisolasi [env: DRILL_DB]
                     (default erp_restore_drill; wajib berbeda dari database sumber)
  --encrypt          Enkripsi dump sebelum dekripsi/restore (butuh DRILL_ENC_PASS)
  --help             Tampilkan bantuan ini

Tanpa --host/MYSQL_HOST, script memakai mode Compose. Password database hanya
diteruskan melalui variabel lingkungan MYSQL_PWD dan tidak pernah dicetak.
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
        --host)
            [ $# -ge 2 ] || fail "Opsi --host membutuhkan nilai"
            DIRECT_HOST="$2"
            shift 2
            ;;
        --port)
            [ $# -ge 2 ] || fail "Opsi --port membutuhkan nilai"
            DIRECT_PORT="$2"
            shift 2
            ;;
        --compose-file)
            [ $# -ge 2 ] || fail "Opsi --compose-file membutuhkan nilai"
            COMPOSE_FILE="$2"
            shift 2
            ;;
        --env-file)
            [ $# -ge 2 ] || fail "Opsi --env-file membutuhkan nilai"
            ENV_FILE="$2"
            shift 2
            ;;
        --service)
            [ $# -ge 2 ] || fail "Opsi --service membutuhkan nilai"
            SERVICE="$2"
            shift 2
            ;;
        --database)
            [ $# -ge 2 ] || fail "Opsi --database membutuhkan nilai"
            SOURCE_DB="$2"
            shift 2
            ;;
        --user)
            [ $# -ge 2 ] || fail "Opsi --user membutuhkan nilai"
            DB_USER="$2"
            shift 2
            ;;
        --drill-db)
            [ $# -ge 2 ] || fail "Opsi --drill-db membutuhkan nilai"
            DRILL_DB="$2"
            shift 2
            ;;
        --encrypt)
            ENCRYPT=1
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

env_file_value() {
    local file="$1"
    local key="$2"
    local value
    [ -f "$file" ] || return 0
    value="$(grep -E "^[[:space:]]*${key}=" "$file" | tail -n 1 | cut -d= -f2- || true)"
    value="${value%$'\r'}"
    if [ "${#value}" -ge 2 ] && [[ "$value" == \"*\" && "$value" == *\" ]]; then
        value="${value:1:${#value}-2}"
    fi
    if [ "${#value}" -ge 2 ] && [[ "$value" == \'*\' && "$value" == *\' ]]; then
        value="${value:1:${#value}-2}"
    fi
    printf '%s' "$value"
}

if [ -z "$SOURCE_DB" ] && [ -f "$ENV_FILE" ]; then
    SOURCE_DB="$(env_file_value "$ENV_FILE" DB_DATABASE)"
    if [ -z "$SOURCE_DB" ]; then
        SOURCE_DB="$(env_file_value "$ENV_FILE" MYSQL_DATABASE)"
    fi
fi

if [ -n "$DIRECT_HOST" ]; then
    MODE="direct"
else
    MODE="compose"
fi

if [ "$MODE" = "direct" ]; then
    command -v mariadb >/dev/null 2>&1 || fail "Klien mariadb tidak ditemukan untuk mode --host"
    command -v mariadb-dump >/dev/null 2>&1 || fail "mariadb-dump tidak ditemukan untuk mode --host"
else
    command -v docker >/dev/null 2>&1 || fail "docker tidak ditemukan"
    docker compose version >/dev/null 2>&1 || fail "docker compose v2 tidak tersedia"
    [ -f "$COMPOSE_FILE" ] || fail "Compose file tidak ditemukan: $COMPOSE_FILE"
fi

if ! [[ "$DIRECT_PORT" =~ ^[0-9]{1,5}$ ]]; then
    fail "Port MariaDB tidak valid"
fi

if [ -z "$SOURCE_DB" ]; then
    fail "DB_DATABASE wajib diisi (environment atau --database)"
fi

validate_identifier() {
    local name="$1"
    local label="$2"
    if ! [[ "$name" =~ ^[a-zA-Z0-9_]+$ ]]; then
        fail "$label hanya boleh berisi huruf, angka, dan underscore"
    fi
    if [ "${#name}" -gt 64 ]; then
        fail "$label maksimal 64 karakter"
    fi
}

validate_identifier "$SOURCE_DB" "DB_DATABASE"
validate_identifier "$DRILL_DB" "DRILL_DB"

if [ "$DRILL_DB" = "$SOURCE_DB" ]; then
    fail "DRILL_DB harus berbeda dari DB_DATABASE"
fi

case "$DRILL_DB" in
    mysql|information_schema|performance_schema|sys)
        fail "DRILL_DB tidak boleh memakai nama schema sistem"
        ;;
esac

if [ "$ENCRYPT" -eq 1 ]; then
    [ -n "${DRILL_ENC_PASS:-}" ] || fail "--encrypt membutuhkan environment DRILL_ENC_PASS"
    if printf '%s' "$DRILL_ENC_PASS" | grep -qi 'change_me'; then
        fail "DRILL_ENC_PASS masih berisi placeholder CHANGE_ME"
    fi
    export DRILL_ENC_PASS
    command -v openssl >/dev/null 2>&1 || fail "openssl tidak ditemukan"
fi

if [ "$MODE" = "direct" ]; then
    db_password=""
    if [ "$DB_USER" = "root" ]; then
        db_password="${DB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-${MARIADB_ROOT_PASSWORD:-${DB_PASSWORD:-${MYSQL_PASSWORD:-${MYSQL_PWD:-}}}}}}"
        if [ -z "$db_password" ] && [ -f "$ENV_FILE" ]; then
            db_password="$(env_file_value "$ENV_FILE" DB_ROOT_PASSWORD)"
            if [ -z "$db_password" ]; then
                db_password="$(env_file_value "$ENV_FILE" DB_PASSWORD)"
            fi
        fi
    else
        db_password="${DB_PASSWORD:-${MYSQL_PASSWORD:-${MARIADB_PASSWORD:-${MYSQL_PWD:-}}}}"
        if [ -z "$db_password" ] && [ -f "$ENV_FILE" ]; then
            db_password="$(env_file_value "$ENV_FILE" DB_PASSWORD)"
        fi
    fi
    [ -n "$db_password" ] || fail "Password MariaDB tidak tersedia (set DB_ROOT_PASSWORD/DB_PASSWORD atau MYSQL_PWD)"
    export MYSQL_PWD="$db_password"
    unset db_password
fi

compose() {
    local args=(-f "$COMPOSE_FILE")
    if [ -f "$ENV_FILE" ]; then
        args+=(--env-file "$ENV_FILE")
    fi
    docker compose "${args[@]}" "$@"
}

db_shell() {
    compose exec -T "$SERVICE" sh -eu -c '
        db_user="$1"
        shift
        if [ "$db_user" = "root" ]; then
            if [ -z "${MARIADB_ROOT_PASSWORD+x}" ] && [ -z "${MYSQL_ROOT_PASSWORD+x}" ]; then
                echo "Password MariaDB tidak tersedia di environment container" >&2
                exit 1
            fi
            db_password="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-}}"
        else
            if [ -z "${MARIADB_PASSWORD+x}" ] && [ -z "${MYSQL_PASSWORD+x}" ]; then
                echo "Password MariaDB tidak tersedia di environment container" >&2
                exit 1
            fi
            db_password="${MARIADB_PASSWORD:-${MYSQL_PASSWORD:-}}"
        fi
        export MYSQL_PWD="$db_password"
        unset db_password
        exec "$@"
    ' sh "$DB_USER" "$@"
}

sql_scalar() {
    local query="$1"
    if [ "$MODE" = "compose" ]; then
        db_shell mariadb --user="$DB_USER" --batch --skip-column-names --default-character-set=utf8mb4 -e "$query"
    else
        mariadb --protocol=TCP --host="$DIRECT_HOST" --port="$DIRECT_PORT" --user="$DB_USER" \
            --batch --skip-column-names --default-character-set=utf8mb4 -e "$query"
    fi
}

sql_exec() {
    local query="$1"
    if [ "$MODE" = "compose" ]; then
        db_shell mariadb --user="$DB_USER" --default-character-set=utf8mb4 -e "$query"
    else
        mariadb --protocol=TCP --host="$DIRECT_HOST" --port="$DIRECT_PORT" --user="$DB_USER" \
            --default-character-set=utf8mb4 -e "$query"
    fi
}

dump_database() {
    local output="$1"
    if [ "$MODE" = "compose" ]; then
        db_shell mariadb-dump --user="$DB_USER" --single-transaction --routines --triggers \
            --default-character-set=utf8mb4 "$SOURCE_DB" > "$output"
    else
        mariadb-dump --protocol=TCP --host="$DIRECT_HOST" --port="$DIRECT_PORT" --user="$DB_USER" \
            --single-transaction --routines --triggers \
            --default-character-set=utf8mb4 "$SOURCE_DB" > "$output"
    fi
}

restore_database() {
    local input="$1"
    if [ "$MODE" = "compose" ]; then
        db_shell mariadb --user="$DB_USER" --default-character-set=utf8mb4 "$DRILL_DB" < "$input"
    else
        mariadb --protocol=TCP --host="$DIRECT_HOST" --port="$DIRECT_PORT" --user="$DB_USER" \
            --default-character-set=utf8mb4 "$DRILL_DB" < "$input"
    fi
}

hash_file() {
    local file="$1"
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$file" | awk '{print $1}'
    else
        shasum -a 256 "$file" | awk '{print $1}'
    fi
}

TMP_DIR="$(mktemp -d)"
chmod 700 "$TMP_DIR"
DRILL_DB_CREATED=0
CLEANUP_DONE=0

cleanup() {
    if [ "$CLEANUP_DONE" -eq 1 ]; then
        return
    fi
    CLEANUP_DONE=1
    trap - EXIT INT TERM
    set +e
    if [ "$DRILL_DB_CREATED" -eq 1 ]; then
        sql_exec "DROP DATABASE IF EXISTS \`$DRILL_DB\`;" >/dev/null 2>&1
    fi
    rm -rf "$TMP_DIR"
}

on_signal() {
    local exit_code="$1"
    cleanup
    exit "$exit_code"
}

trap cleanup EXIT
trap 'on_signal 130' INT
trap 'on_signal 143' TERM

log "Drill backup/restore: mode=$MODE source_db=$SOURCE_DB drill_db=$DRILL_DB"

DUMP_FILE="$TMP_DIR/dump.sql"
RESTORE_FILE="$DUMP_FILE"

log "Membuat dump database sumber..."
dump_database "$DUMP_FILE"

if [ "$ENCRYPT" -eq 1 ]; then
    log "Mengenkripsi dan mendekripsi dump (AES-256-CBC, PBKDF2 600000 iterasi)..."
    ENC_FILE="$TMP_DIR/dump.sql.enc"
    DECRYPTED_FILE="$TMP_DIR/restore.sql"
    original_hash="$(hash_file "$DUMP_FILE")"
    openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -pass env:DRILL_ENC_PASS -in "$DUMP_FILE" -out "$ENC_FILE"
    rm -f "$DUMP_FILE"
    openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass env:DRILL_ENC_PASS -in "$ENC_FILE" -out "$DECRYPTED_FILE"
    decrypted_hash="$(hash_file "$DECRYPTED_FILE")"
    if [ "$original_hash" != "$decrypted_hash" ]; then
        fail "Verifikasi enkripsi/dekripsi gagal: checksum dump berbeda"
    fi
    rm -f "$ENC_FILE"
    RESTORE_FILE="$DECRYPTED_FILE"
fi

log "Menyiapkan database drill terisolasi..."
sql_exec "DROP DATABASE IF EXISTS \`$DRILL_DB\`; CREATE DATABASE \`$DRILL_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
DRILL_DB_CREATED=1

log "Me-restore dump ke database drill..."
restore_database "$RESTORE_FILE"

source_tables="$(sql_scalar "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$SOURCE_DB' AND table_type = 'BASE TABLE';")"
drill_tables="$(sql_scalar "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$DRILL_DB' AND table_type = 'BASE TABLE';")"
source_migrations="$(sql_scalar "SELECT COUNT(*) FROM \`$SOURCE_DB\`.\`migrations\`;")"
drill_migrations="$(sql_scalar "SELECT COUNT(*) FROM \`$DRILL_DB\`.\`migrations\`;")"

for value in "$source_tables" "$drill_tables" "$source_migrations" "$drill_migrations"; do
    if ! [[ "$value" =~ ^[0-9]+$ ]]; then
        fail "Hasil verifikasi bukan angka yang valid"
    fi
done

if [ "$source_tables" -eq 0 ]; then
    fail "Database sumber tidak memiliki tabel; drill dibatalkan"
fi

if [ "$source_tables" != "$drill_tables" ] || [ "$source_migrations" != "$drill_migrations" ]; then
    fail "Paritas gagal: source tables=$source_tables migrations=$source_migrations; drill tables=$drill_tables migrations=$drill_migrations"
fi

log "Drill lulus: tables=$drill_tables migrations=$drill_migrations (paritas dengan source)."
