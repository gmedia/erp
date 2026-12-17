#!/usr/bin/env bash
# pull-sail-image.sh — pull image CI Sail dari daftar kandidat berurutan.
#
# Urutan kandidat (sama seperti sebelumnya):
#   1. ghcr.io/<repo>/ci-sail:sha-<7 char SHA>   (hanya ada bila path Docker berubah)
#   2. $CI_SAIL_IMAGE                            (ci-sail:8.4)
#   3. ghcr.io/<repo>/ci-sail:<branch>
#   4. ghcr.io/<repo>/ci-sail:latest
#
# Perilaku:
#   - Probe `docker manifest inspect` sekali per kandidat. Bila registry menjawab
#     "manifest unknown" / "not found", kandidat langsung dilewati tanpa retry.
#   - Error lain (jaringan, timeout, rate limit) di-retry sampai PULL_RETRIES kali.
#     Setelah itu tetap dicoba `docker pull` (dengan retry sendiri) sebelum pindah.
#   - Pull yang gagal juga di-retry hanya untuk kegagalan sementara.
#   - Bila semua kandidat gagal: exit 1 (job tetap gagal).
#   - Setelah sail-8.4/app siap, service image Docker Hub dari docker-compose.yml
#     di-pre-pull lewat mirror.gcr.io lalu di-tag ke nama asli (non-fatal).
#
# Env wajib : GITHUB_REPOSITORY, GITHUB_SHA
# Env opsional: CI_SAIL_IMAGE, GITHUB_BASE_REF, GITHUB_REF_NAME
# Tuning    : PULL_RETRIES (3), PULL_RETRY_DELAY (10 s), PULL_TIMEOUT (60 s)
#             SERVICE_IMAGE_MIRROR (mirror.gcr.io), SKIP_SERVICE_MIRRORS (0/1),
#             COMPOSE_FILE (docker-compose.yml)
# Hasil     : image terpilih di-tag sebagai sail-8.4/app
set -uo pipefail

retries="${PULL_RETRIES:-3}"
retry_delay="${PULL_RETRY_DELAY:-10}"
pull_timeout="${PULL_TIMEOUT:-60}"
missing_pattern='manifest unknown|not found|no such manifest|404'
service_mirror="${SERVICE_IMAGE_MIRROR:-mirror.gcr.io}"
compose_file="${COMPOSE_FILE:-docker-compose.yml}"
skip_service_mirrors="${SKIP_SERVICE_MIRRORS:-0}"
default_service_images=(
  "mariadb:11.4"
  "valkey/valkey:alpine"
  "pgsty/minio:RELEASE.2026-08-04T00-00-00Z"
)

repo="${GITHUB_REPOSITORY:?GITHUB_REPOSITORY wajib diset}"
sha="${GITHUB_SHA:?GITHUB_SHA wajib diset}"
branch_tag="${GITHUB_BASE_REF:-${GITHUB_REF_NAME:-}}"
branch_tag=$(printf '%s' "$branch_tag" | tr -cd '[:alnum:]._-')

candidates=(
  "ghcr.io/${repo}/ci-sail:sha-${sha::7}"
  "${CI_SAIL_IMAGE:-}"
  "ghcr.io/${repo}/ci-sail:${branch_tag}"
  "ghcr.io/${repo}/ci-sail:latest"
)

# Mengembalikan 0 bila image ada, 1 bila registry menyatakan tidak ada,
# 2 bila error lain yang masih mungkin sementara.
probe_image() {
  local image="$1" attempt out
  for ((attempt = 1; attempt <= retries; attempt++)); do
    if out=$(timeout "${pull_timeout}s" docker manifest inspect "$image" 2>&1); then
      return 0
    fi
    if grep -qiE "$missing_pattern" <<<"$out"; then
      return 1
    fi
    if ((attempt < retries)); then
      echo "Probe ${image} gagal (${attempt}/${retries}), coba lagi dalam ${retry_delay}s..."
      sleep "$retry_delay"
    fi
  done
  return 2
}

pull_image() {
  local image="$1" attempt
  for ((attempt = 1; attempt <= retries; attempt++)); do
    if timeout "${pull_timeout}s" docker pull "$image"; then
      return 0
    fi
    if ((attempt < retries)); then
      echo "Pull ${image} gagal (${attempt}/${retries}), coba lagi dalam ${retry_delay}s..."
      sleep "$retry_delay"
    fi
  done
  return 1
}

load_service_images() {
  local image
  if [ -f "$compose_file" ]; then
    while IFS= read -r image; do
      [ -n "$image" ] && printf '%s\n' "$image"
    done < <(awk -v q="'" '
      /^[[:space:]]*image:[[:space:]]*/ {
        line = $0
        sub(/^[[:space:]]*image:[[:space:]]*/, "", line)
        sub(/[[:space:]]+$/, "", line)
        sub(/[[:space:]]+#.*$/, "", line)
        gsub(q, "", line)
        if (line != "" && line !~ /^sail-/) print line
      }
    ' "$compose_file")
  else
    printf '%s\n' "${default_service_images[@]}"
  fi
}

prepull_service_images() {
  if [ "$skip_service_mirrors" = "1" ]; then
    echo "SKIP_SERVICE_MIRRORS=1; lewati pre-pull service image dari mirror."
    return 0
  fi

  local image host mirror_ref
  while IFS= read -r image; do
    [ -n "$image" ] || continue
    case "$image" in
      sail-*) continue ;;
    esac
    if [[ "$image" == */* ]]; then
      host="${image%%/*}"
      if [[ "$host" == *.* || "$host" == *:* ]]; then
        echo "Service image ${image} bukan dari Docker Hub, lewati mirror."
        continue
      fi
    fi
    if docker image inspect "$image" >/dev/null 2>&1; then
      echo "Service image ${image} sudah ada secara lokal, lewati mirror."
      continue
    fi
    if [[ "$image" == */* ]]; then
      mirror_ref="${service_mirror}/${image}"
    else
      mirror_ref="${service_mirror}/library/${image}"
    fi
    echo "Pre-pull service image ${image} dari ${mirror_ref}..."
    if pull_image "$mirror_ref"; then
      if docker tag "$mirror_ref" "$image"; then
        echo "Service image ${image} ditandai dari mirror."
      else
        echo "::warning::Gagal menandai ${mirror_ref} sebagai ${image}; lanjut tanpa mirror."
      fi
    else
      echo "::warning::Gagal pre-pull ${mirror_ref}; ${image} akan memakai fallback registry default saat sail up."
    fi
  done < <(load_service_images)
}

for image in "${candidates[@]}"; do
  if [ -z "$image" ]; then
    continue
  fi

  probe_image "$image"
  case $? in
    1)
      echo "CI Sail image ${image} tidak ada di registry, lewati."
      continue
      ;;
    2)
      echo "Probe ${image} tidak konklusif; tetap mencoba pull."
      ;;
  esac

  if pull_image "$image"; then
    docker tag "$image" sail-8.4/app
    prepull_service_images
    exit 0
  fi
  echo "CI Sail image ${image} gagal di-pull, lanjut ke kandidat berikutnya."
done

echo "::error::Unable to pull any CI Sail image candidate after retries."
exit 1
