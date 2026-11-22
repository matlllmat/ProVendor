# tests/analysis/cross_validation_check.py
# Offline research only. Requires synthetic_sales.csv beside this script; this historical input file
# is not included. No dataset is generated or downloaded automatically.
# One-off robustness check, run offline — NOT part of the running system.
#
# Production uses a single tail holdout, chosen adaptively up to 30 usable rows.
# This historical experiment instead fixes a 30-day holdout and reports MAPE.
# That answers "how well does it predict the immediate future from everything we
# know", which matches how the system is used. It does not reveal whether that
# particular window happened to be easy or hard.
#
# This re-tests its standalone fixed-seasonality model across windows using Prophet's
# rolling-origin cross_validation, so the single-holdout figure can be compared
# against the average across folds. The initial training window is fixed at
# two years for this experiment; this does not establish production accuracy
# or reproduce the production model's event and adaptive-seasonality settings.
#
# Run:  python tests/analysis/cross_validation_check.py

import warnings, logging, math, os
warnings.filterwarnings('ignore')
for _n in ('prophet', 'cmdstanpy', 'prophet.plot'):
    logging.getLogger(_n).setLevel(logging.CRITICAL)

import pandas as pd
from prophet import Prophet
from prophet.diagnostics import cross_validation

CSV      = os.path.join(os.path.dirname(__file__), 'synthetic_sales.csv')
INITIAL  = '730 days'   # Fixed initial training window for this experiment
PERIOD   = '90 days'    # new fold every 3 months
HORIZON  = '30 days'    # Fixed cross-validation horizon for this experiment
PRODUCTS = ['Lucky Me Pancit Canton', 'Cooking Oil 1L',
            'Bear Brand Powdered Milk 320g', 'Safeguard Soap 90g']

def metrics(actual, pred):
    """Return denominator-floored MAPE, MAE, and RMSE for aligned numeric arrays."""
    err = actual - pred
    return (float((abs(err) / pd.Series(actual).clip(lower=1).values).mean() * 100),
            float(abs(err).mean()),
            float(math.sqrt((err ** 2).mean())))

df = pd.read_csv(CSV, parse_dates=['date'])
cut = df['date'].max() - pd.Timedelta(days=30)

print(f'initial={INITIAL}  period={PERIOD}  horizon={HORIZON}\n')
print(f'{"Product":<32}{"single holdout":>16}{"CV average":>13}{"folds":>7}{"CV range":>18}')
print('-' * 86)

for name in PRODUCTS:
    s = df[df['product'] == name][['date', 'quantity']].sort_values('date')
    s.columns = ['ds', 'y']; s['y'] = s['y'].astype(float)

    # Single fixed holdout; this experiment reports MAPE, not production WAPE.
    train, test = s[s['ds'] <= cut], s[s['ds'] > cut].head(30)
    m = Prophet(yearly_seasonality=True, weekly_seasonality=True, daily_seasonality=False)
    m.fit(train)
    fc = m.predict(pd.DataFrame({'ds': test['ds'].values}))
    single_mape, _, _ = metrics(test['y'].values, fc['yhat'].clip(lower=0).values)

    # --- rolling-origin cross-validation over the full series ---
    m2 = Prophet(yearly_seasonality=True, weekly_seasonality=True, daily_seasonality=False)
    m2.fit(s)
    cv = cross_validation(m2, initial=INITIAL, period=PERIOD, horizon=HORIZON,
                          disable_tqdm=True)
    cv['yhat'] = cv['yhat'].clip(lower=0)

    per_fold = []
    for _c, grp in cv.groupby('cutoff'):
        mp, _a, _b = metrics(grp['y'].values, grp['yhat'].values)
        per_fold.append(mp)

    avg = sum(per_fold) / len(per_fold)
    print(f'{name:<32}{single_mape:>15.1f}%{avg:>12.1f}%{len(per_fold):>7}'
          f'{min(per_fold):>10.1f}% - {max(per_fold):.1f}%')
