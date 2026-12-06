"""Lightweight KEY=VALUE environment file loader for ProVendor Python services.

Reads /etc/provendor/env (or PROVENDOR_ENV_FILE) once per path, then falls back
to process environment variables and finally the caller's default.
"""

import os

_ENV_CACHE = {}


def _load_env_file(path):
    """Parse KEY=VALUE lines from path into a dict; return {} if unreadable."""
    if path in _ENV_CACHE:
        return _ENV_CACHE[path]

    parsed = {}
    if path and os.path.isfile(path) and os.access(path, os.R_OK):
        with open(path, 'r', encoding='utf-8') as f:
            for raw_line in f:
                line = raw_line.strip()
                if not line or line.startswith('#'):
                    continue
                if line.startswith('export '):
                    line = line[7:].lstrip()
                if '=' not in line:
                    continue
                name, val = line.split('=', 1)
                name = name.strip()
                if not name:
                    continue
                val = val.strip()
                if len(val) >= 2 and val[0] == val[-1] and val[0] in ('"', "'"):
                    quote = val[0]
                    val = val[1:-1]
                    if quote == '"':
                        val = val.replace('\\"', '"').replace('\\\\', '\\')
                parsed[name] = val

    _ENV_CACHE[path] = parsed
    return parsed


def pv_env(key, default=None):
    """Read key from ProVendor env file, then os.environ, then default."""
    env_file = os.environ.get('PROVENDOR_ENV_FILE') or '/etc/provendor/env'
    parsed = _load_env_file(env_file)
    if key in parsed:
        return parsed[key]
    if key in os.environ:
        return os.environ[key]
    return default
