#!/bin/sh
set -eu
mode=${1:-}
case "$mode" in
    login|setup) ;;
    *) echo "Use login for SDO or setup for Pulse." >&2; exit 2 ;;
esac

if [ "${MIREA_DISPLAY_READY:-0}" = 0 ]; then
    export MIREA_DISPLAY_READY=1
    exec xvfb-run -a -s "-screen 0 1280x900x24 -nolisten tcp" "$0" "$mode"
fi

x11vnc -display "$DISPLAY" -localhost -rfbport 5900 -nopw -forever -shared &
vnc=$!
websockify --web=/usr/share/novnc 127.0.0.1:6080 127.0.0.1:5900 &
web=$!
trap 'kill "$vnc" "$web" 2>/dev/null || true' EXIT
echo "Open http://127.0.0.1:6080/vnc.html through the SSH tunnel."
node /app/import.mjs "$mode"
