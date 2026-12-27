#!/usr/bin/env bash
# Richtet VNC für den echten Bildschirm unter X11 ein. Das Display läuft dabei weiter.
#
#   sudo bash setup-vnc.sh          nur über SSH erreichbar
#   sudo bash setup-vnc.sh --lan    direkt über IP-Adresse:5900 erreichbar, unverschlüsselt
#
# wayvnc kann nur Wayland und zeigt unter X11 ein graues Bild. x11vnc ersetzt es.
set -Eeuo pipefail

UNIT="/etc/systemd/system/x11vnc.service"
PASS="/etc/x11vnc.pass"
START="/usr/local/lib/mosque-kiosk/x11vnc-start"

info() { echo -e "\033[1;34m[INFO]\033[0m $*"; }
ok() { echo -e "\033[1;32m[OK]\033[0m $*"; }
die() { echo -e "\033[1;31m[FEHLER]\033[0m $*" >&2; exit 1; }

LAN=0
AFTER_REBOOT=0
case "${1:-}" in
  "") ;;
  --lan) LAN=1 ;;
  --after-reboot) AFTER_REBOOT=1 ;;  # vom Kiosk-Setup: X11 läuft erst nach dem Neustart
  *) die "Unbekannte Option: $1" ;;
esac
[[ "$EUID" -eq 0 ]] || die "Bitte als root starten: sudo bash $0"

if [[ "$AFTER_REBOOT" == 0 ]]; then
for session in $(loginctl list-sessions --no-legend 2>/dev/null | awk '{print $1}'); do
  if [[ "$(loginctl show-session "$session" -p Type --value 2>/dev/null)" == wayland ]]; then
    die "Hier läuft Wayland. Dafür ist wayvnc richtig. Das Kiosk-Display braucht X11: raspi-config, Advanced Options, Wayland, X11."
  fi
done
if systemctl is-active --quiet vncserver-x11-serviced.service; then
  ok "RealVNC läuft schon und zeigt den echten Bildschirm. Nichts geändert."
  exit 0
fi
fi

if ! command -v x11vnc >/dev/null; then
  info "Installiere x11vnc..."
  apt-get update -qq
  DEBIAN_FRONTEND=noninteractive apt-get install -y -qq x11vnc >/dev/null
fi

if [[ ! -s "$PASS" ]]; then
  info "Vergib ein VNC-Passwort. Es zählen nur die ersten 8 Zeichen. Die Frage danach mit y bestätigen."
  (umask 077; x11vnc -storepasswd "$PASS")
  [[ -s "$PASS" ]] || die "Es wurde kein Passwort gespeichert."
  chmod 600 "$PASS"
fi

old=()
for service in wayvnc.service wayvnc-control.service; do
  if systemctl is-active --quiet "$service"; then old+=("$service"); fi
done
if [[ "${#old[@]}" -gt 0 ]]; then
  info "Schalte ${old[*]} ab..."
  systemctl disable --now "${old[@]}" >/dev/null 2>&1
fi

# Die Zugriffsdatei steht in der Befehlszeile von Xorg. x11vnc selbst rät sie nur unzuverlässig.
mkdir -p "$(dirname "$START")"
scope="-localhost"
if [[ "$LAN" == 1 ]]; then scope=""; fi
# Ein erneutes Kiosk-Setup lässt einen mit --lan geöffneten Zugang offen.
if [[ "$AFTER_REBOOT" == 1 && -f "$START" ]] && ! grep -- -localhost "$START" >/dev/null; then scope=""; fi
cat >"$START" <<'EOF'
#!/bin/sh
auth="$(pgrep -a '^X(org|vfb)$' | sed -n 's/.* -auth \([^ ]*\).*/\1/p' | head -n1)"
exec x11vnc -display :0 -auth "${auth:-guess}" -forever -shared @SCOPE@ -no6 -rfbport 5900 -rfbauth /etc/x11vnc.pass
EOF
sed -i "s/ @SCOPE@/${scope:+ $scope}/" "$START"
chmod 755 "$START"

cat >"$UNIT" <<EOF
[Unit]
Description=VNC für den echten Bildschirm (X11)
After=display-manager.service

[Service]
ExecStart=${START}
Restart=always
RestartSec=10

[Install]
WantedBy=graphical.target
EOF
systemctl daemon-reload
systemctl enable x11vnc.service >/dev/null 2>&1
if [[ "$AFTER_REBOOT" == 1 ]]; then
  systemctl disable vncserver-x11-serviced.service >/dev/null 2>&1 || true
  ok "VNC eingerichtet, aktiv nach dem Neustart."
  exit 0
fi
systemctl restart x11vnc.service

for _ in $(seq 15); do
  sleep 1
  if ss -ltnp | grep -E ':5900 .*x11vnc' >/dev/null; then
    ok "VNC zeigt jetzt den echten Bildschirm."
    address="$(hostname -I 2>/dev/null | awk '{print $1}')"
    if [[ "$LAN" == 1 ]]; then
      echo "     Im VNC-Programm öffnen:  ${address}:5900"
    else
      echo "     Auf deinem Rechner:  ssh -L 5901:localhost:5900 ${SUDO_USER:-BENUTZER}@${address}"
      echo "     Fenster offen lassen und im VNC-Programm öffnen:  localhost:5901"
    fi
    exit 0
  fi
done

journalctl -u x11vnc -n 20 --no-pager || true
systemctl disable --now x11vnc.service >/dev/null 2>&1 || true
rm -f "$UNIT" "$START"
systemctl daemon-reload
if [[ "${#old[@]}" -gt 0 ]]; then systemctl enable --now "${old[@]}" >/dev/null 2>&1 || true; fi
die "x11vnc startet nicht. Die vorherigen VNC-Dienste sind wieder aktiv."
