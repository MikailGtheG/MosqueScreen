"""Richtet eine virtuelle Maschine mit Debian 13 ein, startet sie neu und prüft den Bildschirm.

Braucht KVM, qemu-system-x86, cloud-image-utils, php und Pillow:
  python3 tests/test_device.py debian-13-generic-amd64.qcow2
"""
import http.server
import json
import os
import socket
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from functools import partial
from pathlib import Path

from PIL import Image

import test_server

REPO = Path(__file__).resolve().parent.parent
BASE = Path(sys.argv.pop(1)).resolve() if len(sys.argv) > 1 and sys.argv[1].endswith(".qcow2") else None
SHOTS = REPO / "dist" / "bildschirm"
API_PORT, FILE_PORT = test_server.PORT, 18099


class Quiet(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass


class Machine:
    def __init__(self, name, folder):
        self.name, self.folder, self.shots = name, folder, 0
        run = partial(subprocess.run, check=True, stdout=subprocess.DEVNULL)
        run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", folder / "key"])
        run(["qemu-img", "create", "-q", "-f", "qcow2", "-b", BASE, "-F", "qcow2", folder / "disk", "12G"])
        (folder / "user-data").write_text("#cloud-config\nhostname: testgeraet\ndisable_root: false\nssh_authorized_keys:\n  - " + (folder / "key.pub").read_text())
        (folder / "meta-data").write_text("instance-id: test\n")
        run(["cloud-localds", folder / "seed", folder / "user-data", folder / "meta-data"])
        with socket.socket() as free:
            free.bind(("127.0.0.1", 0))
            self.port = free.getsockname()[1]
        self.process = subprocess.Popen([
            "qemu-system-x86_64", "-enable-kvm", "-cpu", "host", "-smp", "3", "-m", "3072", "-vga", "none", "-device", "virtio-vga,xres=3840,yres=2160" if name == "new_device" else "virtio-vga,xres=1920,yres=1080",
            "-display", "none", "-drive", f"file={folder / 'disk'},if=virtio", "-drive", f"file={folder / 'seed'},if=virtio,format=raw",
            "-nic", f"user,model=virtio,hostfwd=tcp:127.0.0.1:{self.port}-:22", "-qmp", f"unix:{folder / 'qmp'},server=on,wait=off", "-usb", "-device", "usb-kbd"])
        for _ in range(50):
            if (folder / "qmp").exists():
                break
            time.sleep(0.1)
        self.qmp = socket.socket(socket.AF_UNIX)
        self.qmp.connect(str(folder / "qmp"))
        self.reader = self.qmp.makefile()
        self.reader.readline()
        self.command("qmp_capabilities")
        self.wait_for_ssh()

    def command(self, name, **arguments):
        self.qmp.sendall(json.dumps({"execute": name, "arguments": arguments}).encode())
        while True:
            answer = json.loads(self.reader.readline())
            if "return" in answer or "error" in answer:
                return answer

    def ssh(self, command, check=True, timeout=900, stdin=None):
        result = subprocess.run(["ssh", "-q", "-i", self.folder / "key", "-p", str(self.port), "-o", "StrictHostKeyChecking=no", "-o", "UserKnownHostsFile=/dev/null",
                                 "-o", "ConnectTimeout=5", "root@127.0.0.1", command], stdin=stdin or subprocess.DEVNULL, capture_output=True, text=True, timeout=timeout)
        if check and result.returncode:
            raise AssertionError(f"{command}\n{result.stdout[-6000:]}\n{result.stderr[-3000:]}")
        return result.stdout.strip()

    def wait_for_ssh(self, seconds=180):
        end = time.time() + seconds
        while time.time() < end:
            try:
                if self.ssh("cloud-init status --wait >/dev/null; echo da", check=False, timeout=170) == "da":
                    return
            except subprocess.TimeoutExpired:
                pass
            time.sleep(1)
        raise AssertionError("Die Maschine ist nicht erreichbar")

    def screen(self, label=None):
        path = self.folder / "bild.ppm"
        if "error" in self.command("screendump", filename=str(path)):
            return None
        try:
            image = Image.open(path).convert("RGB")
            image.load()
        except (OSError, SyntaxError):
            return None
        if label:
            self.shots += 1
            SHOTS.mkdir(parents=True, exist_ok=True)
            image.save(SHOTS / f"{self.name}-{self.shots:02}-{label}.png")
        return image

    def stop(self):
        self.process.kill()
        self.process.wait()
        self.reader.close()
        self.qmp.close()


def bright_share(image):
    """Anteil der Pixel, die nicht schwarz sind."""
    small = image.resize((192, 108)).convert("L")
    return sum(value > 24 for value in small.tobytes()) / (192 * 108)


class DeviceTest(test_server.ServerTest):
    def setUp(self):
        super().setUp()
        self.files = Path(self.dir.name) / "files"
        self.files.mkdir()
        self.pack("neu.tar.gz", REPO)
        self.web = http.server.ThreadingHTTPServer(("127.0.0.1", FILE_PORT), partial(Quiet, directory=str(self.files)))
        threading.Thread(target=self.web.serve_forever, daemon=True).start()
        folder = Path(self.dir.name) / "vm"
        folder.mkdir()
        self.vm = Machine(self._testMethodName.removeprefix("test_"), folder)
        self.addCleanup(self.web.server_close)
        self.addCleanup(self.web.shutdown)
        self.addCleanup(self.vm.stop)

    def pack(self, name, folder, patch=None):
        with tempfile.TemporaryDirectory() as temp:
            work = Path(temp) / "MosqueScreen"
            work.mkdir()
            listing = subprocess.run(["git", "ls-files", "-co", "--exclude-standard"], cwd=folder, capture_output=True, text=True, check=True).stdout
            subprocess.run(["tar", "-cf", Path(temp) / "x.tar", "-T", "-"], cwd=folder, input=listing, text=True, check=True)
            subprocess.run(["tar", "-xf", Path(temp) / "x.tar", "-C", work], check=True)
            if patch:
                patch(work)
            subprocess.run(["tar", "-czf", self.files / name, "-C", temp, "MosqueScreen"], check=True)

    def set_config(self, path):
        config = json.dumps({"apiBase": f"http://10.0.2.2:{API_PORT}", "clientId": "moschee-duisburg", "lang": "tr"})
        self.vm.ssh(f"mkdir -p {path} && echo '{config}' > {path}/config.json")

    def fetch(self, name="neu.tar.gz"):
        self.vm.ssh(f"rm -rf /root/neu && mkdir /root/neu && curl -fsS http://10.0.2.2:{FILE_PORT}/{name} | tar xz -C /root/neu --strip-components=1")

    def wait_for_display(self, seconds=120):
        end = time.time() + seconds
        while time.time() < end:
            status = self.vm.ssh("curl -s --max-time 3 http://localhost:5173/_status", check=False)
            if '"rendered": true' in status:
                reported = time.time()
                while time.time() < reported + 45:
                    image = self.vm.screen()
                    if image and bright_share(image) > 0.5:
                        print(f"\nSichtbar {time.time() - reported:.1f} s nach der Meldung der Seite", flush=True)
                        return
                    time.sleep(0.5)
                break
            time.sleep(2)
        self.vm.screen("fehler")
        raise AssertionError("Keine Anzeige\n" + self.vm.ssh("journalctl -b -t mosque-display -n 60 --no-pager; journalctl -b -u mosque-display -u mosque-web -u lightdm -n 40 --no-pager; tail -n 40 /var/lib/mosque/.local/share/xorg/Xorg.0.log /var/log/mosque-kiosk/kiosk*.log; systemctl --failed --no-pager; loginctl; ps -ef | tail -n 40", check=False))

    def assert_only_display(self):
        image = self.vm.screen("anzeige")
        self.assertEqual(image.size, (1920, 1080))
        # Das Fenster ist genau so groß wie der Bildschirm, sonst wäre nur ein Ausschnitt zu sehen
        self.assertEqual(self.vm.ssh("journalctl -b -t mosque-display -o cat | grep ^Bildschirm: | tail -1"), "Bildschirm: 1920 x 1080")
        self.assertGreater(bright_share(image), 0.5, "Der Bildschirm ist leer")
        programs = self.vm.ssh("ps -eo comm= | sort -u").split()
        for name in ("lightdm", "gdm3", "openbox", "epiphany", "gnome-shell"):
            self.assertNotIn(name, programs)
        self.assertIn("Xorg", programs)
        # Die Tastatur am Gerät bewirkt nichts
        for keys in (["ctrl", "alt", "f2"], ["ctrl", "alt", "backspace"], ["alt", "f4"], ["ctrl", "l"]):
            self.vm.command("send-key", keys=[{"type": "qcode", "data": key} for key in keys])
            time.sleep(1)
        self.assertGreater(bright_share(self.vm.screen("nach-tasten")), 0.5, "Tasten verändern die Anzeige")

    def reboot_and_watch(self):
        """Vom Neustart bis zur Anzeige darf außer Schwarz nichts zu sehen sein."""
        boot = self.vm.ssh("cat /proc/sys/kernel/random/boot_id")
        self.vm.ssh("systemctl start mosque-reboot.service", check=False)
        started, dark, seen, steps = time.time(), False, [], []
        while time.time() < started + 150:
            image = self.vm.screen()
            if image:
                share = bright_share(image)
                step = (image.size, round(share, 3))
                if not steps or steps[-1][1:] != step:
                    steps.append((round(time.time() - started, 1), *step))
                # Zuerst verschwindet die alte Anzeige, danach zählt jedes Bild
                if share < 0.5:
                    dark = True
                elif dark:
                    break
                if dark and share > 0.002:
                    seen.append(step)
                    self.vm.screen("start")
            time.sleep(0.2)
        else:
            self.vm.screen("fehler")
            self.fail(f"Nach dem Neustart erscheint keine Anzeige: {steps}")
        print(f"\nAnzeige {time.time() - started:.1f} s nach dem Neustart, Verlauf: {steps}", flush=True)
        # Das BIOS der virtuellen Maschine zeigt kurz eigenen Text, bevor Debian startet
        self.assertEqual([step for step in seen if step[0][0] >= 1920], [], "Beim Start ist etwas anderes als Schwarz zu sehen")
        self.vm.wait_for_ssh()
        self.assertNotEqual(self.vm.ssh("cat /proc/sys/kernel/random/boot_id"), boot)
        self.wait_for_display()

    def test_new_device(self):
        self.set_config("/opt/mosque/current-alt")
        self.vm.ssh("mkdir -p /opt/mosque-client && mv /opt/mosque/current-alt/config.json /opt/mosque-client/ && rm -r /opt/mosque")
        self.fetch()
        print(self.vm.ssh("/root/neu/kiosk/install.sh"), flush=True)
        self.wait_for_display()
        self.assert_only_display()
        self.reboot_and_watch()
        self.assert_only_display()

        # Löwen-Logo: standardmäßig an, am Terminal abwählbar, die Wahl bleibt beim nächsten Lauf erhalten
        logo = lambda: json.loads(self.vm.ssh("cat /opt/mosque/current/config.json"))["logo"]
        self.assertIs(logo(), True)
        self.vm.ssh("printf 'x\\n' > /etc/x11vnc.pass; printf '\\n\\n\\nnein\\n4k\\n' | script -qec /root/neu/kiosk/install.sh /dev/null")
        self.assertIs(logo(), False)
        self.wait_for_display()
        self.assertEqual(self.vm.screen("4k").size, (3840, 2160))
        self.assertEqual(self.vm.ssh("journalctl -b -t mosque-display -o cat | grep ^Bildschirm: | tail -1"), "Bildschirm: 3840 x 2160")
        self.vm.ssh("/root/neu/kiosk/install.sh")
        self.assertIs(logo(), False)
        self.vm.ssh("sed -i 's/4k/1080p/' /opt/mosque/current/config.json; systemctl restart mosque-display; sleep 5")
        self.wait_for_display()

        # Von außen sind nur SSH und VNC erlaubt
        rules = self.vm.ssh("nft list table inet mosquescreen")
        self.assertIn("policy drop", rules)
        self.assertIn("tcp dport { 22, 5900 }", rules)
        self.assertNotIn(":5173", self.vm.ssh("ss -Hltn | grep -v 127.0.0.1", check=False))

        # VNC zeigt denselben Bildschirm
        self.vm.ssh("x11vnc -storepasswd test1234 /etc/x11vnc.pass 2>/dev/null; systemctl enable --now mosque-vnc; sleep 4")
        self.assertIn("127.0.0.1:5900", self.vm.ssh("ss -Hltn"), self.vm.ssh("journalctl -b -u mosque-vnc -n 60 --no-pager"))
        self.vm.ssh("touch /etc/mosque-kiosk/vnc-lan; systemctl restart mosque-vnc; sleep 4")
        size, colour = self.vm.ssh("python3 /root/neu/tests/vnc_check.py $(hostname -I | cut -d' ' -f1) test1234").split()
        print(f"VNC: {size}, blauer Anteil {colour}", flush=True)
        self.assertEqual(size, "1920x1080")
        self.assertGreater(float(colour), 0.5)

        # Abstürze: Anzeige und Xorg kommen von selbst wieder
        for victim in ("WebKitWebProces", "Xorg"):
            self.vm.ssh(f"pkill -9 {victim}")
            time.sleep(5)
            self.wait_for_display()
            self.vm.ssh("for i in $(seq 20); do ss -Hltn | grep -q ':5900 ' && exit 0; sleep 1; done; exit 1")
        self.assertGreater(bright_share(self.vm.screen("nach-absturz")), 0.5)

        # Das Gerät meldet sich bei der Verwaltung
        devices = test_server.call("GET", "/api/devices", token=self.login())[1]["devices"]
        self.assertEqual([d["name"] for d in devices], ["testgeraet"])

    def test_old_device(self):
        """Gerät mit Desktop, Anmeldebildschirm und Epiphany, wie es vorher eingerichtet wurde."""
        old = Path(self.dir.name) / "alt"
        subprocess.run(["git", "worktree", "add", "-f", "--detach", old, os.environ.get("OLD_VERSION", "aac38fb")], cwd=REPO, check=True, stdout=subprocess.DEVNULL)
        self.addCleanup(subprocess.run, ["git", "worktree", "remove", "--force", old], cwd=REPO)
        self.pack("alt.tar.gz", old)

        def with_key(work):
            (work / "kiosk/allowed_signers").write_text("release ssh-ed25519 AAAA\n")

        def broken(work):
            with_key(work)
            (work / "kiosk/display.py").write_text("raise SystemExit('absichtlich defekt')\n")
        self.pack("neu.tar.gz", REPO, with_key)
        self.pack("defekt.tar.gz", REPO, broken)

        self.set_config("/opt/mosque-client")
        self.vm.ssh("useradd -m genclik; install -d -o genclik -g genclik /home/genclik/.config; apt-get update -qq; DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends lightdm lightdm-gtk-greeter openbox xserver-xorg epiphany-browser dbus-user-session dbus-x11 >/dev/null;"
                    "mkdir -p /etc/lightdm/lightdm.conf.d; printf '[Seat:*]\\nautologin-user=genclik\\nautologin-session=openbox\\nuser-session=openbox\\n' > /etc/lightdm/lightdm.conf.d/50.conf; systemctl set-default graphical.target; systemctl restart lightdm")
        self.fetch("alt.tar.gz")
        self.vm.ssh("KIOSK_USER=genclik /root/neu/kiosk/setup-kiosk.sh --upgrade")
        self.wait_for_display()
        self.vm.screen("vorher")

        self.fetch("neu.tar.gz")
        upgrade = f"WAIT_SECONDS=%d SOURCE_URL=http://10.0.2.2:{FILE_PORT}/%s bash /root/neu/kiosk/upgrade.sh"
        output = self.vm.ssh(upgrade % (40, "defekt.tar.gz"), check=False)
        self.assertIn("wiederhergestellt", output, output[-3000:])
        self.wait_for_display()
        self.assertEqual(self.vm.ssh("systemctl is-active lightdm mosque-kiosk"), "active\nactive")
        self.vm.screen("nach-fehlschlag")

        output = self.vm.ssh(upgrade % (180, "neu.tar.gz"), check=False)
        self.assertIn("zeigt Version", output, output[-6000:])
        self.wait_for_display()
        self.assert_only_display()
        self.reboot_and_watch()
        self.assert_only_display()
        self.assertEqual(json.loads(self.vm.ssh("cat /opt/mosque/current/config.json"))["clientId"], "moschee-duisburg")


for name in dir(test_server.ServerTest):
    if name.startswith("test_"):
        setattr(DeviceTest, name, None)

if __name__ == "__main__":
    unittest.main(argv=[sys.argv[0], "DeviceTest", *sys.argv[1:]] if len(sys.argv) == 1 else sys.argv, verbosity=2)
