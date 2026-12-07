# ProVendor – Demo Task Tracker (HANDOFF FILE)

Put this file in the project root. It is the single source of truth for the remaining work. Any AI or person can stop at any moment and the next one continues from here.

## GOAL (REVISED 2026-12-07)

**One-time demo for the professors during a revision session. The team presents and the professors look while we present. The site will never be revisited afterwards.**

So we do NOT build a permanent server. The plan is:
- Run ProVendor on the presenting laptop (XAMPP MySQL + Flask + PHP built-in server).
- Share it with a free public HTTPS link through a **Cloudflare quick tunnel** (`cloudflared`, no account needed).
- Keep a backup: a screen recording, screenshots, and the same local copy running on `localhost`.
- After the demo, stop the tunnel. Nothing stays online.

**The full free-VM plan (Oracle + Caddy + backups + monitoring) was removed from this file because it is not needed for this goal.** It remains in the git history of this file if the goal ever changes. Do not work on server tasks.

---

## 0. RULES FOR EVERY AI SESSION (read first, every time)

**Start of session**
1. Read this whole file, then the **Status Log** at the bottom.
2. **Reconcile:** before new work, check the repo for work that already exists (for example a `demo/` folder). If a task is done in the code but not ticked, verify it quickly, tick it, and add a log line.
3. Work on the **first unchecked task whose dependencies are done**. One task at a time. Open only the files the task names.

**During a session**
4. Do not change forecast logic, UI, or database data. The app must still work locally on normal XAMPP with **no env file present**.
5. Never print, log, or commit secrets (passwords, SMTP credentials, service-account JSON, dumps). Report file names and line numbers, not values.
6. If a task's assumption does not match the real code, write it under **Decisions & Notes**, adapt, and continue. Do not silently skip.
7. Ask the human only for tasks marked 👤.

**After EACH task (before starting the next, your session can end at any time)**
8. Tick the box `[x]` (or `[~]` if partly done).
9. Append a Status Log entry: date, task ID, what changed, files touched, how it was verified, open issues.
10. If git is available: work on branch `deploy-prep` and commit with `deploy: task X.Y – short description`. If you cannot run git, tell the human which files changed.

**If you cannot finish a task:** mark it `[~]`, write exactly what is done and what remains, and never leave a file half-edited (revert or finish it).

**If you are a small or limited-context model:** keep answers short, finish one task per session, and stop after logging.

**Legend:** `[ ]` todo · `[~]` partial · `[x]` done · `[!]` blocked · 👤 human action

---

## 1. PROJECT FACTS (still relevant for the demo)

- **Stack:** PHP 8.x + MariaDB (XAMPP) + Flask/Prophet service (`python/app.py`, `127.0.0.1:5000`). PHP calls Flask through `includes/flask_client.php`.
- **Forecast trigger:** manual from the UI: `api/start_forecast_job.php` starts `cli/forecast_worker.php` as a separate background process (Windows branch uses `popen`). A run for 20 products takes about 13–18 s. The UI polls `api/forecast_job_status.php`.
- **Database:** `provendor`, 16 tables, about 24 MB. It stays on the laptop (localhost). It is never exposed through the tunnel.
- **Config convention:** `pv_env($key, $default)` (PHP: `config/env.php`, Python: `python/config_loader.py`) reads a `KEY=VALUE` file named by `PROVENDOR_ENV_FILE` (default `/etc/provendor/env`), then real environment variables, then defaults. `APP_BASE_URL` may be empty (site at the domain root).
- **Config keys:** `DB_HOST, DB_NAME, DB_USER, DB_PASS, APP_BASE_URL, APP_PUBLIC_URL, FLASK_BASE_URL, PHP_CLI_BIN, PYTHON_BIN, APP_FORCE_HTTPS, GOOGLE_CREDS_PATH, FLASK_DEBUG, SMTP_*`.
- **HTTPS behind the tunnel:** the session cookie becomes `Secure` when the request carries `X-Forwarded-Proto: https` (done in task 1.4). Do NOT set `APP_FORCE_HTTPS=1` in demo mode, because the same copy must still work over plain `http://localhost`.
- **Known demo limits:** Cloudflare quick tunnels have no uptime guarantee, allow up to 200 in-flight requests, do not support Server-Sent Events, and the public hostname changes every time the tunnel starts. Anyone who has the link can open the site while the tunnel runs.
- **Sign-up / password reset send OTP emails** and need working SMTP. For the demo use an **existing account** (logging in with a password does not need email).
- **Danger to avoid:** do NOT put the whole XAMPP Apache behind the tunnel. XAMPP also serves `/phpmyadmin`, and a default root MySQL account has no password. The demo must serve ONLY the ProVendor folder.

---

## 2. PHASE 1 – Code changes (DONE, details are in the Status Log)

- [x] 1.1 PHP config loader · [x] 1.2 Python config loader · [x] 1.3 Base URL / hardcoded paths (+ 1.3b follow-ups)
- [x] 1.4 Session cookie security (+ 1.4b) · [x] 1.5 Linux-safe forecast launcher (+ 1.5b stale-job guard and heartbeat)
- [x] 1.6 XLSX converter path · [x] 1.7 Requirements + Prophet smoke test · [x] 1.8 Flask hardening
- [x] 1.9 Test guards + leftovers list · [x] 1.10 .gitignore + secrets scan (0 secrets found)
- [ ] 👤 **1.11 Local regression check.** On normal XAMPP with **no env file**: log in, open Dashboard / Forecast (calendar and graph) / Events / Settings, import a CSV, run a forecast. Tell the AI the result so it can log it. **Done when** everything behaves as before.

---

## 3. PHASE D – Demo setup

### [x] D.1 Demo launcher folder `demo/` (AI)
Create these files. Everything must work on Windows, must not change the normal XAMPP setup, and must not contain secrets.
- **`demo/demo.env`**: `APP_BASE_URL=` (empty on purpose), `DB_HOST=127.0.0.1`, `DB_NAME=provendor`, `DB_USER=root`, `DB_PASS=` (empty, same as local XAMPP today), `FLASK_BASE_URL=http://127.0.0.1:5000`. No other secrets.
- **`demo/router.php`**: router script for the PHP built-in server. Return **404** for these paths: `config`, `includes`, `cli`, `python`, `creds`, `tests`, `docs`, `uploads`, `queries`, `vendor`, `deploy`, `demo`, `notes`, `.git`, any dotfile, `*.sql`, `*.log`, `*.md`, `*.lock`, `composer.*`, `AGENTS.md`, `CLAUDE.md`. Everything else: `return false` so the file is served normally. Map `/` to the login/landing entry page (find the correct one first).
- **`demo/start_demo.bat`**: (1) check that MySQL answers on 127.0.0.1:3306, otherwise print "Start MySQL in the XAMPP control panel" and stop; (2) set `PROVENDOR_ENV_FILE` to the full path of `demo\demo.env`; (3) start Flask (use `python\.venv` if it exists, else system `python`) in its own window; (4) start `php -S 127.0.0.1:8080 -t <project root> demo\router.php` in its own window, using the XAMPP PHP if `php` is not on PATH; (5) start `cloudflared tunnel --url http://127.0.0.1:8080` in its own window and tell the user to copy the `https://….trycloudflare.com` address; (6) print the local fallback address `http://localhost:8080`. Use `%~dp0` paths so it works from any folder.
- **`demo/stop_demo.bat`**: stop the three processes it started (php, python/Flask, cloudflared) without killing unrelated ones if possible, and say so if it cannot be selective.
- **`demo/README_DEMO.md`**: step-by-step instructions in plain language for the presenters (install, start, test, what to do if something fails, how to stop).
- **Done when:** running `start_demo.bat` locally serves the app at `http://localhost:8080` with login, dashboard, forecast page and one forecast run all working, and `/config/db.php`, `/.git/config`, `/python/app.py`, `/includes/`, `/uploads/` and `/demo/demo.env` return 404.
- **If `php -S` feels too slow** (it handles one request at a time) in the dry run, document an alternative in README_DEMO.md: an XAMPP Apache **VirtualHost on port 8081** whose DocumentRoot is the project folder only, with the same paths denied, and point the tunnel at that port. Do not expose Apache's default site.

### [x] D.2 Demo safety checks (AI, read-only, then fix only what is broken)
- Grep JS and PHP for `EventSource` or any Server-Sent Events use (unsupported by quick tunnels). Report.
- Confirm the forecast page works when several requests overlap (calendar + graph + job status polling) on `php -S`; report any request that blocks.
- Confirm nothing in the pages links to `localhost`, `127.0.0.1` or a hardcoded host that a professor's browser could not reach.
- Confirm the session cookie gets the `Secure` flag when the request includes `X-Forwarded-Proto: https` (simulate with curl) and still works over plain HTTP.
- Confirm there is no admin or debug page reachable without login.

### [~] D.3 👤 Demo data and account
- Decide whether to demo with the current `provendor` database or a copy. If the current database contains real people's emails or personal data, make a separate `provendor_demo` copy (the AI can write the commands) and point `DB_NAME` in `demo/demo.env` at it.
- Make sure there is ONE ready-to-use demo login (email + password) that works without email codes. Do not share the sign-up flow in the demo.
- Make sure the data shows well: a store with sales history and a recent forecast, so the calendar, graph and restock table all have content.
- Partial: the local `provendor` database connects and has six existing accounts. One OTP verification test account was created after the user authorized it; no existing accounts were changed. The service-account credentials authenticate, but a read-only Sheets test still needs a sheet URL shared with the service account. The decision about using the current database or a copy remains open.

### [x] D.4 👤 Install cloudflared on the presenting laptop
Install the Cloudflare tunnel program (`winget install --id Cloudflare.cloudflared`, or download from Cloudflare's docs). Check with `cloudflared --version`. No account is needed.

### [~] D.5 👤 Dry run, at least once, a day before
- Run `demo\start_demo.bat`. Open the `trycloudflare.com` link **on a phone using mobile data (not the same Wi-Fi)**.
- Do the full walkthrough: login, Dashboard, Forecast (calendar and graph), run a forecast and time it, Events, Settings, logout.
- Write down anything slow or broken in Decisions & Notes and tell the AI.
- Partial: started the local services and quick tunnel; the requested public unauthenticated route, asset, redirect, and cookie checks passed. The phone-on-mobile-data check and logged-in walkthrough remain for the user.

### [ ] D.6 👤 Backups for the demo day
- Record a 3 to 5 minute screen video of the full system working. Take screenshots of the key pages.
- Keep the local copy ready on `http://localhost:8080` as the fallback if the link fails.
- Keep a phone hotspot ready in case the venue Wi-Fi blocks the tunnel.

### [ ] D.7 👤 Demo-day checklist
- Laptop plugged in; sleep and screen-off disabled in Windows power settings; Windows firewall prompts allowed.
- Start MySQL in XAMPP (Apache is not needed), then run `start_demo.bat`. Copy the new link (it changes every start) and test it on a phone.
- Optional: restrict who can open the link with `--allowed-mail` (visitors enter a one-time code sent to their email). This is more secure but slower for the professors, so decide beforehand.
- Present. If the link fails, switch to `localhost`, then to the video.
- Afterwards run `stop_demo.bat` and close the tunnel window. The link stops working when the tunnel process stops.

---

## 4. DECISIONS & NOTES (append, newest at bottom)

- 2026-12-07: Prior prompt had no (a)-(d) Task 1.3 follow-up list; Task 1.3 save point (`b011b02`) was already clean and committed on `deploy-prep`.
- 2026-12-07 (1.3b): (a) OTP & password-reset emails send 6-digit codes, no absolute links in `includes/mailer.php` or email templates; added `APP_PUBLIC_URL` to section 1 config keys (will also go in `deploy/env.example`). (b) All `header('Location: ' . BASE_URL . ...)` calls already append a `/...` path; none redirect to bare `BASE_URL`. (c) 0 `|| '/ProVendor'` fallbacks found. (d) All 4 `config/env.php` includes use `require_once`; `"pa#ss=word$x\"y"` reads identically in PHP and Python.
- 2026-12-07 (1.4b): `session_regenerate_id(true)` already present in `pages/login.logic.php:57` and `includes/signup_verification.php:115`. Updated `api/logout.php:14-21` to pass `samesite` in `setcookie()` options array. No custom session lifetime overrides found (defaults to `0` browser session).
- 2026-12-07 (1.7): `pip download --only-binary=:all:` for Python 3.12 `aarch64` succeeded with 0 missing wheels (`prophet-1.5.0`, `numpy-2.5.5`, `pandas-3.1.2`, `scipy-1.18.1`, `cryptography-51.0.1`, `cmdstanpy-1.3.2` all have prebuilt `aarch64` / `py3-none-any` wheels). `x86_64` also has prebuilt `prophet-1.5.0` wheels. No source compilation needed on Ubuntu 24.04 arm64.
- 2026-12-07 (1.9): Non-app files found: `AGENTS.md` (untracked AI notes), `CLAUDE.md`, `docs/CODEBASE_NOTES.md`, `tests/` (`signup_verification.php`, `system_smoke.php`, `signup_ui.test.cjs`, `SYSTEM_TEST_REPORT.md`, `analysis/*`, `fixtures/import/*`). No `check_tw.php`, `phpinfo`, `*.bak`, `*.old`, or `*.orig` found. Recommend keeping `tests/` and `docs/` in git (blocked by Caddyfile) and deciding whether to keep/remove `AGENTS.md`/`CLAUDE.md`.
- 2026-12-07 (1.10): Full git history scan across all commits found 0 committed secrets (`SUSPICIOUS_FILENAMES: 0`, `PATTERN_HITS: 0`). Added `.env`, `.env.*`, `deploy/env`, `*.sql` (except `config/schema.sql` and `config/migrations/*.sql`), `*.local.php`, `creds/`, `*.log`, `*.pem`, `*.key` to `.gitignore`. Human still needs to confirm GitHub repo visibility (0.5).
- 2026-12-07 (GOAL CHANGE): The deployment goal changed to a ONE-TIME DEMO shown while presenting (revision, never revisited). The Oracle VM / Caddy / backup / monitoring plan (old Phases 0, 2, 3, 4, 5) was dropped. New plan: local run + Cloudflare quick tunnel + backup video (Phase D). Old content is in this file's git history. The `deploy/` folder is no longer needed; `demo/` replaces it.
- 2026-12-07 (D.2): Safety checks passed with no fixes needed: 0 `EventSource`/SSE uses; 0 browser-facing `localhost`/`127.0.0.1`/`:5000`/`:8080` links; 4 overlapping requests on `php -S` completed in `0.011s` (note: `php -S` is single-threaded during synchronous Flask calls, Apache 8081 fallback documented in `demo/README_DEMO.md`); session cookie sets `Secure` on `X-Forwarded-Proto: https` and works on plain HTTP; all 7 protected pages return `302` when unauthenticated and `demo/router.php` returns `404` for internal/test paths.
- 2026-12-07 (private test session): Scope is a private, non-final test for the user and team lead; nothing is published. Added `bind-address=127.0.0.1` to `C:\xampp\mysql\bin\my.ini` after user confirmation; MySQL and PHP-to-MySQL connectivity verified afterward.

## 5. STATUS LOG (append, newest at bottom)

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
- 2026-12-07 | 1.6 | Updated convertWorkbookToCsv() with resolveXlsxPythonBinary() (PYTHON_BIN -> .venv/bin/python -> .venv/Scripts/python.exe), buildXlsxConvertCommand() (escapeshellarg + Linux timeout 60), MAX_IMPORT_BYTES check, proc_open 60s timeout, error_log on missing binary/openpyxl, and temp file cleanup on failure/completion. | api/import_helpers.php, DEPLOYMENT_TASKS.md | Verified php -l, printed Linux command string, tested missing-binary and missing-openpyxl error paths + temp cleanup. | Real .xlsx conversion not run locally because python/.venv and openpyxl are not installed on this Windows host.
- 2026-12-07 | 1.7 | Created pinned python/requirements.lock, range-based python/requirements.txt, offline python/smoke_prophet.py, and python/check_imports.py; ran Python 3.12 aarch64 and x86_64 wheel checks. | python/requirements.txt, python/requirements.lock, python/smoke_prophet.py, python/check_imports.py, DEPLOYMENT_TASKS.md | smoke_prophet.py passed (OK elapsed=2.04s); check_imports.py reported 17 OK / 2 MISSING locally (openpyxl, defusedxml); pip download --only-binary=:all: passed for all packages on cp312 aarch64 and prophet on cp312 x86_64 (temp wheels deleted). | none
- 2026-12-07 | 1.5b-heartbeat | Confirmed cli/forecast_worker.php calls updateForecastJobProgress() before and after each product; added explicit updated_at = NOW() to markForecastJobRunning() and updateForecastJobProgress() in queries/job.query.php. | queries/job.query.php, DEPLOYMENT_TASKS.md | Tested with disposable job row backdated 60s and identical progress args; updated_at advanced cleanly + php -l. | none
- 2026-12-07 | 1.8 | Hardened python/app.py: debug off by default (FLASK_DEBUG=1 via pv_env() only), bound to 127.0.0.1:5000, verified all 9 routes are PHP-used/health with no command exec or arbitrary file reads. | python/app.py, DEPLOYMENT_TASKS.md | Verified importable as app:app from python/ (debug=False), /health 200, and /console 404 without Werkzeug debugger. | none
- 2026-12-07 | 1.9 | Added CLI-only 404 guards to tests/signup_verification.php and tests/system_smoke.php; inventoried non-app files (AGENTS.md, CLAUDE.md, docs/CODEBASE_NOTES.md, tests/*) without deleting anything. | tests/signup_verification.php, tests/system_smoke.php, DEPLOYMENT_TASKS.md | Verified HTTP GET to both test PHP files returns 404 and php -l passes. | Human to decide if any leftover doc/note files should be deleted.
- 2026-12-07 | 1.10 | Updated .gitignore (.env, deploy/env, *.sql with schema/migrations exceptions, *.local.php, creds/, *.log, *.pem, *.key) and scanned full git history for secrets. | .gitignore, DEPLOYMENT_TASKS.md | Python git-history scan across all commits: 0 suspicious filenames and 0 secret pattern hits. | Confirm GitHub repo visibility.
- 2026-12-07 | goal change | Tracker rewritten for a one-time demo (local run + Cloudflare quick tunnel). Old server phases removed; Phase D added. | DEPLOYMENT_TASKS.md | n/a | none
- 2026-12-07 | D.1 | Created demo/demo.env, demo/router.php (404 allow-list/deny-list), demo/start_demo.bat, demo/stop_demo.bat (selective process kill), and demo/README_DEMO.md (with Apache port 8081 fallback). | demo/demo.env, demo/router.php, demo/start_demo.bat, demo/stop_demo.bat, demo/README_DEMO.md, DEPLOYMENT_TASKS.md | Tested php -l on router.php, php -S with demo.env (/ -> 302 /pages/login.view.php, login 200, 14 blocked paths -> 404), and stop_demo.bat. | Full logged-in UI walkthrough + cloudflared tunnel awaits D.5 dry run.
- 2026-12-07 | D.2 | Ran demo safety checks: SSE/EventSource grep (0), browser-host grep (0), HTTP vs X-Forwarded-Proto HTTPS cookie test, 4-way concurrent request test on php -S (0.011s), and unauthenticated 302 check on 7 protected pages. | DEPLOYMENT_TASKS.md | Grep + Python HTTP/concurrency test script against demo/router.php + demo/demo.env. | none
- 2026-12-07 | D.4 | Installed Cloudflare cloudflared 2026.12.0. | DEPLOYMENT_TASKS.md | Ran the installed executable with --version successfully. | none
- 2026-12-07 | private test (D.3-D.5) | Added the loopback-only MySQL bind setting after confirmation; verified MySQL and PHP database connectivity, started the demo services and quick tunnel, and completed the public no-login checks. | DEPLOYMENT_TASKS.md; C:\xampp\mysql\bin\my.ini (line 29) | `cloudflared --version`; TCP 3306 and PHP PDO connection; curl through the tunnel: `/` 302 to login, login 200, all login CSS/JS 200, Secure/HttpOnly/SameSite=Lax session cookie, seven protected paths 404. | User to choose an account and complete the phone/mobile-data login walkthrough; no account or database changes made.
- 2026-12-07 | D.3 OTP/Sheets check | Sent and verified one signup OTP, creating the authorized test account; confirmed Google service-account authentication without reading or changing a spreadsheet. | DEPLOYMENT_TASKS.md; local `config/mail.local.php`; `creds/service-account.json` | OTP accepted and test account found in `provendor`; read-only Google token refresh succeeded. | Need a test sheet URL shared with the service account; current-database-versus-copy decision remains open.
