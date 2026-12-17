#!/bin/bash
# Восстановление БД проекта «Дверь» из резервной копии.
#   restore-db.sh --list                 — список копий
#   restore-db.sh latest --test          — ПРОВЕРКА восстановления в отдельную тестовую БД (боевая БД не затрагивается)
#   restore-db.sh <файл|latest>          — восстановление боевой БД (с подтверждением)
#   restore-db.sh remote:latest          — взять копию с сетевого диска (если локальных нет) и восстановить
#   ключи: --yes (без вопроса), --keep (не удалять тестовую БД при --test)
set -o pipefail
. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/door-backup-lib.sh"

TEST=0; YES=0; KEEP=0; SRC=""
for a in "$@"; do case "$a" in
  --list) ls -lht "$BACKUP_DIR"/*.sql.gz 2>/dev/null || echo "Копий нет в $BACKUP_DIR"; [ -f "$BACKUP_DIR/last_status" ] && echo "Последний статус: $(cat "$BACKUP_DIR/last_status")"; exit 0;;
  --test) TEST=1;; --yes) YES=1;; --keep) KEEP=1;; -*) die "Неизвестный ключ $a";; *) SRC="$a";; esac; done
[ -n "$SRC" ] || { sed -n '2,7p' "$0"; exit 1; }
if [[ "$SRC" == remote:* ]]; then          # restore-db.sh remote:latest | remote:door_db_....sql.gz — взять копию с сетевого диска
  [ "$REMOTE_ENABLED" = 1 ] || die "Сетевой диск не настроен (setup-remote.sh)"
  remote_mount || { remote_unmount; die "Сетевой диск недоступен"; }
  want="${SRC#remote:}"
  if [ "$want" = latest ]; then rf="$(ls -1t "$REMOTE_ROOT"/door_db_*.sql.gz 2>/dev/null | head -n1)"; else rf="$REMOTE_ROOT/$(basename "$want")"; fi
  [ -n "$rf" ] && [ -f "$rf" ] || { remote_unmount; die "На сетевом диске нет такой копии"; }
  mkdir -p "$BACKUP_DIR"; cp -n "$rf" "$BACKUP_DIR/"; [ -f "$rf.sha256" ] && cp -n "$rf.sha256" "$BACKUP_DIR/"
  remote_unmount; SRC="$BACKUP_DIR/$(basename "$rf")"; log INFO "Копия получена с сетевого диска: $(basename "$rf")"
fi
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
  echo "Проверка восстановления: разворачиваю копию $(basename "$SRC") во временную базу $TDB. Рабочая база не затрагивается; временная база будет удалена." >&2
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
if [ -t 2 ]; then B=$'\033[1m'; G=$'\033[32m'; Y=$'\033[33m'; R=$'\033[31m'; D=$'\033[2m'; N=$'\033[0m'; else B=""; G=""; Y=""; R=""; D=""; N=""; fi
RN=0; RT=4
rstep() { RN=$((RN+1)); { printf '\n%s━━━ Шаг %s из %s. %s%s\n  %s%s%s\n' "$B" "$RN" "$RT" "$1" "$N" "$D" "$2" "$N"; } >&2; echo "$(date -u '+%Y-%m-%d %H:%M:%S') UTC [INFO] Шаг $RN из $RT: $1" >> "$LOG_FILE"; }
SRC_DATE="$(basename "$SRC" | sed -n 's/^door_[a-z_]*_\([0-9]\{4\}\)\([0-9][0-9]\)\([0-9][0-9]\)_\([0-9][0-9]\)\([0-9][0-9]\)\([0-9][0-9]\)\.sql\.gz$/\3.\2.\1 \4:\5:\6 UTC/p')"
{ printf '\n%s╔══════════════════════════════════════════════════════════════╗\n' "$B"
  printf '║  ВОССТАНОВЛЕНИЕ БАЗЫ ДАННЫХ ИЗ РЕЗЕРВНОЙ КОПИИ               ║\n'
  printf '╚══════════════════════════════════════════════════════════════╝%s\n\n' "$N"
  echo "Копия:  $(basename "$SRC")${SRC_DATE:+ (создана $SRC_DATE)}"
  echo "База:   $DB_NAME"
  echo
  echo "Что будет сделано:"
  echo "  1. Страховочная копия текущей базы — чтобы можно было вернуться назад."
  echo "  2. Остановка приложения door-app — чтобы никто не вносил данные во время замены."
  echo "  3. Замена базы данных содержимым копии и проверка результата."
  echo "  4. Запуск приложения. Если замена не удалась, база автоматически возвращается к прежнему состоянию."
  echo
  printf '%s! ВНИМАНИЕ:%s все данные, внесённые после создания копии, будут потеряны. Сайт будет недоступен несколько минут.\n\n' "$Y" "$N"; } >&2
if [ "$YES" != 1 ]; then
  read -r -p "Для подтверждения введите имя базы данных ($DB_NAME) или Enter для отмены: " ANS
  [ "$ANS" = "$DB_NAME" ] || { echo "Отменено. База данных не изменялась." >&2; exit 1; }
fi

mkdir -p "$BACKUP_DIR"; mkdir "$BACKUP_DIR/.restore.lock" 2>/dev/null || die "Восстановление уже выполняется"
APP_WAS_RUNNING=0; DONE=""
cleanup() {
  rmdir "$BACKUP_DIR/.restore.lock" 2>/dev/null
  if [ "$APP_WAS_RUNNING" = 1 ]; then
    rstep "Запуск приложения" "запускаю door-app, чтобы сайт снова заработал."
    docker start "$APP_CONTAINER" >/dev/null 2>&1 && printf '  %s✓%s приложение запущено\n' "$G" "$N" >&2 \
      || printf '  %s✗%s не удалось запустить приложение. Запустите вручную: docker start %s\n' "$R" "$N" "$APP_CONTAINER" >&2
  fi
  [ -n "$DONE" ] && printf '%b' "$DONE" >&2
}
trap cleanup EXIT

rstep "Страховочная копия" "сохраняю текущее состояние базы. Если что-то пойдёт не так, оно будет возвращено автоматически."
BACKUP_FROM_RESTORE=1 BACKUP_PREFIX=door_pre_restore "$SCRIPT_DIR/backup-db.sh" \
  || die "Страховочная копия не создана — восстановление отменено, база данных не тронута"
SAFE="$(ls -1t "$BACKUP_DIR"/door_pre_restore_*.sql.gz | head -n1)"
printf '  %s✓%s страховочная копия: %s\n' "$G" "$N" "$(basename "$SAFE")" >&2

rstep "Остановка приложения" "останавливаю door-app на время замены базы."
if [ "$(docker inspect -f '{{.State.Running}}' "$APP_CONTAINER" 2>/dev/null)" = "true" ]; then
  docker stop "$APP_CONTAINER" >/dev/null && APP_WAS_RUNNING=1 || die "Не удалось остановить приложение"
  printf '  %s✓%s приложение остановлено\n' "$G" "$N" >&2
else printf '  %s✓%s приложение уже остановлено\n' "$G" "$N" >&2; fi

CS="$(sql "SELECT DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DB_NAME'")"
CHARSET="$(echo "$CS" | cut -f1)"; COLL="$(echo "$CS" | cut -f2)"
CHARSET="${CHARSET:-utf8mb4}"; COLL="${COLL:-utf8mb4_unicode_ci}"

do_restore() { # do_restore file
  sql "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET $CHARSET COLLATE $COLL" >/dev/null || return 1
  import_into "$1" "$DB_NAME" || return 1
  [ "$(count_tables "$DB_NAME")" = "$(gzip -dc "$1" | grep -c '^CREATE TABLE')" ]
}

rstep "Замена базы данных" "пересоздаю базу «$DB_NAME», загружаю данные из копии и сверяю число таблиц."
if do_restore "$SRC"; then
  echo "OK $(date -u '+%F %T') $(basename "$SRC")" > "$BACKUP_DIR/last_restore"
  printf '  %s✓%s база восстановлена, таблиц: %s\n' "$G" "$N" "$(count_tables "$DB_NAME")" >&2
  DONE="\n${G}ВОССТАНОВЛЕНИЕ ВЫПОЛНЕНО.${N} Страховочная копия (на случай, если нужно вернуть прежнее состояние):\n  $(basename "$SAFE")\n"
  exit 0
fi

printf '  %s✗%s замену выполнить не удалось — возвращаю базу к прежнему состоянию из страховочной копии…\n' "$R" "$N" >&2
log ERROR "Восстановление не удалось — откат из страховочной копии $(basename "$SAFE")"
if do_restore "$SAFE"; then
  printf '  %s✓%s откат выполнен: база возвращена в состояние до восстановления.\n' "$G" "$N" >&2
  log WARN "Откат выполнен"
else
  printf '  %s✗ ОТКАТ НЕ УДАЛСЯ.%s Выполните вручную: %s %s\n' "$R" "$N" "$0" "$SAFE" >&2
  log ERROR "ОТКАТ НЕ УДАЛСЯ. Выполните вручную: $0 $SAFE"
fi
exit 1
