#!/bin/bash
# Checks a running development stack. CI runs it after `docker compose -f compose.dev.yaml up`.
set -euo pipefail

dev() { docker compose -f compose.dev.yaml "$@"; }
fail() { echo "FAILED: $*" >&2; exit 1; }

dev exec -T app php artisan db:seed
for path in / /admin/login /api/availability /health; do
    status=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost$path")
    [ "$status" = 200 ] || fail "$path returned $status"
done
curl -s http://localhost/api/availability | grep -q start_date || fail 'There are no demo bookings'
curl -s http://localhost/ | grep -oE '/build/assets/[^"]+' | head -n 1 | xargs -I{} curl -sf -o /dev/null 'http://localhost{}' || fail 'The styles do not load'

dev exec -T app php artisan app:send-test-emails test@example.com
for _ in $(seq 20); do
    count=$(curl -s http://localhost:8025/api/v1/messages | grep -oE '"total":[0-9]+' | head -n 1 | cut -d: -f2)
    [ "${count:-0}" -ge 9 ] && break
    sleep 1
done
[ "${count:-0}" -ge 9 ] || fail "Mailpit has only ${count:-0} e-mails"

# A change in a mounted file must be visible without a rebuild.
echo '<!-- live reload check -->' >> resources/views/booking.blade.php
sleep 1
curl -s http://localhost/ | grep -q 'live reload check' || fail 'Template changes are not visible'

echo 'All checks passed.'
