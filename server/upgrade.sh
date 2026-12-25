#!/usr/bin/env bash
# Bringt einen MosqueScreen-Server auf den Stand von main, mit nginx und PHP-FPM oder mit Docker.
#
#   sudo bash upgrade-server.sh --check          nur prüfen, am Server ändert sich nichts
#   sudo bash upgrade-server.sh                  aktualisieren
#   sudo bash upgrade-server.sh /pfad/zum/ordner falls der Ordner nicht gefunden wird
#
# Datenbank und Einstellungen bleiben erhalten. Die neue Version wird zuerst mit einer Kopie
# der Datenbank geprüft. Klappt danach etwas nicht, kommt die alte zurück.
set -Eeuo pipefail

BRANCH="${BRANCH:-main}"
SOURCE_URL="${SOURCE_URL:-https://codeload.github.com/MikailGtheG/MosqueScreen/tar.gz/refs/heads/${BRANCH}}"
LOG="/var/log/mosque-server-upgrade.log"
RESULT="/run/mosque-server-upgrade.result"
STAMP="$(date +%Y%m%d-%H%M%S)"
DIR=""
WORK=""
BACKUP=""
PROJECT=""
OLD_IMAGE=""
SWITCHED=0
MODE=""
NEW_DIR=""
CHECK_ONLY="${CHECK_ONLY:-0}"

info() { echo -e "\033[1;34m[INFO]\033[0m $*"; }
ok() { echo -e "\033[1;32m[OK]\033[0m $*"; }
warn() { echo -e "\033[1;33m[HINWEIS]\033[0m $*"; }
die() { echo -e "\033[1;31m[FEHLER]\033[0m $*" >&2; exit 1; }

# Läuft als eigener Dienst, damit eine abgerissene SSH-Verbindung nichts halb fertig zurücklässt.
start_worker() {
  [[ "$EUID" -eq 0 ]] || die "Bitte mit sudo starten: sudo bash $0"
  local self pid target=""
  [[ -z "${1:-}" ]] || target="$(realpath -e "$1")" || die "Ordner nicht gefunden: $1"
  self="$(mktemp /root/mosque-server-upgrade.XXXXXX)"
  cp "${BASH_SOURCE[0]}" "$self"
  rm -f "$RESULT"
  (umask 077; : > "$LOG")
  systemd-run --quiet --collect --unit=mosque-server-upgrade --setenv=HOME=/root --setenv=BRANCH="$BRANCH" --setenv=SOURCE_URL="$SOURCE_URL" --setenv=TARGET="$target" --setenv=CHECK_ONLY="$CHECK_ONLY" \
    /bin/bash -c "bash '$self' --worker >>'$LOG' 2>&1; echo \$? >'$RESULT'; rm -f '$self'" || { rm -f "$self"; die "Das Update läuft bereits oder lässt sich nicht starten."; }
  tail -n +1 -f "$LOG" &
  pid=$!
  while [[ ! -s "$RESULT" ]]; do sleep 1; done
  sleep 1
  kill "$pid" 2>/dev/null || true
  exit "$(cat "$RESULT")"
}

compose() { docker compose --project-directory "$DIR" -p "$PROJECT" "$@"; }

find_directory() {
  local dir
  local -a found=()
  if [[ -n "${TARGET:-}" ]]; then
    found=("$TARGET")
  else
    while read -r dir; do
      [[ -n "$dir" && -f "$dir/server/data/app.db" && -f "$dir/server/lib.php" ]] && found+=("$dir")
    done < <(docker ps -a --format '{{.Label "com.docker.compose.project.working_dir"}}' | sort -u)
  fi
  [[ "${#found[@]}" -gt 0 ]] || die "Keinen MosqueScreen-Server unter Docker gefunden. Gib den Ordner an: sudo bash upgrade-server.sh /pfad"
  [[ "${#found[@]}" -eq 1 ]] || die "Mehrere Server gefunden: ${found[*]}. Gib an, welcher es sein soll."
  DIR="${found[0]}"
  [[ -f "$DIR/server/data/app.db" ]] || die "Keine Datenbank unter ${DIR}/server/data/app.db."
  [[ -f "$DIR/docker-compose.yml" ]] || die "Keine docker-compose.yml in ${DIR}. Ohne Docker bitte nach README vorgehen."
}

# Übernimmt Ports, Netzwerke und eigene Dienste aus der bisherigen Konfiguration.
convert_settings() {
  python3 - "$WORK/old.json" "$DIR/.env" "$WORK/new.env" "$WORK/override.json" <<'PY'
import json, re, secrets, sys
old_file, env_file, new_env, override_file = sys.argv[1:]
old = json.load(open(old_file, encoding="utf-8"))
services = old["services"]
api = services.get("api")
if not api:
    sys.exit("In der docker-compose.yml gibt es keinen Dienst namens api.")
environment = api.get("environment") or {}
if environment.get("DB_PATH") not in (None, "", "/app/server/data/app.db"):
    sys.exit("DB_PATH ist geändert. Dieses Skript kennt nur server/data/app.db.")

def split_ports(service, inner, default):
    """Liefert den Hauptport für .env und den Rest für die Override-Datei."""
    main, rest = default, []
    for port in service.get("ports") or []:
        if port.get("target") == inner and main == default and port.get("published"):
            main = (port["host_ip"] + ":" if port.get("host_ip") else "") + str(port["published"])
        else:
            rest.append(port)
    return main, rest

try:
    lines = open(env_file, encoding="utf-8").read().rstrip("\n").split("\n")
except OSError:
    lines = []
present = {m.group(1) for line in lines if (m := re.match(r"\s*(?:export\s+)?([A-Za-z_]\w*)\s*=", line))}
client = services.get("client")
api_port, api_rest = split_ports(api, 8080, "8080")
client_port, client_rest = split_ports(client or {}, 5173, "5173")
wanted = {
    "ADMIN_EMAIL": environment.get("ADMIN_EMAIL") or "admin@example.com",
    # Gilt nur, falls es einmal keinen aktiven Super-Admin mehr gibt.
    "ADMIN_PASSWORD": secrets.token_urlsafe(18),
    "API_PORT": api_port, "CLIENT_PORT": client_port,
    # Nur sicher, wenn der Server ausschließlich über den Reverse Proxy erreichbar ist.
    "TRUST_PROXY": "1" if api_port.startswith("127.0.0.1:") else "",
}
# compose config schreibt $ als $$, in .env gilt der Wert dagegen wörtlich
wanted |= {k: environment[k].replace("$$", "$") for k in ("WEATHER_API_KEY", "WEATHER_CITY", "LOCATION_ID", "APP_TIMEZONE", "CORS_ORIGIN") if environment.get(k)}
quote = lambda v: "'" + str(v).replace("\\", "\\\\").replace("'", "\\'") + "'"
added = [f"{k}={quote(v)}" for k, v in wanted.items() if k not in present]
open(new_env, "w", encoding="utf-8").write("\n".join([l for l in lines if l] + added) + "\n")

keep = ("container_name", "networks", "labels", "extra_hosts", "dns", "logging", "restart")
def custom(service, rest):
    out = {k: service[k] for k in keep if service.get(k)}
    if out.get("networks") == {"default": None}:
        del out["networks"]
    if rest:
        out["ports"] = rest
    return out

override = {"services": {}}
extra = custom(api, api_rest)
known = set(wanted) | {"DB_PATH", "WEATHER_API_KEY", "WEATHER_CITY", "LOCATION_ID", "APP_TIMEZONE", "CORS_ORIGIN", "UPDATE_REPO", "PHP_CLI_SERVER_WORKERS"}
if other := {k: v for k, v in environment.items() if k not in known}:
    extra["environment"] = other
if extra:
    override["services"]["api"] = extra
if client:
    if extra := custom(client, client_rest):
        override["services"]["client"] = extra
else:
    override["services"]["client"] = {"profiles": ["display"]}  # lief bisher nicht
own = {name: s for name, s in services.items() if name not in ("api", "client", "refresh")}
override["services"] |= own
for key in ("networks", "volumes", "secrets", "configs"):
    # Das automatisch erzeugte Standardnetz braucht keinen Eintrag.
    items = {n: v for n, v in (old.get(key) or {}).items() if not (key == "networks" and n == "default" and set(v or {}) <= {"name", "ipam"})}
    if items:
        override[key] = items
if not override["services"]:
    del override["services"]
json.dump(override, open(override_file, "w", encoding="utf-8"), ensure_ascii=False, indent=2)
print(f"Port: {api_port}" + (f", eigene Dienste: {', '.join(own)}" if own else ""))
PY
}

# Zählt Moscheen und Benutzer. Beim ersten Aufruf mit neuem Code läuft dabei die Umstellung der Datenbank.
count_code='$d=new PDO("sqlite:".$argv[1]); echo $d->query("SELECT (SELECT COUNT(*) FROM clients)||\" Moscheen, \"||(SELECT COUNT(*) FROM users)||\" Benutzer\"")->fetchColumn();'

download() {
  info "Lade MosqueScreen (${BRANCH})..."
  curl -fsSL --max-time 120 "$SOURCE_URL" -o "$WORK/source.tar.gz" || die "Download von GitHub fehlgeschlagen."
  mkdir "$WORK/source"
  tar -xzf "$WORK/source.tar.gz" -C "$WORK/source" --strip-components=1
  [[ -f "$WORK/source/server/src/devices.php" ]] || die "In ${BRANCH} fehlt die neue Version. Bitte zuerst den Pull Request mergen."
}

prepare() {
  download
  info "Baue die neue Version, der Server läuft solange weiter..."
  docker build -q -t "mosquescreen-check:${STAMP}" "$WORK/source/server" >/dev/null || die "Der Docker-Build ist fehlgeschlagen. Am laufenden Server wurde nichts geändert."

  info "Prüfe die neue Version mit einer Kopie der Datenbank..."
  mkdir "$WORK/data"
  local run=(docker run --rm --network none -v "$DIR/server/data:/old" -v "$WORK/data:/new" -e DB_PATH=/new/app.db "mosquescreen-check:${STAMP}")
  "${run[@]}" php -r '(new PDO("sqlite:/old/app.db"))->exec("VACUUM INTO \"/new/app.db\"");' || die "Die Datenbank lässt sich nicht kopieren."
  BEFORE="$("${run[@]}" php -r "$count_code" /new/app.db)"
  "${run[@]}" php -r 'require "/app/server/lib.php"; db();' 2>/dev/null || die "Die Datenbank lässt sich nicht umstellen. Am laufenden Server wurde nichts geändert."
  [[ "$("${run[@]}" php -r "$count_code" /new/app.db)" == "$BEFORE" ]] || die "Die Prüfung hat andere Daten ergeben. Am laufenden Server wurde nichts geändert."
  ok "Prüfung bestanden: ${BEFORE}."
}

# Behält Server-URL, Moschee und Sprache des mitgelieferten Displays.
keep_client_config() {
  python3 - "$1" "$2" <<'PY'
import json, sys
old, new = (json.load(open(p, encoding="utf-8")) for p in sys.argv[1:])
json.dump(new | {k: v for k, v in old.items() if k != "assetVersion"}, open(sys.argv[2], "w", encoding="utf-8"), ensure_ascii=False, indent=2)
PY
}

switch() {
  local item name
  BACKUP="${DIR}.backup-${STAMP}"
  info "Halte den alten Server an und sichere alles nach ${BACKUP}..."
  SWITCHED=1
  compose stop >/dev/null 2>&1
  cp -a "$DIR" "$BACKUP"
  chmod 700 "$BACKUP"

  for item in "$WORK/source"/* "$WORK/source"/.[!.]*; do
    name="$(basename "$item")"
    [[ "$name" == .github ]] && continue
    rm -rf "${DIR:?}/${name}"
    cp -a "$item" "$DIR/${name}"
  done
  rm -rf "$DIR/server/data"
  cp -a "$BACKUP/server/data" "$DIR/server/data"
  if [[ -f "$BACKUP/client/config.json" ]]; then
    keep_client_config "$BACKUP/client/config.json" "$DIR/client/config.json"
  fi
  install -m 600 "$WORK/new.env" "$DIR/.env"
  rm -f "$DIR/docker-compose.override.yml" "$DIR/docker-compose.override.yaml" "$DIR/compose.override.yml" "$DIR/compose.override.yaml"
  # JSON ist gültiges YAML
  if [[ "$(tr -d ' \n' < "$WORK/override.json")" != "{}" ]]; then
    cp "$WORK/override.json" "$DIR/docker-compose.override.yml"
  fi
  chown -R --reference="$BACKUP" "$DIR"
  chown -R --reference="$BACKUP/server/data/app.db" "$DIR/server/data"
  info "Starte die neue Version..."
  compose up -d --build --remove-orphans
}

verify() {
  local slug answer
  info "Prüfe den laufenden Server..."
  for _ in $(seq 40); do
    slug="$(compose exec -T api php -r 'require "/app/server/lib.php"; echo db()->query("SELECT slug FROM clients WHERE is_active=1 LIMIT 1")->fetchColumn();' 2>/dev/null || true)"
    if [[ -n "$slug" ]]; then
      answer="$(compose exec -T api php -r 'echo @file_get_contents("http://127.0.0.1:8080/api/version/" . rawurlencode($argv[1]));' "$slug" 2>/dev/null || true)"
      [[ "$answer" == *'"time"'* ]] && break
    fi
    sleep 2
  done
  [[ "${answer:-}" == *'"time"'* ]] || { compose logs --tail 30 api || true; die "Der neue Server antwortet nicht."; }
  [[ "$(compose exec -T api php -r "$count_code" /app/server/data/app.db)" == "$BEFORE" ]] || die "Nach dem Umschalten fehlen Daten."

  compose exec -T refresh php scripts/refresh_cache.php || true
  answer="$(compose exec -T api php -r 'require "/app/server/lib.php"; echo count(prayer_schedule_for_client(find_client_by_slug($argv[1])));' "$slug" 2>/dev/null || echo 0)"
  if [[ "$answer" -gt 0 ]]; then ok "Gebetszeiten für ${answer} Tage geladen."; else warn "Noch keine Gebetszeiten. Ist die Diyanet-Schnittstelle vom Server aus erreichbar?"; fi
}

# ---------------------------------------------------------------- nginx und PHP-FPM

# Liest aus nginx, welcher Ordner unter welchem Namen ausgeliefert wird.
native_find() {
  local found
  command -v nginx >/dev/null && nginx -T >"$WORK/nginx.conf" 2>/dev/null || die "Weder ein Docker-Container noch nginx mit MosqueScreen gefunden."
  found="$(python3 - "$WORK/nginx.conf" "${TARGET:-}" <<'PY'
import os, re, sys
text = re.sub(r"(?m)^\s*#.*$", "", open(sys.argv[1], encoding="utf-8", errors="replace").read())
target = os.path.realpath(sys.argv[2]) if sys.argv[2] else None
sites = {}
for start in re.finditer(r"\bserver\s*\{", text):
    depth, end = 1, start.end()
    while depth and end < len(text):
        depth += {"{": 1, "}": -1}.get(text[end], 0)
        end += 1
    block = text[start.end():end]
    for path in re.findall(r"(/[^\s;\"']*?)/server/public\b", block):
        folder = os.path.realpath(path)
        if not os.path.isfile(folder + "/server/lib.php") or (target and folder != target):
            continue
        names = [n for n in " ".join(re.findall(r"\bserver_name\s+([^;]+);", block)).split() if re.fullmatch(r"[A-Za-z0-9.-]+", n)]
        scheme, port = "http", "80"
        for listen in re.findall(r"\blisten\s+([^;]+);", block):
            number = re.search(r"(\d+)(?:\s|$)", listen.split()[0].split(":")[-1])
            port = number.group(1) if number else "80"
            scheme = "https" if re.search(r"\bssl\b", listen) or port == "443" else "http"
            if scheme == "https":
                break
        site = (names[0] if names else "localhost", scheme, port)
        if folder not in sites or scheme == "https":
            sites[folder] = site
if len(sites) != 1:
    sys.exit("In der nginx-Konfiguration steht " + ("kein MosqueScreen-Ordner (.../server/public)." if not sites else "mehr als ein MosqueScreen-Ordner: " + ", ".join(sites) + ". Gib den richtigen an."))
folder, site = sites.popitem()
print(folder, *site)
PY
)" || exit 1
  read -r DIR SITE_NAME SITE_SCHEME SITE_PORT <<<"$found"
  [[ -f "$DIR/server/data/app.db" ]] || die "Keine Datenbank unter ${DIR}/server/data/app.db."
  DB_USER="$(stat -c %U "$DIR/server/data/app.db")"
  FPM="$(systemctl list-units --type=service --state=running --plain --no-legend 'php*-fpm.service' | awk '{print $1}')"
  [[ -n "$FPM" && "$(wc -w <<<"$FPM")" == 1 ]] || die "Es muss genau ein PHP-FPM-Dienst laufen, gefunden: ${FPM:-keiner}."
  PHP="$(command -v "$(sed -E 's/^(php[0-9.]+)-fpm.*/\1/' <<<"$FPM")" || command -v php)" || die "Der PHP-Befehl fehlt: sudo apt install php-cli"
  "$PHP" -r 'exit(PHP_VERSION_ID >= 80100 && extension_loaded("pdo_sqlite") ? 0 : 1);' || die "Gebraucht wird PHP ab 8.1 mit SQLite: sudo apt install php-sqlite3"
  info "Ordner: ${DIR}, Adresse: ${SITE_SCHEME}://${SITE_NAME}, ${FPM}, Datenbank-Benutzer: ${DB_USER}"
}

# Fragt den Server über nginx auf diesem Rechner ab, unabhängig von DNS und Firewall.
site() { curl -fsSk --max-time 20 --resolve "${SITE_NAME}:${SITE_PORT}:127.0.0.1" "${SITE_SCHEME}://${SITE_NAME}:${SITE_PORT}$1"; }
as_db_user() { (cd / && runuser -u "$DB_USER" -- "$@"); }

# Umgebungsvariablen aus nginx und PHP-FPM, damit der Aktualisierungsjob dieselben Werte nutzt.
native_env() {
  python3 - "$WORK/nginx.conf" "$WORK/server.env" "/etc/php/$(sed -E 's/^php([0-9.]+)-fpm.*/\1/' <<<"$FPM")/fpm/pool.d" <<'PY'
import glob, re, sys
keys = ("DB_PATH", "WEATHER_API_KEY", "WEATHER_CITY", "LOCATION_ID", "APP_TIMEZONE", "UPDATE_REPO")
values = {}
for name in glob.glob(sys.argv[3] + "/*.conf"):
    for key, value in re.findall(r"(?m)^\s*env\[(\w+)\]\s*=\s*(.*?)\s*$", open(name, encoding="utf-8").read()):
        values[key] = value
for key, value in re.findall(r"\bfastcgi_param\s+(\w+)\s+([^;]+);", re.sub(r"(?m)^\s*#.*$", "", open(sys.argv[1], encoding="utf-8", errors="replace").read())):
    values[key] = value.strip()
values = {k: v.strip("\"'") for k, v in values.items() if k in keys and v.strip("\"'")}
if "DB_PATH" in values:
    sys.exit("DB_PATH ist in nginx oder PHP-FPM gesetzt. Dieses Skript kennt nur server/data/app.db.")
quote = lambda v: '"' + v.replace("\\", "\\\\").replace('"', '\\"') + '"'
open(sys.argv[2], "w", encoding="utf-8").write("".join(f"{k}={quote(v)}\n" for k, v in values.items()))
PY
}

native_prepare() {
  native_env
  SLUG="$(as_db_user "$PHP" -r '$d=new PDO("sqlite:".$argv[1]); echo $d->query("SELECT slug FROM clients WHERE is_active=1 LIMIT 1")->fetchColumn();' "$DIR/server/data/app.db")"
  [[ -n "$SLUG" ]] || die "In der Datenbank gibt es keine aktive Moschee."
  site "/api/version/${SLUG}" | grep '"version"' >/dev/null || die "Der laufende Server antwortet über ${SITE_SCHEME}://${SITE_NAME} nicht. So lässt sich das Update nicht prüfen."
  download

  info "Prüfe die neue Version mit einer Kopie der Datenbank..."
  install -d -m 700 -o "$DB_USER" "$WORK/data"
  copy_database "$WORK/data/app.db"
  BEFORE="$(as_db_user "$PHP" -r "$count_code" "$WORK/data/app.db")"
  as_db_user env DB_PATH="$WORK/data/app.db" "$PHP" -r 'require $argv[1]; db();' "$WORK/source/server/lib.php" || die "Die Datenbank lässt sich nicht umstellen. Am Server wurde nichts geändert."
  [[ "$(as_db_user "$PHP" -r "$count_code" "$WORK/data/app.db")" == "$BEFORE" ]] || die "Die Prüfung hat andere Daten ergeben. Am Server wurde nichts geändert."
  ok "Prüfung bestanden: ${BEFORE}."
}

copy_database() {
  as_db_user "$PHP" -r '(new PDO("sqlite:".$argv[1]))->exec("VACUUM INTO ".(new PDO("sqlite::memory:"))->quote($argv[2]));' "$DIR/server/data/app.db" "$1"
}

native_switch() {
  local item name new="${DIR}.neu-${STAMP}"
  NEW_DIR="$new"
  BACKUP="/var/backups/mosquescreen-${STAMP}"
  info "Baue die neue Version neben der alten auf..."
  cp -a "$DIR" "$new"
  for item in "$WORK/source"/* "$WORK/source"/.[!.]*; do
    name="$(basename "$item")"
    [[ "$name" == .github || "$name" == server ]] && continue
    rm -rf "${new:?}/${name}"
    cp -a "$item" "$new/${name}"
    chown -R --reference="$DIR/server/lib.php" "$new/${name}"
  done
  find "$new/server" -mindepth 1 -maxdepth 1 ! -name data -exec rm -rf {} +
  for item in "$WORK/source/server"/*; do
    name="$(basename "$item")"
    [[ "$name" == data ]] && continue
    cp -a "$item" "$new/server/${name}"
    chown -R --reference="$DIR/server/lib.php" "$new/server/${name}"
  done
  chmod -R u+rwX,go+rX "$new/server/public" "$new/server/src" "$new/server/scripts" "$new/server/lib.php" "$new/server/config.php"
  if [[ -f "$DIR/client/config.json" ]]; then keep_client_config "$DIR/client/config.json" "$new/client/config.json"; fi

  info "Schalte um..."
  mkdir -p /var/backups
  SWITCHED=1
  rm -f "$new/server/data/app.db"*
  copy_database "$new/server/data/app.db"
  chmod --reference="$DIR/server/data/app.db" "$new/server/data/app.db"
  mv "$DIR" "$BACKUP"
  mv "$new" "$DIR"
  chmod 700 "$BACKUP"
  systemctl reload "$FPM"
}

native_timer() {
  local env_line=""
  if [[ -s "$WORK/server.env" ]]; then
    install -D -m 600 "$WORK/server.env" /etc/mosquescreen/server.env
    env_line="EnvironmentFile=/etc/mosquescreen/server.env"
  fi
  cat >/etc/systemd/system/mosquescreen-refresh.service <<EOF
[Unit]
Description=MosqueScreen holt Gebetszeiten und Wetter
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
User=${DB_USER}
WorkingDirectory=${DIR}/server
${env_line}
ExecStart=${PHP} scripts/refresh_cache.php
TimeoutStartSec=300
EOF
  cat >/etc/systemd/system/mosquescreen-refresh.timer <<EOF
[Unit]
Description=MosqueScreen holt alle 5 Minuten neue Daten

[Timer]
OnBootSec=1min
OnUnitInactiveSec=5min

[Install]
WantedBy=timers.target
EOF
  systemctl daemon-reload
  systemctl enable --now mosquescreen-refresh.timer >/dev/null 2>&1
  systemctl start mosquescreen-refresh.service || warn "Die Daten ließen sich gerade nicht holen: journalctl -u mosquescreen-refresh"
}

native_verify() {
  local answer="" days
  info "Prüfe den laufenden Server..."
  for _ in $(seq 15); do
    answer="$(site "/api/version/${SLUG}" 2>/dev/null || true)"
    [[ "$answer" == *'"time"'* ]] && break
    sleep 1
  done
  [[ "$answer" == *'"time"'* ]] || die "Der neue Server antwortet nicht."
  site /admin/ | grep '/admin/admin.js' >/dev/null || die "Die Verwaltung wird nicht ausgeliefert."
  for file in /admin/admin.js /panel/panel.js /assets/ui.js /assets/ui.css; do
    site "$file" | cmp -s - "$DIR/server/public$file" || die "nginx liefert ${file} nicht aus."
  done
  [[ "$(as_db_user "$PHP" -r "$count_code" "$DIR/server/data/app.db")" == "$BEFORE" ]] || die "Nach dem Umschalten fehlen Daten."
  native_timer
  days="$(site "/api/display/${SLUG}" | python3 -c 'import json,sys; print(len(json.load(sys.stdin)["schedule"]))')" || die "Die Anzeige-Daten sind fehlerhaft."
  if [[ "$days" -gt 0 ]]; then ok "Gebetszeiten für ${days} Tage geladen."; else warn "Noch keine Gebetszeiten. Ist die Diyanet-Schnittstelle vom Server aus erreichbar?"; fi
}

native_restore() {
  info "Stelle die vorherige Version wieder her..."
  if [[ -d "$BACKUP" ]]; then
    rm -rf "$DIR"
    mv "$BACKUP" "$DIR"
    chmod "$DIR_MODE" "$DIR"
  fi
  if [[ "$HAD_TIMER" == 0 ]]; then
    systemctl disable --now mosquescreen-refresh.timer >/dev/null 2>&1
    rm -f /etc/systemd/system/mosquescreen-refresh.*
    systemctl daemon-reload
  fi
  systemctl reload "$FPM"
  site "/api/version/${SLUG}" | grep '"version"' >/dev/null
}

native_worker() {
  native_find
  DIR_MODE="$(stat -c %a "$DIR")"
  HAD_TIMER=0
  [[ ! -f /etc/systemd/system/mosquescreen-refresh.timer ]] || HAD_TIMER=1
  native_prepare
  if [[ "$CHECK_ONLY" == 1 ]]; then ok "Alles bereit. Am Server wurde nichts geändert."; return; fi
  native_switch
  native_verify
  ok "Der Server läuft mit der neuen Version."
  echo "     Sicherung: ${BACKUP}  (enthält Zugangsdaten, nach ein paar Tagen löschen)"
}

restore() {
  info "Stelle die vorherige Version wieder her..."
  compose down >/dev/null 2>&1
  if [[ -d "$BACKUP" ]]; then
    rm -rf "$DIR"
    mv "$BACKUP" "$DIR"
    chmod "$DIR_MODE" "$DIR"
  fi
  [[ -z "$OLD_IMAGE" ]] || docker tag "mosquescreen-old:${STAMP}" "$OLD_IMAGE_NAME"
  compose up -d --no-build
}

finish() {
  local code=$?
  trap - EXIT
  set +e
  if [[ "$code" -ne 0 && "$SWITCHED" == 1 ]]; then
    if if [[ "$MODE" == native ]]; then native_restore; else restore; fi; then
      echo -e "\033[1;31m[FEHLER]\033[0m Das Update hat nicht geklappt. Der alte Server läuft wieder. Protokoll: ${LOG}"
    else
      echo -e "\033[1;31m[FEHLER]\033[0m Update und Wiederherstellung sind fehlgeschlagen. Sicherung: ${BACKUP}, Protokoll: ${LOG}"
    fi
  fi
  command -v docker >/dev/null && docker rmi "mosquescreen-check:${STAMP}" "mosquescreen-old:${STAMP}" >/dev/null 2>&1
  [[ -z "$NEW_DIR" ]] || rm -rf "$NEW_DIR"
  [[ -z "$WORK" ]] || rm -rf "$WORK"
  exit "$code"
}

worker() {
  local container settings
  command -v python3 >/dev/null || die "Python 3 fehlt."
  WORK="$(mktemp -d)"
  chmod 755 "$WORK"
  trap finish EXIT
  if ! command -v docker >/dev/null || [[ -z "$(docker ps -aq --filter label=com.docker.compose.service=api 2>/dev/null)" ]]; then
    MODE=native
    native_worker
    return
  fi
  docker compose version >/dev/null 2>&1 || die "Es fehlt das Docker-Compose-Plugin (docker compose)."
  find_directory
  DIR_MODE="$(stat -c %a "$DIR")"
  info "Ordner: ${DIR}"

  # Projektname des laufenden Servers, damit die Container ersetzt und nicht verdoppelt werden
  container="$(docker ps -aq --filter "label=com.docker.compose.project.working_dir=${DIR}" --filter label=com.docker.compose.service=api | head -n1)"
  [[ -n "$container" ]] || die "Zu diesem Ordner gibt es keinen Container für den Dienst api."
  PROJECT="$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$container")"
  OLD_IMAGE="$(docker inspect -f '{{.Image}}' "$container")"
  OLD_IMAGE_NAME="$(docker inspect -f '{{.Config.Image}}' "$container")"
  docker tag "$OLD_IMAGE" "mosquescreen-old:${STAMP}"

  compose config --format json > "$WORK/old.json" || die "Die bisherige docker-compose.yml ist ungültig."
  settings="$(convert_settings)"
  info "$settings"
  prepare
  if [[ "$CHECK_ONLY" == 1 ]]; then ok "Alles bereit. Am Server wurde nichts geändert."; return; fi
  switch
  verify

  ok "Der Server läuft mit der neuen Version."
  echo "     Sicherung: ${BACKUP}  (enthält Zugangsdaten, nach ein paar Tagen löschen)"
  if ! grep -q "^TRUST_PROXY='\?1" "$DIR/.env"; then
    warn "Läuft der Server hinter Apache oder einem anderen Reverse Proxy auf demselben Rechner, setze in ${DIR}/.env:"
    echo "         API_PORT=127.0.0.1:$(sed -n "s/^API_PORT='\?\([^']*:\)\?\([0-9]*\)'\?$/\2/p" "$DIR/.env" | tail -n1)"
    echo "         TRUST_PROXY=1"
    echo "     Danach: cd ${DIR} && sudo docker compose up -d"
  fi
}

case "${1:-}" in
  --worker) worker ;;
  --check) CHECK_ONLY=1; start_worker "${2:-}" ;;
  -*) sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
  *) start_worker "${1:-}" ;;
esac
