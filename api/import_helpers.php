<?php
// api/import_helpers.php
// Shared parsing, normalization, and field limits for file imports, linked sheets,
// and uploaded backtests.
// Kept in one place so preflight and import always agree on what a "valid date" is —
// otherwise preflight could green-light rows that import then silently drops.

require_once __DIR__ . '/../config/env.php';

// Checked in the browser before upload and again by detect.php.
const MAX_IMPORT_BYTES = 10 * 1024 * 1024;
const IMPORT_FILE_TOO_LARGE_MESSAGE = 'File exceeds the 10 MB limit. Please upload a smaller file with no more than 200,000 data rows.';
// The application caps raw data rows before the in-memory preview step.
const MAX_IMPORT_ROWS = 200000;
const TOO_MANY_ROWS_MESSAGE = 'This file has more than 200,000 rows, which is more than ProVendor can check at once. Please upload a shorter period.';
const XLSX_CONVERT_TIMEOUT_SECONDS = 60;
const XLSX_UNAVAILABLE_MESSAGE = 'Excel import is not available on this server. Please upload a CSV file.';

/**
 * Resolve the Python binary for XLSX-to-CSV conversion.
 */
function resolveXlsxPythonBinary(string $osFamily = PHP_OS_FAMILY): ?string
{
    $configured = trim((string) pv_env('PYTHON_BIN', ''));
    $candidates = [];
    if ($configured !== '') {
        $candidates[] = $configured;
    }
    if ($osFamily === 'Windows') {
        $candidates[] = __DIR__ . '/../python/.venv/Scripts/python.exe';
    } else {
        $candidates[] = __DIR__ . '/../python/.venv/bin/python';
    }

    foreach ($candidates as $candidate) {
        if (!is_file($candidate)) {
            continue;
        }
        if ($osFamily !== 'Windows' && !is_executable($candidate)) {
            continue;
        }
        return $candidate;
    }
    return null;
}

/**
 * Build the XLSX-to-CSV command string with every argument shell-escaped.
 */
function buildXlsxConvertCommand(
    string $osFamily,
    string $python,
    string $script,
    string $source,
    string $target,
    int $timeoutSeconds = XLSX_CONVERT_TIMEOUT_SECONDS
): string {
    $base = escapeshellarg($python) . ' '
          . escapeshellarg($script) . ' '
          . escapeshellarg($source) . ' '
          . escapeshellarg($target);

    if ($osFamily !== 'Windows') {
        return 'timeout ' . (int) $timeoutSeconds . ' ' . $base . ' 2>&1';
    }
    return $base . ' 2>&1';
}

// Turns an uploaded .xlsx into the CSV the import steps read. Returns the
// converter's result: ['sheet', 'sheets', 'header_row'] or ['error'].
function convertWorkbookToCsv(string $source, string $target): array
{
    $cleanupOnFailure = static function () use ($source, $target): void {
        if (is_file($source)) @unlink($source);
        if (is_file($target)) @unlink($target);
    };

    if (!is_file($source)) {
        $cleanupOnFailure();
        return ['error' => 'Uploaded Excel file could not be found.'];
    }
    $size = filesize($source);
    if ($size === false || $size > MAX_IMPORT_BYTES) {
        $cleanupOnFailure();
        return ['error' => IMPORT_FILE_TOO_LARGE_MESSAGE];
    }

    $python = resolveXlsxPythonBinary(PHP_OS_FAMILY);
    if ($python === null) {
        error_log('ProVendor XLSX import unavailable: Python binary not found (checked PYTHON_BIN and python/.venv).');
        $cleanupOnFailure();
        return ['error' => XLSX_UNAVAILABLE_MESSAGE];
    }

    $script = realpath(__DIR__ . '/../python/xlsx_to_csv.py');
    if ($script === false) {
        error_log('ProVendor XLSX import unavailable: python/xlsx_to_csv.py is missing.');
        $cleanupOnFailure();
        return ['error' => XLSX_UNAVAILABLE_MESSAGE];
    }

    $command = buildXlsxConvertCommand(PHP_OS_FAMILY, $python, $script, $source, $target, XLSX_CONVERT_TIMEOUT_SECONDS);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($proc)) {
        error_log('ProVendor XLSX import failed: proc_open() could not start converter.');
        $cleanupOnFailure();
        return ['error' => XLSX_UNAVAILABLE_MESSAGE];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout   = '';
    $stderr   = '';
    $deadline = microtime(true) + XLSX_CONVERT_TIMEOUT_SECONDS;
    $timedOut = false;

    while (true) {
        $status = proc_get_status($proc);
        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);

        if (!$status['running']) {
            break;
        }
        if (microtime(true) >= $deadline) {
            $timedOut = true;
            @proc_terminate($proc);
            break;
        }
        usleep(50000);
    }

    $stdout .= stream_get_contents($pipes[1]);
    $stderr .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    if ($timedOut || (PHP_OS_FAMILY !== 'Windows' && $exitCode === 124)) {
        error_log('ProVendor XLSX import timed out after ' . XLSX_CONVERT_TIMEOUT_SECONDS . 's.');
        $cleanupOnFailure();
        return ['error' => 'Excel import timed out. Please try a smaller file or upload a CSV file.'];
    }

    $combined = trim($stdout . "\n" . $stderr);
    $result   = json_decode(trim($stdout), true);
    if (!is_array($result)) {
        if (str_contains($combined, 'ModuleNotFoundError') || str_contains($combined, 'ImportError')) {
            error_log('ProVendor XLSX import missing Python dependency: ' . $combined);
            $cleanupOnFailure();
            return ['error' => XLSX_UNAVAILABLE_MESSAGE];
        }
        error_log('ProVendor XLSX import failed (exit ' . $exitCode . '): ' . $combined);
        $cleanupOnFailure();
        return ['error' => 'This file could not be read as an Excel workbook.'];
    }

    if (isset($result['error'])) {
        $cleanupOnFailure();
        return $result;
    }

    if (is_file($source)) {
        @unlink($source);
    }
    return $result;
}

// Formats the owner can pick when the system isn't sure. Mirrors the wizard's
// Date Format dropdown.
const DATE_FORMAT_CHOICES = [
    'Y-m-d' => 'YYYY-MM-DD',
    'd/m/Y' => 'DD/MM/YYYY',
    'm/d/Y' => 'MM/DD/YYYY',
    'd-m-Y' => 'DD-MM-YYYY',
    'm-d-Y' => 'MM-DD-YYYY',
    'Y/m/d' => 'YYYY/MM/DD',
    'j/n/y' => 'D/M/YY',
    'n/j/y' => 'M/D/YY',
];

// Column of written-out dates such as "March 15, 2024".
const DATE_FORMAT_NAMED = 'named';

// Works out a date column's format from ALL of its values, so a pass here means
// the whole file agrees. Returns:
//   ['format' => a DATE_FORMAT_CHOICES key | DATE_FORMAT_NAMED | null, 'ambiguous' => bool]
// The system is sure only when 'format' is set and 'ambiguous' is false. Otherwise
// the owner has to choose: no value has a day above 12, the values disagree, or
// the format isn't recognized.
function sniffDateFormat(array $values): array
{
    $clean = [];
    foreach ($values as $v) {
        $v = trim((string) $v);
        if ($v !== '') $clean[] = $v;
    }
    if (empty($clean)) return ['format' => null, 'ambiguous' => false];

    // Year first, with or without a time after the day.
    $yearFirst = '#^(\d{4})([-/])(\d{1,2})\2(\d{1,2})(?:[ T].*)?$#';
    if (preg_match($yearFirst, $clean[0], $m)) {
        $sep        = $m[2];
        $consistent = count(preg_grep($yearFirst, $clean)) === count($clean);
        return ['format' => "Y{$sep}m{$sep}d", 'ambiguous' => !$consistent];
    }

    // DD/MM/YYYY or MM/DD/YYYY (and dash variants). A slot above 12 can only be the day.
    if (preg_match('#^\d{1,2}([-/])\d{1,2}\1\d{4}$#', $clean[0], $m)) {
        $sep         = $m[1];
        $sawFirstGt  = false;
        $sawSecondGt = false;
        $consistent  = true;

        foreach ($clean as $v) {
            if (!preg_match('#^(\d{1,2})[-/](\d{1,2})[-/]\d{4}$#', $v, $mm)) {
                $consistent = false;
                continue;
            }
            if ((int) $mm[1] > 12)     $sawFirstGt  = true;
            elseif ((int) $mm[2] > 12) $sawSecondGt = true;
        }

        return [
            'format'    => ($sawSecondGt && !$sawFirstGt) ? "m{$sep}d{$sep}Y" : "d{$sep}m{$sep}Y",
            'ambiguous' => !$consistent || $sawFirstGt === $sawSecondGt,
        ];
    }

    // Written-out months with a full year can only be read one way.
    foreach ($clean as $v) {
        if (!preg_match('/[A-Za-z]/', $v) || !preg_match('/\b\d{4}\b/', $v) || recoverUnambiguousDate($v) === null) {
            return ['format' => null, 'ambiguous' => false];
        }
    }
    return ['format' => DATE_FORMAT_NAMED, 'ambiguous' => false];
}

// The sniff result for every column, so the wizard knows the answer for whichever
// column the owner assigns to Date. $rows are lists aligned with $headers.
function sniffColumnDateFormats(array $headers, array $rows): array
{
    $formats = [];
    foreach ($headers as $i => $header) {
        $formats[$header] = sniffDateFormat(array_column($rows, $i));
    }
    return $formats;
}

// True when $raw is valid under $format, with no recovery.
function dateFitsFormat(string $raw, string $format): bool
{
    $dt = DateTime::createFromFormat('!' . $format, $raw);
    if (!$dt) return false;

    $errors = DateTime::getLastErrors();
    return (!$errors || ($errors['warning_count'] == 0 && $errors['error_count'] == 0))
        && (int) $dt->format('Y') > 1000;   // a 2-digit year read by 'Y' would be year 0024
}

// Checks the owner's chosen format against the column. Returns null when it makes
// sense, or a message when another format fits strictly more of the dates. Choices
// the data can't separate are allowed, and the best-fitting format is never
// refused, so a messy file always has a way forward.
function dateFormatProblem(array $values, string $chosen): ?string
{
    $fits = array_fill_keys(array_keys(DATE_FORMAT_CHOICES), 0);
    $example = null;

    foreach ($values as $v) {
        foreach (DATE_FORMAT_CHOICES as $format => $_) {
            if (dateFitsFormat($v, $format)) $fits[$format]++;
        }
        if ($example === null && !dateFitsFormat($v, $chosen)) $example = $v;
    }

    arsort($fits);
    $best = array_key_first($fits);
    if ($fits[$best] <= ($fits[$chosen] ?? 0)) return null;

    return DATE_FORMAT_CHOICES[$chosen] . ' doesn\'t make sense for this file: dates like "'
         . mb_substr((string) $example, 0, 30) . '" can\'t be read that way. '
         . DATE_FORMAT_CHOICES[$best] . ' fits better. Please choose again.';
}

// Parses a date string using the column's detected format, with a per-row recovery
// pass for stray values written in an *unambiguous* format (ISO, named months).
// We deliberately do NOT recover ambiguous numeric formats like "03-15-2024" inside
// a DD/MM column — there's no way to know if that's US-style MM-DD or a typo, and
// silently guessing is exactly the corruption strict parsing is meant to prevent.
// $usedFallback is set to true when the selected/detected format failed and the
// recovery path was used instead. Callers that want to report this to the user
// (e.g. preflight) pass a variable by reference; import.php ignores it.
function normalizeDateStrict(string $raw, ?string $format, bool &$usedFallback = false): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;

    $usedFallback = false;

    if ($format === DATE_FORMAT_NAMED) return recoverUnambiguousDate($raw);

    // 1. Try the column's explicitly chosen/detected format first.
    if ($format && dateFitsFormat($raw, $format)) {
        return DateTime::createFromFormat('!' . $format, $raw)->format('Y-m-d');
    }

    // 2. Recovery — only formats that can't be misinterpreted.
    $usedFallback = true;
    return recoverUnambiguousDate($raw);
}

// Tries to parse $raw assuming it's in a format whose meaning is unambiguous regardless
// of locale. Returns Y-m-d on success, null otherwise. Used as the fallback for rows
// whose date doesn't match the column's sniffed format.
function recoverUnambiguousDate(string $raw): ?string
{
    // ISO date — 4-digit year first, so DD/MM vs MM/DD cannot apply.
    foreach (['Y-m-d', 'Y/m/d'] as $iso) {
        $dt = DateTime::createFromFormat('!' . $iso, $raw);
        if ($dt && $dt->format($iso) === $raw) {
            return $dt->format('Y-m-d');
        }
    }

    // ISO + time component, e.g. "2024-03-15 10:30:00" or "2024-03-15T10:30:00".
    // We only need the date portion; whatever comes after the day is discarded.
    if (preg_match('#^(\d{4})[-/](\d{1,2})[-/](\d{1,2})\b#', $raw, $m)) {
        $iso = sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
        $dt  = DateTime::createFromFormat('!Y-m-d', $iso);
        if ($dt && $dt->format('Y-m-d') === $iso) return $iso;
    }

    // Numeric DD?MM?YYYY or MM?DD?YYYY where one slot is > 12 — only one of the
    // two interpretations is valid (months don't go above 12), so the row is
    // self-disambiguating regardless of the column's sniffed format. The
    // "both <= 12" case is genuinely ambiguous and falls through.
    if (preg_match('#^(\d{1,2})([-/])(\d{1,2})\2(\d{4})$#', $raw, $m)) {
        $a = (int) $m[1]; $b = (int) $m[3]; $y = (int) $m[4];
        if ($a > 12 && checkdate($b, $a, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $b, $a); // DD?MM?YYYY
        }
        if ($b > 12 && checkdate($a, $b, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $a, $b); // MM?DD?YYYY
        }
    }

    // Anything containing letters (e.g. "March 15, 2024", "15 Mar 2024", "Jan 5 2024")
    // is unambiguous — the month name pins the meaning. strtotime handles these well.
    if (preg_match('/[A-Za-z]/', $raw)) {
        $ts = strtotime($raw);
        if ($ts !== false) return date('Y-m-d', $ts);
    }

    return null;
}

// ── Field limits ──────────────────────────────────────────────────────────────
// These mirror config/schema.sql exactly. PHP validates products.name (<= 100)
// but historically checked none of the others, so an over-length category or a
// price past DECIMAL(10,2) reached MySQL and threw — rolling back the *entire*
// import with a generic "Database error". Everything that writes to those
// columns clamps through the helpers below instead.
const FIELD_LIMITS = [
    'sku'         => 100,  // products.sku          VARCHAR(100)
    'category'    => 50,   // product_categories.category VARCHAR(50)
];
const MONEY_MAX      = 99999999.99;  // DECIMAL(10,2)
const VERSION_LABEL_MAX = 150;       // dataset_versions.label VARCHAR(150)

// Parses a money cell the way a real export writes it: "₱240.00", "1,200.00",
// "PHP 45", " 38.00 ". Returns [?float $value, bool $reformatted] — $reformatted
// is true when something had to be stripped, so the caller can disclose it.
//
// Deliberately conservative about commas: they're only removed when the value is
// unambiguously thousands-grouped (1,200.00 / 12,345). A European decimal comma
// like "240,00" is left alone and comes back null rather than being silently
// turned into 24000 — guessing there is exactly the corruption we're avoiding.
function parseMoney($raw): array
{
    $s = trim((string) $raw);
    if ($s === '') return [null, false];

    if (is_numeric($s)) return [(float) $s, false];

    $cleaned = $s;

    // Leading currency token: ₱, P, PHP, $ (optionally followed by space).
    $cleaned = preg_replace('/^\s*(?:₱|PHP|Php|php|\$|P(?=\s*[\d.]))\s*/u', '', $cleaned);
    // Trailing currency word, e.g. "45.00 PHP".
    $cleaned = preg_replace('/\s*(?:₱|PHP|Php|php|\$)\s*$/u', '', $cleaned);
    $cleaned = trim($cleaned);

    // Thousands separators only in unambiguous grouped form.
    if (preg_match('/^-?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $cleaned)) {
        $cleaned = str_replace(',', '', $cleaned);
    }

    if ($cleaned !== '' && is_numeric($cleaned)) {
        return [(float) $cleaned, true];
    }

    return [null, false];
}

// Clamps an optional text field to its DB column width. Returns
// [?string $value, ?string $original] — $original is non-null only when the
// value had to be shortened, so the caller can flag it for review.
function clampFieldLength(?string $value, string $field): array
{
    $limit = FIELD_LIMITS[$field] ?? null;
    if ($value === null || $limit === null) return [$value, null];

    if (mb_strlen($value) > $limit) {
        return [mb_substr($value, 0, $limit), $value];
    }
    return [$value, null];
}

// The columns the owner assigned to Category. Several columns are allowed.
function mappingCategoryColumns(array $mapping): array
{
    return (array) ($mapping['category'] ?? []);
}

// Cleans category cells into one list without repeats. A single cell can hold
// several categories separated by commas, which is how the CSV export writes
// them, so an exported file can be uploaded again.
// Returns [$categories, $shortened], where $shortened lists [$original, $applied]
// for each value cut to fit the column.
function parseCategories(array $cells): array
{
    $categories = [];
    $shortened  = [];

    foreach ($cells as $cell) {
        foreach (explode(',', (string) $cell) as $part) {
            $part = trim($part);
            if ($part === '') continue;

            [$value, $original] = clampFieldLength($part, 'category');
            if ($original !== null) $shortened[] = [$original, $value];

            $categories[mb_strtolower($value)] ??= $value;
        }
    }

    return [array_values($categories), $shortened];
}

// Every category seen for each product across its rows, keyed by lowercase name.
// $rows need 'product' and a 'category' list.
function categoriesByProduct(array $rows): array
{
    $cells = [];
    foreach ($rows as $r) {
        foreach ($r['category'] as $category) {
            $cells[mb_strtolower($r['product'])][] = $category;
        }
    }
    return array_map(fn($c) => parseCategories($c)[0], $cells);
}

// A sale can't have happened after today. Returns the rejection reason, or null.
function futureDateReason(string $date): ?string
{
    return $date > date('Y-m-d') ? 'Sale date ' . $date . ' is in the future' : null;
}

// Values that can be stored but look like mistakes. The row still imports unless
// the owner changes it; these send it to the review step's issues area. Rows with
// 'recheck' are re-tested live there as the owner edits, so their rule is mirrored
// in reviewIssues() in assets/global_js/import_preview.js.
function suspiciousValueWarnings(string $dateRaw, ?string $date, string $qtyRaw, ?int $qty, ?float $cost, ?float $price): array
{
    $warnings = [];
    $add = function (string $field, string $original, string $reason, bool $recheck = false) use (&$warnings) {
        $warnings[] = ['field' => $field, 'original' => $original, 'applied' => null, 'reason' => $reason, 'recheck' => $recheck];
    };

    if ($date !== null && preg_match('/[A-Za-z]/', $dateRaw) && !preg_match('/\b\d{4}\b/', $dateRaw)) {
        $add('date', $dateRaw, 'This is not a full date, so it was read as ' . $date);
    }

    if ($qty !== null && preg_match('/e/i', $qtyRaw)) {
        $add('qty', $qtyRaw, 'This was read as ' . number_format($qty));
    }

    if (($cost !== null && $cost <= 0) || ($price !== null && $price <= 0)) {
        $add('price', ($cost ?? '') . ' / ' . ($price ?? ''), 'Cost and selling price should be above 0', true);
    } elseif ($cost !== null && $price !== null && $cost >= $price) {
        $add('price', $cost . ' / ' . $price, 'Cost is not below the selling price', true);
    }

    return $warnings;
}

// Clamps a money value to DECIMAL(10,2). Out-of-range becomes null (the sale is
// worth keeping; the price isn't worth aborting the import over). Returns
// [?float $value, ?string $reason].
function clampMoney(?float $value): array
{
    if ($value === null) return [null, null];

    if (abs($value) > MONEY_MAX) {
        return [null, 'exceeds the maximum of 99,999,999.99'];
    }
    return [round($value, 2), null];
}

// ── Helper: suggest which CSV column maps to which required field ─────────────
function detectColumnMapping(array $headers, array $rows): array
{
    $suggestions = [
        'date'        => null,
        'product'     => null,
        'quantity'    => null,
        'sku'         => null,
        'category'    => [],   // a list: several columns can be categories
        'cost'        => null,
        'price'       => null,
    ];

    foreach ($headers as $col) {
        $lower  = strtolower(trim($col));
        $sample = array_column($rows, $col);

        // Date
        if ($suggestions['date'] === null
            && (str_contains($lower, 'date') || str_contains($lower, 'day') || str_contains($lower, 'time'))
            && isDateColumn($sample)
        ) {
            $suggestions['date'] = $col;
            continue;
        }

        // Product
        if ($suggestions['product'] === null
            && (str_contains($lower, 'product') || str_contains($lower, 'item')
                || str_contains($lower, 'name') || str_contains($lower, 'desc'))
        ) {
            $suggestions['product'] = $col;
            continue;
        }

        // Quantity
        if ($suggestions['quantity'] === null
            && (str_contains($lower, 'qty') || str_contains($lower, 'quantity')
                || str_contains($lower, 'sold') || str_contains($lower, 'units')
                || str_contains($lower, 'amount'))
            && isNumericColumn($sample)
        ) {
            $suggestions['quantity'] = $col;
            continue;
        }

        // SKU / Product code
        if ($suggestions['sku'] === null
            && (str_contains($lower, 'sku') || str_contains($lower, 'code')
                || str_contains($lower, 'barcode') || str_contains($lower, 'ref'))
        ) {
            $suggestions['sku'] = $col;
            continue;
        }

        // Category
        if (str_contains($lower, 'category') || str_contains($lower, 'group')
            || str_contains($lower, 'dept') || str_contains($lower, 'type')
        ) {
            $suggestions['category'][] = $col;
            continue;
        }

        // Cost
        if ($suggestions['cost'] === null
            && (str_contains($lower, 'cost') || str_contains($lower, 'purchase')
                || str_contains($lower, 'buy'))
            && isNumericColumn($sample)
        ) {
            $suggestions['cost'] = $col;
            continue;
        }

        // Selling price
        if ($suggestions['price'] === null
            && (str_contains($lower, 'price') || str_contains($lower, 'selling')
                || str_contains($lower, 'retail'))
            && isNumericColumn($sample)
        ) {
            $suggestions['price'] = $col;
        }
    }

    // Fallback: if date not found by name, find first column where values parse as dates.
    if ($suggestions['date'] === null) {
        foreach ($headers as $col) {
            $sample = array_column($rows, $col);
            if (isDateColumn($sample)) {
                $suggestions['date'] = $col;
                break;
            }
        }
    }

    return $suggestions;
}

function isDateColumn(array $values): bool
{
    $valid = 0;
    foreach (array_slice($values, 0, 10) as $v) {
        $v = trim((string) $v);
        if ($v === '') continue;
        if (strtotime($v) !== false) $valid++;
    }
    return $valid >= 3;
}

function isNumericColumn(array $values): bool
{
    $valid = 0;
    foreach (array_slice($values, 0, 10) as $v) {
        $v = trim((string) $v);
        if ($v === '') continue;
        if (is_numeric($v)) $valid++;
    }
    return $valid >= 3;
}
