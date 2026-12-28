"""Prüft das Display im Browser mit simulierter Uhr. Benötigt: pip install playwright && playwright install chromium"""
import functools
import http.server
import threading
import unittest
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

from playwright.sync_api import sync_playwright

from test_server import png

ZONE = ZoneInfo("Europe/Berlin")
CLIENT = Path(__file__).resolve().parent.parent / "client"
TIMES = {"fajr": "06:33", "sun": "08:30", "dhuhr": "12:38", "asr": "14:16", "maghrib": "16:35", "isha": "18:19"}
PNG = png((200, 30, 30))
CORS = {"Access-Control-Allow-Origin": "*"}


class QuietHandler(http.server.SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass


def clock(hour, minute, second=0, day=25):
    return datetime(2026, 12, day, hour, minute, second, tzinfo=ZONE)


def payload(now, days=30, version="1"):
    schedule = []
    for i in range(days):
        date = (now + timedelta(days=i)).date()
        at = {k: int(datetime.fromisoformat(f"{date}T{t}").replace(tzinfo=ZONE).timestamp()) for k, t in TIMES.items()}
        schedule.append({"date": str(date), **TIMES, "hijri_tr": f"{16 + i} Recep 1448 Hicrî", "at": at})
    upcoming = [(day, key) for day in schedule for key in TIMES if day["at"][key] > now.timestamp()]
    following = None
    if upcoming:
        day, key = upcoming[0]
        name = {"isha": "Yatsı", "fajr": "İmsak"}.get(key, key)
        following = {"label_tr": name, "suffix_tr": " (yarın)" if day is not schedule[0] else "", "time": day[key],
                     "target": datetime.fromtimestamp(day["at"][key], ZONE).isoformat()}
    return {"app": {"version": version, "timezone": "Europe/Berlin"}, "date": {"iso": schedule[0]["date"], "hijri_tr": schedule[0]["hijri_tr"]},
            "prayer_times": schedule[0], "schedule": schedule, "next_prayer": following, "ticker_text": "Lauftext " * 12,
            "display_title_top": "Örnek Camii", "display_title_bottom": "Duisburg", "announcement_text": "Cuma 13:30", "announcement_active": 1,
            "weather": {"main": {"temp": 5, "feels_like": 3, "humidity": 80}, "wind": {"speed": 4}, "weather": [{"description": "mist", "description_tr": "Sis", "description_de": "Nebel"}]},
            "time": int(now.timestamp() * 1000)}


class DisplayTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.web = http.server.ThreadingHTTPServer(("127.0.0.1", 0), functools.partial(QuietHandler, directory=str(CLIENT)))
        threading.Thread(target=cls.web.serve_forever, daemon=True).start()
        cls.playwright = sync_playwright().start()
        cls.browser = cls.playwright.chromium.launch(args=["--no-proxy-server"])

    @classmethod
    def tearDownClass(cls):
        cls.browser.close()
        cls.playwright.stop()
        cls.web.shutdown()
        cls.web.server_close()

    def open(self, start, days=30, pi_ahead=0, size=(3840, 2160), zone="Europe/Berlin"):
        self.now, self.days, self.mode, self.version, self.requests, self.errors = start, days, "ok", "1", 0, []
        self.extra, self.image_status = {}, 200
        self.context = self.browser.new_context(viewport={"width": size[0], "height": size[1]}, timezone_id=zone)
        self.pending = []
        self.addCleanup(self.close, self.context, self.pending)
        self.page = self.context.new_page()
        self.page.on("pageerror", lambda error: self.errors.append(str(error)))
        self.page.route("http://localhost:8080/**", self.answer)
        self.page.clock.install(time=start + timedelta(seconds=pi_ahead))
        self.page.goto(f"http://127.0.0.1:{self.web.server_port}/")
        self.page.wait_for_function("document.querySelectorAll('.prayer-card').length === 6")

    @staticmethod
    def close(context, pending):
        for route in pending:
            try:
                route.abort()
            except Exception:
                pass  # vom Client bereits abgebrochen
        context.close()

    def answer(self, route):
        self.requests += 1
        url = route.request.url
        if self.mode == "off":
            return route.abort("connectionrefused")
        if self.mode == "hang":
            self.pending.append(route)
            return None
        if self.mode == "inactive":
            return route.fulfill(status=404, json={"error": "client_not_found"}, headers=CORS)
        if "/image/" in url:
            if self.image_status != 200:
                return route.fulfill(status=self.image_status)
            return route.fulfill(body=PNG, content_type="image/png")
        if url.endswith("/theme"):
            body = {"theme": {}, "version": None}
        elif "/version/" in url:
            body = {"version": self.version, "time": int(self.now.timestamp() * 1000)}
        else:
            body = payload(self.now, self.days, self.version) | getattr(self, "extra", {})
        route.fulfill(json=body, headers=CORS)

    def advance(self, until):
        while self.now < until:
            step = min(timedelta(seconds=10), until - self.now)
            self.now += step
            self.page.clock.run_for(int(step.total_seconds() * 1000))
            self.page.wait_for_timeout(10)
        self.page.wait_for_timeout(100)

    def text(self, selector):
        return self.page.locator(selector).inner_text()

    def next_name(self):
        return self.page.locator("#next-name").get_attribute("data-tr")

    def countdown_seconds(self):
        h, m, s = map(int, self.text("#next-countdown").split(":"))
        return h * 3600 + m * 60 + s

    def assert_after_isha(self):
        self.assertEqual(self.next_name(), "İmsak (yarın)")
        self.assertAlmostEqual(self.countdown_seconds(), (clock(6, 33, day=26) - self.now).total_seconds(), delta=2)
        self.assertEqual(self.errors, [])

    def test_isha_with_any_connection(self):
        for mode in ("ok", "off", "hang"):
            with self.subTest(mode):
                self.open(clock(18, 17))
                self.mode = mode
                self.requests = 0
                self.advance(clock(18, 19, 30))
                self.assertEqual(self.next_name(), "Yatsı")
                self.assertRegex(self.text("#next-countdown"), "Vakit geldi|Gebetszeit")
                self.advance(clock(18, 20, 10))
                self.assert_after_isha()
                self.advance(clock(18, 27))
                self.assert_after_isha()
                self.assertLess(self.requests, 80, "Zu viele Anfragen in 10 Minuten")
                self.assertEqual(self.page.locator("#offline-note").is_visible(), mode != "ok")

    def test_midnight_and_restart_offline(self):
        self.open(clock(23, 58))
        self.mode = "off"
        self.advance(clock(0, 1, day=26))
        for _ in range(2):
            self.assertIn("26 Aralık 2026", self.page.locator(".gregorian").get_attribute("data-tr"))
            self.assertIn("17 Recep", self.page.locator(".hijri").get_attribute("data-tr"))
            self.assertEqual(self.next_name(), "İmsak")
            self.page.reload()
            self.page.wait_for_function("document.querySelectorAll('.prayer-card').length === 6")
        self.advance(clock(0, 3, day=26))
        self.assertRegex(self.text("#offline-note"), "saati kontrol|Uhrzeit prüfen")

    def test_missing_tomorrow_shows_message(self):
        self.open(clock(18, 18), days=1)
        self.advance(clock(18, 21))
        self.assertFalse(self.page.locator("#next-main").is_visible())
        self.assertTrue(self.page.locator("#next-error").is_visible())

    def test_wrong_pi_clock_and_timezone(self):
        self.open(clock(18, 10), pi_ahead=3600, zone="UTC")
        self.advance(clock(18, 10, 20))
        self.assertRegex(self.text("#clock"), r"^18:10:")
        self.assertEqual(self.next_name(), "Yatsı")

    def test_new_version_and_deactivation(self):
        self.open(clock(15, 0))
        self.version = "2"
        self.requests = 0
        self.advance(clock(15, 0, 40))
        self.assertLess(self.requests, 8, "Neue Version wird mehrfach geladen")
        self.mode = "inactive"
        self.advance(clock(15, 1))
        self.assertTrue(self.page.locator("#inactive-note").is_visible())
        self.mode = "ok"
        self.advance(clock(15, 1, 20))
        self.assertFalse(self.page.locator("#inactive-note").is_visible())

    def test_lion(self):
        self.open(clock(15, 0))
        image = "getComputedStyle(document.querySelector('.side-panel')).backgroundImage"
        self.assertIn("/assets/lion.svg", self.page.evaluate(image))
        self.page.route("**/config.json*", lambda route: route.fulfill(json={"logo": False}))
        self.page.evaluate("loadConfig()")
        self.assertEqual(self.page.evaluate(image), "none")

    def test_no_slow_effects(self):
        """Diese Effekte zeichnen für den Lauftext jedes Mal den ganzen Bildschirm neu und ruckeln auf dem Raspberry Pi."""
        css = (Path(__file__).resolve().parent.parent / "client/assets/style.css").read_text(encoding="utf-8")
        for effect in ("mix-blend-mode", "backdrop-filter"):
            self.assertNotIn(effect, css)
        self.open(clock(15, 0))
        self.assertEqual(self.page.evaluate("document.getAnimations().map(a => a.effect.target.className)"), ["ticker__track"])

    def poster(self):
        """Nummer des gezeigten Bildes, None bei Gebetszeiten."""
        shown = self.page.locator("#poster").is_visible()
        self.assertNotEqual(shown, self.page.locator(".page").is_visible())
        self.assertNotEqual(shown, self.page.locator(".lion").is_visible(), "Der Löwe gehört nur zu den Gebetszeiten")
        return self.page.locator("#poster img").get_attribute("src")[-1] if shown else None

    def show_images(self, until, **extra):
        self.version = str(int(self.version) + 1)
        self.extra = {"images": [{"hash": hash_, "until": end and int(end.timestamp() * 1000)} for hash_, end in until.items()], **extra}
        self.advance(self.now + timedelta(seconds=15))
        self.page.wait_for_timeout(500)

    def test_images(self):
        self.open(clock(15, 0))
        self.assertIsNone(self.poster())
        self.show_images({"a": clock(15, 10)})
        self.assertEqual(self.poster(), "a")
        self.assertEqual(self.page.locator("#poster img").bounding_box(), {"x": 0, "y": 0, "width": 3840, "height": 2160})
        # Endzeit gilt auch ohne Verbindung
        self.mode = "off"
        self.advance(clock(15, 9, 50))
        self.assertEqual(self.poster(), "a")
        self.advance(clock(15, 10, 5))
        self.assertIsNone(self.poster())

        def seen():
            found = []
            for _ in range(12):
                self.advance(self.now + timedelta(seconds=10))
                found.append(self.poster())
            return set(found)
        self.mode = "ok"
        self.show_images({"a": None, "b": None})
        self.assertEqual(seen(), {"a", "b"})
        self.show_images({"a": None, "b": None}, images_mix=True)
        self.assertEqual(seen(), {"a", "b", None})
        order = []
        for _ in range(48):
            self.advance(self.now + timedelta(seconds=5))
            shown = self.poster()
            if not order or order[-1] != shown:
                order.append(shown)
        self.assertTrue(all(None in pair for pair in zip(order, order[1:])), f"Gebetszeiten kommen nicht nach jedem Bild: {order}")
        self.show_images({})
        self.assertIsNone(self.poster())
        self.assertEqual(self.errors, [])

    def test_image_that_does_not_load(self):
        self.open(clock(15, 0))
        self.image_status = 500
        self.show_images({"a": None})
        self.assertIsNone(self.poster(), "Schwarzer Bildschirm statt Gebetszeiten")
        self.image_status = 200
        self.advance(clock(15, 1, 30))
        self.assertEqual(self.poster(), "a")

    def test_ticker_speed(self):
        """Der Lauftext braucht auf jedem Bildschirm gleich lang, auch wenn das Layout verspätet lädt."""
        durations = []
        for size, delay in (((3840, 2160), 0), ((1920, 1080), 0), ((1366, 768), 0), ((1920, 1080), 1500)):
            page = self.browser.new_page(viewport={"width": size[0], "height": size[1]})
            self.addCleanup(page.close)
            self.now, self.days, self.mode, self.version, self.requests = datetime.now(ZONE), 30, "ok", "1", 0
            page.route("http://localhost:8080/**", self.answer)
            if delay:
                page.route("**/style.css*", lambda route: (page.wait_for_timeout(delay), route.continue_()))
            page.goto(f"http://127.0.0.1:{self.web.server_port}/")
            page.wait_for_timeout(1500 + 2 * delay)
            durations.append(float(page.evaluate("getComputedStyle(document.querySelector('.ticker__track')).animationDuration")[:-1]))
        self.assertGreater(durations[0], 20)
        for duration in durations[1:]:
            self.assertAlmostEqual(duration / durations[0], 1, delta=0.05)

    def test_cached_page_of_old_version(self):
        for always_old in (False, True):
            with self.subTest(always_old=always_old):
                old = "".join(line for line in (CLIENT / "index.html").read_text(encoding="utf-8").splitlines(True) if "-note" not in line)
                served = []

                def page(route):
                    served.append(1)
                    if always_old or len(served) == 1:
                        return route.fulfill(body=old, content_type="text/html")
                    return route.continue_()

                self.context = self.browser.new_context(timezone_id="Europe/Berlin")
                self.addCleanup(self.context.close)
                self.page = self.context.new_page()
                self.now, self.days, self.mode, self.version, self.requests = clock(15, 0), 30, "ok", "1", 0
                self.page.route("http://localhost:8080/**", self.answer)
                self.page.route(f"http://127.0.0.1:{self.web.server_port}/", page)
                self.page.goto(f"http://127.0.0.1:{self.web.server_port}/")
                self.page.wait_for_function("document.querySelectorAll('.prayer-card').length === 6")
                self.assertLess(len(served), 5, "Endlosschleife beim Neuladen")

    def test_layout_fits_every_screen(self):
        for size in ((3840, 2160), (2560, 1440), (1920, 1080), (1366, 768)):
            with self.subTest(size):
                self.open(clock(15, 0), size=size)
                clipped = self.page.evaluate("""() => {
                    const bad = [];
                    const content = document.querySelector('.content');
                    if (content.scrollHeight > content.clientHeight + 1) bad.push('content');
                    for (const el of document.querySelectorAll('.prayer-card, .side-panel > div, .top-bar')) {
                        const box = el.getBoundingClientRect();
                        const range = document.createRange(); range.selectNodeContents(el);
                        const inner = range.getBoundingClientRect();
                        if (inner.right > box.right + 1 || inner.left < box.left - 1 || inner.bottom > box.bottom + 1) bad.push(el.className);
                    }
                    return bad;
                }""")
                self.assertEqual(clipped, [])


if __name__ == "__main__":
    unittest.main()
