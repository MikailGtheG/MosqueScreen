#!/usr/bin/env python3
"""Liefert das Display lokal aus und merkt sich, welche Version im Browser wirklich läuft."""
import json
import sys
import time
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlsplit

alive = {"version": None, "rendered": False, "time": 0.0}


class Handler(SimpleHTTPRequestHandler):
    def do_GET(self):
        url = urlsplit(self.path)
        if url.path == "/_alive":
            query = parse_qs(url.query)
            alive.update(version=query.get("v", [""])[0][:20], rendered=query.get("rendered") == ["1"], time=time.monotonic())
            return self.reply({"ok": True})
        if url.path == "/_status":
            return self.reply({"version": alive["version"], "rendered": alive["rendered"], "age": time.monotonic() - alive["time"] if alive["version"] else None})
        super().do_GET()

    def reply(self, data):
        body = json.dumps(data).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def end_headers(self):
        self.send_header("Cache-Control", "no-cache")
        super().end_headers()

    def log_request(self, *args):
        pass  # nur Fehler protokollieren


if __name__ == "__main__":
    directory, port = sys.argv[1], int(sys.argv[2])
    ThreadingHTTPServer(("127.0.0.1", port), partial(Handler, directory=directory)).serve_forever()
