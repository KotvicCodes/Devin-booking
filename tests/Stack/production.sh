#!/bin/bash
# Checks a running production stack from the outside. Only for a throwaway stack: it adds a
# booking and restores a backup. CI runs it after `docker compose up`, see .github/workflows/ci.yml.
set -euo pipefail

site=https://localhost
web() { curl --silent --show-error --insecure --max-time 20 "$@"; }
artisan() { docker compose exec -T app php artisan "$@"; }
step() { echo "--- $*"; }
fail() { echo "FAILED: $*" >&2; exit 1; }

step 'Pages answer over HTTPS'
for path in / /health /api/availability /admin/login /build/version.json; do
    status=$(web --retry 10 --retry-all-errors --retry-delay 1 -o /dev/null -w '%{http_code}' "$site$path")
    [ "$status" = 200 ] || fail "$path returned $status"
done
[ "$(curl -s -o /dev/null -w '%{http_code}' http://localhost/)" = 308 ] || fail 'HTTP is not redirected to HTTPS'
[ "$(web -o /dev/null -w '%{http_code}' "$site/nothing.php")" = 404 ] || fail 'An unknown PHP file did not return 404'
[ "$(web -o /dev/null -w '%{http_code}' "$site/.env")" = 404 ] || fail 'A hidden file did not return 404'

step 'Every stylesheet and script on the pages loads'
for page in / /admin/login; do
    # The proxy must be trusted, otherwise the addresses start with http:// and browsers block them.
    html=$(web "$site$page")
    if grep -oE '(src|href)="http://[^"]+' <<<"$html"; then fail "$page links to plain HTTP"; fi
    while read -r asset; do
        [[ $asset = /* ]] && asset="$site$asset"
        status=$(web -o /dev/null -w '%{http_code}' "$asset")
        [ "$status" = 200 ] || fail "$asset returned $status"
    done < <(grep -oE '(src|href)="[^"]+\.(js|css)[^"]*"' <<<"$html" | sed -E 's/^[a-z]+="//; s/"$//; s/&amp;/\&/g' | sort -u)
done

step 'Security headers and cookies'
headers=$(web -D - -o /dev/null "$site/")
for header in strict-transport-security content-security-policy x-content-type-options x-frame-options referrer-policy; do
    grep -qi "^$header:" <<<"$headers" || fail "$header is missing"
done
if grep -i '^set-cookie:' <<<"$headers" | grep -qvi '; secure'; then fail 'A cookie is not marked as secure'; fi
if grep -qi '^x-powered-by:' <<<"$headers"; then fail 'The PHP version is visible'; fi

step 'Nothing runs as root, no secrets in the image'
for service in app queue scheduler; do
    [ "$(docker compose exec -T "$service" id -un)" = www-data ] || fail "$service runs as root"
done
if docker compose exec -T app sh -c 'ls -A | grep -E "^\.(env|dev\.env)"'; then fail 'Settings files are in the image'; fi
if docker compose exec -T app sh -c 'touch app/x 2>/dev/null'; then fail 'The app can change its own code'; fi

step 'A booking gets a private page and its e-mail leaves the queue'
artisan tinker --execute '
    app(App\Settings\GeneralSettings::class)->fill(["bank_account_number" => "19-2000145399", "bank_code" => "0800", "contact_email" => "chata@example.com"])->save();
    $booking = App\Models\Booking::create(["customer_name" => "Smoke Test", "customer_email" => "smoke@example.com", "start_date" => today()->addDays(30), "end_date" => today()->addDays(32), "graduate_count" => 2]);
    echo "URL=".$booking->statusUrl().PHP_EOL;' | tee /tmp/booking.txt
url=$(sed -n 's/^URL=//p' /tmp/booking.txt)
[[ $url = https://localhost/* ]] || fail 'The private link does not use the public address'
web "$url" | grep -q 19-2000145399 || fail 'The private page does not show the bank account'
[ "$(web -o /dev/null -w '%{http_code}' "${url}0")" = 403 ] || fail 'A changed link was accepted'
for _ in $(seq 30); do
    sent=$(docker compose exec -T app sh -c 'cat storage/logs/*.log' | grep -c '^To: smoke@example.com' || true)
    [ "$sent" -ge 1 ] && break
    sleep 1
done
[ "$sent" = 1 ] || fail "Expected one e-mail, found $sent"

step 'A backup exists, is private and can be restored'
for _ in $(seq 30); do
    backup=$(sudo sh -c 'ls backups/backup-*.sql.gz 2>/dev/null' | tail -n 1)
    [ -n "$backup" ] && break
    sleep 1
done
[ -n "$backup" ] || fail 'There is no backup'
[ "$(stat -c %a "$backup")" = 600 ] || fail 'Other users can read the backup'
sudo touch backups/backup-interrupted.sql.gz.part
docker compose restart backup # makes a new backup, this time with the booking in it
for _ in $(seq 60); do
    backup=$(sudo sh -c 'ls backups/backup-*.sql.gz' | tail -n 1)
    if sudo gzip -dc "$backup" | grep -q 'Smoke Test'; then break; fi
    sleep 1
done
if sudo test -e backups/backup-interrupted.sql.gz.part; then fail 'An interrupted backup was not deleted'; fi
docker compose exec -T app php artisan tinker --execute 'App\Models\Booking::query()->delete(); echo App\Models\Booking::count();' | grep -qx 0
sudo gzip -dc "$backup" | docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE"'
[ "$(artisan tinker --execute 'echo App\Models\Booking::count();' | tail -n 1)" = 1 ] || fail 'The restored database has no booking'

step 'The scheduler runs and the app considers itself healthy'
for _ in $(seq 75); do
    if artisan app:check-health > /tmp/health.txt; then healthy=1; break; fi
    sleep 1
done
[ "${healthy:-0}" = 1 ] || fail "$(cat /tmp/health.txt)"

step 'Seeding demo data is refused in production'
if artisan db:seed --force > /dev/null 2>&1; then fail 'Demo data can be written into production'; fi

echo 'All checks passed.'
