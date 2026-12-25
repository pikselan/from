#!/usr/bin/env bash
# ============================================================================
# From — Database Backup & rsync Sync Script (MariaDB 10.11 / MySQL 8 + SQLite)
# - Uses mysqldump with options that minimize import redundancy and avoid
#   binding DEFINER to old DB users.
# - Produces compressed .sql.gz archives (or .db.gz for SQLite fallback).
# - Prunes archives older than BACKUP_RETENTION_DAYS.
# - Syncs backup directory via rsync when BACKUP_RSYNC_TARGET is configured.
# ============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

# Load optional .env without executing arbitrary shell code
if [[ -f "${ROOT_DIR}/.env" ]]; then
  while IFS='=' read -r key val; do
    [[ -z "${key}" || "${key}" =~ ^[[:space:]]*# ]] && continue
    val="${val%\"}"; val="${val#\"}"
    val="${val%\'}"; val="${val#\'}"
    if [[ -z "${!key:-}" ]]; then
      export "${key}=${val}"
    fi
  done < "${ROOT_DIR}/.env"
fi

DB_DRIVER="${DB_DRIVER:-mysql}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-from_analytics}"
DB_USER="${DB_USER:-from_user}"
DB_PASS="${DB_PASS:-}"
DB_SQLITE_PATH="${DB_SQLITE_PATH:-${ROOT_DIR}/storage/app.db}"
BACKUP_DIR="${BACKUP_DIR:-${ROOT_DIR}/storage/backups}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
BACKUP_RSYNC_TARGET="${BACKUP_RSYNC_TARGET:-}"
BACKUP_RSYNC_OPTIONS="${BACKUP_RSYNC_OPTIONS:--az --delete}"

TIMESTAMP="$(date -u +"%Y%m%d_%H%M%S")"
mkdir -p "${BACKUP_DIR}"

if [[ "${DB_DRIVER}" == "sqlite" ]]; then
  SQLITE_FILE="${DB_SQLITE_PATH}"
  [[ "${SQLITE_FILE}" != /* ]] && SQLITE_FILE="${ROOT_DIR}/${SQLITE_FILE}"
  if [[ ! -f "${SQLITE_FILE}" ]]; then
    echo "[ERROR] SQLite database file not found: ${SQLITE_FILE}" >&2
    exit 1
  fi
  OUT_FILE="${BACKUP_DIR}/from_sqlite_${TIMESTAMP}.db.gz"
  if command -v sqlite3 >/dev/null 2>&1; then
    TMP_SNAP="$(mktemp)"
    sqlite3 "${SQLITE_FILE}" "VACUUM INTO '${TMP_SNAP}';"
    gzip -c "${TMP_SNAP}" > "${OUT_FILE}"
    rm -f "${TMP_SNAP}"
  else
    gzip -c "${SQLITE_FILE}" > "${OUT_FILE}"
  fi
  echo "[OK] SQLite backup created: ${OUT_FILE} ($(du -h "${OUT_FILE}" | cut -f1))"
else
  if ! command -v mysqldump >/dev/null 2>&1; then
    echo "[ERROR] mysqldump command not found." >&2
    exit 1
  fi
  OUT_FILE="${BACKUP_DIR}/from_mysql_${DB_NAME}_${TIMESTAMP}.sql.gz"

  # Portable, low-redundancy, idempotent mysqldump flags:
  # --single-transaction: consistent non-blocking InnoDB snapshot
  # --no-tablespaces: avoids PROCESS privilege requirement on shared hosting
  # --skip-comments: cleaner diffs
  # --hex-blob: safe binary/JSON export
  # --default-character-set=utf8mb4: full Unicode compatibility
  # sed strips DEFINER=`user`@`host` so restore works cleanly under any DB user
  MYSQL_PWD="${DB_PASS}" mysqldump \
    --host="${DB_HOST}" \
    --port="${DB_PORT}" \
    --user="${DB_USER}" \
    --single-transaction \
    --quick \
    --no-tablespaces \
    --skip-comments \
    --hex-blob \
    --default-character-set=utf8mb4 \
    --routines \
    --events \
    "${DB_NAME}" \
    | sed -E 's/DEFINER=`[^`]+`@`[^`]+`/DEFINER=CURRENT_USER/g' \
    | gzip -9 > "${OUT_FILE}"

  echo "[OK] MariaDB/MySQL backup created: ${OUT_FILE} ($(du -h "${OUT_FILE}" | cut -f1))"
fi

# Write SHA256 checksum for integrity verification
sha256sum "${OUT_FILE}" > "${OUT_FILE}.sha256" 2>/dev/null || shasum -a 256 "${OUT_FILE}" > "${OUT_FILE}.sha256"

# Rotate old backups beyond retention window
find "${BACKUP_DIR}" -type f \( -name "from_*.gz" -o -name "from_*.sha256" \) -mtime "+${BACKUP_RETENTION_DAYS}" -delete 2>/dev/null || true
echo "[OK] Pruned backups older than ${BACKUP_RETENTION_DAYS} days in ${BACKUP_DIR}"

# Sync to remote backup storage via rsync if configured
if [[ -n "${BACKUP_RSYNC_TARGET}" ]]; then
  if command -v rsync >/dev/null 2>&1; then
    # shellcheck disable=SC2086
    rsync ${BACKUP_RSYNC_OPTIONS} "${BACKUP_DIR}/" "${BACKUP_RSYNC_TARGET}/"
    echo "[OK] Synced backups via rsync to ${BACKUP_RSYNC_TARGET}"
  else
    echo "[WARN] BACKUP_RSYNC_TARGET set but rsync binary not found in PATH." >&2
  fi
else
  echo "[INFO] BACKUP_RSYNC_TARGET not set; backup kept locally in ${BACKUP_DIR}"
fi
