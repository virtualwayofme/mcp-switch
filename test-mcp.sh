#!/usr/bin/env bash
# Prova l'endpoint MCP: initialize -> notifications/initialized -> tools/list
# Uso: MCP_URL=https://sito.it/wp-json/mcp/mcp-adapter-default-server ./test-mcp.sh UTENTE
# Se MCP_URL o UTENTE mancano vengono chiesti. L'application password viene chiesta
# senza mostrarla e non viene salvata.

URL="${MCP_URL:-}"
if [ -z "$URL" ]; then
  read -rp "URL endpoint MCP (es. https://sito.it/wp-json/mcp/mcp-adapter-default-server): " URL
fi
USER_NAME="${1:-}"
if [ -z "$USER_NAME" ]; then
  read -rp "Utente WordPress: " USER_NAME
fi
read -rsp "Application password per $USER_NAME: " APP_PASS; echo
AUTH="$USER_NAME:$APP_PASS"

echo "== 1. initialize"
HEADERS=$(mktemp)
curl -s -D "$HEADERS" -u "$AUTH" -X POST "$URL" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
echo
STATUS=$(head -1 "$HEADERS" | tr -d '\r')
SID=$(grep -i '^mcp-session-id:' "$HEADERS" | awk '{print $2}' | tr -d '\r')
rm -f "$HEADERS"
echo "Stato HTTP: $STATUS"

if [ -z "$SID" ]; then
  echo "Nessun Mcp-Session-Id: se lo stato è 403 lo switch è OFF, se è 401 controlla utente/password."
  exit 1
fi
echo "Session: $SID"

echo "== 2. notifications/initialized"
curl -s -o /dev/null -w 'HTTP %{http_code}\n' -u "$AUTH" -X POST "$URL" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H "Mcp-Session-Id: $SID" \
  -d '{"jsonrpc":"2.0","method":"notifications/initialized"}'

echo "== 3. tools/list"
curl -s -w '\nHTTP %{http_code}\n' -u "$AUTH" -X POST "$URL" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H "Mcp-Session-Id: $SID" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
