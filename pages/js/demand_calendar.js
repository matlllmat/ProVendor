// pages/js/demand_calendar.js
// Calendar view for Demand Analysis — a plain-DOM alternative to the line chart.
// Answers "how much will I sell on this day?" without reading a graph.
//
//   DemandCalendar.renderIn(container, { days, min_date, max_date, forecast_products })
//   DemandCalendar.destroy()
//
// `days` is the date-keyed map from api/get_demand_calendar.php:
//     { 'YYYY-MM-DD': { a: actual|null, p: predicted|null } }
//
// No Chart.js and no network calls of its own — it renders whatever data it is
// handed, so it works even when the forecast server is down. It owns its own
// granularity / period-cursor / step-filter state; the host page only supplies data.

var DemandCalendar = (function () {

    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June',
                  'July', 'August', 'September', 'October', 'November', 'December'];
    var MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
                        'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var DOW = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    var STEP_NAMES = ['Quietest', 'Quiet', 'Moderate', 'Busy', 'Busiest'];

    var _st = {
        el: null,
        days: {},
        minDate: null,
        maxDate: null,
        forecastProducts: 0,
        gran: 'day',        // 'day' | 'month' | 'year'
        year: null,
        month: null,        // 0-11
        activeSteps: {},    // { 1..5: true }
        hoverStep: null,    // 1..5 | null
        populatedCount: 0,
        unitSingular: 'day',
        unitPlural: 'days',
        outsideBound: false,
    };

    // ── helpers ───────────────────────────────────────────────────────────────
    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(y, m, d) { return y + '-' + pad2(m + 1) + '-' + pad2(d); }
    function todayYMD() {
        var t = new Date();
        return ymd(t.getFullYear(), t.getMonth(), t.getDate());
    }
    function daysInMonth(y, m) { return new Date(y, m + 1, 0).getDate(); }
    function fmt(n) { return Math.round(n).toLocaleString('en-US'); }
    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (ch) {
            return ch === '&' ? '&amp;'
                 : ch === '<' ? '&lt;'
                 : ch === '>' ? '&gt;'
                 : ch === '"' ? '&quot;'
                 : '&#39;';
        });
    }

    // What a single day holds. Actuals stop where the forecast window begins, so a
    // day is one or the other; actual wins in the rare case a day has both.
    function dayValue(entry) {
        if (!entry) return null;
        if (entry.a != null) return { v: entry.a, kind: 'actual' };
        if (entry.p != null) return { v: entry.p, kind: 'forecast' };
        return null;
    }

    // Sums every day inside [from, to] (inclusive, 'YYYY-MM-DD' strings).
    // Returns null when the period holds no data at all. A period spanning the
    // handover (last actual → first forecast day) totals both and is coloured by
    // whichever dominates.
    function sumRange(from, to) {
        var a = 0, p = 0, any = false;
        for (var key in _st.days) {
            if (key < from || key > to) continue;
            var val = dayValue(_st.days[key]);
            if (!val) continue;
            any = true;
            if (val.kind === 'actual') a += val.v; else p += val.v;
        }
        if (!any) return null;
        return { v: a + p, kind: p > a ? 'forecast' : 'actual' };
    }

    // Assigns steps 1..5 from each cell's DISPLAYED (rounded) value against
    // [lo, hi] across all populated cells currently on screen (both hues together).
    function computeScale(values) {
        var lo = null, hi = null, count = 0;
        var hasActual = false, hasForecast = false;

        values.forEach(function (val) {
            if (!val) return;
            var disp = Math.round(val.v);
            val.disp = disp;
            count++;
            if (lo === null || disp < lo) lo = disp;
            if (hi === null || disp > hi) hi = disp;
            if (val.kind === 'actual') hasActual = true;
            else hasForecast = true;
        });

        var stats = [];
        for (var s = 1; s <= 5; s++) {
            stats.push({ step: s, name: STEP_NAMES[s - 1], count: 0, min: null, max: null });
        }

        if (count === 0) {
            return { count: 0, lo: 0, hi: 0, allEqual: false, mode: 'none', stats: stats };
        }

        var allEqual = (hi === lo);
        values.forEach(function (val) {
            if (!val) return;
            var step = allEqual
                ? 3
                : Math.min(4, Math.floor((val.disp - lo) / (hi - lo) * 5)) + 1;
            val.step = step;
            var st = stats[step - 1];
            st.count++;
            if (st.min === null || val.disp < st.min) st.min = val.disp;
            if (st.max === null || val.disp > st.max) st.max = val.disp;
        });

        var mode = (hasActual && hasForecast) ? 'mixed' : (hasActual ? 'actual' : 'forecast');
        return { count: count, lo: lo, hi: hi, allEqual: allEqual, mode: mode, stats: stats };
    }

    // `date` (optional) keys the hover breakdown; `hasEvent` draws the marker dot.
    function cellHTML(label, val, extraClass, title, date, hasEvent) {
        var lbl = (label !== null) ? '<span class="dc-label">' + esc(label) + '</span>' : '';
        if (!val) {
            return '<div class="dc-cell is-empty' + extraClass + '">' + lbl + '</div>';
        }
        var dot = hasEvent ? '<span class="dc-eventdot" aria-hidden="true"></span>' : '';
        // Days with a breakdown use the rich hover panel instead of a native title,
        // so the two don't stack on top of each other.
        var attrs = date
            ? ' data-date="' + esc(date) + '"'
            : ' title="' + esc(title) + '"';
        return '<div class="dc-cell is-' + val.kind + ' cal-step-' + val.step +
               (hasEvent ? ' has-event' : '') + extraClass + '" data-step="' + val.step + '"' + attrs + '>' +
               dot + lbl + '<span class="dc-val">' + esc(fmt(val.disp)) + '</span></div>';
    }

    // Events active on a date (or anywhere in a range), summed. [[name, value], ...]
    function eventsIn(from, to) {
        var acc = {}, any = false;
        for (var key in _st.days) {
            if (key < from || key > to) continue;
            var c = _st.days[key].c;
            if (!c || !c.ev || !c.ev.length) continue;
            c.ev.forEach(function (pair) { acc[pair[0]] = (acc[pair[0]] || 0) + pair[1]; any = true; });
        }
        if (!any) return [];
        return Object.keys(acc).map(function (n) { return [n, acc[n]]; });
    }

    // ── grids ────────────────────────────────────────────────────────────────
    function dayGrid() {
        var y = _st.year, m = _st.month;
        var total = daysInMonth(y, m);
        var lead  = new Date(y, m, 1).getDay();
        var today = todayYMD();

        var vals = [], d;
        for (d = 1; d <= total; d++) {
            vals.push(dayValue(_st.days[ymd(y, m, d)]));
        }
        var scale = computeScale(vals);

        var html = '<div class="dc-grid dc-grid-day">';
        DOW.forEach(function (n) { html += '<div class="dc-dow">' + n + '</div>'; });
        for (var i = 0; i < lead; i++) html += '<div class="dc-cell is-blank"></div>';

        for (d = 1; d <= total; d++) {
            var v    = vals[d - 1];
            var date = ymd(y, m, d);
            var cls  = (date === today ? ' is-today' : '');
            var tip  = v
                ? MONTHS_SHORT[m] + ' ' + d + ', ' + y + ' — ' + fmt(v.disp) + ' units (' +
                  (v.kind === 'actual' ? 'actual sales' : 'forecast') + ')'
                : MONTHS_SHORT[m] + ' ' + d + ', ' + y + ' — no data';
            var entry    = _st.days[date];
            var hasEvent = !!(entry && entry.c && entry.c.ev && entry.c.ev.length);
            html += cellHTML(d, v, cls, tip, v ? date : null, hasEvent);
        }
        return { html: html + '</div>', scale: scale };
    }

    function monthGrid() {
        var y = _st.year;
        var cells = [], m;
        for (m = 0; m < 12; m++) {
            cells.push(sumRange(ymd(y, m, 1), ymd(y, m, daysInMonth(y, m))));
        }
        var scale = computeScale(cells);

        var html = '<div class="dc-grid dc-grid-month">';
        for (m = 0; m < 12; m++) {
            var v   = cells[m];
            var evs = eventsIn(ymd(y, m, 1), ymd(y, m, daysInMonth(y, m)));
            var tip = MONTHS[m] + ' ' + y + (v ? ' — ' + fmt(v.disp) + ' units total' : ' — no data');
            if (evs.length) tip += ' · events: ' + evs.map(function (e) { return e[0]; }).join(', ');
            html += cellHTML(MONTHS_SHORT[m], v, '', tip, null, evs.length > 0);
        }
        return { html: html + '</div>', scale: scale };
    }

    function yearGrid() {
        var y0 = parseInt(_st.minDate.slice(0, 4), 10);
        var y1 = parseInt(_st.maxDate.slice(0, 4), 10);
        var cells = [], vals = [], y;
        for (y = y0; y <= y1; y++) {
            var val = sumRange(y + '-01-01', y + '-12-31');
            cells.push({ y: y, val: val });
            vals.push(val);
        }
        var scale = computeScale(vals);

        var html = '<div class="dc-grid dc-grid-year">';
        cells.forEach(function (c) {
            var tip = c.y + (c.val ? ' — ' + fmt(c.val.disp) + ' units total' : ' — no data');
            html += cellHTML(c.y, c.val, '', tip);
        });
        return { html: html + '</div>', scale: scale };
    }

    // ── chrome ───────────────────────────────────────────────────────────────
    function periodLabel() {
        if (_st.gran === 'day')   return MONTHS[_st.month] + ' ' + _st.year;
        if (_st.gran === 'month') return String(_st.year);
        return _st.minDate.slice(0, 4) + ' – ' + _st.maxDate.slice(0, 4);
    }

    function pill(group, value, active, label) {
        return '<button type="button" class="dc-pill' + (active ? ' is-on' : '') +
               '" data-' + group + '="' + value + '">' + label + '</button>';
    }

    function toolbarHTML() {
        var navOff = _st.gran === 'year';   // the year view already shows every year
        return '<div class="dc-toolbar">' +
                 '<div class="dc-pillgroup">' +
                   pill('gran', 'day',   _st.gran === 'day',   'Day') +
                   pill('gran', 'month', _st.gran === 'month', 'Month') +
                   pill('gran', 'year',  _st.gran === 'year',  'Year') +
                 '</div>' +
                 '<div class="dc-nav">' +
                   '<button type="button" class="dc-nav-btn" data-step="-1"' +
                     (navOff ? ' disabled' : '') + ' aria-label="Previous">&lsaquo;</button>' +
                   '<span class="dc-period">' + esc(periodLabel()) + '</span>' +
                   '<button type="button" class="dc-nav-btn" data-step="1"' +
                     (navOff ? ' disabled' : '') + ' aria-label="Next">&rsaquo;</button>' +
                 '</div>' +
               '</div>';
    }

    function swatchSplitHTML(mode, step) {
        if (mode === 'mixed') {
            return '<span class="dc-ramp-half cal-swatch is-actual cal-step-' + step + '"></span>' +
                   '<span class="dc-ramp-half cal-swatch is-forecast cal-step-' + step + '"></span>';
        }
        return '';
    }

    function legendCardHTML(scale) {
        var unitSing  = _st.unitSingular;
        var unitPlur  = _st.unitPlural;
        var scopeDesc = _st.gran === 'year' ? 'these years' : periodLabel();
        var emptyMsg  = _st.gran === 'day'   ? 'none this month'
                      : _st.gran === 'month' ? 'none this year'
                      : 'none in these years';
        var kindLabel = scale.mode === 'mixed'    ? 'actual + forecast'
                      : scale.mode === 'actual'   ? 'actual sales'
                      : 'forecast';
        var rangeUnit = (_st.gran === 'day') ? 'units' : 'units total';

        var rowsHTML = scale.stats.map(function (st) {
            var swCls = scale.mode === 'mixed'
                ? 'dc-tip-swatch'
                : 'dc-tip-swatch cal-swatch is-' + scale.mode + ' cal-step-' + st.step;
            var rightText = emptyMsg;
            if (st.count > 0) {
                var valPart = (st.min === st.max)
                    ? fmt(st.min)
                    : fmt(st.min) + ' – ' + fmt(st.max);
                rightText = valPart + ' · ' + st.count + ' ' + (st.count === 1 ? unitSing : unitPlur);
            }
            return '<div class="dc-tip-row' + (st.count === 0 ? ' is-zero' : '') + '" data-step="' + st.step + '">' +
                     '<span class="dc-tip-step-label">' +
                       '<span class="' + swCls + '" aria-hidden="true">' + swatchSplitHTML(scale.mode, st.step) + '</span>' +
                       esc(st.name) +
                     '</span>' +
                     '<span>' + esc(rightText) + '</span>' +
                   '</div>';
        }).join('');

        var tailSentence = scale.allEqual
            ? 'All days have the same value, so there is nothing to filter.'
            : 'Click a shade to filter the calendar.';

        return '<div class="dc-tip dc-legend-tip" role="region" aria-label="How shades work">' +
                 '<div class="dc-tip-head">How shades work <span class="dc-tip-kind">' + esc(kindLabel) + '</span></div>' +
                 '<p class="dc-legend-tip-desc">' +
                   esc('Each ' + unitSing + ' is compared with the quietest and busiest ' + unitSing + ' in ' + scopeDesc + '. Darker means busier. ' + tailSentence) +
                 '</p>' +
                 '<div class="dc-tip-rows">' + rowsHTML + '</div>' +
                 '<div class="dc-tip-total"><span>Range</span><span>' + esc(fmt(scale.lo) + ' – ' + fmt(scale.hi) + ' ' + rangeUnit) + '</span></div>' +
               '</div>';
    }

    function legendHTML(scale) {
        if (!scale || scale.count === 0) return '';

        var chips = '';
        if (scale.mode === 'actual' || scale.mode === 'mixed') {
            chips += '<span class="dc-legend-item"><span class="dc-swatch is-actual"></span> Actual sales</span>';
        }
        if (scale.mode === 'forecast' || scale.mode === 'mixed') {
            chips += '<span class="dc-legend-item"><span class="dc-swatch is-forecast"></span> Forecast</span>';
        }

        var swatches = '';
        for (var s = 1; s <= 5; s++) {
            var btnCls = 'dc-ramp-btn' + (scale.mode === 'mixed' ? '' : ' cal-swatch is-' + scale.mode + ' cal-step-' + s);
            var disAttr = scale.allEqual ? ' disabled aria-disabled="true"' : '';
            swatches += '<button type="button" class="' + btnCls + '" data-filter-step="' + s + '"' +
                        ' aria-pressed="false" aria-label="' + esc('Filter: ' + STEP_NAMES[s - 1]) + '"' + disAttr + '>' +
                        swatchSplitHTML(scale.mode, s) +
                        '</button>';
        }

        return '<div class="dc-legend">' +
                 '<div class="dc-legend-chips">' + chips + '</div>' +
                 '<div class="dc-legend-right">' +
                   '<span class="dc-filter-meta" hidden>' +
                     '<span class="dc-filter-status"></span>' +
                     '<button type="button" class="dc-filter-clear">Clear filter</button>' +
                   '</span>' +
                   '<div class="dc-ramp-wrap">' +
                     '<span class="dc-ramp-bound">' + esc(fmt(scale.lo)) + '</span>' +
                     '<span class="dc-ramp-swatches">' + swatches + '</span>' +
                     '<span class="dc-ramp-bound">' + esc(fmt(scale.hi)) + '</span>' +
                     '<button type="button" class="dc-info-btn" aria-label="How shades work" aria-expanded="false">&#9432;</button>' +
                     legendCardHTML(scale) +
                   '</div>' +
                 '</div>' +
               '</div>';
    }

    // Aggregate forecast is a sum across products, so name the count rather than
    // letting a partly-covered day read as a real dip.
    function captionHTML() {
        if (_st.forecastProducts > 1) {
            return '<p class="dc-caption">Forecast figures are summed across ' +
                   _st.forecastProducts + ' forecast products.</p>';
        }
        return '';
    }

    // ── "Why this number" hover panel ────────────────────────────────────────
    // Prophet builds each forecast day as trend + weekly + yearly + Σ events, and
    // that decomposition is saved per day — this surfaces it, so a spike on the
    // calendar can be traced to the event that caused it.
    function signed(n) {
        var r = Math.round(n);
        return (r > 0 ? '+' : r < 0 ? '−' : '') + fmt(Math.abs(r));
    }

    function tipHTML(date) {
        var entry = _st.days[date];
        if (!entry) return '';
        var val = dayValue(entry);
        if (!val) return '';

        var dt   = new Date(date + 'T00:00:00');
        var head = MONTHS_SHORT[dt.getMonth()] + ' ' + dt.getDate() + ', ' + dt.getFullYear();
        var kind = (val.kind === 'actual' ? 'actual sales' : 'forecast');
        var html = '<div class="dc-tip-head">' + esc(head) + ' &middot; <strong>' + esc(fmt(val.v)) +
                   '</strong> units <span class="dc-tip-kind">' + esc(kind) + '</span></div>';

        var c = entry.c;
        // Actuals have no model breakdown, and a decomposition is only shown when it
        // actually accounts for the day's total (see getDemandCalendarData).
        var canExplain = (val.kind === 'forecast') && c &&
                         Math.abs(c.bt - val.v) <= Math.max(1, val.v * 0.02);

        if (canExplain) {
            html += '<div class="dc-tip-rows">' +
                      row('Baseline trend', c.t) +
                      row('Day of week',    c.w) +
                      row('Season',         c.y);
            (c.ev || []).forEach(function (e) { html += row(e[0], e[1], true); });
            html += '</div><div class="dc-tip-total"><span>Predicted</span><span>' +
                    esc(fmt(val.v)) + ' units</span></div>';
        } else if (c && c.ev && c.ev.length) {
            // No usable decomposition, but the active events are still worth naming.
            html += '<div class="dc-tip-rows">';
            c.ev.forEach(function (e) { html += row(e[0], e[1], true); });
            html += '</div>';
        }
        return html;

        function row(label, value, isEvent) {
            return '<div class="dc-tip-row' + (isEvent ? ' is-event' : '') + '">' +
                     '<span>' + esc(label) + '</span><span>' + esc(signed(value)) + '</span>' +
                   '</div>';
        }
    }

    function hideTip() {
        var tip = _st.el && _st.el.querySelector('.dc-tip.dc-day-tip');
        if (tip) tip.classList.remove('is-on');
    }

    function wireTips() {
        var tip = document.createElement('div');
        tip.className = 'dc-tip dc-day-tip';
        _st.el.appendChild(tip);

        _st.el.querySelectorAll('.dc-cell[data-date]').forEach(function (cell) {
            cell.addEventListener('mouseenter', function () {
                var html = tipHTML(cell.dataset.date);
                if (!html) return;
                tip.innerHTML = html;
                tip.classList.add('is-on');

                // Anchor above the cell, clamped inside the calendar so edge cells
                // don't push the panel off-screen.
                var host = _st.el.getBoundingClientRect();
                var box  = cell.getBoundingClientRect();
                var left = box.left - host.left + box.width / 2 - tip.offsetWidth / 2;
                left = Math.max(4, Math.min(left, host.width - tip.offsetWidth - 4));
                var top  = box.top - host.top - tip.offsetHeight - 8;
                if (top < 0) top = box.bottom - host.top + 8;   // flip below near the top
                tip.style.left = left + 'px';
                tip.style.top  = top + 'px';
            });
            cell.addEventListener('mouseleave', hideTip);
        });
    }

    // ── Legend filter + hover preview (in-place DOM updates) ─────────────────
    function clearFilterState() {
        _st.activeSteps = {};
        _st.hoverStep   = null;
    }

    function applyFilterState() {
        if (!_st.el) return;
        var hasActive = Object.keys(_st.activeSteps).length > 0;
        var preview   = (!hasActive && _st.hoverStep !== null) ? _st.hoverStep : null;

        var shown = 0;
        _st.el.querySelectorAll('.dc-cell[data-step]').forEach(function (cell) {
            var s = parseInt(cell.dataset.step, 10);
            var dim = hasActive ? !_st.activeSteps[s] : (preview !== null ? s !== preview : false);
            cell.classList.toggle('is-dimmed', dim);
            if (!dim) shown++;
        });

        _st.el.querySelectorAll('.dc-ramp-btn[data-filter-step]').forEach(function (btn) {
            var s  = parseInt(btn.dataset.filterStep, 10);
            var on = !!_st.activeSteps[s];
            btn.classList.toggle('is-selected', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });

        _st.el.querySelectorAll('.dc-legend-tip .dc-tip-row[data-step]').forEach(function (row) {
            var s = parseInt(row.dataset.step, 10);
            row.classList.toggle('is-event', _st.hoverStep === s);
        });

        var meta   = _st.el.querySelector('.dc-filter-meta');
        var status = _st.el.querySelector('.dc-filter-status');
        if (meta && status) {
            if (hasActive) {
                var unit = _st.populatedCount === 1 ? _st.unitSingular : _st.unitPlural;
                status.textContent = 'Showing ' + shown + ' of ' + _st.populatedCount + ' ' + unit;
                meta.hidden = false;
            } else {
                status.textContent = '';
                meta.hidden = true;
            }
        }
    }

    function wireLegend() {
        if (!_st.el) return;
        var rampWrap = _st.el.querySelector('.dc-ramp-wrap');
        var infoBtn  = _st.el.querySelector('.dc-info-btn');
        var clearBtn = _st.el.querySelector('.dc-filter-clear');

        _st.el.querySelectorAll('.dc-ramp-btn[data-filter-step]').forEach(function (btn) {
            var step = parseInt(btn.dataset.filterStep, 10);
            btn.addEventListener('mouseenter', function () {
                _st.hoverStep = step;
                applyFilterState();
            });
            btn.addEventListener('mouseleave', function () {
                if (_st.hoverStep === step) _st.hoverStep = null;
                applyFilterState();
            });
            btn.addEventListener('focus', function () {
                if (btn.matches && btn.matches(':focus-visible')) {
                    _st.hoverStep = step;
                    applyFilterState();
                }
            });
            btn.addEventListener('blur', function () {
                if (_st.hoverStep === step) {
                    _st.hoverStep = null;
                    applyFilterState();
                }
            });
            btn.addEventListener('click', function () {
                if (btn.disabled) return;
                if (_st.activeSteps[step]) delete _st.activeSteps[step];
                else _st.activeSteps[step] = true;
                applyFilterState();
            });
        });

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                clearFilterState();
                applyFilterState();
            });
        }

        if (rampWrap) {
            rampWrap.addEventListener('focusin', function (e) {
                var visible = !!(e.target && e.target.matches && e.target.matches(':focus-visible'));
                rampWrap.classList.toggle('is-focus-open', visible);
            });
            rampWrap.addEventListener('focusout', function () {
                setTimeout(function () {
                    var active = document.activeElement;
                    var inside = active && rampWrap.contains(active) && active.matches && active.matches(':focus-visible');
                    if (!inside) rampWrap.classList.remove('is-focus-open');
                }, 0);
            });

            // Touch: tapping ⓘ or non-swatch ramp areas opens/toggles the card.
            rampWrap.addEventListener('click', function (e) {
                if (e.target.closest('.dc-ramp-btn')) return;
                if (e.target.closest('.dc-info-btn') || (window.matchMedia && window.matchMedia('(hover: none)').matches)) {
                    var next = !rampWrap.classList.contains('is-touch-open');
                    rampWrap.classList.toggle('is-touch-open', next);
                    if (infoBtn) infoBtn.setAttribute('aria-expanded', next ? 'true' : 'false');
                }
            });
        }

        if (!_st.outsideBound) {
            _st.outsideBound = true;
            document.addEventListener('click', function (e) {
                var wrap = _st.el && _st.el.querySelector('.dc-ramp-wrap.is-touch-open');
                if (wrap && !wrap.contains(e.target)) {
                    wrap.classList.remove('is-touch-open');
                    var btn = wrap.querySelector('.dc-info-btn');
                    if (btn) btn.setAttribute('aria-expanded', 'false');
                }
            });
            document.addEventListener('keydown', function (e) {
                if (e.key !== 'Escape' || !_st.el) return;
                var wrap = _st.el.querySelector('.dc-ramp-wrap');
                if (wrap) {
                    wrap.classList.remove('is-touch-open', 'is-focus-open');
                    var btn = wrap.querySelector('.dc-info-btn');
                    if (btn) btn.setAttribute('aria-expanded', 'false');
                }
            });
        }

        applyFilterState();
    }

    function render() {
        if (!_st.el) return;
        if (!_st.minDate) {
            clearFilterState();
            _st.el.innerHTML = '<div class="dc-empty">No demand data to show yet.</div>';
            return;
        }
        _st.unitSingular = _st.gran === 'day' ? 'day' : (_st.gran === 'month' ? 'month' : 'year');
        _st.unitPlural   = _st.unitSingular + 's';

        var res = _st.gran === 'day'   ? dayGrid()
                : _st.gran === 'month' ? monthGrid()
                : yearGrid();
        _st.populatedCount = res.scale.count;

        _st.el.innerHTML = toolbarHTML() + legendHTML(res.scale) + res.html + captionHTML();
        wire();
        wireTips();
        wireLegend();
    }

    // Keeps the cursor inside the data range so navigation can't wander off into
    // empty months forever.
    function clampCursor() {
        var minY = parseInt(_st.minDate.slice(0, 4), 10);
        var minM = parseInt(_st.minDate.slice(5, 7), 10) - 1;
        var maxY = parseInt(_st.maxDate.slice(0, 4), 10);
        var maxM = parseInt(_st.maxDate.slice(5, 7), 10) - 1;

        if (_st.gran === 'month') {
            _st.year = Math.min(maxY, Math.max(minY, _st.year));
            return;
        }
        var cur = Math.min(maxY * 12 + maxM, Math.max(minY * 12 + minM, _st.year * 12 + _st.month));
        _st.year  = Math.floor(cur / 12);
        _st.month = cur % 12;
    }

    function wire() {
        _st.el.querySelectorAll('[data-gran]').forEach(function (b) {
            b.addEventListener('click', function () {
                _st.gran = b.dataset.gran;
                clearFilterState();
                clampCursor();
                render();
            });
        });
        _st.el.querySelectorAll('[data-step]').forEach(function (b) {
            b.addEventListener('click', function () {
                var step = parseInt(b.dataset.step, 10);
                if (_st.gran === 'month') {
                    _st.year += step;
                } else {
                    _st.month += step;
                    if (_st.month > 11) { _st.month = 0;  _st.year++; }
                    if (_st.month < 0)  { _st.month = 11; _st.year--; }
                }
                clearFilterState();
                clampCursor();
                render();
            });
        });
    }

    // ── public ───────────────────────────────────────────────────────────────
    // First render opens on the month containing today when that falls inside the
    // data range, otherwise the nearest month with data — so the owner lands on "now".
    //
    // A RE-render (switching product/category) keeps the granularity and month the
    // owner was already looking at, so swapping products doesn't also yank them
    // back to today in Day view. The cursor is re-clamped in case the new
    // scope covers a different range.
    function renderIn(container, data) {
        var isRerender = (_st.el === container && _st.minDate !== null);

        _st.el               = container;
        _st.days             = (data && data.days)              || {};
        _st.minDate          = (data && data.min_date)          || null;
        _st.maxDate          = (data && data.max_date)          || null;
        _st.forecastProducts = (data && data.forecast_products) || 0;

        clearFilterState();

        if (_st.minDate) {
            if (!isRerender) {
                var t = new Date();
                _st.year  = t.getFullYear();
                _st.month = t.getMonth();
            }
            clampCursor();
        }
        render();
        setLoading(false);
    }

    // Dims the calendar in place while new data is fetched. Deliberately does NOT
    // touch the DOM: replacing the grid with a spinner collapses the card and then
    // expands it again, which reads as a jarring blink when switching products.
    function setLoading(on) {
        if (_st.el) _st.el.classList.toggle('is-loading', !!on);
    }

    function destroy() {
        clearFilterState();
        if (_st.el) _st.el.innerHTML = '';
        _st.el = null;
    }

    return { renderIn: renderIn, destroy: destroy, setLoading: setLoading };
}());
