# Codebase and comment-maintenance notes

## Scope

The documentation pass reviewed first-party Python, PHP, JavaScript, CSS, and SQL files. Third-party dependencies (`vendor/`, bundled vendor JavaScript, and `assets/js/tailwind.js`), local credentials, uploads, and user documents are outside the comment-editing scope. Runtime code was compared against a temporary pre-edit baseline; comments and Python docstrings are the only source-level changes.

## Main flows

### Pages and navigation

The current main navigation is Dashboard, Forecast, Events, and Settings. `pages/import.view.php` renders Settings tabs for My Profile, Sales Data, Forecast Range, and optional Reports. The older `settings.view.php` and `reports.view.php` are redirects; their matching logic loaders remain but are not the active loaders behind those redirects.

Page views are not all presentation-only files: several embed JavaScript that calls mutation APIs. Their `.logic.php` companions primarily load initial data, but a job lookup can mark stale jobs failed, and Dashboard consumes its session-only stock notice.

### Account access

`pages/login.logic.php` handles traditional login/recovery posts and the server fallback for signup. `assets/page_js/signup.js` sends same-page signup actions to `api/signup.php`; `includes/signup_verification.php` retains hashed pending credentials/OTP state and enforces persistent send limits. `includes/mailer.php` shares SMTP settings between signup and recovery. Environment variables override optional ignored local mail settings.

The previously reported password-recovery authorization/expiry issue is not repaired by this comment-only task. Documentation must not describe that recovery flow as having the same protections as new-account OTP.

### File and sheet imports

- `api/detect.php`: validates file extension/size, stages CSV/XLSX data, and suggests mappings.
- `api/preflight.php`: validates and aggregates a preview, reports replacement effects, and does not commit sales. Valid records are `new`; overlap/no-op counters remain compatibility fields with zero values.
- `api/import.php`: replaces the current dataset in a transaction, saves version snapshots, handles product activation, and returns the commit summary. It does not merge separate uploaded files into one dataset.
- `api/sheets_link.php`: validates a worksheet and stages its first import through the same preview flow.
- `api/sheets_sync.php`: adds or updates linked-sheet product/day pairs; deleted worksheet rows are retained in current stored sales. A browser heartbeat triggers automatic refreshes only while an eligible page is open.
- `api/delete_version.php` deletes a saved snapshot, not current sales. Version exports use snapshot quantities/dates and saved prices where available, but current product names/SKUs/categories.

The Python Sheets route caps cleaned grids at 50,000 rows, independently of PHP's 200,000-row file-import cap. Those constants are unchanged. The XLSX helper still requires its configured `python/.venv/Scripts/python.exe` path.

### Forecasts, jobs, and evaluation

Setup and Settings start the PHP CLI worker through `api/start_forecast_job.php`. The worker calls Python demand and restock routes and saves results via the query helpers. Its current SQL selects all stored user products; the Forecast page separately filters its active catalogue. Do not claim the worker filters inactive products unless its implementation changes in a separate task.

`pages/js/autorun_forecast.js` is currently loaded by Forecast, primarily for date-range computation. Its sequential `run()` helper remains available, but Setup/Settings no longer load that browser loop for catalogue work.

`api/forecast_job_status.php` is a GET status endpoint, but `getLatestForecastJob()` may write a failure state for stale queued/running work. Likewise, a product forecast bridge can persist event coefficients even when it does not save forecast rows. Comments should distinguish these effects from pure reads.

Accuracy is based on WAPE/MAE. Product accuracy cache reuse does not perform an age check; explicit refresh or invalidation controls reuse. Catalogue evaluation tests active products. The Reports feature flag controls Settings/dashboard output; the inline Forecast chart has a separate per-product-accuracy setting.

### Shared charts and exports

`pages/js/chart.shared.js` and `chart_modal.js` support the inline Forecast renderer and retained standalone chart APIs. The current Reports route is not a chart-modal page. Chart CSS includes both inline and overlay styles.

Sales/version/restock CSV downloads share escaping/streaming helpers. The Dashboard's PDF export is a separate client interaction. A dataset version is not a complete backup of every mutable account/product field.

## Retained compatibility files

| File / helper | Current status |
| --- | --- |
| `api/delete_import.php` | Legacy import-session route; its `deleteImportSession()` dependency is absent from the current query layer. Not wired into the current version workflow. |
| `api/session_records.php` | Legacy import-session pagination; `countSessionRecords()`/`getSessionRecords()` are absent from the current query layer. |
| `api/update_sale.php` | Retained direct sale-quantity action; the current import preview submits a full payload to `import.php`. |
| Existing-pair/overlap helpers in `queries/import.query.php` | Some remain useful to sheet synchronization; others are retained utilities. They do not imply a current CSV merge/replace-overlap mode. |
| `pages/settings.logic.php`, `pages/reports.logic.php` | Retained standalone-page loaders; current Settings data is loaded in `import.logic.php`. |

These files and helpers were documented, not deleted or repaired. Method enforcement is also unchanged: the logout UI uses POST, but `api/logout.php` itself does not reject GET; bootstrap's CSRF check skips GET/HEAD/OPTIONS.

## Python cleanup

- Removed generated bytecode and ignored future `__pycache__`/`.pyc` artifacts and the local Python virtual environment.
- Moved three offline scripts to `tests/analysis/` without changing their executable statements.
- Moved two capability CSVs and the twelve `dirty/` CSVs to `tests/fixtures/import/` without changing fixture contents.
- Added runtime module/function/class documentation and corrected misleading historical-model and Sheets-refresh comments.
- Kept the existing dependency inventory and deployed configuration unchanged; `python/README.md` explains that `requirements.txt` is currently a human-readable inventory, not pip syntax.

Any runtime bugs or environment changes require a separate functional task. No routes, queries, UI labels, validation limits, forecast equations, credentials, or stored application data are changed by these edits.
