#!/usr/bin/env bash
# Encrypted Consistent MySQL / TiDB Backup Template (RPO <= 24h Daily Snapshot)
# Do NOT schedule against production without explicit operator provisioning & verified off-site B2 backup bucket.
set -euo pipefail

: "${DB_HOST:?Set DB_HOST}"
: "${DB_PORT:=3306}"
: "${DB_DATABASE:?Set DB_DATABASE}"
: "${DB_USERNAME:?Set DB_USERNAME}"
: "${DB_PASSWORD:?Set DB_PASSWORD}"
: "${BACKUP_AGE_PUBLIC_KEY:?Set age X25519 public key (never store private decryption key on server)}"

BACKUP_BASE="${BACKUP_BASE:-/var/backups/vertix-erp/db}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-7}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_DIR="${BACKUP_BASE}/${STAMP}"
DUMP_GZ="${BACKUP_DIR}/${DB_DATABASE}_${STAMP}.sql.gz"
ENCRYPTED_FILE="${DUMP_GZ}.age"
MANIFEST="${BACKUP_DIR}/backup.sha256"

mkdir -p "${BACKUP_BASE}"
chmod 700 "${BACKUP_BASE}"

if command -v flock >/dev/null 2>&1; then
    exec 9>"${BACKUP_BASE}/.backup.lock"
    if ! flock -n 9; then
        echo "Another backup run holds ${BACKUP_BASE}/.backup.lock; aborting." >&2
        exit 1
    fi
fi

MY_CNF="$(mktemp)"
chmod 600 "${MY_CNF}"

on_exit() {
    local rc=$?
    rm -f "${MY_CNF}" "${DUMP_GZ}"
    if [[ "${rc}" -ne 0 ]] && [[ -n "${BACKUP_ALERT_WEBHOOK_URL:-}" ]]; then
        curl -fsS -X POST -H 'Content-Type: application/json' \
            -d "{\"status\":\"error\",\"database\":\"${DB_DATABASE}\",\"timestamp\":\"${STAMP}\"}" \
            "${BACKUP_ALERT_WEBHOOK_URL}" >/dev/null 2>&1 || true
    fi
    exit "${rc}"
}
trap on_exit EXIT

mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_DIR}"

cat > "${MY_CNF}" <<EOF
[client]
host=${DB_HOST}
port=${DB_PORT}
user=${DB_USERNAME}
password=${DB_PASSWORD}
EOF

MYSQLDUMP_ARGS=(
    "--defaults-extra-file=${MY_CNF}"
    "--single-transaction"
    "--routines"
    "--triggers"
    "--hex-blob"
    "--set-gtid-purged=OFF"
)

if [[ -n "${MYSQL_ATTR_SSL_CA:-}" ]]; then
    MYSQLDUMP_ARGS+=("--ssl-ca=${MYSQL_ATTR_SSL_CA}")
fi

mysqldump "${MYSQLDUMP_ARGS[@]}" "${DB_DATABASE}" | gzip -9 > "${DUMP_GZ}"
gzip -t "${DUMP_GZ}"

age -r "${BACKUP_AGE_PUBLIC_KEY}" -o "${ENCRYPTED_FILE}" "${DUMP_GZ}"
rm -f "${DUMP_GZ}"

(cd "${BACKUP_DIR}" && sha256sum "$(basename "${ENCRYPTED_FILE}")" > "$(basename "${MANIFEST}")")

if [[ -n "${BACKUP_REMOTE_URI:-}" ]]; then
    echo "Syncing encrypted backup artifact to configured remote store..."
    aws s3 cp "${ENCRYPTED_FILE}" "${BACKUP_REMOTE_URI}/db/${STAMP}/" --only-show-errors
    aws s3 cp "${MANIFEST}" "${BACKUP_REMOTE_URI}/db/${STAMP}/" --only-show-errors
fi

if [[ "${BACKUP_RETENTION_DAYS}" =~ ^[0-9]+$ ]] && [[ "${BACKUP_RETENTION_DAYS}" -gt 0 ]]; then
    find "${BACKUP_BASE}" -mindepth 1 -maxdepth 1 -type d -name '20??????T??????Z' \
        ! -name "${STAMP}" -mtime +"${BACKUP_RETENTION_DAYS}" -exec rm -rf {} +
fi

echo "Backup completed cleanly: ${ENCRYPTED_FILE}"
