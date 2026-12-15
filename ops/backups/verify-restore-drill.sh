#!/usr/bin/env bash
# Isolated Backup Decryption, Checksum Verification & Restore Drill Template
# Targets a disposable restore schema ONLY (never target production database).
set -euo pipefail

: "${BACKUP_DIR:?Set BACKUP_DIR containing .sql.gz.age and backup.sha256}"
: "${AGE_IDENTITY_FILE:?Set offline private age key path}"
: "${RESTORE_DB_HOST:=127.0.0.1}"
: "${RESTORE_DB_PORT:=3306}"
: "${RESTORE_DB_NAME:?Set isolated RESTORE_DB_NAME (e.g. saas_erp_restore_drill)}"
: "${RESTORE_DB_USER:?Set RESTORE_DB_USER}"
: "${RESTORE_DB_PASSWORD:?Set RESTORE_DB_PASSWORD}"

if [[ "${RESTORE_DB_NAME}" == "saas_erp" ]] || [[ "${RESTORE_DB_NAME}" == "test" ]]; then
    echo "REFUSED: Restore drill must never target '${RESTORE_DB_NAME}'." >&2
    exit 1
fi

TMP_DIR="$(mktemp -d)"
MY_CNF="$(mktemp)"
chmod 600 "${MY_CNF}"
trap 'rm -rf "${TMP_DIR}" "${MY_CNF}"' EXIT

cat > "${MY_CNF}" <<EOF
[client]
host=${RESTORE_DB_HOST}
port=${RESTORE_DB_PORT}
user=${RESTORE_DB_USER}
password=${RESTORE_DB_PASSWORD}
EOF

(cd "${BACKUP_DIR}" && sha256sum -c backup.sha256)

ENC_FILE="$(find "${BACKUP_DIR}" -maxdepth 1 -name '*.sql.gz.age' | head -n 1)"
if [[ -z "${ENC_FILE}" ]]; then
    echo "No encrypted backup archive found in ${BACKUP_DIR}." >&2
    exit 1
fi

DEC_GZ="${TMP_DIR}/restore.sql.gz"
age -d -i "${AGE_IDENTITY_FILE}" -o "${DEC_GZ}" "${ENC_FILE}"
gzip -t "${DEC_GZ}"

START_TS="$(date +%s)"
mysql --defaults-extra-file="${MY_CNF}" -e "DROP DATABASE IF EXISTS \`${RESTORE_DB_NAME}\`; CREATE DATABASE \`${RESTORE_DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
zcat "${DEC_GZ}" | mysql --defaults-extra-file="${MY_CNF}" "${RESTORE_DB_NAME}"
END_TS="$(date +%s)"

TABLE_COUNT="$(mysql --defaults-extra-file="${MY_CNF}" -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${RESTORE_DB_NAME}';")"
MIGRATION_COUNT="$(mysql --defaults-extra-file="${MY_CNF}" -Nse "SELECT COUNT(*) FROM \`${RESTORE_DB_NAME}\`.migrations;")"

echo "Restore drill verified in $((END_TS - START_TS))s: tables=${TABLE_COUNT}, migrations=${MIGRATION_COUNT}"
