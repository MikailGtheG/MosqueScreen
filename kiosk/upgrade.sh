#!/usr/bin/env bash
# Bringt einen Raspberry Pi mit einer älteren MosqueScreen-Version auf den Stand von main.
# Danach übernimmt das Fernupdate aus der Verwaltung.
#
# Auf dem Pi selbst:
#   sudo bash upgrade.sh
#
# Oder vom eigenen Rechner für mehrere Pis nacheinander:
#   bash upgrade.sh pi@100.64.0.11 pi@100.64.0.12
#
# Server-URL, Client-ID und Sprache bleiben erhalten. Zeigt das Display danach keine
# Gebetszeiten, stellt das Skript die vorherige Version wieder her.
set -Eeuo pipefail

BRANCH="${BRANCH:-main}"
SOURCE_URL="${SOURCE_URL:-https://codeload.github.com/MikailGtheG/MosqueScreen/tar.gz/refs/heads/${BRANCH}}"
LOCAL_URL="http://localhost:5173"
WAIT_SECONDS="${WAIT_SECONDS:-300}"
LOG="/var/log/mosque-upgrade.log"
RESULT="/run/mosque-upgrade.result"
APP_ROOT="/opt/mosque"
OLD_APP_DIR="/opt/mosque-client"
UNIT_DIR="/etc/systemd/system"
WORK=""
BACKUP=""
OLD_LINK=""

info() { echo -e "\033[1;34m[INFO]\033[0m $*"; }
ok() { echo -e "\033[1;32m[OK]\033[0m $*"; }
die() { echo -e "\033[1;31m[FEHLER]\033[0m $*" >&2; exit 1; }

json() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1], encoding="utf-8")).get(sys.argv[2], ""))' "$1" "$2"; }

# ---------------------------------------------------------------- mehrere Pis per SSH

upgrade_hosts() {
  local host remote failed=0
  local -a finished=()
  for host in "$@"; do
    echo
    info "===== ${host} ====="
    remote="$(ssh "$host" mktemp)" && ssh "$host" "cat > '$remote'" < "${BASH_SOURCE[0]}" \
      && ssh -t "$host" "sudo BRANCH='$BRANCH' bash '$remote'; code=\$?; rm -f '$remote'; exit \$code" || failed=1
    if [[ "$failed" == 1 ]]; then
      echo
      echo "Fertig: ${finished[*]:-keiner}"
      die "${host} hat nicht geklappt. Die restlichen Pis habe ich nicht angefasst."
    fi
    finished+=("$host")
  done
  echo
  ok "Alle ${#finished[@]} Pis sind aktuell. Bestätige sie jetzt in der Verwaltung unter Geräte."
}

# ---------------------------------------------------------------- auf dem Pi

# Läuft als eigener Dienst, damit eine abgerissene SSH-Verbindung nichts halb fertig zurücklässt.
start_worker() {
  [[ "$EUID" -eq 0 ]] || die "Bitte mit sudo starten: sudo bash $0"
  local self pid
  self="$(mktemp /root/mosque-upgrade.XXXXXX)"
  cp "${BASH_SOURCE[0]}" "$self"
  rm -f "$RESULT"
  : > "$LOG"
  systemd-run --quiet --collect --unit=mosque-upgrade --setenv=BRANCH="$BRANCH" --setenv=SOURCE_URL="$SOURCE_URL" --setenv=WAIT_SECONDS="$WAIT_SECONDS" \
    /bin/bash -c "bash '$self' --worker >>'$LOG' 2>&1; echo \$? >'$RESULT'; rm -f '$self'" || { rm -f "$self"; die "Das Update läuft bereits oder lässt sich nicht starten."; }
  tail -n +1 -f "$LOG" &
  pid=$!
  while [[ ! -s "$RESULT" ]]; do sleep 1; done
  sleep 1
  kill "$pid" 2>/dev/null || true
  exit "$(cat "$RESULT")"
}

find_config() {
  local file
  for file in "${APP_ROOT}/current/config.json" "${OLD_APP_DIR}/config.json"; do
    [[ -f "$file" ]] && { echo "$file"; return; }
  done
  die "Keine MosqueScreen-Installation gefunden. Für einen neuen Pi bitte kiosk/setup-kiosk.sh verwenden." >&2
}

# Alles prüfen, bevor sich am Pi etwas ändert.
check() {
  local config="$1" api client answer
  api="$(json "$config" apiBase)"
  client="$(json "$config" clientId)"
  info "Server: ${api}"
  info "Moschee (Client-ID): ${client}"

  python3 -c 'import tarfile; tarfile.data_filter' 2>/dev/null || die "Python ist zu alt für das Fernupdate. Bitte zuerst Raspberry Pi OS aktualisieren."
  answer="$(curl -fsS --max-time 20 "${api%/}/api/version/${client}")" || die "Der Server kennt diese Moschee nicht oder ist nicht erreichbar."
  [[ "$answer" == *'"time"'* ]] || die "Der Server läuft noch mit der alten Version. Bitte zuerst den Server aktualisieren."

  info "Lade MosqueScreen (${BRANCH})..."
  curl -fsSL --max-time 120 "$SOURCE_URL" -o "${WORK}/source.tar.gz" || die "Download von GitHub fehlgeschlagen."
  mkdir "${WORK}/source"
  tar -xzf "${WORK}/source.tar.gz" -C "${WORK}/source" --strip-components=1
  [[ -f "${WORK}/source/kiosk/updater.py" ]] || die "In ${BRANCH} fehlt das Fernupdate. Bitte zuerst den Pull Request mergen."
  [[ -f "${WORK}/source/kiosk/allowed_signers" ]] || die "In ${BRANCH} fehlt kiosk/allowed_signers. Bitte zuerst 'tools/release.sh init' ausführen und einchecken."
}

kiosk_user() {
  local user
  user="$(sed -n 's/^User=//p' "${UNIT_DIR}/mosque-kiosk.service" 2>/dev/null | head -n1)"
  id "$user" >/dev/null 2>&1 || die "Der Kiosk-Benutzer lässt sich nicht aus mosque-kiosk.service ablesen."
  echo "$user"
}

save_current() {
  local home="$1" file
  local -a files=()
  for file in "$UNIT_DIR"/mosque-*.service "$UNIT_DIR"/mosque-*.timer /usr/local/bin/mosque-kiosk-start /usr/local/bin/mosque-kiosk-watchdog \
    /usr/local/lib/mosque-kiosk /etc/mosque-kiosk "${home}/.config/autostart/mosque-kiosk.desktop"; do
    [[ -e "$file" ]] && files+=("${file#/}")
  done
  mkdir -p /var/backups
  tar -czf "/var/backups/mosque-upgrade-$(date +%Y%m%d-%H%M%S).tar.gz.neu" -C / "${files[@]}"
  file="$(ls -t /var/backups/mosque-upgrade-*.neu | head -n1)"
  mv "$file" "${file%.neu}"
  OLD_LINK="$(readlink "${APP_ROOT}/current" 2>/dev/null || true)"
  BACKUP="${file%.neu}"
  ok "Bisherige Version gesichert: ${BACKUP}"
}

restore() {
  local unit file
  info "Stelle die vorherige Version wieder her..."
  for file in "$UNIT_DIR"/mosque-*.timer "$UNIT_DIR"/mosque-*.service; do
    [[ -f "$file" ]] || continue
    unit="$(basename "$file")"
    [[ "$unit" == mosque-upgrade.service ]] && continue
    systemctl disable --now "$unit" >/dev/null 2>&1 || true
    rm -f "$file"
  done
  tar -xzf "$BACKUP" -C /
  [[ -z "$OLD_LINK" ]] || ln -sfn "$OLD_LINK" "${APP_ROOT}/current"
  systemctl daemon-reload || true
  for file in "$UNIT_DIR"/mosque-*.timer "$UNIT_DIR"/mosque-client-web.service "$UNIT_DIR"/mosque-kiosk.service; do
    [[ -f "$file" ]] && systemctl enable --now "$(basename "$file")" >/dev/null 2>&1 || true
  done
}

wait_for_display() {
  local version="$1" end=$((SECONDS + WAIT_SECONDS))
  info "Warte, bis das Display Gebetszeiten zeigt (höchstens ${WAIT_SECONDS} Sekunden)..."
  while (( SECONDS < end )); do
    if curl -fsS --max-time 5 "${LOCAL_URL}/_status" 2>/dev/null | python3 -c '
import json, sys
s = json.load(sys.stdin)
sys.exit(not (s["rendered"] and s["version"] == sys.argv[1] and s["age"] < 90))' "$version" 2>/dev/null; then
      return 0
    fi
    sleep 3
  done
  return 1
}

finish() {
  local code=$?
  trap - EXIT
  set +e
  if [[ "$code" -ne 0 && -n "$BACKUP" ]]; then
    restore
    echo -e "\033[1;31m[FEHLER]\033[0m Das Update hat nicht geklappt. Die vorherige Version ist wiederhergestellt."
    echo "         Protokoll: ${LOG} und /var/log/mosque-kiosk/kiosk.log"
  fi
  [[ -z "$WORK" ]] || rm -rf "$WORK"
  exit "$code"
}

worker() {
  local config user home version
  WORK="$(mktemp -d)"
  trap finish EXIT
  config="$(find_config)"
  user="$(kiosk_user)"
  home="$(getent passwd "$user" | cut -d: -f6)"
  info "Pi: $(hostname), Kiosk-Benutzer: ${user}"
  check "$config"
  version="$(json "${WORK}/source/client/version.json" version)"
  save_current "$home"

  KIOSK_USER="$user" bash "${WORK}/source/kiosk/setup-kiosk.sh" --upgrade </dev/null
  wait_for_display "$version"

  ok "$(hostname) zeigt Version ${version}."
  python3 - /var/lib/mosque-updater/state.json <<'PY' || echo "Gerätecode noch nicht verfügbar. Der Pi meldet sich alle 10 Minuten beim Server."
import json, sys
state = json.load(open(sys.argv[1]))
print(f"     Gerätecode: {state['code']}  (in der Verwaltung unter Geräte vergleichen und bestätigen)")
PY
}

case "${1:-}" in
  "") start_worker ;;
  --worker) worker ;;
  -*) sed -n '2,13p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
  *) upgrade_hosts "$@" ;;
esac
