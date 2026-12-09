#!/bin/sh
set -eu
umask 077
cd "$(dirname "$0")/.."

slot=${1:-}
case "$slot" in [1-9]|[1-9][0-9]|100) ;; *) echo 'Usage: sh deploy/student-invite.sh SLOT (1–100)' >&2; exit 2 ;; esac
mkdir -p .student-workers
exec 9>.student-workers/.lock
flock 9

install -d -m 0755 .student-workers/sockets
install -d -o 33 -g 33 -m 0755 ".student-workers/sockets/$slot"
settings=".student-workers/$slot.env"
if [ ! -f "$settings" ]; then
    secret=$(openssl rand -hex 32)
    printf 'STUDENT_SLOT=%s\nMIREA_INSTANCE_SECRET=%s\n' "$slot" "$secret" > "$settings"
fi
secret=$(sed -n 's/^MIREA_INSTANCE_SECRET=//p' "$settings")
if ! docker image inspect navigator-worker:local >/dev/null 2>&1; then
    docker compose --env-file "$settings" -f compose.student-worker.yaml build navigator
fi
docker compose --env-file "$settings" -p "navigator-student-$slot" -f compose.student-worker.yaml up -d --wait --wait-timeout 120
printf '%s\n' "$secret" | docker compose -f compose.students.yaml exec -T portal node deploy/portal.mjs invite "$slot"
