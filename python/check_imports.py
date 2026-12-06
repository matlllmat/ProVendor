"""Verify all third-party Python dependencies can be imported without starting app.py."""

import importlib
import sys

MODULES = [
    'flask',
    'werkzeug',
    'jinja2',
    'pandas',
    'numpy',
    'scipy',
    'pymysql',
    'cryptography',
    'prophet',
    'cmdstanpy',
    'stanio',
    'holidays',
    'tzdata',
    'gspread',
    'google.auth',
    'google_auth_oauthlib',
    'requests',
    'openpyxl',
    'defusedxml',
]

if sys.platform != 'win32':
    MODULES.append('gunicorn')


def main():
    missing = []
    for mod in MODULES:
        try:
            importlib.import_module(mod)
            print(f"OK      {mod}")
        except Exception as exc:
            print(f"MISSING {mod} ({exc})")
            missing.append(mod)

    if missing:
        print(f"\nMissing {len(missing)} module(s): {', '.join(missing)}", file=sys.stderr)
        sys.exit(1)
    print(f"\nAll {len(MODULES)} imports OK.")


if __name__ == '__main__':
    main()
