#!/bin/bash
# Общие функции и настройки для backup-db.sh / restore-db.sh (проект «Дверь»)
# Настройки можно переопределить в файле backup.conf рядом со скриптами
# или через переменные окружения.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
[ -f "$SCRIPT_DIR/backup.conf" ] && . "$SCRIPT_DIR/backup.conf"

PROJECT_DIR="${PROJECT_DIR:-/volume1/docker/door}"
DB_CONTAINER="${DB_CONTAINER:-door-db}"
APP_CONTAINER="${APP_CONTAINER:-door-app}"
BACKUP_DIR="${BACKUP_DIR:-$PROJECT_DIR/backups/db}"
RETENTION_DAYS="${RETENTION_DAYS:-30}"   # срок хранения (ТЗ п.15: 30 дней)
MIN_KEEP="${MIN_KEEP:-7}"                # минимум копий, которые не удаляются никогда
DB_NAME="${DB_NAME:-}"                   # если пусто — берётся из переменных контейнера БД
LOG_FILE="$BACKUP_DIR/backup.log"
# Группа (gid www-data в контейнере door-app), которой разрешено ЧИТАТЬ копии для скачивания из веб-интерфейса.
# Пусто — копии доступны только root.
BACKUP_WEB_GID="${BACKUP_WEB_GID:-33}"

prepare_backup_dir() {
  mkdir -p "$BACKUP_DIR" || return 1
  if [ -n "$BACKUP_WEB_GID" ]; then
    chgrp "$BACKUP_WEB_GID" "$BACKUP_DIR" && chmod 2750 "$BACKUP_DIR"   # setgid: новые файлы наследуют группу
    umask 027
  else
    chmod 700 "$BACKUP_DIR"; umask 077
  fi
}

# Выполняется ВНУТРИ контейнера БД: пароль не попадает в командную строку хоста
PRELUDE='export MYSQL_PWD="${MARIADB_ROOT_PASSWORD:-$MYSQL_ROOT_PASSWORD}"; CLI=$(command -v mariadb || command -v mysql); DUMP=$(command -v mariadb-dump || command -v mysqldump); DB="${MARIADB_DATABASE:-$MYSQL_DATABASE}";'

log() { # log LEVEL message
  mkdir -p "$BACKUP_DIR" 2>/dev/null
  echo "$(date -u '+%Y-%m-%d %H:%M:%S') UTC [$1] ${*:2}" | tee -a "$LOG_FILE" >&2
}
die() { log ERROR "$*"; exit 1; }

db_sh() { docker exec -i "$DB_CONTAINER" sh -c "$PRELUDE $1"; }
sql()   { printf '%s\n' "$1" | db_sh 'exec $CLI -uroot -N -B'; }

preflight() {
  command -v docker >/dev/null || die "docker не найден (запускайте от root)"
  [ "$(docker inspect -f '{{.State.Running}}' "$DB_CONTAINER" 2>/dev/null)" = "true" ] \
    || die "Контейнер $DB_CONTAINER не запущен"
  if [ -z "$DB_NAME" ]; then
    DB_NAME="$(db_sh 'printf %s "$DB"' </dev/null)" || true
  fi
  [[ "$DB_NAME" =~ ^[A-Za-z0-9_]+$ ]] \
    || die "Не удалось определить имя БД. Задайте DB_NAME в backup.conf"
  [ "$(sql 'SELECT 1' 2>/dev/null)" = "1" ] \
    || die "Нет доступа к MariaDB под root. Проверьте MARIADB_ROOT_PASSWORD/MYSQL_ROOT_PASSWORD в контейнере $DB_CONTAINER"
}

# Проверка целостности файла копии: sha256, gzip, завершённость дампа
verify_backup() { # verify_backup file
  local f="$1" sum
  [ -s "$f" ] || { log ERROR "Файл пуст или не найден: $f"; return 1; }
  if [ -f "$f.sha256" ]; then
    sum="$(cd "$(dirname "$f")" && sha256sum -c "$(basename "$f").sha256" 2>&1)" \
      || { log ERROR "Контрольная сумма не совпала: $f"; return 1; }
  else
    log WARN "Нет файла .sha256 для $f — проверка суммы пропущена"
  fi
  gzip -t "$f" 2>/dev/null || { log ERROR "Архив повреждён: $f"; return 1; }
  gzip -dc "$f" | tail -n 1 | grep -q 'Dump completed' \
    || { log ERROR "Дамп неполный (нет маркера завершения): $f"; return 1; }
  return 0
}


# ================= Копия на удалённый сетевой диск (необязательно) =================
# Локальная копия остаётся главной (из неё работает веб-интерфейс); сетевой диск получает дубли с собственной ротацией.
REMOTE_ENABLED="${REMOTE_ENABLED:-0}"
REMOTE_TYPE="${REMOTE_TYPE:-cifs}"                 # cifs (SMB) | nfs | path (уже смонтированная папка)
REMOTE_HOST="${REMOTE_HOST:-}"; REMOTE_SHARE="${REMOTE_SHARE:-}"; REMOTE_PATH="${REMOTE_PATH:-}"
REMOTE_SUBDIR="${REMOTE_SUBDIR:-door-db}"
REMOTE_OPTS="${REMOTE_OPTS:-}"
REMOTE_CRED="${REMOTE_CRED:-$SCRIPT_DIR/remote.cred}"
REMOTE_MOUNTPOINT="${REMOTE_MOUNTPOINT:-$PROJECT_DIR/backups/remote-mnt}"
REMOTE_RETENTION_DAYS="${REMOTE_RETENTION_DAYS:-90}"
MOUNTS_FILE="${MOUNTS_FILE:-/proc/mounts}"
REMOTE_ROOT=""; REMOTE_MOUNTED_BY_US=0

run_to() { local sec="$1"; shift; if command -v timeout >/dev/null 2>&1; then timeout "$sec" "$@"; else "$@"; fi; }
is_mounted() { grep -qs " $REMOTE_MOUNTPOINT " "$MOUNTS_FILE"; }

remote_mount() {
  REMOTE_MOUNTED_BY_US=0
  if [ "$REMOTE_TYPE" = path ]; then
    [ -n "$REMOTE_PATH" ] && [ -d "$REMOTE_PATH" ] || { log ERROR "Папка $REMOTE_PATH недоступна"; return 1; }
    REMOTE_ROOT="$REMOTE_PATH/$REMOTE_SUBDIR"
  else
    mkdir -p "$REMOTE_MOUNTPOINT" || return 1
    if ! is_mounted; then
      case "$REMOTE_TYPE" in
        cifs)
          [ -f "$REMOTE_CRED" ] || { log ERROR "Нет файла учётных данных $REMOTE_CRED"; return 1; }
          run_to 30 mount -t cifs "//$REMOTE_HOST/$REMOTE_SHARE" "$REMOTE_MOUNTPOINT" \
            -o "credentials=$REMOTE_CRED,iocharset=utf8,${REMOTE_OPTS:-vers=3.0,file_mode=0600,dir_mode=0700}" >/dev/null 2>&1 \
            || { log ERROR "Не удалось подключить //$REMOTE_HOST/$REMOTE_SHARE (проверьте адрес, имя ресурса, логин/пароль, версию SMB в REMOTE_OPTS)"; return 1; };;
        nfs)
          run_to 30 mount -t nfs -o "${REMOTE_OPTS:-nolock,soft,timeo=100,retrans=2}" "$REMOTE_HOST:$REMOTE_SHARE" "$REMOTE_MOUNTPOINT" >/dev/null 2>&1 \
            || { log ERROR "Не удалось подключить $REMOTE_HOST:$REMOTE_SHARE по NFS"; return 1; };;
        *) log ERROR "Неизвестный REMOTE_TYPE=$REMOTE_TYPE"; return 1;;
      esac
      REMOTE_MOUNTED_BY_US=1
    fi
    # защита: если ресурс не примонтировался, ничего не пишем в пустой локальный каталог
    is_mounted || { log ERROR "Ресурс не смонтирован — запись отменена"; return 1; }
    REMOTE_ROOT="$REMOTE_MOUNTPOINT/$REMOTE_SUBDIR"
  fi
  mkdir -p "$REMOTE_ROOT" 2>/dev/null || { log ERROR "Нет прав на создание $REMOTE_SUBDIR на сетевом диске"; return 1; }
  local probe="$REMOTE_ROOT/.write_test_$$"
  { echo ok > "$probe" && rm -f "$probe"; } 2>/dev/null || { log ERROR "Сетевой диск недоступен для записи"; return 1; }
}

remote_unmount() {
  [ "$REMOTE_MOUNTED_BY_US" = 1 ] || return 0
  run_to 30 umount "$REMOTE_MOUNTPOINT" >/dev/null 2>&1 || run_to 30 umount -l "$REMOTE_MOUNTPOINT" >/dev/null 2>&1 \
    || log WARN "Не удалось отключить $REMOTE_MOUNTPOINT"
  REMOTE_MOUNTED_BY_US=0
}

# Копирует на сетевой диск все локальные копии, которых там нет (или размер отличается), проверяет sha256, делает ротацию.
remote_sync() {
  local f n sent=0 fails=0 total
  for f in $(ls -1 "$BACKUP_DIR"/door_db_*.sql.gz 2>/dev/null | sort); do
    n="$(basename "$f")"
    if [ -f "$REMOTE_ROOT/$n" ] && [ "$(wc -c < "$REMOTE_ROOT/$n")" = "$(wc -c < "$f")" ]; then continue; fi
    if run_to 900 cp "$f" "$REMOTE_ROOT/$n.partial" && { [ ! -f "$f.sha256" ] || cp "$f.sha256" "$REMOTE_ROOT/$n.sha256"; } \
       && mv "$REMOTE_ROOT/$n.partial" "$REMOTE_ROOT/$n" \
       && { [ ! -f "$REMOTE_ROOT/$n.sha256" ] || ( cd "$REMOTE_ROOT" && sha256sum -c "$n.sha256" >/dev/null 2>&1 ); }; then
      sent=$((sent+1)); log INFO "На сетевой диск скопировано: $n"
    else
      rm -f "$REMOTE_ROOT/$n.partial" "$REMOTE_ROOT/$n" "$REMOTE_ROOT/$n.sha256" 2>/dev/null
      fails=$((fails+1)); log ERROR "Не удалось скопировать на сетевой диск: $n"
    fi
  done
  total="$(ls -1 "$REMOTE_ROOT"/door_db_*.sql.gz 2>/dev/null | wc -l)"
  if [ "$total" -gt "$MIN_KEEP" ]; then
    ls -1t "$REMOTE_ROOT"/door_db_*.sql.gz | tail -n +"$((MIN_KEEP+1))" | while read -r old; do
      if [ -n "$(find "$old" -mtime +"$REMOTE_RETENTION_DAYS" 2>/dev/null)" ]; then
        rm -f "$old" "$old.sha256" && log INFO "На сетевом диске удалена устаревшая копия: $(basename "$old")"
      fi
    done
  fi
  REMOTE_SENT=$sent
  [ "$fails" = 0 ]
}

remote_status() { echo "$1 $(date -u '+%F %T') $2" > "$BACKUP_DIR/last_remote"; }

# Полный цикл: подключить → синхронизировать → отключить → записать статус. Код возврата 0 — успех.
remote_run() {
  [ "$REMOTE_ENABLED" = 1 ] || return 0
  if ! remote_mount; then remote_unmount; remote_status FAIL "Сетевой диск недоступен"; return 1; fi
  if remote_sync; then remote_unmount; remote_status OK "Копий отправлено: ${REMOTE_SENT:-0}"; return 0; fi
  remote_unmount; remote_status FAIL "Не все копии удалось записать на сетевой диск"; return 1
}
