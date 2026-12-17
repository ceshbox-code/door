#!/bin/bash
# Обработчик заявок из веб-интерфейса (запускается Планировщиком DSM раз в минуту, от root).
# Приложение только кладёт ПУСТЫЕ файлы <id>.backup.req / <id>.test.req в каталог заявок.
# Из файлов читается только ИМЯ (строгий шаблон); содержимое и любые данные от приложения
# в команды не подставляются. Боевое восстановление этим обработчиком НЕ выполняется (только по SSH).
set -o pipefail
. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/door-backup-lib.sh"

REQ_DIR="${BACKUP_REQ_DIR:-$PROJECT_DIR/backups/requests}"
JOBS_DIR="$BACKUP_DIR/jobs"
umask 022
[ -d "$REQ_DIR" ] || exit 0
mkdir -p "$JOBS_DIR"

LOCK="$BACKUP_DIR/.worker.lock"
if ! mkdir "$LOCK" 2>/dev/null; then
  OLD="$(cat "$LOCK/pid" 2>/dev/null)"
  if [ -n "$OLD" ] && kill -0 "$OLD" 2>/dev/null; then exit 0; fi
  rm -rf "$LOCK"; mkdir "$LOCK" || exit 0
fi
echo $$ > "$LOCK/pid"; trap 'rm -rf "$LOCK"' EXIT

now() { date -u '+%Y-%m-%dT%H:%M:%SZ'; }
job_json() { # id type status started finished message  (только фиксированные строки, без экранирования)
  local fin="null"; [ -n "$5" ] && fin="\"$5\""
  printf '{"id":"%s","type":"%s","status":"%s","started_at":"%s","finished_at":%s,"message":"%s"}\n' "$1" "$2" "$3" "$4" "$fin" "$6"
}

shopt -s nullglob
for f in "$REQ_DIR"/*.req; do
  base="$(basename "$f")"
  if [[ ! "$base" =~ ^([0-9]{14}_[a-f0-9]{8})\.(backup|test)\.req$ ]]; then
    log WARN "Заявка с недопустимым именем удалена: $(printf '%q' "$base")"; rm -f -- "$f"; continue
  fi
  id="${BASH_REMATCH[1]}"; kind="${BASH_REMATCH[2]}"
  rm -f -- "$f"                                         # заявка принята
  [ "$kind" = test ] && type="restore_test" || type="backup"
  started="$(now)"; jf="$JOBS_DIR/$id.json"
  job_json "$id" "$type" running "$started" "" "Выполняется" > "$jf"
  if [ "$kind" = backup ]; then "$SCRIPT_DIR/backup-db.sh" >/dev/null 2>&1; rc=$?
  else "$SCRIPT_DIR/restore-db.sh" latest --test >/dev/null 2>&1; rc=$?; fi
  if [ "$rc" = 0 ]; then job_json "$id" "$type" ok "$started" "$(now)" "Выполнено" > "$jf"
  elif [ "$rc" = 3 ]; then job_json "$id" "$type" warn "$started" "$(now)" "Копия создана, но на сетевой диск не записана" > "$jf"
  else job_json "$id" "$type" fail "$started" "$(now)" "Ошибка, подробности в backup.log на сервере" > "$jf"; fi
  log INFO "Заявка $id ($type) завершена, код $rc"
done

# хранить 50 последних записей о заявках
ls -1 "$JOBS_DIR"/*.json 2>/dev/null | sort -r | tail -n +51 | while read -r old; do rm -f -- "$old"; done
exit 0
