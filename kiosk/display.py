#!/usr/bin/env python3
"""Zeigt die Anzeige bildschirmfüllend und sonst nichts.

Nutzt dieselbe Engine wie Epiphany (WebKitGTK), aber ohne Browseroberfläche, Fenstermanager und Desktop.
Beendet sich bei jedem Problem. Der Dienst mosque-display startet dann Bildschirm und Anzeige neu.
"""
import json
import subprocess
import sys
import time
import urllib.request
from pathlib import Path

import gi

gi.require_version("Gdk", "4.0")
gi.require_version("Gtk", "4.0")
gi.require_version("WebKit", "6.0")
from gi.repository import Gdk, GLib, Gtk, WebKit  # noqa: E402

URL = "http://localhost:5173/"
DATA = Path("/var/lib/mosque-display")
RESTART_MARKER = Path("/opt/mosque/restart-browser")
FULL_HD = "1920x1080"
SILENT_SECONDS = 300  # so lange darf die Seite sich nicht melden

started = time.time()
silent_since = time.monotonic()


def log(text):
    print(text, flush=True)


def quit_for_restart(reason):
    log(f"Neustart der Anzeige: {reason}")
    loop.quit()


def connectors():
    """Angeschlossene Bildschirme laut Kernel, ohne den Bildschirm selbst abzufragen."""
    states = {}
    for path in Path("/sys/class/drm").glob("card*-*/status"):
        try:
            states[path.parent.name] = path.read_text().strip()
        except OSError:
            pass
    return states


def screen_modes(listing):
    """Argumente für xrandr: höchstens Full HD, denn in 4K ruckelt der Lauftext auf dem Raspberry Pi."""
    outputs, name = {}, None
    for line in listing.splitlines():
        words = line.split()
        if len(words) > 1 and words[1] in ("connected", "disconnected"):
            name = words[0]
            outputs[name] = [] if words[1] == "connected" else None
        elif line.startswith("   ") and name and outputs[name] is not None:
            outputs[name].append(words[0])
    arguments = []
    for name, modes in outputs.items():
        arguments += ["--output", name]
        if modes is None:
            arguments.append("--off")
        elif FULL_HD in modes and int(modes[0].split("x")[0]) > 1920:
            arguments += ["--mode", FULL_HD]
        else:
            arguments.append("--auto")
    return arguments


def set_resolution():
    listing = subprocess.run(["xrandr"], capture_output=True, text=True, check=False).stdout
    subprocess.run(["xrandr", *screen_modes(listing)], check=False)


def fit_window():
    monitors = Gdk.Display.get_default().get_monitors()
    if monitors.get_n_items() == 0:
        return
    area = monitors.get_item(0).get_geometry()
    window.set_default_size(area.width, area.height)
    log(f"Bildschirm: {area.width} x {area.height}")


def check_screen():
    """Fernseher erst nach dem Gerät eingeschaltet: passende Auflösung übernehmen."""
    global screens
    current = connectors()
    if current != screens:
        screens = current
        log(f"Bildschirme geändert: {current}")
        set_resolution()
        GLib.timeout_add_seconds(2, lambda: fit_window() or False)
    return True


def check_page():
    """Neustart, wenn der Updater ihn verlangt oder die Seite hängt."""
    global silent_since
    try:
        if RESTART_MARKER.stat().st_mtime > started:
            quit_for_restart("Update zurückgenommen")
            return False
    except OSError:
        pass
    try:
        with urllib.request.urlopen(URL + "_status", timeout=3) as response:
            age = json.load(response)["age"]
        if age is not None and age < 90:
            silent_since = time.monotonic()
    except (OSError, ValueError, KeyError):
        pass
    if time.monotonic() - silent_since > SILENT_SECONDS:
        quit_for_restart("Die Seite meldet sich nicht")
        return False
    return True


def load():
    view.load_uri(f"{URL}?start={int(time.time())}")
    return False


def on_load_failed(_view, _event, _uri, error):
    log(f"Seite nicht geladen: {error.message}")
    GLib.timeout_add_seconds(3, load)
    return True


def on_policy(_view, decision, kind):
    """Nur die eigene Seite, keine weiteren Fenster."""
    if kind == WebKit.PolicyDecisionType.RESPONSE:
        return False
    target = decision.get_navigation_action().get_request().get_uri()
    if kind == WebKit.PolicyDecisionType.NAVIGATION_ACTION and target.startswith(URL):
        decision.use()
    else:
        decision.ignore()
    return True


set_resolution()
if not Gtk.init_check():
    sys.exit("Kein Bildschirm verfügbar")
loop = GLib.MainLoop()
screens = connectors()

session = WebKit.NetworkSession.new(str(DATA / "data"), str(DATA / "cache"))
view = WebKit.WebView(network_session=session)
view.get_settings().set_enable_write_console_messages_to_stdout(True)
black = Gdk.RGBA()
black.parse("#000000")
view.set_background_color(black)
view.set_can_target(False)  # reagiert auf keine Eingaben, auch nicht über VNC
view.set_can_focus(False)
view.connect("load-failed", on_load_failed)
view.connect("decide-policy", on_policy)
view.connect("context-menu", lambda *_: True)
view.connect("permission-request", lambda _view, request: request.deny() or True)
view.connect("web-process-terminated", lambda _view, reason: quit_for_restart(f"Web-Prozess beendet ({reason.value_nick})"))

style = Gtk.CssProvider()
style.load_from_string("window { background: #000; }")
Gtk.StyleContext.add_provider_for_display(Gdk.Display.get_default(), style, Gtk.STYLE_PROVIDER_PRIORITY_APPLICATION)
window = Gtk.Window(decorated=False, resizable=True, child=view)
window.connect("close-request", lambda *_: True)
fit_window()
window.present()
load()

GLib.timeout_add_seconds(5, check_screen)
GLib.timeout_add_seconds(10, check_page)
loop.run()
sys.exit(1)
