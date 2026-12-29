# Maintenance

The app watches itself. Every morning at 9:00 it e-mails `ADMIN_CRASH_EMAILS` when a backup is
missing, the scheduler or the e-mail queue is stuck, a payment waits to be assigned to a booking, or
a setting is incomplete. The same information is in the administration under **Zdraví systému**. Run
it by hand with
`docker compose exec app php artisan app:check-health`.

It cannot report that the whole server is down. A free uptime service that checks
`https://your-domain/health` covers that.

## Every month

- `docker compose ps`: everything is `Up`, `app` and `db` are `healthy`.
- `df -h`: at least 20 % of the disk is free.
- Copy the latest backup off the server.
- Install updates: `git pull`, then `docker compose pull caddy` and `docker compose up -d --build --wait`.

## Twice a year

- Restore a backup on another computer (see `DEPLOY.md`) and check that the bookings are there.
- Delete accounts of administrators who no longer need them.
- Delete old bookings you no longer need to keep. They contain personal data.

## When something is wrong

| Problem | What to do |
|---|---|
| The site is down | `docker compose ps`, then `docker compose logs app --tail=100` and `docker compose restart app` |
| No HTTPS | `docker compose logs caddy --tail=100`. The domain must point to the server and ports 80 and 443 must be open. |
| Guests get no e-mails | `docker compose logs queue --tail=100`. E-mails are retried for about an hour. After that, fix the SMTP settings or the guest's address and run `docker compose exec app php artisan queue:retry all`. |
| No reminders or bank payments | `docker compose logs scheduler --tail=100`, then the `bookings` log below |
| A payment is missing | **Přijaté platby** in the administration, then `docker compose exec app php artisan bookings:process-fio-payments --dry-run` |

Detailed logs are in the `storage/logs` directory of the app container: `laravel-*.log` for errors
and `bookings-*.log` for payments and cancellations (kept for 90 days).

## Never on production

- `docker compose down -v` or `docker volume rm`: deletes the database.
- `php artisan migrate:fresh` or `db:wipe`: deletes the database.
- `docker compose -f compose.dev.yaml ...`: that is the development stack.
