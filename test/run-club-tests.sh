#!/bin/sh
# Starts a local PHP server (on a free port) with a fresh SQLite database and runs the club API test.
cd "$(dirname "$0")/.." || exit 1
T="${TMPDIR:-/tmp}"
rm -f "$T/ndc-test.sqlite" "$T/ndc-mail.log"
PORT=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1]); s.close()')
NDC_SITE="http://127.0.0.1:$PORT" NDC_CONFIG="$PWD/test/config-test.php" NDC_TEST=1 php -S "127.0.0.1:$PORT" -t . >"$T/ndc-php.log" 2>&1 &
PID=$!
trap 'kill $PID 2>/dev/null' EXIT
sleep 1
if ! curl -s "http://127.0.0.1:$PORT/api/club.php?a=me" | grep -q '"open"'; then echo "test server did not start"; cat "$T/ndc-php.log"; exit 1; fi
NDC_BASE="http://127.0.0.1:$PORT" node test/club-api.test.js
