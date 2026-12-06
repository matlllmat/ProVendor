"""Flask forecasting, evaluation, restock optimization, and pattern analysis.

Run from the repository root with ``python python/app.py``. PHP calls the local
service through includes/flask_client.php; sheets.py contributes the Sheets
blueprint. Routes compute or read data; PHP owns application persistence.
See README.md in this directory for inputs, thresholds, and environment setup.
"""

# python/app.py
# ProVendor Flask ML server.
# Start with: python python/app.py  (run from the ProVendor root)
# Runs on http://localhost:5000

from flask import Flask, request, jsonify
import pandas as pd
import pymysql
import logging
import math
import calendar as cal_lib
from prophet import Prophet
from prophet.utilities import regressor_coefficients
from scipy.stats import norm
from datetime import date as date_cls
from config_loader import pv_env
from sheets import sheets_bp

app = Flask(__name__)

# Google Sheets reader (/sheets/read, /sheets/account) — see python/sheets.py
app.register_blueprint(sheets_bp)

# Reduce Prophet/cmdstan logging; the Plotly import message, if emitted during
# the earlier imports, is not suppressed retroactively by these logger levels.
logging.getLogger('prophet').setLevel(logging.WARNING)
logging.getLogger('cmdstanpy').setLevel(logging.WARNING)
logging.getLogger('prophet.plot').setLevel(logging.ERROR)

# ── Database credentials (matches with config/db.php) ───────────────────────────
DB = {
    'host': pv_env('DB_HOST', 'localhost'),
    'user': pv_env('DB_USER', 'root'),
    'password': pv_env('DB_PASS', ''),
    'database': pv_env('DB_NAME', 'provendor'),
    'charset': 'utf8mb4',
    'init_command': "SET time_zone = '+08:00'",
    'cursorclass': pymysql.cursors.DictCursor,
}

def get_db():
    """Open a PyMySQL connection using DB; callers close it in finally blocks."""
    return pymysql.connect(**DB)

# ── Health check ──────────────────────────────────────────────────────────────
@app.route('/health', methods=['GET'])
def health():
    """Return Flask liveness JSON; this does not test database or SMTP access."""
    return jsonify({'status': 'ok'})

def weighted_ape(actual, predicted):
    """WAPE: total absolute error divided by total actual sales, as a percentage.

    It never divides by a single day's sales, so slow sellers with many
    near-zero days don't distort it, and busy days count in proportion.
    Returns (wape, actual_units); wape is None when nothing was sold at all.
    """
    actual_units = float(abs(actual).sum())
    if actual_units <= 0:
        return None, 0.0
    wape = float(abs(actual - predicted).sum() / actual_units * 100)
    return round(wape, 2), round(actual_units, 2)


# ── Category-level forecast ───────────────────────────────────────────────────
# Input  (JSON): { user_id, category (optional), days (default 30) }
# Output (JSON): { historical: [{date, actual}], forecast: [{date, predicted, lower, upper}] }
@app.route('/forecast/category', methods=['POST'])
def forecast_category():
    """Forecast aggregated category or store sales without writing results.

    Expects user_id and optional category/days in request JSON. Returns historical
    and future date/quantity series; returns 404 when the selected sales are empty.
    """
    body     = request.get_json()
    user_id  = body.get('user_id')
    category = body.get('category')   # None means all categories combined
    days     = int(body.get('days', 30))

    conn = get_db()
    try:
        with conn.cursor() as cur:
            if category:
                cur.execute("""
                    SELECT s.sale_date AS ds, SUM(s.quantity_sold) AS y
                    FROM sales s
                    JOIN products p ON p.id = s.product_id
                    JOIN product_categories pc ON pc.product_id = p.id
                    WHERE p.user_id = %s AND pc.category = %s
                    GROUP BY s.sale_date
                    ORDER BY s.sale_date
                """, (user_id, category))
            else:
                cur.execute("""
                    SELECT s.sale_date AS ds, SUM(s.quantity_sold) AS y
                    FROM sales s
                    JOIN products p ON p.id = s.product_id
                    WHERE p.user_id = %s
                    GROUP BY s.sale_date
                    ORDER BY s.sale_date
                """, (user_id,))
            rows = cur.fetchall()
    finally:
        conn.close()

    if not rows:
        return jsonify({'error': 'No sales data found.'}), 404

    df       = pd.DataFrame(rows)
    df['ds'] = pd.to_datetime(df['ds'])
    df['y']  = df['y'].astype(float)

    model = Prophet(
        yearly_seasonality  = True,
        weekly_seasonality  = True,
        daily_seasonality   = False,
    )
    model.fit(df)

    future   = model.make_future_dataframe(periods=days)
    forecast = model.predict(future)

    last_actual = df['ds'].max()

    # Historical — actual sales per date
    historical = df[['ds', 'y']].copy()
    historical.columns = ['date', 'actual']
    historical['date'] = historical['date'].dt.strftime('%Y-%m-%d')

    # Forecast — future rows; predicted/lower values are clipped to non-negative
    future_rows = forecast[forecast['ds'] > last_actual][['ds', 'yhat', 'yhat_lower', 'yhat_upper']].copy()
    future_rows.columns = ['date', 'predicted', 'lower', 'upper']
    future_rows['date']      = future_rows['date'].dt.strftime('%Y-%m-%d')
    future_rows['predicted'] = future_rows['predicted'].clip(lower=0).round(2)
    future_rows['lower']     = future_rows['lower'].clip(lower=0).round(2)
    future_rows['upper']     = future_rows['upper'].round(2)

    return jsonify({
        'historical': historical.to_dict(orient='records'),
        'forecast':   future_rows.to_dict(orient='records'),
    })


# ── Event regressor helpers ───────────────────────────────────────────────────

def attach_occurrences(cur, events):
    """Load event_occurrences rows for every 'custom' event, in one query.

    Mirrors attachOccurrences() in queries/events.query.php so the regressor
    sees exactly the dates the events page shows.
    """
    custom_ids = [e['id'] for e in events if e.get('recurrence') == 'custom']
    by_event   = {}

    if custom_ids:
        placeholders = ','.join(['%s'] * len(custom_ids))
        cur.execute(
            'SELECT event_id, start_date, end_date FROM event_occurrences '
            'WHERE event_id IN (' + placeholders + ') ORDER BY start_date',
            tuple(custom_ids)
        )
        for row in cur.fetchall():
            by_event.setdefault(row['event_id'], []).append({
                'start_date': row['start_date'],
                'end_date':   row['end_date'],
            })

    for e in events:
        e['occurrences'] = by_event.get(e['id'], [])


def get_event_active_series(event, date_index):
    """Return a float 0.0/1.0 Series — 1.0 on days when the event is active.

    Mirrors the PHP expandEvents() logic so that regressors align with what the
    events page shows as occurrences.
    """
    base_start = pd.to_datetime(event['event_start'])
    end_str    = event['event_end'] if event['event_end'] else event['event_start']
    base_end   = pd.to_datetime(end_str)
    duration   = max(0, (base_end - base_start).days)

    date_set = set(date_index)
    active   = set()
    rec      = event['recurrence']

    if rec == 'custom':
        # Dates come from event_occurrences - no calendar rule to apply.
        for occ in event.get('occurrences') or []:
            o_start = pd.to_datetime(occ['start_date'])
            o_end   = pd.to_datetime(occ['end_date'] or occ['start_date'])
            o_days  = max(0, (o_end - o_start).days)
            for offset in range(o_days + 1):
                d = o_start + pd.Timedelta(days=offset)
                if d in date_set:
                    active.add(d)

    elif rec == 'none':
        for offset in range(duration + 1):
            d = base_start + pd.Timedelta(days=offset)
            if d in date_set:
                active.add(d)

    elif rec == 'yearly':
        min_yr = date_index.min().year
        max_yr = date_index.max().year
        for yr in range(min_yr, max_yr + 1):
            try:
                y_start = base_start.replace(year=yr)
            except ValueError:
                continue  # Feb 29 on non-leap year
            for offset in range(duration + 1):
                d = y_start + pd.Timedelta(days=offset)
                if d in date_set:
                    active.add(d)

    elif rec == 'monthly':
        cursor = pd.Timestamp(date_index.min().year, date_index.min().month, 1)
        max_dt = date_index.max()
        while cursor <= max_dt:
            if event['is_last_day']:
                last    = cal_lib.monthrange(cursor.year, cursor.month)[1]
                m_start = pd.Timestamp(cursor.year, cursor.month, last)
            else:
                day     = base_start.day
                max_day = cal_lib.monthrange(cursor.year, cursor.month)[1]
                if day > max_day:
                    cursor += pd.offsets.MonthBegin(1)
                    continue
                m_start = pd.Timestamp(cursor.year, cursor.month, day)
            for offset in range(duration + 1):
                d = m_start + pd.Timedelta(days=offset)
                if d in date_set:
                    active.add(d)
            cursor += pd.offsets.MonthBegin(1)

    values = [1.0 if d in active else 0.0 for d in date_index]
    return pd.Series(values, index=date_index, dtype=float)


# A specific-dates event is only trusted once at least this many of its dates fall
# inside the data the model trains on. With one date the model would just memorise
# that one day. Keep in step with MIN_CUSTOM_DATES in queries/events.query.php.
MIN_CUSTOM_DATES = 2

# Minimum usable history rows after filling product gaps on store-sale days.
# Keep in step with MIN_FORECAST_DAYS in queries/dashboard.query.php.
MIN_FORECAST_DAYS = 30


def add_no_sale_days(cur, user_id, rows):
    """Add 0-sale rows to a product's history (rows sorted by date).

    Sales are only stored for days a product sold, so without this a slow seller
    looks like it sells every day and is heavily over-forecast. A day counts as 0
    when the store sold something else that day, from the product's first sale to
    the store's latest. Days the store sold nothing are left out: it was likely closed.
    """
    if not rows:
        return rows
    cur.execute("""
        SELECT DISTINCT s.sale_date AS ds
        FROM sales s
        JOIN products p ON p.id = s.product_id
        WHERE p.user_id = %s AND s.sale_date >= %s
        ORDER BY s.sale_date
    """, (user_id, rows[0]['ds']))
    sold = {r['ds']: r['y'] for r in rows}
    return [{'ds': d['ds'], 'y': sold.get(d['ds'], 0)} for d in cur.fetchall()]


# Minimum calendar-day span before product forecast/evaluation models enable
# yearly seasonality. The category route has its own fixed seasonality settings.
MIN_YEARLY_DAYS = 500


def can_fit_yearly(dates):
    """Whether the supplied date series spans at least MIN_YEARLY_DAYS days."""
    return (dates.max() - dates.min()).days >= MIN_YEARLY_DAYS


def drop_unproven_events(events, train_dates):
    """Leave out specific-dates events with too few dates in the training data."""
    return [ev for ev in events
            if ev['recurrence'] != 'custom'
            or count_event_instances(ev, train_dates) >= MIN_CUSTOM_DATES]


def count_event_instances(event, train_dates):
    """Count the event's occurrences that have at least one day the model trains on.

    train_dates has gaps wherever there were no sales, so an occurrence the model
    never sees is not counted as evidence.
    """
    base_start = pd.to_datetime(event['event_start'])
    base_end   = pd.to_datetime(event['event_end'] or event['event_start'])
    duration   = max(0, (base_end - base_start).days)
    rec        = event['recurrence']
    count      = 0
    date_set   = set(pd.DatetimeIndex(train_dates))
    train_start = min(date_set)
    train_end   = max(date_set)

    def trained(start, days):
        """Whether an occurrence overlaps at least one usable training date."""
        return any(start + pd.Timedelta(days=o) in date_set for o in range(days + 1))

    if rec == 'custom':
        for occ in event.get('occurrences') or []:
            o_start = pd.to_datetime(occ['start_date'])
            o_end   = pd.to_datetime(occ['end_date'] or occ['start_date'])
            if trained(o_start, max(0, (o_end - o_start).days)):
                count += 1

    elif rec == 'none':
        if trained(base_start, duration):
            count = 1

    elif rec == 'yearly':
        for yr in range(train_start.year, train_end.year + 1):
            try:
                if trained(base_start.replace(year=yr), duration):
                    count += 1
            except ValueError:
                pass

    elif rec == 'monthly':
        cursor = pd.Timestamp(train_start.year, train_start.month, 1)
        while cursor <= train_end:
            if event['is_last_day']:
                last   = cal_lib.monthrange(cursor.year, cursor.month)[1]
                m_date = pd.Timestamp(cursor.year, cursor.month, last)
            else:
                day     = base_start.day
                max_day = cal_lib.monthrange(cursor.year, cursor.month)[1]
                if day > max_day:
                    cursor += pd.offsets.MonthBegin(1)
                    continue
                m_date = pd.Timestamp(cursor.year, cursor.month, day)
            if trained(m_date, duration):
                count += 1
            cursor += pd.offsets.MonthBegin(1)

    return count


# ── Product-level forecast ─────────────────────────────────────────────────────
# Input (JSON): user_id, product_id, and either days (default 30) or an inclusive
# from_date/to_date window after the last sale. Output includes historical rows,
# forecast rows with components, and optional event_coefficients for PHP to cache.
@app.route('/forecast/product', methods=['POST'])
def forecast_product():
    """Fit product demand with supported event regressors and return JSON.

    Expects user_id/product_id and either days or from_date/to_date. Requires
    at least MIN_FORECAST_DAYS usable history rows. Returns daily predictions,
    components, and optional event coefficients; persistence belongs to PHP callers.
    """
    body       = request.get_json()
    user_id    = body.get('user_id')
    product_id = body.get('product_id')
    from_date  = body.get('from_date')   # YYYY-MM-DD — first day to include in output
    to_date    = body.get('to_date')     # YYYY-MM-DD — last day to include in output

    conn = get_db()
    try:
        with conn.cursor() as cur:
            # Sales history for this product
            cur.execute("""
                SELECT s.sale_date AS ds, s.quantity_sold AS y
                FROM sales s
                JOIN products p ON p.id = s.product_id
                WHERE s.product_id = %s AND p.user_id = %s
                ORDER BY s.sale_date
            """, (product_id, user_id))
            rows = add_no_sale_days(cur, user_id, cur.fetchall())

            # Events visible to this user (global presets + own, excluding hidden)
            cur.execute("""
                SELECT id, name, event_start, event_end, recurrence, is_last_day
                FROM seasonal_events
                WHERE (user_id IS NULL OR user_id = %s)
                  AND id NOT IN (
                      SELECT event_id FROM user_hidden_events WHERE user_id = %s
                  )
            """, (user_id, user_id))
            events = cur.fetchall()
            attach_occurrences(cur, events)
    finally:
        conn.close()

    if not rows:
        return jsonify({'error': 'No sales data found for this product.'}), 404

    if len(rows) < MIN_FORECAST_DAYS:
        return jsonify({
            'error': f'Only {len(rows)} days of sales history for this product. The forecast needs at least {MIN_FORECAST_DAYS}.',
            'available_days': len(rows),
        }), 400

    df       = pd.DataFrame(rows)
    df['ds'] = pd.to_datetime(df['ds'])
    df['y']  = df['y'].astype(float)

    last_actual = df['ds'].max()

    # Determine how many days Prophet needs to project to reach to_date.
    if from_date and to_date:
        to_dt = pd.to_datetime(to_date)
        days  = (to_dt - last_actual).days + 1
        if days <= 0:
            return jsonify({'error': 'The selected date range must be entirely after your last sale date (' +
                            last_actual.strftime('%Y-%m-%d') + ').'}), 400
    else:
        days = int(body.get('days', 30))

    events = drop_unproven_events(events, df['ds'])

    # ── Build Prophet model with event regressors ─────────────────────────────
    model = Prophet(
        yearly_seasonality = can_fit_yearly(df['ds']),
        weekly_seasonality = True,
        daily_seasonality  = False,
    )

    # Map event_id → column name; add regressor to model + column to training df.
    event_col_map  = {}   # {event_id: col_name}
    train_date_idx = pd.DatetimeIndex(df['ds'])

    for ev in events:
        col    = f'ev_{ev["id"]}'
        series = get_event_active_series(ev, train_date_idx)
        df[col] = series.values
        model.add_regressor(col, mode='additive')
        event_col_map[ev['id']] = col

    model.fit(df)

    # Build future df and fill in regressor columns for the forecast window.
    future          = model.make_future_dataframe(periods=days)
    future_date_idx = pd.DatetimeIndex(future['ds'])

    for ev in events:
        col    = event_col_map[ev['id']]
        series = get_event_active_series(ev, future_date_idx)
        future[col] = series.values

    forecast = model.predict(future)

    # ── Extract Prophet regressor coefficients ────────────────────────────────
    # Returned as event_coefficients in the JSON response so the PHP caller can
    # persist them to event_impact_cache without a second round-trip.
    event_coefficients = []
    if events:
        try:
            coef_df          = regressor_coefficients(model)
            mean_daily_sales = float(df['y'].mean())

            for ev in events:
                col = event_col_map[ev['id']]
                row = coef_df[coef_df['regressor'] == col]
                if row.empty:
                    continue
                coef      = float(row['coef'].iloc[0])
                occ_count = count_event_instances(ev, df['ds'])
                if occ_count == 0:
                    continue   # event never appeared in training data — skip
                impact_pct = round(coef / mean_daily_sales * 100, 1) if mean_daily_sales > 0 else 0.0
                event_coefficients.append({
                    'event_id':         ev['id'],
                    'coefficient':      round(coef, 4),
                    'mean_daily_sales': round(mean_daily_sales, 4),
                    'occurrence_count': occ_count,
                    'impact_pct':       impact_pct,
                })
        except Exception as exc:
            logging.warning(f'Could not extract regressor coefficients: {exc}')

    # ── Build historical / forecast output ────────────────────────────────────
    historical = df[['ds', 'y']].copy()
    historical.columns = ['date', 'actual']
    historical['date'] = historical['date'].dt.strftime('%Y-%m-%d')

    # Build the future-portion forecast records WITH the component breakdown that
    # Prophet uses internally (yhat = trend + weekly + yearly + Σ regressors).
    # Exposing those components is the basis for the "Why this forecast?" panel
    # — each prediction can be explained as a sum of named drivers.
    fc_future = forecast[forecast['ds'] > last_actual].copy()

    future_records = []
    for _, row in fc_future.iterrows():
        # Per-event contributions for this day (only include non-trivial ones)
        event_contribs = []
        for ev in events:
            col = event_col_map.get(ev['id'])
            if col and col in row.index:
                val = float(row[col])
                if abs(val) > 0.01:
                    event_contribs.append({
                        'id':    ev['id'],
                        'name':  ev['name'],
                        'value': round(val, 2),
                    })

        record = {
            'date':      row['ds'].strftime('%Y-%m-%d'),
            'predicted': round(max(0, float(row['yhat'])),       2),
            'lower':     round(max(0, float(row['yhat_lower'])), 2),
            'upper':     round(float(row['yhat_upper']),         2),
            'components': {
                'trend':  round(float(row['trend']),  2),
                'weekly': round(float(row['weekly']), 2) if 'weekly' in row.index else 0.0,
                'yearly': round(float(row['yearly']), 2) if 'yearly' in row.index else 0.0,
                'events': event_contribs,
            },
        }
        future_records.append(record)

    # Trim to the requested window (from_date → to_date).
    # Prophet always forecasts from last_actual forward; we just hide rows outside the window.
    if from_date and to_date:
        future_records = [r for r in future_records
                          if from_date <= r['date'] <= to_date]
        if not future_records:
            return jsonify({'error': 'No forecast data falls within the selected date range.'}), 400

    result = {
        'historical': historical.to_dict(orient='records'),
        'forecast':   future_records,
    }
    if event_coefficients:
        result['event_coefficients'] = event_coefficients

    return jsonify(result)


# What fraction of a unit's cost is recovered when it survives the ordering
# window unsold. Durable stock isn't a write-off — it sells in the next window —
# but holding it isn't free either (shelf space, tied-up cash, shrinkage), so the
# recovery is deliberately short of 1.0. A declared shelf life within the order
# horizon sets recovery to zero; shelf life beyond it retains the recovery rate.
SALVAGE_RECOVERY_RATE = 0.95


# ── Newsvendor optimization ────────────────────────────────────────────────────
# Input  (JSON): { forecast: [{date, predicted, lower, upper}], cost_price, selling_price,
#                  current_stock, residual_rho (optional, lag-1 autocorrelation from backtest),
#                  shelf_life_days (optional, null = non-perishable) }
# Output (JSON): { total_predicted, total_std, restock_qty, optimal_total, est_profit,
#                  rho_used, std_inflation_factor, shelf_life_days, horizon_days,
#                  effective_days, window_capped, salvage_rate, critical_ratio }
@app.route('/optimize', methods=['POST'])
def optimize():
    """Compute a stock-adjusted Newsvendor recommendation from forecast rows.

    Reads prices, current stock, residual autocorrelation, and optional shelf life
    from request JSON. Returns quantities, modeled profit, and window/variance
    diagnostics. No database reads or writes are performed by this route.
    """
    body          = request.get_json()
    forecast_data = body.get('forecast', [])
    cost_price    = float(body.get('cost_price', 0))
    selling_price = float(body.get('selling_price', 0))
    current_stock = int(body.get('current_stock', 0))

    # Lag-1 residual autocorrelation from the holdout backtest (0 if none).
    # Used to widen σ when real demand is positively autocorrelated — see below.
    try:
        residual_rho = float(body.get('residual_rho') or 0)
    except (TypeError, ValueError):
        residual_rho = 0.0
    # Clamp into the strictly-stationary AR(1) range to keep the inflation formula stable.
    residual_rho = max(-0.95, min(0.95, residual_rho))

    if selling_price <= cost_price:
        return jsonify({'error': 'Selling price must be greater than cost price.'}), 400

    if not forecast_data:
        return jsonify({'error': 'No forecast data provided.'}), 400

    # ── Perishability ────────────────────────────────────────────────────────
    # shelf_life_days is the shortest end of the owner's declared "usual range"
    # (set via the batch editor, not derived from any import); None means the
    # product isn't marked perishable (soap, rice, detergent — most of a
    # sari-sari catalogue).
    try:
        raw_shelf_life  = body.get('shelf_life_days')
        shelf_life_days = int(raw_shelf_life) if raw_shelf_life not in (None, '') else None
        if shelf_life_days is not None and shelf_life_days <= 0:
            shelf_life_days = None
    except (TypeError, ValueError):
        shelf_life_days = None

    horizon_days = len(forecast_data)

    # Cap the ordering window at the shelf life. Ordering 30 days of demand for
    # something that keeps 3 days doesn't create 30 days of cover — it creates
    # 27 days of spoilage. Past its shelf life the stock can't be sold at all,
    # so only demand inside that window is orderable in one go.
    effective_days = min(horizon_days, shelf_life_days) if shelf_life_days else horizon_days
    window         = forecast_data[:effective_days]

    # Total mean demand over the (possibly shortened) window
    total_predicted = sum(r['predicted'] for r in window)

    # Estimate total std dev from Prophet confidence intervals.
    # Prophet's interval_width defaults to 0.80 (we don't override it), so each
    # day's CI is an 80% band, not 95% — the two-tailed z for 80% is 1.2816,
    # not 1.96. σ_day ≈ (upper - lower) / (2 * 1.2816).
    # Independent-day baseline: total variance = sum of daily variances.
    daily_var_sum = sum(((r['upper'] - r['lower']) / (2 * 1.2816)) ** 2 for r in window)
    total_std     = math.sqrt(daily_var_sum) if daily_var_sum > 0 else total_predicted * 0.2

    # AR(1) variance correction. Real daily demand is rarely independent —
    # payday/event clusters span multiple days, weather effects persist.
    # Under AR(1) with autocorrelation ρ and equal daily variance σ²:
    #   Var(S) = σ² · [n + 2 · Σ_{k=1}^{n-1} (n-k) ρ^k]
    # We approximate the variable-variance case by applying the same inflation
    # factor to total_std. ρ comes from the per-product backtest residuals; if
    # the product has no backtest yet, ρ=0 and the factor is 1.
    n = len(window)
    inflation_factor = 1.0
    if n > 1 and residual_rho != 0:
        correlation_sum  = sum((n - k) * (residual_rho ** k) for k in range(1, n))
        inflation_factor = math.sqrt(max(0.0, 1.0 + 2.0 * correlation_sum / n))
        total_std       *= inflation_factor

    # Newsvendor critical ratio: CR = Cu / (Cu + Co)
    #   Underage Cu = p - c   ... lost margin on a unit we failed to stock
    #   Overage  Co = c - s   ... cost sunk into a unit that didn't sell
    # which reduces to the standard CR = (p - c) / (p - s).
    #
    # s is the salvage value of a leftover unit, and it is where perishability
    # enters. The model previously hard-coded s = 0 — every leftover unit written
    # off in full — which is right for bread and badly wrong for rice: a sack that
    # doesn't sell this month is still a sack next month. Treating durable stock
    # as spoilage pushes the critical ratio down and systematically under-orders
    # the products that are safest to hold.
    if shelf_life_days is None or shelf_life_days > horizon_days:
        # Outlives the ordering window: leftovers carry into the next one, so we
        # recover their cost less the cost of holding them.
        salvage_rate = SALVAGE_RECOVERY_RATE
    else:
        # Expires inside the window; whatever is left at the end is waste.
        salvage_rate = 0.0

    salvage = cost_price * salvage_rate

    critical_ratio = (selling_price - cost_price) / (selling_price - salvage)
    # Guard the tails: norm.ppf(0) and norm.ppf(1) are infinite, and a CR pinned
    # at either end would produce a nonsensical order quantity.
    critical_ratio = min(max(critical_ratio, 1e-6), 1 - 1e-6)
    z_star         = norm.ppf(critical_ratio)

    # Optimal total supply level and actual order quantity
    optimal_total = max(0, round(total_predicted + z_star * total_std))
    order_qty     = max(0, optimal_total - current_stock)

    # Expected sales under demand D ~ N(μ, σ²) with supply level S:
    #   E[min(S, D)] = μ - σ · (φ(z) - z · (1 - Φ(z)))   where  z = (S - μ) / σ
    # Normal-demand approximation to expected sales, clamped below at zero.
    # The zero-variance branch uses deterministic min(supply, mean).
    total_supply = current_stock + order_qty
    if total_std > 0:
        z              = (total_supply - total_predicted) / total_std
        expected_sales = total_predicted - total_std * (norm.pdf(z) - z * (1 - norm.cdf(z)))
        expected_sales = max(0.0, expected_sales)
    else:
        expected_sales = min(total_supply, total_predicted)
    est_profit = round(selling_price * expected_sales - cost_price * order_qty, 2)

    return jsonify({
        'total_predicted':       round(total_predicted, 2),
        'total_std':             round(total_std, 2),
        'restock_qty':           order_qty,
        'optimal_total':         optimal_total,
        'est_profit':            est_profit,
        'rho_used':              round(residual_rho, 4),
        'std_inflation_factor':  round(inflation_factor, 4),
        # Perishability, echoed so the UI can explain a suggestion that looks
        # small: a capped window is a deliberate decision, not a bad forecast.
        'shelf_life_days':       shelf_life_days,
        'horizon_days':          horizon_days,
        'effective_days':        effective_days,
        'window_capped':         effective_days < horizon_days,
        'salvage_rate':          salvage_rate,
        'critical_ratio':        round(critical_ratio, 4),
    })


# ── Per-product forecast accuracy backtest ────────────────────────────────────
# One holdout split: trains Prophet on all-but-the-last-N rows of this product's
# sales, predicts the held-out window, and compares to actuals. Returns the
# two error measures — WAPE (the main one) and MAE — plus a headline accuracy %
# and the lag-1 residual autocorrelation that feeds the Newsvendor AR(1)
# variance correction.
#
# Input  (JSON): { user_id, product_id, horizon_days (optional, default auto) }
# Output (JSON): { accuracy_pct, wape, actual_units, mae, horizon_days, n_test_days, residual_rho }
@app.route('/forecast/product/evaluate', methods=['POST'])
def evaluate_product_forecast():
    """Evaluate one held-out tail of the stored product history.

    Requires 52 usable rows: at least 45 train and 7 test. The default holdout
    is min(30, one quarter of the history) with a 7-row floor; horizon_days can
    override it within training limits. Returns WAPE, MAE, accuracy, and residual
    autocorrelation without saving the result.
    """
    body       = request.get_json()
    user_id    = body.get('user_id')
    product_id = body.get('product_id')

    conn = get_db()
    try:
        with conn.cursor() as cur:
            cur.execute("""
                SELECT s.sale_date AS ds, s.quantity_sold AS y
                FROM sales s
                JOIN products p ON p.id = s.product_id
                WHERE s.product_id = %s AND p.user_id = %s
                ORDER BY s.sale_date
            """, (product_id, user_id))
            rows = add_no_sale_days(cur, user_id, cur.fetchall())

            cur.execute("""
                SELECT id, name, event_start, event_end, recurrence, is_last_day
                FROM seasonal_events
                WHERE (user_id IS NULL OR user_id = %s)
                  AND id NOT IN (
                      SELECT event_id FROM user_hidden_events WHERE user_id = %s
                  )
            """, (user_id, user_id))
            events = cur.fetchall()
            attach_occurrences(cur, events)
    finally:
        conn.close()

    # Need enough history for a meaningful split: ≥45 train + ≥7 test.
    if len(rows) < 52:
        return jsonify({
            'error': 'Need at least 52 days of sales history for accuracy testing.',
            'available_days': len(rows),
        }), 400

    df       = pd.DataFrame(rows)
    df['ds'] = pd.to_datetime(df['ds'])
    df['y']  = df['y'].astype(float)

    # Holdout horizon: caller may override; otherwise pick min(30, 25% of history)
    # with a 7-day floor. Keeps the training set large enough on short histories.
    try:
        requested_horizon = int(body.get('horizon_days') or 0)
    except (TypeError, ValueError):
        requested_horizon = 0
    if requested_horizon > 0:
        horizon = max(7, min(requested_horizon, len(df) - 45))
    else:
        horizon = max(7, min(30, len(df) // 4))

    train = df.iloc[:-horizon].copy()
    test  = df.iloc[-horizon:].copy()

    if len(train) < 45 or len(test) < 7:
        return jsonify({'error': 'Insufficient data for a usable train/test split.'}), 400

    # Mirror the production model: same event regressors so the evaluation
    # number reflects what the user actually sees in /forecast/product.
    model = Prophet(
        yearly_seasonality = can_fit_yearly(train['ds']),
        weekly_seasonality = True,
        daily_seasonality  = False,
    )

    events = drop_unproven_events(events, train['ds'])

    event_col_map  = {}
    train_date_idx = pd.DatetimeIndex(train['ds'])
    for ev in events:
        col = f'ev_{ev["id"]}'
        train[col] = get_event_active_series(ev, train_date_idx).values
        model.add_regressor(col, mode='additive')
        event_col_map[ev['id']] = col

    try:
        model.fit(train)
    except Exception as exc:
        return jsonify({'error': f'Model fit failed: {exc}'}), 500

    # Predict for the held-out test dates.
    future          = pd.DataFrame({'ds': test['ds'].values})
    future_date_idx = pd.DatetimeIndex(future['ds'])
    for ev in events:
        col = event_col_map[ev['id']]
        future[col] = get_event_active_series(ev, future_date_idx).values

    forecast = model.predict(future)
    predicted = forecast['yhat'].clip(lower=0).values
    actual    = test['y'].values

    # The two error measures:
    #   WAPE — total units missed / total units sold. The main one: it never divides
    #          by a single day's sales, so slow sellers don't distort it.
    #   MAE  — average absolute units off per day. Same scale as the data.
    errors = actual - predicted
    mae    = float(abs(errors).mean())
    wape, actual_units = weighted_ape(actual, predicted)
    if wape is None:
        return jsonify({'error': 'No sales in the test window to measure accuracy against.'}), 400

    # Accuracy = 100 - WAPE, floored at 0. Reported as a single friendly number.
    accuracy_pct = max(0.0, 100.0 - wape)

    # Lag-1 autocorrelation of residuals — feeds /optimize's AR(1) σ correction.
    residuals = actual - predicted
    if len(residuals) > 2 and residuals.std() > 0:
        # Pearson correlation between residuals[:-1] and residuals[1:]
        r0, r1 = residuals[:-1], residuals[1:]
        m0, m1 = r0.mean(), r1.mean()
        num = ((r0 - m0) * (r1 - m1)).sum()
        den = math.sqrt(((r0 - m0) ** 2).sum() * ((r1 - m1) ** 2).sum())
        residual_rho = float(num / den) if den > 0 else 0.0
    else:
        residual_rho = 0.0

    return jsonify({
        'accuracy_pct':  round(accuracy_pct, 2),
        'wape':          wape,
        'mae':           round(mae, 2),
        'actual_units':  actual_units,
        'horizon_days':  horizon,
        'n_test_days':   len(test),
        'residual_rho':  round(residual_rho, 4),
    })


# ── Backtest against caller-supplied "future" actuals ─────────────────────────
# Unlike /forecast/product/evaluate above (which holds out the tail of the
# product's own KNOWN history), this trains on the FULL history and tests
# against actuals the caller uploaded for dates that history doesn't have —
# see api/run_backtest_upload.php. Kept as its own route (some duplication with
# the function above) rather than refactored into it, so the existing
# known-history backtest stays untouched.
# Input  (JSON): { user_id, product_id, actuals: [{date, qty}, ...] }
# Output (JSON): { accuracy_pct, wape, actual_units, mae, n_test_days } OR { error }
@app.route('/forecast/product/evaluate_upload', methods=['POST'])
def evaluate_product_forecast_upload():
    """Train on stored history and score caller-supplied actual date/qty rows.

    Expects user_id, product_id, and actuals in JSON; requires 45 usable training
    rows. The PHP upload handler filters dates/products before invoking this route.
    Returns error metrics without importing actuals or persisting forecasts.
    """
    body       = request.get_json()
    user_id    = body.get('user_id')
    product_id = body.get('product_id')
    actuals    = body.get('actuals') or []

    if not actuals:
        return jsonify({'error': 'No actual values supplied.'}), 400

    conn = get_db()
    try:
        with conn.cursor() as cur:
            cur.execute("""
                SELECT s.sale_date AS ds, s.quantity_sold AS y
                FROM sales s
                JOIN products p ON p.id = s.product_id
                WHERE s.product_id = %s AND p.user_id = %s
                ORDER BY s.sale_date
            """, (product_id, user_id))
            rows = add_no_sale_days(cur, user_id, cur.fetchall())

            cur.execute("""
                SELECT id, name, event_start, event_end, recurrence, is_last_day
                FROM seasonal_events
                WHERE (user_id IS NULL OR user_id = %s)
                  AND id NOT IN (
                      SELECT event_id FROM user_hidden_events WHERE user_id = %s
                  )
            """, (user_id, user_id))
            events = cur.fetchall()
            attach_occurrences(cur, events)
    finally:
        conn.close()

    if len(rows) < 45:
        return jsonify({
            'error': 'Need at least 45 days of existing sales history to train a model.',
            'available_days': len(rows),
        }), 400

    train       = pd.DataFrame(rows)
    train['ds'] = pd.to_datetime(train['ds'])
    train['y']  = train['y'].astype(float)

    test       = pd.DataFrame(actuals)
    test       = test.rename(columns={'date': 'ds', 'qty': 'y'})
    test['ds'] = pd.to_datetime(test['ds'])
    test['y']  = test['y'].astype(float)
    test       = test.sort_values('ds').reset_index(drop=True)

    model = Prophet(
        yearly_seasonality = can_fit_yearly(train['ds']),
        weekly_seasonality = True,
        daily_seasonality  = False,
    )

    events = drop_unproven_events(events, train['ds'])

    event_col_map  = {}
    train_date_idx = pd.DatetimeIndex(train['ds'])
    for ev in events:
        col = f'ev_{ev["id"]}'
        train[col] = get_event_active_series(ev, train_date_idx).values
        model.add_regressor(col, mode='additive')
        event_col_map[ev['id']] = col

    try:
        model.fit(train)
    except Exception as exc:
        return jsonify({'error': f'Model fit failed: {exc}'}), 500

    future          = pd.DataFrame({'ds': test['ds'].values})
    future_date_idx = pd.DatetimeIndex(future['ds'])
    for ev in events:
        col = event_col_map[ev['id']]
        future[col] = get_event_active_series(ev, future_date_idx).values

    forecast  = model.predict(future)
    predicted = forecast['yhat'].clip(lower=0).values
    actual    = test['y'].values

    errors = actual - predicted
    mae    = float(abs(errors).mean())
    wape, actual_units = weighted_ape(actual, predicted)
    if wape is None:
        return jsonify({'error': 'No sales in the test window to measure accuracy against.'}), 400
    accuracy_pct = max(0.0, 100.0 - wape)

    return jsonify({
        'accuracy_pct': round(accuracy_pct, 2),
        'wape':         wape,
        'mae':          round(mae, 2),
        'actual_units': actual_units,
        'n_test_days':  len(test),
    })


# ── Pattern detection ─────────────────────────────────────────────────────────
# Input  (JSON): { user_id, existing_events: [{recurrence, event_start, event_end, is_last_day}] }
# Output (JSON): { suggestions, weekly_insights, data_summary }
@app.route('/detect_patterns', methods=['POST'])
def detect_patterns():
    """Analyze store-wide historical sales for candidate seasonal events.

    Uses user_id and existing_events from JSON. Returns yearly/monthly suggestions,
    weekly insights, and date-coverage metadata. Existing events suppress overlapping
    suggestions; candidates are not saved automatically.
    """
    body            = request.get_json()
    user_id         = body.get('user_id')
    existing_events = body.get('existing_events', [])

    conn = get_db()
    try:
        with conn.cursor() as cur:
            cur.execute("""
                SELECT s.sale_date AS ds, SUM(s.quantity_sold) AS y
                FROM sales s
                JOIN products p ON p.id = s.product_id
                WHERE p.user_id = %s
                GROUP BY s.sale_date
                ORDER BY s.sale_date
            """, (user_id,))
            rows = cur.fetchall()
    finally:
        conn.close()

    if len(rows) < 60:
        return jsonify({
            'suggestions':     [],
            'weekly_insights': [],
            'data_summary':    {},
            'message':         'Need at least 60 days of sales data for pattern detection.',
        })

    df           = pd.DataFrame(rows)
    df['ds']     = pd.to_datetime(df['ds'])
    df['y']      = df['y'].astype(float)

    overall_mean = df['y'].mean()
    years_count  = df['ds'].dt.year.nunique()
    total_days   = len(df)
    threshold    = overall_mean * 1.5   # 50 % above average to be a candidate

    # ── Build suppression sets from existing events ────────────────────────────
    yearly_covered  = set()   # 'MM-DD' strings (with ±3-day buffer)
    monthly_covered = set()   # int day-of-month, or -1 for last day

    for ev in existing_events:
        rec = ev.get('recurrence', 'none')
        if rec == 'yearly':
            start_str = ev.get('event_start') or ''
            end_str   = ev.get('event_end')   or start_str
            if start_str:
                try:
                    s = pd.to_datetime(start_str)
                    e = pd.to_datetime(end_str)
                    curr = s
                    while curr <= e:
                        yearly_covered.add(curr.strftime('%m-%d'))
                        curr += pd.Timedelta(days=1)
                    # ±3-day buffer so nearby spikes are also suppressed
                    for delta in range(-3, 4):
                        yearly_covered.add((s + pd.Timedelta(days=delta)).strftime('%m-%d'))
                        yearly_covered.add((e + pd.Timedelta(days=delta)).strftime('%m-%d'))
                except Exception:
                    pass
        elif rec == 'monthly':
            if ev.get('is_last_day'):
                monthly_covered.add(-1)
            elif ev.get('event_start'):
                try:
                    monthly_covered.add(pd.to_datetime(ev['event_start']).day)
                except Exception:
                    pass

    suggestions = []

    # ── Yearly pattern detection ───────────────────────────────────────────────
    df['month_day'] = df['ds'].dt.strftime('%m-%d')
    df['year']      = df['ds'].dt.year

    md_stats = df.groupby('month_day').agg(
        mean_y     = ('y', 'mean'),
        year_count = ('year', 'nunique'),
    ).reset_index()

    yearly_spikes = md_stats[
        (md_stats['mean_y'] >= threshold) &
        (md_stats['year_count'] >= 2) &
        (~md_stats['month_day'].isin(yearly_covered))
    ].copy()

    if not yearly_spikes.empty:
        def md_to_doy(md):
            """Map a month-day label to its day-of-year in the reference year."""
            try:
                return pd.to_datetime('2024-' + md).timetuple().tm_yday
            except Exception:
                return 0

        yearly_spikes['doy'] = yearly_spikes['month_day'].apply(md_to_doy)
        yearly_spikes = yearly_spikes.sort_values('doy').reset_index(drop=True)

        # Greedy cluster: group dates within 7 days of each other
        clusters = [[yearly_spikes.iloc[0].to_dict()]]
        for i in range(1, len(yearly_spikes)):
            gap = yearly_spikes.iloc[i]['doy'] - yearly_spikes.iloc[i - 1]['doy']
            if gap > 180:
                gap = 366 - gap   # year-wrap (Dec → Jan)
            if gap <= 7:
                clusters[-1].append(yearly_spikes.iloc[i].to_dict())
            else:
                clusters.append([yearly_spikes.iloc[i].to_dict()])

        for cl in clusters:
            mds       = [r['month_day'] for r in cl]
            max_mean  = max(r['mean_y']     for r in cl)
            max_years = max(int(r['year_count']) for r in cl)

            impact_pct = round((max_mean - overall_mean) / overall_mean * 100, 1)
            conf       = 'strong' if max_years >= 4 else 'moderate'
            conf_label = conf.capitalize()

            try:
                s_dt = pd.to_datetime('2024-' + mds[0])
                e_dt = pd.to_datetime('2024-' + mds[-1])
                s_str = s_dt.strftime('%b') + ' ' + str(s_dt.day)
                e_str = e_dt.strftime('%b') + ' ' + str(e_dt.day)
                suggested_name = (s_str if mds[0] == mds[-1] else s_str + '–' + e_str) + ' spike'
            except Exception:
                suggested_name = mds[0] + ' spike'

            suggestions.append({
                'recurrence':        'yearly',
                'event_start':       '2024-' + mds[0],
                'event_end':         ('2024-' + mds[-1]) if mds[-1] != mds[0] else None,
                'is_last_day':       0,
                'impact_pct':        impact_pct,
                'occurrence_count':  max_years,
                'confidence':        conf,
                'confidence_label':  conf_label,
                'confidence_detail': f'Seen in {max_years} of {years_count} year(s) in your data',
                'suggested_name':    suggested_name,
            })

    # ── Monthly pattern detection ──────────────────────────────────────────────
    df['dom']        = df['ds'].dt.day
    df['month_year'] = df['ds'].dt.to_period('M').astype(str)
    df['is_last']    = (df['ds'] == df['ds'].dt.to_period('M').dt.to_timestamp('M'))

    dom_stats = df.groupby('dom').agg(
        mean_y      = ('y', 'mean'),
        month_count = ('month_year', 'nunique'),
    ).reset_index()

    monthly_spikes = dom_stats[
        (dom_stats['mean_y'] >= threshold) &
        (dom_stats['month_count'] >= 6) &
        (~dom_stats['dom'].isin(monthly_covered))
    ]

    for _, row in monthly_spikes.iterrows():
        dom = int(row['dom'])
        mc  = int(row['month_count'])
        impact_pct = round((row['mean_y'] - overall_mean) / overall_mean * 100, 1)
        conf = 'strong' if mc >= 12 else 'moderate'
        sfx_map = {1: 'st', 2: 'nd', 3: 'rd'}
        sfx = sfx_map.get(dom % 10 if dom not in [11, 12, 13] else 0, 'th')
        try:
            sample_date = date_cls(2024, 1, min(dom, 28)).strftime('%Y-%m-%d')
        except ValueError:
            sample_date = '2024-01-15'
        suggestions.append({
            'recurrence':        'monthly',
            'event_start':       sample_date,
            'event_end':         None,
            'is_last_day':       0,
            'impact_pct':        impact_pct,
            'occurrence_count':  mc,
            'confidence':        conf,
            'confidence_label':  conf.capitalize(),
            'confidence_detail': f'Seen in {mc} months in your data',
            'suggested_name':    f'{dom}{sfx} of month spike',
        })

    # Last-day-of-month check
    if -1 not in monthly_covered:
        last_df = df[df['is_last']]
        if len(last_df) >= 6:
            last_mean = last_df['y'].mean()
            last_mc   = last_df['month_year'].nunique()
            if last_mean >= threshold:
                impact_pct = round((last_mean - overall_mean) / overall_mean * 100, 1)
                conf = 'strong' if last_mc >= 12 else 'moderate'
                suggestions.append({
                    'recurrence':        'monthly',
                    'event_start':       '2024-01-31',
                    'event_end':         None,
                    'is_last_day':       1,
                    'impact_pct':        impact_pct,
                    'occurrence_count':  int(last_mc),
                    'confidence':        conf,
                    'confidence_label':  conf.capitalize(),
                    'confidence_detail': f'Seen in {last_mc} months in your data',
                    'suggested_name':    'Last day of month spike',
                })

    # ── Weekly insights (informational only — handled by Prophet automatically) ──
    df['dow']   = df['ds'].dt.day_name()
    dow_means   = df.groupby('dow')['y'].mean()
    dow_order   = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday']
    weekly_insights = []
    for day in dow_order:
        if day in dow_means.index:
            pct = round((dow_means[day] - overall_mean) / overall_mean * 100, 1)
            if abs(pct) >= 10:
                weekly_insights.append({'day': day, 'impact_pct': pct})

    return jsonify({
        'suggestions':     suggestions,
        'weekly_insights': weekly_insights,
        'data_summary': {
            'total_days':  total_days,
            'years_count': years_count,
            'date_from':   df['ds'].min().strftime('%Y-%m-%d'),
            'date_to':     df['ds'].max().strftime('%Y-%m-%d'),
        },
    })


if __name__ == '__main__':
    debug_mode = str(pv_env('FLASK_DEBUG', '0')).strip() == '1'
    app.run(host='127.0.0.1', port=5000, debug=debug_mode)