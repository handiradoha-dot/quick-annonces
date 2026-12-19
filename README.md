# QuickAnnonces

QuickAnnonces serves one home page at `public/index.html`, with dedicated login, registration, account, and admin pages in `public/`. The PHP endpoints are organized under `api/`, configuration under `config/`, and shared helpers under `includes/`. Form requests go to PHP, which stores records in TiDB Cloud (MySQL compatible) and uploads photos to Cloudinary. The root `Dockerfile.vercel` runs the app with FrankenPHP on Vercel.

## Before deploying

1. Ensure the migrated TiDB Cloud database `quick_annonce` contains the existing QuickAnnonces tables, routines, triggers, and views. This application update does not migrate or modify database schema or data.
2. Set the environment variables listed below in Vercel for Preview and Production, then redeploy.
3. Register the intended administrator, then promote that account directly in MySQL. Replace the example address below with the registered administrator's email:

```sql
UPDATE users SET role = 'admin' WHERE email = 'your-admin-email@example.com';
```

The SQL files in this repository are database setup and maintenance materials; review them against your TiDB Cloud database before running any script. This connection migration does not apply schema changes.

The sample announcement data is in `quickannonces_seed_annonces.sql`. It contains legacy database selection settings; review and update them for the target TiDB database before running. It uses the `youssef.benali@gmail.com` and `salma.elidrissi@gmail.com` accounts and expects the `vehicules`, `velo`, and `informatique-pc` categories to exist.

The previously completed cleanup of sample rows `annonce.id` 34–36 and `categories.id` 8–10 is recorded in `quickannonces_cleanup_test_rows.sql`. It deletes reviews first, verifies the IDs are absent and reports the user count, then commits. This is a historical one-time maintenance script; review its database selection and target rows before use.

The TiDB application does not call stored routines: it calculates the 30-day expiration date in PHP-issued SQL and the protected maintenance endpoint updates expired rows directly. TiDB Cloud does not support the stored procedures, functions, or triggers in the original MySQL setup files. TiDB alternatives are provided in `quickannonces_tidb_database.sql` and `quickannonces_tidb_expiration_migration.sql`; the original SQL files are retained as historical backups. Review the target database before applying any migration. The expiration migration includes an enum change and a date backfill, so test it against a disposable database first.

```sql
-- Select the intended TiDB database before running these inspection queries.
SHOW COLUMNS FROM annonce LIKE 'date_publication';
SHOW COLUMNS FROM annonce LIKE 'date_expiration';
SHOW COLUMNS FROM annonce LIKE 'status';
SELECT DISTINCT status FROM annonce ORDER BY status;
```

If the expiration columns or status value are missing, back up first, review `quickannonces_tidb_expiration_migration.sql`, and test it against a disposable database before applying it to a populated database. Do not run the original `quickannonces_expiration_functions.sql` on TiDB.

Vercel calls the expiration maintenance endpoint daily at 02:00 UTC through `/api/maintenance/expiration`. Set a long random `CRON_SECRET` in Vercel's Production environment (and Preview if scheduled previews are enabled), then redeploy. The endpoint requires `Authorization: Bearer <CRON_SECRET>` and reports the number of rows changed. Local setup uses the same variable in `.env`; invoke the endpoint manually with that bearer token to test it. If deploying outside Vercel, configure an equivalent daily scheduler to call the protected endpoint.

An announcement is created as `pending` with its publication date set to `CURDATE()` and its expiration date set 30 days later. The API also writes the former trigger's `CopieAnnonce` snapshot in the same transaction as creation. It remains hidden until moderation. Approval does not reset those dates. The public listing API excludes dates already past, so an announcement does not remain publicly active while waiting for the scheduled procedure.

## Vercel environment variables

| Name | Value |
| --- | --- |
| `DB_HOST` | `gateway01.ap-northeast-1.prod.aws.tidbcloud.com` |
| `DB_PORT` | `4000` |
| `DB_NAME` | `quick_annonce` |
| `DB_USER` | The TiDB Cloud database username shown in the connection settings |
| `DB_PASSWORD` | Set the TiDB password securely in Vercel; do not put it in source files |
| `CLOUDINARY_CLOUD_NAME` | `xth8g9ff` |
| `CLOUDINARY_API_KEY` | The API key shown in Cloudinary |
| `CLOUDINARY_API_SECRET` | Your current Cloudinary API secret; keep it private |
| `AUTH_SECRET` | A random secret with at least 32 characters |
| `CRON_SECRET` | A long random secret used to authorize the scheduled expiration endpoint |
| `APP_URL` | The public site address used in reset emails, e.g. `https://your-app.vercel.app` (optional on Vercel: `VERCEL_PROJECT_PRODUCTION_URL` is used when it is unset) |
| `RESEND_API_KEY` | API key from [Resend](https://resend.com), used to send password reset emails |
| `MONGODB_URI` | MongoDB Atlas connection string (`mongodb+srv://…`); keep it private |
| `MAIL_FROM` | Sender, e.g. `QuickAnnonces <no-reply@your-domain.com>`; the domain must be verified in Resend |

Keep `DB_PASSWORD`, `CLOUDINARY_API_SECRET`, `RESEND_API_KEY`, and `AUTH_SECRET` in Vercel environment variables. Never commit their values to the repository or share them in chat.

The TiDB CA certificate `ca.pem` is included at the project root and used for verified TLS. PDO MySQL is configured to use this CA and requires server certificate verification. The Vercel Docker build copies the project root into `/app`, so this certificate is included in the deployed image. The Docker image installs the `pdo_mysql` extension.

Confirm the TiDB Cloud firewall allows connections from Vercel. Vercel functions use a changing outbound IP pool by default; if TiDB is restricted to specific IPs, configure Vercel Static IPs where available and add the addresses shown for the configured regions to TiDB's authorized network list. Do not assume your development computer's allowed IP also covers Vercel.

For local development, fill in the ignored root `.env` file (or copy `.env.example` first) with your credentials and a random `AUTH_SECRET` of at least 32 characters. `config/env.php` loads `.env` locally; environment variables already set by the process take precedence. `.env` is ignored by Git and excluded from the Docker build. In Vercel, set the same variable names in Project Settings → Environment Variables, then redeploy.

## Local setup with WAMP

1. Select or install PHP 8.2 or newer in WAMP (`composer.json` requires PHP `^8.2`) and confirm `php -v` reports that version. Enable `pdo_mysql`, `fileinfo`, and `mbstring` in the PHP configuration used by the command line.
2. From PowerShell, run:

```powershell
cd C:\Users\MSI\Desktop\quick-annonces
composer install
php -S 127.0.0.1:8000 dev-router.php
```

3. Open `http://127.0.0.1:8000/`. `dev-router.php` serves files from `public/` and forwards `/api/*` requests into the existing API router. Fill the ignored root `.env` with the TiDB connection settings, database password, Cloudinary keys, and a random `AUTH_SECRET` before testing account or upload workflows.

The root `ca.pem` is used for verified MySQL TLS. `composer install` creates `vendor/` and a lockfile; the production Docker image resolves the Cloudinary dependency during its image build.

## Sprint 5 – MongoDB Atlas and Python analysis

When an administrator validates an announcement (`PATCH /api/admin/listings/{id}` with `status=approved`), PHP commits the MySQL change, reads the announcement from MySQL and upserts it into MongoDB Atlas, database `quickannonces`, collection `annonces_validees`:

```js
{ annonce_id: 125, titre: "PC Portable HP", description: "Ordinateur portable...",
  categorie: "Informatique / PC", ville: "Tanger", prix: 4500, devise: "MAD",
  vendeur: "Ali", date_validation: ISODate(), statut: "validee" }
```

`annonce_id` is the upsert key and has a unique index, so validating twice never creates a duplicate, and `date_validation` keeps the first validation. Documents are never removed automatically, even if the announcement is later rejected or deleted. If MongoDB is unreachable the MySQL validation still succeeds; the response carries `mongodb_synced: false` and the error is logged.

| File | Role |
| --- | --- |
| `config/mongodb.php` | MongoDB Atlas client from `MONGODB_URI` (and optional `MONGODB_DB`, default `quickannonces`) |
| `includes/mongodb_sync.php` | Builds the document from MySQL and inserts it after validation |
| `api/admin/mongodb.php` → `GET /api/admin/mongodb` | Admin-only connection test (ping, indexes, document count) |
| `POST /api/admin/mongodb` | Admin-only retry: copies every approved announcement again |
| `scripts/mongodb_test_connection.php` | Same test from the command line |
| `scripts/mongodb_sync_existing.php` | One-time copy of announcements approved before this sprint (safe to rerun) |
| `mongodb/requetes_mongodb.js` | Compass filters and aggregation pipelines (by city, average price, by category) |
| `analyse/analyse_annonces.py` | PyMongo + Pandas + Matplotlib report |

### Setup

1. MongoDB Atlas: project `QuickAnnonces`, a free cluster, a database user with read/write access, and Network Access `0.0.0.0/0` (Vercel has no fixed IP). Copy the `mongodb+srv://…` connection string.
2. Vercel → Project Settings → Environment Variables: add `MONGODB_URI` (Production and Preview), then redeploy. `Dockerfile.vercel` installs the PHP `mongodb` extension and Composer installs `mongodb/mongodb`.
3. Locally, put `MONGODB_URI=` in `.env`, enable `extension=mongodb` in WAMP's PHP (download `php_mongodb.dll` from PECL matching your PHP version), then `composer install` and `php scripts/mongodb_test_connection.php`.
4. Validate an announcement in `admin.html` and check it in MongoDB Compass (`quickannonces` → `annonces_validees`).

Retry a failed copy from the browser console while signed in on `admin.html`:

```js
const me = await (await fetch('/api/auth/me')).json();
await (await fetch('/api/admin/mongodb', { method: 'POST', headers: { 'X-CSRF-Token': me.csrf } })).json();
```

MongoDB Compass: New connection → paste the `mongodb+srv://…` string → Connect → `quickannonces` → `annonces_validees`. Paste a filter such as `{ ville: "Tanger" }` or `{ prix: { $gt: 3000 } }` in the Filter bar, and the pipelines in the Aggregations tab.

### Python report

```powershell
python -m venv .venv
.venv\Scripts\activate
pip install -r analyse/requirements.txt
python analyse/analyse_annonces.py
```

The script reads `MONGODB_URI` from the environment or `.env`, prints the count and average price per city and per category, and writes `analyse/rapport_annonces_ville.csv` and `analyse/graphique_annonces_ville.png`.

## Backend layout

- `config/db.php` and `config/env.php` provide database, Cloudinary, and environment setup.
- `dev-router.php` supports local WAMP PHP development; production requests use `Caddyfile` or Vercel rewrites.
- `api/auth/`, `api/users/`, `api/annonces/`, and `api/admin/` contain the PHP endpoints.
- `includes/` contains authentication, shared functions, and security helpers.
- `public/` contains the single home page, login, registration, account, and admin HTML pages plus the shared frontend assets.

## Current feature coverage

- Accounts: new registrations require a 10-digit Moroccan phone number beginning with `05` or `06`; existing accounts may keep a null phone. Login and administrator access are unchanged. Registration, password hashing, signed one-week HttpOnly cookies and CSRF tokens remain in place.
- Password reset: `POST /api/auth/forgot` emails a one-hour, single-use link (`login.html#/reset/<token>`) through Resend; `POST /api/auth/reset` sets the new password. Tokens are stored hashed in `password_reset_tokens`.
- Listings: approved listing search/detail, create (pending moderation), owner's listings, edit and delete API operations.
- Photos: JPG and JPEG uploads up to 8 MB each (maximum five per listing) are MIME-checked by PHP and sent to Cloudinary; URLs and public IDs are stored in MySQL. Configure `CLOUDINARY_CLOUD_NAME`, `CLOUDINARY_API_KEY`, and `CLOUDINARY_API_SECRET` in Vercel or the local `.env`.
- Listing deletion: only the owner or an administrator can delete a listing. The API destroys only Cloudinary public IDs stored for that listing; on a Cloudinary failure, it logs the error, rolls back the SQL transaction, and keeps the listing and image IDs so the same authorized delete can be retried. A prior partial success is safe to retry because Cloudinary's `not found` result is accepted. This uses the existing schema and does not add a background retry queue.
- Admin reports: VTT/Vélo, cheapest PC, announcement count by publication date, totals by city, the Tanger SQL view, recent Rabat announcements and Audi A4 Diesel listings after 2016.
- Favorites, comments, buyer/seller conversations and messages, saved search alerts, and administrator moderation API.
- The active frontend and its CSS/JavaScript live in `public/`; the JSON API has separate endpoint files under `api/`.

## Known setup gaps

- Password reset answers 503 until `RESEND_API_KEY`, `MAIL_FROM` and an app URL are configured.
- A user promoted to admin in MySQL must log out and log in again; the role is read from the session cookie.
- Registration does not verify email or phone; the original design's verification badges are not implemented as real verification.
- Dashboard analytics, QuickMatch recommendations, comparison, and seller profile screens are still design demonstrations; their backend workflows are not connected yet.
- Prior database connectivity, announcement CRUD in a rolled-back transaction, stored procedures, the date function, Tanger view and both special filters were checked against the former configured database. TiDB Cloud connectivity, Cloudinary uploads, Resend delivery and the Docker/Vercel build still need a real deployment check.
- Use Vercel's Container preset if the project is detected as a different framework. `Dockerfile.vercel` is intentionally named to take precedence when another framework is detected.
