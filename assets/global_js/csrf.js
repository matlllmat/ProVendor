// assets/global_js/csrf.js
// (1) Reads the CSRF token from <meta name="csrf-token"> and wraps fetch() to
//     attach X-CSRF-Token when the URL passes the prefix filter below.
// (2) Exposes pvLogout() — a POST-based logout used by the navbar + landing page.
//     Logout has to be POST (not a GET link) so CSRF protection actually applies.
(function () {
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (!meta) return;

    var token     = meta.content;
    var origFetch = window.fetch.bind(window);

    window.fetch = function (input, init) {
        init = init || {};

        // Skip absolute HTTP(S) URLs without the current-origin text prefix.
        // Relative and other URL forms pass through; this is a string-prefix
        // check, not a parsed URL-origin comparison.
        var url = (typeof input === 'string') ? input : (input && input.url) || '';
        if (/^https?:\/\//i.test(url) && url.indexOf(window.location.origin) !== 0) {
            return origFetch(input, init);
        }

        var headers = new Headers(init.headers || {});
        if (!headers.has('X-CSRF-Token')) {
            headers.set('X-CSRF-Token', token);
        }
        init.headers = headers;

        return origFetch(input, init);
    };

    // Logout POSTs to api/logout.php (so the CSRF token is required) and then
    // redirects to the login page. Defined here so every page that loads csrf.js
    // already has it — no per-page wiring needed.
    window.pvLogout = function () {
        // Per-product input cache (forecast dates, cost/price/stock) is scoped
        // to a login session — wipe it before redirecting to login.
        try { sessionStorage.removeItem('provendor_pi_v1'); } catch (e) {}
        var base   = (meta.dataset && meta.dataset.base) || '';
        var logout = base + '/api/logout.php';
        var login  = base + '/pages/login.view.php';
        fetch(logout, { method: 'POST' })
            .then(function () { window.location = login; })
            .catch(function () { window.location = login; });
    };
}());
