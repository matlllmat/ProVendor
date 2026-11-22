<?php
// pages/landing.view.php
// Initial store setup: file/Google Sheets selection, mapping, editable preview,
// and starting a background catalogue forecast. landing.logic.php loads account
// state; the embedded JavaScript calls the import and forecast-job APIs.

require_once __DIR__ . '/landing.logic.php';
require_once __DIR__ . '/../api/import_helpers.php';

$pageTitle = 'ProVendor — Set Up Your Store';
$pageCss   = 'import.css';
require_once __DIR__ . '/../includes/header.php';

?>

<!-- ════════════════════════════════════════════
     TOP NAVBAR
════════════════════════════════════════════ -->
<header class="sticky top-0 z-50 border-b border-[#D2C8AE]" style="background:rgba(240,232,208,0.92);backdrop-filter:blur(10px);">
    <div class="max-w-5xl mx-auto px-6 h-16 flex items-center justify-between">

        <!-- Logo -->
        <div class="flex items-center gap-3">
            <div class="w-8 h-8 rounded-lg bg-[#261F0E] flex items-center justify-center">
                <span class="text-[#F0E8D0] text-xs font-semibold tracking-widest">PV</span>
            </div>
            <span class="text-[#261F0E] font-semibold">ProVendor</span>
        </div>

        <!-- User + Logout -->
        <div class="flex items-center gap-4">
            <span class="text-sm text-[#261F0E]" style="opacity:0.5">
                <?php echo htmlspecialchars($userName); ?>
            </span>
            <button type="button"
                onclick="showConfirm({ title: 'Log out?', message: 'You will be returned to the login page.', confirmText: 'Log out', confirmStyle: 'danger', onConfirm: function(){ pvLogout(); } })"
                class="text-sm text-[#261F0E] border border-[#D2C8AE] rounded-lg px-3 py-1.5 hover:bg-[#D2C8AE] transition-colors">
                Log out
            </button>
        </div>
    </div>
</header>

<!-- ════════════════════════════════════════════
     MAIN
════════════════════════════════════════════ -->
<main class="max-w-5xl mx-auto px-6 py-10">

    <!-- Page Heading -->
    <div class="mb-10">
        <h1 class="text-3xl font-semibold text-[#261F0E] mb-2 tracking-tight">Set up your store</h1>
        <p class="text-sm text-[#261F0E] leading-relaxed" style="opacity:0.5">
            Upload your sales history to unlock your demand forecasts.
        </p>
    </div>

    <!-- ── Step Indicator ── -->
    <div class="flex items-center mb-10">

        <!-- Step 1 -->
        <div id="ind-1" class="flex items-center gap-2.5">
            <div id="dot-1" class="w-7 h-7 rounded-full bg-[#261F0E] flex items-center justify-center">
                <span class="text-[#F0E8D0] text-xs font-semibold">1</span>
            </div>
            <span class="text-[#261F0E] text-sm font-semibold">Upload Data</span>
        </div>

        <!-- Connector 1–2 -->
        <div class="flex-1 h-px bg-[#D2C8AE] mx-4 relative overflow-hidden">
            <div id="connector-1" class="absolute inset-0 bg-[#261F0E] reveal-line"></div>
        </div>

        <!-- Step 2 -->
        <div id="ind-2" class="flex items-center gap-2.5" style="opacity:0.35">
            <div id="dot-2" class="w-7 h-7 rounded-full border-2 border-[#261F0E] flex items-center justify-center">
                <span class="text-[#261F0E] text-xs font-semibold">2</span>
            </div>
            <span class="text-[#261F0E] text-sm font-semibold">Map Columns</span>
        </div>

    </div>

    <!-- ════════════════════════════════════════════
         STEP 1 — Upload CSV
    ════════════════════════════════════════════ -->
    <div id="step-1">
        <div class="rounded-2xl border border-[#D2C8AE] overflow-hidden" style="box-shadow:0 4px 24px rgba(38,31,14,0.08)">

            <!-- Card Header -->
            <div class="px-8 py-6 border-b border-[#D2C8AE] bg-[#F0E8D0] flex items-start justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-[#261F0E] mb-0.5">Upload your sales data</h2>
                    <p class="text-sm text-[#261F0E]" style="opacity:0.5">
                        Export your transaction records as a CSV or Excel file and upload below.
                    </p>
                </div>
            </div>

            <!-- Card Body -->
            <div class="px-8 py-8 bg-[#F0E8D0]">

                <!-- Drop zone -->
                <div id="drop-zone"
                    class="border-2 border-dashed border-[#D2C8AE] rounded-2xl p-14 flex flex-col items-center justify-center text-center cursor-pointer transition-all"
                    onclick="document.getElementById('csv-file').click()"
                    ondragover="handleDragOver(event)"
                    ondragleave="handleDragLeave(event)"
                    ondrop="handleDrop(event)">

                    <div class="w-14 h-14 rounded-2xl border border-[#D2C8AE] flex items-center justify-center mb-4"
                        style="background:rgba(38,31,14,0.05)">
                        <svg class="w-6 h-6 text-[#261F0E]" style="opacity:0.45" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                            <polyline points="17 8 12 3 7 8"/>
                            <line x1="12" y1="3" x2="12" y2="15"/>
                        </svg>
                    </div>

                    <p id="drop-text" class="text-[#261F0E] font-semibold text-sm mb-1">
                        Drop your CSV or Excel file here, or click to browse
                    </p>
                    <p class="text-[#261F0E] text-xs" style="opacity:0.4">Supports .csv and .xlsx files · Max 10 MB · Max 200,000 data rows</p>

                    <input type="file" id="csv-file" accept=".csv,.xlsx" class="hidden" onchange="handleFileSelect(event)">
                </div>

                <!-- Column requirements -->
                <div class="mt-6 grid grid-cols-2 gap-4">

                    <!-- Required -->
                    <div class="rounded-xl border border-[#D2C8AE] p-5">
                        <div class="flex items-center gap-2 mb-3">
                            <div class="w-5 h-5 rounded flex items-center justify-center flex-shrink-0"
                                style="background:rgba(26,105,51,0.15); border:1px solid rgba(26,105,51,0.3)">
                                <svg class="w-2.5 h-2.5 text-[#1A6933]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="20 6 9 17 4 12"/>
                                </svg>
                            </div>
                            <p class="text-[10px] font-semibold text-[#261F0E] uppercase tracking-wider" style="opacity:0.65">Required Columns</p>
                        </div>
                        <ul class="space-y-2">
                            <li class="text-sm text-[#261F0E] flex items-center gap-2">
                                <span class="w-1.5 h-1.5 rounded-full bg-[#261F0E] flex-shrink-0" style="opacity:0.4"></span>
                                Date of sale
                            </li>
                            <li class="text-sm text-[#261F0E] flex items-center gap-2">
                                <span class="w-1.5 h-1.5 rounded-full bg-[#261F0E] flex-shrink-0" style="opacity:0.4"></span>
                                Product name or ID
                            </li>
                            <li class="text-sm text-[#261F0E] flex items-center gap-2">
                                <span class="w-1.5 h-1.5 rounded-full bg-[#261F0E] flex-shrink-0" style="opacity:0.4"></span>
                                Quantity sold
                            </li>
                        </ul>
                    </div>

                    <!-- Optional -->
                    <div class="rounded-xl border border-[#D2C8AE] p-5">
                        <div class="flex items-center gap-2 mb-3">
                            <div class="w-5 h-5 rounded flex items-center justify-center flex-shrink-0"
                                style="background:rgba(38,31,14,0.08); border:1px solid rgba(38,31,14,0.14)">
                                <svg class="w-2.5 h-2.5 text-[#261F0E]" style="opacity:0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                    <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                                </svg>
                            </div>
                            <p class="text-[10px] font-semibold text-[#261F0E] uppercase tracking-wider" style="opacity:0.65">Optional Columns</p>
                        </div>
                        <ul class="space-y-2">
                            <li class="text-sm text-[#261F0E] flex items-center gap-2">
                                <span class="w-1.5 h-1.5 rounded-full bg-[#261F0E] flex-shrink-0" style="opacity:0.22"></span>
                                Category
                            </li>
                            <li class="text-sm text-[#261F0E] flex items-center gap-2">
                                <span class="w-1.5 h-1.5 rounded-full bg-[#261F0E] flex-shrink-0" style="opacity:0.22"></span>
                                Cost price
                            </li>
                            <li class="text-sm text-[#261F0E] flex items-center gap-2">
                                <span class="w-1.5 h-1.5 rounded-full bg-[#261F0E] flex-shrink-0" style="opacity:0.22"></span>
                                Selling price
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Action -->
                <div class="flex justify-end pt-6">
                    <button id="upload-btn" onclick="detectColumns()" disabled
                        class="bg-[#261F0E] text-[#F0E8D0] rounded-xl px-6 py-2.5 text-sm font-semibold flex items-center gap-2 transition-opacity"
                        style="opacity:0.3; cursor:not-allowed">
                        Upload &amp; Detect Columns
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="9 18 15 12 9 6"/>
                        </svg>
                    </button>
                </div>

                <!-- Alternative route in: keep the sales log in a spreadsheet and
                     let ProVendor read it, instead of exporting a CSV each time. -->
                <div class="gs-alt">
                    <div class="gs-alt-text">
                        <p class="gs-alt-title">Or connect a Google Sheet</p>
                        <p class="gs-alt-desc">
                            Already track your sales in a spreadsheet? Link it once and ProVendor
                            keeps itself up to date — no exporting.
                        </p>
                    </div>
                    <button type="button" class="sheets-btn" onclick="openSheetsDialog()">
                        <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                            <polyline points="14 2 14 8 20 8"/>
                            <line x1="8" y1="13" x2="16" y2="13"/>
                            <line x1="8" y1="17" x2="16" y2="17"/>
                        </svg>
                        Google Sheets
                    </button>
                </div>

            </div>
        </div>
    </div><!-- /step-2 -->


    <!-- ════════════════════════════════════════════
         STEP 2 — Column Mapping
    ════════════════════════════════════════════ -->
    <div id="step-2" class="hidden">
        <div class="rounded-2xl border border-[#D2C8AE] overflow-hidden" style="box-shadow:0 4px 24px rgba(38,31,14,0.08)">

            <!-- Card Header -->
            <div class="px-8 py-6 border-b border-[#D2C8AE] bg-[#F0E8D0] flex items-start justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-[#261F0E] mb-0.5">Confirm column mapping</h2>
                    <p class="text-sm text-[#261F0E]" style="opacity:0.5">
                        ProVendor auto-detected your columns. Adjust any mismatches before importing.
                    </p>
                </div>
                <button onclick="goToStep(1)"
                    class="text-sm text-[#261F0E] flex items-center gap-1.5 transition-opacity hover:opacity-70 mt-1"
                    style="opacity:0.45">
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="15 18 9 12 15 6"/>
                    </svg>
                    Back
                </button>
            </div>

            <!-- Card Body -->
            <div class="px-8 py-7 bg-[#F0E8D0]">

                <!-- File info bar -->
                <div class="flex items-center justify-between mb-4 pb-4 border-b border-[#D2C8AE]">
                    <div class="flex items-center gap-2">
                        <svg class="w-3.5 h-3.5 text-[#261F0E]" style="opacity:0.4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                            <polyline points="14 2 14 8 20 8"/>
                        </svg>
                        <span id="file-name-display" class="text-xs text-[#261F0E] font-medium" style="opacity:0.5">file.csv</span>
                    </div>
                    <span id="granularity-badge" class="inline-block text-xs rounded-full px-3 py-0.5 font-medium"
                          style="background:rgba(26,105,51,0.12); color:#1A6933; border:1px solid rgba(26,105,51,0.25)">
                        Detecting...
                    </span>
                </div>

                <!-- Required fields legend -->
                <div class="flex items-center gap-2 mb-4 flex-wrap">
                    <span class="text-[10px] font-semibold text-[#261F0E] uppercase tracking-widest" style="opacity:0.4">Required:</span>
                    <span class="text-xs px-2.5 py-0.5 rounded-full font-semibold" style="background:rgba(38,31,14,0.08); color:#261F0E; border:1px solid rgba(38,31,14,0.18)">Date</span>
                    <span class="text-xs px-2.5 py-0.5 rounded-full font-semibold" style="background:rgba(38,31,14,0.08); color:#261F0E; border:1px solid rgba(38,31,14,0.18)">Product (Primary)</span>
                    <span class="text-xs px-2.5 py-0.5 rounded-full font-semibold" style="background:rgba(38,31,14,0.08); color:#261F0E; border:1px solid rgba(38,31,14,0.18)">Quantity</span>
                    <span class="text-[10px] text-[#261F0E] ml-1" style="opacity:0.38">— unassigned columns are ignored</span>
                </div>

                <div class="mb-5 flex items-center gap-3 p-3.5 rounded-xl border border-[#D2C8AE] flex-wrap" style="background:rgba(38,31,14,0.03);">
                    <label class="text-[11px] font-bold text-[#261F0E] uppercase tracking-wider" style="opacity:0.8" for="date-format-select">Date Format:</label>
                    <select id="date-format-select" class="date-format-select" disabled onchange="clearPreflight()">
                        <option value="auto">Auto-detect</option>
                        <option value="Y-m-d">YYYY-MM-DD (e.g. 2024-01-31)</option>
                        <option value="d/m/Y">DD/MM/YYYY (e.g. 31/01/2024)</option>
                        <option value="m/d/Y">MM/DD/YYYY (e.g. 01/31/2024)</option>
                        <option value="d-m-Y">DD-MM-YYYY (e.g. 31-01-2024)</option>
                        <option value="m-d-Y">MM-DD-YYYY (e.g. 01-31-2024)</option>
                        <option value="Y/m/d">YYYY/MM/DD (e.g. 2024/01/31)</option>
                        <option value="j/n/y">D/M/YY (e.g. 31/1/24)</option>
                        <option value="n/j/y">M/D/YY (e.g. 1/31/24)</option>
                    </select>
                    <span id="date-format-hint" class="text-[11px] hidden" style="color:#FF5722;">
                        <!-- filled by JS when the format is ambiguous or undetected -->
                    </span>
                </div>
                
                <!-- Column assignment table -->
                <div class="col-table-wrap">
                    <div id="col-table-inner"></div>
                </div>

                <!-- Mapping error -->
                <div id="mapping-error" class="hidden text-sm font-semibold mb-4"
                     style="color:#b91c1c; background:rgba(185,28,28,0.07); border:1px solid rgba(185,28,28,0.2); border-radius:0.75rem; padding:0.875rem 1.25rem;"></div>

                <!-- Preflight results -->
                <div id="preflight-container"></div>
                <script src="<?php echo BASE_URL; ?>/assets/global_js/import_preview.js?v=<?php echo filemtime(__DIR__ . '/../assets/global_js/import_preview.js'); ?>"></script>

                <!-- Actions -->
                <div class="flex items-center justify-between pt-5 border-t border-[#D2C8AE]">
                    <button onclick="goToStep(1)"
                        class="text-sm text-[#261F0E] flex items-center gap-1.5 transition-opacity hover:opacity-70"
                        style="opacity:0.45">
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="15 18 9 12 15 6"/>
                        </svg>
                        Back
                    </button>
                    <button id="import-btn" onclick="submitImport()"
                        class="rounded-xl px-6 py-2.5 text-sm font-semibold hover:opacity-90 transition-opacity flex items-center gap-2"
                        style="background:#1A6933; color:#F0E8D0">
                        Confirm &amp; Import Data
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="9 18 15 12 9 6"/>
                        </svg>
                    </button>
                </div>

            </div>
        </div>
    </div><!-- /step-3 -->

</main>


<!-- ════════════════════════════════════════════
     JAVASCRIPT
════════════════════════════════════════════ -->
<script>
let currentStep = 1;

// ── Step Navigation ──────────────────────────────────────────────────────────
function goToStep(n) {
    document.getElementById('step-1').classList.add('hidden');
    document.getElementById('step-2').classList.add('hidden');
    document.getElementById('step-' + n).classList.remove('hidden');
    currentStep = n;
    updateIndicators(n);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function updateIndicators(active) {
    for (let i = 1; i <= 2; i++) {
        const ind  = document.getElementById('ind-' + i);
        const dot  = document.getElementById('dot-' + i);
        const label = ind.querySelector('span');

        if (i < active) {
            // Completed
            ind.style.opacity = '1';
            dot.className = 'w-7 h-7 rounded-full flex items-center justify-center';
            dot.style.background = '#1A6933';
            dot.innerHTML = '<svg class="w-3.5 h-3.5" style="color:#F0E8D0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>';
        } else if (i === active) {
            // Active
            ind.style.opacity = '1';
            dot.className = 'w-7 h-7 rounded-full flex items-center justify-center';
            dot.style.background = '#261F0E';
            dot.style.border = 'none';
            dot.innerHTML = '<span style="color:#F0E8D0;font-size:0.75rem;font-weight:600">' + i + '</span>';
        } else {
            // Inactive
            ind.style.opacity = '0.35';
            dot.className = 'w-7 h-7 rounded-full flex items-center justify-center';
            dot.style.background = 'transparent';
            dot.style.border = '2px solid #261F0E';
            dot.innerHTML = '<span style="color:#261F0E;font-size:0.75rem;font-weight:600">' + i + '</span>';
        }
    }

    // Connector
    if (active > 1) {
        document.getElementById('connector-1').classList.add('visible');
    } else {
        document.getElementById('connector-1').classList.remove('visible');
    }
}

// ── Drag & Drop ──────────────────────────────────────────────────────────────
function handleDragOver(e) {
    e.preventDefault();
    const zone = document.getElementById('drop-zone');
    zone.style.borderColor = 'rgba(38,31,14,0.5)';
    zone.style.background  = 'rgba(210,200,174,0.3)';
}

function handleDragLeave(e) {
    const zone = document.getElementById('drop-zone');
    zone.style.borderColor = '';
    zone.style.background  = '';
}

function handleDrop(e) {
    e.preventDefault();
    handleDragLeave(e);
    const file = e.dataTransfer.files[0];
    if (!file) return;
    if (!/\.(csv|xlsx)$/i.test(file.name)) {
        document.getElementById('drop-text').textContent = 'Only .csv and .xlsx files are accepted';
        return;
    }
    droppedFile = file;
    setFileSelected(file.name);
}

function handleFileSelect(e) {
    droppedFile = null;
    const file = e.target.files[0];
    if (file) setFileSelected(file.name);
}

function setFileSelected(name) {
    document.getElementById('drop-text').textContent = name;
    document.getElementById('file-name-display').textContent = name;

    const btn = document.getElementById('upload-btn');
    btn.disabled = false;
    btn.style.opacity = '1';
    btn.style.cursor  = 'pointer';
}

// ── Detect columns (upload step → mapping/review step) ──────────────────────
async function detectColumns() {
    const file = droppedFile || document.getElementById('csv-file').files[0];
    if (!file) return;
    // Reject before PHP's POST limit can turn the response into an error page.
    if (file.size > <?php echo MAX_IMPORT_BYTES; ?>) {
        alert(<?php echo json_encode(IMPORT_FILE_TOO_LARGE_MESSAGE); ?>);
        return;
    }

    const btn = document.getElementById('upload-btn');
    btn.textContent = 'Detecting…';
    btn.disabled = true;

    const formData = new FormData();
    formData.append('csv', file);

    try {
        const res  = await fetch('<?php echo BASE_URL; ?>/api/detect.php', { method: 'POST', body: formData });
        if (res.status === 413) {
            alert(<?php echo json_encode(IMPORT_FILE_TOO_LARGE_MESSAGE); ?>);
            return;
        }
        const data = await res.json();

        if (data.error) {
            alert('Detection failed: ' + data.error);
            btn.textContent = 'Upload & Detect Columns';
            btn.disabled = false;
            return;
        }

        populateMappingUI(data);
        goToStep(2);

    } catch (e) {
        alert('Network error. Please try again.');
    } finally {
        btn.innerHTML = 'Upload &amp; Detect Columns <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>';
        btn.disabled = false;
    }
}

// ── Column mapping (step 2) ────────────────────────────────────────────────
var COL_FIELDS = [
    { key: 'date',        label: 'Date',               required: true  },
    { key: 'product',     label: 'Product (Primary)',   required: true  },
    { key: 'quantity',    label: 'Quantity',            required: true  },
    { key: 'sku',         label: 'Product (Secondary)', required: false },
    { key: 'category',    label: 'Category',            required: false, multiple: true },
    { key: 'cost',        label: 'Cost Price',          required: false },
    { key: 'price',       label: 'Selling Price',       required: false },
];

var colHeaders     = [];
var colSample      = [];
var colRowCount    = 0;
var colAssignments = {};
var colDateFormats = {};   // column name → what the server worked out about its dates
var colPending     = null;
var droppedFile    = null; // holds File from drag-and-drop (file input can't receive dragged files)

var IMPORT_BTN_HTML = 'Confirm &amp; Import Data <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>';

// Populates the mapping step from detect.php response — builds a live column table
function populateMappingUI(data) {
    colHeaders     = data.headers;
    colSample      = data.sample  || [];
    colRowCount    = data.row_count;
    colAssignments = {};
    colDateFormats = data.date_formats || {};

    COL_FIELDS.forEach(function(f) {
        [].concat(data.suggestions[f.key] || []).forEach(function(suggested) {
            var idx = colHeaders.indexOf(suggested);
            if (idx === -1) return;
            if (f.multiple) colAssignments[f.key] = (colAssignments[f.key] || []).concat(idx);
            else            colAssignments[f.key] = idx;
        });
    });

    buildColumnTable();

    var colWord = colHeaders.length + ' column' + (colHeaders.length !== 1 ? 's' : '');
    var rowWord = colRowCount.toLocaleString() + ' row' + (colRowCount !== 1 ? 's' : '');
    document.getElementById('file-name-display').textContent = colWord + ' · ' + rowWord + ' total';
    document.getElementById('granularity-badge').textContent = colSample.length + ' sample rows shown';

    applyDateFormatLock(data.date_format);
}

// Locks the Date Format selector by default — the auto-detected format is used
// as-is. It only unlocks when the sample data can't disambiguate DD/MM vs MM/DD
// (or nothing could be detected at all), since only then does the user's choice
// actually matter.
function applyDateFormatLock(dateFormat) {
    var sel  = document.getElementById('date-format-select');
    var hint = document.getElementById('date-format-hint');
    if (!sel) return;

    var detected   = dateFormat && dateFormat.format ? dateFormat.format : '';
    var ambiguous  = !!(dateFormat && dateFormat.ambiguous);
    var needsInput = ambiguous || !detected;

    document.querySelector('#date-format-select option[value="auto"]').textContent =
        'Auto-detect' + (detected ? ' (' + detected + ')' : '');

    sel.disabled = !needsInput;

    if (needsInput) {
        hint.textContent = ambiguous
            ? 'Ambiguous — could not tell DD/MM from MM/DD apart. Please choose the correct format.'
            : 'Could not auto-detect a date format. Please choose one.';
        hint.classList.remove('hidden');
    } else {
        sel.value = 'auto';
        hint.textContent = '';
        hint.classList.add('hidden');
    }
}

function buildColumnTable() {
    var html = '<table class="col-table">';

    // thead — one column per CSV header
    html += '<thead><tr>';
    colHeaders.forEach(function(col, i) {
        var ignored = !isColAssigned(i);
        html += '<th data-col="' + i + '"' + (ignored ? ' class="col-ignored"' : '') + '>' + escHtml(col) + '</th>';
    });
    html += '</tr></thead>';

    // tbody — sample rows
    html += '<tbody>';
    colSample.forEach(function(row) {
        html += '<tr>';
        colHeaders.forEach(function(col, i) {
            var val     = row[col] !== undefined ? String(row[col]) : '';
            var ignored = !isColAssigned(i);
            html += '<td data-col="' + i + '"' + (ignored ? ' class="col-ignored"' : '') + '>' + escHtml(val) + '</td>';
        });
        html += '</tr>';
    });
    html += '</tbody>';

    // tfoot — assignment dropdowns
    html += '<tfoot><tr>';
    colHeaders.forEach(function(col, i) {
        var assignedField = getAssignedField(i);
        var selClass = 'col-assign-select';
        if (assignedField) {
            var fd = null;
            COL_FIELDS.forEach(function(f) { if (f.key === assignedField) fd = f; });
            selClass += fd && fd.required ? ' sel-required' : ' sel-optional';
        } else {
            selClass += ' sel-ignore';
        }

        html += '<td class="col-assign-cell">';
        html += '<select class="' + selClass + '" data-col-index="' + i + '" onchange="handleAssignment(' + i + ', this.value)">';
        html += '<option value="">— Ignore —</option>';
        COL_FIELDS.forEach(function(f) {
            var selected = (assignedField === f.key) ? ' selected' : '';
            html += '<option value="' + f.key + '"' + selected + '>' + escHtml(f.label) + (f.required ? ' *' : '') + '</option>';
        });
        html += '</select></td>';
    });
    html += '</tr></tfoot></table>';

    document.getElementById('col-table-inner').innerHTML = html;
}

function isColAssigned(colIdx) {
    return getAssignedField(colIdx) !== null;
}

function getAssignedField(colIdx) {
    var keys = Object.keys(colAssignments);
    for (var k = 0; k < keys.length; k++) {
        if ([].concat(colAssignments[keys[k]]).indexOf(colIdx) !== -1) return keys[k];
    }
    return null;
}

function unassignColumn(colIdx) {
    var field = getAssignedField(colIdx);
    if (!field) return;
    if (Array.isArray(colAssignments[field])) {
        colAssignments[field] = colAssignments[field].filter(function(i) { return i !== colIdx; });
        if (colAssignments[field].length) return;
    }
    delete colAssignments[field];
}

function escHtml(str) {
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function handleAssignment(colIdx, fieldKey) {
    if (!fieldKey) {
        unassignColumn(colIdx);
        buildColumnTable();
        clearPreflight();
        applyDateFormatLock(colDateFormats[colHeaders[colAssignments.date]]);
        return;
    }

    // Category can be set on any number of columns, kept in column order.
    if (fieldKey === 'category') {
        unassignColumn(colIdx);
        colAssignments.category = (colAssignments.category || []).concat(colIdx).sort(function(a, b) { return a - b; });
        buildColumnTable();
        clearPreflight();
        applyDateFormatLock(colDateFormats[colHeaders[colAssignments.date]]);
        return;
    }

    // If this field is already mapped to a different column, ask before reassigning
    if (colAssignments.hasOwnProperty(fieldKey) && colAssignments[fieldKey] !== colIdx) {
        var existingColName = colHeaders[colAssignments[fieldKey]];
        var fieldLabel = '';
        COL_FIELDS.forEach(function(f) { if (f.key === fieldKey) fieldLabel = f.label; });

        buildColumnTable();

        colPending = { colIdx: colIdx, fieldKey: fieldKey };
        showConfirm({
            title:        'Column Already Assigned',
            message:      '"' + fieldLabel + '" is already mapped to "' + escHtml(existingColName) + '". Reassign it to "' + escHtml(colHeaders[colIdx]) + '" instead?',
            confirmText:  'Reassign',
            confirmStyle: 'warning',
            onConfirm: function() {
                unassignColumn(colPending.colIdx);
                colAssignments[colPending.fieldKey] = colPending.colIdx;
                colPending = null;
                buildColumnTable();
                applyDateFormatLock(colDateFormats[colHeaders[colAssignments.date]]);
            }
        });
        return;
    }

    unassignColumn(colIdx);

    colAssignments[fieldKey] = colIdx;
    buildColumnTable();
    clearPreflight();
    applyDateFormatLock(colDateFormats[colHeaders[colAssignments.date]]);
}

function buildMapping() {
    var mapping = {};
    Object.keys(colAssignments).forEach(function(fieldKey) {
        var col = colAssignments[fieldKey];
        mapping[fieldKey] = Array.isArray(col) ? col.map(function(i) { return colHeaders[i]; }) : colHeaders[col];
    });
    if (!mapping.date || !mapping.product || !mapping.quantity) {
        showMappingError('Please assign the Date, Product (Primary), and Quantity columns before importing.');
        return null;
    }
    return mapping;
}

var preflightDone = false;
var mappingCache  = null;

function clearPreflight() {
    preflightDone = false;
    mappingCache  = null;
    var c = document.getElementById('preflight-container');
    if (c) c.innerHTML = '';
    var btn = document.getElementById('import-btn');
    if (btn) { btn.innerHTML = IMPORT_BTN_HTML; btn.disabled = false; btn.style.opacity = '1'; }
}

// ── Check preview, then commit the mapping/review step ─────────────────────
async function submitImport() {
    if (preflightDone) {
        ImportPreview.confirmUnresolved(function () { doImport(mappingCache); });
        return;
    }

    var mapping = buildMapping();
    if (!mapping) return;
    mappingCache = mapping;

    var btn = document.getElementById('import-btn');
    btn.textContent = 'Checking…';
    btn.disabled    = true;

    var formData = new FormData();
    formData.append('mapping', JSON.stringify(mapping));
    formData.append('date_format', document.getElementById('date-format-select').value);

    try {
        var res  = await fetch('<?php echo BASE_URL; ?>/api/preflight.php', { method: 'POST', body: formData });
        var data = await res.json();

        if (data.error) {
            if (data.code === 'date_format') {
                // Refused: clear the choice so the owner has to pick again.
                document.getElementById('date-format-select').value = 'auto';
                showMappingError(data.error);
            } else {
                showMappingError('Check failed: ' + data.error);
            }
            btn.innerHTML = IMPORT_BTN_HTML;
            btn.disabled  = false;
            return;
        }

        // Always show the editable preview so the user can see + tweak every
        // row before anything commits.
        renderPreviewCard(data);
        preflightDone = true;
    } catch(e) {
        showMappingError('Network error during check. Please try again.');
        btn.innerHTML = IMPORT_BTN_HTML;
        btn.disabled  = false;
    }
}

// The review step itself lives in assets/global_js/import_preview.js.
function renderPreviewCard(data) {
    applyDateFormatLock(data.date_format);
    ImportPreview.render('preflight-container', data, refreshImportButton);
}

function refreshImportButton(counts) {
    var btn = document.getElementById('import-btn');
    if (counts.importable === 0) {
        btn.innerHTML     = 'No valid rows to import';
        btn.disabled      = true;
        btn.style.opacity = '0.55';
    } else {
        btn.innerHTML     = 'Apply changes <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>';
        btn.disabled      = false;
        btn.style.opacity = '1';
    }
}

async function doImport(mapping, replace) {
    var btn = document.getElementById('import-btn');
    btn.textContent = 'Importing…';
    btn.disabled    = true;

    var formData = new FormData();
    formData.append('rows',     JSON.stringify(ImportPreview.payload()));
    formData.append('csv_rows', colRowCount);

    // Only the request itself is guarded here. Wrapping the code BELOW in the
    // same try meant any rendering slip after a perfectly good import surfaced
    // to the owner as "Network error. Please try again." — pointing at the
    // network while the rows sat safely committed in the database.
    var data;
    try {
        var res = await fetch('<?php echo BASE_URL; ?>/api/import.php', { method: 'POST', body: formData });
        data    = await res.json();
    } catch (e) {
        showMappingError('Network error. Please try again.');
        btn.innerHTML = IMPORT_BTN_HTML;
        btn.disabled  = false;
        return;
    }

    if (data.success) {
        // Ask the owner how far ahead to forecast, then forecast the whole
        // catalogue before the Forecast page loads. The redirect happens
        // inside startPostImportForecast() once forecasting finishes.
        showHorizonChoice();
    } else if (data.has_data) {
        // Nothing to commit because this data is already stored. The account
        // is set up, so move on to the forecast step rather than dead-ending
        // an owner who can't otherwise get past onboarding.
        showMappingError(data.error + ' Your data is already set up — continuing.');
        setTimeout(showHorizonChoice, 1800);
    } else {
        showMappingError('Import failed: ' + (data.error || 'Unknown error.'));
        btn.innerHTML = IMPORT_BTN_HTML;
        btn.disabled  = false;
    }
}

// Step 1 after import: show the horizon-choice overlay. The forecast + redirect
// happen when the owner confirms (startPostImportForecast).
function showHorizonChoice() {
    document.getElementById('af-choose').style.display = '';
    document.getElementById('af-overlay').classList.remove('hidden');
}

// Step 2: save the chosen horizon and hand the catalogue forecast to the
// BACKGROUND worker, then go straight into the app. The owner never waits behind
// this — with hundreds of products the run can take a long while, so it continues
// server-side and the floating progress pill reports it from whatever page
// they're on.
async function startPostImportForecast() {
    var days = parseInt(document.getElementById('af-horizon-input').value, 10);
    if (isNaN(days) || days < 1 || days > 60) days = 30;

    var btn = document.querySelector('.af-choose-btn');
    if (btn) { btn.disabled = true; btn.textContent = 'Starting…'; }

    try {
        var body = new FormData();
        body.append('horizon_days', days);   // start_forecast_job saves it as the global horizon
        var res  = await fetch('<?php echo BASE_URL; ?>/api/start_forecast_job.php', { method: 'POST', body: body });
        var data = await res.json();

        if (data.error) {
            if (btn) { btn.disabled = false; btn.textContent = 'Start forecasting →'; }
            var errEl = document.getElementById('af-start-error');
            if (errEl) { errEl.textContent = data.error; errEl.style.display = ''; }
            return;
        }
    } catch (e) {
        if (btn) { btn.disabled = false; btn.textContent = 'Start forecasting →'; }
        var errEl2 = document.getElementById('af-start-error');
        if (errEl2) { errEl2.textContent = 'Could not start forecasting. Please try again.'; errEl2.style.display = ''; }
        return;
    }

    // Into the app immediately — the pill picks the job up on the next page.
    window.location = '<?php echo BASE_URL; ?>/pages/dashboard.view.php';
}

function showMappingError(msg) {
    var el = document.getElementById('mapping-error');
    el.textContent = msg;
    el.classList.remove('hidden');
    setTimeout(function() { el.classList.add('hidden'); }, 6000);
}

// ── Google Sheets ────────────────────────────────────────────────────────────
// The dialog (includes/sheets_modal.php) validates the link and returns the same
// payload shape api/detect.php gives back, so a sheet import joins this wizard
// at step 2 and finishes through the identical mapping → preview → commit path.
window.pvSheetsOnValidated = function (data) {
    populateMappingUI(data);

    // populateMappingUI writes a "columns · rows" summary into the file line —
    // name the sheet instead, so it's obvious where these rows came from.
    if (data.sheet) {
        document.getElementById('file-name-display').textContent =
            data.sheet.title + ' — ' + data.sheet.worksheet;
    }

    goToStep(2);
};

// ── Scroll-reveal (connector animates in naturally via CSS) ──────────────────
// Initial state is handled by CSS .reveal-line
</script>


<!-- Post-import overlay — step 1: choose horizon, step 2: forecasting progress -->
<div id="af-overlay" class="af-overlay hidden">

    <!-- Step 1 — choose the forecast range -->
    <div id="af-choose" class="af-overlay-card">
        <h2 class="af-title">How far ahead should we forecast?</h2>
        <p class="af-sub">
            Choose how many days of demand to forecast for each product. Shorter ranges
            forecast more accurately. You can change this any time in Settings.
        </p>
        <div class="af-choose-input">
            <input type="number" id="af-horizon-input" min="1" max="60" value="30">
            <span>days ahead</span>
        </div>
        <p class="af-choose-hint">Between 1 and 60 days</p>
        <p class="af-choose-note">
            Forecasting runs in the background — you can start using ProVendor right away
            and watch the progress from any page.
        </p>
        <div id="af-start-error" class="af-start-error" style="display:none"></div>
        <button type="button" class="af-choose-btn" onclick="startPostImportForecast()">Start forecasting →</button>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/sheets_modal.php'; ?>
<?php require_once __DIR__ . '/../includes/confirm_modal.php'; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
</body>
</html>
