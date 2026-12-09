#!/bin/sh
set -eu
install -d -o www-data -g www-data -m 0700 /app/data /app/data/sessions
if [ "${MIREA_STUDENT_INSTANCE:-}" = 1 ]; then
    case "${MIREA_INSTANCE_SECRET:-}" in
        ''|*[!0-9a-f]*) exit 1 ;;
    esac
    [ "${#MIREA_INSTANCE_SECRET}" = 64 ]
    a2dissite 000-default >/dev/null
    a2ensite navigator-student >/dev/null
    su -s /bin/sh www-data -c 'export HOME=/app/data; exec node /app/deploy/student-browser.mjs' &
fi
exec docker-php-entrypoint "$@"
