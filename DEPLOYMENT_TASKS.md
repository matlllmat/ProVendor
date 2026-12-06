# ProVendor – Deployment Task Tracker (HANDOFF FILE)

Put this file in the project root. It is the single source of truth for the deployment work. Any AI or person can stop at any moment and the next one continues from here.

**Goal:** run ProVendor online for free on ONE Ubuntu 24.04 (arm64) VM, for example Oracle Cloud Always Free: Caddy (HTTPS) + PHP-FPM + MariaDB + Flask/Prophet (gunicorn) on localhost. Server time zone is Asia/Manila.

---

## 0. RULES FOR EVERY AI SESSION (read first, every time)

**Start of session**
1. Read this whole file, then the **Status Log** at the bottom.
2. **Reconcile:** before doing new work, check the repo for work that already exists (for example `config/env.php`, `python/smoke_prophet.py`, a `deploy/` folder). If a task is done in the code but not ticked here, verify it quickly, tick it, and add a log line.
3. Work on the **first unchecked task whose dependencies are done**. One task at a time. Do not read the whole repo; only open the files the task names (and grep when told to).

**During a session**
4. Do not change forecast logic, UI, or database data. Do not remove local XAMPP support: the app must still work locally **with no env file present**.
5. Never print, log, or commit secrets (passwords, SMTP credentials, service-account JSON, dumps). In reports, give file names and line numbers, not values.
6. If a task's assumption does not match the real code, write it under **Decisions & Notes**, adapt, and continue. Do not silently skip.
7. Ask the human only for tasks marked 👤.

**After EACH task (do this before starting the next, your session can end at any time)**
8. Tick the box `[x]` (or `[~]` if partly done).
9. Append a Status Log entry: date, task ID, what changed, files touched, how it was verified, open issues.
10. If git is available: work on branch `deploy-prep` and commit with `deploy: task X.Y – short description`. If you cannot run git, tell the human which files changed.

**If you cannot finish a task**
11. Mark it `[~]` and write exactly what is done, what remains, and which files are half-edited. Never leave a file in a broken state; revert it or finish it.

**If you are a small or limited-context model:** keep answers short, finish one task per session, and stop after logging.

**Legend:** `[ ]` todo · `[~]` partial · `[x]` done · `[!]` blocked · 👤 human action · 🖥️ runs on the server

---

## 1. PROJECT FACTS (from the readiness report; no need to rediscover)

- **PHP:** Ubuntu 24.04 ships 8.3 (OK; dev machine uses 8.5). Install `php8.3-cli` explicitly alongside `php8.3-fpm` so `PHP_CLI_BIN` (`/usr/bin/php`) is present. Extensions used: pdo_mysql, mbstring, openssl, json, session, fileinfo, ctype, xml, zlib. `allow_url_fopen=On` is needed (`includes/flask_client.php`). Composer dependency: `phpmailer/phpmailer ^7.1`, so the server needs `composer install --no-dev`.
- **Python:** dev machine runs 3.14; server will have 3.12 on aarch64. Prophet uses cmdstanpy 1.3.0 / CmdStan 2.39.0. Build tools (`build-essential`) may be needed.
- **Flask service:** `python/app.py`, currently `localhost:5000` with `debug=True`. PHP calls it through `includes/flask_client.php` (`http://127.0.0.1:5000`).
- **Forecast trigger:** manual from the UI: `api/start_forecast_job.php` starts `cli/forecast_worker.php`. A full run for 20 products takes about 13–18 s and roughly 250–400 MB RAM. No cron exists (daily cron is optional, Phase 5). The forecast worker is a child of the PHP-FPM service on Linux; restarting PHP-FPM while a forecast runs will kill it. The stale-job rule recovers from that.
- **Database:** MariaDB 10.11, 16 tables, all InnoDB, `utf8mb4_general_ci`, 18 foreign keys, no views/triggers/procedures/events, about 24 MB. Schema: `config/schema.sql` plus `config/migrations/20261109_signup_otp.sql` and `20261109_store_setup.sql`.
- **Export command (Windows, avoids the PowerShell UTF-16 problem):**
  `C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers --events --default-character-set=utf8mb4 --result-file=provendor_backup.sql provendor`
  The dump contains user emails and password hashes: never commit it and keep it private.
- **Hardcoded local values to remove:** `config/db.php` (localhost/root/empty password), `python/app.py` DB dict, `config/bootstrap.php` `BASE_URL='/ProVendor'`, `includes/flask_client.php` URL, `python/sheets.py` creds path (`creds/service-account.json`).
- **Windows-only code (Linux blockers):** `api/start_forecast_job.php` (php.exe, `cmd /c start /B`) and `api/import_helpers.php` (`python/.venv/Scripts/python.exe`).
- **Writable by www-data:** `uploads/` and `cli/worker.log`.
- **Mail:** `includes/mailer.php` reads `SMTP_*` env vars or `config/mail.local.php`. Google Sheets needs `creds/service-account.json`.
- **Time zone:** PHP uses Asia/Manila (`config/bootstrap.php`, `cli/forecast_worker.php`). MariaDB uses SYSTEM time, so connections must set `+08:00` to match (forecast windows start from "today").
- **Security gaps:** no web-root protection for config/includes/cli/python/creds/tests/docs/uploads/queries/.git; `tests/*.php` can be hit over HTTP; session cookies lack Secure/HttpOnly/SameSite; Flask debug is on.
- **Already verified:** 0 case-sensitivity mismatches in PHP includes.
- **Config file convention:** one file outside the web root, `/etc/provendor/env`, `KEY=VALUE` lines (path overridable with `PROVENDOR_ENV_FILE`). PHP (web **and** CLI worker) and Python all read it. Do not rely on `getenv()` alone because PHP-FPM clears the environment.
- **Config keys:** `DB_HOST, DB_NAME, DB_USER, DB_PASS, APP_BASE_URL, APP_PUBLIC_URL, FLASK_BASE_URL, PHP_CLI_BIN, PYTHON_BIN, APP_FORCE_HTTPS, GOOGLE_CREDS_PATH, FLASK_DEBUG, SMTP_*`.

---

## 2. PHASE 0 – Preparation (human)

- [ ] 👤 **0.1** Create the Oracle Cloud account (cloud.oracle.com/free). Choose the home region carefully (cannot be changed). A card is needed for verification.
- [ ] 👤 **0.2** Create a free subdomain (for example on duckdns.org) and note the name. It will point to the VM's public IP later.
- [ ] 👤 **0.3** Choose an email sender for OTP/reset mails (SMTP host, port, user, password or app password). Keep the details private.
- [ ] 👤 **0.4** Export the database with the command above. Keep the file private, not in git.
- [ ] 👤 **0.5** Check whether the GitHub repo is private. If public, tell the AI before task 1.10.

---

## 3. PHASE 1 – Code changes (AI, local, on branch `deploy-prep`)

### [x] 1.1 PHP config loader
- **Files:** new `config/env.php`; edit `config/db.php`; include from `config/bootstrap.php` and `cli/forecast_worker.php`.
- **Do:** add `pv_env($key, $default = null)`: read the env file once (cached; skip `#` comments and blank lines; allow quoted values), then fall back to `getenv()`, then the default. Update `db.php` to use `DB_HOST/DB_NAME/DB_USER/DB_PASS` with the current local defaults (`localhost`, `provendor`, `root`, empty). Keep `utf8mb4` and set the PDO connection time zone: `SET time_zone = '+08:00'`.
- **Done when:** with no env file the app connects exactly as before; with a test env file the values override (prove with a CLI snippet). The CLI worker also reads the file.

### [x] 1.2 Python config loader
- **Files:** new `python/config_loader.py`; edit `python/app.py`, `python/sheets.py`, and `python/xlsx_to_csv.py` if it needs config.
- **Do:** same env-file logic as 1.1. `app.py` DB dict reads the `DB_*` keys with the current local defaults and sets the connection time zone `+08:00` (`init_command`). `sheets.py` reads `GOOGLE_CREDS_PATH` (default `creds/service-account.json`).
- **Done when:** the Flask service still starts locally with no env file.

### [x] 1.3 Base URL and hardcoded paths
- **Files:** `config/bootstrap.php`, `includes/flask_client.php`, and every file found by grep.
- **Do:** `BASE_URL` from `APP_BASE_URL` (default `/ProVendor` locally; an empty string must be valid for a root domain, so use "is set" not "is truthy"). `FLASK_BASE_URL` from env with default `http://127.0.0.1:5000`. **Grep PHP, JS, CSS and HTML for `/ProVendor`** (also `fetch(` and `href=` building paths) and replace hardcoded occurrences with `BASE_URL` or a value injected into the page for JS. Report the list.
- **Done when:** no hardcoded `/ProVendor` remains outside defaults, and the app works locally under `/ProVendor`.

### [x] 1.3b Base URL follow-up checks (search first, fix only what is broken, minimal edits; log results under Decisions & Notes)
- **a)** Grep all PHP (including `includes/mailer.php` and any email templates) for `"http://"`, `"https://"`, `"localhost"`, `"HTTP_HOST"`, `"SERVER_NAME"`, `"REQUEST_SCHEME"`. Check how absolute links in OTP and password-reset emails are built. They must use an absolute URL from a new config key `APP_PUBLIC_URL` (for example `https://yourname.duckdns.org`), defaulting to current local behavior. Add `APP_PUBLIC_URL` to the config key list in section 1 and to `deploy/env.example` when that exists.
- **b)** Grep for `header('Location: ' . BASE_URL)` cases where the target is `BASE_URL` alone or ends without a path. With an empty `BASE_URL` these must still redirect to `'/'`. Fix them.
- **c)** Grep all JS (including inline JS in `.php` views) for `"|| '/ProVendor'"` and any fallback that treats an empty base path as falsy.
- **d)** Confirm every include of `config/env.php` uses `require_once` so `pv_env()` is never declared twice. Also test that one value containing `#` `=` `$` and a double quote (for example `pa#ss=word"x`) is read identically by `config/env.php` and `python/config_loader.py` when written in double quotes; report any difference.

### [x] 1.4 Session cookie security
- **File:** `config/bootstrap.php`.
- **Do:** before `session_start()`: `session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax','secure'=>$isHttps])` plus `session.use_strict_mode=1`. `$isHttps` is true if `$_SERVER['HTTPS']` is on, or `X-Forwarded-Proto` is `https`, or `APP_FORCE_HTTPS=1`.
- **Done when:** login still works over plain HTTP locally; cookie flags are correct when HTTPS is simulated.

### [x] 1.4b Session follow-up
- Call `session_regenerate_id(true)` after a successful login and after signup verification that logs the user in. Show where; add if missing.
- Logout must destroy the session and expire the session cookie using the same cookie parameters (`path`, `domain`, `secure`, `httponly`, `samesite`).
- Do not change session lifetime unless clearly broken; note anything odd under Decisions & Notes.

### [x] 1.5 Background forecast launcher
- **File:** `api/start_forecast_job.php`.
- **Do:** keep the Windows branch. On Linux use `PHP_CLI_BIN` (default `/usr/bin/php`, **never** `PHP_BINARY`, which is php-fpm under FPM), `escapeshellarg()` on every argument, and `exec($cmd . ' > /dev/null 2>&1 &')`. The worker must read the same env file and write `cli/worker.log`. If spawning fails, report it through the existing job-status mechanism.
- **Done when:** Windows behavior is unchanged and the Linux branch is reviewed for injection safety.

### [x] 1.5b Forecast job guard follow-up
- Look at `hasActiveForecastJob()` and the `forecast_jobs` table. If a job whose status is `queued`/`running` has no recent activity (`started_at` or `updated_at` older than 10 minutes), treat it as stale: mark it failed with a clear message (for example "Timed out or interrupted") and allow a new job. Use existing columns; if no usable timestamp column exists, report instead of changing the schema.
- Add a note to section 1 (Project facts): "The forecast worker is a child of the PHP-FPM service on Linux; restarting PHP-FPM while a forecast runs will kill it. The stale-job rule recovers from that." and a note that the server needs the `php-cli` package (`php8.3-cli`) for `PHP_CLI_BIN`.
- Test the stale rule locally by inserting a fake old running job row for a test user, then clearing it afterward. Do not touch real data.

### [x] 1.6 XLSX converter path
- **File:** `api/import_helpers.php`.
- **Do:** pick the Python binary in this order: `PYTHON_BIN`, then `python/.venv/bin/python` on Linux, then the Windows `Scripts/python.exe`. If the binary or `openpyxl` is missing, return a clear user-facing error.
- **Done when:** both OS paths are handled and the error path is reviewed.

### [x] 1.7 Requirements and Prophet smoke test
- **Files:** `python/requirements.txt`; new `python/smoke_prophet.py`.
- **Do:** make `requirements.txt` a valid pip file. Starting list from the dev machine (versions came from Python 3.14, so relax to `>=` ranges where they may not exist on Python 3.12 or aarch64): Flask 3.1.3, Werkzeug 3.1.8, Jinja2 3.1.6, gunicorn 23.0.0, pandas 3.0.5, numpy 2.5.2, scipy 1.18.1, PyMySQL 1.2.0, cryptography 50.0.1, prophet 1.4.0, cmdstanpy 1.3.0, stanio 0.5.1, holidays 0.103, tzdata 2026.3, gspread 6.2.1, google-auth 2.57.1, google-auth-oauthlib 1.4.1, requests 2.34.2, openpyxl 3.1.5, defusedxml 0.7.1. `smoke_prophet.py` connects to nothing: fit Prophet on 2 years of synthetic daily data, forecast 30 days, print `OK`, elapsed seconds, and peak memory.
- **Done when:** the file is pip-valid and the script runs locally (or is reviewed if Prophet cannot run in this environment).

### [x] 1.8 Flask hardening
- **File:** `python/app.py`.
- **Do:** debug off by default (only via `FLASK_DEBUG=1`), bind `127.0.0.1:5000`, and keep it importable by gunicorn as `app:app` from the `python/` folder.
- **Done when:** local dev still works and no debugger is exposed by default.

### [x] 1.9 Test guards and leftovers
- **Files:** every `tests/*.php`.
- **Do:** at the top: `if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }`. List scratch or debug files in the repo (for example `check_tw.php`, `phpinfo`, `*.bak`) and ask the human which to delete.
- **Done when:** no test file can run over HTTP.

### [x] 1.10 .gitignore and secrets scan
- **Do:** add `.env`, `*.sql`, `deploy/env`, `*.local.php`, `creds/`, `*.log`. Scan the git history for committed secrets (SMTP passwords, service-account JSON, DB passwords, `mail.local.php`). Report file names and commit IDs, **not values**. If anything is found, mark 👤 **rotate those secrets**.
- **Done when:** the report is logged and `.gitignore` is updated.

### [ ] 1.11 Local regression check
- **Do (human can do this):** with **no env file** on XAMPP: sign up or log in, open Dashboard/Forecast/Events/Settings, import a CSV, run a forecast, open the calendar and graph. Log the result.
- **Done when:** everything behaves as before.

---

## 4. PHASE 2 – Deploy files (AI) in `deploy/`

### [ ] 2.1 `deploy/env.example`
All config keys with placeholder values and comments. No real secrets.

### [ ] 2.2 `deploy/Caddyfile`
- Automatic HTTPS for the DuckDNS name; `php_fastcgi` to `unix//run/php/php8.3-fpm.sock`.
- **Allow-list**: serve only the folders and entry files the app needs (`pages`, `api`, `assets`, and the login/index entry files; find them first). Return 404 for everything else.
- Explicitly deny: dotfiles, `.git`, `*.sql`, `*.log`, `*.md`, `composer.*`, `config`, `includes`, `cli`, `python`, `creds`, `tests`, `docs`, `uploads`, `queries`, `vendor`. `uploads/` is never served.
- Security headers (HSTS, `X-Content-Type-Options`, `X-Frame-Options`); request body limit matching PHP upload limits.

### [ ] 2.3 `deploy/php-provendor.ini`
`display_errors=Off`, `log_errors=On`, `date.timezone=Asia/Manila`, `allow_url_fopen=On`, `upload_max_filesize` and `post_max_size` matching the largest upload the code expects (find it in `api/detect.php` and the import page), and a sensible `max_execution_time`.

### [ ] 2.4 `deploy/provendor-gunicorn.service`
systemd unit: `User=www-data`, `WorkingDirectory=<app>/python`, gunicorn bound to `127.0.0.1:5000`, 2 workers, timeout 180 s or more, `Environment=PROVENDOR_ENV_FILE=/etc/provendor/env`, `Restart=always`. Make sure the temp directory is writable by www-data (CmdStan writes temp files).

### [ ] 2.5 `deploy/backup.sh`
Nightly `mysqldump --single-transaction`, gzip, keep 7 days, folder mode 700 and files 600, DB credentials read from the env file (never typed into the script). Include the cron line for 02:00 Asia/Manila.

### [ ] 2.6 `deploy/DEPLOY.md`
Exact numbered commands for a fresh Ubuntu 24.04 arm64 VM: apt packages (php-fpm and extensions, mariadb-server, python3.12-venv, build-essential, composer, git), MariaDB secure setup, create the database and a **non-root DB user**, import the schema (or the dump via `--result-file`/`mysql < file`, never shell redirection from PowerShell), `timedatectl set-timezone Asia/Manila`, add swap (2 GB), clone the repo, `composer install --no-dev`, permissions (www-data writes only `uploads/` and `cli/worker.log`), create `/etc/provendor/env` (mode 640, group www-data), venv + pip + the smoke test, enable gunicorn, Caddy + DuckDNS, **opening ports 80/443 in BOTH Oracle's network security list AND the VM firewall**, SMTP test, update procedure (`git pull` + restart), rollback, and where logs live.

---

## 5. PHASE 3 – Server setup (human runs, AI guides; follow `deploy/DEPLOY.md`)

- [ ] 👤🖥️ **3.1** Create the VM (Ubuntu 24.04 aarch64, VM.Standard.A1.Flex, 2 OCPU / 12 GB, 50 GB boot volume, public IPv4, SSH key saved safely). Add a billing budget alert.
- [ ] 👤🖥️ **3.2** Open ports 80 and 443 in the Oracle security list **and** the VM firewall; point the DuckDNS name to the VM IP.
- [ ] 👤🖥️ **3.3** Install packages, set time zone to Asia/Manila, add swap.
- [ ] 👤🖥️ **3.4** Set up MariaDB, create the app user, import the schema or dump.
- [ ] 👤🖥️ **3.5** Clone the repo (branch `deploy-prep` or `main` after merge), run `composer install --no-dev`, set permissions.
- [ ] 👤🖥️ **3.6** Create `/etc/provendor/env` with real values (never commit).
- [ ] 👤🖥️ **3.7** Create the Python venv, `pip install -r requirements.txt`, run `smoke_prophet.py`. **If Prophet fails on ARM, stop, log the error under Decisions & Notes, and choose a fallback before continuing.**
- [ ] 👤🖥️ **3.8** Install the PHP-FPM settings file and restart PHP-FPM.
- [ ] 👤🖥️ **3.9** Enable and start the gunicorn service; check it answers on 127.0.0.1:5000.
- [ ] 👤🖥️ **3.10** Install the Caddyfile, restart Caddy, confirm HTTPS works.
- [ ] 👤🖥️ **3.11** Send a test email (sign-up OTP).

---

## 6. PHASE 4 – Go-live verification (log every result)

- [ ] Sign-up with OTP email, login, logout, password reset.
- [ ] Import a CSV and an .xlsx file; run a forecast; Dashboard, Forecast (calendar and graph), Events and Settings all load.
- [ ] Hidden paths return 404 (not 403/200): `/config/db.php`, `/.git/config`, `/includes/`, `/python/app.py`, `/tests/`, `/uploads/`, `/composer.json`, `/deploy/`.
- [ ] Port 5000 and 3306 are **not** reachable from outside the VM (test from your own PC).
- [ ] Session cookie has Secure, HttpOnly, SameSite=Lax (browser dev tools).
- [ ] Time check: `date` shows Manila time, and `SELECT NOW();` through the app's connection matches.
- [ ] Backup script ran once; a test restore into a scratch database works.
- [ ] Reboot the VM: Caddy, PHP-FPM, MariaDB and gunicorn all come back by themselves.
- [ ] Update procedure tested once (`git pull` + restart).

---

## 7. PHASE 5 – Later / optional

- [ ] Daily forecast cron at 09:00 Asia/Manila (calls the same CLI worker).
- [ ] Uptime monitor (free service), `fail2ban`, automatic security updates.
- [ ] Copy backups off the VM (object storage or another machine).
- [ ] Fallback plan if the Oracle VM is lost or Prophet cannot run: run from a home PC with a free Cloudflare Tunnel.

---

## 8. DECISIONS & NOTES (append, newest at bottom)

- 2026-12-07: Prior prompt had no (a)-(d) Task 1.3 follow-up list; Task 1.3 save point (`b011b02`) was already clean and committed on `deploy-prep`.
- 2026-12-07 (1.3b): (a) OTP & password-reset emails send 6-digit codes, no absolute links in `includes/mailer.php` or email templates; added `APP_PUBLIC_URL` to section 1 config keys (will also go in `deploy/env.example`). (b) All `header('Location: ' . BASE_URL . ...)` calls already append a `/...` path; none redirect to bare `BASE_URL`. (c) 0 `|| '/ProVendor'` fallbacks found. (d) All 4 `config/env.php` includes use `require_once`; `"pa#ss=word$x\"y"` reads identically in PHP and Python.
- 2026-12-07 (1.4b): `session_regenerate_id(true)` already present in `pages/login.logic.php:57` and `includes/signup_verification.php:115`. Updated `api/logout.php:14-21` to pass `samesite` in `setcookie()` options array. No custom session lifetime overrides found (defaults to `0` browser session).
- 2026-12-07 (1.7): `pip download --only-binary=:all:` for Python 3.12 `aarch64` succeeded with 0 missing wheels (`prophet-1.5.0`, `numpy-2.5.5`, `pandas-3.1.2`, `scipy-1.18.1`, `cryptography-51.0.1`, `cmdstanpy-1.3.2` all have prebuilt `aarch64` / `py3-none-any` wheels). `x86_64` also has prebuilt `prophet-1.5.0` wheels. No source compilation needed on Ubuntu 24.04 arm64.
- 2026-12-07 (1.9): Non-app files found: `AGENTS.md` (untracked AI notes), `CLAUDE.md`, `docs/CODEBASE_NOTES.md`, `tests/` (`signup_verification.php`, `system_smoke.php`, `signup_ui.test.cjs`, `SYSTEM_TEST_REPORT.md`, `analysis/*`, `fixtures/import/*`). No `check_tw.php`, `phpinfo`, `*.bak`, `*.old`, or `*.orig` found. Recommend keeping `tests/` and `docs/` in git (blocked by Caddyfile) and deciding whether to keep/remove `AGENTS.md`/`CLAUDE.md`.
- 2026-12-07 (1.10): Full git history scan across all commits found 0 committed secrets (`SUSPICIOUS_FILENAMES: 0`, `PATTERN_HITS: 0`). Added `.env`, `.env.*`, `deploy/env`, `*.sql` (except `config/schema.sql` and `config/migrations/*.sql`), `*.local.php`, `creds/`, `*.log`, `*.pem`, `*.key` to `.gitignore`. Human still needs to confirm GitHub repo visibility (0.5).

## 9. STATUS LOG (append, newest at bottom)

Format: `YYYY-MM-DD | task | what changed | files | verified how | open issues`

- 2026-12-06 | setup | Tracker created from the deployment-readiness report. No deployment code changed yet. | DEPLOYMENT_TASKS.md | n/a | none
- 2026-12-06 | 1.1 | Added pv_env() config loader, updated db.php to read DB_* env keys and set +08:00 session time_zone, included env.php in bootstrap.php and cli/forecast_worker.php. | config/env.php, config/db.php, config/bootstrap.php, cli/forecast_worker.php, DEPLOYMENT_TASKS.md | CLI test script (no-env DB connect + +08:00 tz, temp env file override) and php -l on all 4 files. | none
- 2026-12-06 | 1.2 | Added pv_env() Python config loader, updated app.py DB dict (+08:00 init_command) and sheets.py CREDS_PATH; xlsx_to_csv.py needs no config. | python/config_loader.py, python/app.py, python/sheets.py, DEPLOYMENT_TASKS.md | Verified PyMySQL +08:00 tz, temp env override, and Flask /health startup with no env file. | none
- 2026-12-06 | 1.3 | Read BASE_URL from APP_BASE_URL (allows empty root) and FLASK_BASE_URL from env; grepped PHP/JS/CSS/HTML for /ProVendor and hardcoded paths (already centralized via BASE_URL and meta[data-base]). Changed: config/bootstrap.php (1), includes/flask_client.php (1). | config/bootstrap.php, includes/flask_client.php, DEPLOYMENT_TASKS.md | Tested APP_BASE_URL='/ProVendor' and '' (login, redirect, API, logout, navbar links) and php -l. | tests/signup_verification.php still defines BASE_URL='/ProVendor' (handled in 1.9)
- 2026-12-07 | 1.4 | Enabled session.use_strict_mode=1 and session_set_cookie_params (HttpOnly, SameSite=Lax, Secure on HTTPS/X-Forwarded-Proto/APP_FORCE_HTTPS=1). | config/bootstrap.php, DEPLOYMENT_TASKS.md | Verified Set-Cookie header over local HTTP (HttpOnly; SameSite=Lax) and simulated HTTPS via X-Forwarded-Proto (secure; HttpOnly; SameSite=Lax) + php -l. | none
- 2026-12-07 | 1.3b | Verified email links (none; code-only), Location redirects, JS fallbacks, require_once on env.php, and special-char parsing (# = $ "); added APP_PUBLIC_URL to config keys. | DEPLOYMENT_TASKS.md | Grep checks + CLI parity test for pa#ss=word$x"y in PHP and Python. | none
- 2026-12-07 | 1.4b | Confirmed session_regenerate_id(true) on login/signup; updated logout cookie expiration in api/logout.php to include samesite via options array. | api/logout.php, DEPLOYMENT_TASKS.md | Tested login/logout cookie flags in both APP_BASE_URL='/ProVendor' and '' over HTTP and simulated HTTPS + php -l. | none
- 2026-12-07 | 1.5 | Refactored launcher into resolveForecastPhpBinary() and buildForecastWorkerCommand(); kept Windows popen branch, added Linux nohup/exec branch using PHP_CLI_BIN (default /usr/bin/php), escapeshellarg(), (int)$jobId, exec/executable checks, and existing hasActiveForecastJob() double-start guard. | api/start_forecast_job.php, DEPLOYMENT_TASKS.md | Printed Linux command string, verified Windows popen spawn with forecast_worker.php, verified missing-binary check and php -l; WSL not installed on host. | none
- 2026-12-07 | 1.5b | Verified queries/job.query.php already enforces FORECAST_JOB_STALE_SECONDS=300 (stricter than 10 min) on updated_at in getLatestForecastJob()/hasActiveForecastJob(); added php8.3-cli and PHP-FPM child-process recovery notes to section 1. | DEPLOYMENT_TASKS.md | Inserted and aged a disposable running job row past 11 min, verified hasActiveForecastJob() flipped it to failed and returned false, then deleted test rows. | none
- 2026-12-07 | 1.6 | Updated convertWorkbookToCsv() with resolveXlsxPythonBinary() (PYTHON_BIN -> .venv/bin/python -> .venv/Scripts/python.exe), buildXlsxConvertCommand() (escapeshellarg + Linux timeout 60), MAX_IMPORT_BYTES check, proc_open 60s timeout, error_log on missing binary/openpyxl, and temp file cleanup on failure/completion. | api/import_helpers.php, DEPLOYMENT_TASKS.md | Verified php -l, printed Linux command string, tested missing-binary and missing-openpyxl error paths + temp cleanup. | Real .xlsx conversion not run locally because python/.venv and openpyxl are not installed on this Windows host (covered in 1.7 / Phase 3).
- 2026-12-07 | 1.7 | Created pinned python/requirements.lock, range-based python/requirements.txt, offline python/smoke_prophet.py, and python/check_imports.py; ran Python 3.12 aarch64 and x86_64 wheel checks. | python/requirements.txt, python/requirements.lock, python/smoke_prophet.py, python/check_imports.py, DEPLOYMENT_TASKS.md | smoke_prophet.py passed (OK elapsed=2.04s); check_imports.py reported 17 OK / 2 MISSING locally (openpyxl, defusedxml); pip download --only-binary=:all: passed for all packages on cp312 aarch64 and prophet on cp312 x86_64 (temp wheels deleted). | none
- 2026-12-07 | 1.5b-heartbeat | Confirmed cli/forecast_worker.php calls updateForecastJobProgress() before and after each product; added explicit updated_at = NOW() to markForecastJobRunning() and updateForecastJobProgress() in queries/job.query.php. | queries/job.query.php, DEPLOYMENT_TASKS.md | Tested with disposable job row backdated 60s and identical progress args; updated_at advanced cleanly + php -l. | none
- 2026-12-07 | 1.8 | Hardened python/app.py: debug off by default (FLASK_DEBUG=1 via pv_env() only), bound to 127.0.0.1:5000, verified all 9 routes are PHP-used/health with no command exec or arbitrary file reads. | python/app.py, DEPLOYMENT_TASKS.md | Verified importable as app:app from python/ (debug=False), /health 200, and /console 404 without Werkzeug debugger. | none
- 2026-12-07 | 1.9 | Added CLI-only 404 guards to tests/signup_verification.php and tests/system_smoke.php; inventoried non-app files (AGENTS.md, CLAUDE.md, docs/CODEBASE_NOTES.md, tests/*) without deleting anything. | tests/signup_verification.php, tests/system_smoke.php, DEPLOYMENT_TASKS.md | Verified HTTP GET to both test PHP files returns 404 and php -l passes. | Human to decide if any leftover doc/note files should be deleted.
- 2026-12-07 | 1.10 | Updated .gitignore (.env, deploy/env, *.sql with schema/migrations exceptions, *.local.php, creds/, *.log, *.pem, *.key) and scanned full git history for secrets. | .gitignore, DEPLOYMENT_TASKS.md | Python git-history scan across all commits: 0 suspicious filenames and 0 secret pattern hits. | Confirm GitHub repo visibility (Task 0.5).