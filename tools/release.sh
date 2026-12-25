#!/usr/bin/env bash
# Signiert und veröffentlicht eine neue Display-Version.
#
#   tools/release.sh init      Schlüsselpaar anlegen, einmalig
#   tools/release.sh 1.2.0     Version bauen, signieren und auf GitHub veröffentlichen
#   tools/release.sh build 1.2.0   nur bauen und signieren, Ergebnis in dist/
set -Eeuo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

KEY="${MOSQUESCREEN_KEY:-$HOME/.config/mosquescreen/release_key}"
SIGNERS="kiosk/allowed_signers"

die() { echo "Fehler: $*" >&2; exit 1; }

init() {
  [[ ! -e "$KEY" ]] || die "Es gibt schon einen Schlüssel: $KEY"
  mkdir -p "$(dirname "$KEY")"
  chmod 700 "$(dirname "$KEY")"
  echo "Vergib eine Passphrase. Ohne sie und ohne diese Datei sind keine Updates möglich."
  ssh-keygen -q -t ed25519 -C mosquescreen-release -f "$KEY"
  echo "release namespaces=\"mosquescreen\" $(cut -d' ' -f1,2 "$KEY.pub")" > "$SIGNERS"
  echo
  echo "Privater Schlüssel: $KEY  (sicher kopieren, nie einchecken)"
  echo "Öffentlicher Schlüssel: $SIGNERS  (jetzt einchecken, dann die Geräte einrichten)"
}

build() {
  local version="$1" work file
  [[ "$version" =~ ^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$ ]] || die "Version bitte als 1.2.0 angeben."
  [[ -f "$KEY" ]] || die "Kein Schlüssel. Zuerst: tools/release.sh init"
  [[ -f "$SIGNERS" ]] || die "$SIGNERS fehlt."
  work="$(mktemp -d)"
  file="mosquescreen-client-${version}.tar.gz"
  git archive HEAD:client | tar -x -C "$work"
  printf '{ "version": "%s" }\n' "$version" > "$work/version.json"
  rm -rf dist
  mkdir dist
  tar -C "$work" --sort=name --owner=0 --group=0 --numeric-owner -czf "dist/$file" .
  rm -rf "$work"
  printf '{"version": "%s", "sha256": "%s"}\n' "$version" "$(sha256sum "dist/$file" | cut -d' ' -f1)" > dist/manifest.json
  ssh-keygen -q -Y sign -f "$KEY" -n mosquescreen dist/manifest.json
  ssh-keygen -Y verify -f "$SIGNERS" -I release -n mosquescreen -s dist/manifest.json.sig < dist/manifest.json >/dev/null \
    || die "Der Schlüssel passt nicht zu $SIGNERS."
  echo "Gebaut und signiert: dist/$file"
}

publish() {
  local version="$1"
  command -v gh >/dev/null || die "Bitte GitHub CLI installieren und mit 'gh auth login' anmelden."
  [[ "$(git branch --show-current)" == main ]] || die "Releases nur von main."
  [[ -z "$(git status --porcelain)" ]] || die "Es gibt nicht eingecheckte Änderungen."
  git fetch -q origin main
  [[ "$(git rev-parse HEAD)" == "$(git rev-parse origin/main)" ]] || die "main ist nicht auf dem Stand von GitHub."
  build "$version"
  printf '{ "version": "%s" }\n' "$version" > client/version.json
  if [[ -n "$(git status --porcelain client/version.json)" ]]; then
    git commit -qm "Version $version" client/version.json
    git push -q origin main
  fi
  gh release create "v$version" dist/* --target "$(git rev-parse HEAD)" --title "Version $version" --generate-notes
  echo "Veröffentlicht. Freigabe der Geräte: Verwaltung, Bereich Geräte."
}

case "${1:-}" in
  init) init ;;
  build) build "${2:-}" ;;
  [0-9]*) publish "$1" ;;
  *) sed -n '2,6p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
