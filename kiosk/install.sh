#!/usr/bin/env bash
# Macht aus einem Gerät mit Debian 13 (PC oder Raspberry Pi 4/5) eine reine Gebetszeiten-Anzeige.
# Es startet ohne Anmeldung, Desktop und Browseroberfläche direkt in die Anzeige.
#
#   ./kiosk/install.sh              neu einrichten oder Einstellungen ändern
#   ./kiosk/install.sh vnc          VNC-Passwort setzen, erreichbar über SSH
#   ./kiosk/install.sh vnc --lan    VNC-Passwort setzen, erreichbar über IP-Adresse:5900
#   ./kiosk/install.sh status       Zustand und Gerätecode zeigen
#
# Als root ausführen. Ältere Geräte stellt kiosk/upgrade.sh um.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CLIENT_DIR="$(dirname "$HERE")/client"
ROOT=/opt/mosque
LIB=/usr/local/lib/mosque-kiosk
CONFIG=/etc/mosque-kiosk
UNITS=/etc/systemd/system
VNC_PASS=/etc/x11vnc.pass
SERVICES=(mosque-firewall.service mosque-web.service mosque-display.service)
TIMERS=(mosque-updater.timer mosque-reboot.timer)

info() { echo -e "\033[1;34m[INFO]\033[0m $*"; }
ok() { echo -e "\033[1;32m[OK]\033[0m $*"; }
warn() { echo -e "\033[1;33m[HINWEIS]\033[0m $*"; }
die() { echo -e "\033[1;31m[FEHLER]\033[0m $*" >&2; exit 1; }
json() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1], encoding="utf-8")).get(sys.argv[2], ""))' "$1" "$2" 2>/dev/null || true; }

check_system() {
  local id version
  [[ "$EUID" -eq 0 ]] || die "Bitte als root starten: mit sudo, oder zuerst mit su - zu root wechseln."
  id="$(. /etc/os-release; echo "${ID:-}")"
  version="$(. /etc/os-release; echo "${VERSION_ID:-}")"
  [[ "$version" == 13 && ( "$id" == debian || "$id" == raspbian ) ]] || die "Gebraucht wird Debian 13 (Trixie). Gefunden: ${id} ${version}"
  check_wifi
}

# Manche Desktops speichern das WLAN-Passwort nur im Benutzerkonto. Ohne Desktop käme das Gerät dann nicht mehr ins Netz.
check_wifi() {
  local name type
  command -v nmcli >/dev/null || return 0
  while IFS=: read -r name type; do
    [[ "$type" == 802-11-wireless ]] || continue
    if [[ "$(nmcli -g 802-11-wireless-security.psk-flags connection show "$name" 2>/dev/null | cut -d' ' -f1)" == [12]* || -n "$(nmcli -g connection.permissions connection show "$name" 2>/dev/null)" ]]; then
      die "Das WLAN-Passwort für '${name}' liegt nur im Benutzerkonto. Speichere es zuerst für das ganze Gerät:
         nmcli connection modify \"${name}\" connection.permissions '' wifi-sec.psk-flags 0 wifi-sec.psk 'WLAN-PASSWORT'"
    fi
  done < <(nmcli -t -f NAME,TYPE connection show --active 2>/dev/null)
}

install_packages() {
  local time_sync=()
  info "Installiere Pakete..."
  export DEBIAN_FRONTEND=noninteractive
  apt-get update -qq
  [[ "$(dpkg-query -W -f '${db:Status-Status} ' chrony ntpsec systemd-timesyncd 2>/dev/null || true)" == *"installed "* ]] || time_sync=(systemd-timesyncd)
  apt-get install -y -qq --no-install-recommends \
    ca-certificates curl procps python3 openssh-client openssh-server nftables x11vnc "${time_sync[@]}" \
    xserver-xorg-core xinit xauth x11-xserver-utils libgl1-mesa-dri libpam-systemd dbus-user-session \
    python3-gi gir1.2-gtk-4.0 gir1.2-webkit-6.0 fonts-dejavu-core fonts-noto-core >/dev/null
  # Der Dienst des Pakets würde sonst /etc/nftables.conf laden und fremde Regeln löschen.
  systemctl disable nftables.service >/dev/null 2>&1 || true
}

create_users() {
  id mosque >/dev/null 2>&1 || useradd --system --create-home --home-dir /var/lib/mosque --shell /usr/sbin/nologin mosque
  id mosque-update >/dev/null 2>&1 || useradd --system --home-dir /var/lib/mosque-updater --shell /usr/sbin/nologin mosque-update
}

ask() {
  local label="$1" default="$2" answer=""
  if [[ -t 0 ]]; then read -r -p "${label} [${default}]: " answer; fi
  echo "${answer:-$default}"
}

# Fragt nur nach, wenn jemand am Terminal sitzt. Sonst bleiben die bisherigen Werte.
install_client() {
  local old="" release api client lang logo resolution
  for old in "$ROOT/current/config.json" /opt/mosque-client/config.json "$CLIENT_DIR/config.json"; do
    [[ -f "$old" ]] && break
  done
  api="$(ask "Server-URL" "$(json "$old" apiBase)")"
  client="$(ask "Moschee (Client-ID)" "$(json "$old" clientId)")"
  lang="$(ask "Startsprache tr/de" "$(json "$old" lang)")"
  logo=ja
  [[ "$(json "$old" logo)" != False ]] || logo=nein
  logo="$(ask "Löwen-Logo unten rechts zeigen ja/nein" "$logo")"
  resolution="$(json "$old" resolution)"
  resolution="$(ask "Auflösung 1080p/4k" "${resolution:-1080p}")"
  if [[ "$(curl -sS -o /dev/null -w '%{http_code}' --max-time 10 "$api/version/$client" 2>/dev/null)" == 404 ]]; then
    warn "Der Server kennt die Client-ID '${client}' nicht. Sie steht in der Verwaltung bei der Moschee. Zum Ändern das Skript noch einmal starten."
  fi

  release="$ROOT/releases/setup-$(date +%Y%m%d-%H%M%S)"
  mkdir -p "$release"
  cp -R "$CLIENT_DIR/." "$release/"
  python3 - "$release" "$api" "$client" "$lang" "$logo" "$resolution" <<'PY'
import json, sys, time
release, api, client, lang, logo, resolution = sys.argv[1:]
version = json.load(open(release + "/version.json", encoding="utf-8"))["version"]
with open(release + "/config.json", "w", encoding="utf-8") as file:
    json.dump({"apiBase": api, "clientId": client, "lang": lang, "logo": not logo.strip().lower().startswith("n"), "resolution": "4k" if resolution.strip().lower().startswith("4") else "1080p", "assetVersion": f"{version}-{int(time.time())}"}, file, ensure_ascii=False, indent=2)
PY
  chmod -R u+rwX,go+rX "$release"
  rm -f "$ROOT/restart-browser"
  ln -sfn "$release" "$ROOT/current.neu"
  mv -T "$ROOT/current.neu" "$ROOT/current"
  chown -Rh mosque-update:mosque-update "$ROOT"
  ok "Anzeige installiert: ${client} über ${api}"
}

install_system() {
  local ports
  install -d "$LIB" "$CONFIG" /etc/X11/xorg.conf.d /etc/systemd/logind.conf.d
  install -m 755 "$HERE/webserver.py" "$HERE/updater.py" "$HERE/display.py" "$HERE/system/display-start" "$HERE/system/vnc-start" "$LIB/"
  install -m 644 "$HERE"/system/*.service "$HERE"/system/*.timer "$UNITS/"
  install -m 644 "$HERE/system/xorg.conf" /etc/X11/xorg.conf.d/90-mosquescreen.conf
  if grep -qs "Raspberry Pi" /proc/device-tree/model && ! grep -rqs vc4 /etc/X11/xorg.conf.d /usr/share/X11/xorg.conf.d; then
    install -m 644 "$HERE/system/xorg-raspberry.conf" /etc/X11/xorg.conf.d/91-mosquescreen-vc4.conf
  fi
  ports="$(/usr/sbin/sshd -T 2>/dev/null | sed -n 's/^port //p' | sort -u | paste -sd, || true)"
  sed "s/@SSH_PORTS@/${ports:-22}/" "$HERE/system/firewall.nft" >"$CONFIG/firewall.nft"
  /usr/sbin/nft -c -f "$CONFIG/firewall.nft" || die "Die Firewall-Regeln sind ungültig."
  [[ -f "$CONFIG/updater.json" ]] || echo '{}' >"$CONFIG/updater.json"
  if [[ -f "$HERE/allowed_signers" ]]; then
    install -m 644 "$HERE/allowed_signers" "$CONFIG/allowed_signers"
  else
    warn "kiosk/allowed_signers fehlt. Ohne den Schlüssel installiert das Gerät keine Fernupdates."
  fi
  # Kernelmeldungen nur ins Protokoll, nicht auf den Fernseher
  echo 'kernel.printk = 3 4 1 3' >/etc/sysctl.d/90-mosquescreen.conf
  sysctl -q -p /etc/sysctl.d/90-mosquescreen.conf || true
  # Keine Text-Anmeldung am Fernseher und keine Reaktion auf Tasten
  printf '[Login]\nNAutoVTs=0\nReserveVT=0\nHandleSuspendKey=ignore\nHandleHibernateKey=ignore\nHandleLidSwitch=ignore\nHandleLidSwitchExternalPower=ignore\n' >/etc/systemd/logind.conf.d/mosquescreen.conf
}

# Entfernt die Dienste der früheren Version mit Epiphany.
remove_old() {
  local unit
  for unit in mosque-kiosk-watchdog.timer mosque-nightly-reboot.timer mosque-kiosk.service mosque-client-web.service x11vnc.service wayvnc.service wayvnc-control.service vncserver-x11-serviced.service; do
    systemctl disable --now "$unit" >/dev/null 2>&1 || true
  done
  rm -f "$UNITS"/mosque-kiosk.service "$UNITS"/mosque-client-web.service "$UNITS"/mosque-kiosk-watchdog.* "$UNITS"/mosque-nightly-reboot.* "$UNITS"/x11vnc.service \
    /usr/local/bin/mosque-kiosk-start /usr/local/bin/mosque-kiosk-watchdog /etc/logrotate.d/mosque-kiosk /tmp/mosque-kiosk.lock
  if [[ -f "$LIB/x11vnc-start" ]]; then
    # Einen bisher direkt erreichbaren VNC-Zugang so lassen
    grep -q -- -localhost "$LIB/x11vnc-start" || touch "$CONFIG/vnc-lan"
    rm -f "$LIB/x11vnc-start"
  fi
}

# Beendet einen laufenden Desktop und zeigt die Anzeige. Dauerhaft wird das erst mit make_permanent.
start_display() {
  systemctl daemon-reload
  systemctl stop display-manager.service >/dev/null 2>&1 || true
  systemctl enable "${SERVICES[@]}" "${TIMERS[@]}" >/dev/null 2>&1
  systemctl restart "${SERVICES[@]}"
  systemctl restart "${TIMERS[@]}"
  systemctl start mosque-updater.service || warn "Der Server ist gerade nicht erreichbar. Das Gerät versucht es alle 10 Minuten."
  if [[ -s "$VNC_PASS" ]]; then systemctl enable --now mosque-vnc.service >/dev/null 2>&1; fi
}

# Schwarzer Start ohne Meldungen, kein Desktop mehr.
make_permanent() {
  local unit file line word
  systemctl set-default multi-user.target >/dev/null 2>&1
  for unit in lightdm gdm gdm3 sddm greetd; do systemctl disable "$unit.service" >/dev/null 2>&1 || true; done
  systemctl disable display-manager.service >/dev/null 2>&1 || true
  rm -f "$UNITS/display-manager.service"
  systemctl mask getty@tty1.service sleep.target suspend.target hibernate.target hybrid-sleep.target ctrl-alt-del.target >/dev/null 2>&1

  local -a quiet=(quiet loglevel=3 vt.global_cursor_default=0 systemd.show_status=false rd.udev.log_level=3)
  for file in /boot/firmware/cmdline.txt /boot/cmdline.txt; do
    [[ -f "$file" && ! -L "$file" ]] && grep -q 'root=' "$file" || continue
    [[ -f "$file.vor-mosquescreen" ]] || cp "$file" "$file.vor-mosquescreen"
    line="$(head -n1 "$file" | sed -E 's/(^| )splash( |$)/ /g; s/console=tty1/console=tty3/')"
    for word in "${quiet[@]}" logo.nologo; do [[ " $line " == *" ${word} "* ]] || line+=" $word"; done
    echo "$line" | tr -s ' ' >"$file.neu"
    mv "$file.neu" "$file"
  done
  if [[ -f /boot/firmware/config.txt ]] && ! grep -q '^disable_splash=1' /boot/firmware/config.txt; then
    printf '\n[all]\ndisable_splash=1\n' >>/boot/firmware/config.txt
  fi
  if [[ -d /etc/default/grub.d || -f /etc/default/grub ]] && command -v update-grub >/dev/null; then
    mkdir -p /etc/default/grub.d
    printf '%s\n' "GRUB_TIMEOUT=1" "GRUB_TIMEOUT_STYLE=hidden" "GRUB_CMDLINE_LINUX_DEFAULT=\"${quiet[*]}\"" >/etc/default/grub.d/90-mosquescreen.cfg
    # GRUB schreibt „Loading Linux“ auf den Bildschirm. Schwarz auf Schwarz ist es unsichtbar, das Menü (Esc) bleibt lesbar.
    printf '%s\n' '#!/bin/sh' 'echo "set color_normal=black/black"' 'echo "set menu_color_normal=white/black"' 'echo "set menu_color_highlight=black/light-gray"' >/etc/grub.d/06_mosquescreen
    chmod 755 /etc/grub.d/06_mosquescreen
    update-grub >/dev/null 2>&1 || warn "update-grub ist fehlgeschlagen. Der Start zeigt weiter Meldungen."
  fi
  ok "Das Gerät startet ab jetzt ohne Meldungen direkt in die Anzeige."
}

set_vnc() {
  case "${1:-}" in
    --lan) touch "$CONFIG/vnc-lan" ;;
    "") rm -f "$CONFIG/vnc-lan" ;;
    *) die "Unbekannte Option: $1" ;;
  esac
  info "Vergib ein VNC-Passwort. Es zählen nur die ersten 8 Zeichen. Die Frage danach mit y bestätigen."
  (umask 077; x11vnc -storepasswd "$VNC_PASS")
  [[ -s "$VNC_PASS" ]] || die "Es wurde kein Passwort gespeichert."
  chmod 600 "$VNC_PASS"
  systemctl enable mosque-vnc.service >/dev/null 2>&1
  systemctl restart mosque-vnc.service
  ok "VNC ist an, nur zum Ansehen."
}

status() {
  local unit code
  for unit in "${SERVICES[@]}" "${TIMERS[@]}" mosque-vnc.service ssh.service tailscaled.service; do
    printf '  %-26s %s\n' "$unit" "$(systemctl is-active "$unit" 2>/dev/null || true)"
  done
  echo "  Version:    $(json "$ROOT/current/version.json" version)"
  echo "  Moschee:    $(json "$ROOT/current/config.json" clientId)"
  echo "  Im Browser: $(curl -fsS --max-time 3 http://localhost:5173/_status 2>/dev/null || echo "keine Antwort")"
  code="$(json /var/lib/mosque-updater/state.json code)"
  echo "  Gerätecode: ${code:-noch keiner, das Gerät hatte noch keinen Kontakt zum Server}"
}

install_all() {
  install_packages
  create_users
  remove_old
  install_client
  install_system
  start_display
}

case "${1:-}" in
  "")
    check_system
    install_all
    make_permanent
    [[ -s "$VNC_PASS" || ! -t 0 ]] || set_vnc
    status
    echo
    ok "Fertig. Vergleiche den Gerätecode in der Verwaltung und bestätige das Gerät."
    echo "     Fernzugriff über Tailscale: curl -fsSL https://tailscale.com/install.sh | sh && tailscale up --ssh"
    ;;
  vnc) check_system; set_vnc "${2:-}" ;;
  status) status ;;
  --upgrade) check_system; install_all ;;           # aufgerufen von upgrade.sh, vor der Kontrolle
  --make-permanent) check_system; make_permanent ;;  # aufgerufen von upgrade.sh, nach der Kontrolle
  *) sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
