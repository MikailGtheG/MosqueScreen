#!/usr/bin/env bash
# Prüft die Einrichtung unter Debian 13. Verändert das System, also nur in einem Container ausführen:
#   docker run --rm -v "$PWD:/repo" debian:13 bash /repo/tests/test_install.sh
set -Eeuo pipefail
[[ "$EUID" -eq 0 && -n "${CONTAINER_TEST:-}" ]] || { echo "Nur im Container mit CONTAINER_TEST=1 ausführen."; exit 1; }

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WORK="$(mktemp -d)"
chmod 755 "$WORK"
fail() {
  echo "FEHLER: $*"
  tail -n 40 "$WORK/log/kiosk.log" 2>/dev/null || true
  exit 1
}
step() { echo; echo "== $*"; }

# Im Container läuft kein systemd.
mkdir "$WORK/bin"
printf '#!/bin/sh\nexit 0\n' | tee "$WORK/bin/systemctl" >"$WORK/bin/loginctl"
chmod +x "$WORK/bin/"*
export PATH="$WORK/bin:$PATH" DEBIAN_FRONTEND=noninteractive

# Wie auf einem frischen Gerät, ohne Reste einer früheren Einrichtung
rm -f /etc/systemd/system/mosque-*.service

# Das Setup ohne die Menüauswahl am Ende laden
sed '/^case "\${1:-}" in$/,$d' "$REPO/kiosk/setup-kiosk.sh" >"$WORK/setup.sh"
sed -i "s#^SCRIPT_DIR=.*#SCRIPT_DIR=$REPO/kiosk#" "$WORK/setup.sh"
# shellcheck source=/dev/null
source "$WORK/setup.sh"
trap - ERR
trap 'pkill -u mosque; kill $(jobs -p) 2>/dev/null; rm -rf "$WORK"' EXIT

step "Pakete"
[[ -n "${SKIP_PACKAGES:-}" ]] || { require_debian_13; install_base_packages; install_browser; apt-get install -y xvfb ffmpeg python3-pil libgl1-mesa-dri >/dev/null; }

setting() { lightdm --show-config 2>&1 | sed -n "s/.*[[:space:]]$1=//p" | tail -n1; }
check_session() {
  use_session_user
  create_session
  [[ "$KIOSK_USER" == mosque && "$KIOSK_HOME" == /home/mosque ]] || fail "falscher Benutzer: $KIOSK_USER"
  [[ "$(setting autologin-user)" == mosque ]] || fail "autologin-user=$(setting autologin-user)"
  [[ "$(setting autologin-session)" == mosquescreen ]] || fail "autologin-session=$(setting autologin-session)"
  [[ "$(cat /etc/X11/default-display-manager)" == /usr/sbin/lightdm ]] || fail "falscher Anmeldebildschirm"
  [[ -x "$(sed -n 's/^Exec=//p' /usr/share/xsessions/mosquescreen.desktop)" ]] || fail "Sitzung lässt sich nicht starten"
  ! id -nG mosque | grep -wE 'sudo|adm|root' || fail "mosque hat zu viele Rechte"
  echo "ok"
}

step "Debian ohne Desktop"
check_session

step "Raspberry Pi OS mit Wayland, Anzeige bisher unter pi"
id pi >/dev/null 2>&1 || useradd -m pi
mkdir -p /home/pi/.config/autostart
touch /home/pi/.config/autostart/mosque-kiosk.desktop
printf '[LightDM]\n[Seat:*]\ngreeter-session=pi-greeter-labwc\nautologin-user=pi\nautologin-session=rpd-labwc\nuser-session=rpd-labwc\n' >/etc/lightdm/lightdm.conf
KIOSK_USER=pi KIOSK_HOME=/home/pi
check_session
[[ ! -e /home/pi/.config/autostart/mosque-kiosk.desktop ]] || fail "alter Autostart ist noch da"
grep -q '^autologin-user=pi' /etc/lightdm/lightdm.conf.vor-mosquescreen || fail "keine Sicherung der lightdm.conf"

step "PC mit GNOME und GDM, zweiter Durchlauf"
echo /usr/sbin/gdm3 >/etc/X11/default-display-manager
check_session

step "Anzeige mit $(epiphany-browser --version)"
python3 -I "$REPO/kiosk/webserver.py" "$REPO/client" 5173 2>/dev/null &
LOG_DIR="$WORK/log" STATE_DIR="$WORK/state" KIOSK_START_SCRIPT="$WORK/start.sh" KIOSK_LOCK="$WORK/state/lock"
mkdir -p "$LOG_DIR" "$STATE_DIR"
chown mosque "$LOG_DIR" "$STATE_DIR"
create_kiosk_start_script
Xvfb :0 -screen 0 1920x1080x24 >/dev/null 2>&1 &
sleep 2
run_dir="/run/user/$(id -u mosque)"
install -d -m 700 -o mosque "$run_dir"
as_mosque() { runuser -u mosque -- env HOME=/home/mosque DISPLAY=:0 XDG_RUNTIME_DIR="$run_dir" no_proxy='*' WEBKIT_DISABLE_SANDBOX_THIS_IS_DANGEROUS=1 LIBGL_ALWAYS_SOFTWARE=1 GSK_RENDERER=cairo "$@"; }
as_mosque /usr/bin/openbox >/dev/null 2>&1 &
as_mosque dbus-daemon --session --address="unix:path=$run_dir/bus" --nofork >/dev/null 2>&1 &
sleep 2
as_mosque bash "$KIOSK_START_SCRIPT" >/dev/null 2>&1 &

# Helle Leiste oben heißt: Epiphany zeigt die Adresszeile. Die Anzeige selbst ist dort dunkel.
bar_visible() {
  ffmpeg -y -loglevel error -f x11grab -video_size 1920x1080 -i :0 -frames:v 1 "$WORK/$1.png"
  python3 -c "import sys; from PIL import Image; p = Image.open(sys.argv[1]).convert('RGB').getpixel((300, 20)); print(sys.argv[1].rsplit('/')[-1], p); sys.exit(sum(p) < 450)" "$WORK/$1.png"
}
# Cursor in die Adresszeile setzen, wie es auf echten Geräten nach dem Start vorkam
seen=0
for _ in $(seq 60); do
  if DISPLAY=:0 xdotool search --onlyvisible --class epiphany >/dev/null 2>&1; then
    DISPLAY=:0 xdotool key ctrl+l
    sleep 0.5
    if bar_visible vorher; then seen=1; break; fi
  fi
  sleep 0.5
done
[[ "$seen" == 1 ]] || fail "Der Test konnte die Adresszeile nicht einblenden"
sleep 45
grep -q "Vollbild aktiv" "$LOG_DIR/kiosk.log" || fail "kein Vollbild"
if bar_visible nachher; then fail "Die Leiste von Epiphany ist noch sichtbar"; fi
echo
echo "Alles bestanden."
