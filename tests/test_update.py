"""Spielt das Fernupdate komplett durch: Signieren, Freigeben, Installieren, Zurücknehmen."""
import functools
import http.server
import json
import os
import socket
import subprocess
import sys
import tarfile
import tempfile
import threading
import time
import unittest
import urllib.request
from pathlib import Path
from unittest import mock

import test_server
from test_server import call

REPO = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(REPO / "kiosk"))
sys.dont_write_bytecode = True
import updater  # noqa: E402

LOCAL_PORT = 18082


class QuietHandler(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass


class UpdateTest(test_server.ServerTest):
    def setUp(self):
        super().setUp()
        base = Path(self.dir.name)
        self.root, self.dist, self.key = base / "opt", base / "releases", base / "key"
        self.dist.mkdir()
        (base / "state").mkdir()
        self.signers = base / "allowed_signers"
        self.make_key(self.key, self.signers)

        first = self.root / "releases" / "setup"
        subprocess.run(["cp", "-R", str(REPO / "client"), str(base / "client")], check=True)
        first.parent.mkdir(parents=True)
        os.rename(base / "client", first)
        (first / "version.json").write_text('{"version": "1.0.0"}')
        (first / "config.json").write_text(json.dumps({"apiBase": f"http://127.0.0.1:{test_server.PORT}", "clientId": "moschee-duisburg", "lang": "de", "assetVersion": "alt"}))
        (self.root / "current").symlink_to(first)

        self.files = http.server.ThreadingHTTPServer(("127.0.0.1", 0), functools.partial(QuietHandler, directory=str(self.dist)))
        threading.Thread(target=self.files.serve_forever, daemon=True).start()
        self.web = subprocess.Popen([sys.executable, "-I", str(REPO / "kiosk/webserver.py"), str(self.root / "current"), str(LOCAL_PORT)], stderr=subprocess.DEVNULL)
        for _ in range(100):
            try:
                socket.create_connection(("127.0.0.1", LOCAL_PORT), 0.2).close()
                break
            except OSError:
                time.sleep(0.05)
        self.config = {"root": str(self.root), "state": str(base / "state"), "signers": str(self.signers), "health_timeout": 2,
                       "releases": f"http://127.0.0.1:{self.files.server_port}", "local": f"http://127.0.0.1:{LOCAL_PORT}"}
        self.proxy = mock.patch.dict(os.environ, {"no_proxy": "*"})
        self.proxy.start()
        self.admin = self.login()
        # Ersatz für den Browser: lädt die Seite regelmäßig neu und meldet ihre Version
        self.broken, self.stop = set(), threading.Event()
        self.thread = threading.Thread(target=self.fake_browser, daemon=True)
        self.thread.start()
        time.sleep(0.3)

    def tearDown(self):
        self.stop.set()
        self.thread.join()
        self.web.terminate()
        self.web.wait()
        self.files.shutdown()
        self.files.server_close()
        self.proxy.stop()
        super().tearDown()

    def fake_browser(self):
        while not self.stop.wait(0.1):
            version = self.version()
            urllib.request.urlopen(f"http://127.0.0.1:{LOCAL_PORT}/_alive?v={version}&rendered={0 if version in self.broken else 1}").close()

    @staticmethod
    def make_key(key, signers):
        subprocess.run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", str(key)], check=True)
        signers.write_text('release namespaces="mosquescreen" ' + " ".join(Path(f"{key}.pub").read_text().split()[:2]) + "\n")

    def release(self, version, claimed=None, key=None, link=False, escape=False):
        """Baut ein Release. claimed ist die Version im Manifest."""
        folder = self.dist / f"v{version}"
        folder.mkdir()
        archive = folder / f"mosquescreen-client-{version}.tar.gz"
        with tempfile.TemporaryDirectory() as temp:
            work = Path(temp) / "client"
            subprocess.run(["cp", "-R", str(REPO / "client"), str(work)], check=True)
            (work / "version.json").write_text(json.dumps({"version": version}))
            if link:
                (work / "boese").symlink_to("/etc/passwd")
            with tarfile.open(archive, "w:gz") as tar:
                tar.add(work, ".")
                if escape:
                    tar.add(work / "app.js", "../ausbruch.js")
        digest = subprocess.run(["sha256sum", str(archive)], capture_output=True, text=True, check=True).stdout.split()[0]
        manifest = folder / "manifest.json"
        manifest.write_text(json.dumps({"version": claimed or version, "sha256": digest}))
        subprocess.run(["ssh-keygen", "-q", "-Y", "sign", "-f", str(key or self.key), "-n", "mosquescreen", str(manifest)], check=True, stderr=subprocess.DEVNULL)
        return archive

    def version(self):
        return json.loads((self.root / "current/version.json").read_text())["version"]

    def tick(self):
        updater.Updater(self.config).run()
        return call("GET", "/api/devices", token=self.admin)[1]["devices"][0]

    def allow(self, version, now=True):
        return call("PUT", "/api/devices/1", {"target_version": version, "install_now": now}, self.admin)

    def approve(self):
        device = self.tick()
        self.assertFalse(device["approved"])
        self.assertEqual(call("PUT", "/api/devices/1", {"approved": True}, self.admin)[0], 200)
        return device

    def test_update_and_rollback(self):
        self.release("1.1.0")
        self.release("1.2.0")
        self.tick()
        self.assertEqual(self.allow("1.1.0")[0], 422, "Unbestätigte Geräte dürfen keine Freigabe bekommen")
        self.approve()

        self.allow("1.1.0")
        device = self.tick()
        self.assertEqual((device["version"], device["status"], device["target_version"]), ("1.1.0", "ok", None))
        config = json.loads((self.root / "current/config.json").read_text())
        self.assertEqual((config["clientId"], config["lang"], config["assetVersion"]), ("moschee-duisburg", "de", "1.1.0"))
        for path in (self.root / "current").resolve(), self.root / "current/app.js":
            self.assertTrue(path.stat().st_mode & 0o004, "Der Webserver läuft als anderer Benutzer und muss lesen können")

        self.broken.add("1.2.0")
        self.allow("1.2.0")
        device = self.tick()
        self.assertEqual((device["version"], device["status"], device["target_version"]), ("1.1.0", "failed", None))
        self.assertIn("1.2.0", device["message"])
        self.assertTrue((self.root / "restart-browser").exists())

        self.broken.clear()
        time.sleep(0.3)  # der Browser meldet sich erst wieder
        self.tick()
        self.assertEqual(self.version(), "1.1.0", "Ein Fehlschlag darf sich nicht von selbst wiederholen")
        self.allow("1.2.0")
        device = self.tick()
        self.assertEqual((device["version"], device["status"], device["message"]), ("1.2.0", "ok", ""))
        self.assertEqual(self.allow("1.1.0")[0], 422, "Ältere Versionen dürfen nicht freigegeben werden")

    def test_only_at_night(self):
        self.release("1.1.0")
        self.approve()
        self.allow("1.1.0", now=False)
        real = updater.datetime.datetime
        for hour, expected in ((15, "1.0.0"), (2, "1.1.0")):
            with mock.patch.object(updater.datetime, "datetime", wraps=real) as fake:
                fake.now.return_value = real(2026, 12, 25, hour, 10)
                self.tick()
            self.assertEqual(self.version(), expected)

    def test_power_loss_during_check(self):
        self.release("1.1.0")
        self.approve()
        self.allow("1.1.0")
        self.broken.add("1.1.0")
        with mock.patch.object(updater.Updater, "confirm", side_effect=KeyboardInterrupt), self.assertRaises(KeyboardInterrupt):
            self.tick()
        self.assertEqual(self.version(), "1.1.0")
        self.assertEqual(self.tick()["version"], "1.0.0")

    def test_rejects_manipulated_releases(self):
        self.approve()
        foreign = Path(self.dir.name) / "fremd"
        self.make_key(foreign, Path(self.dir.name) / "fremde_signers")
        self.release("2.0.0", key=foreign)
        self.release("2.0.1").write_bytes(b"manipuliert")
        self.release("2.0.2", claimed="1.0.1")
        self.release("2.0.3", link=True)
        self.release("2.0.5", escape=True)
        for version, reason in (("2.0.0", "Signatur"), ("2.0.1", "Prüfsumme"), ("2.0.2", "passt nicht"), ("2.0.3", "unerlaubte"), ("2.0.5", "unerlaubte"), ("2.0.4", "Download")):
            with self.subTest(version):
                self.allow(version)
                device = self.tick()
                self.assertEqual((device["version"], device["status"]), ("1.0.0", "failed"))
                self.assertIn(reason, device["message"])

    def test_no_update_without_visible_display(self):
        self.release("1.1.0")
        self.approve()
        self.broken.add("1.0.0")
        time.sleep(0.3)
        self.allow("1.1.0")
        self.assertIn("keine Gebetszeiten", self.tick()["message"])
        self.assertEqual(self.version(), "1.0.0")

    def test_device_api_access(self):
        token = "a" * 64
        body = {"client": "moschee-duisburg", "hostname": "x" * 500, "version": "böse"}
        self.assertEqual(call("POST", "/api/device/checkin", body)[0], 401)
        self.assertEqual(call("POST", "/api/device/checkin", body | {"client": "gibt-es-nicht"}, token)[0], 404)
        self.assertEqual(call("POST", "/api/device/checkin", body, token)[1]["approved"], False)
        device = call("GET", "/api/devices", token=self.admin)[1]["devices"][0]
        self.assertEqual((len(device["name"]), device["version"]), (80, "0.0.0"))
        self.assertEqual(call("GET", "/api/devices", token=token)[0], 401)
        self.assertEqual(self.allow("1.1.0; rm")[0], 422)
        for i in range(49):
            call("POST", "/api/device/checkin", body, f"{i:064x}")
        self.assertEqual(call("POST", "/api/device/checkin", body, "b" * 64)[0], 429)


# Die geerbten Server-Tests laufen schon in test_server.py
for name in dir(test_server.ServerTest):
    if name.startswith("test_"):
        setattr(UpdateTest, name, None)


if __name__ == "__main__":
    unittest.main()
