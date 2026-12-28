"""Startet den echten Server mit leerer Datenbank und einem Ersatz für die Fremd-APIs."""
import datetime as dt
import http.server
import itertools
import json
import os
import re
import socket
import sqlite3
import struct
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.request
import zlib
from pathlib import Path
from zoneinfo import ZoneInfo

SERVER = Path(__file__).resolve().parent.parent / "server"
ADMIN = ("admin@example.test", "start-passwort-1")
PORT, UPSTREAM_PORT = 18080, 18081
# Diese Farben bekommen auf der Farben-Seite eigene Namen
OWN_COLOUR_NAMES = {"Seitenhintergrund", "Hintergrund-Verlauf", "Hintergrund-Glow oben", "Hintergrund-Glow unten", "Kartenfläche", "Kartenrahmen", "Rahmen-Leuchten",
                    "Countdown-Hervorhebung", "Gebetskarten Start", "Gebetskarten Ende", "Lauftext Start", "Lauftext Mitte", "Lauftext Ende"}
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))


class Upstream(http.server.BaseHTTPRequestHandler):
    hang = False
    release = threading.Event()

    def log_message(self, *args):
        pass

    def do_GET(self):
        if Upstream.hang:
            Upstream.release.wait(30)
            return
        if self.path.startswith("/vakitler"):
            today = dt.datetime.now(ZoneInfo("Europe/Berlin")).date()
            body = [{"MiladiTarihKisa": (today + dt.timedelta(i)).strftime("%d.%m.%Y"), "HicriTarihKisa": "16.7.1448",
                     "Imsak": "06:33", "Gunes": "08:30", "Ogle": "12:38", "Ikindi": "14:16", "Aksam": "16:35", "Yatsi": "18:19"} for i in range(-2, 28)]
        elif self.path.startswith("/repos"):
            body = {"tag_name": "v1.2.0", "assets": [{"name": "manifest.json.sig"}]}
        else:
            body = {"main": {"temp": 5}, "weather": [{"description": "clear sky"}]}
        self.send_response(200)
        self.end_headers()
        self.wfile.write(json.dumps(body).encode())


def png(colour):
    """Kleinstes gültiges PNG mit einem Pixel."""
    chunk = lambda kind, data: struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data))
    return b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 1, 1, 8, 2, 0, 0, 0)) + chunk(b"IDAT", zlib.compress(b"\0" + bytes(colour))) + chunk(b"IEND", b"")


def call(method, path, body=None, token=None):
    data = body if body is None or isinstance(body, bytes) else json.dumps(body).encode()
    request = urllib.request.Request(f"http://127.0.0.1:{PORT}{path}", method=method, data=data)
    if token:
        request.add_header("Authorization", "Bearer " + token)
    try:
        with opener.open(request, timeout=60) as response:
            status, raw = response.status, response.read()
    except urllib.error.HTTPError as error:
        status, raw = error.code, error.read()
    try:
        return status, json.loads(raw)
    except ValueError:
        return status, raw.decode()


class ServerTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.db = os.path.join(self.dir.name, "app.db")
        self.env = os.environ | {"DB_PATH": self.db, "ADMIN_EMAIL": ADMIN[0], "ADMIN_PASSWORD": ADMIN[1], "WEATHER_API_KEY": "test", "PHP_CLI_SERVER_WORKERS": "4",
                                 "PRAYERTIMES_API_URL": f"http://127.0.0.1:{UPSTREAM_PORT}/vakitler", "WEATHER_API_URL": f"http://127.0.0.1:{UPSTREAM_PORT}/wetter", "RELEASES_API_URL": f"http://127.0.0.1:{UPSTREAM_PORT}/repos"}
        Upstream.hang = False
        Upstream.release.clear()
        self.upstream = http.server.ThreadingHTTPServer(("127.0.0.1", UPSTREAM_PORT), Upstream)
        self.upstream.daemon_threads = True
        threading.Thread(target=self.upstream.serve_forever, daemon=True).start()
        self.prepare()
        self.start_php()

    def prepare(self):
        pass

    def start_php(self):
        self.php = subprocess.Popen(["php", "-S", f"127.0.0.1:{PORT}", "-t", "public", "public/index.php"], cwd=SERVER, env=self.env,
                                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
        for _ in range(100):
            try:
                socket.create_connection(("127.0.0.1", PORT), 0.2).close()
                return
            except OSError:
                time.sleep(0.05)
        self.fail("PHP-Server startet nicht")

    def tearDown(self):
        Upstream.release.set()
        os.killpg(self.php.pid, 15)
        self.php.wait()
        self.upstream.shutdown()
        self.upstream.server_close()
        self.dir.cleanup()

    def login(self, email=ADMIN[0], password=ADMIN[1]):
        status, data = call("POST", "/api/auth/login", {"email": email, "password": password})
        self.assertEqual(status, 200, data)
        return data["token"]

    def test_display_payload(self):
        status, data = call("GET", "/api/display/moschee-duisburg")
        self.assertEqual(status, 200)
        self.assertEqual(len(data["schedule"]), 28)
        self.assertEqual(data["schedule"][0]["date"], data["date"]["iso"])
        self.assertEqual(data["date"]["hijri_tr"], "16 Recep 1448 Hicrî")
        isha = dt.datetime.fromtimestamp(data["schedule"][0]["at"]["isha"], ZoneInfo("Europe/Berlin"))
        self.assertEqual(isha.strftime("%Y-%m-%d %H:%M"), data["date"]["iso"] + " 18:19")
        self.assertEqual(data["weather"]["weather"][0]["description_tr"], "Açık")
        self.assertAlmostEqual(data["time"] / 1000, time.time(), delta=5)
        self.assertNotIn("weather_api_key", data["client"])

    def test_pages_and_unknown_paths(self):
        for path in ("/admin", "/panel/", "/panel/theme", "/panel/theme-assets/theme-runtime.js", "/assets/ui.css", "/panel/theme.js", "/health", "/api/health"):
            self.assertEqual(call("GET", path)[0], 200, path)
        self.assertEqual(call("GET", "/api/gibt-es-nicht")[0], 404)
        self.assertEqual(call("GET", "/api/display/unbekannt"), (404, {"error": "client_not_found"}))

    def test_translations(self):
        """Jeder Text der Verwaltung ist in alle Sprachen übersetzt, mit denselben Platzhaltern."""
        source = (SERVER / "public/assets/i18n.js").read_text(encoding="utf-8")
        texts = {key: re.findall(r"'([^']*)'", values) for key, values in re.findall(r"^  '([^']+)': \[(.*)\],$", source, re.M)}
        self.assertGreater(len(texts), 150)
        for key, values in texts.items():
            self.assertEqual(len(values), 3, key)
            for value in values:
                self.assertTrue(value.strip(), key)
                self.assertEqual(set(re.findall(r"\{\d\}", value)), set(re.findall(r"\{\d\}", key)), key)
        used = set()
        for path in (SERVER / "public").rglob("*.js"):
            for text in re.findall(r"\bt`((?:[^`$]|\$\{[^}]*\})*)`", path.read_text(encoding="utf-8")):
                if path.name != "i18n.js":
                    count = itertools.count()
                    used.add(re.sub(r"\$\{[^}]*\}", lambda _: "{%d}" % next(count), text))
        for path in (SERVER / "public").rglob("*.html"):
            page = path.read_text(encoding="utf-8")
            used |= set(re.findall(r"data-t>([^<]+)<", page)) | set(re.findall(r'data-(?:sub)?title="([^"]+)"', page))
        for path in (SERVER / "src").glob("*.php"):
            used |= set(re.findall(r"'validation_error', '([^']+)'\)", path.read_text(encoding="utf-8")))
        used |= set(re.findall(r"label: '([^']+)'", (SERVER / "public/panel/theme-assets/theme-runtime.js").read_text(encoding="utf-8"))) - OWN_COLOUR_NAMES
        self.assertGreater(len(used), 150)
        self.assertEqual(used - set(texts), set())

    def test_hanging_upstream_does_not_block_server(self):
        call("GET", "/health")
        Upstream.hang = True
        slow = threading.Thread(target=call, args=("GET", "/api/display/moschee-duisburg"))
        slow.start()
        time.sleep(0.5)
        started = time.time()
        self.assertEqual(call("GET", "/health")[0], 200)
        self.assertLess(time.time() - started, 1)
        slow.join()
        started = time.time()
        call("GET", "/api/display/moschee-duisburg")
        self.assertLess(time.time() - started, 1, "Fehler wird nicht gemerkt")

    def test_refresh_script(self):
        subprocess.run(["php", "scripts/refresh_cache.php"], cwd=SERVER, env=self.env, check=True)
        Upstream.hang = True
        started = time.time()
        self.assertEqual(len(call("GET", "/api/display/moschee-duisburg")[1]["schedule"]), 28)
        self.assertLess(time.time() - started, 1)

    def test_login_limit(self):
        for _ in range(10):
            self.assertEqual(call("POST", "/api/auth/login", {"email": ADMIN[0], "password": "falsch"})[0], 401)
        self.assertEqual(call("POST", "/api/auth/login", {"email": ADMIN[0], "password": ADMIN[1]})[0], 429)
        with sqlite3.connect(self.db) as db:
            db.execute("UPDATE login_attempts SET attempted_at = attempted_at - 901")
        self.login()

    def test_users_and_permissions(self):
        admin = self.login()
        other = call("POST", "/api/clients", {"name": "Hacı Bayram Camii Şişli"}, admin)[1]["client"]
        self.assertEqual(other["slug"], "haci-bayram-camii-sisli")
        status, user = call("POST", "/api/users", {"email": "user@example.test", "password": "passwort-1", "client_ids": [other["id"]]}, admin)
        self.assertEqual((status, user["client_ids"]), (201, [other["id"]]))
        token = self.login("user@example.test", "passwort-1")

        self.assertEqual([c["id"] for c in call("GET", "/api/my-client", token=token)[1]["clients"]], [other["id"]])
        self.assertEqual(call("PUT", "/api/my-client-content", {"client_id": other["id"], "ticker_text": "Hallo", "slug": "geaendert"}, token)[0], 200)
        display = call("GET", "/api/display/haci-bayram-camii-sisli")[1]
        self.assertEqual(display["ticker_text"], "Hallo")
        for method, path, body in (("PUT", "/api/my-client-content", {"client_id": 1}), ("GET", "/api/clients/1", None), ("PUT", "/api/clients/1/theme", {}),
                                   ("PUT", f"/api/clients/{other['id']}", {"name": "x"}), ("GET", "/api/users", None)):
            self.assertEqual(call(method, path, body, token)[0], 403, path)
        self.assertEqual(call("GET", "/api/clients")[0], 401)

        # Neues Passwort beendet fremde Sitzungen, aber nicht die eigene
        uid = user["id"]
        self.assertEqual(call("PUT", f"/api/users/{uid}", {"password": "passwort-2"}, admin)[0], 200)
        self.assertEqual(call("GET", "/api/me", token=token)[0], 401)
        self.assertEqual(call("PUT", "/api/users/1", {"password": "neues-passwort"}, admin)[0], 200)
        self.assertEqual(call("GET", "/api/me", token=admin)[0], 200)

        # Verwalter ändern ihr Passwort selbst, aber nur mit dem bisherigen
        token, second = self.login("user@example.test", "passwort-2"), self.login("user@example.test", "passwort-2")
        change = lambda current, new: call("PUT", "/api/me/password", {"current_password": current, "new_password": new}, token)[0]
        self.assertEqual((change("falsch", "passwort-3"), change("passwort-2", "kurz"), change("passwort-2", "passwort-3")), (403, 422, 200))
        self.assertEqual((call("GET", "/api/me", token=token)[0], call("GET", "/api/me", token=second)[0]), (200, 401))
        self.login("user@example.test", "passwort-3")

        status, error = call("PUT", f"/api/users/{uid}", {"email": ADMIN[0]}, admin)
        self.assertEqual((status, error["message"]), (422, "E-Mail existiert bereits."))
        for method, body in (("PUT", {"role": "client_admin"}), ("PUT", {"is_active": False}), ("DELETE", None)):
            self.assertEqual(call(method, "/api/users/1", body, admin)[1]["error"], "last_super_admin")
        self.assertEqual(call("DELETE", f"/api/users/{uid}", token=admin)[0], 200)
        call("POST", "/api/auth/logout", {}, admin)
        self.assertEqual(call("GET", "/api/me", token=admin)[0], 401)

    def test_images(self):
        admin = self.login()
        display = lambda: call("GET", "/api/display/moschee-duisburg")[1]
        change = lambda image, body, token=admin: call("PUT", f"/api/images/{image['id']}", body, token)
        self.assertEqual((display()["images"], display()["images_mix"]), ([], False))
        for bad in (b"", b"<svg onload=alert(1)>", b"GIF89a" + bytes(20)):
            self.assertEqual(call("POST", "/api/clients/1/images", bad, admin)[0], 422)
        status, data = call("POST", "/api/clients/1/images", png((255, 0, 0)), admin)
        self.assertEqual(status, 201, data)
        self.assertEqual(call("POST", "/api/clients/1/images", png((255, 0, 0)), admin)[0], 422, "Doppeltes Bild")
        image = data["images"][0]
        self.assertEqual((image["active"], display()["images"]), (False, []))

        before = display()["app"]["version"]
        self.assertEqual(change(image, {"active": True})[0], 200)
        self.assertEqual(display()["images"], [{"hash": image["hash"], "until": None}])
        self.assertNotEqual(display()["app"]["version"], before)
        with opener.open(f"http://127.0.0.1:{PORT}/api/display/moschee-duisburg/image/{image['hash']}") as response:
            self.assertEqual((response.read(), response.headers["Content-Type"]), (png((255, 0, 0)), "image/png"))
            self.assertIn("immutable", response.headers["Cache-Control"])

        # Endzeit in der Zeitzone des Servers
        soon = dt.datetime.now(ZoneInfo("Europe/Berlin")).replace(second=0, microsecond=0) + dt.timedelta(hours=2)
        self.assertEqual(change(image, {"until_local": soon.strftime("%Y-%m-%dT%H:%M")})[1]["images"][0]["until"], soon.timestamp() * 1000)
        self.assertEqual(change(image, {"until_local": "2020-01-01T10:00"})[0], 422)
        with sqlite3.connect(self.db) as db:
            db.execute("UPDATE client_images SET until = 1000")
        self.assertEqual(display()["images"], [])
        self.assertIsNone(change(image, {"active": True})[1]["images"][0]["until"], "Abgelaufene Endzeit bleibt beim Anhaken stehen")
        self.assertEqual(call("PUT", "/api/my-client-content", {"client_id": 1, "images_mix": True}, admin)[1]["content"]["images_mix"], True)
        self.assertTrue(display()["images_mix"])

        # Verwalter einer anderen Moschee dürfen nichts daran ändern
        other = call("POST", "/api/clients", {"name": "Andere"}, admin)[1]["client"]
        call("POST", "/api/users", {"email": "user@example.test", "password": "passwort-1", "client_ids": [other["id"]]}, admin)
        token = self.login("user@example.test", "passwort-1")
        self.assertEqual(change(image, {"active": False}, token)[0], 403)
        self.assertEqual(call("DELETE", f"/api/images/{image['id']}", token=token)[0], 403)
        self.assertEqual(call("POST", "/api/clients/1/images", png((0, 0, 255)), token)[0], 403)
        self.assertEqual(call("POST", "/api/clients/1/images", png((0, 0, 255)))[0], 401)
        self.assertEqual(call("GET", f"/api/display/andere/image/{image['hash']}")[0], 404)

        self.assertEqual(call("DELETE", f"/api/images/{image['id']}", token=admin)[1]["images"], [])
        self.assertEqual(display()["images"], [])

    def test_client_fields(self):
        admin = self.login()
        save = lambda body: call("PUT", "/api/clients/1", body, admin)[1]["client"]
        self.assertTrue(save({"weather_api_key": "geheim"})["has_weather_api_key"])
        self.assertTrue(save({"weather_api_key": "", "name": "Neu"})["has_weather_api_key"])
        self.assertFalse(save({"clear_weather_api_key": True})["has_weather_api_key"])
        call("POST", "/api/clients", {"name": "Zwei"}, admin)
        self.assertEqual(call("POST", "/api/clients", {"name": "Zwei"}, admin)[0], 422)

        before = call("GET", "/api/version/moschee-duisburg")[1]["version"]
        theme = call("PUT", "/api/clients/1/theme", {"theme": {"--color-bg-deep": "#abcdef", "--fremd": "#000000"}}, admin)[1]["theme"]
        self.assertEqual(theme, {"--color-bg-deep": "#ABCDEF"})
        self.assertNotEqual(call("GET", "/api/version/moschee-duisburg")[1]["version"], before)
        self.assertEqual(call("GET", "/api/display/moschee-duisburg/theme")[1]["theme"], theme)
        self.assertEqual(call("DELETE", "/api/clients/1/theme", token=admin)[1]["theme"], {})

        save({"is_active": False})
        self.assertEqual(call("GET", "/api/version/moschee-duisburg")[1], {"error": "client_not_found"})


class OldDatabaseTest(ServerTest):
    """Dieselben Tests laufen auf einer Datenbank aus der Zeit vor den Schema-Versionen."""

    def prepare(self):
        with sqlite3.connect(self.db) as db:
            db.executescript("""
                CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE, password_hash TEXT NOT NULL);
                CREATE TABLE clients (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT UNIQUE NOT NULL, location_id INTEGER NOT NULL, weather_city TEXT NOT NULL,
                    weather_api_key TEXT NULL, ticker_text TEXT NOT NULL DEFAULT '', is_active INTEGER NOT NULL DEFAULT 1, content_version INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);
                CREATE TABLE announcements (id INTEGER PRIMARY KEY, client_id INTEGER, body TEXT NOT NULL, is_active INTEGER NOT NULL, sort_order INTEGER NOT NULL);
                INSERT INTO clients VALUES (1, 'Alt', 'moschee-duisburg', 11007, 'Duisburg,DE', NULL, 'Alter Lauftext', 1, 7, '2026-01-01', '2026-01-01');
                INSERT INTO announcements VALUES (1, 1, 'Alte Ankündigung', 1, 0);
            """)

    def test_old_content_survives(self):
        data = call("GET", "/api/display/moschee-duisburg")[1]
        self.assertEqual((data["ticker_text"], data["announcement_text"], data["app"]["version"]), ("Alter Lauftext", "Alte Ankündigung", "7"))


if __name__ == "__main__":
    unittest.main()
