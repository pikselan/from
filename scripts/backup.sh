#!/usr/bin/env bash
# =====================================================================
# From — Backup DB + sinkronisasi file cadangan via rsync
# Kompatibel cPanel shared hosting (tanpa Docker/daemon).
#
# Pemakaian:
#   cp config/config.sample.php config/config.php   # isi kredensial
#   bash scripts/backup.sh
#
# Opsional (untuk VPS / storage cadangan):
#   export BACKUP_RSYNC_TARGET='user@vps:/home/backup/from/'
#   export BACKUP_RSYNC_KEY='/home/cpaneluser/.ssh/id_ed25519'
# =====================================================================
set -euo pipefail

BASE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CONFIG="$BASE_DIR/config/config.php"
OUT_DIR="${BACKUP_LOCAL_DIR:-$BASE_DIR/storage/backups}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-7}"
STAMP="$(date -u +%Y%m%d-%H%M%S)"
FILE="from-${STAMP}.sql"

if [[ ! -f "$CONFIG" ]]; then
    echo "ERROR: config/config.php belum ada. Salin dari config.sample.php." >&2
    exit 1
fi

read_cfg() {
    php -r '$c=require $argv[1]; echo $c[$argv[2]] ?? "";' "$CONFIG" "$1" 2>/dev/null || true
}

DB_HOST="$(read_cfg db_host)"
DB_PORT="$(read_cfg db_port)"
DB_NAME="$(read_cfg db_name)"
DB_USER="$(read_cfg db_user)"
DB_PASS="$(read_cfg db_pass)"

if [[ -z "$DB_NAME" || "$DB_NAME" == "cpaneluser_from" ]]; then
    echo "ERROR: db_name belum dikonfigurasi di config/config.php." >&2
    exit 1
fi

mkdir -p "$OUT_DIR"
chmod 750 "$OUT_DIR" 2>/dev/null || true

DUMP_OPTS=(
    --host="$DB_HOST"
    --port="${DB_PORT:-3306}"
    --user="$DB_USER"
    --single-transaction
    --quick
    --lock-tables=false
    --no-tablespaces
    --hex-blob
    --add-drop-table
    --create-options
    --set-charset
    --default-character-set=utf8mb4
    --skip-triggers
    --skip-routines
    --skip-events
)
# mysqldump MariaDB mendukung --skip-definer; MySQL 8 tidak selalu.
# Karena tidak ada view/routine/trigger, dump tidak memuat DEFINER sama sekali.
if mysqldump --help 2>/dev/null | grep -q -- '--skip-definer'; then
    DUMP_OPTS+=(--skip-definer)
fi

export MYSQL_PWD="$DB_PASS"
TMP_SQL="$OUT_DIR/$FILE.tmp"
cleanup() { rm -f "$TMP_SQL"; }
trap cleanup EXIT

mysqldump "${DUMP_OPTS[@]}" "$DB_NAME" > "$TMP_SQL"
# Idempoten saat import ulang: pastikan tidak ada DEFINER yang mengikat user lama.
sed -E 's/DEFINER=`[^`]*`@`[^`]*`//g' "$TMP_SQL" > "$OUT_DIR/$FILE"
rm -f "$TMP_SQL"
trap - EXIT
gzip -f -9 "$OUT_DIR/$FILE"
ARCHIVE="$OUT_DIR/$FILE.gz"
chmod 640 "$ARCHIVE"

echo "Backup selesai: $ARCHIVE ($(du -h "$ARCHIVE" | cut -f1))"

# Rotasi lokal hemat inode
find "$OUT_DIR" -maxdepth 1 -type f -name 'from-*.sql.gz' -mtime "+${RETENTION_DAYS}" -delete

# Sinkronisasi ke VPS / penyimpanan cadangan
if [[ -n "${BACKUP_RSYNC_TARGET:-}" ]] && command -v rsync >/dev/null 2>&1; then
    RSYNC_OPTS=(-az --partial --safe-links)
    if [[ -n "${BACKUP_RSYNC_KEY:-}" ]]; then
        RSYNC_OPTS+=(-e "ssh -i $BACKUP_RSYNC_KEY -o StrictHostKeyChecking=accept-new")
    fi
    rsync "${RSYNC_OPTS[@]}" "$ARCHIVE" "$BACKUP_RSYNC_TARGET"
    echo "Rsync selesai -> $BACKUP_RSYNC_TARGET"
fi
