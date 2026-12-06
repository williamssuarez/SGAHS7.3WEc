#!/bin/sh
set -e

LATEST=$(ls -t /backups/*.sql 2>/dev/null | head -n 1 || true)
if [ -n "$LATEST" ]; then
    echo "[SGAHS] Restaurando respaldo inicial: $LATEST"
    sed -e '/^\\restrict /d' -e '/^\\unrestrict /d' -e '/^SET transaction_timeout =/d' "$LATEST" \
        | psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"
else
    echo "[SGAHS] Sin respaldos .sql en /backups; la BD iniciara vacia hasta ejecutar migraciones."
fi
