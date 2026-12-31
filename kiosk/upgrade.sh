#!/usr/bin/env bash
# Stellt ein bestehendes Gerät auf die reine Anzeige ohne Desktop und Browseroberfläche um
# oder bringt es auf den Stand von main. Neue Anzeige-Versionen kommen danach per Fernupdate.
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
OLD_SERVICES=""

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
  die "Keine MosqueScreen-Installation gefunden. Für einen neuen Pi bitte kiosk/install.sh verwenden." >&2
}

# Alles prüfen, bevor sich am Pi etwas ändert.
check() {
  local config="$1" api client answer
  api="$(json "$config" apiBase)"
  client="$(json "$config" clientId)"
  info "Server: ${api}"
  info "Moschee (Client-ID): ${client}"

  answer="$(curl -fsS --max-time 20 "${api%/}/api/version/${client}")" || die "Der Server kennt diese Moschee nicht oder ist nicht erreichbar."
  [[ "$answer" == *'"time"'* ]] || die "Der Server läuft noch mit der alten Version. Bitte zuerst den Server aktualisieren."

  info "Lade MosqueScreen (${BRANCH})..."
  curl -fsSL --max-time 120 "$SOURCE_URL" -o "${WORK}/source.tar.gz" || die "Download von GitHub fehlgeschlagen."
  mkdir "${WORK}/source"
  tar -xzf "${WORK}/source.tar.gz" -C "${WORK}/source" --strip-components=1
  [[ -f "${WORK}/source/kiosk/install.sh" ]] || die "In ${BRANCH} fehlt die neue Version."
  [[ -f "${WORK}/source/kiosk/allowed_signers" ]] || die "In ${BRANCH} fehlt kiosk/allowed_signers. Bitte zuerst 'tools/release.sh init' ausführen und einchecken."
}

# Dienste, die eine Wiederherstellung wieder einschalten muss
old_services() {
  systemctl list-unit-files --type=service,timer --state=enabled --plain --no-legend 2>/dev/null \
    | awk '$1 ~ /^(mosque-|x11vnc|wayvnc|vncserver-x11)/ {print $1}'
}

save_current() {
  local file
  local -a files=()
  for file in "$UNIT_DIR"/mosque-*.service "$UNIT_DIR"/mosque-*.timer "$UNIT_DIR"/x11vnc.service /usr/local/bin/mosque-kiosk-start /usr/local/bin/mosque-kiosk-watchdog \
    /usr/local/lib/mosque-kiosk /etc/mosque-kiosk /etc/logrotate.d/mosque-kiosk /etc/X11/xorg.conf.d/9?-mosquescreen* /etc/sysctl.d/90-mosquescreen.conf /etc/systemd/logind.conf.d/mosquescreen.conf; do
    [[ -e "$file" ]] && files+=("${file#/}")
  done
  mkdir -p /var/backups
  OLD_LINK="$(readlink "${APP_ROOT}/current" 2>/dev/null || true)"
  OLD_SERVICES="$(old_services)"
  file="/var/backups/mosque-upgrade-$(date +%Y%m%d-%H%M%S).tar.gz"
  tar -czf "$file" -C / "${files[@]}"
  BACKUP="$file"
  ok "Bisherige Version gesichert: ${BACKUP}"
}

restore() {
  local unit file
  info "Stelle die vorherige Version wieder her..."
  for file in "$UNIT_DIR"/mosque-*.timer "$UNIT_DIR"/mosque-*.service; do
    [[ -f "$file" ]] || continue
    unit="$(basename "$file")"
    systemctl disable --now "$unit" >/dev/null 2>&1 || true
    rm -f "$file"
  done
  rm -f /etc/sysctl.d/90-mosquescreen.conf /etc/X11/xorg.conf.d/9?-mosquescreen* /etc/systemd/logind.conf.d/mosquescreen.conf
  tar -xzf "$BACKUP" -C /
  if [[ -n "$OLD_LINK" ]]; then ln -sfn "$OLD_LINK" "${APP_ROOT}/current"; fi
  systemctl daemon-reload || true
  # Der Desktop wurde nur angehalten, nicht abgeschaltet.
  systemctl start display-manager.service >/dev/null 2>&1 || true
  for unit in $OLD_SERVICES; do systemctl enable --now "$unit" >/dev/null 2>&1 || true; done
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
    journalctl -b -t mosque-display -n 40 --no-pager
    journalctl -b -u mosque-display -u mosque-web -n 20 --no-pager
    restore
    echo -e "\033[1;31m[FEHLER]\033[0m Das Update hat nicht geklappt. Die vorherige Version ist wiederhergestellt."
    echo "         Protokoll: ${LOG}"
  fi
  [[ -z "$WORK" ]] || rm -rf "$WORK"
  exit "$code"
}

worker() {
  local config version
  WORK="$(mktemp -d)"
  trap finish EXIT
  config="$(find_config)"
  info "Gerät: $(hostname)"
  check "$config"
  version="$(json "${WORK}/source/client/version.json" version)"
  save_current

  bash "${WORK}/source/kiosk/install.sh" --upgrade </dev/null
  wait_for_display "$version"
  bash "${WORK}/source/kiosk/install.sh" --make-permanent || echo "[HINWEIS] Die Anzeige läuft, aber der schwarze Start ist unvollständig eingerichtet. Protokoll: ${LOG}"

  ok "$(hostname) zeigt Version ${version}."
  python3 - /var/lib/mosque-updater/state.json <<'PY' || echo "Gerätecode noch nicht verfügbar. Das Gerät meldet sich alle 10 Minuten beim Server."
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
