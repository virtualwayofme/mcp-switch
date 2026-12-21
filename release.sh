#!/usr/bin/env bash
# Pubblica una nuova versione di MCP Switch su GitHub.
#
# Prima di lanciarlo:
#   1. alza "Version:" nell'intestazione e const VERSION in mcp-switch.php (stesso numero);
#   2. fai commit delle modifiche.
# Poi: ./release.sh
#
# Lo script: controlla sintassi e test, firma mcp-switch.php con la chiave privata
# Ed25519, crea il tag vX.Y.Z e la release GitHub con il file e la firma allegati.
# I siti la installano da soli al successivo controllo (entro ~12 ore).
#
# Chiave privata: ~/.config/mcp-switch/ed25519.key (o MCP_SWITCH_SIGNING_KEY).
# Non va MAI nel repository. Se la perdi, devi generare una nuova coppia e
# aggiornare a mano PUBLIC_KEY su tutti i siti.

set -euo pipefail
cd "$(dirname "$0")"

KEY="${MCP_SWITCH_SIGNING_KEY:-$HOME/.config/mcp-switch/ed25519.key}"
FILE="mcp-switch.php"

die() { echo "Errore: $*" >&2; exit 1; }

[ -f "$KEY" ] || die "chiave privata non trovata in $KEY"
command -v gh >/dev/null || die "serve la GitHub CLI (gh)"

HEADER_VERSION=$(grep -m1 -E '^[[:space:]]*\*[[:space:]]*Version:' "$FILE" | awk '{print $NF}')
CONST_VERSION=$(grep -m1 -oE "const VERSION[[:space:]]*=[[:space:]]*'[^']+'" "$FILE" | cut -d"'" -f2)
[ -n "$HEADER_VERSION" ] || die "Version: non trovata nell'intestazione"
[ "$HEADER_VERSION" = "$CONST_VERSION" ] || die "Version: ($HEADER_VERSION) e const VERSION ($CONST_VERSION) non coincidono"
TAG="v$HEADER_VERSION"

git diff --quiet && git diff --cached --quiet || die "ci sono modifiche non committate"
git rev-parse -q --verify "refs/tags/$TAG" >/dev/null && die "il tag $TAG esiste già: alza la versione"

php -l "$FILE" >/dev/null || die "errori di sintassi in $FILE"

DIST=$(mktemp -d)
trap 'rm -rf "$DIST"' EXIT
cp "$FILE" "$DIST/$FILE"

php -r '
$key = base64_decode(trim(file_get_contents($argv[1])), true);
$sig = sodium_crypto_sign_detached(file_get_contents($argv[2]), $key);
echo base64_encode($sig);' "$KEY" "$DIST/$FILE" > "$DIST/$FILE.sig"

MCP_SWITCH_SIG="$DIST/$FILE.sig" php tests/smoke.php "$DIST/$FILE" >/dev/null \
  || die "i test non passano (lancia: MCP_SWITCH_SIG=... php tests/smoke.php)"

echo "Pubblico $TAG..."
git tag -a "$TAG" -m "MCP Switch $HEADER_VERSION"
git push origin HEAD "$TAG"
gh release create "$TAG" "$DIST/$FILE" "$DIST/$FILE.sig" \
  --title "MCP Switch $HEADER_VERSION" \
  --notes "${RELEASE_NOTES:-Versione $HEADER_VERSION.}" \
  --latest
echo "Fatto: $TAG pubblicata. I siti si aggiornano entro ~12 ore, oppure subito con 'Controlla e installa ora'."
