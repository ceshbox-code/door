#!/bin/bash
# Восстановление БД проекта «Дверь» из резервной копии.
#   restore-db.sh --list                 — список копий
#   restore-db.sh latest --test          — ПРОВЕРКА восстановления в отдельную тестовую БД (боевая БД не затрагивается)
#   restore-db.sh <файл|latest>          — восстановление боевой БД (с подтверждением)
#   ключи: --yes (без вопроса), --keep (не удалять тестовую БД при --test)
set -o pipefail
. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/door-backup-lib.sh"

TEST=0; YES=0; KEEP=0; SRC=""
for a in "$@"; do case "$a" in
  --list) ls -lht "$BACKUP_DIR"/*.sql.gz 2>/dev/null || echo "Копий нет в $BACKUP_DIR"; [ -f "$BACKUP_DIR/last_status" ] && echo "Последний статус: $(cat "$BACKUP_DIR/last_status")"; exit 0;;
  --test) TEST=1;; --yes) YES=1;; --keep) KEEP=1;; -*) die "Неизвестный ключ $a";; *) SRC="$a";; esac; done
[ -n "$SRC" ] || { sed -n '2,7p' "$0"; exit 1; }
if [ "$SRC" = "latest" ]; then SRC="$(ls -1t "$BACKUP_DIR"/door_db_*.sql.gz 2>/dev/null | head -n1)"; fi
[ -f "$SRC" ] || { [ -f "$BACKUP_DIR/$SRC" ] && SRC="$BACKUP_DIR/$SRC"; }
[ -f "$SRC" ] || die "Файл копии не найден"

preflight
verify_backup "$SRC" || die "Копия не прошла проверку целостности — восстановление отменено"
EXPECTED="$(gzip -dc "$SRC" | grep -c '^CREATE TABLE')"
KEYS="users doors work_types work_records photos payments payment_allocations"

count_tables() { sql "SELECT COUNT(*) FROM information_schema.TABLES WHERE table_schema='$1' AND table_type='BASE TABLE'"; }
import_into()  { gzip -dc "$1" | db_sh 'exec $CLI -uroot --default-character-set=utf8mb4 '"$2"; }

# ---------------- ТЕСТОВОЕ ВОССТАНОВЛЕНИЕ ----------------
if [ "$TEST" = 1 ]; then
  TDB="door_restore_test"
  log INFO "ТЕСТ: восстановление $(basename "$SRC") в БД $TDB"
  sql "DROP DATABASE IF EXISTS \`$TDB\`; CREATE DATABASE \`$TDB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" >/dev/null || die "Не создана тестовая БД"
  [ "$KEEP" = 1 ] || trap 'sql "DROP DATABASE IF EXISTS \`$TDB\`" >/dev/null 2>&1' EXIT
  import_into "$SRC" "$TDB" || die "ТЕСТ ПРОВАЛЕН: ошибка импорта"
  GOT="$(count_tables "$TDB")"
  [ "$GOT" = "$EXPECTED" ] || die "ТЕСТ ПРОВАЛЕН: таблиц в дампе $EXPECTED, восстановлено $GOT"
  echo "Таблица                    боевая БД    из копии"
  for t in $KEYS; do
    if [ "$(sql "SELECT COUNT(*) FROM information_schema.TABLES WHERE table_schema='$TDB' AND table_name='$t'")" = 1 ]; then
      R="$(sql "SELECT COUNT(*) FROM \`$TDB\`.\`$t\`")"
      P="$(sql "SELECT COUNT(*) FROM \`$DB_NAME\`.\`$t\`" 2>/dev/null || echo '-')"
      printf '%-26s %-12s %s\n' "$t" "$P" "$R"
    fi
  done
  log INFO "ТЕСТ УСПЕШЕН: восстановлено таблиц: $GOT. (Расхождение строк с боевой БД нормально, если данные менялись после копии.)"
  echo "OK $(date -u '+%F %T') $(basename "$SRC")" > "$BACKUP_DIR/last_restore_test"
  exit 0
fi

# ---------------- БОЕВОЕ ВОССТАНОВЛЕНИЕ ----------------
echo "ВНИМАНИЕ: БД «$DB_NAME» будет ПОЛНОСТЬЮ заменена содержимым копии:"
echo "  $(basename "$SRC")"
echo "Все данные, внесённые после создания копии, будут потеряны (перед заменой делается страховочная копия)."
if [ "$YES" != 1 ]; then
  read -r -p "Для подтверждения введите имя БД ($DB_NAME): " ANS
  [ "$ANS" = "$DB_NAME" ] || die "Подтверждение не получено — восстановление отменено"
fi

mkdir -p "$BACKUP_DIR"; mkdir "$BACKUP_DIR/.restore.lock" 2>/dev/null || die "Восстановление уже выполняется"
APP_WAS_RUNNING=0
cleanup() {
  rmdir "$BACKUP_DIR/.restore.lock" 2>/dev/null
  if [ "$APP_WAS_RUNNING" = 1 ]; then docker start "$APP_CONTAINER" >/dev/null 2>&1 && log INFO "Приложение $APP_CONTAINER запущено"; fi
}
trap cleanup EXIT

log INFO "Страховочная копия перед восстановлением"
BACKUP_FROM_RESTORE=1 BACKUP_PREFIX=door_pre_restore "$SCRIPT_DIR/backup-db.sh" \
  || die "Страховочная копия не создана — восстановление отменено, БД не тронута"
SAFE="$(ls -1t "$BACKUP_DIR"/door_pre_restore_*.sql.gz | head -n1)"

if [ "$(docker inspect -f '{{.State.Running}}' "$APP_CONTAINER" 2>/dev/null)" = "true" ]; then
  log INFO "Остановка $APP_CONTAINER"; docker stop "$APP_CONTAINER" >/dev/null && APP_WAS_RUNNING=1 || die "Не удалось остановить приложение"
fi

CS="$(sql "SELECT DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DB_NAME'")"
CHARSET="$(echo "$CS" | cut -f1)"; COLL="$(echo "$CS" | cut -f2)"
CHARSET="${CHARSET:-utf8mb4}"; COLL="${COLL:-utf8mb4_unicode_ci}"

do_restore() { # do_restore file
  sql "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET $CHARSET COLLATE $COLL" >/dev/null || return 1
  import_into "$1" "$DB_NAME" || return 1
  [ "$(count_tables "$DB_NAME")" = "$(gzip -dc "$1" | grep -c '^CREATE TABLE')" ]
}

log INFO "Восстановление БД «$DB_NAME» из $(basename "$SRC")"
if do_restore "$SRC"; then
  log INFO "ВОССТАНОВЛЕНИЕ УСПЕШНО: таблиц $(count_tables "$DB_NAME"). Страховочная копия: $(basename "$SAFE")"
  echo "OK $(date -u '+%F %T') $(basename "$SRC")" > "$BACKUP_DIR/last_restore"
  exit 0
fi

log ERROR "Восстановление не удалось — откат из страховочной копии $(basename "$SAFE")"
if do_restore "$SAFE"; then log WARN "Откат выполнен: БД возвращена в состояние до восстановления"
else log ERROR "ОТКАТ НЕ УДАЛСЯ. Выполните вручную: $0 $SAFE"; fi
exit 1
