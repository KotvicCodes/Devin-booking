# Děvín Booking Management System

Laravel booking and administration system for a cabin rental. The app provides a Filament admin panel, a public booking form with live availability, automatic deposit and reminder handling, and Fio Bank payment import.

## Tech Stack

- Framework: Laravel 13
- PHP: 8.4.1+
- Admin panel: FilamentPHP 5
- Frontend: Livewire, FullCalendar, Flatpickr, Vite, Tailwind CSS 4
- Database: MySQL
- Node.js: 22.12+ (frontend build and development tools)
- Settings: spatie/laravel-settings
- Payments: Fio Bank API integration

## Running The App

The only requirement is Docker. The development stack comes with demo data and a local mailbox, and
never sends a real e-mail:

```bash
docker compose -f compose.dev.yaml up -d --build --wait
docker compose -f compose.dev.yaml exec app php artisan db:seed
```

- <http://localhost>: the public booking page
- <http://localhost/admin>: the administration. Sign in as `admin@example.com` (everything) or
  `spravce@example.com` (can only view bookings), both with the password `demo-password-123`.
- <http://localhost:8025>: every e-mail the app sent

To simulate an incoming bank payment, use the variable symbol of a booking and an amount in crowns:

```bash
docker compose -f compose.dev.yaml exec app php artisan bookings:test-fio-payment 26121234 1360
```

PHP and template changes show up immediately. After a change in `resources/css`, `resources/js` or
the dependencies, run the first command again. To start over with an empty database, run
`docker compose -f compose.dev.yaml down -v`. That is safe only for the development stack.

Production uses `compose.yaml` with `.env`, see `DEPLOY.md`.

### Frontend

The image builds the frontend. To build it outside Docker, run `composer install` first, because
the admin theme uses stylesheets from `vendor/`, and then `npm ci` and `npm run build`.
The build writes the application version from `package.json` to `public/build/version.json`.

Filament's asset publishing command applies compatibility fixes for the reviewed 5.12.7
bundles automatically, including during `composer install` and `filament:upgrade`.
The fixes preserve sidebar preferences, release modal focus and scroll locks, recover
notification pulls with bounded retries, and handle table request failures and Escape.
Publishing fails if a bundle no longer matches a reviewed fix, so review these fixes
when updating Filament and remove them when the upstream release includes them.
Run `npm run test:frontend` to check the shipped JavaScript behavior; the isolated PHP
suite also verifies that republishing retains the fixes.

## Development

### Tests

```bash
docker compose -f compose.test.yaml run --rm test                               # everything
docker compose -f compose.test.yaml run --rm test --filter=BookingForm          # one test class
docker compose -f compose.test.yaml run --rm test vendor/bin/pint --test app    # code style
npm run test:frontend
```

- The test stack uses its own throwaway database and mounts the source read-only.
- Rebuild its image after a change in `composer.json` or `composer.lock`: add `--build` after `run`.
- Mount every new top-level source folder in `compose.test.yaml`.
- Keep MySQL for tests. The booking form uses a MySQL lock that SQLite does not have.
- GitHub Actions runs the tests on every push, and also starts the production and development
  stacks and checks them from the outside (`tests/Stack`).

### Conventions

- **Payments:** to mark a booking as paid, change `paid_amount` and save it, never `status`. The
  model then sets the status and the observer sends the e-mails.
- **Money** is in whole crowns. Comgate will need haléře (×100).
- **Stays that have ended or have no e-mail** get no messages and no payment deadline. Free stays
  have no deadline either. New notifications must follow the same rules.
- **Logs** never contain tokens, addresses with tokens or guest data. Payment events go to the
  `bookings` channel.
- **Bug fixes** come with a test that fails without the fix.
- **Texts for guests** are in Czech.
- Update `IMPROVEMENTS.md` together with changes to payments, deployment or security.

## What The App Does

### Admin Access

Access control is based on boolean flags on the `users` table:

- `is_super_admin`
- `can_manage_users`
- `can_view_bookings`
- `can_edit_bookings` (includes viewing)
- `can_manage_financials`

These are enforced through Laravel policies. Super admins bypass the checks.

### Bookings

Bookings are managed through `BookingResource`.

- Guest counts are tracked for graduates, students, children, externals, and dogs.
- Dogs affect pricing but do not count toward bed capacity.
- `reserve_whole` blocks overlapping public bookings.
- `total_price`, `deposit_amount`, and `variable_symbol` are handled in the `Booking` model save logic.
- A price or deposit typed by an administrator is kept. Automatic amounts follow the dates and guests.
- Every booking has its own payment deadline (`payment_due_at`). Changing the setting affects new bookings only. It is never later than the arrival.
- If `customer_email` is missing, confirmation and deadline enforcement are disabled.
- If `total_price` is `0`, the booking is treated as paid and payment enforcement is disabled.

### Settings And Calendar

- Global pricing, bank details, capacity, pending window, and deposit percentage live in `App\Settings\GeneralSettings`.
- The settings page is `App\Filament\Pages\GeneralSettings`.
- The reservation calendar is shown on `App\Filament\Pages\Calendar` through `App\Livewire\BookingCalendarWidget`.

### Public Booking Flow

The homepage renders `resources/views/booking.blade.php`.

- A read-only FullCalendar view shows active bookings.
- A Livewire form (`App\Livewire\BookingForm`) handles reservation submission.
- Availability is served from `/api/availability`.
- The booking form enforces capacity and overlap rules server-side with rate limiting and a database lock.
- After submitting, the guest gets a private page (`/rezervace/{id}` with a signed link) with the booking status and payment QR code. The confirmation e-mail links to it.
- The pages load nothing from other servers.

The public API returns cabin rules and active bookings only. A guest name is included only with consent.

### Background Jobs And Email

Email templates live in `resources/views/emails/`.

- `App\Observers\BookingObserver` queues booking confirmation and update emails after commit.
- `bookings:process-pending` reminds guests 3 days and 1 day before the deadline and cancels unpaid bookings at noon after it. It never cancels a stay that has already started, and it waits while the bank import is behind.
- `bookings:process-fio-payments` imports payments from Fio banka and adds them to bookings by variable symbol. Admins get an e-mail about payments it cannot match, which includes all payments in other currencies than crowns. It is off until a token and a start date are set.
- Processed bank transactions are stored in `processed_transactions` to prevent duplicates.
- E-mails are retried after 1 minute, 10 minutes and 1 hour when the mail server refuses them, and guest e-mails always go to the current address of the booking.
- Failed queue jobs and production exceptions can send crash notices to `ADMIN_CRASH_EMAILS`.

## Scheduled Tasks

Defined in `routes/console.php`:

- `bookings:process-pending` at 8:00, 12:00 and 20:00
- `bookings:process-fio-payments` every 10 minutes from 7:00 to 21:50, when configured
- `app:check-health --mail` at 9:00

## Documentation

- `DEPLOY.md`: installation, upgrades, bank import, backups
- `MAINTENANCE.md`: regular checks and troubleshooting
- `IMPROVEMENTS.md`: open topics and the planned payment gateway
- **Návod k systému** in the administration: how bookings, payments and e-mails behave (in Czech)
