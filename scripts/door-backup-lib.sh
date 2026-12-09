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
