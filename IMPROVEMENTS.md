# Děvín Booking: Security, Deployment and Maintainability

`devin-booking` is a Laravel 13 + FilamentPHP 5 cabin-rental booking system. It exposes a public
booking form (Livewire) with live availability, an admin panel, automatic deposit and reminder
handling, and Fio payment import. It runs as a Docker Compose stack (`app`, `queue`, `scheduler`,
`db`, `backup`, `caddy`) with Caddy terminating TLS in front of an nginx + php-fpm container.

## Open

### Decisions for the owner
- **Payments after the move to ČSOB.** The Fio import stops being useful once the account moves.
  The Comgate plan is in the appendix below and needs a merchant account with test credentials.
  Until then, payments can be written down by hand.
- **How long guest data is kept.** Nothing deletes old bookings. Once a period is decided, a
  scheduled command can remove or anonymise them.
- **Consent to publish the name.** The form requires it together with the consent to process
  personal data. Consent that cannot be refused is weak under GDPR, so a separate optional checkbox
  is safer. The calendar already shows "Obsazeno" for bookings without it.
- **What user managers may do.** An account with only "Může spravovat uživatele" can give itself or
  others every permission except super admin, including finances, which covers the bank account guests
  pay to. It can also set the password of any administrator who is not a super admin. Give it only to
  people you would trust with all of that, or decide that nobody may grant a permission they lack.
- **Offsite backups (#15).** Backups are checked, private and restored in CI, but they stay on the
  same server. They need an account at some storage provider and a key for encryption.

### Technical
- **MySQL 8.0** gets no more updates since April 2026. Move to 8.4 LTS with a backup at hand,
  because the data files cannot go back to 8.0.
- **Uptime monitoring.** The app reports its own problems, but not that the server is down. Point
  an external service at `/health`.
- **CSP** still allows inline scripts, which Livewire and Filament need.

## Resolved findings

| # | Finding | How it is solved |
|---|---|---|
| 0 | The Fio import never ran | Rewritten (`FioPaymentImporter`) with tests for the real response format. It asks for a date range instead of moving the bank's checkpoint, adds partial payments up, and credits each transaction once. |
| 1 | The Fio token was logged | Only the operation name and status are logged. A test checks that failures never reveal the token. **If the old version ever ran with a token, replace the token.** |
| 2 | Proxies were not trusted | `TRUSTED_PROXIES=*` in `.env.example`, because only Caddy can reach the app |
| 3 | HTTPS was not enforced | CI checks that pages link only to HTTPS and cookies are secure; HSTS in Caddy |
| 4 | Volumes kept old code | No `vendor` volume. Compiled templates are outside the storage volume. |
| 5 | No security headers | `SecurityHeaders` middleware with a CSP; no third-party scripts, styles or fonts |
| 6 | Admin login protection | Filament limits login attempts; optional two-factor login; passwords have at least 12 characters |
| 7 | Manual deployment steps | The app container migrates and builds caches on start |
| 8 | No OPcache | Configured in `deploy/php.ini` |
| 9 | Ignored reservations | Only limits are left, which Compose applies |
| 10 | No health check | The app has one, and the other services wait for it |
| 11 | No tests | Prices, deposits, capacity, payments, reminders, e-mails, admin forms and upgrades are covered |
| 12 | No CI | `.github/workflows/ci.yml`, including a start of both stacks and a restore of a backup |
| 13 | Stray files | Removed. `.env.example` replaced `.env.deploy`. The Fio PDF stays as documentation, outside the image. |
| 14 | Image contents | Multi-stage build without build tools, non-root processes, no `.env` files |
| 16 | Guests who paid could be cancelled while the bank import was down | `bookings:process-pending` waits until the import has succeeded after the deadline, and alerts admins |
| 17 | Visitor IP addresses and guest e-mail addresses in the cache table and log | Only a keyed fingerprint of the IP address is stored, expired cache entries are deleted every night, and refused e-mails are logged without the address |
| 18 | Nobody was told about bank payments without a matching variable symbol, and the booking was then cancelled as unpaid | Administrators get an e-mail as soon as the import finds one, and every morning while it waits |
| 19 | Guest e-mails were given up after a mail outage of two minutes, and a retry used the old address | They are retried for over an hour and always go to the address the booking has now |
| 20 | A long stay made the availability check take seconds while other guests waited for its lock | One pass over arrivals and departures |
| 21 | Made-up booking links told which booking numbers exist | The signature is checked before the booking is looked up |
| 22 | A free booking that later got a price was confirmed without its deposit | It goes back to unpaid and gets a deadline, unless the deposit has been paid |
| 23 | A payment in euros was credited as the same number of crowns | The currency of each transaction is stored. Other currencies wait for an administrator, who enters the amount in crowns. |
| 24 | Crash notices came for problems that were already handled: a failed import or health check and every retried e-mail | They are reported once, by the message meant for them |
| 25 | A failed database query inside a page wrote guest data into the log | The values of the query are left out however deep the error is wrapped |
| 26 | IP addresses and browsers of visitors were in the `sessions` table and so in every backup | They are not stored |
| 27 | After a corrected e-mail address the guest never got the booking | A changed address gets the current state of the booking |
| 28 | A bank import with only a token or only a start date was silently off | The system health page and the morning check warn about it |
| 29 | Unfinished dumps of interrupted backups stayed on the disk with guest data | The backup service deletes them when it starts |

Meilisearch was never used and is gone.

---

## Appendix — Build vs. Buy, Hosting & Pricing (optimized for lowest cost)

This app is really two things: (1) a **custom shared-bed availability + pricing engine**
(per-night capacity, guest categories, whole-cabin blocking, deposits, Czech *variable
symbol*) — the genuine product, hard to buy off-the-shelf; and (2) a large pile of
**self-hosted plumbing + a poll-based bank reconciler** — which is where almost all the risk
lives and which is cheap to replace with managed pieces. Recommendation: **keep the brain,
rent the plumbing.** A full booking SaaS (Lodgify/Smoobu/Beds24) is rejected because those
model a property as one atomic unit and won't support the shared-bed-by-category model or the
Czech bank-transfer flow without giving one of them up.

### Payments — cheapest is to keep bank transfer
Bank transfer via Fio has **0% transaction fees**; every card gateway takes a cut, so a paid
gateway is a reliability/UX upgrade, not a cost saving.

| Option | Per-transaction | Monthly | Notes |
|---|---|---|---|
| **Keep Fio bank transfer** (current) | **0%** | **0 Kč** | Cheapest. |
| Comgate | 0.79–0.99% (cards) | 0–149 Kč | Cheapest CZ card gateway; free setup/payouts; prices frozen to 31 Dec 2026. |
| GoPay | low %, tiered | 0 Kč if turnover >50k/mo, else 80 Kč | Comparable. |

Variable-symbol matching is inherent to *any* bank-transfer method. A gateway only removes it
if you move to **card** payments (signed, pushed webhooks instead of 10-min polling) — worth it
only if you want cards or the polling keeps causing incidents.

### Hosting — cheapest reliable options

| Option | Cost/mo | What you get | Ops burden |
|---|---|---|---|
| **Hetzner CX22 + existing (hardened) Compose** | **~€3.79 (~$4)** | Cheapest solid EU VPS, 20 TB traffic | You patch/deploy (compose already exists) |
| **Hetzner + Ploi** | ~$12 total | Managed deploys, migrate-on-deploy, SSL, backups, monitoring | Low |
| Hetzner + Laravel Forge | ~$16 total | Same idea, 1 server on Hobby | Low |
| Laravel Cloud | $5 credit + usage (~$15–30+ realistic) | Zero-ops, but always-on web+queue+scheduler means scale-to-zero doesn't help | None |
| Full booking SaaS | ~$30–50+ | No servers | None, but **doesn't fit the model** |

### Near-free supporting services
- **Email:** Resend free tier (3,000/mo) = **$0**, or Amazon SES (~$0.10 / 1,000). Replaces raw
  SMTP with real deliverability + bounce handling.
- **Backups:** keep MySQL on the VPS; ship nightly dumps **offsite** to Backblaze B2 or a
  Hetzner Storage Box (~€0–3/mo). Cheaply fixes #15.
- **Managed DB (PlanetScale/DO/RDS ~$15+/mo):** skip for cost reasons; offsite dumps cover the
  real risk at this scale.

### Cheapest recommended architecture (keeps the custom model)
- **Host:** Hetzner CX22 (~$4), optionally + Ploi (+$8) to drop the babysitting
- **Payments:** keep Fio bank transfer ($0)
- **Email:** Resend free tier ($0)
- **Backups:** dumps → Backblaze B2 (~$0)
- **Total: ~$4/mo DIY, or ~$12/mo hands-off** — vs. $30–50+ for a SaaS that wouldn't fit.

_Pricing verified August 2026; Czech gateway rates frozen to end-2026 per Comgate. Sources:
Comgate online-payments pricing, GoPay ceník, Laravel Cloud pricing, Hetzner Cloud pricing,
Ploi/Forge pricing pages, Resend/SES/Postmark pricing. Figures drift — re-check before
committing spend._

---

## Appendix — Payment migration: Fio Bank → Comgate (bank switching to ČSOB)

### Why
The bank is moving to **ČSOB**, which has no Fio-style token API, so the current
`bookings:process-fio-payments` polling reconciliation will stop working. Replace it with the
**Comgate** gateway. Chosen setup: **deposit-only** payment per booking; checkout offers **all
methods** (card, QR/bank transfer, Apple/Google Pay).

### How Comgate verifies a QR / bank-transfer payment
The QR the customer scans contains **Comgate's own collection account** and a **unique variable
symbol Comgate assigns** (the customer can't change amount, VS, or recipient). So the money lands
in Comgate's account and **Comgate** matches the incoming transfer by that VS — you never read a
bank. Flow:
1. On booking creation, the app calls Comgate to **create a payment** for the deposit, passing the
   booking's `variable_symbol` as `refId`; Comgate returns a `transId` + payment URL.
2. Customer pays (card = instant; QR/bank transfer = pending until funds arrive, seconds to hours
   unless instant payment).
3. Comgate matches the transfer on its side, flips `PENDING → PAID`, and **pushes a callback**
   (`id`/transId, `refId`, `status`) to the app — retried up to ~1,000× until it gets a 2xx.
4. The app **verifies via Comgate's `/status` endpoint** with the `transId` (never trusting raw
   callback params), then marks the booking paid.
5. Comgate **settles payouts to the ČSOB account** in daily/monthly batches. ČSOB only *receives*
   money; nothing reconciles against it — which is exactly why the missing ČSOB API stops mattering.

### Fit with the existing "QR in email" model
The confirmation email swaps the SPD QR-platba image for a **"Zaplatit zálohu" button** to the
Comgate payment URL (optionally plus a QR *of that URL* for mobile). Bank-transfer-by-scan still
exists — as a method **on Comgate's page** — but now Comgate confirms it automatically.

### Customer-facing copy to add (payment/confirmation email + booking form)
Because QR/standard bank transfers are **not instant**, the customer must be told the reservation
is not final until the money actually arrives. Add a short notice near the pay button (and on the
booking form), e.g. in Czech:

> **Rezervace je závazně potvrzena až po připsání platby.** Do té doby může být rezervace
> zrušena (např. při vypršení lhůty pro úhradu nebo obsazení termínu). Pro okamžité potvrzení
> doporučujeme platbu **kartou** nebo **okamžitým převodem** — běžný bankovní převod se může
> připisovat i několik hodin.

(EN: "Your reservation is only firmly confirmed once the payment is received. Until then it may
still be cancelled — e.g. if the payment deadline lapses or the dates fill up. For instant
confirmation we recommend paying by **card** or **instant transfer**; a standard bank transfer can
take several hours to arrive.") Place it in `resources/views/emails/booking-created-confirmation.blade.php`
and on the public form (`resources/views/livewire/booking-form.blade.php`).

### Reuses the existing status machinery (minimal new code)
- `Booking::booted()/saving()` already sets `status = deposit_paid` when
  `paid_amount >= deposit_amount` and disables the deadline — **unchanged**.
- `BookingObserver::updated()` already emails `DepositFullReceived` on that transition —
  **unchanged**. The webhook just sets `paid_amount = deposit_amount` and saves.
- `booking->variable_symbol` → Comgate `refId`; `processed_transactions` → Comgate transId
  dedupe/audit (no schema change).

### Change surface
- **Add:** `comgate-payments/sdk-php`; `config/services.php` `comgate` block
  (`COMGATE_MERCHANT`/`COMGATE_SECRET`/`COMGATE_TEST`); `app/Services/ComgateClient.php`
  (create payment + status, no secret logging); `bookings.comgate_transid` / `comgate_pay_url`
  columns; payment creation in `BookingObserver::created()`; `POST /webhooks/comgate` controller.
- **Change:** `BookingCreatedConfirmation` + its blade views (pay button instead of SPD QR).
- **Remove:** `FioBankApiClient`, `ProcessFioBankPayments` + Fio test commands, the
  `bookings:process-fio-payments` schedule, `services.fio_bank`, `FIO_BANK_*`, and
  (optionally) `dfridrich/qr-platba`.
- **Keep:** `bookings:process-pending` (reminders/auto-cancel — bank transfer can lag/never
  arrive, so the deadline still matters).

### Cost note
This is the point where the current **0%** bank-transfer fee is traded for Comgate's
**0.79–0.99%** (cards) in exchange for reliable, automated reconciliation — unavoidable once Fio
(free polling) is gone, since ČSOB won't auto-reconcile.

### Verification (Comgate sandbox)
`COMGATE_TEST=true` + dev stack/Mailpit → book → pay (card + QR) → callback verified via `/status`
→ booking `deposit_paid` + `DepositFullReceived` email → replay callback is idempotent → unpaid
booking still auto-cancels via `bookings:process-pending` → no secrets in `bookings.log`.

_Comgate mechanics per apidoc.comgate.cz (payment process, REST API, payment methods) and
help.comgate.cz (bank transfers / variable symbol), verified August 2026._
