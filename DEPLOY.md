# Deployment

Production is one Linux server running the Docker stack from `compose.yaml`. The server needs a
domain with an A record pointing to it, and ports 80 and 443 open.

## 1. Prepare the server (Ubuntu)

1. Install Docker Engine with the Compose plugin and Git.
2. Allow only SSH and web traffic:

   ```bash
   sudo ufw allow OpenSSH
   sudo ufw allow 80/tcp
   sudo ufw allow 443
   sudo ufw enable
   ```

3. Turn on automatic security updates: `sudo apt install unattended-upgrades` and
   `sudo dpkg-reconfigure unattended-upgrades`.
4. Clone the repository, for example to `/srv/devin-booking`. All commands below run there.

## 2. Settings

```bash
cp .env.example .env
chmod 600 .env
```

`.env.example` explains every value. Fill in at least:

| Value | Notes |
|---|---|
| `APP_KEY` | `echo "base64:$(openssl rand -base64 32)"`. Keep a copy outside the server. Two-factor logins and private booking links stop working when it changes. |
| `APP_URL`, `APP_PRIMARY_DOMAIN` | The same domain, the first one with `https://` |
| `LETSENCRYPT_ACCOUNT_EMAIL` | For notices about the HTTPS certificate |
| `DB_PASSWORD`, `DB_ROOT_PASSWORD` | `openssl rand -hex 24`. They only apply when the database is first created. |
| `MAIL_*` | SMTP account that sends the e-mails to guests |
| `ADMIN_CRASH_EMAILS` | Who hears about errors, failed backups and unclear payments |

## 3. First start

```bash
docker compose up -d --build --wait
docker compose exec app php artisan app:create-admin
docker compose exec app php artisan app:send-test-emails you@example.com
```

The app container creates and updates the database tables by itself. The second command asks for
the name, e-mail and password of the first administrator. The third one sends one of every e-mail,
so you can check that they arrive and look right.

Then sign in at `https://your-domain/admin`:

1. **Profil:** turn on two-factor login.
2. **Obecné nastavení:** check the prices and capacity, and fill in the bank account, the contact
   e-mail and phone, and the links to the house rules and the privacy policy.
3. **Zdraví systému:** everything should be green a few minutes after the start.

## 4. Payments

Without the bank import, write payments down with the **Zapsat platbu** button at a booking.

To import payments from Fio banka automatically:

1. In Fio internet banking, create an API token that can only read ("pouze sledovat účet").
2. Set `FIO_BANK_API_TOKEN` and `FIO_BANK_IMPORT_FROM` in `.env`. The date is the first day to
   import from. **Payments from that day on must not have been written down by hand,** or they
   would count twice.
3. Apply the settings and look at what the import would do, without changing anything:

   ```bash
   docker compose up -d --wait
   docker compose exec app php artisan bookings:process-fio-payments --dry-run
   ```

The import then runs every 10 minutes from 7:00 to 21:50. Payments it cannot match wait in
**Přijaté platby**, where you assign them to a booking.

## 5. New version

```bash
git pull
docker compose up -d --build --wait
```

Database changes and caches are handled on start. The site is unavailable for a few seconds.
If `--wait` reports a problem, look at `docker compose logs app`.

### Upgrading a server installed before version 0.0.2

1. Make a backup and copy it off the server.
2. Compare your `.env` with `.env.example`. `TRUSTED_PROXIES=*` and `FIO_BANK_IMPORT_FROM` are new or
   have a new meaning. The `MEILI*`, `SCOUT*`, `REDIS*`, `AWS*` and `MAIL_ENCRYPTION` lines can go.
3. The containers no longer run as root. Hand over the files that older versions left behind:

   ```bash
   docker compose build
   docker compose run --rm --no-deps --user root --entrypoint chown app -R www-data:www-data storage
   ```

4. Start it with `docker compose up -d --wait --remove-orphans`.

If two bookings share a variable symbol, the start stops with a message listing them. Give each
booking its own symbol and start again.

## 6. Backups

The `backup` container saves the whole database to `backups/` on every start and then once a day,
checks each file, and deletes files older than 30 days. Only root can read them, because they
contain guest data. When backups stop, administrators get an e-mail.

**The files are on the same server as the database.** Copy them somewhere else regularly, encrypted.

To restore a backup:

```bash
docker compose stop caddy queue scheduler backup
sudo gzip -dc backups/backup-YYYY-MM-DD-HHMMSS.sql.gz \
  | docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE"'
docker compose restart app
docker compose up -d --wait
```

CI performs this restore on every push (`tests/Stack/production.sh`).
