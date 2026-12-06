"""Offline Prophet + CmdStan smoke test (no DB, no network).

Usage: python python/smoke_prophet.py
"""

import logging
import math
import platform
import sys
import time


def main():
    try:
        import numpy as np
        import pandas as pd
        import cmdstanpy
        import prophet
        from prophet import Prophet
    except Exception as exc:
        print(f"FAIL: import error: {exc}", file=sys.stderr)
        sys.exit(1)

    logging.getLogger('prophet').setLevel(logging.WARNING)
    logging.getLogger('cmdstanpy').setLevel(logging.WARNING)
    logging.getLogger('prophet.plot').setLevel(logging.ERROR)

    print(f"Python: {sys.version.split()[0]} ({platform.machine()})")
    print(
        f"Versions: prophet={getattr(prophet, '__version__', 'unknown')}, "
        f"cmdstanpy={getattr(cmdstanpy, '__version__', 'unknown')}, "
        f"pandas={pd.__version__}, numpy={np.__version__}"
    )

    t0 = time.perf_counter()
    try:
        dates = pd.date_range(start='2024-01-01', periods=730, freq='D')
        y = [
            20.0 + 5.0 * math.sin(2.0 * math.pi * (i % 7) / 7.0) + 0.01 * i
            for i in range(len(dates))
        ]
        df = pd.DataFrame({'ds': dates, 'y': y})

        model = Prophet(
            yearly_seasonality=True,
            weekly_seasonality=True,
            daily_seasonality=False,
        )
        model.fit(df)
        future = model.make_future_dataframe(periods=30)
        forecast = model.predict(future)

        if len(forecast) != 760:
            raise RuntimeError(f"Expected 760 forecast rows, got {len(forecast)}")
    except Exception as exc:
        print(f"FAIL: Prophet smoke test failed: {exc}", file=sys.stderr)
        sys.exit(1)

    elapsed = time.perf_counter() - t0

    peak_mem = "skipped (Windows)"
    if sys.platform.startswith('linux'):
        try:
            import resource
            kb = resource.getrusage(resource.RUSAGE_SELF).ru_maxrss
            peak_mem = f"{kb / 1024:.1f} MB"
        except Exception:
            peak_mem = "unavailable"

    print(f"OK elapsed={elapsed:.2f}s peak_mem={peak_mem}")


if __name__ == '__main__':
    main()
