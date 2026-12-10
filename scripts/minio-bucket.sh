#!/usr/bin/env bash
# minio-bucket.sh — Pastikan bucket MinIO dev ada dengan kebijakan akses yang benar.
#
# Idempoten: aman dijalankan berulang (setup awal maupun setup ulang / server yang
# sudah berjalan). Dipakai oleh project_setup.sh dan setup-env.sh.
#
# Mode:
#  - Legacy (default): satu bucket (`local`) yang bisa diunduh publik. Dipakai bila
#    AWS_PUBLIC_BUCKET tidak disetel atau sama dengan bucket privat (kompatibel CI/E2E).
#  - Terisolasi (T5D-PR3, #1200): AWS_PUBLIC_BUCKET berbeda dari bucket privat.
#    Bucket privat diset `none` (tanpa anonymous download); bucket publik `download`.
#
# Kredensial dibaca dari container MinIO (MINIO_ROOT_USER/PASSWORD di
# docker-compose.yml) — nilai tidak pernah dicetak.
#
# Usage: bash scripts/minio-bucket.sh [bucket-privat] [bucket-publik]
#   Default bucket privat: $AWS_PRIVATE_BUCKET | $AWS_BUCKET | .env | local
#   Default bucket publik: $AWS_PUBLIC_BUCKET | .env | (kosong = mode legacy)

set -uo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

SAIL="./vendor/bin/sail"

# Baca nilai non-rahasia (nama bucket) dari .env tanpa mencetak isi berkas.
env_value() {
    [ -f .env ] || return 0
    grep -E "^$1=" .env | tail -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'" || true
}

PRIVATE_BUCKET="${1:-${AWS_PRIVATE_BUCKET:-${AWS_BUCKET:-}}}"
[ -n "$PRIVATE_BUCKET" ] || PRIVATE_BUCKET="$(env_value AWS_PRIVATE_BUCKET)"
[ -n "$PRIVATE_BUCKET" ] || PRIVATE_BUCKET="$(env_value AWS_BUCKET)"
PRIVATE_BUCKET="${PRIVATE_BUCKET:-local}"

PUBLIC_BUCKET="${2:-${AWS_PUBLIC_BUCKET:-}}"
[ -n "$PUBLIC_BUCKET" ] || PUBLIC_BUCKET="$(env_value AWS_PUBLIC_BUCKET)"

ISOLATED=0
if [ -n "$PUBLIC_BUCKET" ] && [ "$PUBLIC_BUCKET" != "$PRIVATE_BUCKET" ]; then
    ISOLATED=1
fi

if [ ! -x "$SAIL" ]; then
    echo "✗ $SAIL tidak ditemukan / tidak executable." >&2
    exit 1
fi

# Alias memakai kredensial dev di dalam container (tidak dicetak).
# `mc alias set` ulang bersifat idempoten (menimpa alias yang sama).
if ! "$SAIL" exec -T minio sh -c \
    'mc alias set myminio http://localhost:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null 2>&1'; then
    echo "✗ Gagal set alias MinIO (container minio belum berjalan? jalankan: ./vendor/bin/sail up -d --wait)." >&2
    exit 1
fi

# mc mb -p: tidak gagal bila bucket sudah ada.
ensure_bucket() {
    if ! "$SAIL" exec -T minio mc mb -p "myminio/$1" >/dev/null 2>&1; then
        echo "✗ Gagal membuat/memastikan bucket '$1'." >&2
        exit 1
    fi
}

ensure_bucket "$PRIVATE_BUCKET"

if [ "$ISOLATED" -eq 1 ]; then
    ensure_bucket "$PUBLIC_BUCKET"

    # Bucket privat WAJIB tanpa anonymous access; gagal menutup = gagal setup.
    if ! "$SAIL" exec -T minio mc anonymous set none "myminio/${PRIVATE_BUCKET}" >/dev/null 2>&1; then
        echo "✗ Gagal menutup anonymous access pada bucket privat '${PRIVATE_BUCKET}'." >&2
        exit 1
    fi
    if ! "$SAIL" exec -T minio mc anonymous set download "myminio/${PUBLIC_BUCKET}" >/dev/null 2>&1; then
        echo "✗ Gagal membuka unduh publik pada bucket publik '${PUBLIC_BUCKET}'." >&2
        exit 1
    fi

    echo "✅ Bucket privat '${PRIVATE_BUCKET}' (tanpa anonymous) dan publik '${PUBLIC_BUCKET}' siap (idempoten)."
else
    "$SAIL" exec -T minio mc anonymous set download "myminio/${PRIVATE_BUCKET}" >/dev/null 2>&1 || true

    echo "✅ Bucket '${PRIVATE_BUCKET}' siap (idempoten, mode satu bucket)."
fi
