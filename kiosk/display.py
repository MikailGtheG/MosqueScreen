#!/usr/bin/env python3
"""Zeigt die Anzeige bildschirmfüllend und sonst nichts.

Nutzt dieselbe Engine wie Epiphany (WebKitGTK), aber ohne Browseroberfläche, Fenstermanager und Desktop.
Beendet sich bei jedem Problem. Der Dienst mosque-display startet dann Bildschirm und Anzeige neu.
"""
import json
import os
import subprocess
import sys
import time
import urllib.request
from pathlib import Path

FULL_HD = "1920x1080"
CONFIG = Path("/opt/mosque/current/config.json")


def screen_modes(listing, full):
    """Argumente für xrandr: höchstens Full HD, mit "resolution": "4k" in config.json die volle Auflösung."""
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
        elif not full and FULL_HD in modes and int(modes[0].split("x")[0]) > 1920:
            arguments += ["--mode", FULL_HD]
        else:
            arguments.append("--auto")
    return arguments


def set_resolution():
    listing = subprocess.run(["xrandr"], capture_output=True, text=True, check=False).stdout
    try:
        full = json.loads(CONFIG.read_text(encoding="utf-8")).get("resolution") == "4k"
    except (OSError, ValueError):
        full = False
    subprocess.run(["xrandr", *screen_modes(listing, full)], check=False)


# Vor dem Laden von GTK, denn schon dabei liest es die Größe des Bildschirms ein.
set_resolution()

import gi  # noqa: E402

gi.require_version("Gdk", "4.0")
gi.require_version("Gtk", "4.0")
gi.require_version("WebKit", "6.0")
from gi.repository import Gdk, GLib, Gtk, WebKit  # noqa: E402

URL = "http://localhost:5173/"
DATA = Path("/var/lib/mosque-display")
RESTART_MARKER = Path("/opt/mosque/restart-browser")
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


def fit_window():
    monitors = Gdk.Display.get_default().get_monitors()
    if monitors.get_n_items() == 0:
        return
    area = monitors.get_item(0).get_geometry()
    window.set_default_size(area.width, area.height)
    log(f"Bildschirm: {area.width} x {area.height}")


def check_screen():
    """Fernseher erst nach dem Gerät eingeschaltet oder gewechselt: mit passender Auflösung neu anfangen."""
    if connectors() != screens:
        quit_for_restart("Bildschirm geändert")
        return False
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


def measure():
    """Mit MOSQUE_FPS=1: Bilder pro Sekunde im Fenster und auf der Seite, siehe README."""
    def done(web, result):
        page = web.evaluate_javascript_finish(result).to_double()
        clock = window.get_frame_clock()
        log(f"FPS Fenster {clock.get_fps():.0f} Seite {page:.0f} Zeichner {type(window.get_renderer()).__name__} Bildschirm {clock.get_refresh_info(0)[0] and 1e6 / clock.get_refresh_info(0)[0]:.0f} Hz")
    view.evaluate_javascript("""(() => { const count = window.fpsCount || 0, since = window.fpsSince || performance.now(); window.fpsCount = 0; window.fpsSince = performance.now();
        if (!window.fpsRuns) { window.fpsRuns = true; const step = () => { window.fpsCount++; requestAnimationFrame(step); }; step(); }
        return count * 1000 / Math.max(1, performance.now() - since); })()""", -1, None, None, None, done)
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

if os.environ.get("MOSQUE_FPS"):
    GLib.timeout_add_seconds(5, measure)
GLib.timeout_add_seconds(5, check_screen)
GLib.timeout_add_seconds(10, check_page)
loop.run()
sys.exit(1)
