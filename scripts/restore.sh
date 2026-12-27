#!/usr/bin/env bash
# ============================================================================
# From — Safe Idempotent Database Restore Helper (MariaDB 10.11 / MySQL 8)
# Strips DEFINER bindings and imports compressed .sql.gz dump safely.
# Usage: ./scripts/restore.sh storage/backups/from_mysql_from_analytics_YYYYMMDD_HHMMSS.sql.gz
# ============================================================================
set -euo pipefail

if [[ $# -lt 1 ]]; then
  echo "Usage: $0 <backup.sql.gz>" >&2
  exit 1
fi

BACKUP_FILE="$1"
if [[ ! -f "${BACKUP_FILE}" ]]; then
  echo "[ERROR] Backup file not found: ${BACKUP_FILE}" >&2
  exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-from_analytics}"
DB_USER="${DB_USER:-from_user}"
DB_PASS="${DB_PASS:-}"

echo "[INFO] Restoring ${BACKUP_FILE} into ${DB_USER}@${DB_HOST}:${DB_PORT}/${DB_NAME}..."
gunzip -c "${BACKUP_FILE}" \
  | sed -E 's/DEFINER=`[^`]+`@`[^`]+`/DEFINER=CURRENT_USER/g' \
  | MYSQL_PWD="${DB_PASS}" mysql --host="${DB_HOST}" --port="${DB_PORT}" --user="${DB_USER}" --default-character-set=utf8mb4 "${DB_NAME}"

echo "[OK] Restore completed cleanly."
