#!/bin/bash
# Автоматическое резервное копирование БД проекта «Дверь».
# Запуск: /volume1/docker/door/scripts/backup-db.sh  (от root, через Планировщик задач DSM)
# Код возврата 0 — копия создана и проверена; иначе 1.
set -o pipefail
. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/door-backup-lib.sh"

PREFIX="${BACKUP_PREFIX:-door_db}"
prepare_backup_dir || { echo "Не удалось подготовить каталог $BACKUP_DIR" >&2; exit 1; }

if [ -d "$BACKUP_DIR/.restore.lock" ] && [ -z "$BACKUP_FROM_RESTORE" ]; then
  die "Выполняется восстановление БД — копирование пропущено"
fi
LOCK="$BACKUP_DIR/.backup.lock"
if ! mkdir "$LOCK" 2>/dev/null; then
  OLD="$(cat "$LOCK/pid" 2>/dev/null)"
  if [ -n "$OLD" ] && kill -0 "$OLD" 2>/dev/null; then die "Копирование уже выполняется (pid $OLD)"; fi
  log WARN "Найдена устаревшая блокировка — удаляю"; rm -rf "$LOCK"; mkdir "$LOCK" || die "Не удалось создать блокировку"
fi
echo $$ > "$LOCK/pid"
TMP=""
cleanup() { rm -rf "$LOCK"; [ -n "$TMP" ] && rm -f "$TMP"; }
trap cleanup EXIT

fail() { log ERROR "$*"; echo "FAIL $(date -u '+%F %T') $*" > "$BACKUP_DIR/last_status"; exit 1; }

preflight
TS="$(date -u '+%Y%m%d_%H%M%S')"
FINAL="$BACKUP_DIR/${PREFIX}_${TS}.sql.gz"
TMP="$FINAL.partial"

log INFO "Начало копирования БД «$DB_NAME» → $(basename "$FINAL")"
db_sh 'exec $DUMP -uroot --single-transaction --quick --skip-lock-tables --routines --triggers --events --hex-blob --default-character-set=utf8mb4 '"$DB_NAME" </dev/null \
  | gzip -c > "$TMP" || fail "mysqldump завершился с ошибкой"

mv "$TMP" "$FINAL" && TMP=""
( cd "$BACKUP_DIR" && sha256sum "$(basename "$FINAL")" > "$(basename "$FINAL").sha256" )

if ! verify_backup "$FINAL"; then
  mv "$FINAL" "$FINAL.BAD"; fail "Созданная копия не прошла проверку (помечена .BAD)"
fi
[ "$(gzip -dc "$FINAL" | grep -c '^CREATE TABLE')" -ge 1 ] || { mv "$FINAL" "$FINAL.BAD"; fail "В дампе нет таблиц (помечена .BAD)"; }

SIZE="$(du -h "$FINAL" | cut -f1)"
log INFO "Копия создана и проверена: $(basename "$FINAL") ($SIZE)"
echo "OK $(date -u '+%F %T') $(basename "$FINAL")" > "$BACKUP_DIR/last_status"

# Ротация — только после успешного создания новой копии
if [ "$PREFIX" = "door_db" ]; then
  TOTAL="$(ls -1 "$BACKUP_DIR"/door_db_*.sql.gz 2>/dev/null | wc -l)"
  if [ "$TOTAL" -gt "$MIN_KEEP" ]; then
    ls -1t "$BACKUP_DIR"/door_db_*.sql.gz | tail -n +"$((MIN_KEEP+1))" | while read -r old; do
      if [ -n "$(find "$old" -mtime +"$RETENTION_DAYS" 2>/dev/null)" ]; then
        rm -f "$old" "$old.sha256" && log INFO "Удалена устаревшая копия: $(basename "$old")"
      fi
    done
  fi
fi
# Копия на сетевой диск (если настроено). Сбой НЕ отменяет уже созданную и проверенную локальную копию:
# код возврата 3 = «локальная копия создана, на сетевой диск не записана».
if [ "$PREFIX" = "door_db" ] && [ "$REMOTE_ENABLED" = 1 ]; then
  remote_run || { log WARN "Локальная копия создана, но копирование на сетевой диск не удалось"; exit 3; }
fi
exit 0
