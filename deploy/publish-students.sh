#!/bin/sh
set -eu
umask 077
cd "$(dirname "$0")/.."

if [ "$(id -u)" != 0 ]; then
    echo 'Run with sudo.' >&2
    exit 2
fi
if [ -n "${1:-}" ]; then
    host=$1
    ingress=domain
    profile=domain
else
    host=$(tailscale status --json | python3 -c 'import json, sys; print(json.load(sys.stdin)["Self"]["DNSName"].rstrip("."))')
    ingress=funnel
    profile=
fi
if ! printf '%s\n' "$host" | grep -Eq '^[a-z0-9][a-z0-9.-]+\.[a-z]{2,}$'; then
    echo 'Set a lowercase DNS hostname without https:// or a port.' >&2
    exit 2
fi
if [ "$ingress" = funnel ]; then
    tailscale serve status --json | python3 -c '
import json, sys
s = json.load(sys.stdin) or {}
active = bool((s.get("TCP") or {}).get("443"))
handlers = ((s.get("Web") or {}).get(sys.argv[1] + ":443") or {}).get("Handlers") or {}
same = set(handlers) == {"/"} and (handlers["/"].get("Proxy") or "").rstrip("/") == "http://127.0.0.1:8091"
if active and not same:
    sys.exit("Port 443 already has a Tailscale service. Its configuration was left intact.")
' "$host"
fi

mkdir -p .student-workers
install -d -m 0755 .student-workers/sockets
printf 'NAVIGATOR_HOST=%s\nNAVIGATOR_INGRESS=%s\n' "$host" "$ingress" > .env
COMPOSE_PROFILES="$profile" docker compose -f compose.students.yaml up --build -d --wait --wait-timeout 90
if [ "$ingress" = funnel ]; then
    tailscale funnel --bg --https=443 http://127.0.0.1:8091
fi
printf '\nStudent portal: https://%s/\n' "$host"
