# Aima Ormoc

A web system for coordinating **blood inventory, donors, blood requests and blood drives** across a blood bank and the blood stations and hospitals around it. It was built for a pilot in Ormoc City, Leyte, Philippines.

Aima Ormoc gives each kind of user their own screen:

- **Blood banks and blood stations** record donations, track every blood unit from collection to issue, send units between facilities, make and fill blood requests, and run blood drives.
- **Donors** see when they can give next, which requests and drives need them, and their own donation history.
- **App administrators** register facilities and manage accounts.
- **The public** can see which facilities are low on blood, open blood requests that were shared, and upcoming blood drives, without signing in.

A separate mobile app (Flutter, donors only) uses this project's API. It lives in its own repository.

> **Status:** a pilot-stage research project. It has been run with real users for testing, not as a certified clinical system. Read [Data protection](#data-protection) before putting real people's information in it.

---

## Contents

1. [Features](#features)
2. [Who uses what](#who-uses-what)
3. [Built with](#built-with)
4. [What you need](#what-you-need)
5. [Installation](#installation)
6. [Configuration](#configuration)
7. [Running it](#running-it)
8. [Deploying](#deploying)
9. [Tests and code style](#tests-and-code-style)
10. [The mobile API](#the-mobile-api)
11. [Documentation](#documentation)
12. [Data protection](#data-protection)
13. [Contributing and license](#contributing-and-license)
14. [Credits](#credits)

---

## Features

- **Donors:** registration, profiles, donation history, eligibility and the waiting period between donations, reminders, and a donor directory for blood banks.
- **Donation recording:** a step-by-step flow from the first interview through examination, initial screening, collection and processing, with a draft saved as staff go.
- **Blood inventory:** every unit tracked with a handheld barcode scanner, with storage, expiry, issue and return, batches sent between facilities, and a network-wide stock view.
- **Blood requests:** requests for a named patient, matched to units of exactly the same blood type and Rh, with crossmatch results, and optional publication to the network and to matching donors.
- **Blood drives:** scheduling, partner facilities, and donor participation.
- **Notifications:** in-app, email, text message, and push (browser and Android).
- **Sign-in security:** one-time codes by email or text, trusted devices, and forced password changes.
- **Audit and compliance:** one trail for identity and security events and separate logs for blood-unit, donation, request and drive activity; scheduled retention and anonymisation of personal data.
- **Reports:** summary reports for facilities and administrators, as PDF.
- **Location:** facilities and drives are placed on a map; distances are straight-line, worked out from stored coordinates. A donor's live position is reduced to the nearest barangay, and the exact position is never stored.

---

## Who uses what

| Panel | Address | For |
|---|---|---|
| Public site | `/` | Anyone: facility stock levels, shared requests, blood drives, a donation guide. |
| Donor panel | `/donor` | Donors. |
| Facility panel | `/facility` | Staff and administrators of a blood bank or blood station. |
| Administrator panel | `/admin` | App administrators. |

An account's rights depend on two separate facts: its role (`STAFF` or `ADMINISTRATOR`) and its facility's kind (`BLOOD_BANK` or `BLOOD_STATION`). Some features are for blood banks only.

---

## Built with

- **Laravel 12** (PHP 8.4) with Sanctum for API tokens
- **Filament 5** (Livewire 4) for the donor, facility and administrator panels
- **React 19** with **Inertia 2**, TypeScript, Vite and Tailwind CSS 4 for the public site
- **MySQL**
- **Pest** for tests
- **Leaflet** with OpenStreetMap tiles and the Nominatim geocoder for maps (no Google Maps and no API key)

Exact versions are locked in `composer.lock` and `package-lock.json`; run `composer licenses` for the PHP licenses.

---

## What you need

- PHP 8.4 with these extensions: `mbstring`, `intl`, `openssl`, `curl`, `zip`, `gd`, `fileinfo`, `dom`, `xml`, `pdo_mysql`
- [Composer](https://getcomposer.org/) 2
- Node.js 22 or newer (24 is what the project uses) and npm
- MySQL 8
- A way to receive email while developing. [Mailpit](https://mailpit.axllent.org) is the easiest: it catches every message in a local inbox and sends nothing out.

---

## Installation

```bash
git clone https://github.com/Coder-Lazuli/aima-ormoc.git aima-ormoc
cd aima-ormoc

composer install
npm ci

cp .env.example .env
php artisan key:generate
```

Create an empty MySQL database (the example uses `aima_ormoc`), then edit `.env` as described in [Configuration](#configuration). Then set up the database and the front end:

```bash
php artisan migrate        # creates the tables
php artisan storage:link   # lets the browser load uploaded files and logos
npm run build              # or `npm run dev` while developing
```

### What gets seeded

`php artisan migrate --seed` seeds only what every install needs, in every environment: the reference data (audit action types and notification types), the barangays of Ormoc City, and the first app administrator from `APP_ADMIN_*`. No facilities, donors or test records are made. Each of the four parts can also be run alone:

```bash
php artisan db:seed --class=AuditActionTypeSeeder
php artisan db:seed --class=NotificationTypeSeeder
php artisan db:seed --class=GeographySeeder
php artisan db:seed --class=AppAdminSeeder
```

Sign in to `/admin` and use **Register facility** to add your own blood banks and stations.

> Barangay data comes from `barangays.json`. Only Ormoc City, Leyte is seeded; any other province, city or barangay is added the first time someone uses it.

---

## Configuration

All settings are in `.env`. **Never commit this file**: it holds passwords and keys. `.env.example` lists every setting with a safe starting value. After changing `.env` on a running server, run `php artisan config:clear`, and `php artisan queue:restart` so the queue worker picks the change up.

### Application

| Setting | What it does |
|---|---|
| `APP_ENV` | `local` for development, `production` for a live server. In production the app refuses unsafe sign-in settings (below). |
| `APP_DEBUG` | `true` shows detailed errors. Must be `false` in production. |
| `APP_URL` | The address people use to reach the system. Links in emails and in shared-request previews are built from it, so in production it must be the public `https://` address. |
| `APP_TIMEZONE` | Default `Asia/Manila`. Every stored and shown time uses it. Times already stored are not converted if you change it. |
| `DPO_NAME`, `DPO_EMAIL`, `DPO_ADDRESS` | The Data Protection Officer your Terms and Data Privacy Notice name (Sections 10, 17 and 18). Until you set them the Terms show `[DPO_EMAIL is not set]` and so on, so fill in all three before real people use the system. |

### Database

| Setting | What it does |
|---|---|
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT` | The MySQL server (`mysql`, `127.0.0.1`, `3306` by default). |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | The database and the account that owns it. |
| `TEST_DB_DATABASE` | A **separate, empty** database for the tests. The tests wipe it, so it must never be the one in `DB_DATABASE`. |

### First administrator

| Setting | What it does |
|---|---|
| `APP_ADMIN_EMAIL`, `APP_ADMIN_PASSWORD` | The first app administrator. Use an inbox you can read: a sign-in code is sent to it on every new device. |
| `APP_ADMIN_FIRST_NAME`, `_LAST_NAME`, `_MIDDLE_NAME`, `_BIRTHDATE`, `_SEX`, `_PROVINCE`, `_CITY`, `_BARANGAY` | Their profile. The address must be a barangay listed in `barangays.json` (the example uses one in Ormoc City). |

Change the example password before your first seed.

### Email

| Setting | What it does |
|---|---|
| `MAIL_MAILER` | `smtp` to send, `log` to write mail to `storage/logs/laravel.log`. |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` | Your SMTP server. The example points at Mailpit (`127.0.0.1`, port `1025`). |
| `MAIL_SCHEME` | Empty follows the port: 587 is STARTTLS, 465 is TLS from the start. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | The sender shown on every message. |
| `MAIL_EMBED_LOGO` | `true` attaches the logo inline. Set `false` if a mail filter delays your messages. |

**Mailpit in development:** download it from <https://github.com/axllent/mailpit/releases>, run `mailpit`, and open <http://localhost:8025>. Sign-in codes and links arrive there at once.

**Gmail:** turn on 2-Step Verification, create an app password at <https://myaccount.google.com/apppasswords>, then set `MAIL_MAILER=smtp`, `MAIL_HOST=smtp.gmail.com`, `MAIL_PORT=587`, `MAIL_USERNAME` and `MAIL_FROM_ADDRESS` to the Gmail address and `MAIL_PASSWORD` to the app password. Use a dedicated account. Gmail limits daily volume, so use a proper sending service for production.

### Sign-in codes and account links

| Setting | What it does |
|---|---|
| `OTP_SENDER` | `mail` sends sign-in and contact codes by email; `log` writes them to `storage/logs/laravel.log`. |
| `ACCOUNT_LINK_SENDER` | The same choice for activation and password-reset links. |
| `OTP_LOG_FALLBACK` | Outside production, also writes every code and link to `storage/logs/otp.log` so a tester can read one that never arrived. Anyone who reads that file can set an account's password: never leave it on for a shared or public server. |
| `ACCOUNT_ACTIVATION_HOURS` (24), `ACCOUNT_RESET_MINUTES` (15) | How long an activation or reset link lasts. |
| `ACCOUNT_CODE_MINUTES` (15), `ACCOUNT_CODE_MAX_ATTEMPTS` (5) | How long a code lasts and how many wrong tries end it. |

In production the app **will not start** with `OTP_SENDER=log`, or with `OTP_SENDER=mail` while `MAIL_MAILER` is `log` or `array`, because nobody could receive a code.

### Text messages (optional)

| Setting | What it does |
|---|---|
| `SMS_SENDER` | `smsgate` sends through [SMS Gateway for Android](https://github.com/capcom6/android-sms-gateway); `mail` emails each message to your Mailpit inbox as `<number>@sms.invalid`; `log` writes it to the log. `mail` and `log` do not run in production. |
| `SMS_GATE_URL`, `SMS_GATE_USERNAME`, `SMS_GATE_PASSWORD` | For `smsgate`: the gateway's address and the credentials its app shows. The URL is `https://api.sms-gate.app/3rdparty/v1/messages` for the public cloud, or your phone's own address on the same network. |

Without text messages, an account can still be created and used with an email contact.

### Push notifications (optional)

| Setting | What it does |
|---|---|
| `PUSH_SENDER` | `fcm` sends to Android phones through Firebase Cloud Messaging; `log` writes each push to the log (development only). |
| `FCM_PROJECT_ID`, `FCM_CREDENTIALS_PATH` | Your Firebase project's id, and the full path to its service-account key (JSON). Keep that file outside the repository and the web root. |
| `WEBPUSH_VAPID_PUBLIC_KEY`, `WEBPUSH_VAPID_PRIVATE_KEY`, `WEBPUSH_VAPID_SUBJECT` | Push to donors' browsers. Make the pair once with `php artisan push:vapid-keys` and copy the two lines it prints into `.env`. Keep the same pair for the life of the server: a new pair stops every existing subscription. The subject should be your site's address, not a person's email. |

A push says only that there is something new and carries the notice's id, never its text. Browsers allow push only over `https` (or `localhost`).

### Maps

| Setting | What it does |
|---|---|
| `NOMINATIM_USER_AGENT` | Identifies your installation to OpenStreetMap's address search. Put a real contact in it, as [Nominatim's usage policy](https://operations.osmfoundation.org/policies/nominatim/) asks. |
| `NOMINATIM_BASE_URL` | Defaults to the public Nominatim server. Point it at your own for heavy use. |

### Queue, sessions, cache and files

| Setting | Default | Note |
|---|---|---|
| `QUEUE_CONNECTION` | `database` | Notices are sent by a worker (see [Running it](#running-it)). |
| `SESSION_DRIVER`, `SESSION_LIFETIME` | `database`, `120` | |
| `CACHE_STORE` | `database` | |
| `FILESYSTEM_DISK` | `local` | Uploaded files go to `storage/app/public`; run `php artisan storage:link` once. |

### Testing a pilot with made-up contacts (optional)

`OUTBOUND_GUARD=true` (outside production) stops email to reserved addresses such as `example.com` and `.test`, and texts everything except the numbers listed in `UAT_PHONES`. It keeps seeded or invented contacts from sending real messages to strangers. Each skip is written to `storage/logs/outbound.log`. The `UAT_*` settings belong to the project's own user-testing sessions; leave them empty otherwise.

---

## Running it

For development:

```bash
composer run dev
```

This starts the web server, a queue listener, the log viewer and Vite together. Open <http://localhost:8000>.

Two background processes are **required** and fail silently if you forget them:

```bash
php artisan queue:work      # sends notice emails and texts, and settles a decommissioned facility
php artisan schedule:work   # reminders, retention and anonymisation jobs, stock expiry
```

`composer run dev` runs the queue but **not** the scheduler, so start that one yourself. Without it, donors get no reminders and nothing expires. On a server, run both under Supervisor and cron instead.

Sign in at:

- <http://localhost:8000/admin> with the administrator from `APP_ADMIN_*`
- <http://localhost:8000/facility> as facility staff
- <http://localhost:8000/donor> as a donor

A new device asks for a six-digit code: read it in your Mailpit inbox.

---

## Deploying

1. Set `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL=https://your-domain`. Serve the site over HTTPS.
2. Set real mail (`MAIL_MAILER=smtp`) with `OTP_SENDER=mail` and `ACCOUNT_LINK_SENDER=mail`.
3. Build and cache:

   ```bash
   composer install --no-dev --optimize-autoloader
   npm ci && npm run build
   php artisan migrate --force
   php artisan storage:link
   php artisan config:cache
   php artisan route:cache
   ```

4. Point your web server (Nginx with PHP-FPM, or Apache) at the `public/` folder.
5. Run the queue worker and the scheduler as services (Supervisor for `php artisan queue:work`, a cron entry every minute for `php artisan schedule:run`).
6. After every deploy or `.env` change: `php artisan config:cache` and `php artisan queue:restart`.
7. Back up the database. The application does not do this for you.

The pilot ran on a single small Ubuntu server with Nginx, PHP-FPM and MySQL.

---

## Tests and code style

The tests use [Pest](https://pestphp.com). Run one file at a time against the test database from `TEST_DB_DATABASE`:

```bash
bash scripts/test.sh tests/Feature/Domain/SomeTest.php
```

The script refuses to run if the test database is the same as `DB_DATABASE`. Create the test database empty, once; the tests build its schema. The full suite takes several minutes.

```bash
npm run test:js        # the front-end script tests
./vendor/bin/pint      # PHP formatting
npm run lint           # ESLint
npm run format:check   # Prettier
```

---

## The mobile API

Donors' phones use a versioned API under `/api/v1`. It signs in with Sanctum tokens tied to a trusted device and rate-limits every route. The API description is generated, not hand-written:

```bash
php artisan scramble:export
```

This writes `api.json`, which the mobile app reads to build its client. Commit the new file with any change to `routes/api.php`, a controller or a request class.

---

## Documentation

Two documents are in `docs/official/`:

| File | What it holds |
|---|---|
| `implementation-notes.md` | Settled technical patterns: concurrency control, sign-in, push, notification delivery. |
| `terms-and-conditions.md` | The Terms and Data Privacy Notice shown to users. The app reads this file, so keep it. |

The code and the tests cite requirement numbers (`R4.1`, `R5.6` and so on). They come from the project's own requirements document, which is not part of this repository.

---

## Data protection

This system stores personal and health-related information: names, contacts, birthdates, blood types, donation and screening results, and patient names. If you run it with real people:

- You are responsible for the legal basis, consent, notices, retention and security that apply where you operate (in the Philippines, the Data Privacy Act of 2012, RA 10173, and for HIV-related information, RA 11166).
- The project has built-in measures: personal data is masked in the audit trail, work in progress is stored encrypted and expires, retention and anonymisation jobs run on a schedule, and a donor's exact location is never stored. **Whether these are enough for your use has not been verified**, and the project makes no legal claim.
- The Terms and Data Privacy Notice in `docs/official/terms-and-conditions.md` describe the original pilot. Replace them with your own.
- Never put real data in a development database, and never commit `.env`, key files or database dumps.

---

## Contributing and license

Changes to the project are reviewed and merged by its owner. Before a change, read `docs/official/implementation-notes.md`, and run the tests and code style checks in [Tests and code style](#tests-and-code-style).

**License:** not yet stated. Until the project's owner adds a `LICENSE` file, no license to use, copy or redistribute the code is granted. The third-party packages the project uses carry their own licenses.

---

## Credits

- **Barangay data:** a merge of [barangay](https://github.com/bendlikeabamboo/barangay) by bendlikeabamboo (MIT) and the Philippine Barangay Boundaries: PSGC data © Philippine Statistics Authority (<https://psa.gov.ph/classification/psgc/>) and boundary shapefiles © NAMRIA (v2023-11-06, <https://namria.gov.ph/>).
- **Maps:** map data © [OpenStreetMap contributors](https://www.openstreetmap.org/copyright) (ODbL); rendering by [Leaflet](https://leafletjs.com/) (BSD-2-Clause). Tiles and the Nominatim geocoder follow the OpenStreetMap usage policies.
- Built with the work of the Laravel, Filament, React and Inertia communities and the other open-source packages in `composer.json` and `package.json`.
