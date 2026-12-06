<?php
// includes/navbar.php
// Shared top navigation bar for all post-data pages.
// Requires BASE_URL constant (set by each page's logic file).

// Auto-detect which nav link is active based on the current file name.
$_navFile = basename($_SERVER['PHP_SELF']);

// Returns the CSS classes for an active vs. inactive nav link.
// "event" intentionally matches both events.view.php and event_detail.view.php.
$_navClass = function(string $keyword) use ($_navFile): string {
    return str_contains($_navFile, $keyword)
        ? 'text-sm text-[#261F0E] font-semibold border-b-2 border-[#261F0E] pb-0.5'
        : 'text-sm text-[#261F0E] opacity-50 hover:opacity-100 transition-opacity';
};
?>
<!-- ════════════════════════════════════════════
     TOP NAVBAR  (includes/navbar.php)
════════════════════════════════════════════ -->
<header class="sticky top-0 z-50 border-b border-[#D2C8AE]" style="background:rgba(240,232,208,0.92);backdrop-filter:blur(10px);">
    <div class="max-w-5xl mx-auto px-4 sm:px-6 min-h-16 py-2.5 sm:py-0 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">

        <!-- Logo -->
        <div class="flex items-center gap-3">
            <div class="w-8 h-8 rounded-lg bg-[#261F0E] flex items-center justify-center">
                <span class="text-[#F0E8D0] text-xs font-semibold tracking-widest">PV</span>
            </div>
            <span class="text-[#261F0E] font-semibold">ProVendor</span>
        </div>

        <!-- Nav links + logout -->
        <div class="flex items-center gap-3.5 sm:gap-6 flex-wrap">

            <nav class="flex items-center gap-3.5 sm:gap-6">
                <a href="<?php echo BASE_URL; ?>/pages/dashboard.view.php"
                   class="<?php echo $_navClass('dashboard'); ?>">Dashboard</a>
                <a href="<?php echo BASE_URL; ?>/pages/forecast.view.php"
                   class="<?php echo $_navClass('forecast'); ?>">Forecast</a>
                <a href="<?php echo BASE_URL; ?>/pages/events.view.php"
                   class="<?php echo $_navClass('event'); ?>">Events</a>
                <a href="<?php echo BASE_URL; ?>/pages/import.view.php"
                   class="<?php echo $_navClass('import'); ?>">Settings</a>
            </nav>

            <!-- Logout -->
            <button type="button"
                    onclick="showConfirm({
                        title:        'Log out?',
                        message:      'You will be returned to the login page.',
                        confirmText:  'Log out',
                        confirmStyle: 'danger',
                        onConfirm:    function(){ pvLogout(); }
                    })"
                    class="text-sm text-[#261F0E] border border-[#D2C8AE] rounded-lg px-3 py-1.5 hover:bg-[#D2C8AE] transition-colors"
                    style="white-space:nowrap; opacity:0.75">
                Log out
            </button>

        </div>
    </div>
</header>

<?php
// Background catalogue-forecast progress. Lives with the navbar so it shows on
// every signed-in page — the forecast keeps running while the owner browses.
require_once __DIR__ . '/forecast_progress.php';

// 5-minute refresh for a linked Google Sheet. Also here so it runs wherever the
// owner is; emits nothing when no sheet is linked.
require_once __DIR__ . '/sheets_autosync.php';
?>
