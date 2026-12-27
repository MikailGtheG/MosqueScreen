#!/usr/bin/env bash
# setup-kiosk.sh
# MosqueScreen Kiosk Setup
# Zielsystem: Debian 13 (Trixie) auf PC und Raspberry Pi, mit oder ohne Desktop
#
# Start:
#   chmod +x setup-kiosk.sh
#   sudo ./setup-kiosk.sh
#
# Optional:
#   TAILSCALE_AUTHKEY="tskey-..." sudo -E ./setup-kiosk.sh

set -Eeuo pipefail

APP_ROOT="/opt/mosque"
APP_DIR="${APP_ROOT}/current"
OLD_APP_DIR="/opt/mosque-client"
LIB_DIR="/usr/local/lib/mosque-kiosk"
CONFIG_DIR="/etc/mosque-kiosk"
UPDATER_STATE="/var/lib/mosque-updater"
UPDATER_USER="mosque-update"
APP_PORT="5173"
APP_URL="http://localhost:${APP_PORT}"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_CLIENT_DIR="$(dirname "$SCRIPT_DIR")/client"
LOG_DIR="/var/log/mosque-kiosk"
STATE_DIR="/var/lib/mosque-kiosk"
WATCHDOG_SCRIPT="/usr/local/bin/mosque-kiosk-watchdog"
KIOSK_START_SCRIPT="/usr/local/bin/mosque-kiosk-start"
KIOSK_LOCK="/tmp/mosque-kiosk.lock"

# Eigener Benutzer nur für die Anzeige, auf jedem Gerät gleich.
SESSION_USER="mosque"
# Bei bestehenden Installationen gilt der Benutzer, unter dem die Anzeige schon läuft.
KIOSK_USER="${KIOSK_USER:-$(sed -n 's/^User=//p' /etc/systemd/system/mosque-kiosk.service 2>/dev/null | head -n1 || true)}"
KIOSK_USER="${KIOSK_USER:-$SESSION_USER}"
KIOSK_HOME="$(getent passwd "$KIOSK_USER" | cut -d: -f6 || true)"
if [[ -z "${KIOSK_HOME}" || ! -d "${KIOSK_HOME}" ]]; then
  KIOSK_HOME="/home/${KIOSK_USER}"
fi

say() { echo -e "\033[1;32m[OK]\033[0m $*"; }
info() { echo -e "\033[1;34m[INFO]\033[0m $*"; }
warn() { echo -e "\033[1;33m[WARN]\033[0m $*"; }
err() { echo -e "\033[1;31m[ERR]\033[0m $*" >&2; }
pause() { read -r -p "Weiter mit Enter..." _ || true; }

need_root() {
  if [[ "${EUID}" -ne 0 ]]; then
    err "Bitte als root starten: mit sudo, oder zuerst mit su - zu root wechseln."
    exit 1
  fi
}

uid_of_kiosk_user() { id -u "$KIOSK_USER"; }

apt_install() {
  export DEBIAN_FRONTEND=noninteractive
  apt-get update
  apt-get install -y "$@"
}

ensure_dirs() {
  mkdir -p "$LOG_DIR" "$STATE_DIR"
  touch "$LOG_DIR/setup.log" "$LOG_DIR/watchdog.log" "$LOG_DIR/kiosk.log" "$LOG_DIR/kiosk-service.log" "$LOG_DIR/web.log"
  chown -R "$KIOSK_USER":"$KIOSK_USER" "$LOG_DIR" "$STATE_DIR" || true
}

cleanup_old_kiosk_install() {
  need_root
  ensure_dirs
  info "Räume alte Mosque-Kiosk Services/Skripte auf..."

  local stamp
  stamp="$(date +%Y%m%d-%H%M%S)"

  for t in mosque-kiosk-watchdog.timer mosque-nightly-reboot.timer mosque-updater.timer; do
    systemctl disable --now "$t" >/dev/null 2>&1 || true
  done

  for s in mosque-updater.service mosque-kiosk.service mosque-client-web.service mosque-kiosk-watchdog.service mosque-nightly-reboot.service; do
    systemctl stop "$s" >/dev/null 2>&1 || true
    systemctl disable "$s" >/dev/null 2>&1 || true
  done

  mkdir -p "/etc/systemd/system/mosque-old-${stamp}"
  for f in \
    /etc/systemd/system/mosque-client-web.service \
    /etc/systemd/system/mosque-kiosk.service \
    /etc/systemd/system/mosque-kiosk-watchdog.service \
    /etc/systemd/system/mosque-kiosk-watchdog.timer \
    /etc/systemd/system/mosque-nightly-reboot.service \
    /etc/systemd/system/mosque-nightly-reboot.timer; do
    [[ -f "$f" ]] && mv "$f" "/etc/systemd/system/mosque-old-${stamp}/"
  done

  rm -f "$WATCHDOG_SCRIPT" "$KIOSK_START_SCRIPT" "$STATE_DIR/watchdog-fail-count" "$STATE_DIR/watchdog-grace-until" "$KIOSK_LOCK"

  if [[ -f "${KIOSK_HOME}/.config/autostart/mosque-kiosk.desktop" ]]; then
    mkdir -p "${KIOSK_HOME}/.config/autostart/old-${stamp}"
    mv "${KIOSK_HOME}/.config/autostart/mosque-kiosk.desktop" "${KIOSK_HOME}/.config/autostart/old-${stamp}/" || true
  fi

  systemctl daemon-reload
  say "Alte Services/Skripte entfernt. Programme und ${APP_DIR} bleiben erhalten."
}

install_base_packages() {
  info "Installiere Basis-Pakete für Trixie..."
  apt_install \
    python3 openssh-client curl wget ca-certificates gnupg lsb-release \
    network-manager libglib2.0-bin xdotool x11-utils x11-xserver-utils unclutter logrotate \
    xserver-xorg xauth lightdm lightdm-gtk-greeter openbox dbus-user-session libpam-systemd \
    fonts-dejavu-core fonts-noto-core \
    procps iproute2 dnsutils net-tools psmisc

  systemctl enable --now NetworkManager || true
  say "Basis-Pakete installiert."
}

install_browser() {
  info "Installiere Epiphany / GNOME Web..."
  apt-get install -y epiphany-browser || apt-get install -y epiphany || true

  if command -v epiphany-browser >/dev/null 2>&1 || command -v epiphany >/dev/null 2>&1; then
    say "Epiphany verfügbar."
  else
    err "Epiphany konnte nicht installiert/gefunden werden."
    return 1
  fi
}

enable_ssh() {
  info "Aktiviere SSH..."
  apt-get install -y openssh-server || true
  systemctl enable --now ssh || systemctl enable --now sshd || true
  say "SSH aktiviert."
}

enable_vnc() {
  info "Richte VNC ein..."
  bash "${SCRIPT_DIR}/setup-vnc.sh" --after-reboot || warn "VNC ist nicht eingerichtet. Später nachholen: sudo bash kiosk/setup-vnc.sh"
}

install_tailscale() {
  info "Installiere/Aktiviere Tailscale..."
  if ! command -v tailscale >/dev/null 2>&1; then
    curl -fsSL https://tailscale.com/install.sh | sh
  fi
  systemctl enable --now tailscaled || true

  if [[ -n "${TAILSCALE_AUTHKEY:-}" ]]; then
    tailscale up --authkey "${TAILSCALE_AUTHKEY}" --ssh || warn "tailscale up fehlgeschlagen."
  else
    warn "Tailscale Login bei Bedarf:"
    echo "  sudo tailscale up --ssh"
  fi
}

deploy_client() {
  [[ -f "${REPO_CLIENT_DIR}/index.html" ]] || { err "Client nicht gefunden: ${REPO_CLIENT_DIR}. Bitte das Skript aus dem geklonten Repo starten."; return 1; }
  id "$UPDATER_USER" >/dev/null 2>&1 || useradd --system --home-dir "$UPDATER_STATE" --shell /usr/sbin/nologin "$UPDATER_USER"

  local old_config="" release
  if [[ -f "${APP_DIR}/config.json" ]]; then
    old_config="$(readlink -f "${APP_DIR}/config.json")"
  elif [[ -f "${OLD_APP_DIR}/config.json" ]]; then
    old_config="${OLD_APP_DIR}/config.json"
  fi

  release="${APP_ROOT}/releases/setup-$(date +%Y%m%d-%H%M%S)"
  info "Installiere Client nach ${release}..."
  mkdir -p "$release"
  cp -R "${REPO_CLIENT_DIR}/." "$release/"
  configure_client "$release" "$old_config"
  chmod -R u+rwX,go+rX "$release"
  chown -R "$UPDATER_USER":"$UPDATER_USER" "$APP_ROOT"

  # In einem Schritt umschalten, die vorherige Version bleibt liegen.
  ln -sfn "$release" "${APP_ROOT}/current.neu"
  mv -T "${APP_ROOT}/current.neu" "$APP_DIR"
  chown -h "$UPDATER_USER":"$UPDATER_USER" "$APP_DIR"

  say "Client installiert."
  info "config.json:"
  sed 's/^/  /' "${APP_DIR}/config.json"
}

# Fragt apiBase, clientId und lang ab. Vorgabe ist die bisherige Konfiguration auf diesem Pi.
configure_client() {
  local release="$1" defaults="${2:-}"
  [[ -n "$defaults" ]] || defaults="${release}/config.json"
  local api_base client_id lang input
  api_base="$(json_value "$defaults" apiBase)"
  client_id="$(json_value "$defaults" clientId)"
  lang="$(json_value "$defaults" lang)"

  read -r -p "Server-URL [${api_base}]: " input || true; api_base="${input:-$api_base}"
  read -r -p "Client-ID / Slug [${client_id}]: " input || true; client_id="${input:-$client_id}"
  read -r -p "Startsprache tr/de [${lang}]: " input || true; lang="${input:-$lang}"

  python3 - "$release" "$api_base" "$client_id" "$lang" <<'PY'
import json, sys, time
release, api, client, lang = sys.argv[1:]
path = release + "/config.json"
with open(release + "/version.json", encoding="utf-8") as f:
    version = json.load(f)["version"]
with open(path, encoding="utf-8") as f:
    cfg = json.load(f)
cfg.update(apiBase=api, clientId=client, lang=lang, assetVersion=f"{version}-{int(time.time())}")
with open(path, "w", encoding="utf-8") as f:
    json.dump(cfg, f, ensure_ascii=False, indent=2)
    f.write("\n")
PY
}

json_value() {
  python3 -c 'import json,sys; print(json.load(open(sys.argv[1], encoding="utf-8")).get(sys.argv[2], ""))' "$1" "$2" 2>/dev/null || true
}

create_web_service() {
  install -D -m 755 "${SCRIPT_DIR}/webserver.py" "${LIB_DIR}/webserver.py"
  cat >/etc/systemd/system/mosque-client-web.service <<EOF
[Unit]
Description=Mosque Display Local Web Server
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=${KIOSK_USER}
Group=${KIOSK_USER}
ExecStart=/usr/bin/python3 -I ${LIB_DIR}/webserver.py ${APP_DIR} ${APP_PORT}
Restart=always
RestartSec=3
StandardOutput=append:${LOG_DIR}/web.log
StandardError=append:${LOG_DIR}/web.log

[Install]
WantedBy=multi-user.target
EOF
  say "mosque-client-web.service erstellt."
}

create_kiosk_start_script() {
  local uid
  uid="$(uid_of_kiosk_user)"

  cat >"$KIOSK_START_SCRIPT" <<EOF
#!/usr/bin/env bash
set -Eeuo pipefail

APP_URL="${APP_URL}"
LOG_FILE="${LOG_DIR}/kiosk.log"
STATE_DIR="${STATE_DIR}"
KIOSK_USER="${KIOSK_USER}"
KIOSK_HOME="${KIOSK_HOME}"
LOCK_FILE="${KIOSK_LOCK}"
UID_NUM="${uid}"

mkdir -p "\$(dirname "\$LOG_FILE")" "\$STATE_DIR" "\$KIOSK_HOME/.config"
touch "\$LOG_FILE"

log() { echo "[\$(date -Is)] \$*" >> "\$LOG_FILE"; }

exec 9>"\$LOCK_FILE"
if ! flock -n 9; then
  log "Kiosk läuft bereits, beende zweite Instanz."
  exit 0
fi

export HOME="\$KIOSK_HOME"
export XDG_RUNTIME_DIR="/run/user/\$UID_NUM"
export DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/\$UID_NUM/bus"
export XAUTHORITY="\${XAUTHORITY:-\$KIOSK_HOME/.Xauthority}"
export DISPLAY="\${DISPLAY:-:0}"
export NO_AT_BRIDGE=1

detect_session_id() {
  local sid
  for sid in \$(loginctl list-sessions --no-legend 2>/dev/null | awk -v u="\$KIOSK_USER" '\$3==u {print \$1}'); do
    case "\$(loginctl show-session "\$sid" -p Type --value 2>/dev/null)" in
      x11|wayland) echo "\$sid"; return ;;
    esac
  done
}

detect_session_type() {
  local sid="\${1:-}"
  [[ -n "\$sid" ]] && loginctl show-session "\$sid" -p Type --value 2>/dev/null || true
}

detect_display() {
  local sid="\${1:-}" d=""
  if [[ -n "\$sid" ]]; then
    d="\$(loginctl show-session "\$sid" -p Display --value 2>/dev/null || true)"
  fi
  [[ -z "\$d" && -S /tmp/.X11-unix/X0 ]] && d=":0"
  [[ -z "\$d" ]] && d=":0"
  echo "\$d"
}

wait_for_desktop() {
  for i in {1..120}; do
    local sid typ
    sid="\$(detect_session_id || true)"
    typ="\$(detect_session_type "\$sid" || true)"

    if [[ -n "\$sid" || -S /tmp/.X11-unix/X0 ]]; then
      export DISPLAY="\$(detect_display "\$sid")"
      log "Desktop erkannt: session=\${sid:-none} type=\${typ:-unknown} DISPLAY=\$DISPLAY XDG_RUNTIME_DIR=\$XDG_RUNTIME_DIR"
      if [[ "\${typ:-}" == "wayland" ]]; then
        log "WARN: Wayland erkannt. F11 per xdotool funktioniert zuverlässig nur unter X11."
        log "Empfehlung: sudo raspi-config -> Advanced Options -> Wayland -> X11, dann reboot."
      fi
      return 0
    fi

    log "Warte auf Desktop/X11 (\$i/120)"
    sleep 2
  done

  log "WARN: Keine Desktop-Session erkannt. Versuche trotzdem DISPLAY=\$DISPLAY."
}

wait_for_web() {
  for i in {1..90}; do
    if curl -fsS --max-time 5 "\$APP_URL" >/dev/null 2>&1; then
      log "Webserver erreichbar: \$APP_URL"
      return 0
    fi
    log "Warte auf \$APP_URL (\$i/90)"
    sleep 2
  done
  log "ERROR: Webserver nicht erreichbar: \$APP_URL"
  return 1
}

epiphany_bin() {
  if command -v epiphany-browser >/dev/null 2>&1; then
    echo "epiphany-browser"
  elif command -v epiphany >/dev/null 2>&1; then
    echo "epiphany"
  else
    return 1
  fi
}

# Hauptfenster von Epiphany. Offene Dialoge (modal) werden per Escape geschlossen.
find_window() {
  local wid main=""
  for wid in \$(xdotool search --onlyvisible --class "epiphany" 2>/dev/null || true); do
    if [[ "\$(xprop -id "\$wid" _NET_WM_STATE 2>/dev/null || true)" == *_NET_WM_STATE_MODAL* ]]; then
      xdotool windowactivate --sync "\$wid" key Escape >/dev/null 2>&1 || true
    else
      main="\$wid"
    fi
  done
  echo "\$main"
}

is_fullscreen() {
  [[ "\$(xprop -id "\$1" _NET_WM_STATE 2>/dev/null || true)" == *_NET_WM_STATE_FULLSCREEN* ]]
}

# Epiphany zeigt die Leiste auch im Vollbild, solange der Cursor in der Adresszeile steht.
# Ein Klick auf die Seite nimmt ihn dort weg. Die Anzeige selbst reagiert nicht auf Klicks.
focus_page() {
  local wid X=0 Y=0 WIDTH=0 HEIGHT=0
  wid="\$(find_window)"
  [[ -n "\$wid" ]] || return 0
  eval "\$(xdotool getwindowgeometry --shell "\$wid" 2>/dev/null | grep -E '^(X|Y|WIDTH|HEIGHT)=-?[0-9]+\$' || true)"
  (( WIDTH > 0 && HEIGHT > 0 )) || return 0
  xdotool mousemove "\$((X + WIDTH / 2))" "\$((Y + HEIGHT * 6 / 10))" click 1 >/dev/null 2>&1 || true
}

# Drückt F11 nur, wenn das Fenster nachweislich nicht im Vollbild ist, und prüft das Ergebnis.
ensure_fullscreen() {
  local wid
  for _ in {1..15}; do
    wid="\$(find_window)"
    if [[ -n "\$wid" ]]; then
      is_fullscreen "\$wid" && return 0
      xdotool windowactivate --sync "\$wid" >/dev/null 2>&1 || true
      xdotool key F11 >/dev/null 2>&1 || true
      sleep 2
      if is_fullscreen "\$wid"; then
        log "Vollbild aktiv, Fenster \$wid."
        focus_page
        return 0
      fi
    fi
    sleep 1
  done
  return 1
}

log "===== Kiosk Start Trixie Epiphany Simple ====="
wait_for_desktop
wait_for_web

xset s off >/dev/null 2>&1 || true
xset -dpms >/dev/null 2>&1 || true
xset s noblank >/dev/null 2>&1 || true
pgrep -x unclutter >/dev/null 2>&1 || unclutter -idle 0.5 -root >/dev/null 2>&1 &

BROWSER="\$(epiphany_bin || true)"
if [[ -z "\$BROWSER" ]]; then
  log "ERROR: Epiphany nicht gefunden."
  exit 1
fi

# Grace-Period für Watchdog, damit er beim Start nicht kämpft.
echo \$(( \$(date +%s) + 90 )) > "\$STATE_DIR/watchdog-grace-until" || true

log "Environment: browser=\$BROWSER user=\$KIOSK_USER home=\$HOME DISPLAY=\$DISPLAY XAUTHORITY=\$XAUTHORITY XDG_RUNTIME_DIR=\$XDG_RUNTIME_DIR DBUS=\$DBUS_SESSION_BUS_ADDRESS"

# Nur alte Epiphany-Prozesse des Kiosk-Users VOR dem Start beenden.
# Danach fasst der Watchdog Browserprozesse nicht direkt an.
pkill -u "\$UID_NUM" -f "epiphany|epiphany-browser|WebKitWebProcess" >/dev/null 2>&1 || true
sleep 2

# Keine Rückfrage "Als Standardbrowser festlegen?" über der Anzeige.
gsettings set org.gnome.Epiphany ask-for-default false >/dev/null 2>&1 || true

log "Starte Epiphany NORMAL ohne Spezialparameter: \$BROWSER \$APP_URL"
# Die wechselnde Adresse verhindert, dass eine alte Seite aus dem Browser-Cache kommt.
"\$BROWSER" "\$APP_URL/?start=\$(date +%s)" >> "\$LOG_FILE" 2>&1 &
BPID=\$!
touch "\$STATE_DIR/browser-start"

sleep 8
ensure_fullscreen || log "WARN: Vollbild nicht erreicht. Läuft die Sitzung unter X11?"

if ! kill -0 "\$BPID" >/dev/null 2>&1; then
  log "ERROR: Epiphany wurde direkt nach Start beendet."
  wait "\$BPID" || exit \$?
fi

log "Epiphany läuft mit PID \$BPID. Warte auf Prozessende."
# Im Hintergrund prüfen, damit ein Browserabsturz sofort zum Neustart führt.
# Nach einem zurückgenommenen Update verlangt der Updater einen frischen Browser.
(
# Lädt die Seite langsam, springt der Cursor noch einmal in die Adresszeile.
sleep 10; focus_page
sleep 20; focus_page
while sleep 30; do
  if [[ "${APP_ROOT}/restart-browser" -nt "\$STATE_DIR/browser-start" ]]; then
    log "Browser-Neustart nach zurückgenommenem Update."
    kill "\$BPID" >/dev/null 2>&1 || true
    exit 0
  fi
  ensure_fullscreen || true
done) 9>&- &
MONITOR=\$!
trap 'kill "\$MONITOR" >/dev/null 2>&1 || true' EXIT
wait "\$BPID"
EOF

  chmod +x "$KIOSK_START_SCRIPT"
  chown root:root "$KIOSK_START_SCRIPT"

  if grep -qE -- '--application-mode|--profile|--kiosk' "$KIOSK_START_SCRIPT"; then
    err "Validierung fehlgeschlagen: verbotener Epiphany/Kiosk-Parameter im Startscript."
    return 1
  fi

  say "Einfaches Epiphany-Startscript erstellt."
}

create_kiosk_service() {
  local uid
  uid="$(uid_of_kiosk_user)"

  cat >/etc/systemd/system/mosque-kiosk.service <<EOF
[Unit]
Description=Mosque Display Epiphany Kiosk Browser
After=graphical.target mosque-client-web.service
Wants=graphical.target mosque-client-web.service
StartLimitIntervalSec=0

[Service]
Type=simple
User=${KIOSK_USER}
Group=${KIOSK_USER}
Environment=HOME=${KIOSK_HOME}
Environment=DISPLAY=:0
Environment=XAUTHORITY=${KIOSK_HOME}/.Xauthority
Environment=XDG_RUNTIME_DIR=/run/user/${uid}
Environment=DBUS_SESSION_BUS_ADDRESS=unix:path=/run/user/${uid}/bus
ExecStart=${KIOSK_START_SCRIPT}
Restart=always
RestartSec=8
StandardOutput=append:${LOG_DIR}/kiosk-service.log
StandardError=append:${LOG_DIR}/kiosk-service.log

[Install]
WantedBy=graphical.target
EOF
  say "mosque-kiosk.service erstellt."
}

create_desktop_autostart() {
  local autostart_dir="${KIOSK_HOME}/.config/autostart"
  mkdir -p "$autostart_dir"
  cat >"${autostart_dir}/mosque-kiosk.desktop" <<EOF
[Desktop Entry]
Type=Application
Name=Mosque Kiosk
Comment=Start Mosque Display Epiphany Kiosk
Exec=${KIOSK_START_SCRIPT}
Terminal=false
X-GNOME-Autostart-enabled=true
EOF
  chown -R "$KIOSK_USER":"$KIOSK_USER" "$autostart_dir"
  say "Desktop-Autostart als Fallback erstellt."
}

create_watchdog() {
  cat >"$WATCHDOG_SCRIPT" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail

APP_URL="http://localhost:5173"
LOG_DIR="/var/log/mosque-kiosk"
STATE_DIR="/var/lib/mosque-kiosk"
FAIL_FILE="${STATE_DIR}/watchdog-fail-count"
GRACE_FILE="${STATE_DIR}/watchdog-grace-until"
MAX_FAILS=5

mkdir -p "$LOG_DIR" "$STATE_DIR"
touch "$LOG_DIR/watchdog.log"
log() { echo "[$(date -Is)] $*" >> "$LOG_DIR/watchdog.log"; }

now="$(date +%s)"
if [[ -f "$GRACE_FILE" ]]; then
  grace="$(cat "$GRACE_FILE" 2>/dev/null || echo 0)"
  if [[ "$grace" =~ ^[0-9]+$ && "$now" -lt "$grace" ]]; then
    log "Grace Period aktiv bis $grace. Kein Eingriff."
    exit 0
  fi
fi

fails=0
[[ -f "$FAIL_FILE" ]] && fails="$(cat "$FAIL_FILE" 2>/dev/null || echo 0)"

# Ohne grafische Session nicht rebooten.
if ! loginctl list-sessions --no-legend 2>/dev/null | awk '{print $1}' | grep -q . && [[ ! -S /tmp/.X11-unix/X0 ]]; then
  log "Keine grafische Session/X11 Socket sichtbar. Kein Reboot."
  exit 0
fi

ok=1

if ! systemctl is-active --quiet mosque-client-web.service; then
  log "Webservice nicht aktiv."
  ok=0
fi

if ! curl -fsS --max-time 8 "$APP_URL" >/dev/null 2>&1; then
  log "App URL nicht erreichbar: $APP_URL"
  ok=0
fi

# Nur prüfen, nicht killen.
if ! pgrep -f "epiphany|epiphany-browser|WebKitWebProcess" >/dev/null 2>&1; then
  log "Epiphany/WebKit Prozess fehlt."
  ok=0
fi

if [[ "$ok" -eq 1 ]]; then
  echo 0 > "$FAIL_FILE"
  exit 0
fi

fails=$((fails + 1))
echo "$fails" > "$FAIL_FILE"
log "Fehlercount: $fails"

if [[ "$fails" -lt "$MAX_FAILS" ]]; then
  log "Starte mosque-kiosk.service neu. Keine Browserprozesse werden direkt gekillt."
  systemctl restart mosque-kiosk.service || true
  exit 0
fi

log "Zu viele Fehler. Reboot."
echo 0 > "$FAIL_FILE"
systemctl reboot
EOF
  chmod +x "$WATCHDOG_SCRIPT"
  chown root:root "$WATCHDOG_SCRIPT"

  if grep -qE 'pkill.*epiphany|killall.*epiphany' "$WATCHDOG_SCRIPT"; then
    err "Validierung fehlgeschlagen: Watchdog enthält aggressives Browser-Killing."
    return 1
  fi

  cat >/etc/systemd/system/mosque-kiosk-watchdog.service <<EOF
[Unit]
Description=Mosque Kiosk Watchdog

[Service]
Type=oneshot
ExecStart=${WATCHDOG_SCRIPT}
EOF

  cat >/etc/systemd/system/mosque-kiosk-watchdog.timer <<EOF
[Unit]
Description=Run Mosque Kiosk Watchdog every 2 minutes

[Timer]
OnBootSec=4min
OnUnitActiveSec=2min
AccuracySec=30s
Unit=mosque-kiosk-watchdog.service

[Install]
WantedBy=timers.target
EOF

  say "Entschärfter Watchdog erstellt."
}

create_updater() {
  install -D -m 755 "${SCRIPT_DIR}/updater.py" "${LIB_DIR}/updater.py"
  install -d -m 755 "$CONFIG_DIR"
  [[ -f "${CONFIG_DIR}/updater.json" ]] || echo '{}' > "${CONFIG_DIR}/updater.json"
  if [[ -f "${SCRIPT_DIR}/allowed_signers" ]]; then
    install -m 644 "${SCRIPT_DIR}/allowed_signers" "${CONFIG_DIR}/allowed_signers"
  else
    warn "kiosk/allowed_signers fehlt. Das Gerät meldet sich, installiert aber keine Updates (siehe README, Fernupdate)."
  fi

  cat >/etc/systemd/system/mosque-updater.service <<EOF
[Unit]
Description=MosqueScreen Fernupdate
After=network-online.target mosque-client-web.service
Wants=network-online.target

[Service]
Type=oneshot
User=${UPDATER_USER}
Group=${UPDATER_USER}
ExecStart=/usr/bin/python3 -I ${LIB_DIR}/updater.py ${CONFIG_DIR}/updater.json
StateDirectory=mosque-updater
StateDirectoryMode=0700
ReadWritePaths=${APP_ROOT}
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
NoNewPrivileges=yes
CapabilityBoundingSet=
EOF

  cat >/etc/systemd/system/mosque-updater.timer <<EOF
[Unit]
Description=MosqueScreen Fernupdate alle 10 Minuten

[Timer]
OnBootSec=3min
OnUnitInactiveSec=10min
RandomizedDelaySec=60
Unit=mosque-updater.service

[Install]
WantedBy=timers.target
EOF
  say "Fernupdate eingerichtet."
}

show_device_code() {
  local code
  code="$(python3 -c 'import json,hashlib,sys; h=hashlib.sha256(json.load(open(sys.argv[1]))["token"].encode()).hexdigest().upper(); print(h[:4]+"-"+h[4:8])' "${UPDATER_STATE}/state.json" 2>/dev/null || true)"
  if [[ -n "$code" ]]; then
    info "Gerätecode: ${code}  (in der Verwaltung unter Geräte vergleichen und bestätigen)"
  else
    warn "Noch kein Gerätecode. Er entsteht beim ersten Kontakt mit dem Server."
  fi
}

create_nightly_reboot() {
  cat >/etc/systemd/system/mosque-nightly-reboot.service <<EOF
[Unit]
Description=Nightly reboot for Mosque Kiosk

[Service]
Type=oneshot
ExecStart=/usr/bin/systemctl reboot
EOF

  cat >/etc/systemd/system/mosque-nightly-reboot.timer <<EOF
[Unit]
Description=Nightly reboot at 03:00

[Timer]
OnCalendar=*-*-* 03:00:00
Unit=mosque-nightly-reboot.service

[Install]
WantedBy=timers.target
EOF
  say "Nightly reboot Timer erstellt."
}

create_logrotate() {
  cat >/etc/logrotate.d/mosque-kiosk <<EOF
${LOG_DIR}/*.log {
    su ${KIOSK_USER} ${KIOSK_USER}
    weekly
    rotate 4
    compress
    missingok
    notifempty
    copytruncate
}
EOF
  say "Log-Rotation eingerichtet."
}

# ---------------------------------------------------------------- einheitliche Sitzung

require_debian_13() {
  local id version
  id="$(. /etc/os-release; echo "${ID:-}")"
  version="$(. /etc/os-release; echo "${VERSION_ID:-}")"
  if [[ "$version" != 13 || ( "$id" != debian && "$id" != raspbian ) ]]; then
    err "Unterstützt wird Debian 13 (Trixie) auf PC und Raspberry Pi. Gefunden: ${id} ${version}"
    return 1
  fi
}

# Wechselt auf den gemeinsamen Anzeige-Benutzer. Er hat kein Passwort und keine Admin-Rechte.
use_session_user() {
  local old_autostart="${KIOSK_HOME}/.config/autostart/mosque-kiosk.desktop"
  # Sonst startet die Anzeige zusätzlich im alten Benutzerkonto.
  [[ "$KIOSK_USER" == "$SESSION_USER" || ! -f "$old_autostart" ]] || rm -f "$old_autostart"

  if ! id "$SESSION_USER" >/dev/null 2>&1; then
    useradd --create-home --shell /bin/bash --comment "MosqueScreen Anzeige" "$SESSION_USER"
  fi
  KIOSK_USER="$SESSION_USER"
  KIOSK_HOME="$(getent passwd "$SESSION_USER" | cut -d: -f6)"
  say "Anzeige-Benutzer: ${KIOSK_USER}"
}

# Eigene X11-Sitzung mit automatischer Anmeldung. Welcher Desktop sonst installiert ist, spielt keine Rolle.
create_session() {
  local main=/etc/lightdm/lightdm.conf dm

  mkdir -p /usr/share/xsessions /etc/lightdm/lightdm.conf.d
  cat >/usr/share/xsessions/mosquescreen.desktop <<EOF
[Desktop Entry]
Name=MosqueScreen
Comment=Anzeige für Gebetszeiten
Exec=/usr/bin/openbox
Type=Application
EOF

  # lightdm.conf hat Vorrang vor lightdm.conf.d. Raspberry Pi OS legt dort Benutzer und Wayland fest.
  if [[ -f "$main" ]] && grep -qE '^[[:space:]]*(autologin-|user-session|xserver-command)' "$main"; then
    [[ -f "${main}.vor-mosquescreen" ]] || cp -p "$main" "${main}.vor-mosquescreen"
    sed -i -E 's/^[[:space:]]*(autologin-|user-session|xserver-command)/#&/' "$main"
  fi
  cat >/etc/lightdm/lightdm.conf.d/90-mosquescreen.conf <<EOF
[Seat:*]
autologin-user=${KIOSK_USER}
autologin-user-timeout=0
autologin-session=mosquescreen
user-session=mosquescreen
xserver-command=X -s 0 -dpms
EOF

  # Der Raspberry Pi hat zwei Grafikgeräte. Ohne Desktop-Image fehlt Xorg der Hinweis auf das richtige.
  if grep -qs "Raspberry Pi" /proc/device-tree/model && ! grep -rqs vc4 /etc/X11/xorg.conf.d /usr/share/X11/xorg.conf.d; then
    mkdir -p /etc/X11/xorg.conf.d
    cat >/etc/X11/xorg.conf.d/99-mosquescreen-vc4.conf <<'EOF'
Section "OutputClass"
  Identifier "vc4"
  MatchDriver "vc4"
  Driver "modesetting"
  Option "PrimaryGPU" "true"
EndSection
EOF
  fi

  # LightDM statt GDM oder SDDM, falls schon ein anderer Anmeldebildschirm eingerichtet ist.
  dm="$(cat /etc/X11/default-display-manager 2>/dev/null || true)"
  if [[ "$dm" != /usr/sbin/lightdm ]]; then
    echo /usr/sbin/lightdm >/etc/X11/default-display-manager
    [[ -z "$dm" ]] || info "Anmeldebildschirm gewechselt: ${dm} -> lightdm"
  fi
  ln -sfn /usr/lib/systemd/system/lightdm.service /etc/systemd/system/display-manager.service
  systemctl set-default graphical.target >/dev/null 2>&1 || true
  systemctl mask sleep.target suspend.target hibernate.target hybrid-sleep.target >/dev/null 2>&1 || true
  systemctl daemon-reload
  say "Eigene Sitzung eingerichtet: X11, automatische Anmeldung als ${KIOSK_USER}."
}

enable_services() {
  info "Aktiviere Services..."
  systemctl daemon-reload
  systemctl enable --now mosque-client-web.service
  systemctl enable mosque-kiosk.service
  systemctl enable --now mosque-kiosk-watchdog.timer
  systemctl enable --now mosque-nightly-reboot.timer
  systemctl restart mosque-client-web.service
  systemctl enable --now mosque-updater.timer
  systemctl start mosque-updater.service || warn "Erste Meldung an den Server fehlgeschlagen. Der Pi versucht es alle 10 Minuten erneut."

  # Nicht blockierend starten.
  systemctl start --no-block mosque-kiosk.service || warn "Kiosk-Service konnte nicht angestoßen werden."
  say "Services aktiviert."
}

validate_kiosk() {
  echo
  info "Validierung:"
  [[ -f "${APP_DIR}/index.html" ]] && say "index.html vorhanden" || warn "index.html fehlt"

  curl -fsS --max-time 8 "$APP_URL" >/dev/null 2>&1 && say "Webserver erreichbar: $APP_URL" || warn "Webserver nicht erreichbar: $APP_URL"

  command -v epiphany-browser >/dev/null 2>&1 && say "epiphany-browser gefunden" || command -v epiphany >/dev/null 2>&1 && say "epiphany gefunden" || warn "Epiphany nicht gefunden"

  for s in mosque-client-web.service mosque-kiosk.service; do
    systemctl is-enabled --quiet "$s" && say "$s enabled" || warn "$s nicht enabled"
    systemctl is-active --quiet "$s" && say "$s aktiv" || warn "$s nicht aktiv"
  done

  for t in mosque-kiosk-watchdog.timer mosque-nightly-reboot.timer mosque-updater.timer; do
    systemctl is-enabled --quiet "$t" && say "$t enabled" || warn "$t nicht enabled"
    systemctl is-active --quiet "$t" && say "$t aktiv" || warn "$t nicht aktiv"
  done

  [[ "$(lightdm --show-config 2>&1 | sed -n 's/.*autologin-session=//p' | tail -n1)" == mosquescreen ]] && say "Einheitliche Sitzung aktiv" || warn "Anzeige läuft noch im vorhandenen Desktop. Menüpunkt 1 stellt das um."
  grep -qE -- '--application-mode|--profile|--kiosk' "$KIOSK_START_SCRIPT" && warn "Startscript enthält verbotene Parameter" || say "Startscript ohne verbotene Epiphany-Parameter"
  grep -qE 'pkill.*epiphany|killall.*epiphany' "$WATCHDOG_SCRIPT" && warn "Watchdog killt Epiphany aggressiv" || say "Watchdog ohne aggressives Epiphany-Killing"

  systemctl is-active --quiet ssh && say "SSH aktiv" || warn "SSH nicht aktiv"

  show_device_code

  echo
  info "VNC Status:"
  systemctl --no-pager --type=service | grep -Ei "vnc" || warn "Kein aktiver VNC-Service sichtbar."

  echo
  info "Tailscale Status:"
  command -v tailscale >/dev/null 2>&1 && tailscale status || warn "Tailscale nicht installiert/eingeloggt."
}

ensure_nmcli() {
  if ! command -v nmcli >/dev/null 2>&1; then
    apt_install network-manager
  fi
  systemctl enable --now NetworkManager
}

network_test() {
  local gw="${1:-}"
  echo
  info "Netzwerk-Test:"
  ip -br addr || true
  nmcli -t -f NAME,DEVICE,TYPE,STATE con show --active || true
  [[ -n "$gw" ]] && { ping -c 2 -W 2 "$gw" >/dev/null 2>&1 && say "Gateway erreichbar: $gw" || warn "Gateway nicht erreichbar: $gw"; }
  ping -c 2 -W 2 1.1.1.1 >/dev/null 2>&1 && say "Internet-IP erreichbar" || warn "Internet-IP nicht erreichbar"
  ping -c 2 -W 3 google.com >/dev/null 2>&1 && say "DNS funktioniert" || warn "DNS-Test fehlgeschlagen"
}

confirm_overwrite_connection() {
  local name="$1"
  if nmcli con show "$name" >/dev/null 2>&1; then
    read -r -p "Verbindung '${name}' existiert. Überschreiben? [y/N] " ans
    case "$ans" in y|Y|j|J) nmcli con delete "$name" || true ;; *) warn "Abgebrochen."; return 1 ;; esac
  fi
}

choose_dhcp_or_static() {
  echo "IP-Konfiguration:"
  echo "1) DHCP"
  echo "2) Statisch"
  read -r -p "Auswahl [1-2]: " mode
  [[ "$mode" == "2" ]] && echo "static" || echo "dhcp"
}

configure_wifi() {
  need_root
  ensure_nmcli
  info "Scanne WLAN-Netze..."
  nmcli dev wifi rescan || true
  sleep 2

  mapfile -t SSIDS < <(nmcli -t -f SSID,SIGNAL,SECURITY dev wifi list | awk -F: 'length($1)>0 {print $1 "  Signal:" $2 "  Security:" $3}' | awk '!seen[$0]++' | head -n 30)

  echo "Gefundene WLAN-Netze:"
  local i=1
  for item in "${SSIDS[@]}"; do echo "  $i) $item"; i=$((i+1)); done
  echo "  m) SSID manuell eingeben"

  read -r -p "SSID auswählen: " choice
  local ssid=""
  if [[ "$choice" == "m" || "$choice" == "M" ]]; then
    read -r -p "SSID: " ssid
  else
    local idx=$((choice-1))
    ssid="$(echo "${SSIDS[$idx]:-}" | sed 's/  Signal:.*$//')"
  fi

  [[ -z "$ssid" ]] && { err "Keine SSID ausgewählt."; return 1; }

  read -r -s -p "WLAN-Passwort für '${ssid}' eingeben: " wifi_pass
  echo

  local con="mosque-wifi"
  confirm_overwrite_connection "$con" || return 1

  local mode
  mode="$(choose_dhcp_or_static)"

  nmcli con add type wifi ifname "*" con-name "$con" ssid "$ssid"
  nmcli con modify "$con" wifi-sec.key-mgmt wpa-psk wifi-sec.psk "$wifi_pass"

  local gw=""
  if [[ "$mode" == "static" ]]; then
    read -r -p "IP-Adresse mit CIDR, z. B. 192.168.1.50/24: " ipcidr
    read -r -p "Gateway, z. B. 192.168.1.1: " gw
    read -r -p "DNS, z. B. 1.1.1.1 8.8.8.8: " dns
    nmcli con modify "$con" ipv4.method manual ipv4.addresses "$ipcidr" ipv4.gateway "$gw" ipv4.dns "$dns"
  else
    nmcli con modify "$con" ipv4.method auto
  fi

  nmcli con modify "$con" connection.autoconnect yes
  nmcli con up "$con"
  say "WLAN konfiguriert."
  network_test "$gw"
}

detect_ethernet_interface() {
  ip -o link show | awk -F': ' '{print $2}' | grep -E '^(eth|end|enx|eno|ens)' | head -n1 || true
}

configure_ethernet() {
  need_root
  ensure_nmcli

  local iface
  iface="$(detect_ethernet_interface)"
  [[ -z "$iface" ]] && { err "Kein Ethernet-Interface gefunden."; ip -br link; return 1; }

  local con="mosque-ethernet"
  confirm_overwrite_connection "$con" || return 1

  local mode
  mode="$(choose_dhcp_or_static)"

  nmcli con add type ethernet ifname "$iface" con-name "$con"

  local gw=""
  if [[ "$mode" == "static" ]]; then
    read -r -p "IP-Adresse mit CIDR, z. B. 192.168.1.50/24: " ipcidr
    read -r -p "Gateway, z. B. 192.168.1.1: " gw
    read -r -p "DNS, z. B. 1.1.1.1 8.8.8.8: " dns
    nmcli con modify "$con" ipv4.method manual ipv4.addresses "$ipcidr" ipv4.gateway "$gw" ipv4.dns "$dns"
  else
    nmcli con modify "$con" ipv4.method auto
  fi

  nmcli con modify "$con" connection.autoconnect yes
  nmcli con up "$con"
  say "Ethernet konfiguriert."
  network_test "$gw"
}

network_menu() {
  while true; do
    echo
    echo "========================================"
    echo " Netzwerk konfigurieren"
    echo "========================================"
    echo "1) WLAN konfigurieren"
    echo "2) Ethernet konfigurieren"
    echo "3) Netzwerkstatus anzeigen"
    echo "4) Zurück"
    read -r -p "Auswahl [1-4]: " n
    case "$n" in
      1) configure_wifi; pause ;;
      2) configure_ethernet; pause ;;
      3) network_test ""; pause ;;
      4) return 0 ;;
      *) warn "Ungültige Auswahl." ;;
    esac
  done
}

kiosk_diagnose() {
  need_root
  echo
  info "Kiosk Diagnose"
  echo "User: $KIOSK_USER"
  echo "Home: $KIOSK_HOME"
  echo "App URL: $APP_URL"

  echo
  echo "---- systemctl status mosque-kiosk ----"
  systemctl status mosque-kiosk --no-pager || true

  echo
  echo "---- journalctl -u mosque-kiosk -n 150 ----"
  journalctl -u mosque-kiosk -n 150 --no-pager || true

  echo
  echo "---- kiosk.log ----"
  tail -n 200 "$LOG_DIR/kiosk.log" 2>/dev/null || warn "Keine kiosk.log"

  echo
  echo "---- watchdog.log ----"
  tail -n 120 "$LOG_DIR/watchdog.log" 2>/dev/null || warn "Keine watchdog.log"

  echo
  echo "---- Prozesse ----"
  pgrep -a epiphany || true
  pgrep -a WebKit || true
  ps aux | grep -E "epiphany|WebKit|gnome" | grep -v grep || true

  echo
  echo "---- Browser Pfade ----"
  command -v epiphany-browser || true
  command -v epiphany || true

  echo
  echo "---- Session/X11 ----"
  echo "Shell XDG_SESSION_TYPE=${XDG_SESSION_TYPE:-<leer>}"
  who || true
  loginctl list-sessions || true
  local sid
  sid="$(loginctl list-sessions --no-legend 2>/dev/null | awk -v u="$KIOSK_USER" '$3==u {print $1; exit}' || true)"
  [[ -n "$sid" ]] && loginctl show-session "$sid" || warn "Keine Session für $KIOSK_USER gefunden"
  ls -la /tmp/.X11-unix 2>/dev/null || true

  echo
  echo "---- xdotool ----"
  runuser -u "$KIOSK_USER" -- env DISPLAY=:0 XAUTHORITY="${KIOSK_HOME}/.Xauthority" XDG_RUNTIME_DIR="/run/user/$(uid_of_kiosk_user)" xdotool getdisplaygeometry 2>&1 || true

  echo
  echo "---- curl ----"
  curl -fsS --max-time 8 "$APP_URL" >/dev/null && say "curl $APP_URL erfolgreich" || warn "curl $APP_URL fehlgeschlagen"

  warn "Wenn Wayland aktiv ist und F11 nicht greift: X11 aktivieren und rebooten."
}

epiphany_teststart() {
  need_root
  ensure_dirs

  info "Epiphany Teststart"
  if ! curl -fsS --max-time 8 "$APP_URL" >/dev/null 2>&1; then
    warn "Webserver nicht erreichbar. Starte mosque-client-web..."
    systemctl restart mosque-client-web.service || true
    sleep 3
  fi

  curl -fsS --max-time 8 "$APP_URL" >/dev/null 2>&1 || { err "Webserver weiter nicht erreichbar: $APP_URL"; return 1; }

  echo $(( $(date +%s) + 120 )) > "$STATE_DIR/watchdog-grace-until" || true
  systemctl stop mosque-kiosk-watchdog.timer >/dev/null 2>&1 || true

  read -r -p "Epiphany-Prozesse des Kiosk-Users für Test beenden? [y/N] " ans
  case "$ans" in
    y|Y|j|J) pkill -u "$(uid_of_kiosk_user)" -f "epiphany|epiphany-browser|WebKitWebProcess" >/dev/null 2>&1 || true ;;
    *) warn "Test ohne Prozessbeenden." ;;
  esac

  local browser
  browser="$(command -v epiphany-browser || command -v epiphany || true)"
  [[ -z "$browser" ]] && { err "Epiphany nicht gefunden."; return 1; }

  info "Starte als $KIOSK_USER: $browser $APP_URL"
  runuser -u "$KIOSK_USER" -- env \
    HOME="$KIOSK_HOME" \
    DISPLAY=:0 \
    XAUTHORITY="${KIOSK_HOME}/.Xauthority" \
    XDG_RUNTIME_DIR="/run/user/$(uid_of_kiosk_user)" \
    DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$(uid_of_kiosk_user)/bus" \
    "$browser" "$APP_URL" >/tmp/mosque-epiphany-test.log 2>&1 &

  sleep 8

  runuser -u "$KIOSK_USER" -- env DISPLAY=:0 XAUTHORITY="${KIOSK_HOME}/.Xauthority" XDG_RUNTIME_DIR="/run/user/$(uid_of_kiosk_user)" \
    xdotool search --onlyvisible --class "epiphany" windowactivate key F11 >/dev/null 2>&1 || \
    warn "F11 per xdotool nicht erfolgreich. Unter Wayland ist das erwartbar."

  if pgrep -u "$(uid_of_kiosk_user)" -f "epiphany|epiphany-browser|WebKitWebProcess" >/dev/null 2>&1; then
    say "Epiphany läuft nach Teststart."
  else
    err "Epiphany läuft nicht. Ausgabe:"
    cat /tmp/mosque-epiphany-test.log || true
  fi

  systemctl start mosque-kiosk-watchdog.timer >/dev/null 2>&1 || true
}

full_setup() {
  need_root
  require_debian_13
  # Pakete zuerst, damit ein Fehler dabei eine laufende Anzeige nicht berührt.
  install_base_packages
  install_browser
  cleanup_old_kiosk_install
  use_session_user
  ensure_dirs

  {
    echo "===== $(date -Is) Full Setup Trixie gestartet ====="
    echo "User: $KIOSK_USER"
    echo "Home: $KIOSK_HOME"
    echo "Client: $REPO_CLIENT_DIR"
  } >> "$LOG_DIR/setup.log"

  create_session
  enable_ssh
  enable_vnc
  install_tailscale
  deploy_client
  create_web_service
  create_kiosk_start_script
  create_kiosk_service
  create_watchdog
  create_updater
  create_nightly_reboot
  create_logrotate
  enable_services
  validate_kiosk

  echo
  say "Full Kiosk Setup abgeschlossen."
  echo "Jetzt neu starten, damit die neue Sitzung gilt:  reboot"
}

# Für kiosk/upgrade.sh: ohne Rückfragen, lässt SSH, VNC und Tailscale unverändert.
upgrade_setup() {
  need_root
  ensure_dirs
  # Pakete zuerst, damit ein Fehler dabei die laufende Anzeige nicht berührt.
  apt_install python3 curl openssh-client libglib2.0-bin xdotool x11-utils x11-xserver-utils unclutter logrotate
  cleanup_old_kiosk_install
  deploy_client
  create_web_service
  create_kiosk_start_script
  create_kiosk_service
  create_desktop_autostart
  create_watchdog
  create_updater
  create_nightly_reboot
  create_logrotate
  enable_services
}

status_menu() {
  validate_kiosk
  network_test ""
}

main_menu() {
  need_root
  while true; do
    echo
    echo "========================================"
    echo " Mosque Raspberry Pi Kiosk Setup"
    echo " Debian 13 auf PC und Raspberry Pi"
    echo "========================================"
    echo "User:       $KIOSK_USER"
    echo "Client:     $REPO_CLIENT_DIR"
    echo "Ziel:       $APP_DIR"
    echo
    echo "1) Full Kiosk Setup ausführen"
    echo "2) Nur Netzwerk konfigurieren"
    echo "3) Status anzeigen"
    echo "4) Kiosk Diagnose"
    echo "5) Epiphany Teststart"
    echo "6) Beenden"
    read -r -p "Auswahl [1-6]: " choice

    case "$choice" in
      1) full_setup; pause ;;
      2) network_menu ;;
      3) status_menu; pause ;;
      4) kiosk_diagnose; pause ;;
      5) epiphany_teststart; pause ;;
      6) exit 0 ;;
      *) warn "Ungültige Auswahl." ;;
    esac
  done
}

case "${1:-}" in
  "") main_menu ;;
  --upgrade) upgrade_setup ;;
  *) err "Unbekannte Option: $1"; exit 1 ;;
esac
