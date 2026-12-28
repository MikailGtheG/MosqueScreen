# API

Alle Pfade funktionieren mit und ohne das Präfix `/api`. Geschützte Endpunkte erwarten `Authorization: Bearer <token>`. Ein Token gilt 14 Tage.

## Rollen

- `super_admin`: verwaltet Clients, Benutzer und Zuweisungen
- `client_admin`: bearbeitet Inhalte und Farben der zugewiesenen Clients
- Display: braucht keine Anmeldung

## Öffentlich

```http
GET /api/health
GET /api/display/{slug}
GET /api/display/{slug}/theme
GET /api/display/{slug}/image/{hash}
GET /api/version/{slug}
```

`/api/version/{slug}` liefert eine Nummer, die mit jeder Inhaltsänderung steigt, und die Serverzeit in Millisekunden. Das Display fragt sie alle 10 Sekunden ab.

`/api/display/{slug}` enthält in `schedule` alle bekannten Tage ab heute. `at` sind Unix-Zeitstempel in Sekunden. Damit berechnet das Display die nächste Gebetszeit selbst. `next_prayer` bleibt für ältere Displays erhalten.

## Anmeldung

```http
POST /api/auth/login     {"email": "...", "password": "..."}
POST /api/auth/logout
GET  /api/me
PUT  /api/me/password    {"current_password": "...", "new_password": "..."}
```

## Inhalte (`client_admin` und `super_admin`)

```http
GET    /api/my-client
GET    /api/my-client-content?client_id={id}
PUT    /api/my-client-content
GET    /api/clients/{id}/theme
PUT    /api/clients/{id}/theme
DELETE /api/clients/{id}/theme
POST   /api/clients/{id}/images   Bilddatei als Inhalt (JPG, PNG, WebP, höchstens 5 MB)
PUT    /api/images/{id}           {"active": true, "until_local": "2026-12-29T18:00"}
DELETE /api/images/{id}
```

```json
{
  "client_id": 1,
  "display_title_top": "Örnek Camii",
  "display_title_bottom": "Duisburg",
  "ticker_text": "Willkommen",
  "announcement_text": "Heute Vortrag nach Isha",
  "announcement_active": true,
  "images_mix": false
}
```

## Verwaltung

`GET /api/clients` und `GET /api/clients/{id}` liefern einem `client_admin` nur zugewiesene Clients. Alles andere ist `super_admin` vorbehalten.

```http
GET    /api/clients
POST   /api/clients
GET    /api/clients/{id}
PUT    /api/clients/{id}
DELETE /api/clients/{id}

GET    /api/users
POST   /api/users
GET    /api/users/{id}
PUT    /api/users/{id}
DELETE /api/users/{id}
GET    /api/users/{id}/clients
PUT    /api/users/{id}/clients
DELETE /api/users/{id}/clients/{client_id}
```

Ein leeres `weather_api_key` behält den gespeicherten Key, `"clear_weather_api_key": true` löscht ihn.

## Geräte

```http
POST   /api/device/checkin   Meldung eines Raspberry Pi, Token erzeugt der Pi selbst
GET    /api/devices          super_admin, enthält auch latest_version
PUT    /api/devices/{id}     {"name", "approved", "target_version", "install_now"}
DELETE /api/devices/{id}
```

`target_version: null` bricht eine Freigabe ab. Unbestätigte Geräte und ältere Versionen lehnt der Server ab.

## Fehler

```json
{"error": "validation_error", "message": "Slug existiert bereits."}
```

| Status | Bedeutung |
|---|---|
| 401 | Nicht angemeldet oder falsche Zugangsdaten |
| 403 | Keine Berechtigung |
| 404 | Nicht gefunden, bei Displays auch: Client deaktiviert |
| 422 | Ungültige Eingabe oder letzter Super-Admin |
| 429 | Zu viele Fehlversuche beim Login |
