# ProVendor

ProVendor is a PHP/MySQL store-planning application with a local Python service for demand forecasts, evaluation, restock calculations, and Google Sheets access.

## Code layout

| Directory | Responsibility |
| --- | --- |
| `pages/` | PHP page loaders/views, embedded interaction scripts, and page styles. `import.view.php` is the current Settings screen. |
| `api/` | Session-aware JSON/CSV entry points for application actions. |
| `queries/` | SQL helpers and shared aggregation/date-expansion logic. |
| `includes/` | Layout, dialogs, the Flask HTTP client, email factory, and signup verification. |
| `python/` | Runtime Flask/Sheets modules and the XLSX conversion command. See [Python documentation](python/README.md). |
| `cli/` | Detached catalogue-forecast worker and its ignored runtime log. |
| `config/` | Session/CSRF bootstrap, database connection, schema, and optional local mail configuration. |
| `tests/` | Isolated regression checks, offline research tools, and manual import fixtures. |
| `assets/` | First-party shared/page JavaScript and CSS alongside bundled third-party assets. |
| `uploads/` | Temporary uploads and saved backtest CSVs; runtime files are ignored. |

## Local operation

The existing installation uses XAMPP/Apache/MySQL with the app mounted at `/ProVendor`. Load the database schema or the applicable migrations for the installed database, and use the existing deployment's database settings. Configure the ignored `config/mail.local.php` or matching `SMTP_*` environment variables for email. Never commit credentials.

Start the Python service from the project root using the deployment's configured interpreter:

```powershell
python python/app.py
```

Python dependencies, the separate XLSX interpreter requirement, route contracts, and service-account configuration are described in [python/README.md](python/README.md). This documentation cleanup does not install dependencies or change any application configuration.

## Checks

```powershell
C:\xampp\php\php.exe tests/signup_verification.php
node tests/signup_ui.test.cjs
C:\xampp\php\php.exe tests/system_smoke.php
```

Database-writing checks use disposable databases and require database-creation privileges. Offline experiments and manual CSVs have their own usage notes in [tests/analysis](tests/analysis/README.md) and [tests/fixtures/import](tests/fixtures/import/README.md).

See [codebase notes](docs/CODEBASE_NOTES.md) for request flows, retained compatibility code, and the scope of the comment audit.
