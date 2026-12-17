#!/bin/bash
# Подключение удалённого сетевого диска для дублирования копий БД «Дверь».
#
#   sudo ./setup-remote.sh              — пошаговый мастер (рекомендуется): задаёт вопросы и всё объясняет
#   sudo ./setup-remote.sh --status     — показать текущие настройки и результат последней отправки
#   sudo ./setup-remote.sh --test       — проверить, что диск подключается и доступен для записи
#   sudo ./setup-remote.sh --sync       — отправить на диск все копии, которых там ещё нет
#   sudo ./setup-remote.sh --disable    — отключить дублирование на сетевой диск
#
# Для автоматизации можно передать параметры:
#   --type cifs|nfs|path  --host АДРЕС  --share ИМЯ  --path ПАПКА  --subdir ПОДПАПКА  --user ЛОГИН  --opts "..."  --retention ДНЕЙ
# Пароль SMB запрашивается скрытым вводом (или переменная REMOTE_PASSWORD) и хранится только в файле remote.cred (root, 600).
set -o pipefail
. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/door-backup-lib.sh"
[ "$(id -u)" = 0 ] || { echo "Запустите от root: sudo $0"; exit 1; }

CONF="$SCRIPT_DIR/backup.conf"
T=""; H=""; SH=""; SUB=""; U=""; O=""; P=""; RET=""; ACTION="setup"
while [ $# -gt 0 ]; do case "$1" in
  --type) T="$2"; shift 2;; --host) H="$2"; shift 2;; --share) SH="$2"; shift 2;; --subdir) SUB="$2"; shift 2;;
  --user) U="$2"; shift 2;; --opts) O="$2"; shift 2;; --path) P="$2"; shift 2;; --retention) RET="$2"; shift 2;;
  --status|--test|--disable|--sync) ACTION="${1#--}"; shift;;
  *) die "Неизвестный параметр $1";; esac; done


if [ -t 1 ]; then B=$'\033[1m'; G=$'\033[32m'; Y=$'\033[33m'; R=$'\033[31m'; D=$'\033[2m'; N=$'\033[0m'; else B=""; G=""; Y=""; R=""; D=""; N=""; fi
WT=5; WN=0
wstep() { WN=$((WN+1)); printf '\n%s━━━ Шаг %s из %s. %s%s\n' "$B" "$WN" "$WT" "$1" "$N"; printf '  %s%s%s\n\n' "$D" "$2" "$N"; }
wok()   { printf '  %s✓%s %s\n' "$G" "$N" "$*"; }
wwarn() { printf '  %s!%s %s\n' "$Y" "$N" "$*"; }
wfail() { printf '\n%s✗ %s%s\n' "$R" "$1" "$N" >&2; [ -n "$2" ] && printf '  Что делать: %s\n' "$2" >&2; exit 1; }
# ask "Вопрос" "пояснение" "значение по умолчанию" → ответ в $ANS
ask() { local q="$1" hint="$2" def="$3"; [ -n "$hint" ] && printf '  %s%s%s\n' "$D" "$hint" "$N"
        if [ -n "$def" ]; then read -r -p "  $q [$def]: " ANS; ANS="${ANS:-$def}"; else read -r -p "  $q: " ANS; fi; }

write_conf() { # убрать прежний блок и записать новый
  touch "$CONF"; chmod 600 "$CONF"
  sed -i '/^# >>> remote$/,/^# <<< remote$/d' "$CONF"
  if [ "$1" = on ]; then
    { echo '# >>> remote'
      printf 'REMOTE_ENABLED=1\nREMOTE_TYPE=%q\nREMOTE_HOST=%q\nREMOTE_SHARE=%q\nREMOTE_PATH=%q\nREMOTE_SUBDIR=%q\nREMOTE_OPTS=%q\nREMOTE_RETENTION_DAYS=%q\n' \
        "$T" "$H" "$SH" "$P" "$SUB" "$O" "$RET"
      echo '# <<< remote'; } >> "$CONF"
  fi
}
LOGQ() { "$@" 2>/dev/null; }   # подробности пишутся в backup.log, на экран — только понятный итог

case "$ACTION" in
  disable)
    write_conf off; rm -f "$BACKUP_DIR/last_remote"
    echo "Копирование на сетевой диск отключено."
    echo "Уже скопированные файлы на диске и файл с паролем ($REMOTE_CRED) не удалялись."
    echo "Включить снова: sudo $0"; exit 0;;
  status)
    echo "${B}Сетевой диск для копий${N}"
    if [ "$REMOTE_ENABLED" != 1 ]; then echo "  Состояние: не подключён. Настроить: sudo $0"; exit 0; fi
    case "$REMOTE_TYPE" in cifs) w="сетевая папка SMB: //$REMOTE_HOST/$REMOTE_SHARE";; nfs) w="NFS: $REMOTE_HOST:$REMOTE_SHARE";; *) w="папка: $REMOTE_PATH";; esac
    echo "  Состояние: включён"; echo "  Где:       $w"; echo "  Подпапка:  $REMOTE_SUBDIR"; echo "  Хранить:   $REMOTE_RETENTION_DAYS дн. (но не менее $MIN_KEEP последних копий)"
    if [ -f "$BACKUP_DIR/last_remote" ]; then echo "  Последняя отправка: $(cat "$BACKUP_DIR/last_remote")"; else echo "  Последняя отправка: ещё не выполнялась"; fi
    exit 0;;
  test|sync)
    [ "$REMOTE_ENABLED" = 1 ] || wfail "Сетевой диск не настроен." "запустите мастер настройки: sudo $0"
    echo "Подключаюсь к сетевому диску…"
    remote_mount || { remote_unmount; wfail "Диск недоступен." "подробности в журнале: $LOG_FILE"; }
    wok "диск подключается и доступен для записи"
    if [ "$ACTION" = sync ]; then
      echo "Отправляю недостающие копии…"
      if remote_sync; then rc=0; else rc=1; fi
      remote_unmount
      if [ $rc = 0 ]; then remote_status OK "Копий отправлено: ${REMOTE_SENT:-0}"; wok "готово, отправлено копий: ${REMOTE_SENT:-0}"
      else remote_status FAIL "Не все копии удалось записать"; wfail "Не все копии удалось записать." "подробности в журнале: $LOG_FILE"; fi
    else remote_unmount; fi
    exit 0;;
esac

# =================== Мастер настройки ===================
printf '\n%s╔══════════════════════════════════════════════════════════════╗\n' "$B"
printf '║  Подключение сетевого диска для копий базы данных            ║\n'
printf '╚══════════════════════════════════════════════════════════════╝%s\n\n' "$N"
echo "После каждой резервной копии она будет автоматически продублирована на этот диск."
echo "Если локальные копии пропадут (например, выйдет из строя диск NAS), восстановиться можно будет с сетевого диска."
echo "Диск подключается только на время копирования, постоянно он не занят."
if [ -n "$T" ]; then INTER=0; else INTER=1; fi
[ "$INTER" = 1 ] && [ ! -t 0 ] && wfail "Для интерактивной настройки нужен терминал." "запустите по SSH или передайте параметры (см. sudo $0 --help)"

# ---- Шаг 1: тип ----
wstep "Тип диска" "От этого зависит, какие данные потребуются дальше."
if [ -z "$T" ]; then
  echo "  1) Сетевая папка Windows или другого NAS (SMB) — самый частый вариант"
  echo "  2) Сетевая папка NFS — для Linux-серверов и NAS с включённым NFS"
  echo "  3) Уже подключённая папка или USB-диск — достаточно указать путь"
  echo
  while :; do ask "Ваш выбор (1-3)" "" "1"; case "$ANS" in 1) T=cifs;; 2) T=nfs;; 3) T=path;; *) echo "  Введите 1, 2 или 3."; continue;; esac; break; done
fi
case "$T" in cifs) wok "выбрано: сетевая папка SMB";; nfs) wok "выбрано: NFS";; path) wok "выбрано: подключённая папка";; *) wfail "Недопустимый тип «$T»." "допустимо: cifs, nfs, path";; esac

# ---- Шаг 2: где лежит ----
wstep "Где находится диск" "Укажите адрес и имя папки. Внутри неё будет создана подпапка только для копий «Двери»."
if [ "$T" = path ]; then
  while :; do
    [ -n "$P" ] || ask "Путь к подключённой папке" "Например: /volumeUSB1/usbshare  или  /volume2/backup" ""
    P="${P:-$ANS}"; [ -d "$P" ] && break
    [ "$INTER" = 1 ] || wfail "Папка $P не найдена." "проверьте путь"; echo "  Папка не найдена, попробуйте ещё раз."; P=""
  done
  wok "папка найдена: $P"
else
  while :; do
    [ -n "$H" ] || ask "Адрес сервера (IP или имя)" "Например: 192.168.1.20 или nas2.local" ""
    H="${H:-$ANS}"; [[ "$H" =~ ^[A-Za-z0-9._:-]+$ ]] && break
    [ "$INTER" = 1 ] || wfail "Недопустимый адрес сервера." ""; echo "  Допустимы латиница, цифры, точка, дефис."; H=""
  done
  while :; do
    if [ -z "$SH" ]; then
      if [ "$T" = cifs ]; then ask "Имя общей папки" "Это имя ресурса в сети (то, что видно после адреса сервера), например: backups" ""
      else ask "Экспортируемый путь NFS" "Например: /volume1/backups (как указано в настройках NFS на сервере)" ""; fi
    fi
    SH="${SH:-$ANS}"; [[ "$SH" =~ ^[A-Za-z0-9._/\ -]+$ ]] && break
    [ "$INTER" = 1 ] || wfail "Недопустимое имя ресурса." ""; echo "  Недопустимые символы, попробуйте ещё раз."; SH=""
  done
fi
if [ -z "$SUB" ]; then if [ "$INTER" = 1 ]; then ask "Подпапка для копий" "Будет создана автоматически, если её нет." "door-db"; SUB="$ANS"; else SUB="door-db"; fi; fi
[[ "$SUB" =~ ^[A-Za-z0-9._-]+$ ]] || wfail "Подпапка может содержать только латиницу, цифры и символы . _ -" ""
if [ -z "$RET" ]; then if [ "$INTER" = 1 ]; then ask "Сколько дней хранить копии на диске" "Старше этого срока копии удаляются (но последние $MIN_KEEP остаются всегда)." "90"; RET="$ANS"; else RET=90; fi; fi
[[ "$RET" =~ ^[0-9]+$ ]] || wfail "Срок хранения должен быть числом дней." ""
[ "$T" = path ] || wok "адрес принят: $H, ресурс: $SH"
wok "подпапка: $SUB; срок хранения: $RET дн."

# ---- Шаг 3: доступ ----
wstep "Доступ к диску" "Логин и пароль нужны для SMB. Пароль хранится только на этом сервере в файле с правами root (600) и нигде не показывается."
if [ "$T" = cifs ]; then
  [ -n "$U" ] || { ask "Пользователь" "Учётная запись с правом записи в эту папку" ""; U="$ANS"; }
  PW="${REMOTE_PASSWORD:-}"
  [ -n "$PW" ] || { read -r -s -p "  Пароль (ввод не отображается): " PW; echo; }
  [ -n "$U" ] && [ -n "$PW" ] || wfail "Нужны и логин, и пароль." ""
  ( umask 077; printf 'username=%s\npassword=%s\n' "$U" "$PW" > "$REMOTE_CRED" ); chmod 600 "$REMOTE_CRED"
  wok "учётные данные сохранены в $REMOTE_CRED"
elif [ "$T" = nfs ]; then wok "для NFS логин и пароль не требуются (доступ задаётся на стороне сервера по адресу этого NAS)"
else wok "для подключённой папки доступ настраивать не нужно"; fi

# ---- Шаг 4: проверка ----
wstep "Проверка подключения" "Подключаю диск, создаю и удаляю тестовый файл, затем отключаю. Так мы убеждаемся, что запись действительно работает."
write_conf on
unset REMOTE_ENABLED REMOTE_TYPE REMOTE_HOST REMOTE_SHARE REMOTE_PATH REMOTE_SUBDIR REMOTE_OPTS REMOTE_RETENTION_DAYS
. "$SCRIPT_DIR/door-backup-lib.sh"
if ! remote_mount 2>/dev/null; then
  remote_unmount; write_conf off
  wfail "Подключиться к диску не удалось. Настройка НЕ сохранена." "проверьте адрес, имя папки, логин и пароль. Для старых устройств добавьте параметр: --opts \"vers=2.1,file_mode=0600,dir_mode=0700\". Подробности: $LOG_FILE"
fi
remote_unmount
wok "диск подключается, запись разрешена"

# ---- Шаг 5: отправка ----
wstep "Отправка имеющихся копий" "Копирую на диск уже созданные копии и проверяю их контрольные суммы."
if remote_run 2>/dev/null; then
  wok "отправлено копий: ${REMOTE_SENT:-0}"
else
  wfail "Диск подключается, но копирование не удалось." "подробности в журнале: $LOG_FILE"
fi

printf '\n%s╔══════════════════════════════════════════════════════════════╗\n' "$G"
printf '║  ГОТОВО: сетевой диск подключён                              ║\n'
printf '╚══════════════════════════════════════════════════════════════╝%s\n\n' "$N"
echo "Теперь после каждой резервной копии она дублируется на диск автоматически."
echo "Проверить состояние:  sudo $0 --status"
echo "Отключить:            sudo $0 --disable"
echo "Восстановить с диска: sudo $SCRIPT_DIR/restore-db.sh remote:latest"
