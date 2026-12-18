# ObedPrint: online printing and stationery ordering system

Customers register, upload documents for printing, get a server-calculated price estimate, order stationery, and track
orders. Staff manage orders, prices, stock, payments (recorded manually, pay-at-shop) and reports.
No online payments, no delivery management (first release scope).

**Stack:** HTML5, CSS3, vanilla JavaScript (static frontend) + PHP 8.1+ (JSON API, PDO prepared statements) + MySQL/MariaDB.
No frameworks and no paid services.

```
Browser ──► Frontend (static files)           frontend/  → Vercel in production, Apache/XAMPP locally
              │  fetch /api/...  (cookies + CSRF header)
              ▼
            PHP API    backend/public/index.php  → conventional PHP host in production, XAMPP locally
              │  PDO
              ▼
            MySQL      database/schema.sql       + private upload storage outside the web root
```

> **Why not PHP on Vercel?** Vercel has no official PHP runtime. PHP there only runs through a community runtime, with a
> read-only filesystem and a 4.5 MB request-body limit, which does not suit private document uploads and sessions.
> So Vercel serves the static frontend and PHP runs on a normal PHP host with its own MySQL database.

## Project layout

| Path | Purpose |
|---|---|
| `frontend/` | Static site (hash-routed single-page app): `index.html`, `config.js`, `assets/css`, `assets/js` (+ `views/`) |
| `backend/public/` | The only web-exposed backend folder: `index.php` (front controller), `.htaccess` |
| `backend/src/` | `Core/` (router, session, CSRF, auth, validation, DB), `Services/` (pricing, orders, uploads, reports), `Controllers/` |
| `backend/bin/` | CLI tools: `create-admin.php`, `purge-old-files.php` |
| `backend/storage/` | Private uploads and logs (never served; gitignored) |
| `backend/tests/` | `unit.php`, `integration.php`, `reset-db.php` |
| `database/` | `schema.sql` (tables, keys, indexes) and `seed.sql` (SAMPLE data only) |
| `scripts/build.mjs` | Builds `frontend/` into `dist/` for Vercel (API URL from env + CSP) |
| `tests/frontend/` | Browser-like end-to-end test (jsdom) |
| `vercel.json`, `package.json` | Vercel configuration and scripts |

---

## 1. Local setup with XAMPP (Windows paths; macOS/Linux are analogous)

Requirements: XAMPP with **Apache and MySQL (MariaDB)**, PHP 8.1+ (XAMPP 8.1+ ships this). The PHP extensions `pdo_mysql`,
`mbstring`, `fileinfo` must be enabled (they are by default); `zip` is recommended (validates .docx files).

1. **Copy or clone the project** to `C:\xampp\htdocs\obedprint` so that `C:\xampp\htdocs\obedprint\backend` exists.
2. **Start Apache and MySQL** in the XAMPP Control Panel.
3. **Create the database and import the schema and sample data** (Command Prompt, from `C:\xampp\htdocs\obedprint`):
   ```bat
   C:\xampp\mysql\bin\mysql -u root -e "CREATE DATABASE obedprint CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   C:\xampp\mysql\bin\mysql -u root obedprint < database\schema.sql
   C:\xampp\mysql\bin\mysql -u root obedprint < database\seed.sql
   ```
   (Or use phpMyAdmin: create `obedprint`, then Import `schema.sql` and `seed.sql`.)
   `schema.sql` **drops and recreates** every table; never run it on a database that holds real data.
4. **Configure the backend:** copy `backend\.env.example` to `backend\.env`. The defaults match a fresh XAMPP
   (`DB_USER=root`, empty password, `DB_NAME=obedprint`). For anything beyond local testing, create a dedicated MySQL user.
5. **Create the administrator** (no default admin exists; password min. 12 characters):
   ```bat
   C:\xampp\php\php.exe backend\bin\create-admin.php --name="Your Name" --email=you@example.com
   ```
6. **Open the site:** <http://localhost/obedprint/frontend/>  
   **Admin login:** <http://localhost/obedprint/frontend/#/admin/login>  
   **API health check:** <http://localhost/obedprint/backend/public/api/health>

`frontend/config.js` already points at `/obedprint/backend/public/api` (same origin as the frontend), so nothing needs editing.
The `.htaccess` files in the project root, `frontend/`, `backend/` and `backend/public/` make sure only the frontend and
`backend/public` can be reached by URL (`.env`, source code, `storage/`, `database/` return 403). This needs
`AllowOverride All` (the XAMPP default for `htdocs`) and `mod_rewrite` (enabled in XAMPP).

**Upload limits:** the app limit is *Admin > Settings > Maximum upload size*. PHP's own limits (`upload_max_filesize`,
`post_max_size` in `C:\xampp\php\php.ini`) must be at least as large. XAMPP defaults to 40M.

**Troubleshooting:** an "service temporarily unavailable" banner means the API is unreachable. Check the health URL above, the
`backend\.env` database values, and that MySQL is running. Application errors are logged in `backend/storage/logs/`.

### Alternative without Apache (any OS with PHP)
```bash
php -S 127.0.0.1:8000 -t backend/public           # API at http://127.0.0.1:8000/api/...
# in frontend/config.js use:  apiBase: "http://127.0.0.1:8000/api"   and in backend/.env:  ALLOWED_ORIGINS=http://127.0.0.1:5500
# serve frontend/ with any static server, e.g. VS Code Live Server on port 5500
```

## 2. Configuration reference (`backend/.env` or real environment variables)

| Variable | Default | Meaning |
|---|---|---|
| `DB_HOST` `DB_PORT` `DB_NAME` `DB_USER` `DB_PASS` | `127.0.0.1` `3306` `obedprint` `root` (empty) | MySQL connection |
| `DB_SSL_CA` | empty | CA certificate path if your MySQL provider requires TLS |
| `UPLOAD_DIR` | `backend/storage/uploads` | **Private** document storage. In production use an absolute path outside the web root, writable by PHP |
| `LOG_CHANNEL` / `LOG_DIR` | `file` / `backend/storage/logs` | `stderr` logs to the server error log instead |
| `SESSION_SECURE` | `auto` | `true` in production (HTTPS only cookies) |
| `SESSION_SAMESITE` | `Lax` | `None` only for direct cross-site API calls (see Deployment) |
| `SESSION_LIFETIME_MINUTES` / `ADMIN_IDLE_MINUTES` | `120` / `30` | Idle session timeouts |
| `ALLOWED_ORIGINS` | empty | Comma-separated frontend origins allowed to call the API (production frontend URL) |
| `TRUST_PROXY` | `false` | `true` only behind a trusted reverse proxy (reads `X-Forwarded-*`) |
| `APP_DEBUG` | `false` | Never `true` in production |

Business information (shop name, address, phone, hours, policies, currency symbol, upload size and file types, stock policy, payment
methods, reference prefix, file retention) is configured in the database and edited in **Admin > Settings**; prices, services,
finishing, paper sizes and products in **Admin > Services & pricing** and **Stationery & stock**.

## 3. Production deployment

You need three things: **(a)** a MySQL database, **(b)** a PHP host for `backend/`, **(c)** Vercel for `frontend/`.

### a) Database
Create a MySQL 5.7+/8 (or MariaDB 10.4+) database and a dedicated user with access to it only. Import `database/schema.sql`
then `database/seed.sql` (placeholder content you will replace in the admin). Enforce TLS if the provider offers it.

### b) PHP backend
1. Host requirements: PHP 8.1+ (only 8.3 was available for testing), `pdo_mysql`, `mbstring`, `fileinfo` (+ `zip` recommended), HTTPS, Apache with `mod_rewrite`
   and `AllowOverride` enabled for `.htaccess` (on Nginx, route every non-file request to `backend/public/index.php`).
2. Upload `backend/` and set the **document root to `backend/public`**. Keep `storage/` out of the web root; set `UPLOAD_DIR`
   to an absolute private, writable directory.
3. Set the environment variables from section 2 (host control panel, or a `backend/.env` that is not web-accessible):
   `DB_*`, `UPLOAD_DIR`, `SESSION_SECURE=true`, `ALLOWED_ORIGINS=https://<your-frontend-domain>`, `APP_DEBUG=false`.
4. Create the admin from a shell on the host: `php backend/bin/create-admin.php --name="..." --email=...`
   (no shell? run the same command locally with `DB_*` pointing at the remote database, if the provider allows remote connections).
5. Optional daily cron for retention: `php backend/bin/purge-old-files.php` (only acts when *Keep customer files for (days)* is set).
6. Verify `https://<backend>/api/health` returns `{"ok":true,...}` and that `https://<backend>/.env` is **not** reachable.

### c) Frontend on Vercel
1. Push the repository to GitHub (work on branches and merge through pull requests; do not push to `main` directly).
2. In Vercel: *Add New Project* -> import the repo. `vercel.json` already sets the build command (`node scripts/build.mjs`)
   and output directory (`dist`). Framework preset: **Other**.
3. Choose how the browser reaches the API:

| | **A. Same-origin proxy (recommended)** | **B. Direct cross-origin** |
|---|---|---|
| Vercel env | `API_BASE_URL=/api` (default) | `API_BASE_URL=https://api.your-domain.com/api` |
| Edit | `vercel.json` > `rewrites[0].destination` -> `https://<your-backend-host>/api/:path*` | nothing |
| Backend env | `ALLOWED_ORIGINS=https://<your-vercel-domain>`, `SESSION_SAMESITE=Lax` | `ALLOWED_ORIGINS=https://<frontend-domain>`; `SESSION_SAMESITE=Lax` if both are on the **same registrable domain** (e.g. `www.example.com` + `api.example.com`), otherwise `None` |
| Cookies | First-party | Same-site (fine) or third-party (`None`; may be blocked by Safari/Firefox/Chrome privacy settings) |

   Best-supported setup: put frontend and backend on subdomains of one domain you own and use B with `SESSION_SAMESITE=Lax`.
   Avoid B with `SESSION_SAMESITE=None` on unrelated domains: login cookies can be blocked by browsers.
4. The build writes `dist/config.js` from `API_BASE_URL` and adds a Content-Security-Policy that allows only that API origin.
   The build **fails** if the URL is not HTTPS (or points to localhost on Vercel), so a localhost URL can never reach production.
5. After the first deployment, check on the live URL: register, log in, upload a document near your size limit, place an
   order, then log in as admin and download that document.

> **Not verified in this build:** I could not deploy to Vercel or a real PHP host from the development environment. Proxy mode (A)
> depends on how Vercel forwards `Origin`/`Host` headers and request bodies to an external origin, and on any size limit it applies
> to proxied uploads. Test with a staging deployment before launch; if uploads fail through the proxy, use B on one registrable domain.

## 4. Tests

```bash
npm install                                  # once (installs jsdom for the frontend test only)
php backend/tests/unit.php                   # 45 unit tests: pricing maths, validation, upload checks, routing
# Backend + frontend integration tests need an EMPTY throw-away database whose name contains "test":
mysql -u root -e "CREATE DATABASE obedprint_test CHARACTER SET utf8mb4"
export TEST_DB_NAME=obedprint_test TEST_DB_USER=root TEST_DB_PASS=
php backend/tests/integration.php            # 155 API checks against a real PHP server and database
npm run test:frontend                        # 62 UI checks: the real frontend code driving the live API
```
(`schema.sql` is re-imported by the tests, which **destroys data** in that database.)

## 5. Security measures

- Passwords hashed with `password_hash` (bcrypt/argon default); login throttling (5 failures/15 min per account+IP) stored in the database.
- PDO prepared statements everywhere (emulation off); server-side validation of every field; all output escaped (frontend uses an auto-escaping template helper).
- CSRF token required on every state-changing request; strict origin checks; sessions in the database, HttpOnly + SameSite cookies, ID regeneration on login, idle timeouts (admin 30 min).
- Role-based authorization on every route; customers only ever query rows with their own `customer_id` (other customers' orders/files return 404).
- Uploads: allow-listed extensions, MIME + magic-byte checks, size limit, random stored names with a neutral extension, stored outside the web root, streamed only after an ownership/role check as attachments with `nosniff`. Admin downloads are logged.
- Prices, totals and stock are always computed/checked on the server inside transactions with row locks; browser values are never trusted.
- Security headers on API responses; strict CSP on the built frontend (no inline scripts or styles).

## 6. Before launch: what still needs real information

Everything in `database/seed.sql` is a **placeholder** (sample prices, services, products, upload limit 5 MB, file types, `D` currency symbol).
Shop address, phone, WhatsApp, email, opening hours, collection/payment policy and turnaround text are **blank** until entered in
*Admin > Settings*. Also decide: final services and prices (per page vs per sheet, minimum charges), accepted file types and size,
when stock is deducted (submission vs confirmation), payment methods to record, file retention period, cancellation/refund policy, privacy
notice and terms text, domain names, hosting accounts, who owns the GitHub/Vercel/database accounts, and backup responsibility.

## 7. Known limitations (first release)

- No email/SMS notifications and no password reset (needs an email provider decision). Admin password reset: `create-admin.php --reset-password`.
- No malware scanning of uploads (only type/content validation); staff should open documents in their normal, updated tools.
- Page counts are entered by the customer; staff verify them and may adjust the final price (the customer sees the change and reason).
- Product images are links (`https://` or a site path); there is no image upload. Customers are not editable by admins yet.
- Backups are not automated: schedule database and `UPLOAD_DIR` backups with your host.
