#!/usr/bin/env python3
"""Fernupdate für das Display. Läuft als eigener Benutzer ohne Root-Rechte.

Der Server gibt nur eine Versionsnummer frei. Installiert wird ausschließlich, was mit dem
privaten Release-Schlüssel signiert und neuer als die laufende Version ist.
"""
import datetime
import hashlib
import json
import os
import re
import secrets
import shutil
import socket
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.request
from pathlib import Path, PurePosixPath

DEFAULTS = {
    "root": "/opt/mosque",
    "state": "/var/lib/mosque-updater",
    "signers": "/etc/mosque-kiosk/allowed_signers",
    "releases": "https://github.com/MikailGtheG/MosqueScreen/releases/download",
    "local": "http://localhost:5173",
    "health_timeout": 300,
}
MAX_BYTES = 50 * 1024 * 1024
KEEP_FILES = ("index.html", "app.js", "config.json", "version.json")


class UpdateError(Exception):
    """Fehler, dessen Text in der Verwaltung erscheint."""


def version_tuple(version):
    if not re.fullmatch(r"\d{1,4}\.\d{1,4}\.\d{1,4}", str(version)):
        raise UpdateError("Ungültige Versionsnummer.")
    return tuple(map(int, version.split(".")))


def read_json(path, default=None):
    try:
        return json.loads(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


def write_json(path, data):
    path = Path(path)
    temp = path.with_name(path.name + ".neu")
    temp.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    os.replace(temp, path)


def fetch(url, limit=MAX_BYTES):
    request = urllib.request.Request(url, headers={"User-Agent": "MosqueScreen-Updater"})
    with urllib.request.urlopen(request, timeout=30) as response:
        data = response.read(limit + 1)
    if len(data) > limit:
        raise UpdateError("Die Update-Datei ist zu groß.")
    return data


class Updater:
    def __init__(self, config):
        self.cfg = DEFAULTS | config
        self.root = Path(self.cfg["root"])
        self.current = self.root / "current"
        self.state_file = Path(self.cfg["state"]) / "state.json"
        self.state = read_json(self.state_file, {})
        if "token" not in self.state:
            self.state["token"] = secrets.token_hex(32)
            self.save()

    def save(self):
        write_json(self.state_file, self.state)

    def version(self):
        return (read_json(self.current / "version.json") or {}).get("version", "0.0.0")

    def report(self, status, message, approval=None):
        self.state.update(status=status, message=message, approval=approval)
        self.save()

    def checkin(self):
        display = read_json(self.current / "config.json") or {}
        body = {"client": display.get("clientId", ""), "hostname": socket.gethostname(), "version": self.version(),
                "status": self.state.get("status", "ok"), "message": self.state.get("message", ""), "approval": self.state.get("approval")}
        request = urllib.request.Request(display["apiBase"].rstrip("/") + "/api/device/checkin", method="POST", data=json.dumps(body).encode(),
                                         headers={"Content-Type": "application/json", "Authorization": "Bearer " + self.state["token"], "User-Agent": "MosqueScreen-Updater"})
        with urllib.request.urlopen(request, timeout=30) as response:
            return json.loads(response.read(65536))

    # --- Download und Prüfung

    def verified_archive(self, version):
        base = f"{self.cfg['releases']}/v{version}"
        try:
            manifest = fetch(f"{base}/manifest.json", 65536)
            signature = fetch(f"{base}/manifest.json.sig", 65536)
        except OSError as error:
            raise UpdateError(f"Download fehlgeschlagen: {error}") from error
        self.verify_signature(manifest, signature)
        info = json.loads(manifest)
        # Schützt davor, dass eine alte, gültig signierte Version als neue untergeschoben wird.
        if info["version"] != version:
            raise UpdateError("Die signierte Version passt nicht zur Freigabe.")
        try:
            archive = fetch(f"{base}/mosquescreen-client-{version}.tar.gz")
        except OSError as error:
            raise UpdateError(f"Download fehlgeschlagen: {error}") from error
        if hashlib.sha256(archive).hexdigest() != info["sha256"]:
            raise UpdateError("Die Prüfsumme der Update-Datei stimmt nicht.")
        return archive

    def verify_signature(self, manifest, signature):
        signers = Path(self.cfg["signers"])
        if not signers.is_file():
            raise UpdateError("Auf dem Gerät fehlt der öffentliche Release-Schlüssel.")
        with tempfile.NamedTemporaryFile() as file:
            file.write(signature)
            file.flush()
            result = subprocess.run(["ssh-keygen", "-Y", "verify", "-f", str(signers), "-I", "release", "-n", "mosquescreen", "-s", file.name],
                                    input=manifest, capture_output=True, check=False)
        if result.returncode != 0:
            raise UpdateError("Die Signatur ist ungültig. Es wurde nichts installiert.")

    def unpack(self, archive, version):
        target = self.root / "releases" / version
        temp = self.root / "releases" / (version + ".neu")
        for path in (target, temp):
            if path.exists() and path.resolve() != self.current.resolve():
                shutil.rmtree(path)
        temp.mkdir(parents=True)
        with tempfile.TemporaryFile() as file:
            file.write(archive)
            file.seek(0)
            with tarfile.open(fileobj=file, mode="r:gz") as tar:
                self.extract(tar, temp)
        if missing := [name for name in KEEP_FILES if not (temp / name).is_file()]:
            raise UpdateError("In der Update-Datei fehlt: " + ", ".join(missing))
        # Einstellungen dieses Geräts übernehmen. Die neue assetVersion lässt das Display neu laden.
        settings = read_json(temp / "config.json") | (read_json(self.current / "config.json") or {})
        write_json(temp / "config.json", settings | {"assetVersion": version})
        os.rename(temp, target)
        os.sync()
        return target

    @staticmethod
    def extract(tar, target):
        """Entpackt nur normale Dateien und Ordner innerhalb des Ziels, ohne fremde Rechte zu übernehmen."""
        for member in tar:
            path = PurePosixPath(member.name)
            if path.is_absolute() or ".." in path.parts or not (member.isfile() or member.isdir()):
                raise UpdateError("Die Update-Datei enthält unerlaubte Einträge.")
            if member.isdir():
                (target / path).mkdir(parents=True, exist_ok=True)
            else:
                (target / path).parent.mkdir(parents=True, exist_ok=True)
                with tar.extractfile(member) as source, open(target / path, "xb") as out:
                    shutil.copyfileobj(source, out)

    # --- Umschalten und Kontrolle

    def switch(self, target):
        link = self.root / "current.neu"
        link.unlink(missing_ok=True)
        link.symlink_to(target)
        os.replace(link, self.current)
        os.sync()

    def browser(self):
        try:
            return json.loads(fetch(self.cfg["local"] + "/_status", 65536))
        except (OSError, ValueError):
            return {}

    def is_showing(self, version=None):
        status = self.browser()
        return bool(status.get("rendered")) and (status.get("age") or 0) < 90 and version in (None, status.get("version"))

    def install(self, version, approval):
        if version_tuple(version) <= version_tuple(self.version()):
            raise UpdateError("Das Gerät hat bereits diese oder eine neuere Version.")
        if not self.is_showing():
            raise UpdateError("Das Display zeigt gerade keine Gebetszeiten. Ohne diese Kontrolle wird nichts installiert.")
        target = self.unpack(self.verified_archive(version), version)
        self.state["pending"] = {"version": version, "previous": str(self.current.resolve()), "approval": approval}
        self.save()  # vor dem Umschalten, damit ein Stromausfall die Kontrolle nicht überspringt
        self.switch(target)
        self.confirm()

    def confirm(self):
        """Wartet, bis der Browser die neue Version anzeigt. Sonst kommt die alte zurück."""
        pending = self.state["pending"]
        deadline = time.monotonic() + self.cfg["health_timeout"]
        while time.monotonic() < deadline:
            if self.is_showing(pending["version"]):
                del self.state["pending"]
                self.report("ok", "")
                self.clean_up(pending["previous"])
                return
            time.sleep(min(5, self.cfg["health_timeout"] / 10))
        self.switch(Path(pending["previous"]))
        (self.root / "restart-browser").touch()  # das Kiosk-Skript startet den Browser neu
        del self.state["pending"]
        self.report("failed", f"Version {pending['version']} zeigte keine Gebetszeiten. Die vorherige Version läuft wieder.", pending["approval"])

    def clean_up(self, previous):
        keep = {self.current.resolve(), Path(previous)}
        for path in (self.root / "releases").iterdir():
            if path.resolve() not in keep:
                shutil.rmtree(path, ignore_errors=True)

    def run(self):
        if "pending" in self.state:
            self.confirm()
        answer = self.checkin()
        self.state["code"], self.state["approved"] = answer["code"], answer["approved"]
        self.save()
        version = answer.get("target_version")
        # Nachts bis 02:50, weil um 03:00 der tägliche Neustart kommt
        clock = datetime.datetime.now().time()
        night = datetime.time(2, 0) <= clock < datetime.time(2, 50)
        if not version or not (answer.get("install_now") or night):
            return
        try:
            self.install(version, answer["approval"])
        except UpdateError as error:
            self.report("failed", str(error), answer["approval"])
        except (OSError, ValueError, KeyError, tarfile.TarError) as error:
            self.report("failed", f"Installation abgebrochen: {error}", answer["approval"])
        self.checkin()


if __name__ == "__main__":
    updater = Updater(read_json(sys.argv[1], {}) if len(sys.argv) > 1 else {})
    try:
        updater.run()
    except OSError as error:
        print(f"Server nicht erreichbar: {error}", file=sys.stderr)
        sys.exit(1)
