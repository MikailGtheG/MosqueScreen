# MosqueScreen

Digitale Gebetszeiten-Anzeige für Moscheen. Ein zentraler Server versorgt beliebig viele Displays, die jeweils auf einem Raspberry Pi 4 oder 5 im Kiosk-Modus laufen.

![Display mit Demo-Daten](docs/display.jpg)

## Funktionen

- Tägliche Gebetszeiten nach Diyanet-Orts-ID, Countdown bis zur nächsten Gebetszeit, gregorianisches und Hidschri-Datum
- Wetter, Lauftext und Ankündigung
- Türkisch und Deutsch, Wechsel alle 18 Sekunden
- Mehrere Moscheen pro Server, jeweils mit eigenen Titeln, Texten und Farben
- Läuft bei Verbindungsausfall mit den gespeicherten Gebetszeiten der nächsten Wochen weiter
- Verwaltung für Handy und Rechner
- Kiosk-Setup mit Autostart, Watchdog und nächtlichem Neustart
- Signiertes Fernupdate mit automatischer Rückkehr zur alten Version

## Aufbau

```text
client/    Display-Seite (HTML/JS/CSS, ohne Build-Schritt)
server/    PHP-API, Super-Admin (/admin) und Client-Panel (/panel), SQLite
kiosk/     Setup-Skript, lokaler Webserver und Updater für den Raspberry Pi
tools/     Release-Skript
tests/     Server- und Display-Tests
docs/      API-Referenz
```

```text
Raspberry Pi (client/ in Epiphany)  --HTTP-->  Server (PHP + SQLite)  -->  Gebetszeiten, Wetter
```

## Server starten

### Mit Docker

```bash
git clone https://github.com/MikailGtheG/MosqueScreen.git
cd MosqueScreen
cp .env.example .env
nano .env                       # ADMIN_EMAIL und ADMIN_PASSWORD setzen
sudo docker compose up -d --build
```

### Server aktualisieren

```bash
sudo bash server/upgrade.sh --check          # nur prüfen, ändert nichts
sudo bash server/upgrade.sh                  # findet den Ordner selbst
sudo bash server/upgrade.sh /pfad/zum/ordner
```

Das Skript holt `main`, prüft die neue Version mit einer Kopie der Datenbank und schaltet erst danach um. Ports, Netzwerke, Einstellungen und eigene Dienste bleiben erhalten. Startet die neue Version nicht, läuft danach wieder die alte. Es funktioniert auch für Installationen aus der Zeit vor diesem Repo.

Es erkennt selbst, ob der Server mit nginx und PHP-FPM oder mit Docker läuft. Mit nginx richtet es auch den Aktualisierungsjob ein (`mosquescreen-refresh.timer`).

Die Sicherung enthält Zugangsdaten. Sie liegt mit nginx unter `/var/backups/mosquescreen-<Zeitstempel>`, mit Docker neben dem Ordner als `<ordner>.backup-<Zeitstempel>`.

### Ohne Docker

```bash
sudo apt install php-cli php-sqlite3 php-curl php-mbstring
cd server
ADMIN_EMAIL="ich@example.com" ADMIN_PASSWORD="ein-langes-passwort" \
  php -S 0.0.0.0:8080 -t public public/index.php
```

| Adresse | Zweck |
|---|---|
| `http://localhost:8080/admin` | Super-Admin: Moscheen, Benutzer, Geräte |
| `http://localhost:8080/panel` | Für Verwalter: Texte, Titel, Farben |
| `http://localhost:8080/health` | Statusprüfung |
| `http://localhost:5173` | Display zum Testen (nur Docker) |

Der erste Super-Admin entsteht beim ersten Zugriff aus `ADMIN_EMAIL` und `ADMIN_PASSWORD`. Gibt es bereits einen aktiven, werden beide Werte ignoriert. Ein Standardpasswort gibt es nicht.

Für den Betrieb im Internet gehört ein Reverse Proxy mit HTTPS davor. Setze dann `TRUST_PROXY=1` und mach Port 8080 nicht direkt erreichbar.

### Daten aktualisieren

`server/scripts/refresh_cache.php` holt Gebetszeiten mit Hidschri-Datum, Wetter und die neueste Display-Version im Voraus. Docker startet das Skript automatisch alle 5 Minuten. Ohne Docker übernimmt das ein Cronjob desselben Benutzers, unter dem PHP läuft:

```cron
*/5 * * * * cd /pfad/zu/MosqueScreen/server && WEATHER_API_KEY="..." php scripts/refresh_cache.php
```

`WEATHER_API_KEY`, `DB_PATH` und `APP_TIMEZONE` müssen dieselben Werte haben wie beim Server. Fehlt der Cronjob, holt der Server abgelaufene Daten selbst, mit höchstens 4 Sekunden Wartezeit je Quelle.

### Einstellungen

| Variable | Standard | Bedeutung |
|---|---|---|
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | leer | Erster Super-Admin, Passwort mindestens 8 Zeichen |
| `WEATHER_API_KEY` | leer | Globaler OpenWeather-Key, pro Client überschreibbar |
| `WEATHER_CITY` | `Duisburg,DE` | Wetter-Stadt des ersten Clients |
| `LOCATION_ID` | `11007` | Diyanet-Orts-ID des ersten Clients (11007 = Duisburg) |
| `APP_TIMEZONE` | `Europe/Berlin` | Zeitzone |
| `CORS_ORIGIN` | `*` | Erlaubte Herkunft für API-Aufrufe |
| `TRUST_PROXY` | leer | `1`, wenn der Server nur über einen Reverse Proxy erreichbar ist. Sonst zählt das Login-Limit alle Besucher als eine Adresse |
| `UPDATE_REPO` | `MikailGtheG/MosqueScreen` | GitHub-Repo mit den Releases |
| `DB_PATH` | `server/data/app.db` | Pfad zur SQLite-Datei |

## Raspberry Pi einrichten

Läuft auf jedem Gerät mit **Debian 13 (Trixie)** gleich: Raspberry Pi 4 und 5 mit Raspberry Pi OS (64 Bit) oder ein normaler PC. Ein Desktop darf installiert sein, muss aber nicht.

1. Als root anmelden: mit `sudo -i`, oder mit `su -`, wenn es kein `sudo` gibt.
2. Setup starten:

   ```bash
   apt update && apt install -y git
   git clone https://github.com/MikailGtheG/MosqueScreen.git
   cd MosqueScreen
   ./kiosk/setup-kiosk.sh
   ```

3. Menüpunkt 1 wählen. Das Skript fragt Server-URL, Client-ID, Startsprache und ein VNC-Passwort ab.
4. Neu starten.

Die Anzeige läuft danach in einer eigenen X11-Sitzung unter dem Benutzer `mosque`, mit automatischer Anmeldung über LightDM. Wayland, der vorhandene Desktop und das eigene Benutzerkonto spielen keine Rolle. `mosque` hat kein Passwort und keine Admin-Rechte. Eine geänderte `lightdm.conf` liegt als `/etc/lightdm/lightdm.conf.vor-mosquescreen` daneben.

Eine ältere Installation stellst du mit denselben Schritten um, die Einstellungen werden als Vorgabe angeboten.

Das Skript installiert außerdem SSH, VNC und Tailscale. Tailscale lässt sich direkt anmelden:

```bash
TAILSCALE_AUTHKEY="tskey-..." ./kiosk/setup-kiosk.sh
```

Am Ende zeigt das Skript einen Gerätecode. Vergleiche ihn in der Verwaltung unter *Geräte* und bestätige das Gerät. Erst danach nimmt es am Fernupdate teil.

### Fernupdate

**Einmalig: Schlüssel anlegen**, auf deinem eigenen Rechner und bevor du die Geräte einrichtest:

```bash
tools/release.sh init
git add kiosk/allowed_signers
git commit -m "Öffentlicher Release-Schlüssel"
git push
```

Der private Schlüssel liegt danach in `~/.config/mosquescreen/release_key`. Bewahre eine Kopie sicher auf. Geht er verloren, musst du auf jedem Gerät per SSH einen neuen öffentlichen Schlüssel einspielen.

**Neue Version veröffentlichen**, von `main` und mit der [GitHub CLI](https://cli.github.com):

```bash
tools/release.sh 1.2.0
```

**Freigeben:** In der Verwaltung unter *Geräte* zuerst ein Gerät auswählen, danach alle anderen. Installiert wird nachts zwischen 2 und 3 Uhr oder auf Wunsch sofort.

So läuft es auf dem Gerät ab:

1. Der Pi meldet sich alle 10 Minuten beim Server und fragt nach einer Freigabe. Offene Ports braucht er nicht.
2. Er lädt das Release von GitHub und prüft Signatur, Version und Prüfsumme. Der Server kann nur Versionen freigeben, aber keinen eigenen Code verteilen.
3. Er schaltet um und wartet bis zu 5 Minuten, ob der Browser mit der neuen Version Gebetszeiten zeigt. Wenn nicht, kommt die alte Version zurück, und die Verwaltung zeigt den Grund.

Das Fernupdate betrifft nur das Display (`client/`). Der Updater läuft ohne Root-Rechte.

### Ältere Installationen umstellen

`kiosk/upgrade.sh` bringt Pis ohne Fernupdate auf den Stand von `main`. Server-URL, Client-ID und Sprache bleiben erhalten. Voraussetzung: Der Server läuft schon mit der neuen Version, und `kiosk/allowed_signers` ist eingecheckt.

```bash
bash kiosk/upgrade.sh pi@giris pi@salon    # vom eigenen Rechner, nacheinander per SSH
sudo bash upgrade.sh                       # oder direkt auf dem Pi
```

Zeigt das Display danach innerhalb von 5 Minuten keine Gebetszeiten, stellt das Skript die vorherige Version wieder her und bricht ab. Dasselbe Skript aktualisiert später auch Kiosk-Skript und Systemdienste, die das Fernupdate nicht anfasst.

### VNC

Das Setup richtet `x11vnc` für den echten Bildschirm ein. Zeigt VNC auf einem älteren Pi nur Grau, läuft dort noch `wayvnc`, das nur Wayland kann:

```bash
sudo bash kiosk/setup-vnc.sh
```

Der Zugang geht nur über SSH: `ssh -L 5901:localhost:5900 BENUTZER@ADRESSE`, dann im VNC-Programm `localhost:5901` öffnen.

Mit `sudo bash kiosk/setup-vnc.sh --lan` ist VNC direkt über `ADRESSE:5900` erreichbar. Die Übertragung ist dann unverschlüsselt, also nur in einem Netz verwenden, dem du vertraust.

### Dienste und Logs

| Dienst | Aufgabe |
|---|---|
| `mosque-client-web.service` | Liefert das Display auf Port 5173 aus |
| `mosque-kiosk.service` | Startet Epiphany im Vollbild |
| `mosque-kiosk-watchdog.timer` | Prüft alle 2 Minuten, startet nach 5 Fehlern in Folge neu |
| `mosque-nightly-reboot.timer` | Neustart um 03:00 Uhr |
| `mosque-updater.timer` | Meldet das Gerät alle 10 Minuten und installiert freigegebene Updates |

Logs liegen in `/var/log/mosque-kiosk/`, die des Updaters zeigt `journalctl -u mosque-updater`. Menüpunkt 4 des Skripts zeigt eine vollständige Diagnose.

## Display konfigurieren

`client/config.json`, auf dem Pi `/opt/mosque/current/config.json`:

```json
{
  "apiBase": "https://api.example.com",
  "clientId": "moschee-duisburg",
  "lang": "tr",
  "assetVersion": "2026-12-25-3"
}
```

- `clientId` ist die Kennung der Moschee aus der Verwaltung.
- Ändert sich `assetVersion`, laden laufende Displays innerhalb einer Minute neu. Setup und Fernupdate setzen den Wert selbst.
- Zum Testen lassen sich Werte per URL überschreiben: `?client=...&lang=de&apiBase=...`

**Auflösung:** Das Layout ist für 4K (3840 × 2160) entworfen und skaliert auf kleinere 16:9-Bildschirme bis 1366 × 768 mit.

**Uhrzeit:** Mit Verbindung gleicht das Display seine Uhr mit dem Server ab. Der Pi 4 hat keine Hardware-Uhr, der Pi 5 braucht dafür eine Batterie. Startet ein Pi ohne beides und ohne Netz, kann die Uhrzeit falsch sein. Das Display weist dann darauf hin.

## Entwicklung

```bash
python3 tests/test_server.py              # braucht nur PHP und Python
python3 tests/test_update.py UpdateTest   # Fernupdate, braucht zusätzlich ssh-keygen

pip install playwright && playwright install chromium
python3 tests/test_display.py       # simuliert unter anderem Yatsı, Mitternacht und Verbindungsausfälle
```

Die Tests legen eigene Datenbanken an und rühren `server/data/app.db` nicht an.

`theme-runtime.js` liegt in `client/assets/` und `server/public/panel/theme-assets/` und muss in beiden Ordnern identisch sein. Die CI prüft das.

Die API ist in [docs/API.md](docs/API.md) beschrieben.

## Sicherheit

`server/data/app.db` enthält Benutzer, Passwort-Hashes, Sitzungen und API-Keys. Diese Datei und `.env` stehen in `.gitignore` und gehören nie ins Repository.

- Nach 10 Fehlversuchen pro Konto und Adresse ist der Login 15 Minuten gesperrt, insgesamt nach 50 pro Adresse.
- Ein neues Passwort beendet alle anderen Sitzungen des Benutzers.
- Sitzungen liegen nur als Hash in der Datenbank.

## Datenquellen und Marken

Gebetszeiten und Hidschri-Datum nach Diyanet: [ezanvakti.emushaf.net](https://ezanvakti.emushaf.net), Wetter: [OpenWeather](https://openweathermap.org).

Das DITIB-Logo in `client/assets/logo.png` gehört seinem Rechteinhaber. Für andere Moscheen die Datei ersetzen.
