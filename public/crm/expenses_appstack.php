<?php
require_once __DIR__ . '/../loginAuth/auth.php';
require_once 'includes/functions.php';

requireLogin();
$user = getCurrentUser();
requirePermission('expenses.view');

$canEdit = userHasPermission('expenses.edit');
$canSend = userHasPermission('expenses.send');
$canApprove = userHasPermission('expenses.approve');

// Emailed receipts awaiting review (source='email_inbox', status='draft').
require_once dirname(__DIR__) . '/app/Modules/Expenses/Services/ReceiptInboxService.php';
$pendingReceipts = [];
$inboxVendors    = [];
// The one category list (ExpenseConstants) — this copy lacked Safety and Personal (2026-10-15).
if (!defined('EXPENSE_ACCOUNTING_CATEGORIES')) require_once APP_ROOT . '/Modules/Expenses/ExpenseConstants.php';
$inboxCategories = array_values(EXPENSE_ACCOUNTING_CATEGORIES);
if ($canEdit) {
    try {
        $pendingReceipts = (new ReceiptInboxService(getDB()))->listPending();
        if (!empty($pendingReceipts)) {
            $inboxVendors = getDB()->query(
                "SELECT id, name FROM vendors WHERE is_active = 1 ORDER BY name"
            )->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        error_log('[expenses] receipt inbox load: ' . $e->getMessage());
    }
}

// Quick mode: activated from schedule page "Receipt" button
$quickMode  = ($_GET['mode'] ?? '') === 'quick';
$returnTo   = $_GET['return'] ?? '';
// Auto-camera: navigate here from topbar button with ?trigger=camera — fire camera on load
$autoCamera = isset($_GET['trigger']) && $_GET['trigger'] === 'camera';

$pageTitle = $quickMode ? 'Snap Receipt' : 'Expenses';
$activePage = 'expenses';
$csrfToken = generateCSRFToken();
$mapsApiKey = defined('GOOGLE_MAPS_API_KEY') ? GOOGLE_MAPS_API_KEY : '';
$extraHead = '<meta name="csrf-token" content="' . htmlspecialchars($csrfToken) . '">'
           . '<link href="/crm/css/mobile-cards.css?v=20260502b" rel="stylesheet">'
           . '<script src="/crm/js/offline-receipts.js?v=20261128capt" defer></script>'
           . '<script src="/crm/js/label-capture.js?v=20261007" defer></script>'
           . '<script src="/crm/js/expense-split.js?v=20261007" defer></script>'
           . '<script src="/crm/js/penny-approve.js?v=' . (@filemtime(__DIR__ . '/js/penny-approve.js') ?: '20261014') . '" defer></script>'
           . '<script src="https://maps.googleapis.com/maps/api/js?key=' . htmlspecialchars($mapsApiKey, ENT_QUOTES, 'UTF-8') . '&libraries=places" async defer></script>';
?>
<?php $crewPage = true; // crew screen — slim vendor set inside the app (appstack_head.php) ?>
<?php include 'includes/appstack_head.php'; ?>

<!-- Offline / sync status banner -->
<div id="mw-offline-banner" class="mw-offline-banner" style="display:none;">
    <span class="mw-offline-icon">&#127793;</span>
    <span class="mw-offline-text">Offline — receipts will queue automatically</span>
    <span class="mw-offline-badge" id="mw-offline-pending-count">0</span>
    <button type="button" class="mw-offline-sync-btn" onclick="OfflineReceipts.syncNow().then(function(r){if(r.uploaded)loadExpenses();})">Retry</button>
</div>

<div class="mw-page-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <h1 class="mw-page-title">Expenses</h1>
    <?php if ($canApprove): ?>
    <a class="btn btn-sm btn-success" href="/crm/receipts-review_appstack.php" title="Check waiting receipts against the paper, the bank line and Penny's read">Review receipts</a>
    <?php endif; ?>
    <?php if ($canSend): ?>
    <button type="button" class="btn btn-sm btn-outline-primary" onclick="showReceiptExportModal()" title="Bundle confirmed receipts into a ZIP, email it, and free up disk space">
        <i data-feather="archive" style="width:15px;height:15px;"></i> Export / Archive receipts
    </button>
    <?php endif; ?>
    <!-- Team score widget — populated by loadTeamScoreWidget() -->
    <div id="mw-team-score-widget" style="display:none;" class="mw-team-score-widget">
        <a href="/crm/leaderboard_appstack.php" class="mw-tsw-link" title="View full leaderboard">
            <span class="mw-tsw-team-name" id="mw-tsw-name">My Team</span>
            <span class="mw-tsw-divider">·</span>
            <span class="mw-tsw-score" id="mw-tsw-score">—</span>
            <span class="mw-tsw-label">this week</span>
            <span class="mw-tsw-rank badge" id="mw-tsw-rank"></span>
        </a>
    </div>
</div>

<?php if ($canSend): ?>
<!-- ═══════ EXPORT / ARCHIVE RECEIPTS MODAL ═══════════════════════ -->
<div class="modal fade" id="receiptExportModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Export &amp; Archive Receipts</h5>
                <button type="button" class="btn-close" data-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted mb-3" style="font-size:13px;">
                    Bundles <strong>confirmed</strong> receipts (approved or forwarded) into a ZIP, emails it to your
                    configured recipients, then removes the full-size images from the server to reclaim disk space
                    (a thumbnail is kept). Leave the dates blank to export everything eligible.
                </p>
                <div class="row g-2">
                    <div class="col">
                        <label class="form-label">From</label>
                        <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#rxFrom"
                                data-mw-dp-range-group="receipt-export-range" data-mw-dp-range-role="start" aria-haspopup="true" aria-expanded="false">
                            <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            <span class="mw-datepicker-date" data-mw-dp-label></span>
                            <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <input type="date" class="form-control" id="rxFrom" hidden>
                    </div>
                    <div class="col">
                        <label class="form-label">To</label>
                        <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#rxTo"
                                data-mw-dp-range-group="receipt-export-range" data-mw-dp-range-role="end" aria-haspopup="true" aria-expanded="false">
                            <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            <span class="mw-datepicker-date" data-mw-dp-label></span>
                            <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <input type="date" class="form-control" id="rxTo" hidden>
                    </div>
                </div>
                <div id="rxResult" class="mt-3" style="display:none;font-size:13px;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="rxSubmit" onclick="submitReceiptExport()">Email &amp; archive</button>
            </div>
        </div>
    </div>
</div>
<script>
function showReceiptExportModal() {
    document.getElementById('rxResult').style.display = 'none';
    document.getElementById('rxResult').innerHTML = '';
    if (window.jQuery) { jQuery('#receiptExportModal').modal('show'); }
}
async function submitReceiptExport() {
    var btn = document.getElementById('rxSubmit');
    var resEl = document.getElementById('rxResult');
    var csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    btn.disabled = true;
    var original = btn.textContent;
    btn.textContent = 'Working…';
    resEl.style.display = 'block';
    resEl.className = 'mt-3 text-muted';
    resEl.textContent = 'Bundling and emailing receipts — this can take a moment for large ranges…';
    try {
        var r = await fetch('/crm/api/receipt-export.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf_token: csrf,
                date_from: document.getElementById('rxFrom').value || '',
                date_to: document.getElementById('rxTo').value || ''
            })
        });
        var d = await r.json();
        if (!d.success) {
            resEl.className = 'mt-3 text-danger';
            resEl.textContent = d.error || 'Export failed.';
        } else {
            var x = d.result || {};
            resEl.className = 'mt-3 text-success';
            if (x.status === 'archived') {
                var freedMb = ((x.freed_bytes || 0) / 1048576).toFixed(1);
                resEl.innerHTML = 'Done — archived <strong>' + (x.archived || 0) + '</strong> receipt(s) in '
                    + (x.zips || 0) + ' ZIP(s), emailed to ' + ((x.recipients || []).length) + ' recipient(s). '
                    + 'Freed about <strong>' + freedMb + ' MB</strong>.'
                    + (x.skipped ? ' ' + x.skipped + ' skipped.' : '');
            } else if (x.status === 'nothing_to_archive') {
                resEl.className = 'mt-3 text-muted';
                resEl.textContent = 'No confirmed receipts matched that range.';
            } else if (x.status === 'no_recipients') {
                resEl.className = 'mt-3 text-danger';
                resEl.textContent = 'No export recipients are configured — set them in Settings before archiving.';
            } else if (x.status === 'email_failed') {
                resEl.className = 'mt-3 text-danger';
                resEl.textContent = 'Email delivery failed, so nothing was deleted. Check the email settings and try again.';
            } else if (x.status === 'disabled') {
                resEl.className = 'mt-3 text-danger';
                resEl.textContent = 'Receipt archival is disabled in settings.';
            } else {
                resEl.textContent = 'Finished: ' + (x.status || 'ok') + '.';
            }
        }
    } catch (e) {
        resEl.style.display = 'block';
        resEl.className = 'mt-3 text-danger';
        resEl.textContent = 'Request failed: ' + e.message;
    } finally {
        btn.disabled = false;
        btn.textContent = original;
    }
}
</script>
<?php endif; ?>

<?php if ($canEdit && !empty($pendingReceipts)): ?>
<!-- ═══════ EMAILED RECEIPTS — PENDING REVIEW ═══════════════════════ -->
<div class="card mb-3 mw-receipt-inbox" id="receipt-inbox">
    <div class="card-header d-flex align-items-center justify-content-between">
        <span class="mw-ri-title">
            <i data-feather="mail" style="width:16px;height:16px;"></i>
            Receipts from email — pending review
            <span class="mw-ri-count"><?php echo count($pendingReceipts); ?></span>
        </span>
    </div>
    <div class="card-body p-0">
        <?php foreach ($pendingReceipts as $r): ?>
        <div class="mw-ri-row" data-expense-id="<?php echo (int)$r['id']; ?>">
            <div class="mw-ri-receipt">
                <?php if (!empty($r['receipt_media_id'])): ?>
                    <a href="/crm/api/serve-receipt.php?id=<?php echo (int)$r['receipt_media_id']; ?>" target="_blank" rel="noopener" class="mw-ri-thumb-link">
                        <i data-feather="<?php echo (strpos((string)$r['receipt_mime'], 'pdf') !== false) ? 'file-text' : 'image'; ?>" style="width:18px;height:18px;"></i>
                        View
                    </a>
                <?php else: ?>
                    <span class="text-muted small">no file</span>
                <?php endif; ?>
                <?php if (!empty($r['inbox_note'])): ?>
                    <span class="mw-ri-flag" title="<?php echo htmlspecialchars($r['inbox_note']); ?>"><?php echo htmlspecialchars($r['inbox_note']); ?></span>
                <?php endif; ?>
                <?php if (!empty($r['sender_email'])): ?>
                    <span class="mw-ri-from">from <?php echo htmlspecialchars($r['sender_email']); ?></span>
                <?php endif; ?>
            </div>
            <div class="mw-ri-fields">
                <label>Vendor
                    <select class="form-select form-select-sm mw-searchable mw-ri-vendor">
                        <option value="">— select —</option>
                        <?php foreach ($inboxVendors as $v): ?>
                            <option value="<?php echo (int)$v['id']; ?>" <?php echo ((int)$r['vendor_id'] === (int)$v['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($v['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Date
                    <button type="button" class="mw-datepicker-trigger mw-datepicker-trigger-sm" data-mw-dp-commit="input" data-mw-dp-target="#ri-date-<?php echo (int)$r['id']; ?>" aria-haspopup="true" aria-expanded="false">
                        <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        <span class="mw-datepicker-date" data-mw-dp-label></span>
                    </button>
                    <input type="date" id="ri-date-<?php echo (int)$r['id']; ?>" class="form-control form-control-sm mw-ri-date" hidden value="<?php echo htmlspecialchars((string)$r['expense_date']); ?>">
                </label>
                <label>Total
                    <input type="number" step="0.01" min="0" class="form-control form-control-sm mw-ri-total" value="<?php echo htmlspecialchars(number_format((float)$r['total'], 2, '.', '')); ?>">
                </label>
                <label>GST
                    <input type="number" step="0.01" min="0" class="form-control form-control-sm mw-ri-gst" value="<?php echo htmlspecialchars(number_format((float)$r['gst_amount'], 2, '.', '')); ?>">
                </label>
                <label>PST
                    <input type="number" step="0.01" min="0" class="form-control form-control-sm mw-ri-pst" value="<?php echo htmlspecialchars(number_format((float)$r['pst_amount'], 2, '.', '')); ?>">
                </label>
                <label>Category
                    <select class="form-select form-select-sm mw-ri-category">
                        <option value="">— select —</option>
                        <?php foreach ($inboxCategories as $c): ?>
                            <option value="<?php echo htmlspecialchars($c); ?>" <?php echo ((string)$r['accounting_category'] === $c) ? 'selected' : ''; ?>><?php echo htmlspecialchars($c); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="mw-ri-actions">
                <button type="button" class="btn btn-sm btn-primary" onclick="approveReceiptInbox(this)">Approve</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="dismissReceiptInbox(this)">Dismiss</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
<script src="/crm/js/receipt-inbox-tools.js?v=20261022a" defer></script>

<?php if ($canEdit): ?>
<!-- Hidden file inputs (must stay outside hidden containers for mobile access) -->
<input type="file" id="receiptFileInput" accept="image/*" capture="environment" class="d-none">
<input type="file" id="receiptGalleryInput" accept="image/*" class="d-none">

<!-- ═══════ RECEIPT CAPTURE AREA ═══════════════════════════════════ -->
<div class="card mb-3" id="receiptCaptureCard">
    <div class="card-body text-center" id="captureArea">
        <div id="capturePrompt">
            <button type="button" class="btn btn-lg btn-primary mw-capture-btn" onclick="triggerCamera()">
                <i data-feather="camera" style="width:28px;height:28px;"></i>
                <span>Snap Receipt</span>
            </button>
            <div class="mt-2">
                <label class="mw-gallery-link" for="receiptFileInput">
                    <i data-feather="image" style="width:14px;height:14px;"></i> Choose from gallery
                </label>
            </div>
        </div>

        <!-- Analyzing spinner (hidden by default) -->
        <div id="analyzeSpinner" style="display:none;">
            <div class="spinner-border text-primary mb-2" style="width:3rem;height:3rem;" role="status"></div>
            <p class="mb-0 text-muted" id="analyzeSpinnerLabel">Analyzing receipt…</p>
        </div>
    </div>
</div>

<!-- ═══════ RECEIPT REVIEW PANEL (hidden until photo processed) ═════ -->
<div class="card mb-3" id="receiptReviewPanel" style="display:none;">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0">Review Receipt</h5>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="resetCapture()">
            <i data-feather="x" style="width:14px;height:14px;"></i> Cancel
        </button>
    </div>
    <div class="card-body">
        <div class="row">
            <!-- Left: Receipt Preview -->
            <div class="col-md-5 mb-3 mb-md-0">
                <div class="mw-receipt-preview-container">
                    <img id="receiptPreviewImg" src="" alt="Receipt" class="mw-receipt-preview-img">
                </div>
                <div id="ocrStatusBadge" class="mt-2 text-center"></div>
                <?php if ($canEdit): ?>
                <div class="text-center mt-1" id="rvRescanArea" style="display:none;">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="rvRescanBtn" onclick="rescanFromReview()">
                        <i data-feather="refresh-cw" style="width:12px;height:12px;margin-right:3px;"></i> Rescan
                    </button>
                    <small class="text-muted d-block mt-1" style="font-size:.7rem;">Re-run OCR if items weren't detected</small>
                </div>
                <?php endif; ?>
            </div>
            <!-- Right: Pre-filled Form -->
            <div class="col-md-7">
                <input type="hidden" id="intakeMediaId">
                <input type="hidden" id="intakeOcrText">
                <input type="hidden" id="intakeOcrParsed">

                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small mb-0">Vendor
                            <span class="mw-confidence-dot" id="confVendor" title=""></span>
                        </label>
                        <input type="text" class="form-control form-control-sm" id="rvVendorSearch" placeholder="Search vendors..." autocomplete="off">
                        <input type="hidden" id="rvVendorId">
                        <div class="dropdown-menu w-100" id="rvVendorDropdown" style="max-height:200px;overflow-y:auto;"></div>
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-0">Date
                            <span class="mw-confidence-dot" id="confDate" title=""></span>
                        </label>
                        <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#rvDate" aria-haspopup="true" aria-expanded="false">
                            <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            <span class="mw-datepicker-date" data-mw-dp-label></span>
                            <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <input type="date" class="form-control form-control-sm" id="rvDate" hidden>
                    </div>
                    <div class="col-4">
                        <label class="form-label small mb-0">Amount</label>
                        <input type="number" class="form-control form-control-sm" id="rvAmount" step="0.01" min="0">
                    </div>
                    <div class="col-3">
                        <label class="form-label small mb-0">GST
                            <span class="mw-confidence-dot" id="confGst" title=""></span>
                        </label>
                        <input type="number" class="form-control form-control-sm" id="rvGst" step="0.01" min="0" value="0">
                    </div>
                    <div class="col-3">
                        <label class="form-label small mb-0">PST</label>
                        <input type="number" class="form-control form-control-sm" id="rvPst" step="0.01" min="0" value="0">
                    </div>
                    <div class="col-3">
                        <label class="form-label small mb-0">Recycling</label>
                        <input type="number" class="form-control form-control-sm" id="rvRecyclingTax" step="0.01" min="0" value="0" placeholder="0.00">
                    </div>
                    <div class="col-4">
                        <label class="form-label small mb-0">Total
                            <span class="mw-confidence-dot" id="confTotal" title=""></span>
                        </label>
                        <input type="number" class="form-control form-control-sm" id="rvTotal" step="0.01" min="0">
                    </div>
                    <!-- GST Math Warning (hidden) -->
                    <div class="col-12" id="rvGstMathWarning" style="display:none;">
                        <div class="mw-gst-math-warning">
                            <span><i data-feather="alert-circle" style="width:14px;height:14px;"></i> <span id="rvGstMathMsg">Tax math mismatch</span></span>
                            <button type="button" class="btn btn-sm btn-outline-warning" onclick="autoFixGstMath('rv')">Auto-fix</button>
                        </div>
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-0">Accounting Category
                            <span class="mw-confidence-dot" id="confCategory" title=""></span>
                        </label>
                        <select class="form-select form-select-sm" id="rvAcctCategory"></select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-0">GBP Category</label>
                        <select class="form-select form-select-sm" id="rvGbpCategory"></select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-0">Payment Method
                            <span class="mw-confidence-dot" id="confPayment" title=""></span>
                        </label>
                        <select class="form-select form-select-sm" id="rvPayment">
                            <option value="">Choose how you paid</option>
                            <option value="company_card">Company Card</option>
                            <option value="credit_card">Credit Card</option>
                            <option value="debit">Debit</option>
                            <option value="cash">Cash</option>
                            <option value="owner_paid">Paid personally (owner)</option>
                            <option value="etransfer">E-Transfer</option>
                            <option value="cheque">Cheque</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-0">Job #</label>
                        <input type="number" class="form-control form-control-sm" id="rvJobId" placeholder="Optional">
                    </div>
                    <div class="col-12">
                        <label class="form-label small mb-0">Description</label>
                        <input type="text" class="form-control form-control-sm" id="rvDescription">
                    </div>
                    <div class="col-12">
                        <label class="form-label small mb-0">Notes</label>
                        <textarea class="form-control form-control-sm" id="rvNotes" rows="1"></textarea>
                    </div>
                </div>

                <!-- Line Items from OCR -->
                <div class="mw-line-items-section" id="rvLineItemsSection" style="display:none;">
                    <button type="button" class="mw-line-items-toggle" onclick="toggleLineItems('rv')">
                        <i data-feather="list" style="width:12px;height:12px;"></i>
                        <span id="rvLineItemsCount">0</span> items detected
                    </button>
                    <div id="rvLineItemsList" style="display:none;">
                        <div id="rvLineItemsMeta" class="mw-li-meta"></div>
                        <table class="mw-line-items-table w-100"></table>
                    </div>
                </div>

                <!-- Vendor Product Matches (from receipt OCR) -->
                <div class="mw-vd-match-banner" id="rvProductMatchBanner" style="display:none;">
                    <div class="mw-vd-match-icon"><i data-feather="package" style="width:14px;height:14px;"></i></div>
                    <span id="rvProductMatchText">0 products recognized</span>
                    <a href="javascript:void(0)" id="rvProductMatchLink" class="mw-vd-match-viewlink" onclick="openVendorDetail(window.__lastMatchedVendorId)">View catalog</a>
                </div>

                <!-- Duplicate Warning (hidden until detected) -->
                <div class="mw-duplicate-warning" id="rvDuplicateWarning" style="display:none;">
                    <div class="mw-duplicate-warning-header">
                        <span><i data-feather="alert-triangle" style="width:16px;height:16px;"></i> Possible Duplicate</span>
                        <button type="button" class="mw-duplicate-warning-dismiss" onclick="dismissDuplicateWarning('rv')" title="Dismiss">&times;</button>
                    </div>
                    <div class="mw-duplicate-warning-body" id="rvDuplicateList"></div>
                </div>

                <div class="mt-3 d-flex gap-2">
                    <button type="button" class="btn btn-primary flex-grow-1" onclick="saveFromReview()">
                        <i data-feather="save" style="width:16px;height:16px;"></i> Save Expense
                    </button>
                    <?php if ($canSend): ?>
                    <button type="button" class="btn btn-success" onclick="saveAndSend()" title="Save and send to QuickBooks">
                        <i data-feather="send" style="width:16px;height:16px;"></i> Save & Send
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ── Post-Save Impact Card ────────────────────────────────────── -->
<div id="mw-impact-card" style="display:none;" class="card mb-3 mw-impact-card">
    <div class="card-body py-3">
        <div class="d-flex align-items-center justify-content-between mb-2">
            <h6 class="mb-0 fw-bold" id="mw-impact-vendor">Expense saved</h6>
            <button type="button" class="btn-close btn-close-sm" onclick="document.getElementById('mw-impact-card').style.display='none';" aria-label="Dismiss"></button>
        </div>
        <div id="mw-impact-body">
            <!-- Populated by showImpactCard() -->
        </div>
        <div class="d-flex gap-2 mt-3">
            <button class="btn btn-sm btn-outline-secondary flex-grow-1" onclick="document.getElementById('mw-impact-card').style.display='none';">
                <i data-feather="plus" style="width:14px;height:14px;"></i> Add Another
            </button>
            <?php if ($canSend): ?>
            <button class="btn btn-sm mw-btn-green" id="mw-impact-forward-btn" style="display:none;" onclick="forwardImpactExpense()">
                <i data-feather="send" style="width:14px;height:14px;"></i> Forward to QB
            </button>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ═══════ OCR LEARNING WIDGET ══════════════════════════════════ -->
<div class="mw-ocr-widget card mb-3" id="ocrLearningWidget" style="display:none;">
    <div class="card-header d-flex align-items-center justify-content-between py-2"
         style="cursor:pointer;" onclick="toggleOcrWidget()">
        <span class="d-flex align-items-center gap-2">
            <i data-feather="cpu" style="width:15px;height:15px;color:var(--mw-green);"></i>
            <span class="small fw-semibold" style="color:var(--mw-forest);">OCR Intelligence</span>
            <span class="badge mw-ocr-badge" id="ocrAccuracyBadge" style="display:none;"></span>
        </span>
        <i data-feather="chevron-down" style="width:14px;height:14px;" id="ocrWidgetChevron"></i>
    </div>
    <div id="ocrWidgetBody" class="card-body py-3" style="display:none;">
        <!-- Headline stats -->
        <div class="mw-ocr-stats-row mb-3">
            <div class="mw-ocr-stat">
                <div class="mw-ocr-stat-val" id="ocrStatLessons">—</div>
                <div class="mw-ocr-stat-label">lessons learned</div>
            </div>
            <div class="mw-ocr-stat">
                <div class="mw-ocr-stat-val" id="ocrStatVendors">—</div>
                <div class="mw-ocr-stat-label">vendors tracked</div>
            </div>
            <div class="mw-ocr-stat">
                <div class="mw-ocr-stat-val" id="ocrStatAccuracy">—</div>
                <div class="mw-ocr-stat-label">avg accuracy</div>
            </div>
        </div>

        <!-- Vendor accuracy bars -->
        <div id="ocrVendorBars" class="mb-3"></div>

        <!-- Monthly sparkline -->
        <div id="ocrSparklineWrap" style="display:none;">
            <div class="mw-ocr-spark-label small text-muted mb-1">Lessons per month</div>
            <div class="mw-ocr-sparkline" id="ocrSparkline"></div>
        </div>

        <div id="ocrNoData" class="text-center text-muted small py-2" style="display:none;">
            No OCR data yet — scan a receipt to start training the system.
        </div>
    </div>
</div>

<!-- Tabs -->
<ul class="nav nav-tabs mb-3" role="tablist">
    <li class="nav-item">
        <a class="nav-link active" data-toggle="tab" href="#expenses-tab" role="tab">Expenses</a>
    </li>
    <li class="nav-item">
        <a class="nav-link" data-toggle="tab" href="#vendors-tab" role="tab">Vendors</a>
    </li>
    <li class="nav-item">
        <a class="nav-link" data-toggle="tab" href="#send-log-tab" role="tab">Send Log</a>
    </li>
    <?php if ($canApprove): ?>
    <li class="nav-item">
        <a class="nav-link" data-toggle="tab" href="#approvals-tab" role="tab">
            Approvals <span class="badge bg-warning text-dark ms-1" id="approvalBadgeCount" style="display:none;">0</span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link" data-toggle="tab" href="#review-queue-tab" role="tab">
            Review Queue <span class="badge bg-info text-dark ms-1" id="reviewQueueBadgeCount" style="display:none;">0</span>
        </a>
    </li>
    <?php endif; ?>
</ul>

<div class="tab-content">

<!-- ───── Expenses List Tab ──────────────────────────────────────── -->
<div class="tab-pane fade show active" id="expenses-tab" role="tabpanel">

    <!-- Filters -->
    <div class="card mb-3">
        <div class="card-body py-2">
            <div class="row align-items-end g-2">
                <div class="col-md-2">
                    <label class="form-label small mb-0">From</label>
                    <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#filterDateFrom"
                            data-mw-dp-range-group="expense-filter-range" data-mw-dp-range-role="start" aria-haspopup="true" aria-expanded="false">
                        <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        <span class="mw-datepicker-date" data-mw-dp-label></span>
                        <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <input type="date" class="form-control form-control-sm" id="filterDateFrom" hidden>
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-0">To</label>
                    <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#filterDateTo"
                            data-mw-dp-range-group="expense-filter-range" data-mw-dp-range-role="end" aria-haspopup="true" aria-expanded="false">
                        <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        <span class="mw-datepicker-date" data-mw-dp-label></span>
                        <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <input type="date" class="form-control form-control-sm" id="filterDateTo" hidden>
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-0">Category</label>
                    <select class="form-select form-select-sm" id="filterCategory">
                        <option value="">All</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-0">Status</label>
                    <select class="form-select form-select-sm" id="filterStatus">
                        <option value="">All</option>
                        <option value="draft">Draft</option>
                        <option value="approved">Approved</option>
                        <option value="rejected">Rejected</option>
                        <option value="forwarded">Forwarded</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-0">Search</label>
                    <input type="text" class="form-control form-control-sm" id="filterSearch" placeholder="Vendor, notes...">
                </div>
                <div class="col-md-2 d-flex gap-1">
                    <button class="btn btn-sm btn-primary flex-grow-1" onclick="loadExpenses()">Filter</button>
                    <button class="btn btn-sm btn-outline-secondary" onclick="clearFilters()">Clear</button>
                    <button class="btn btn-sm btn-outline-success" onclick="exportCSV()" title="Export CSV">
                        <i data-feather="download" style="width:14px;height:14px;"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Budget Variance Cards -->
    <div class="row mb-3" id="budgetCards" style="display:none;"></div>

    <!-- Stats Summary -->
    <div class="row mb-3" id="expenseStats" style="display:none;">
        <div class="col-md-3">
            <div class="card">
                <div class="card-body py-2 text-center">
                    <div class="text-muted small">This Month</div>
                    <div class="h5 mb-0" id="statTotal">$0.00</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body py-2 text-center">
                    <div class="text-muted small">Expenses</div>
                    <div class="h5 mb-0" id="statCount">0</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body py-2 text-center">
                    <div class="text-muted small">Forwarded</div>
                    <div class="h5 mb-0" id="statForwarded">0</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body py-2 text-center">
                    <div class="text-muted small">Drafts</div>
                    <div class="h5 mb-0" id="statDrafts">0</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Expenses Table -->
    <div class="card">
        <?php if ($canEdit): ?>
        <div class="card-header py-2 d-flex align-items-center justify-content-between" id="bulkActionsBar" style="display:none!important;">
            <span class="text-muted small" id="bulkSelectedCount">0 selected</span>
            <button class="btn btn-sm btn-outline-danger" onclick="deleteSelected()" id="bulkDeleteBtn">
                <i data-feather="trash-2" style="width:13px;height:13px;"></i> Delete Selected
            </button>
        </div>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="mw-table">
                <thead>
                    <tr>
                        <?php if ($canEdit): ?>
                        <th style="width:32px;"><input type="checkbox" id="selectAllExpenses" title="Select all" onchange="toggleSelectAll(this.checked)"></th>
                        <?php endif; ?>
                        <th data-sort="date" onclick="sortExpenses('date')" class="mw-sortable mw-sort-desc">Date</th>
                        <th data-sort="vendor" onclick="sortExpenses('vendor')" class="mw-sortable">Vendor</th>
                        <th data-sort="category" onclick="sortExpenses('category')" class="mw-sortable">Category</th>
                        <th data-sort="total" onclick="sortExpenses('total')" class="mw-sortable text-end">Total</th>
                        <th>Job</th>
                        <th data-sort="status" onclick="sortExpenses('status')" class="mw-sortable">Status</th>
                        <th class="text-center" title="OCR Confidence">Conf</th>
                        <th>Receipt</th>
                        <th class="text-center" title="Linked to a bank line">Bank</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="expensesTableBody">
                    <tr><td colspan="11" class="text-center py-4 text-muted">Loading...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Pagination -->
    <div class="d-flex justify-content-between align-items-center mt-3" id="expensePagination" style="display:none!important;">
        <div class="text-muted small" id="paginationInfo"></div>
        <nav>
            <ul class="pagination pagination-sm mb-0" id="paginationLinks"></ul>
        </nav>
    </div>
</div>

<!-- ───── Vendors Tab ────────────────────────────────────────────── -->
<div class="tab-pane fade" id="vendors-tab" role="tabpanel">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="mb-0">Vendor Directory</h5>
        <?php if ($canEdit): ?>
        <button class="btn btn-sm btn-primary" onclick="showVendorModal()">
            <i data-feather="plus-circle" style="width:14px;height:14px;"></i> Add Vendor
        </button>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="mw-table">
                <thead>
                    <tr>
                        <th>Vendor</th>
                        <th>Aliases</th>
                        <th>Category</th>
                        <th>Products</th>
                        <th>Total Spent</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="vendorsTableBody">
                    <tr><td colspan="6" class="text-center py-4 text-muted">Loading...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ───── Send Log Tab ───────────────────────────────────────────── -->
<div class="tab-pane fade" id="send-log-tab" role="tabpanel">
    <!-- QB Status Widget -->
    <div class="card mb-3">
        <div class="card-body py-2 px-3">
            <div class="d-flex align-items-center mb-1">
                <i data-feather="book-open" style="width:14px;height:14px;" class="me-2 text-muted"></i>
                <small class="fw-bold text-muted text-uppercase" style="letter-spacing:.05em;">QuickBooks Status</small>
            </div>
            <div id="mw-qb-status-widget"><small class="text-muted">Loading…</small></div>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h5 class="card-title mb-0">Receipt Forwarding Log</h5></div>
        <div class="table-responsive">
            <table class="mw-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Expense</th>
                        <th>To</th>
                        <th>Subject</th>
                        <th>Status</th>
                        <th>Sent By</th>
                    </tr>
                </thead>
                <tbody id="sendLogBody">
                    <tr><td colspan="6" class="text-center py-4 text-muted">Loading...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($canApprove): ?>
<!-- ───── Approvals Tab ──────────────────────────────────────────── -->
<div class="tab-pane fade" id="approvals-tab" role="tabpanel">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">Expenses Awaiting Approval</h5>
            <small class="text-muted">High-risk expenses auto-routed for review</small>
        </div>
        <div class="table-responsive">
            <table class="mw-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Vendor</th>
                        <th>Category</th>
                        <th class="text-end">Total</th>
                        <th>Risk</th>
                        <th>Flags</th>
                        <th>Created By</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="approvalsTableBody">
                    <tr><td colspan="8" class="text-center py-4 text-muted">Loading...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ───── Review Queue Tab ───────────────────────────────────────── -->
<div class="tab-pane fade" id="review-queue-tab" role="tabpanel">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h5 class="card-title mb-0">Ready to Forward</h5>
                <small class="text-muted">Auto-approved expenses awaiting QB forwarding. Review before sending.</small>
            </div>
            <div class="d-flex gap-2">
                <button class="btn btn-sm btn-outline-secondary" onclick="loadReviewQueue()">
                    <i data-feather="refresh-cw" style="width:14px;height:14px;"></i> Refresh
                </button>
                <button class="btn btn-sm mw-btn-green" id="forwardSelectedBtn" style="display:none;" onclick="forwardSelectedToQB()">
                    <i data-feather="send" style="width:14px;height:14px;"></i> Forward Selected
                </button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="mw-table">
                <thead>
                    <tr>
                        <th style="width:36px;"><input type="checkbox" id="rqSelectAll" onchange="rqToggleAll(this.checked)" title="Select all"></th>
                        <th>Date</th>
                        <th>Vendor</th>
                        <th>Category</th>
                        <th>Job</th>
                        <th class="text-end">Total</th>
                        <th>Receipt</th>
                        <th>Saved</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="reviewQueueBody">
                    <tr><td colspan="9" class="text-center py-4 text-muted">Loading…</td></tr>
                </tbody>
            </table>
        </div>
        <div class="card-footer d-flex justify-content-between align-items-center">
            <small class="text-muted" id="reviewQueueFooter">—</small>
            <button class="btn btn-sm btn-outline-secondary" onclick="loadReviewQueue()">Reload</button>
        </div>
    </div>
</div>
<?php endif; ?>

</div><!-- /tab-content -->

<!-- ═══════ INLINE JOB ASSIGN POPOVER ════════════════════════════════ -->
<div id="jobAssignPopover" style="display:none;position:fixed;z-index:9999;background:#fff;border:1px solid #dee2e6;border-radius:6px;box-shadow:0 4px 16px rgba(0,0,0,.15);padding:12px;min-width:260px;">
    <div style="font-size:.8rem;font-weight:600;color:var(--mw-dark);margin-bottom:8px;">
        <i data-feather="link" style="width:13px;height:13px;vertical-align:-1px;"></i> <span id="jobPopoverTitle">Assign to Job Plan</span>
    </div>
    <input type="hidden" id="jobPopoverExpenseId">
    <div style="position:relative;">
        <input type="text" id="jobPopoverSearch" class="form-control form-control-sm mb-1" placeholder="Search by #, service, or address…" autocomplete="off" style="width:100%;">
        <input type="hidden" id="jobPopoverInput">
        <div id="jobPopoverDropdown" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:10000;background:#fff;border:1px solid #dee2e6;border-radius:4px;max-height:200px;overflow-y:auto;font-size:.8rem;box-shadow:0 2px 8px rgba(0,0,0,.1);"></div>
    </div>
    <div id="jobPopoverSelected" style="display:none;margin-bottom:6px;">
        <span class="badge bg-success" id="jobPopoverSelectedBadge" style="font-size:.75rem;"></span>
    </div>
    <div class="d-flex gap-1">
        <button class="btn btn-sm btn-primary flex-grow-1" onclick="saveJobPopover()">Save</button>
        <button class="btn btn-sm btn-outline-danger" id="jobPopoverUnlinkBtn" style="display:none;" onclick="unlinkJobPopover()" title="Remove job link">Unlink</button>
        <button class="btn btn-sm btn-outline-secondary" onclick="closeJobPopover()">Cancel</button>
    </div>
</div>

<!-- ═══════ REJECTION REASON MODAL ══════════════════════════════════ -->
<?php if ($canApprove): ?>
<div class="modal fade" id="rejectModal" tabindex="-1">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Reject Expense</h5>
                <button type="button" class="btn-close" data-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="rejectExpenseId">
                <label class="form-label">Reason for rejection <span class="text-danger">*</span></label>
                <textarea class="form-control" id="rejectReason" rows="3" placeholder="Explain why this expense is being rejected..."></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" onclick="confirmReject()">Reject</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>


<!-- ═══════════════════════════════════════════════
     MOBILE: Receipt Snapper View (hidden on desktop)
     ═══════════════════════════════════════════════ -->
<div class="mw-mc-container" data-page="expenses">

    <!-- Fixed Top Bar -->
    <div class="mw-mc-topbar">
        <div class="mw-mc-topbar-left">
            <div class="mw-mc-topbar-day">Receipts</div>
            <div class="mw-mc-topbar-date"><?php echo date('M j, Y'); ?></div>
        </div>
        <div class="mw-mc-topbar-center"></div>
        <div class="mw-mc-topbar-right">
            <div class="mw-mc-expense-month-pill" id="mobileMonthTotal">
                <span class="mw-mc-expense-month-label">This month</span>
                <span class="mw-mc-expense-month-value" id="mobileStatTotal">$0</span>
            </div>
        </div>
    </div>

    <!-- Scrollable Content Area -->
    <div class="mw-mc-scroll-area" id="mobileExpenseScrollArea">

        <?php if ($canEdit): ?>
        <!-- Receipt Capture Hero -->
        <div class="mw-mc-expense-capture" id="mobileCaptureArea">
            <div class="mw-mc-expense-capture-inner">

                <button type="button" class="mw-mc-expense-snap-btn" onclick="triggerCamera()">
                    <div class="mw-mc-expense-snap-icon">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 19a2 2 0 01-2 2H3a2 2 0 01-2-2V8a2 2 0 012-2h4l2-3h6l2 3h4a2 2 0 012 2z"/><circle cx="12" cy="13" r="4"/></svg>
                    </div>
                    <div class="mw-mc-expense-snap-text">
                        <span class="mw-mc-expense-snap-title">Snap Receipt</span>
                        <span class="mw-mc-expense-snap-sub">Take a photo or choose from gallery</span>
                    </div>
                </button>
                <div class="mw-mc-expense-capture-actions">
                    <button type="button" class="mw-mc-expense-action-chip" onclick="triggerCamera()">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 19a2 2 0 01-2 2H3a2 2 0 01-2-2V8a2 2 0 012-2h4l2-3h6l2 3h4a2 2 0 012 2z"/><circle cx="12" cy="13" r="4"/></svg>
                        Camera
                    </button>
                    <button type="button" class="mw-mc-expense-action-chip" onclick="document.getElementById('receiptGalleryInput').click()">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                        Gallery
                    </button>
                    <button type="button" class="mw-mc-expense-action-chip" onclick="mobileManualEntry()">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                        Manual
                    </button>
                    <!-- Product / machine label: same upload + OCR, never an expense (label-capture.js) -->
                    <button type="button" class="mw-mc-expense-action-chip" onclick="triggerLabelCamera()" title="Photo of a product bag or a machine's nameplate — Penny or Otto will propose adding it">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.59 13.41l-7.17 7.17a2 2 0 01-2.83 0L2 12V2h10l8.59 8.59a2 2 0 010 2.82z"/><circle cx="7" cy="7" r="1.5"/></svg>
                        Label
                    </button>
                </div>
                <div class="mw-lc-status" id="mwLabelStatus" hidden></div>
            </div>
        </div>

        <!-- Analyzing Spinner (hidden by default) -->
        <div class="mw-mc-expense-spinner" id="mobileAnalyzeSpinner" style="display:none;">
            <div class="mw-mc-expense-spinner-ring">
                <div class="spinner-dot"></div>
            </div>
            <div class="mw-mc-expense-spinner-text">
                <span class="mw-mc-expense-spinner-title">Analyzing receipt...</span>
                <span class="mw-mc-expense-spinner-sub">Reading text and matching vendor</span>
            </div>
        </div>

        <!-- Hidden fields for job/contact/property auto-linking -->
        <input type="hidden" id="mobileRvPropertyId">
        <input type="hidden" id="mobileRvContactId">

        <!-- Mobile Review Panel (hidden until receipt captured) -->
        <div class="mw-mc-expense-review" id="mobileReviewPanel" style="display:none;">
            <div class="mw-mc-expense-review-header">
                <div class="mw-mc-expense-review-header-left">
                    <span class="mw-mc-expense-review-title">Review Receipt</span>
                    <span class="mw-mc-expense-review-badge" id="mobileOcrBadge"></span>
                </div>
                <button type="button" class="mw-mc-expense-review-cancel" onclick="mobileResetReview()">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </button>
            </div>

            <!-- Receipt thumbnail — compact strip, tap to view full size -->
            <div class="mw-mc-expense-review-img-compact" id="mobileReceiptWrap" onclick="toggleMobileReceiptExpand()">
                <img id="mobileReceiptImg" src="" alt="Receipt">
            </div>

            <!-- Duplicate warnings (exact image hash or same amount/date/vendor). The desktop
                 card's #rvDuplicateWarning is hidden under the fixed mobile container, so
                 mobile users never saw either warning before this. -->
            <div class="mw-mc-expense-dup-warning" id="mobileDuplicateWarning" style="display:none;" role="alert">
                <div class="mw-mc-expense-dup-warning-body" id="mobileDuplicateList"></div>
                <button type="button" class="mw-mc-expense-dup-warning-dismiss" onclick="dismissDuplicateWarning('mobile')" aria-label="Dismiss">&times;</button>
            </div>

            <div class="mw-mc-expense-review-form">
                <!-- Top row: Total prominently displayed -->
                <div class="mw-mc-expense-total-hero">
                    <label>Total</label>
                    <div class="mw-mc-expense-total-input-wrap">
                        <span class="mw-mc-expense-currency">$</span>
                        <input type="number" id="mobileRvTotal" step="0.01" min="0" inputmode="decimal" placeholder="0.00" oninput="recalcMobileSubtotal(); clearMobileFieldError(this.closest('.mw-mc-expense-total-input-wrap'))">
                        <span class="mw-mc-expense-conf-dot" id="mobileConfTotal"></span>
                    </div>
                </div>

                <!-- Tax breakdown — collapsed by default, auto-opens when taxes detected or math fails -->
                <div class="mw-mc-expense-tax-section" id="mobileTaxSection">
                    <button type="button" class="mw-mc-expense-tax-toggle" onclick="toggleMobileTaxes()">
                        <span id="mobileTaxSummary" class="mw-mc-expense-tax-summary-text">Add tax breakdown</span>
                        <svg class="mw-mc-expense-chevron" id="mobileTaxChevron" width="14" height="14"
                             viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <polyline points="6 9 12 15 18 9"/>
                        </svg>
                    </button>
                    <div class="mw-mc-expense-tax-fields" id="mobileTaxFields" style="display:none;">
                        <div class="mw-mc-expense-field-row">
                            <div class="mw-mc-expense-field">
                                <label>Subtotal</label>
                                <input type="number" id="mobileRvAmount" step="0.01" min="0" inputmode="decimal" placeholder="0.00" oninput="recalcMobileTotal()">
                            </div>
                            <div class="mw-mc-expense-field">
                                <label>GST</label>
                                <input type="number" id="mobileRvGst" step="0.01" min="0" value="0" inputmode="decimal" placeholder="0.00" oninput="recalcMobileTotal()">
                            </div>
                        </div>
                        <div class="mw-mc-expense-field-row">
                            <div class="mw-mc-expense-field">
                                <label>PST</label>
                                <input type="number" id="mobileRvPst" step="0.01" min="0" value="0" inputmode="decimal" placeholder="0.00" oninput="recalcMobileTotal()">
                            </div>
                            <div class="mw-mc-expense-field">
                                <label>Recycling</label>
                                <input type="number" id="mobileRvRecyclingTax" step="0.01" min="0" value="0" inputmode="decimal" placeholder="0.00" oninput="recalcMobileTotal()">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mw-mc-expense-field">
                    <label>Vendor <span class="mw-mc-expense-conf-dot" id="mobileConfVendor"></span></label>
                    <input type="text" id="mobileRvVendor" placeholder="Start typing vendor name..." autocomplete="off">
                    <input type="hidden" id="mobileRvVendorId">
                    <div class="mw-mc-expense-vendor-dropdown" id="mobileVendorDropdown"></div>
                </div>

                <div class="mw-mc-expense-field-row">
                    <div class="mw-mc-expense-field">
                        <label>Date</label>
                        <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#mobileRvDate" aria-haspopup="true" aria-expanded="false">
                            <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            <span class="mw-datepicker-date" data-mw-dp-label></span>
                            <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <input type="date" id="mobileRvDate" hidden>
                    </div>
                    <div class="mw-mc-expense-field">
                        <label>Category</label>
                        <select id="mobileRvCategory"></select>
                    </div>
                </div>

                <div class="mw-mc-expense-field-row">
                    <div class="mw-mc-expense-field">
                        <label>Payment</label>
                        <select id="mobileRvPayment">
                            <option value="">Choose how you paid</option>
                            <option value="company_card">Company Card</option>
                            <option value="credit_card">Credit Card</option>
                            <option value="debit">Debit</option>
                            <option value="cash">Cash</option>
                            <option value="owner_paid">Paid personally (owner)</option>
                            <option value="etransfer">E-Transfer</option>
                            <option value="cheque">Cheque</option>
                        </select>
                    </div>
                    <div class="mw-mc-expense-field">
                        <label>Job</label>
                        <div class="mw-mc-expense-prejob-list" id="mobileJobPills">
                            <button type="button" class="mw-mc-expense-job-pill mw-mc-expense-job-pill-none mw-mc-expense-job-pill-active" id="mobileJobNoneBtn" onclick="mobileSelectJobNone()">
                                <span class="mw-mc-expense-job-pill-name">No Job</span>
                            </button>
                            <!-- OCR-suggested jobs injected by renderJobPills() -->
                        </div>
                        <div class="mw-mc-expense-prejob-search-wrap" style="margin-top:6px;">
                            <input type="text" id="mobileRvJobSearch" class="mw-mc-expense-prejob-search" placeholder="Search jobs…" autocomplete="off">
                            <div id="mobileRvJobDropdown" class="mw-mc-expense-prejob-dropdown" style="display:none;"></div>
                        </div>
                        <input type="hidden" id="mobileRvJobId">
                    </div>
                </div>

                <div class="mw-mc-expense-field">
                    <label>Description</label>
                    <input type="text" id="mobileRvDescription" placeholder="What was this for?">
                </div>

                <!-- Line Items (if OCR detected) -->
                <div class="mw-mc-expense-line-items" id="mobileLineItemsSection" style="display:none;">
                    <button type="button" class="mw-mc-expense-line-items-toggle" onclick="toggleMobileLineItems()">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
                        <span id="mobileLineItemsCount">0</span> items detected
                        <svg class="mw-mc-expense-chevron" id="mobileLineItemsChevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div class="mw-mc-expense-li-meta" id="mobileLineItemsMeta"></div>
                    <div class="mw-mc-expense-line-items-list" id="mobileLineItemsList" style="display:none;"></div>
                </div>

                <!-- Mobile is capture-only: the receipt is submitted for desktop review
                     (status pending_approval). Correcting and sending to accounting is the
                     admin's job on the desktop — those corrections are the learning signal. -->
                <div class="mw-mc-expense-save-row">
                    <button type="button" class="mw-mc-expense-save-btn" onclick="mobileSaveExpense(false)">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                        Submit for Review
                    </button>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Quick Stats Row -->
        <div class="mw-mc-expense-quick-stats" id="mobileQuickStats">
            <div class="mw-mc-expense-stat">
                <span class="mw-mc-expense-stat-value" id="mobileStatCount">0</span>
                <span class="mw-mc-expense-stat-label">Receipts</span>
            </div>
            <div class="mw-mc-expense-stat-divider"></div>
            <div class="mw-mc-expense-stat">
                <span class="mw-mc-expense-stat-value" id="mobileStatDrafts">0</span>
                <span class="mw-mc-expense-stat-label">Drafts</span>
            </div>
            <div class="mw-mc-expense-stat-divider"></div>
            <div class="mw-mc-expense-stat">
                <span class="mw-mc-expense-stat-value" id="mobileStatSent">0</span>
                <span class="mw-mc-expense-stat-label">Sent</span>
            </div>
        </div>

        <!-- Recent Expenses -->
        <div class="mw-mc-section-label-row">
            <div class="mw-mc-section-label" id="mobileExpenseListLabel">Recent Expenses</div>
            <div class="mw-mc-section-label-actions">
                <?php if ($canSend): ?>
                <button type="button" class="mw-mc-section-action-btn" id="mobileArchiveBtn" onclick="mobileTriggerArchiveExport()" title="Archive & export confirmed receipts to accounting">
                    <i data-feather="archive" style="width:14px;height:14px;"></i>
                </button>
                <?php endif; ?>
                <?php if ($canApprove): ?>
                <button type="button" class="mw-mc-section-action-btn" id="mobileSelectToggle" onclick="toggleMobileSelectMode()">Select</button>
                <?php endif; ?>
            </div>
        </div>
        <div id="mobileExpenseList">
            <div class="mw-mc-empty">
                <div class="mw-mc-empty-icon">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity="0.3"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                </div>
                <div class="mw-mc-empty-text">Loading...</div>
            </div>
        </div>

    </div><!-- /.mw-mc-scroll-area -->

    <!-- Bulk Approve/Reject Bar — shown while select mode has 1+ items checked -->
    <div class="mw-mc-bulk-action-bar" id="mobileBulkActionBar" style="display:none;">
        <span class="mw-mc-bulk-count" id="mobileBulkCount">0 selected</span>
        <div class="mw-mc-bulk-action-buttons">
            <button type="button" class="mw-mc-bulk-btn mw-mc-bulk-reject" onclick="mobileBulkReject()">Reject</button>
            <button type="button" class="mw-mc-bulk-btn mw-mc-bulk-approve" onclick="mobileBulkApprove()">Approve</button>
        </div>
    </div>

    <!-- Fixed Bottom Bar -->
    <div class="mw-mc-bottombar">
        <a href="/crm/jobs/schedule.php" class="mw-mc-bottombar-btn">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
            <span>Schedule</span>
        </a>
        <button type="button" class="mw-mc-bottombar-btn mw-mc-fab-snap" onclick="triggerCamera()">
            <div class="mw-mc-fab-snap-inner">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 19a2 2 0 01-2 2H3a2 2 0 01-2-2V8a2 2 0 012-2h4l2-3h6l2 3h4a2 2 0 012 2z"/><circle cx="12" cy="13" r="4"/></svg>
            </div>
            <span>Snap</span>
        </button>
        <button type="button" class="mw-mc-bottombar-btn" onclick="mobileScrollToExpenses()">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
            <span>History</span>
        </button>
    </div>

    <!-- Mobile Success Toast (hidden) -->
    <div class="mw-mc-expense-toast" id="mobileExpenseToast">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
        <span id="mobileExpenseToastText">Saved!</span>
    </div>

</div><!-- /.mw-mc-container -->


<!-- ═══════ EDIT EXPENSE MODAL (for editing existing) ═══════════════ -->
<div class="modal fade" id="expenseModal" tabindex="-1">
    <div class="modal-dialog modal-xl">
        <div class="modal-content mw-expense-modal">
            <div class="modal-header border-0 pb-0">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="expenseModalTitle">Edit Expense</h5>
                    <small class="text-muted" id="expenseModalSubtitle"></small>
                </div>
                <div class="mw-modal-header-actions">
                    <?php if ($canEdit): ?>
                    <button type="button" class="mw-modal-ghost-btn" id="expRescanBtn" onclick="rescanReceipt()" title="Re-run OCR on the receipt image to detect items" style="display:none;">
                        <i data-feather="refresh-cw" style="width:12px;height:12px;"></i> Rescan
                    </button>
                    <?php endif; ?>
                    <button type="button" class="mw-modal-close" data-dismiss="modal" aria-label="Close">
                        <i data-feather="x"></i>
                    </button>
                </div>
            </div>
            <div class="modal-body pt-3">
                <input type="hidden" id="expenseId">
                <input type="hidden" id="expReceiptMediaId">
                <input type="file" id="expReceiptUploadInput" accept="image/*" style="display:none">
                <div class="row">
                    <!-- Left: Receipt Image (shown only when image exists) -->
                    <div class="col-lg-5" id="expReceiptCol" style="display:none;">
                        <div class="mw-modal-receipt-preview" onclick="openLightbox(this.querySelector('img')?.src)">
                            <img id="expReceiptImg" src="" alt="Receipt">
                        </div>
                        <!-- An emailed receipt (the email itself): shown sandboxed — no scripts, no forms -->
                        <iframe id="expReceiptFrame" class="mw-modal-receipt-frame" sandbox="" referrerpolicy="no-referrer" title="Emailed receipt" hidden></iframe>
                    </div>
                    <!-- Right: Form Fields -->
                    <div class="col-lg-7" id="expFormCol">
                        <!-- Penny's read: her pending suggestion where it differs (/crm/js/penny-read.js, PennyReadService) -->
                        <div id="expPennyRead" hidden></div>
                        <!-- Otto: the supplier stop this receipt came from + his job pick (/crm/js/supplier-stop.js, SupplierJobSuggestService) -->
                        <div id="expSupplierStop" hidden></div>
                        <!-- Section: Purchase Details -->
                        <div class="mw-expense-form-section">
                            <h6 class="mw-expense-form-section-title"><i data-feather="shopping-bag"></i> Purchase Details</h6>
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Date <span class="text-danger">*</span></label>
                                    <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#expDate" aria-haspopup="true" aria-expanded="false">
                                        <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                        <span class="mw-datepicker-date" data-mw-dp-label></span>
                                        <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                    </button>
                                    <input type="date" class="form-control" id="expDate" required hidden>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Vendor</label>
                                    <input type="text" class="form-control" id="expVendorSearch" placeholder="Search vendors..." autocomplete="off">
                                    <input type="hidden" id="expVendorId">
                                    <div class="dropdown-menu w-100" id="vendorDropdown" style="max-height:200px;overflow-y:auto;"></div>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Payment Method</label>
                                    <select class="form-select" id="expPayment">
                                        <option value="">Choose how you paid</option>
                                        <option value="company_card">Company Card</option>
                                        <option value="credit_card">Credit Card</option>
                                        <option value="debit">Debit</option>
                                        <option value="cash">Cash</option>
                            <option value="owner_paid">Paid personally (owner)</option>
                                        <option value="etransfer">E-Transfer</option>
                                        <option value="cheque">Cheque</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- Section: Matched Transaction -->
                        <div class="mw-expense-form-section">
                            <h6 class="mw-expense-form-section-title"><i data-feather="link"></i> Matched Transaction</h6>
                            <div id="expMatchArea"></div>
                        </div>

                        <!-- Section: Amounts -->
                        <div class="mw-expense-form-section">
                            <h6 class="mw-expense-form-section-title"><i data-feather="dollar-sign"></i> Amounts</h6>
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Subtotal</label>
                                    <div class="input-group">
                                        <span class="input-group-text">$</span>
                                        <input type="number" class="form-control" id="expAmount" step="0.01" min="0" placeholder="0.00">
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">GST (5%)</label>
                                    <div class="input-group">
                                        <span class="input-group-text">$</span>
                                        <input type="number" class="form-control" id="expGst" step="0.01" min="0" value="0" placeholder="0.00">
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">PST</label>
                                    <div class="input-group">
                                        <span class="input-group-text">$</span>
                                        <input type="number" class="form-control" id="expPst" step="0.01" min="0" value="0" placeholder="0.00">
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Recycling Tax</label>
                                    <div class="input-group">
                                        <span class="input-group-text">$</span>
                                        <input type="number" class="form-control" id="expRecyclingTax" step="0.01" min="0" value="0" placeholder="0.00">
                                    </div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label fw-bold">Total <span class="text-danger">*</span></label>
                                    <div class="input-group mw-total-input-group">
                                        <span class="input-group-text">$</span>
                                        <input type="number" class="form-control fw-bold" id="expTotal" step="0.01" min="0" required placeholder="0.00">
                                    </div>
                                </div>
                                <!-- GST Math Warning -->
                                <div class="col-12" id="expGstMathWarning" style="display:none;">
                                    <div class="mw-gst-math-warning">
                                        <span><i data-feather="alert-circle" style="width:14px;height:14px;"></i> <span id="expGstMathMsg">Tax math mismatch</span></span>
                                        <button type="button" class="btn btn-sm btn-outline-warning" onclick="autoFixGstMath('exp')">Auto-fix</button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Section: Classification -->
                        <div class="mw-expense-form-section">
                            <h6 class="mw-expense-form-section-title"><i data-feather="tag"></i> Classification</h6>
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Accounting Category</label>
                                    <select class="form-select" id="expAcctCategory"></select>
                                </div>
                                <input type="hidden" id="expGbpCategory">
                                <div class="col-md-4">
                                    <label class="form-label">Status</label>
                                    <div class="mw-status-toggle-wrap">
                                        <input type="checkbox" id="expApproved" class="mw-status-toggle-input" disabled title="Use the Approve/Reject buttons below to change status">
                                        <label for="expApproved" class="mw-status-toggle-label">
                                            <span class="mw-status-toggle-pill">
                                                <i data-feather="check" class="mw-status-check-icon"></i>
                                                <span class="mw-status-toggle-text" id="expStatusText">Approved</span>
                                            </span>
                                        </label>
                                    </div>
                                </div>
                                <div class="col-md-4" style="position:relative;">
                                    <label class="form-label">Link to Job</label>
                                    <input type="text" class="form-control" id="expJobSearch" placeholder="Search by #, service, or address…" autocomplete="off">
                                    <input type="hidden" id="expJobId">
                                    <div class="dropdown-menu w-100" id="jobSearchDropdown" style="max-height:220px;overflow-y:auto;font-size:.85rem;"></div>
                                    <div id="expJobLinked" class="mt-1" style="display:none;">
                                        <span class="mw-job-chip" id="expJobLinkedBadge"></span>
                                        <button type="button" class="btn btn-link btn-sm p-0 ms-1 text-danger" onclick="clearJobLink()" title="Remove job link" style="line-height:1;">×</button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Section: Notes -->
                        <div class="mw-expense-form-section mb-0">
                            <h6 class="mw-expense-form-section-title"><i data-feather="file-text"></i> Notes</h6>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label">Description</label>
                                    <textarea class="form-control" id="expDescription" rows="2" placeholder="What was purchased..."></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Internal Notes</label>
                                    <textarea class="form-control" id="expNotes" rows="2" placeholder="Additional notes..."></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Fuel/Mileage Fields (shown when category = Fuel) -->
                        <div class="mw-expense-form-section" id="expFuelSection" style="display:none;">
                            <h6 class="mw-expense-form-section-title"><i data-feather="truck"></i> Fuel & Mileage</h6>
                            <div class="row g-3">
                                <div class="col-md-3">
                                    <label class="form-label">Odometer Start</label>
                                    <div class="input-group">
                                        <input type="number" class="form-control" id="expOdometerStart" min="0" placeholder="km">
                                        <span class="input-group-text">km</span>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Odometer End</label>
                                    <div class="input-group">
                                        <input type="number" class="form-control" id="expOdometerEnd" min="0" placeholder="km">
                                        <span class="input-group-text">km</span>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Litres</label>
                                    <input type="number" class="form-control" id="expFuelLitres" step="0.01" min="0" placeholder="L">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">$/Litre</label>
                                    <input type="number" class="form-control" id="expFuelPrice" step="0.001" min="0" placeholder="1.699">
                                </div>
                                <div class="col-12" id="expFuelCalc" style="display:none;">
                                    <div class="alert alert-light py-2 mb-0">
                                        <strong>Distance:</strong> <span id="expFuelDistance">—</span> km &nbsp;|&nbsp;
                                        <strong>Economy:</strong> <span id="expFuelEconomy">—</span> L/100km
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Anomaly Detection / Risk Analysis -->
                        <div class="mw-expense-form-section" id="expAnomalySection" style="display:none;">
                            <h6 class="mw-expense-form-section-title"><i data-feather="shield"></i> Risk Analysis</h6>
                            <div id="expAnomalyContent"></div>
                        </div>

                        <!-- Job Profitability Impact -->
                        <div class="mw-expense-form-section" id="expMarginSection" style="display:none;">
                            <h6 class="mw-expense-form-section-title"><i data-feather="trending-up"></i> Job Profitability Impact</h6>
                            <div id="expMarginContent"></div>
                        </div>

                        <!-- Smart Match Confidence -->
                        <div id="matchConfidenceRow" style="display:none; margin-top: 1rem;">
                            <div class="alert alert-info py-2 mb-0">
                                <strong>Smart Match:</strong>
                                <span id="matchConfidenceText"></span>
                                <span class="badge bg-primary ms-2" id="matchConfidenceBadge"></span>
                            </div>
                        </div>

                        <!-- Line Items — always visible when receipt exists, editable -->
                        <div class="mw-line-items-section mt-2" id="expLineItemsSection" style="display:none;">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="mw-line-items-label">
                                    <i data-feather="list" style="width:12px;height:12px;"></i>
                                    Line Items <span id="expLineItemsCount" class="badge bg-secondary ms-1">0</span>
                                </span>
                                <?php if ($canEdit): ?>
                                <button type="button" class="btn btn-xs btn-outline-secondary mw-add-item-btn" onclick="showAddLineItemRow()" title="Manually add a line item OCR missed">
                                    <i data-feather="plus" style="width:11px;height:11px;"></i> Add Item
                                </button>
                                <?php endif; ?>
                            </div>
                            <div id="expLineItemsList">
                                <table class="mw-line-items-table w-100" id="expLineItemsTable"></table>
                                <!-- Split by line (migration 1233): drawn by /crm/js/expense-split.js -->
                                <div id="expSplitPanel"></div>
                                <!-- Smart Add Item Panel (hidden by default) -->
                                <div id="expAddItemPanel" class="mw-aip" style="display:none;">
                                    <!-- Search / filter -->
                                    <div class="mw-aip-search-wrap">
                                        <svg class="mw-aip-search-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                                        <input type="text" id="expAipSearch" class="mw-aip-search" placeholder="Search products…" autocomplete="off">
                                    </div>
                                    <!-- Product chips — rendered by JS when vendor has products -->
                                    <div id="expAipCatalog" class="mw-aip-catalog" style="display:none;"></div>
                                    <!-- Entry form — chips auto-fill these fields -->
                                    <div class="mw-aip-form-inner">
                                        <div id="expAipBadge" class="mw-aip-badge" style="display:none;"></div>
                                        <div class="mw-add-item-row" style="border:none;margin:0;padding:0;">
                                            <input type="text"   class="form-control form-control-sm" id="newItemName"      placeholder="Item name (required)">
                                            <input type="number" class="form-control form-control-sm" id="newItemQty"       placeholder="Qty" min="0.25" step="0.25" value="1" style="width:60px;">
                                            <input type="number" class="form-control form-control-sm" id="newItemUnitPrice" placeholder="$/unit" min="0" step="0.01" style="width:80px;">
                                            <input type="number" class="form-control form-control-sm" id="newItemTotal"     placeholder="Total" min="0" step="0.01" style="width:80px;">
                                            <button type="button" class="btn btn-sm btn-success"          onclick="commitAddLineItem()"><i data-feather="check" style="width:12px;height:12px;"></i></button>
                                            <button type="button" class="mw-modal-close" onclick="cancelAddLineItem()" title="Cancel"><i data-feather="x"></i></button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn mw-btn-dismiss" data-dismiss="modal">Cancel</button>
                <?php if ($canApprove): ?>
                <button type="button" class="btn btn-outline-danger" id="expRejectBtn" onclick="rejectExpenseFromModal()" style="display:none;">
                    <i data-feather="x" style="width:16px;height:16px;margin-right:4px;"></i> Reject
                </button>
                <button type="button" class="btn btn-outline-secondary" id="expFileBookedBtn" onclick="fileBookedFromModal()" style="display:none;"
                        title="This purchase is already in your filed books: keep the receipt, teach Penny, book nothing">
                    <i data-feather="archive" style="width:16px;height:16px;margin-right:4px;"></i> Already booked — file it
                </button>
                <button type="button" class="btn btn-outline-success" id="expApproveBtn" onclick="approveExpenseFromModal()" style="display:none;">
                    <i data-feather="check" style="width:16px;height:16px;margin-right:4px;"></i> Approve
                </button>
                <div class="btn-group" id="expPersonalGroup" style="display:none;">
                    <button type="button" class="btn btn-outline-secondary" id="expPersonalBtn" onclick="markPersonalFromModal(null)"
                            title="Personal: the whole receipt goes on the shareholder's account and no GST is claimed back">Personal</button>
                    <button type="button" class="btn btn-outline-secondary dropdown-toggle dropdown-toggle-split" data-toggle="dropdown"
                            aria-haspopup="true" aria-expanded="false" aria-label="Personal for another shareholder"></button>
                    <div class="dropdown-menu dropdown-menu-right" id="expPersonalMenu"></div>
                </div>
                <?php endif; ?>
                <?php if ($canSend): ?>
                <button type="button" class="btn btn-success" id="expSendBtn" onclick="sendExpenseFromModal()" style="display:none;" title="Send to QuickBooks">
                    <i data-feather="send" style="width:16px;height:16px;margin-right:4px;"></i> Send to Accounting
                </button>
                <?php endif; ?>
                <?php if ($canEdit): ?>
                <span id="expLockedNote" class="text-muted me-auto" style="display:none;font-size:.8rem;">
                    <i data-feather="lock" style="width:13px;height:13px;margin-right:3px;"></i>
                    Sent to accounting — header fields are locked. Line items can still be linked to products (that teaches the parser).
                </span>
                <button type="button" class="btn btn-outline-primary" id="expAttachReceiptBtn" onclick="document.getElementById('expReceiptUploadInput').click()" title="Upload a receipt image for this expense">
                    <i data-feather="upload" style="width:16px;height:16px;margin-right:4px;"></i> Attach Receipt
                </button>
                <button type="button" class="btn btn-primary px-4" id="expSaveBtn" onclick="saveExpense()">
                    <i data-feather="save" style="width:16px;height:16px;margin-right:4px;"></i> Save Expense
                </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>


<!-- ═══════ VENDOR MODAL ═════════════════════════════════════════ -->
<div class="modal fade" id="vendorModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vendorModalTitle">Add Vendor</h5>
                <button type="button" class="btn-close" data-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="vendorId">
                <div class="mb-3">
                    <label class="form-label">Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="vendorName" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Aliases <small class="text-muted">(comma-separated for OCR matching)</small></label>
                    <input type="text" class="form-control" id="vendorAliases" placeholder="HD, Home Depot, HomeDepot">
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Default Accounting Category</label>
                        <select class="form-select" id="vendorAcctCategory"></select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Default GBP Category</label>
                        <select class="form-select" id="vendorGbpCategory"></select>
                    </div>
                </div>
                <div class="row g-3 mt-1">
                    <div class="col-md-6">
                        <label class="form-label">Phone</label>
                        <input type="text" class="form-control" id="vendorPhone">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Website</label>
                        <input type="text" class="form-control" id="vendorWebsite">
                    </div>
                </div>
                <div class="mb-3 mt-3">
                    <label class="form-label">Address <small class="text-muted">(main/preferred location)</small></label>
                    <input type="hidden" id="vendorLocId" value="">
                    <input type="hidden" id="vendorLocLat" value="">
                    <input type="hidden" id="vendorLocLng" value="">
                    <input type="text" class="form-control mb-1" id="vendorAddress" placeholder="123 Main St" autocomplete="off">
                    <div id="vendorGeoStatus" style="font-size:0.75rem;margin-bottom:6px;"></div>
                    <input type="text" class="form-control" id="vendorCity" placeholder="City">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="vendorGstNumber">GST number <small class="text-muted">(Penny fills it in from their receipts)</small></label>
                    <input type="text" class="form-control" id="vendorGstNumber" placeholder="123456789RT0001" maxlength="20">
                </div>
                <div class="mb-3">
                    <label class="form-label">Notes</label>
                    <textarea class="form-control" id="vendorNotes" rows="2"></textarea>
                </div>
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="vendorGstExempt">
                    <label class="form-check-label" for="vendorGstExempt">
                        GST Exempt <small class="text-muted">(vendor does not charge GST, e.g. landfill)</small>
                    </label>
                </div>
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="vendorPstExempt">
                    <label class="form-check-label" for="vendorPstExempt">
                        PST Exempt <small class="text-muted">(vendor does not charge PST, e.g. landfill)</small>
                    </label>
                </div>
            </div>
            <div class="modal-footer d-flex">
                <?php if ($canEdit): ?>
                <button type="button" class="btn btn-outline-danger me-auto" id="vendorDeleteBtn" style="display:none;" onclick="deleteVendor(document.getElementById('vendorId').value, document.getElementById('vendorName').value)">
                    <i data-feather="trash-2" style="width:14px;height:14px;"></i> Delete
                </button>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="saveVendor()">Save Vendor</button>
            </div>
        </div>
    </div>
</div>

<!-- ═══════ VENDOR DETAIL PANEL (slide-out) ═══════════════════════ -->
<div class="mw-vendor-detail-overlay" id="vendorDetailOverlay" style="display:none;" onclick="closeVendorDetail()"></div>
<div class="mw-vendor-detail-panel" id="vendorDetailPanel" style="display:none;">
    <div class="mw-vendor-detail-header">
        <div class="d-flex align-items-center justify-content-between">
            <h5 class="mb-0" id="vdName">Vendor</h5>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="closeVendorDetail()" title="Close">
                <i data-feather="x" style="width:16px;height:16px;"></i>
            </button>
        </div>
        <div class="mt-1" id="vdBadges"></div>
    </div>
    <div class="mw-vendor-detail-body">
        <!-- Spend summary -->
        <div class="mw-vd-section" id="vdSpendSection">
            <div class="d-flex gap-3 text-center">
                <div class="mw-vd-stat">
                    <div class="mw-vd-stat-val" id="vdTotalSpent">$0</div>
                    <div class="mw-vd-stat-label">Total Spent</div>
                </div>
                <div class="mw-vd-stat">
                    <div class="mw-vd-stat-val" id="vdExpenseCount">0</div>
                    <div class="mw-vd-stat-label">Receipts</div>
                </div>
                <div class="mw-vd-stat">
                    <div class="mw-vd-stat-val" id="vdLastExpense">—</div>
                    <div class="mw-vd-stat-label">Last Purchase</div>
                </div>
            </div>
        </div>

        <!-- Products -->
        <div class="mw-vd-section">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="mb-0">Products <span class="badge bg-secondary" id="vdProductCount">0</span></h6>
            </div>
            <div id="vdProductsList">
                <div class="text-muted small py-2">No products cataloged for this vendor.</div>
            </div>
        </div>

        <!-- Locations -->
        <div class="mw-vd-section">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="mb-0">Locations <span class="badge bg-secondary" id="vdLocationCount">0</span></h6>
                <?php if ($canEdit): ?>
                <button class="btn btn-sm btn-outline-primary" onclick="mwShowAddLocation()">
                    <i data-feather="plus" style="width:12px;height:12px;"></i> Add
                </button>
                <?php endif; ?>
            </div>
            <div id="vdLocationsList">
                <div class="text-muted small py-2">No locations.</div>
            </div>
            <!-- Add/Edit Location Form (hidden by default) -->
            <div id="vdLocationForm" style="display:none;" class="mw-vd-location-form mt-2">
                <input type="hidden" id="vdLocEditId" value="">
                <input type="hidden" id="vdLocLat" value="">
                <input type="hidden" id="vdLocLng" value="">
                <div class="mb-2">
                    <input type="text" class="form-control form-control-sm" id="vdLocLabel" placeholder="Location name (e.g. Burnaby Store)">
                </div>
                <div class="mb-2">
                    <input type="text" class="form-control form-control-sm" id="vdLocAddress" placeholder="Address" autocomplete="off">
                </div>
                <div class="row mb-2">
                    <div class="col-6"><input type="text" class="form-control form-control-sm" id="vdLocCity" placeholder="City"></div>
                    <div class="col-6"><input type="text" class="form-control form-control-sm" id="vdLocPhone" placeholder="Phone"></div>
                </div>
                <div class="row mb-2">
                    <div class="col-4"><input type="text" class="form-control form-control-sm" id="vdLocHoursWeekday" placeholder="Mon-Fri hrs"></div>
                    <div class="col-4"><input type="text" class="form-control form-control-sm" id="vdLocHoursSat" placeholder="Sat hrs"></div>
                    <div class="col-4"><input type="text" class="form-control form-control-sm" id="vdLocHoursSun" placeholder="Sun hrs"></div>
                </div>
                <div class="mb-2">
                    <input type="text" class="form-control form-control-sm" id="vdLocNotes" placeholder="Notes (loading dock, contractor desk, etc.)">
                </div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <label class="d-flex align-items-center gap-1 small mb-0" style="cursor:pointer;">
                        <input type="checkbox" id="vdLocPreferred"> Preferred location
                    </label>
                </div>
                <div class="d-flex gap-2 mt-2">
                    <button class="btn btn-sm btn-primary" onclick="mwSaveLocation()">Save</button>
                    <button class="btn btn-sm btn-outline-secondary" onclick="mwCancelLocation()">Cancel</button>
                </div>
            </div>
        </div>

        <!-- Recent Expenses -->
        <div class="mw-vd-section">
            <h6 class="mb-2">Recent Expenses</h6>
            <div id="vdRecentExpenses">
                <div class="text-muted small py-2">No expenses yet.</div>
            </div>
        </div>

        <!-- Vendor info / quick actions -->
        <div class="mw-vd-section">
            <div class="d-flex gap-2">
                <?php if ($canEdit): ?>
                <button class="btn btn-sm btn-outline-primary" id="vdEditBtn" onclick="editVendorFromDetail()">
                    <i data-feather="edit-2" style="width:14px;height:14px;"></i> Edit
                </button>
                <?php endif; ?>
                <a class="btn btn-sm btn-outline-secondary" id="vdWebsiteBtn" href="#" target="_blank" rel="noopener" style="display:none;">
                    <i data-feather="external-link" style="width:14px;height:14px;"></i> Website
                </a>
            </div>
            <div class="mt-2 small text-muted" id="vdAliases"></div>
            <div class="mt-1 small text-muted" id="vdNotes"></div>
        </div>
    </div>
</div>


<script>
// Today's date in the visitor's own time zone (toISOString() gives UTC: tomorrow's date after about 4 pm in Vancouver).
window.localDateYmd = function (date) {
    var d = date || new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
};
(function() {
    'use strict';

    let CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';
    // offline-receipts.js prefers window.CSRF over the token stored with a queued
    // receipt (the session may have rotated while it sat in IndexedDB) — but this
    // closure-scoped token was never exposed, so replays always used the stale one.
    window.CSRF = CSRF;
    const QUICK_MODE  = <?php echo $quickMode  ? 'true' : 'false'; ?>;
    const AUTO_CAMERA = <?php echo $autoCamera ? 'true' : 'false'; ?>;
    const RETURN_TO   = '<?php echo htmlspecialchars($returnTo); ?>';
    var lastJobSuggestions = []; // Stored from receipt-intake response
    var selectedJobSuggestion = null; // Currently selected job pill
    const CAN_EDIT = <?php echo $canEdit ? 'true' : 'false'; ?>;
    const CAN_SEND = <?php echo $canSend ? 'true' : 'false'; ?>;
    const CAN_APPROVE = <?php echo $canApprove ? 'true' : 'false'; ?>;

    // Mobile multi-select state — bulk approve/reject from the receipt card list
    var mobileSelectMode = false;
    var mobileSelectedIds = new Set();
    var mobileLastRenderedExpenses = [];

    function toggleMobileSelectMode() {
        mobileSelectMode = !mobileSelectMode;
        mobileSelectedIds.clear();
        renderMobileExpenses(mobileLastRenderedExpenses);
        updateMobileSelectUI();
    }

    function toggleMobileExpenseSelect(id) {
        if (mobileSelectedIds.has(id)) mobileSelectedIds.delete(id);
        else mobileSelectedIds.add(id);
        renderMobileExpenses(mobileLastRenderedExpenses);
        updateMobileSelectUI();
    }

    function updateMobileSelectUI() {
        var toggleBtn = document.getElementById('mobileSelectToggle');
        if (toggleBtn) toggleBtn.textContent = mobileSelectMode ? 'Cancel' : 'Select';
        var bar = document.getElementById('mobileBulkActionBar');
        if (!bar) return;
        var count = mobileSelectedIds.size;
        if (mobileSelectMode && count > 0) {
            bar.style.display = 'flex';
            var countEl = document.getElementById('mobileBulkCount');
            if (countEl) countEl.textContent = count + ' selected';
        } else {
            bar.style.display = 'none';
        }
    }

    async function mobileBulkApprove() {
        if (!mobileSelectedIds.size) return;
        var ids = Array.from(mobileSelectedIds);
        try {
            var r = await fetch('/crm/api/expenses.php?action=batch_approve', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf_token: CSRF, expense_ids: ids })
            });
            var d = await r.json();
            if (d.failed && d.failed.length) {
                mobileToast((d.approved || []).length + ' approved, ' + d.failed.length + ' failed');
            } else {
                mobileToast((d.approved || []).length + ' expense(s) approved');
            }
            mobileSelectMode = false;
            mobileSelectedIds.clear();
            updateMobileSelectUI();
            loadExpenses();
        } catch (e) {
            mobileToast('Bulk approve failed');
        }
    }

    async function mobileBulkReject() {
        if (!mobileSelectedIds.size) return;
        var reason = prompt('Reason for rejecting ' + mobileSelectedIds.size + ' expense(s):');
        if (!reason || !reason.trim()) return;
        var ids = Array.from(mobileSelectedIds);
        try {
            var r = await fetch('/crm/api/expenses.php?action=batch_reject', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf_token: CSRF, expense_ids: ids, rejection_reason: reason.trim() })
            });
            var d = await r.json();
            if (d.failed && d.failed.length) {
                mobileToast((d.rejected || []).length + ' rejected, ' + d.failed.length + ' failed');
            } else {
                mobileToast((d.rejected || []).length + ' expense(s) rejected');
            }
            mobileSelectMode = false;
            mobileSelectedIds.clear();
            updateMobileSelectUI();
            loadExpenses();
        } catch (e) {
            mobileToast('Bulk reject failed');
        }
    }

    // Mobile-reachable trigger for the same manual archive/export ReceiptArchiveService run
    // the desktop admin has via receipt-export.php — CRA-retention archival previously
    // required switching to a desktop browser to run.
    async function mobileTriggerArchiveExport() {
        if (!confirm('Archive and export all confirmed receipts now? Originals are emailed then removed from the server, keeping a thumbnail.')) return;
        var btn = document.getElementById('mobileArchiveBtn');
        if (btn) btn.disabled = true;
        try {
            var r = await fetch('/crm/api/receipt-export.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf_token: CSRF })
            });
            var d = await r.json();
            if (d.success) {
                mobileToast('Archive complete');
            } else {
                mobileToast(d.error || 'Archive failed', true);
            }
        } catch (e) {
            mobileToast('Archive failed', true);
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    // Auto-refresh CSRF token when session has rotated (e.g. re-login on another tab)
    async function refreshCSRF() {
        try {
            var r = await fetch('/crm/api/csrf-token.php');
            var d = await r.json();
            if (d.csrf_token) { CSRF = d.csrf_token; return true; }
        } catch(e) {}
        return false;
    }

    // Wrapper: run an async save fn; if it fails with CSRF error, refresh token and retry once
    async function withCSRFRetry(fn) {
        try {
            return await fn();
        } catch(e) {
            if (e.message && e.message.indexOf('security token') !== -1) {
                var refreshed = await refreshCSRF();
                if (refreshed) return await fn();
            }
            throw e;
        }
    }

    let categories = { accounting_categories: [], gbp_categories: [], payment_methods: [] };
    let currentPage = 1;
    let currentSortBy  = 'date';
    let currentSortDir = 'desc';
    let currentGpsLat = null;
    let currentGpsLng = null;
    var pendingReceiptInput = null; // tracks ephemeral file input for camera/gallery

    // Android WebView bug: a persistent <input type=file> stops responding to
    // .click() after the first file selection. Fix: create a fresh input each
    // time and destroy the old one (same pattern as schedule-pill-workflow.js).
    function cleanupPendingReceiptInput() {
        if (pendingReceiptInput) {
            if (pendingReceiptInput.input) {
                pendingReceiptInput.input.removeEventListener('change', pendingReceiptInput.handler);
                if (pendingReceiptInput.input.parentNode)
                    pendingReceiptInput.input.parentNode.removeChild(pendingReceiptInput.input);
            }
            pendingReceiptInput = null;
        }
    }

    // ── Init ─────────────────────────────────────────────────────
    async function init() {
        // Initialize offline receipt queue
        if (window.OfflineReceipts) OfflineReceipts.init();

        bindVendorModalAc();
        await loadCategories();
        loadExpenses();
        loadVendors();
        loadStats();
        loadSendLog();
        loadOcrLearning();
        loadQbStatusWidget();
        setupVendorSearch('expVendorSearch', 'vendorDropdown', 'expVendorId', 'expAcctCategory', 'expGbpCategory');
        setupVendorSearch('rvVendorSearch', 'rvVendorDropdown', 'rvVendorId', 'rvAcctCategory', 'rvGbpCategory');
        setupJobSearch();

        // Auto-calc totals (subtotal + gst + pst + recycling = total)
        ['expAmount','expGst','expPst','expRecyclingTax'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('input', function() { calcTotalFor('exp'); });
        });
        ['rvAmount','rvGst','rvPst','rvRecyclingTax'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('input', function() { calcTotalFor('rv'); });
        });
        // Reverse calc: when total is edited and subtotal is empty, back-fill subtotal
        (function() {
            var rvTotalEl = document.getElementById('rvTotal');
            if (rvTotalEl) rvTotalEl.addEventListener('input', function() {
                var amtEl = document.getElementById('rvAmount');
                if (!amtEl || parseFloat(amtEl.value) > 0) return;
                var sub = parseFloat(this.value || 0)
                    - parseFloat(document.getElementById('rvGst').value || 0)
                    - parseFloat((document.getElementById('rvPst') || {}).value || 0)
                    - parseFloat((document.getElementById('rvRecyclingTax') || {}).value || 0);
                if (sub > 0) amtEl.value = sub.toFixed(2);
            });
        })();

        // Fuel section toggle on category change
        var expCatEl = document.getElementById('expAcctCategory');
        if (expCatEl) expCatEl.addEventListener('change', function() { toggleFuelSection('exp', this.value); });
        // Fuel auto-calc
        ['expOdometerStart','expOdometerEnd','expFuelLitres'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('input', function() { calcFuelEconomy(); });
        });

        // Load budget variance
        loadBudgetVariance();
        // Load approvals + review queue if admin
        if (CAN_APPROVE) { loadApprovals(); loadReviewQueue(); }
        // Load team score widget (non-blocking)
        loadTeamScoreWidget();

        // File inputs
        var fileInput = document.getElementById('receiptFileInput');
        if (fileInput) fileInput.addEventListener('change', handleReceiptFile);
        var galleryInput = document.getElementById('receiptGalleryInput');
        if (galleryInput) galleryInput.addEventListener('change', handleReceiptFile);

        // Auto-trigger camera when navigated from topbar Receipt button (?trigger=camera)
        // Works reliably on Capacitor/Android; browser PWA falls through to visible capture area
        if (AUTO_CAMERA) setTimeout(triggerCamera, 300);

        // Gallery link click — same create-and-destroy pattern (no capture attr)
        var galleryLink = document.querySelector('.mw-gallery-link');
        if (galleryLink) {
            galleryLink.addEventListener('click', function(e) {
                e.preventDefault();
                cleanupPendingReceiptInput();

                var input = document.createElement('input');
                input.type = 'file';
                input.accept = 'image/*';
                input.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0;pointer-events:none;z-index:-1;';
                document.body.appendChild(input);

                var handler = function() {
                    input.removeEventListener('change', handler);
                    if (input.parentNode) input.parentNode.removeChild(input);
                    pendingReceiptInput = null;
                    handleReceiptFile({ target: input });
                };

                pendingReceiptInput = { input: input, handler: handler };
                input.addEventListener('change', handler);
                input.click();
            });
        }

        // Try to get GPS silently
        if (navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(
                function(pos) {
                    currentGpsLat = pos.coords.latitude;
                    currentGpsLng = pos.coords.longitude;
                },
                function() { /* silently fail */ },
                { timeout: 10000, enableHighAccuracy: false }
            );
        }

        // Deep-link: ?edit=ID opens the expense immediately in edit mode
        var editId = new URLSearchParams(window.location.search).get('edit');
        if (editId) {
            editExpense(parseInt(editId, 10));
        }
    }

    function calcTotalFor(prefix) {
        var amt = parseFloat(document.getElementById(prefix + 'Amount').value) || 0;
        var gst = parseFloat(document.getElementById(prefix + 'Gst').value) || 0;
        var pstEl = document.getElementById(prefix + 'Pst');
        var pst = pstEl ? (parseFloat(pstEl.value) || 0) : 0;
        var rtEl = document.getElementById(prefix + 'RecyclingTax');
        var rt = rtEl ? (parseFloat(rtEl.value) || 0) : 0;
        document.getElementById(prefix + 'Total').value = (amt + gst + pst + rt).toFixed(2);
    }

    // ── Camera / Photo Capture ────────────────────────────────────
    window.triggerCamera = function() {
        cleanupPendingReceiptInput();

        // Pre-tap guard: on native Android the WebView file picker throws
        // "Access denied" when the app's CAMERA permission is off. If we already
        // know it's denied, block the doomed picker and show guidance instead.
        if (window.MwCameraPermission && MwCameraPermission.isNativeAndroid()
            && MwCameraPermission.isDenied()) {
            MwCameraPermission.showDeniedDialog();
            return;
        }

        var input = document.createElement('input');
        input.type = 'file';
        input.accept = 'image/*';
        input.setAttribute('capture', 'environment');
        input.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0;pointer-events:none;z-index:-1;';
        document.body.appendChild(input);

        var fileChosen = false;
        var cancelTimer = null;

        function detachListeners() {
            window.removeEventListener('focus', onFocus);
            document.removeEventListener('visibilitychange', onVisible);
            if (cancelTimer) { clearTimeout(cancelTimer); cancelTimer = null; }
        }

        function onCancelled() {
            if (fileChosen) return;
            detachListeners();
            if (input.parentNode) input.parentNode.removeChild(input);
            pendingReceiptInput = null;
            // No file: on native Android this can be a silent camera-permission
            // denial (the picker never really opened). Re-check and surface
            // actionable guidance instead of leaving the user stuck.
            if (window.MwCameraPermission && MwCameraPermission.isNativeAndroid()) {
                MwCameraPermission.refresh(function(state) {
                    if (state === 'denied') MwCameraPermission.showDeniedDialog();
                });
            }
            window.showExpenseHistory();
        }

        function scheduleCheck() {
            if (cancelTimer) clearTimeout(cancelTimer);
            cancelTimer = setTimeout(onCancelled, 400);
        }

        function onFocus() {
            window.removeEventListener('focus', onFocus);
            scheduleCheck();
        }

        function onVisible() {
            if (document.visibilityState === 'visible') {
                document.removeEventListener('visibilitychange', onVisible);
                scheduleCheck();
            }
        }

        var handler = function() {
            fileChosen = true;
            detachListeners();
            input.removeEventListener('change', handler);
            if (input.parentNode) input.parentNode.removeChild(input);
            pendingReceiptInput = null;
            handleReceiptFile({ target: input });
        };

        pendingReceiptInput = { input: input, handler: handler };
        input.addEventListener('change', handler);

        // Attach cancel listeners after the picker has had time to open
        setTimeout(function() {
            if (fileChosen) return;
            window.addEventListener('focus', onFocus);
            document.addEventListener('visibilitychange', onVisible);
        }, 600);

        input.click();
    };

    // ── Phase 2.1: Client-side image compression ──────────────────
    // Compresses receipt photos to max 1920px wide at 78% JPEG quality
    // before upload. Typical result: 8–12MB phone photo → 500–900KB.
    // Upload time over LTE: 6s → <1s. Runs entirely in-browser via Canvas.
    // Falls back to original file if Canvas is unsupported or file is small.
    function compressReceiptImage(file, maxWidthPx, qualityPct) {
        maxWidthPx = maxWidthPx || 1920;
        qualityPct = qualityPct || 0.78;

        // Only compress JPEG/PNG/WebP — skip GIF, HEIC etc.
        if (!file.type.match(/^image\/(jpeg|png|webp)$/)) {
            return Promise.resolve(file);
        }
        // Skip if already small (< 800KB) — no gain, avoid re-encoding artifacts
        if (file.size < 800 * 1024) {
            return Promise.resolve(file);
        }

        return new Promise(function(resolve) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function() {
                URL.revokeObjectURL(url);
                try {
                    var w = img.naturalWidth;
                    var h = img.naturalHeight;

                    // Scale down to maxWidthPx if wider, maintain aspect ratio
                    if (w > maxWidthPx) {
                        h = Math.round(h * maxWidthPx / w);
                        w = maxWidthPx;
                    }

                    var canvas = document.createElement('canvas');
                    canvas.width = w;
                    canvas.height = h;
                    var ctx = canvas.getContext('2d');
                    // White background before draw (handles PNG transparency → JPEG)
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, w, h);
                    ctx.drawImage(img, 0, 0, w, h);

                    canvas.toBlob(function(blob) {
                        if (!blob || blob.size >= file.size) {
                            // Compression made it larger (rare) — use original
                            resolve(file);
                            return;
                        }
                        // Wrap in a File so it has a name property for FormData
                        var compressed = new File(
                            [blob],
                            file.name.replace(/\.[^.]+$/, '.jpg'),
                            { type: 'image/jpeg', lastModified: file.lastModified }
                        );
                        resolve(compressed);
                    }, 'image/jpeg', qualityPct);
                } catch (err) {
                    // Canvas error — use original
                    resolve(file);
                }
            };
            img.onerror = function() {
                URL.revokeObjectURL(url);
                resolve(file); // Fallback to original on error
            };
            img.src = url;
        });
    }

    // ── Phase 2.2: Async OCR — poll for results ───────────────────
    // After upload, receipt-intake returns media_id + ocr_status immediately.
    // If status is 'processing', we poll receipt-status.php every 1.5s.
    // This makes the "upload confirmed" feedback instant even on slow receipts.
    var OCR_POLL_INTERVAL_MS = 1500;
    var OCR_MAX_POLLS = 20; // Give up after 30 seconds

    function pollOcrStatus(mediaId, originalFile, pollCount) {
        pollCount = pollCount || 0;
        if (pollCount >= OCR_MAX_POLLS) {
            // Timed out — show review panel with whatever partial data we have
            showReviewPanel({ success: true, media_id: mediaId, ocr_available: false,
                parsed: {}, suggestions: {}, field_confidences: {}, job_suggestions: [],
                gst_validation: null, duplicate_image: null }, originalFile);
            return;
        }

        // Bug #10 fix: CSRF token removed from GET URL — it leaked to server logs, browser history,
        // and Referer headers. receipt-status.php uses session auth only (no CSRF needed for GET reads).
        fetch('/crm/api/receipt-status.php?media_id=' + encodeURIComponent(mediaId))
            .then(function(r) { return r.json().catch(function() { return {ocr_status: 'processing'}; }); })
            .then(function(statusData) {
                if (statusData.ocr_status === 'ready' || statusData.ocr_status === 'failed') {
                    // OCR complete — show review panel
                    if (typeof haptic === 'function') haptic('save');
                    showReviewPanel(statusData, originalFile);
                } else {
                    // Still processing — update spinner label and poll again
                    var spinLabel = document.getElementById('analyzeSpinnerLabel');
                    if (spinLabel) spinLabel.textContent = 'Analyzing receipt' + (pollCount > 2 ? ' (' + Math.round(pollCount * OCR_POLL_INTERVAL_MS / 1000) + 's)' : '') + '…';
                    setTimeout(function() { pollOcrStatus(mediaId, originalFile, pollCount + 1); }, OCR_POLL_INTERVAL_MS);
                }
            })
            .catch(function() {
                // Network error during poll — retry
                setTimeout(function() { pollOcrStatus(mediaId, originalFile, pollCount + 1); }, OCR_POLL_INTERVAL_MS * 2);
            });
    }

    function handleReceiptFile(e) {
        var file = e.target.files[0];
        if (!file) return;
        // When the photo was taken: the camera file's own time (the moment the shutter fired), else now. Sent as captured_at.
        var capturedAt = (file.lastModified && file.lastModified > 0) ? file.lastModified : Date.now();
        e.target.value = ''; // Bug #5 fix: reset so the same photo can be re-selected after a failed upload

        // Location at capture: fetched while compression runs and awaited (max 4s) before
        // upload, so the receipt carries where it was photographed — that teaches the
        // vendor's store location and matches the job. A desktop computer's location is
        // the office, not the store: send none from non-touch devices.
        var isTouchDevice = ('ontouchstart' in window) || (navigator.maxTouchPoints || 0) > 0;
        if (!isTouchDevice) { currentGpsLat = null; currentGpsLng = null; }
        var gpsAtCapture = (isTouchDevice && navigator.geolocation)
            ? new Promise(function(resolve) {
                var done = false;
                var finish = function() { if (!done) { done = true; resolve(); } };
                navigator.geolocation.getCurrentPosition(
                    function(pos) {
                        currentGpsLat = pos.coords.latitude;
                        currentGpsLng = pos.coords.longitude;
                        finish();
                    },
                    finish,   // denied/unavailable: fall back to the page-load position
                    { timeout: 4000, enableHighAccuracy: true, maximumAge: 30000 }
                );
                setTimeout(finish, 4500);
            })
            : Promise.resolve();

        // Show spinner immediately — before compression even starts
        document.getElementById('capturePrompt').style.display = 'none';
        document.getElementById('analyzeSpinner').style.display = 'block';
        var spinLabel = document.getElementById('analyzeSpinnerLabel');
        if (spinLabel) spinLabel.textContent = 'Compressing…';

        // Show spinner (mobile)
        var mobileCap = document.getElementById('mobileCaptureArea');
        var mobileSpin = document.getElementById('mobileAnalyzeSpinner');
        if (mobileCap) mobileCap.style.display = 'none';
        if (mobileSpin) mobileSpin.style.display = 'flex';

        // Phase 2.1: Compress before upload (location fix resolves alongside)
        Promise.all([compressReceiptImage(file), gpsAtCapture]).then(function(res) {
            var uploadFile = res[0];
            if (spinLabel) spinLabel.textContent = 'Uploading…';

            // Save to IDB before attempting upload — photo survives any network failure
            var idbId = null;
            var preQueue = window.OfflineReceipts
                ? OfflineReceipts.queue(uploadFile, currentGpsLat, currentGpsLng, CSRF, null, capturedAt)
                    .then(function(id) { idbId = id; })
                    .catch(function() { /* IDB unavailable — proceed without local backup */ })
                : Promise.resolve();

            preQueue.then(function() {
                var formData = new FormData();
                formData.append('receipt_photo', uploadFile);
                formData.append('csrf_token', CSRF);
                if (currentGpsLat !== null) formData.append('lat', currentGpsLat);
                if (currentGpsLng !== null) formData.append('lng', currentGpsLng);
                formData.append('captured_at', String(capturedAt));

                fetch('/crm/api/receipt-intake.php', {
                    method: 'POST',
                    body: formData,
                })
                .then(function(r) {
                    return r.json().catch(function() {
                        throw new Error('Server returned an unexpected response (status ' + r.status + '). Please try again.');
                    });
                })
                .then(function(data) {
                    if (!data.success) throw new Error(data.error || 'Upload failed');

                    // Server confirmed — remove local IDB backup (no longer needed)
                    if (idbId !== null && window.OfflineReceipts && OfflineReceipts.remove) {
                        OfflineReceipts.remove(idbId);
                    }

                    // Phase 2.2: Check if OCR is async (processing) or sync (ready)
                    if (data.ocr_status === 'processing') {
                        // File stored, OCR running in background — start polling
                        if (spinLabel) spinLabel.textContent = 'Analyzing receipt…';
                        pollOcrStatus(data.media_id, uploadFile, 0);
                    } else {
                        // Synchronous response (OCR complete or not available) — show immediately
                        if (typeof haptic === 'function') haptic('save');
                        showReviewPanel(data, uploadFile);
                    }
                })
                .catch(function(err) {
                    // Upload failed — photo is already saved in IDB if available
                    if (idbId !== null && window.OfflineReceipts) {
                        if (typeof haptic === 'function') haptic('save');
                        OfflineReceipts.updatePendingBadge();
                        var _online = (window.MwNative && window.MwNative.network)
                            ? window.MwNative.network.isOnline !== false
                            : navigator.onLine !== false;
                        var msg = _online
                            ? 'Upload failed. Photo saved locally — tap "Retry" when ready.'
                            : 'You\'re offline. Receipt saved locally and will upload automatically when you reconnect.';
                        // Bug #4 fix: alert() hangs silently in Android WebView — use toast instead
                        if (typeof mwToast === 'function') { mwToast(msg, 'warning'); } else { alert(msg); }
                        resetCapture();
                        mobileResetReview();
                    } else {
                        if (typeof haptic === 'function') haptic('error');
                        if (typeof mwToast === 'function') { mwToast('Error: ' + err.message, 'error'); } else { alert('Error: ' + err.message); }
                        resetCapture();
                        mobileResetReview();
                    }
                });
            });
        });
    }

    function showReviewPanel(data, file) {
        // Hide capture card, show review panel
        document.getElementById('receiptCaptureCard').style.display = 'none';
        document.getElementById('receiptReviewPanel').style.display = 'block';

        // A fresh capture must always offer Save — undo any batch-mode
        // (Snap Another / Done) buttons left over from the previous save.
        restoreSaveButtons();

        // Show receipt image preview
        var reader = new FileReader();
        reader.onload = function(e) {
            document.getElementById('receiptPreviewImg').src = e.target.result;
        };
        reader.readAsDataURL(file);

        // Store media ID and OCR text.
        // Merge suggestions.accounting_category into parsed so category corrections can be learned.
        document.getElementById('intakeMediaId').value = data.media_id;
        document.getElementById('intakeOcrText').value = data.ocr_text || '';
        var parsedForLearning = Object.assign({}, data.parsed || {});
        if (data.suggestions && data.suggestions.accounting_category) {
            parsedForLearning.accounting_category = data.suggestions.accounting_category;
        }
        document.getElementById('intakeOcrParsed').value = JSON.stringify(parsedForLearning);

        // OCR status badge + show rescan button
        var statusEl   = document.getElementById('ocrStatusBadge');
        var rescanArea = document.getElementById('rvRescanArea');
        if (data.ocr_available && data.ocr_text) {
            var srcLabel = data.ocr_source === 'tesseract' ? ' (local)' : data.ocr_source === 'vision' ? ' (AI)' : '';
            statusEl.innerHTML = '<span class="badge bg-success">OCR extracted' + srcLabel + '</span>';
            if (rescanArea) rescanArea.style.display = 'block';
        } else if (data.ocr_available && !data.ocr_text) {
            statusEl.innerHTML = '<span class="badge bg-warning text-dark">No text detected</span>';
            if (rescanArea) rescanArea.style.display = 'block';
        } else {
            statusEl.innerHTML = '<span class="badge bg-secondary">OCR unavailable — fill manually</span>';
            if (rescanArea) rescanArea.style.display = 'none';
        }

        // Pre-fill form from parsed + suggestions
        var p = data.parsed || {};
        var s = data.suggestions || {};

        // Vision API per-field confidence scores (0.0–1.0 → 0–100%)
        var fc = data.field_confidences || {};
        function visionConf(fieldKey, staticFallback) {
            return fc[fieldKey] !== undefined ? Math.round(fc[fieldKey] * 100) : staticFallback;
        }

        // Date — safeDate() ensures YYYY-MM-DD format for <input type="date">
        document.getElementById('rvDate').value = safeDate(p.date);
        document.getElementById('rvDate').dispatchEvent(new Event('input', { bubbles: true }));
        document.getElementById('rvDate').dispatchEvent(new Event('change', { bubbles: true }));
        setConfidence('confDate', p.date ? visionConf('date', 70) : 0);

        // Vendor
        if (s.vendor_id) {
            document.getElementById('rvVendorId').value = s.vendor_id;
            document.getElementById('rvVendorSearch').value = s.vendor_name || '';
            setConfidence('confVendor', s.vendor_confidence || 0);
        } else if (p.vendor_hint) {
            document.getElementById('rvVendorSearch').value = p.vendor_hint;
            setConfidence('confVendor', 30);
        }

        // Total/Tax/Amount
        if (p.total) {
            document.getElementById('rvTotal').value = p.total;
            setConfidence('confTotal', visionConf('total', 70));
        }
        if (p.gst) {
            document.getElementById('rvGst').value = p.gst;
            setConfidence('confGst', visionConf('gst', 60));
        }
        if (p.reader === 'photo_model') {
            // The photo reader's unread amounts show blank as "Not read", never 0.00 or a subtotal worked out from nothing;
            // a derived PST is filled and marked (amber) by the notes. Only the unread fields are blanked.
            [['rvGst', p.gst], ['rvPst', p.pst], ['rvAmount', p.subtotal]].forEach(function(pair) {
                var el = document.getElementById(pair[0]);
                if (el && (pair[1] === null || pair[1] === undefined || pair[1] === '')) { el.value = ''; el.placeholder = 'Not read'; }
            });
            if (p.subtotal) document.getElementById('rvAmount').value = p.subtotal;
            if (p.flags && p.flags.gst) setConfidence('confGst', 0);
        } else if (p.subtotal) {
            document.getElementById('rvAmount').value = p.subtotal;
        } else if (p.total) {
            var calcSub = parseFloat(p.total) - parseFloat(p.gst || 0) - parseFloat(p.pst || 0) - parseFloat(p.recycling_tax || 0);
            if (calcSub > 0) document.getElementById('rvAmount').value = calcSub.toFixed(2);
        }
        // PST
        if (p.pst) {
            var pstEl = document.getElementById('rvPst');
            if (pstEl) pstEl.value = p.pst;
        }

        // GST math validation warning
        if (data.gst_validation && !data.gst_validation.valid) {
            var warn = document.getElementById('rvGstMathWarning');
            var msg = document.getElementById('rvGstMathMsg');
            if (warn && msg) {
                msg.textContent = data.gst_validation.message || 'Tax math mismatch';
                warn.style.display = 'block';
            }
        }

        // Categories
        if (s.accounting_category) {
            document.getElementById('rvAcctCategory').value = s.accounting_category;
            var catConf = s.category_confidence || 0;
            // Annotate the confidence dot title when category came from line items or learned profile
            var catDot = document.getElementById('confCategory');
            setConfidence('confCategory', catConf);
            if (catDot) {
                if (s.accounting_category_source === 'learned') catDot.title += ' (learned)';
                else if (s.category_from_line_items) catDot.title += ' (from items)';
            }
        }
        if (s.gbp_category) {
            document.getElementById('rvGbpCategory').value = s.gbp_category;
        }

        // Payment
        if (p.payment_method) {
            document.getElementById('rvPayment').value = p.payment_method;
            setConfidence('confPayment', 60);
        }

        // Job
        if (s.suggested_job_id) {
            document.getElementById('rvJobId').value = s.suggested_job_id;
        }

        // Line items in review panel — editable pre-save (rename / "not an item" /
        // add missed) so every correction is a learning signal for this vendor.
        var lineItems = normalizeReviewLineItems(p.line_items || []);
        window.currentReviewLineItems = lineItems;
        window.currentReviewLineItemsMeta = lineItemsMetaFromParsed(p);
        renderDesktopReviewLineItems();

        // Product matches banner (from vendor product catalog)
        var productMatches = p.product_matches || [];
        var matchBanner = document.getElementById('rvProductMatchBanner');
        if (matchBanner) {
            if (productMatches.length > 0 && s.vendor_id) {
                window.__lastMatchedVendorId = s.vendor_id;
                document.getElementById('rvProductMatchText').textContent =
                    productMatches.length + ' product' + (productMatches.length > 1 ? 's' : '') +
                    ' recognized from ' + esc(s.vendor_name || 'vendor') + ' catalog';
                matchBanner.style.display = 'flex';
            } else if (s.vendor_id) {
                // Vendor matched but no product matches — still show catalog link
                window.__lastMatchedVendorId = s.vendor_id;
                document.getElementById('rvProductMatchText').textContent =
                    esc(s.vendor_name || 'Vendor') + ' identified';
                document.getElementById('rvProductMatchLink').textContent = 'View catalog';
                matchBanner.style.display = 'flex';
            } else {
                matchBanner.style.display = 'none';
            }
        }

        if (window.feather) feather.replace();

        // ── Mobile: populate mobile review panel ──
        var mobileSpinner = document.getElementById('mobileAnalyzeSpinner');
        var mobileReview = document.getElementById('mobileReviewPanel');
        var mobileCap = document.getElementById('mobileCaptureArea');
        if (mobileReview) {
            if (mobileSpinner) mobileSpinner.style.display = 'none';
            if (mobileCap) mobileCap.style.display = 'none';
            mobileReview.style.display = 'block';

            // Show image preview in mobile panel
            var imgWrap = document.getElementById('mobileReceiptWrap');
            if (imgWrap) imgWrap.style.display = 'block';
            var mobileReader = new FileReader();
            mobileReader.onload = function(ev) {
                var mImg = document.getElementById('mobileReceiptImg');
                if (mImg) mImg.src = ev.target.result;
            };
            mobileReader.readAsDataURL(file);

            // OCR badge
            var ocrBadge = document.getElementById('mobileOcrBadge');
            if (ocrBadge) {
                if (data.ocr_available && data.ocr_text) {
                    ocrBadge.innerHTML = '<span class="mw-mc-expense-badge-ocr">AI detected</span>';
                } else if (data.ocr_available) {
                    ocrBadge.innerHTML = '<span class="mw-mc-expense-badge-warn">No text found</span>';
                } else {
                    ocrBadge.innerHTML = '<span class="mw-mc-expense-badge-manual">Manual</span>';
                }
            }

            // Copy parsed values into mobile form fields
            var setMobileVal = function(id, val) {
                var el = document.getElementById(id);
                if (!el || !val) return;
                el.value = val;
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el.dispatchEvent(new Event('change', { bubbles: true }));
            };
            setMobileVal('mobileRvVendor', s.vendor_name || p.vendor_hint || '');
            setMobileVal('mobileRvVendorId', s.vendor_id || '');
            setMobileVal('mobileRvDate', safeDate(p.date));
            setMobileVal('mobileRvTotal', p.total || '');
            setMobileVal('mobileRvGst', p.gst || '0');
            var mobileCalcSub = p.subtotal || (p.total ? (parseFloat(p.total) - parseFloat(p.gst || 0) - parseFloat(p.pst || 0) - parseFloat(p.recycling_tax || 0)).toFixed(2) : '');
            setMobileVal('mobileRvAmount', mobileCalcSub > 0 ? mobileCalcSub : '');
            setMobileVal('mobileRvCategory', s.accounting_category || '');
            setMobileVal('mobileRvPayment', p.payment_method || '');

            // Mobile confidence dots
            var setMobileConf = function(dotId, confidence) {
                var dot = document.getElementById(dotId);
                if (!dot) return;
                dot.className = 'mw-mc-expense-conf-dot';
                if (confidence >= 70) dot.classList.add('mw-mc-conf-high');
                else if (confidence >= 40) dot.classList.add('mw-mc-conf-medium');
                else if (confidence > 0) dot.classList.add('mw-mc-conf-low');
            };
            setMobileConf('mobileConfTotal', p.total ? 70 : 0);
            setMobileConf('mobileConfVendor', s.vendor_confidence || (p.vendor_hint ? 30 : 0));

            // Mobile line items — editable pre-save (tap name to rename, ✕ = not an item,
            // + add a missed item). Same learning signals as the desktop card.
            window.currentMobileLineItems = normalizeReviewLineItems(p.line_items || []);
            window.currentMobileLineItemsMeta = lineItemsMetaFromParsed(p);
            renderMobileReviewLineItems();

            // Store media/ocr refs for mobile save
            mobileReview.dataset.mediaId = data.media_id || '';
            mobileReview.dataset.ocrText = data.ocr_text || '';
            mobileReview.dataset.ocrParsed = data.parsed ? JSON.stringify(data.parsed) : '';

            // ── Job suggestions from OCR → render into review panel pill list ──
            lastJobSuggestions = data.job_suggestions || [];
            selectedJobSuggestion = null;
            renderJobPills('mobileJobPills', lastJobSuggestions, function(job) {
                selectedJobSuggestion = job;
                document.getElementById('mobileRvJobId').value = job ? (job.plan_id || '') : '';
                document.getElementById('mobileRvPropertyId').value = job ? (job.property_id || '') : '';
                document.getElementById('mobileRvContactId').value = job ? (job.contact_id || '') : '';
            });

            // ── Tax section: update summary and auto-open when needed ──
            updateMobileTaxSummary();
            var hasTax  = (parseFloat(document.getElementById('mobileRvGst').value) || 0) +
                          (parseFloat(document.getElementById('mobileRvPst').value) || 0) +
                          (parseFloat(document.getElementById('mobileRvRecyclingTax').value) || 0) > 0;
            var noTotal = !(parseFloat(document.getElementById('mobileRvTotal').value) > 0);
            var mathBad = data.gst_validation && !data.gst_validation.valid;
            if (hasTax || noTotal || mathBad) {
                document.getElementById('mobileTaxFields').style.display = 'block';
                var taxChev = document.getElementById('mobileTaxChevron');
                if (taxChev) taxChev.style.transform = 'rotate(180deg)';
            }
            if (mathBad) {
                var taxTog = document.querySelector('.mw-mc-expense-tax-toggle');
                if (taxTog) taxTog.classList.add('mw-mc-expense-tax-warn');
            }

            // Scroll to review panel
            var scrollArea = document.getElementById('mobileExpenseScrollArea');
            if (scrollArea && mobileReview) {
                var offset = mobileReview.offsetTop - scrollArea.offsetTop;
                scrollArea.scrollTo({ top: offset, behavior: 'smooth' });
            }
        }

        // ── Warn if exact same image was already uploaded (SHA-256 match) ──
        hideDuplicateWarning('mobile');
        if (data.duplicate_image) {
            var dupMsg = '<div class="mw-duplicate-item">' +
                '<span class="mw-duplicate-icon"><i data-feather="copy" style="width:13px;height:13px;"></i></span>' +
                '<span class="mw-duplicate-detail"><strong>This exact receipt image was already uploaded.</strong> ' +
                'You may be about to create a duplicate expense. Please verify before saving.</span>' +
                '</div>';
            var dupWarn = document.getElementById('rvDuplicateWarning');
            var dupList = document.getElementById('rvDuplicateList');
            if (dupWarn && dupList) {
                dupList.innerHTML = dupMsg;
                dupWarn.style.display = 'block';
            }
            var mDupWarn = document.getElementById('mobileDuplicateWarning');
            var mDupList = document.getElementById('mobileDuplicateList');
            if (mDupWarn && mDupList) {
                mDupList.innerHTML = dupMsg;
                mDupWarn.style.display = 'block';
            }
            if (window.feather) feather.replace();
        } else {
            // ── Check for duplicate receipts by amount/date ──
            var dupTotal = p.total ? parseFloat(p.total) : null;
            var dupDate  = p.date || localDateYmd();
            var dupVendorName = s.vendor_name || p.vendor_hint || null;
            var dupVendorId   = s.vendor_id || null;
            if (dupTotal && dupTotal > 0) {
                checkDuplicates(dupVendorName, dupVendorId, dupTotal, dupDate, null, 'rv');
                checkDuplicates(dupVendorName, dupVendorId, dupTotal, dupDate, null, 'mobile');
            }
        }
    }

    function setConfidence(dotId, confidence) {
        var dot = document.getElementById(dotId);
        if (!dot) return;
        dot.className = 'mw-confidence-dot';
        if (confidence >= 70) {
            dot.classList.add('mw-conf-high');
            dot.title = 'High confidence (' + confidence + '%)';
        } else if (confidence >= 40) {
            dot.classList.add('mw-conf-medium');
            dot.title = 'Medium confidence (' + confidence + '%)';
        } else if (confidence > 0) {
            dot.classList.add('mw-conf-low');
            dot.title = 'Low confidence (' + confidence + '%)';
        }
    }

    // ── Duplicate Detection ─────────────────────────────────────
    // Returns a promise that resolves to { has_duplicates, duplicates }
    async function checkDuplicates(vendorName, vendorId, total, date, excludeId, prefix) {
        try {
            var params = new URLSearchParams({ action: 'check_duplicates' });
            if (vendorName) params.set('vendor_name', vendorName);
            if (vendorId) params.set('vendor_id', vendorId);
            if (total) params.set('total', total);
            if (date) params.set('expense_date', date);
            if (excludeId) params.set('exclude_id', excludeId);

            var r = await fetch('/crm/api/expenses.php?' + params);
            var d = await r.json();
            if (d.success && d.has_duplicates) {
                renderDuplicateWarning(d.duplicates, prefix);
                return d;
            } else {
                hideDuplicateWarning(prefix);
                return { has_duplicates: false, duplicates: [] };
            }
        } catch(e) {
            console.error('checkDuplicates', e);
            return { has_duplicates: false, duplicates: [] };
        }
    }

    function renderDuplicateWarning(duplicates, prefix) {
        var warningEl = document.getElementById(prefix + 'DuplicateWarning');
        var listEl = document.getElementById(prefix + 'DuplicateList');
        if (!warningEl || !listEl) return;

        // Mobile card: compact read-only list (no Merge/View — the desktop merge picker
        // and edit modal live under the fixed mobile container). Save still proceeds;
        // the save-time toast is the second nudge, same as before.
        if (prefix === 'mobile') {
            listEl.innerHTML = '<div class="mw-duplicate-item"><span class="mw-duplicate-icon"><i data-feather="copy" style="width:13px;height:13px;"></i></span>' +
                '<span class="mw-duplicate-detail"><strong>Possible duplicate' + (duplicates.length > 1 ? 's' : '') + ':</strong> ' +
                duplicates.map(function(d) {
                    var vendorDisplay = d.vendor_name || d.vendor_name_raw || 'Unknown vendor';
                    return esc(vendorDisplay) + ' — $' + parseFloat(d.total).toFixed(2) + ' on ' + esc(d.expense_date) + ' (' + esc(String(d.status || '').replace('_', ' ')) + ')';
                }).join('; ') +
                '</span></div>';
            warningEl.style.display = 'block';
            if (window.feather) feather.replace();
            return;
        }

        listEl.innerHTML = duplicates.map(function(d) {
            var vendorDisplay = d.vendor_name || d.vendor_name_raw || 'Unknown vendor';
            var receiptThumb = d.receipt_path
                ? '<img src="' + esc(d.receipt_path) + '" class="mw-dup-receipt-thumb">'
                : '';
            return '<div class="mw-duplicate-warning-item">' +
                '<span class="mw-duplicate-warning-detail">' +
                    receiptThumb +
                    '<strong>' + esc(vendorDisplay) + '</strong> — $' + parseFloat(d.total).toFixed(2) +
                    ' on ' + d.expense_date +
                    ' <span class="badge bg-' + (d.status === 'forwarded' ? 'success' : d.status === 'approved' ? 'primary' : 'secondary') + '">' + d.status + '</span>' +
                '</span>' +
                '<span class="mw-duplicate-warning-actions">' +
                    '<button type="button" class="btn btn-sm btn-outline-success mw-duplicate-merge-btn" onclick="mergeIntoExisting(' + d.id + ', \'' + esc(d.receipt_path || '') + '\')" title="Merge new receipt into this expense">' +
                        '<i data-feather="git-merge" style="width:12px;height:12px;"></i> Merge' +
                    '</button>' +
                    '<button type="button" class="btn btn-sm btn-outline-primary mw-duplicate-warning-view" onclick="editExpense(' + d.id + ')" title="View this expense">' +
                        '<i data-feather="external-link" style="width:12px;height:12px;"></i> View' +
                    '</button>' +
                '</span>' +
            '</div>';
        }).join('');

        warningEl.style.display = 'block';
        if (window.feather) feather.replace();
    }

    function hideDuplicateWarning(prefix) {
        var warningEl = document.getElementById(prefix + 'DuplicateWarning');
        if (warningEl) warningEl.style.display = 'none';
    }

    window.dismissDuplicateWarning = function(prefix) {
        hideDuplicateWarning(prefix);
    };

    // ── Merge Into Existing ─────────────────────────────────────
    window.mergeIntoExisting = function(targetId, targetReceiptPath) {
        var newMediaId = document.getElementById('intakeMediaId').value;
        var newReceiptPath = '';

        // Get the new receipt path from the preview image
        var previewImg = document.getElementById('receiptPreviewImg');
        if (previewImg && previewImg.src && !previewImg.src.includes('data:')) {
            newReceiptPath = previewImg.src;
        }

        // If no media from intake, check mobile
        if (!newMediaId) {
            var mobileReview = document.getElementById('mobileExpenseReview');
            if (mobileReview) newMediaId = mobileReview.dataset.mediaId || '';
        }

        var bothHaveReceipts = newMediaId && targetReceiptPath;

        if (bothHaveReceipts) {
            // Show receipt picker
            showReceiptPicker(targetId, targetReceiptPath, newMediaId, newReceiptPath);
        } else {
            // Only one (or no) receipt — just merge, keep whichever exists
            var keepReceipt = newMediaId ? 'source' : 'target';
            executeMerge(targetId, newMediaId, keepReceipt);
        }
    };

    function showReceiptPicker(targetId, targetReceiptPath, newMediaId, newReceiptPath) {
        // Remove any existing picker
        var existing = document.getElementById('receiptPickerOverlay');
        if (existing) existing.remove();

        // Get new receipt from preview/file reader (may be data: URL from FileReader)
        var previewImg = document.getElementById('receiptPreviewImg');
        var newSrc = newReceiptPath;
        if (!newSrc && previewImg && previewImg.src) {
            newSrc = previewImg.src;
        }

        var overlay = document.createElement('div');
        overlay.id = 'receiptPickerOverlay';
        overlay.className = 'mw-receipt-picker-overlay';
        overlay.innerHTML =
            '<div class="mw-receipt-picker">' +
                '<div class="mw-receipt-picker-header">' +
                    '<strong>Which receipt do you want to keep?</strong>' +
                    '<button type="button" onclick="closeReceiptPicker()" class="mw-receipt-picker-close">&times;</button>' +
                '</div>' +
                '<div class="mw-receipt-picker-options">' +
                    '<div class="mw-receipt-picker-option mw-receipt-selected" data-choice="target" onclick="selectReceipt(this)">' +
                        '<img src="' + esc(targetReceiptPath) + '" alt="Existing receipt">' +
                        '<span class="mw-receipt-picker-label">Existing</span>' +
                    '</div>' +
                    '<div class="mw-receipt-picker-option" data-choice="source" onclick="selectReceipt(this)">' +
                        '<img src="' + esc(newSrc) + '" alt="New receipt">' +
                        '<span class="mw-receipt-picker-label">New scan</span>' +
                    '</div>' +
                '</div>' +
                '<button type="button" class="btn btn-success btn-sm w-100 mt-2" onclick="confirmReceiptMerge(' + targetId + ', \'' + newMediaId + '\')">' +
                    '<i data-feather="check" style="width:14px;height:14px;"></i> Merge' +
                '</button>' +
            '</div>';

        document.body.appendChild(overlay);
        if (window.feather) feather.replace();
    }

    window.selectReceipt = function(el) {
        var picker = el.closest('.mw-receipt-picker');
        picker.querySelectorAll('.mw-receipt-picker-option').forEach(function(o) {
            o.classList.remove('mw-receipt-selected');
        });
        el.classList.add('mw-receipt-selected');
    };

    window.closeReceiptPicker = function() {
        var overlay = document.getElementById('receiptPickerOverlay');
        if (overlay) overlay.remove();
    };

    window.confirmReceiptMerge = function(targetId, newMediaId) {
        var selected = document.querySelector('.mw-receipt-picker-option.mw-receipt-selected');
        var keepReceipt = selected ? selected.dataset.choice : 'target';
        closeReceiptPicker();
        executeMerge(targetId, newMediaId, keepReceipt);
    };

    async function executeMerge(targetId, sourceMediaId, keepReceipt) {
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'merge_receipt',
                    csrf_token: CSRF,
                    target_id: targetId,
                    source_media_id: sourceMediaId || null,
                    keep_receipt: keepReceipt,
                }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);

            // Success — reset capture and refresh list
            resetCapture();
            loadExpenses(currentPage);
            loadStats();

            // Show toast/alert
            if (typeof mobileToast === 'function' && window.innerWidth < 768) {
                mobileToast('Merged into existing expense');
            } else {
                alert('Receipt merged into existing expense');
            }
        } catch(e) {
            alert('Merge failed: ' + e.message);
        }
    }

    // Prompt-based duplicate check for save time — returns true if OK to proceed
    async function confirmDuplicateCheck(vendorName, vendorId, total, date, excludeId) {
        try {
            var params = new URLSearchParams({ action: 'check_duplicates' });
            if (vendorName) params.set('vendor_name', vendorName);
            if (vendorId) params.set('vendor_id', vendorId);
            if (total) params.set('total', total);
            if (date) params.set('expense_date', date);
            if (excludeId) params.set('exclude_id', excludeId);

            var r = await fetch('/crm/api/expenses.php?' + params);
            var d = await r.json();

            if (d.success && d.has_duplicates && d.duplicates.length > 0) {
                var dup = d.duplicates[0];
                var vendorDisplay = dup.vendor_name || dup.vendor_name_raw || 'Unknown';

                // Bug #11 fix: confirm() silently returns false on Android WebView (same class of
                // bug as #4 where alert() hangs). The duplicate warning banner in the review panel
                // already warned the user — don't block the save with a native dialog.
                // On desktop, use confirm(); on mobile/Capacitor, toast a warning and allow the save.
                var isMobileWebView = !!(window.Capacitor || /Android/i.test(navigator.userAgent));
                if (isMobileWebView) {
                    var warnMsg = 'Possible duplicate: ' + vendorDisplay + ' $' + parseFloat(dup.total).toFixed(2);
                    if (typeof mobileToast === 'function') {
                        mobileToast(warnMsg, true);
                    }
                    return true; // Allow save — user was already warned by the in-panel banner
                }

                var msg = 'Possible duplicate detected!\n\n' +
                    'Existing expense: ' + vendorDisplay + ' — $' + parseFloat(dup.total).toFixed(2) + ' on ' + dup.expense_date + ' (' + dup.status + ')';
                if (d.duplicates.length > 1) {
                    msg += '\n+ ' + (d.duplicates.length - 1) + ' more similar expense(s)';
                }
                msg += '\n\nSave anyway?';
                return confirm(msg);
            }
            return true; // No duplicates, proceed
        } catch(e) {
            console.error('confirmDuplicateCheck', e);
            return true; // On error, allow save
        }
    }

    window.resetCapture = function() {
        document.getElementById('receiptCaptureCard').style.display = 'block';
        document.getElementById('receiptReviewPanel').style.display = 'none';
        document.getElementById('capturePrompt').style.display = 'block';
        document.getElementById('analyzeSpinner').style.display = 'none';

        // Clean up any pending ephemeral file input (Android WebView fix)
        cleanupPendingReceiptInput();

        // Reset static file inputs (fallback)
        document.getElementById('receiptFileInput').value = '';
        document.getElementById('receiptGalleryInput').value = '';

        // Clear review form
        document.getElementById('intakeMediaId').value = '';
        document.getElementById('intakeOcrText').value = '';
        document.getElementById('intakeOcrParsed').value = '';
        document.getElementById('rvVendorSearch').value = '';
        document.getElementById('rvVendorId').value = '';
        document.getElementById('rvDate').value = '';
        document.getElementById('rvDate').dispatchEvent(new Event('input', { bubbles: true }));
        document.getElementById('rvDate').dispatchEvent(new Event('change', { bubbles: true }));
        document.getElementById('rvAmount').value = '';
        document.getElementById('rvGst').value = '0';
        if (document.getElementById('rvPst')) document.getElementById('rvPst').value = '0';
        if (document.getElementById('rvRecyclingTax')) document.getElementById('rvRecyclingTax').value = '0';
        document.getElementById('rvTotal').value = '';
        document.getElementById('rvAcctCategory').value = '';
        document.getElementById('rvGbpCategory').value = '';
        document.getElementById('rvPayment').value = '';
        document.getElementById('rvJobId').value = '';
        document.getElementById('rvDescription').value = '';
        document.getElementById('rvNotes').value = '';

        // Clear confidence dots
        ['confVendor','confDate','confGst','confTotal','confCategory','confPayment'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) { el.className = 'mw-confidence-dot'; el.title = ''; }
        });

        // Clear line items
        window.currentReviewLineItems = [];
        var rvLiSection = document.getElementById('rvLineItemsSection');
        if (rvLiSection) rvLiSection.style.display = 'none';

        // Clear duplicate warning
        hideDuplicateWarning('rv');
    };

    // ── Save from Review Panel ────────────────────────────────────
    window.saveFromReview = function() { saveReviewExpense(false); };
    window.saveAndSend = function() { saveReviewExpense(true); };

    // One save at a time: a second click while the duplicate check or the save is still
    // out would create a second expense for the same photo.
    var reviewSaveInFlight = false;
    async function saveReviewExpense(andSend) {
        if (reviewSaveInFlight) return;
        reviewSaveInFlight = true;
        try { await saveReviewExpenseOnce(andSend); } finally { reviewSaveInFlight = false; }
    }

    async function saveReviewExpenseOnce(andSend) {
        // Prepare line items for saving — carries ocr_name / removed / manual so the
        // server records per-vendor lessons from any correction made here.
        var liPayload = reviewLineItemsPayload('review');
        var reviewLiSource = (window.currentReviewLineItemsMeta || {}).source || null;

        function buildData() {
            return {
                action: 'create',
                csrf_token: CSRF,
                expense_date: document.getElementById('rvDate').value,
                vendor_id: document.getElementById('rvVendorId').value || null,
                vendor_name_raw: document.getElementById('rvVendorSearch').value,
                payment_method: document.getElementById('rvPayment').value,
                amount: document.getElementById('rvAmount').value,
                gst_amount: document.getElementById('rvGst').value,
                pst_amount: document.getElementById('rvPst')?.value || '0',
                recycling_tax: document.getElementById('rvRecyclingTax')?.value || '0',
                total: document.getElementById('rvTotal').value,
                accounting_category: document.getElementById('rvAcctCategory').value,
                gbp_category: document.getElementById('rvGbpCategory').value,
                job_id: document.getElementById('rvJobId').value || null,
                description: document.getElementById('rvDescription').value,
                notes: document.getElementById('rvNotes').value,
                receipt_media_id: document.getElementById('intakeMediaId').value || null,
                receipt_lat: currentGpsLat,
                receipt_lng: currentGpsLng,
                raw_ocr_json: document.getElementById('intakeOcrText').value || null,
                ocr_parsed: document.getElementById('intakeOcrParsed').value || null,
                status: 'draft',
                line_items: liPayload,
                line_items_source: reviewLiSource,
            };
        }

        var data = buildData();
        if (!data.total || parseFloat(data.total) <= 0) {
            alert('Please enter a total amount');
            return;
        }

        // Duplicate check at save time
        var okToSave = await confirmDuplicateCheck(
            data.vendor_name_raw, data.vendor_id, data.total, data.expense_date, null
        );
        if (!okToSave) return;

        try {
            var d = await withCSRFRetry(async function() {
                var r = await fetch('/crm/api/expenses.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(buildData()),
                });
                var result = await r.json();
                if (!result.success) throw new Error(result.error);
                return result;
            });

            // Capture context for impact card before resetting
            var savedVendor = document.getElementById('rvVendorSearch').value;
            var savedTotal  = parseFloat(document.getElementById('rvTotal').value || '0');
            var savedJobId  = document.getElementById('rvJobId').value;
            var savedCat    = document.getElementById('rvAcctCategory').value;

            // If "Save & Send", send receipt
            if (andSend && d.expense_id) {
                var sr = await fetch('/crm/api/receipt-send.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ csrf_token: CSRF, expense_id: d.expense_id }),
                });
                var sd = await sr.json();
                if (!sd.success) {
                    alert('Expense saved, but send failed: ' + (sd.error || sd.message));
                }
            }

            // Reset and refresh list
            resetCapture();
            loadExpenses(currentPage);
            loadStats();
            if (andSend) loadSendLog();

            // Show profitability impact card
            showImpactCard(savedVendor, savedTotal, savedCat, savedJobId, d.expense_id, andSend);
        } catch(e) {
            var userMsg = (e.message && e.message.indexOf('SQLSTATE') !== -1)
                ? 'Could not save — please try again or reload the page'
                : ('Error: ' + e.message);
            alert(userMsg);
        }
    }

    // ── Post-Save Impact Card ─────────────────────────────────────
    var _impactExpenseId = null;

    async function showImpactCard(vendor, total, category, jobId, expenseId, wasSent) {
        var card = document.getElementById('mw-impact-card');
        var body = document.getElementById('mw-impact-body');
        var vendorEl = document.getElementById('mw-impact-vendor');
        var fwdBtn = document.getElementById('mw-impact-forward-btn');
        if (!card || !body) return;

        _impactExpenseId = expenseId;

        // Header
        vendorEl.textContent = vendor || 'Expense saved';

        // Base body: amount + category
        var html = '<div class="mw-impact-row">';
        html += '<div class="mw-impact-amount">$' + total.toFixed(2) + '</div>';
        html += '<span class="mw-impact-cat badge bg-secondary">' + esc(category || 'Uncategorised') + '</span>';
        html += '</div>';

        if (!wasSent && fwdBtn) {
            fwdBtn.style.display = 'inline-flex';
        } else if (fwdBtn) {
            fwdBtn.style.display = 'none';
        }

        // Job impact section
        if (jobId) {
            html += '<div class="mw-impact-job-loading" id="mw-impact-job-row"><span class="mw-impact-spinner"></span> Calculating job impact…</div>';
        }

        body.innerHTML = html;
        card.style.display = 'block';
        if (window.feather) feather.replace();

        // Scroll impact card into view
        card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });

        // Async: load job margin impact
        if (jobId) {
            try {
                var r = await fetch('/crm/api/expenses.php?action=job_margin&plan_id=' + jobId);
                var d = await r.json();
                var jobRow = document.getElementById('mw-impact-job-row');
                if (jobRow && d.success && d.margin) {
                    var m = d.margin;
                    var matPct = parseFloat(m.material_margin_pct || 0);
                    var pctClass = matPct >= 20 ? 'mw-impact-pct-good' : matPct >= 0 ? 'mw-impact-pct-warn' : 'mw-impact-pct-over';
                    var pctLabel = (matPct >= 0 ? '+' : '') + matPct.toFixed(1) + '%';
                    jobRow.className = 'mw-impact-job-row';
                    jobRow.innerHTML =
                        '<div class="mw-impact-job-title"><i data-feather="briefcase" style="width:13px;height:13px;"></i> ' + esc(m.plan_title || 'Job #' + jobId) + '</div>' +
                        '<div class="mw-impact-job-stats">' +
                            '<span>Materials: $' + parseFloat(m.actual_materials).toFixed(2) + ' / $' + parseFloat(m.quoted_materials).toFixed(2) + ' quoted</span>' +
                            '<span class="mw-impact-pct ' + pctClass + '">' + pctLabel + ' margin</span>' +
                        '</div>';
                    if (window.feather) feather.replace();
                } else if (jobRow) {
                    jobRow.remove();
                }
            } catch(e) {
                var jobRow2 = document.getElementById('mw-impact-job-row');
                if (jobRow2) jobRow2.remove();
            }
        }
    }

    window.forwardImpactExpense = async function() {
        if (!_impactExpenseId) return;
        var btn = document.getElementById('mw-impact-forward-btn');
        if (btn) { btn.disabled = true; btn.textContent = 'Forwarding…'; }
        try {
            var r = await fetch('/crm/api/receipt-send.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf_token: CSRF, expense_id: _impactExpenseId }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error || d.message);
            if (btn) { btn.style.display = 'none'; }
            var body2 = document.getElementById('mw-impact-body');
            if (body2) {
                var sentNote = document.createElement('p');
                sentNote.className = 'mw-impact-sent-note';
                sentNote.textContent = '✓ Forwarded to QuickBooks';
                body2.appendChild(sentNote);
            }
            loadSendLog();
            loadReviewQueue();
        } catch(e) {
            alert('Forward failed: ' + e.message);
            if (btn) { btn.disabled = false; btn.innerHTML = '<i data-feather="send" style="width:14px;height:14px;"></i> Forward to QB'; if (window.feather) feather.replace(); }
        }
    };

    // ── Categories ───────────────────────────────────────────────
    async function loadCategories() {
        try {
            var r = await fetch('/crm/api/vendors.php?action=categories');
            var d = await r.json();
            if (d.success) {
                categories = d;
                populateCategoryDropdowns();
            }
        } catch(e) { console.error('loadCategories', e); }
    }

    function populateCategoryDropdowns() {
        var acctSelects = ['expAcctCategory', 'vendorAcctCategory', 'filterCategory', 'rvAcctCategory', 'mobileRvCategory'];
        var gbpSelects = ['vendorGbpCategory', 'rvGbpCategory'];

        acctSelects.forEach(function(id) {
            var el = document.getElementById(id);
            if (!el) return;
            var current = el.value;
            el.innerHTML = '<option value="">Select...</option>';
            categories.accounting_categories.forEach(function(c) {
                el.innerHTML += '<option value="' + esc(c) + '">' + esc(c) + '</option>';
            });
            el.value = current;
        });

        gbpSelects.forEach(function(id) {
            var el = document.getElementById(id);
            if (!el) return;
            var current = el.value;
            el.innerHTML = '<option value="">Select...</option>';
            categories.gbp_categories.forEach(function(c) {
                el.innerHTML += '<option value="' + esc(c) + '">' + esc(c) + '</option>';
            });
            el.value = current;
        });
    }

    // ── Expenses List ────────────────────────────────────────────
    window.loadExpenses = async function(page) {
        currentPage = page || 1;
        var params = new URLSearchParams({ action: 'list', page: currentPage });

        var dateFrom = document.getElementById('filterDateFrom').value;
        var dateTo = document.getElementById('filterDateTo').value;
        var cat = document.getElementById('filterCategory').value;
        var status = document.getElementById('filterStatus').value;
        var search = document.getElementById('filterSearch').value;

        if (dateFrom) params.set('date_from', dateFrom);
        if (dateTo) params.set('date_to', dateTo);
        if (cat) params.set('category', cat);
        if (status) params.set('status', status);
        if (search) params.set('search', search);
        params.set('sort_by', currentSortBy);
        params.set('sort_dir', currentSortDir);

        // Update sort indicators on headers using CSS classes
        document.querySelectorAll('th[data-sort]').forEach(function(th) {
            th.classList.remove('mw-sort-asc', 'mw-sort-desc');
            if (th.dataset.sort === currentSortBy) {
                th.classList.add(currentSortDir === 'asc' ? 'mw-sort-asc' : 'mw-sort-desc');
            }
        });

        try {
            var r = await fetch('/crm/api/expenses.php?' + params);
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            window.__bankDataThrough = d.bank_data_through || null;
            renderExpenses(d.expenses, d.total, d.page, d.pages, d.per_page);
            renderMobileExpenses(d.expenses);
        } catch(e) {
            document.getElementById('expensesTableBody').innerHTML =
                '<tr><td colspan="11" class="text-center py-4 text-danger">' + e.message + '</td></tr>';
        }
    };

    window.sortExpenses = function(col) {
        if (currentSortBy === col) {
            currentSortDir = currentSortDir === 'desc' ? 'asc' : 'desc';
        } else {
            currentSortBy = col;
            // Date & total: newest/largest first. Text columns: A→Z first.
            currentSortDir = (col === 'date' || col === 'total') ? 'desc' : 'asc';
        }
        loadExpenses(1);
    };

    function buildExpenseRow(e, rowClass) {
        var vendorName = e.vendor_name || e.vendor_name_raw || '—';
        var statusBadge = {
            draft: 'bg-secondary',
            approved: 'bg-primary',
            rejected: 'bg-danger',
            forwarded: 'bg-success',
        }[e.status] || 'bg-secondary';

        // A copy of a receipt already in a filed year is stored as 'rejected' with a "Filed:" reason; it is not a rejection.
        var statusLabel = e.status;
        if (e.status === 'rejected' && /^Filed:/.test(e.rejection_reason || '')) {
            statusBadge = 'bg-secondary';
            statusLabel = 'filed';
        }

        window.__expBank = window.__expBank || {};
        window.__expBank[e.id] = e;
        // Bank icon + word (Ittai v1.2 status colours in mowology-brand.css .it-bank): Linked (click to check) /
        // Missing (booked card receipt, no bank line) / Waiting (newer than the last imported statement) / grey dash (not expected yet).
        var BANK_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="3" y1="22" x2="21" y2="22"/><line x1="6" y1="18" x2="6" y2="11"/><line x1="10" y1="18" x2="10" y2="11"/><line x1="14" y1="18" x2="14" y2="11"/><line x1="18" y1="18" x2="18" y2="11"/><polygon points="12 2 20 7 4 7"/></svg>';
        var bankExpected = (e.status === 'approved' || e.status === 'forwarded' || statusLabel === 'filed')
            && String(e.payment_method || '').toLowerCase() !== 'cash';
        var bankWaiting = bankExpected && window.__bankDataThrough && e.expense_date > window.__bankDataThrough;
        var bankCell = e.bank_line
            ? '<a href="#" class="it-bank it-bank--linked" onclick="openBankLinkPopup(event,' + e.id + ');return false;" title="Linked to a bank line — click to check">' + BANK_SVG + 'Linked</a>'
            : (bankWaiting
                ? '<span class="it-bank it-bank--waiting" title="Waiting for a statement: bank lines are imported only up to ' + esc(window.__bankDataThrough) + '">' + BANK_SVG + 'Waiting</span>'
            : bankExpected
                ? '<span class="it-bank it-bank--missing" title="Not linked to a bank line">' + BANK_SVG + 'Missing</span>'
                : '<span class="it-bank it-bank--idle" title="Not linked to a bank line (not expected yet)">' + BANK_SVG + '&ndash;</span>');

        var conf = parseInt(e.match_confidence) || 0;
        var confDot = '';
        if (conf >= 70) confDot = '<span class="mw-conf-dot-sm mw-conf-high" title="High confidence ' + conf + '%"></span>';
        else if (conf >= 40) confDot = '<span class="mw-conf-dot-sm mw-conf-medium" title="Medium confidence ' + conf + '%"></span>';
        else if (conf > 0) confDot = '<span class="mw-conf-dot-sm mw-conf-low" title="Low confidence ' + conf + '%"></span>';
        else confDot = '<span class="mw-conf-dot-sm" title="No confidence data"></span>';

        var anomalyScore = parseInt(e.anomaly_score) || 0;
        var anomalyHtml = '';
        if (anomalyScore > 30) {
            anomalyHtml = ' <span class="mw-anomaly-icon mw-anomaly-high" title="High risk: ' + esc(e.anomaly_flags || '') + '"><i data-feather="alert-triangle" style="width:12px;height:12px;"></i></span>';
        } else if (anomalyScore > 15) {
            anomalyHtml = ' <span class="mw-anomaly-icon mw-anomaly-med" title="Medium risk: ' + esc(e.anomaly_flags || '') + '"><i data-feather="alert-circle" style="width:12px;height:12px;"></i></span>';
        }

        // A small cached thumbnail, loaded only when the row scrolls into view (full photos ~1.6 MB each);
        // a PDF or an emailed receipt (the email itself) opens in a new tab from an icon.
        var receiptIcon;
        if (e.receipt_path && e.receipt_kind && e.receipt_kind !== 'image') {
            receiptIcon = '<a href="' + esc(e.receipt_path) + '" target="_blank" rel="noopener" class="mw-receipt-doc" onclick="event.stopPropagation()" title="' + (e.receipt_kind === 'email' ? 'Emailed receipt' : 'PDF receipt') + '">'
                + '<i data-feather="' + (e.receipt_kind === 'email' ? 'mail' : 'file-text') + '" style="width:16px;height:16px"></i></a>';
        } else if (e.receipt_path) {
            receiptIcon = '<img src="' + esc(e.receipt_thumb || e.receipt_path) + '" loading="lazy" decoding="async" alt="Receipt" class="mw-receipt-thumb" title="Click to view receipt" onclick="event.stopPropagation();openLightbox(\'' + esc(e.receipt_path) + '\')">';
        } else {
            receiptIcon = '<span class="mw-receipt-no-img" title="No receipt image"><i data-feather="image" style="width:14px;height:14px;opacity:0.3"></i></span>';
        }

        var actions = '';
        if (e.forwarded_to_accounting) {
            actions += '<span class="badge bg-success me-1" title="Sent to accounting">Sent</span>';
        }
        if (CAN_EDIT) {
            actions += '<button class="btn btn-sm btn-outline-primary me-1" onclick="editExpense(' + e.id + ')" title="Edit"><i data-feather="edit-2" style="width:14px;height:14px;"></i></button>';
            actions += '<button class="btn btn-sm btn-outline-danger" onclick="confirmDeleteExpense(' + e.id + ')" title="Delete"><i data-feather="trash-2" style="width:14px;height:14px;"></i></button>';
        }

        var checkboxCol = CAN_EDIT
            ? '<td><input type="checkbox" class="expense-row-check" data-id="' + e.id + '" onchange="updateBulkBar()"></td>'
            : '';

        return '<tr' + (rowClass ? ' class="' + rowClass + '"' : '') + '>' +
            checkboxCol +
            '<td>' + e.expense_date + '</td>' +
            '<td>' + esc(vendorName) + anomalyHtml + '</td>' +
            '<td><small>' + esc(e.accounting_category || '—') + '</small></td>' +
            '<td class="text-end fw-bold">$' + parseFloat(e.total).toFixed(2) + '</td>' +
            '<td>' + (e.job_id
                ? '<a href="#" class="mw-job-assign-link" onclick="openJobPopover(event,' + e.id + ',' + e.job_id + ');return false;" title="Click to reassign job">#' + e.job_id + '</a>'
                : (CAN_EDIT ? '<a href="#" class="mw-job-assign-link text-muted" onclick="openJobPopover(event,' + e.id + ',null);return false;" title="Assign to job">Assign</a>' : '<span class="text-muted">—</span>')) + '</td>' +
            '<td><span class="badge ' + statusBadge + '"' + (statusLabel === 'filed' ? ' title="' + esc(e.rejection_reason || '') + '"' : '') + '>' + statusLabel + '</span></td>' +
            '<td class="text-center">' + confDot + '</td>' +
            '<td>' + receiptIcon + '</td>' +
            '<td class="text-center">' + bankCell + '</td>' +
            '<td class="text-end text-nowrap">' + actions + '</td>' +
        '</tr>';
    }

    function renderExpenses(expenses, total, page, pages, perPage) {
        var tbody = document.getElementById('expensesTableBody');
        var colSpan = CAN_EDIT ? 11 : 10;

        if (!expenses.length) {
            tbody.innerHTML = '<tr><td colspan="' + colSpan + '" class="text-center py-4 text-muted">No expenses found</td></tr>';
            return;
        }

        var dupResult = findDuplicateGroups(expenses);
        var groups    = dupResult.groups;
        var inGroupIds = dupResult.inGroupIds;
        var html = '';

        // ── Duplicate groups at top ─────────────────────────────
        groups.forEach(function(group) {
            var ids = group.map(function(e) { return e.id; });
            // Keep the most-recently-created; discard the older one
            var sorted = group.slice().sort(function(a, b) {
                return (b.created_at || b.expense_date).localeCompare(a.created_at || a.expense_date);
            });
            var keepId    = sorted[0].id;
            var discardId = sorted[sorted.length - 1].id;

            html += '<tr class="mw-dup-sep-row">' +
                '<td colspan="' + colSpan + '" class="mw-dup-sep-cell">' +
                '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="margin-right:6px;vertical-align:middle;opacity:0.8">' +
                '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>' +
                '<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>' +
                '</svg>Possible duplicate' +
                '</td></tr>';

            group.forEach(function(e) {
                html += buildExpenseRow(e, 'mw-dup-row');
            });

            html += '<tr class="mw-dup-act-row">' +
                '<td colspan="' + colSpan + '" class="mw-dup-act-cell">' +
                (CAN_EDIT
                    ? '<button class="btn btn-sm mw-dup-merge-btn" onclick="mergeDuplicate(' + keepId + ',' + discardId + ')">' +
                      '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:4px;vertical-align:middle">' +
                      '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/>' +
                      '<line x1="6" y1="20" x2="6" y2="14"/><polyline points="3 7 6 4 9 7"/><polyline points="15 7 18 4 21 7"/>' +
                      '</svg>Review &amp; Merge</button> '
                    : '') +
                '<button class="btn btn-sm mw-dup-dismiss-btn" onclick="dismissDuplicate([' + ids.join(',') + '])">' +
                '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:4px;vertical-align:middle">' +
                '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>' +
                '</svg>Not a duplicate</button>' +
                '</td></tr>';
        });

        // Spacer between dup section and normal rows
        var normalExpenses = expenses.filter(function(e) { return !inGroupIds.has(e.id); });
        if (groups.length > 0 && normalExpenses.length > 0) {
            html += '<tr class="mw-dup-body-sep"><td colspan="' + colSpan + '"></td></tr>';
        }

        // ── Normal expense rows ─────────────────────────────────
        normalExpenses.forEach(function(e) { html += buildExpenseRow(e, ''); });

        tbody.innerHTML = html;
        if (window.feather) feather.replace();
        renderPagination(total, page, pages, perPage);
    }

    function renderPagination(total, page, pages, perPage) {
        var info = document.getElementById('paginationInfo');
        var links = document.getElementById('paginationLinks');
        var wrapper = document.getElementById('expensePagination');

        if (pages <= 1) {
            if (wrapper) wrapper.style.display = 'none';
            return;
        }

        if (wrapper) wrapper.style.display = 'flex';
        info.textContent = 'Showing ' + ((page-1)*perPage + 1) + '–' + Math.min(page*perPage, total) + ' of ' + total;

        var html = '';
        if (page > 1) html += '<li class="page-item"><a class="page-link" href="#" onclick="loadExpenses(' + (page-1) + ');return false;">&laquo;</a></li>';
        for (var i = Math.max(1, page-2); i <= Math.min(pages, page+2); i++) {
            html += '<li class="page-item ' + (i===page?'active':'') + '"><a class="page-link" href="#" onclick="loadExpenses(' + i + ');return false;">' + i + '</a></li>';
        }
        if (page < pages) html += '<li class="page-item"><a class="page-link" href="#" onclick="loadExpenses(' + (page+1) + ');return false;">&raquo;</a></li>';
        links.innerHTML = html;
    }

    // ── Duplicate Detection Helpers ───────────────────────────────
    function isDuplicatePair(a, b) {
        if (Math.abs(parseFloat(a.total) - parseFloat(b.total)) > 0.01) return false;
        var dA = new Date(a.expense_date), dB = new Date(b.expense_date);
        if (Math.abs(dA - dB) > 3 * 86400000) return false; // > 3 days apart = not a dup
        var vA = (a.vendor_name || a.vendor_name_raw || '').toLowerCase().trim();
        var vB = (b.vendor_name || b.vendor_name_raw || '').toLowerCase().trim();
        if (a.vendor_id && b.vendor_id && parseInt(a.vendor_id) === parseInt(b.vendor_id)) return true;
        if (vA.length >= 3 && vB.length >= 3) {
            if (vA === vB) return true;
            if (vA.slice(0, 5) === vB.slice(0, 5)) return true;
            if (vA.includes(vB.slice(0, 6)) || vB.includes(vA.slice(0, 6))) return true;
        }
        if (!vA && !vB) return true; // both anonymous, same total + date
        return false;
    }
    // "Not a duplicate" is kept on the server (expense_duplicate_dismissals, shared with
    // Penny's card — /crm/api/bookkeeper.php); sessionStorage stays as the fallback for
    // users without approve rights or before migration 1127.
    var serverDismissed = [];
    function getDismissedPairs() {
        var local = [];
        try { local = JSON.parse(sessionStorage.getItem('mw_dup_dismissed') || '[]'); } catch(e) {}
        return local.concat(serverDismissed);
    }
    function dismissPair(idA, idB) {
        var key = [Math.min(idA, idB), Math.max(idA, idB)].join('_');
        var pairs = getDismissedPairs();
        if (pairs.indexOf(key) === -1) {
            try {
                var local = JSON.parse(sessionStorage.getItem('mw_dup_dismissed') || '[]');
                local.push(key);
                sessionStorage.setItem('mw_dup_dismissed', JSON.stringify(local));
            } catch(e) {}
        }
        fetch('/crm/api/bookkeeper.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ mode: 'not_dupe', pairs: [[idA, idB]], csrf_token: CSRF }) }).catch(function() {});
    }
    function isPairDismissed(idA, idB) {
        var key = [Math.min(idA, idB), Math.max(idA, idB)].join('_');
        return getDismissedPairs().indexOf(key) !== -1;
    }
    fetch('/crm/api/bookkeeper.php?mode=dismissed_dupes', { cache: 'no-store' })
        .then(function(r) { return r.ok ? r.json() : null; })
        .then(function(d) {
            if (!d || !d.ok || !d.pairs || !d.pairs.length) return;
            serverDismissed = d.pairs.map(function(p) { return Math.min(p[0], p[1]) + '_' + Math.max(p[0], p[1]); });
            if (typeof loadExpenses === 'function') loadExpenses(currentPage);
        })
        .catch(function() {});
    function findDuplicateGroups(expenses) {
        var groups = [], inGroupIds = new Set();
        // A receipt already set aside (rejected, e.g. "Merged into receipt #7") is no longer a copy:
        // left in, Review & Merge kept picking it as the one to remove and never reached the live
        // copies — Home Depot $64.26 x4 (2026-10-13).
        expenses = expenses.filter(function(e) { return e.status !== 'rejected'; });
        for (var i = 0; i < expenses.length; i++) {
            if (inGroupIds.has(expenses[i].id)) continue;
            var group = [expenses[i]];
            for (var j = i + 1; j < expenses.length; j++) {
                if (inGroupIds.has(expenses[j].id)) continue;
                if (isDuplicatePair(expenses[i], expenses[j]) && !isPairDismissed(expenses[i].id, expenses[j].id)) {
                    group.push(expenses[j]);
                }
            }
            if (group.length > 1) {
                group.forEach(function(e) { inGroupIds.add(e.id); });
                groups.push(group);
            }
        }
        return { groups: groups, inGroupIds: inGroupIds };
    }
    // ── Expense Merge Modal ──────────────────────────────────────
    var expMergeA = null, expMergeB = null;
    var expMergeKeepId = null, expMergeDiscardId = null;

    window.mergeDuplicate = async function(keepId, discardId) {
        expMergeKeepId = keepId;
        expMergeDiscardId = discardId;

        var modal = document.getElementById('expenseMergeModal');
        var body = document.getElementById('expMergeModalBody');
        var footer = document.getElementById('expMergeModalFooter');
        body.innerHTML = '<div class="text-center py-4"><div class="spinner-border text-primary"></div><p class="mt-2 text-muted">Loading expenses...</p></div>';
        footer.style.display = 'none';
        $(modal).modal('show');

        try {
            var [rA, rB] = await Promise.all([
                fetch('/crm/api/expenses.php?action=get&id=' + keepId).then(function(r) { return r.json(); }),
                fetch('/crm/api/expenses.php?action=get&id=' + discardId).then(function(r) { return r.json(); })
            ]);
            if (!rA.success || !rB.success) throw new Error('Failed to load expense details');
            expMergeA = rA.expense;
            expMergeB = rB.expense;
            renderExpenseMergeComparison();
            footer.style.display = '';
            if (window.feather) feather.replace();
        } catch(e) {
            body.innerHTML = '<div class="alert alert-danger">Failed to load expenses: ' + esc(e.message) + '</div>';
        }
    };

    function renderExpenseMergeComparison() {
        var a = expMergeA, b = expMergeB;
        var fields = [
            { key: 'vendor', label: 'Vendor', valA: a.vendor_name || a.vendor_name_raw || '', valB: b.vendor_name || b.vendor_name_raw || '' },
            { key: 'expense_date', label: 'Date', valA: a.expense_date || '', valB: b.expense_date || '' },
            { key: 'total', label: 'Total', valA: a.total ? '$' + parseFloat(a.total).toFixed(2) : '', valB: b.total ? '$' + parseFloat(b.total).toFixed(2) : '' },
            { key: 'amount', label: 'Subtotal', valA: a.amount ? '$' + parseFloat(a.amount).toFixed(2) : '', valB: b.amount ? '$' + parseFloat(b.amount).toFixed(2) : '' },
            { key: 'gst', label: 'GST', valA: a.gst_amount ? '$' + parseFloat(a.gst_amount).toFixed(2) : '$0.00', valB: b.gst_amount ? '$' + parseFloat(b.gst_amount).toFixed(2) : '$0.00' },
            { key: 'pst', label: 'PST', valA: a.pst_amount ? '$' + parseFloat(a.pst_amount).toFixed(2) : '$0.00', valB: b.pst_amount ? '$' + parseFloat(b.pst_amount).toFixed(2) : '$0.00' },
            { key: 'accounting_category', label: 'Category', valA: a.accounting_category || '', valB: b.accounting_category || '' },
            { key: 'payment_method', label: 'Payment', valA: a.payment_method || '', valB: b.payment_method || '' },
            { key: 'job_id', label: 'Job', valA: a.job_id ? '#' + a.job_id + (a.job_contact_name ? ' (' + a.job_contact_name + ')' : '') : '', valB: b.job_id ? '#' + b.job_id + (b.job_contact_name ? ' (' + b.job_contact_name + ')' : '') : '' },
            { key: 'description', label: 'Description', valA: a.description || '', valB: b.description || '' },
            { key: 'notes', label: 'Notes', valA: a.notes || '', valB: b.notes || '' },
        ];

        var html = '<div class="mb-3">';
        html += '<div class="d-flex justify-content-between align-items-center mb-3">';
        html += '<small class="text-muted">Select which value to keep for each field. The other expense will be deleted.</small>';
        html += '<button type="button" class="btn btn-sm mw-merge-swap-btn" onclick="swapExpenseMergeSides()">';
        html += '<i data-feather="refresh-cw" style="width:14px;height:14px;"></i> Swap Sides</button>';
        html += '</div>';

        html += '<table class="mw-merge-table">';
        html += '<thead><tr>';
        html += '<th class="mw-merge-field-label">Field</th>';
        html += '<th class="mw-merge-radio-cell" style="background:#d4edda;">Keep — #' + a.id + '</th>';
        html += '<th class="mw-merge-radio-cell" style="background:#f8d7da;">Discard — #' + b.id + '</th>';
        html += '</tr></thead><tbody>';

        fields.forEach(function(f) {
            var defaultChoice = 'keep';
            if (!f.valA && f.valB) defaultChoice = 'discard';

            html += '<tr>';
            html += '<td class="mw-merge-field-label">' + f.label + '</td>';
            html += '<td class="mw-merge-radio-cell"><label>';
            html += '<input type="radio" name="exp_merge_' + f.key + '" value="keep"' + (defaultChoice === 'keep' ? ' checked' : '') + '> ';
            html += f.valA ? esc(f.valA) : '<span class="mw-merge-value-empty">empty</span>';
            html += '</label></td>';
            html += '<td class="mw-merge-radio-cell"><label>';
            html += '<input type="radio" name="exp_merge_' + f.key + '" value="discard"' + (defaultChoice === 'discard' ? ' checked' : '') + '> ';
            html += f.valB ? esc(f.valB) : '<span class="mw-merge-value-empty">empty</span>';
            html += '</label></td>';
            html += '</tr>';
        });

        // Receipt row — the receipt itself, so the two can be compared: a photo, a PDF (shown inline)
        // or an emailed receipt (sandboxed). A PDF in an <img> showed nothing (2026-10-14).
        function mergeReceipt(x) {
            if (!x.receipt_path) return '<span class="mw-merge-value-empty">no receipt</span>';
            var mime = x.receipt_mime_type || '';
            var open = '<a href="' + esc(x.receipt_path) + '" target="_blank" rel="noopener" class="d-block small mt-1">Open full size</a>';
            if (/pdf/i.test(mime)) return '<iframe src="' + esc(x.receipt_path) + '#toolbar=0&view=FitH" class="mw-merge-receipt-frame" title="PDF receipt #' + x.id + '"></iframe>' + open;
            if (/html/i.test(mime)) return '<iframe src="' + esc(x.receipt_path) + '" sandbox="" referrerpolicy="no-referrer" class="mw-merge-receipt-frame" title="Emailed receipt #' + x.id + '"></iframe>' + open;
            return '<img src="' + esc(x.receipt_path) + '&thumb=1" alt="Receipt #' + x.id + '" class="mw-merge-receipt-img">' + open;
        }
        var receiptA = mergeReceipt(a);
        var receiptB = mergeReceipt(b);
        var receiptDefault = 'keep';
        if (!a.receipt_path && b.receipt_path) receiptDefault = 'discard';

        html += '<tr>';
        html += '<td class="mw-merge-field-label">Receipt</td>';
        html += '<td class="mw-merge-radio-cell"><label>';
        html += '<input type="radio" name="exp_merge_receipt" value="keep"' + (receiptDefault === 'keep' ? ' checked' : '') + '> ' + receiptA;
        html += '</label></td>';
        html += '<td class="mw-merge-radio-cell"><label>';
        html += '<input type="radio" name="exp_merge_receipt" value="discard"' + (receiptDefault === 'discard' ? ' checked' : '') + '> ' + receiptB;
        html += '</label></td>';
        html += '</tr>';

        html += '</tbody></table>';
        html += '</div>';

        document.getElementById('expMergeModalBody').innerHTML = html;
    }

    window.swapExpenseMergeSides = function() {
        var tmp = expMergeA;
        expMergeA = expMergeB;
        expMergeB = tmp;
        expMergeKeepId = parseInt(expMergeA.id);
        expMergeDiscardId = parseInt(expMergeB.id);
        renderExpenseMergeComparison();
        if (window.feather) feather.replace();
    };

    window.executeExpenseMerge = async function() {
        if (!expMergeKeepId || !expMergeDiscardId) return;

        var fields = {};
        var fieldKeys = ['vendor', 'expense_date', 'total', 'amount', 'gst', 'pst',
            'accounting_category', 'payment_method', 'job_id', 'description', 'notes', 'receipt'];
        fieldKeys.forEach(function(key) {
            var radios = document.querySelectorAll('input[name="exp_merge_' + key + '"]');
            radios.forEach(function(r) { if (r.checked) fields[key] = r.value; });
        });

        if (!confirm('Merge expense #' + expMergeDiscardId + ' into #' + expMergeKeepId + '? The discarded expense will be permanently deleted.')) return;

        var btn = document.getElementById('expMergeConfirmBtn');
        var footer = document.getElementById('expMergeModalFooter');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Merging...';

        var prevErr = footer.querySelector('.mw-merge-error');
        if (prevErr) prevErr.remove();

        var controller = new AbortController();
        var timeoutId = setTimeout(function() { controller.abort(); }, 20000);

        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                signal: controller.signal,
                body: JSON.stringify({
                    action: 'merge',
                    csrf_token: CSRF,
                    keep_id: expMergeKeepId,
                    discard_id: expMergeDiscardId,
                    fields: fields
                }),
            });
            clearTimeout(timeoutId);
            var d = await r.json();
            if (!d.success) throw new Error(d.error || 'Unknown error');
            $('#expenseMergeModal').modal('hide');
            loadExpenses(currentPage);
            loadStats();
        } catch(e) {
            clearTimeout(timeoutId);
            var msg = e.name === 'AbortError'
                ? 'Merge timed out — please try again.'
                : 'Merge failed: ' + e.message;
            var errEl = document.createElement('div');
            errEl.className = 'mw-merge-error alert alert-danger mb-0 mt-2 w-100';
            errEl.style.cssText = 'font-size:0.85rem;';
            errEl.textContent = msg;
            footer.appendChild(errEl);
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i data-feather="git-merge" style="width:14px;height:14px;"></i> Merge Expenses';
            if (window.feather) feather.replace();
        }
    };
    window.dismissDuplicate = function(ids) {
        for (var i = 0; i < ids.length; i++) {
            for (var j = i + 1; j < ids.length; j++) { dismissPair(ids[i], ids[j]); }
        }
        loadExpenses(currentPage);
    };

    // ── Stats ────────────────────────────────────────────────────
    async function loadStats() {
        try {
            var r = await fetch('/crm/api/expenses.php?action=stats');
            var d = await r.json();
            if (d.success) {
                document.getElementById('statTotal').textContent = '$' + parseFloat(d.stats.total_amount).toFixed(2);
                document.getElementById('statCount').textContent = d.stats.total_count;
                document.getElementById('statForwarded').textContent = d.stats.forwarded_count;
                document.getElementById('statDrafts').textContent = d.stats.draft_count;
                document.getElementById('expenseStats').style.display = 'flex';
                updateMobileStats(d.stats);
            }
        } catch(e) { console.error('loadStats', e); }
    }

    // ── Send Receipt ─────────────────────────────────────────────
    window.sendReceipt = async function(expenseId) {
        if (!confirm('Send this receipt to the accounting email?')) return;

        try {
            var r = await fetch('/crm/api/receipt-send.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf_token: CSRF, expense_id: expenseId }),
            });
            var d = await r.json();
            alert(d.message || (d.success ? 'Sent!' : 'Failed'));
            if (d.success) {
                loadExpenses(currentPage);
                loadStats();
                loadSendLog();
            }
        } catch(e) { alert('Error: ' + e.message); }
    };

    // ── Delete single expense ────────────────────────────────────
    window.confirmDeleteExpense = async function(id) {
        if (!confirm('Delete this expense? This cannot be undone.')) return;
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'delete', csrf_token: CSRF, id: id }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            loadExpenses(currentPage);
            loadStats();
        } catch(e) { alert('Delete failed: ' + e.message); }
    };

    // ── Bulk select / delete ────────────────────────────────────
    function toggleSelectAll(checked) {
        document.querySelectorAll('.expense-row-check').forEach(function(cb) { cb.checked = checked; });
        updateBulkBar();
    }

    function updateBulkBar() {
        var bar = document.getElementById('bulkActionsBar');
        var countEl = document.getElementById('bulkSelectedCount');
        if (!bar) return;
        var checked = document.querySelectorAll('.expense-row-check:checked').length;
        if (checked > 0) {
            bar.style.display = 'flex';
            countEl.textContent = checked + ' selected';
        } else {
            bar.style.display = 'none';
        }
    }

    window.deleteSelected = async function() {
        var ids = Array.from(document.querySelectorAll('.expense-row-check:checked')).map(function(cb) { return parseInt(cb.dataset.id); });
        if (!ids.length) return;
        if (!confirm('Delete ' + ids.length + ' expense(s)? This cannot be undone.')) return;
        var failed = 0;
        for (var id of ids) {
            try {
                var r = await fetch('/crm/api/expenses.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'delete', csrf_token: CSRF, id: id }),
                });
                var d = await r.json();
                if (!d.success) failed++;
            } catch(e) { failed++; }
        }
        if (failed) alert(failed + ' expense(s) could not be deleted.');
        var selAll = document.getElementById('selectAllExpenses');
        if (selAll) selAll.checked = false;
        loadExpenses(1);
        loadStats();
    };

    // ── Bank line check popup: is this receipt linked, and does it agree with the line? ──
    window.openBankLinkPopup = function(evt, expenseId) {
        evt.stopPropagation();
        var e = (window.__expBank || {})[expenseId];
        var old = document.getElementById('bankLinkPopup');
        if (old) old.remove();
        if (!e || !e.bank_line) return;
        var b = e.bank_line;
        var diff = Math.round((parseFloat(e.total) - parseFloat(b.amount)) * 100) / 100;
        var verdict = diff === 0
            ? '<span class="it-bank it-bank--linked">Amounts match</span>'
            : '<span class="it-bank it-bank--missing" style="white-space:normal">Receipt differs from the line by $' + Math.abs(diff).toFixed(2) + '</span>';
        var thumb = e.receipt_path && e.receipt_kind === 'image'
            ? '<img src="' + esc(e.receipt_thumb || e.receipt_path) + '" alt="Receipt" style="width:64px;height:64px;object-fit:cover;border-radius:4px;cursor:pointer" onclick="openLightbox(\'' + esc(e.receipt_path) + '\')">'
            : '';
        var pop = document.createElement('div');
        pop.id = 'bankLinkPopup';
        pop.style.cssText = 'position:absolute;z-index:1080;width:300px;background:#fff;border:1px solid var(--mw-light);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.18);padding:12px;font-size:.85rem';
        pop.innerHTML = '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px"><strong>Bank line' + (b.extra ? ' (one of several receipts)' : '') + '</strong>'
            + '<a href="#" onclick="document.getElementById(\'bankLinkPopup\').remove();return false;" style="color:#888;text-decoration:none">&times;</a></div>'
            + '<div style="display:flex;gap:10px"><div style="flex:1;min-width:0">'
            + '<div>' + esc(b.date) + ' &middot; <strong>$' + esc(b.amount) + '</strong></div>'
            + '<div style="color:#666;word-break:break-word">' + esc(b.description) + '</div>'
            + '<div style="margin-top:6px">Receipt: ' + esc(e.vendor_name || e.vendor_name_raw || '—') + ' &middot; $' + parseFloat(e.total).toFixed(2) + '</div>'
            + '<div style="margin-top:4px">' + verdict + '</div></div>' + thumb + '</div>';
        document.body.appendChild(pop);
        var rect = evt.currentTarget.getBoundingClientRect();
        pop.style.top = (rect.bottom + window.scrollY + 6) + 'px';
        pop.style.left = Math.max(8, Math.min(rect.left + window.scrollX - 140, window.innerWidth - 316)) + 'px';
    };
    document.addEventListener('click', function(ev) {
        var pop = document.getElementById('bankLinkPopup');
        if (pop && !pop.contains(ev.target)) pop.remove();
    });

    // ── Inline Job Assign Popover ────────────────────────────────
    window.openJobPopover = function(evt, expenseId, currentJobId) {
        evt.stopPropagation();
        var pop = document.getElementById('jobAssignPopover');
        var unlinkBtn = document.getElementById('jobPopoverUnlinkBtn');
        var title = document.getElementById('jobPopoverTitle');
        var searchEl = document.getElementById('jobPopoverSearch');
        var selectedEl = document.getElementById('jobPopoverSelected');
        var badgeEl = document.getElementById('jobPopoverSelectedBadge');
        var hiddenEl = document.getElementById('jobPopoverInput');

        document.getElementById('jobPopoverExpenseId').value = expenseId;

        // Reset search state
        searchEl.value = '';
        document.getElementById('jobPopoverDropdown').style.display = 'none';

        if (currentJobId) {
            title.textContent = 'Reassign Job';
            hiddenEl.value = currentJobId;
            badgeEl.textContent = 'Job #' + currentJobId + ' linked';
            selectedEl.style.display = '';
            unlinkBtn.style.display = '';
        } else {
            title.textContent = 'Assign to Job Plan';
            hiddenEl.value = '';
            selectedEl.style.display = 'none';
            unlinkBtn.style.display = 'none';
        }
        if (window.feather) feather.replace();

        // Position below the clicked element
        var rect = evt.target.getBoundingClientRect();
        pop.style.top = (rect.bottom + window.scrollY + 4) + 'px';
        pop.style.left = Math.min(rect.left, window.innerWidth - 280) + 'px';
        pop.style.display = 'block';
        searchEl.focus();

        // Wire up search for this popover session
        setupJobPopoverSearch();
    };

    var _popoverSearchDebounce;
    function setupJobPopoverSearch() {
        var searchEl  = document.getElementById('jobPopoverSearch');
        var dropdown  = document.getElementById('jobPopoverDropdown');
        var hiddenEl  = document.getElementById('jobPopoverInput');
        var selectedEl = document.getElementById('jobPopoverSelected');
        var badgeEl   = document.getElementById('jobPopoverSelectedBadge');
        // Remove old listener by replacing the element clone
        var newSearch = searchEl.cloneNode(true);
        searchEl.parentNode.replaceChild(newSearch, searchEl);
        searchEl = newSearch;

        searchEl.addEventListener('input', function() {
            clearTimeout(_popoverSearchDebounce);
            var q = this.value.trim();
            if (q.length < 2) { dropdown.style.display = 'none'; return; }
            _popoverSearchDebounce = setTimeout(async function() {
                try {
                    var r = await fetch('/crm/api/expenses.php?action=search_jobs&q=' + encodeURIComponent(q));
                    var d = await r.json();
                    if (d.success && d.jobs.length) {
                        dropdown.innerHTML = d.jobs.map(function(j) {
                            var label = esc(j.plan_number || ('#' + j.id));
                            var sub   = [j.service_type, j.contact_name, j.address].filter(Boolean).map(esc).join(' · ');
                            var chipText = [j.property_name || j.contact_name || j.address || '', j.service_type].filter(Boolean).join(' \u2014 ');
                            return '<div class="mw-jpop-item" data-jid="' + j.id + '" data-jlabel="' + label + '" style="padding:6px 10px;cursor:pointer;border-bottom:1px solid #f0f0f0;">' +
                                '<strong>' + label + '</strong>' +
                                (j.status === 'active' ? ' <span style="color:#2d8659;font-size:.7rem;">(active)</span>' : '') +
                                (sub ? '<br><small style="color:#888;">' + esc(sub) + '</small>' : '') +
                                '</div>';
                        }).join('');
                        dropdown.querySelectorAll('.mw-jpop-item').forEach(function(item) {
                            item.addEventListener('mousedown', function(e) {
                                e.preventDefault();
                                hiddenEl.value = this.dataset.jid;
                                badgeEl.textContent = this.dataset.jlabel + ' selected';
                                selectedEl.style.display = '';
                                searchEl.value = '';
                                dropdown.style.display = 'none';
                            });
                            item.addEventListener('mouseover', function() { this.style.background = '#f8f9fa'; });
                            item.addEventListener('mouseout',  function() { this.style.background = ''; });
                        });
                        dropdown.style.display = 'block';
                    } else {
                        dropdown.innerHTML = '<div style="padding:6px 10px;color:#888;font-size:.8rem;">No matching jobs</div>';
                        dropdown.style.display = 'block';
                    }
                } catch(e) { dropdown.style.display = 'none'; }
            }, 300);
        });
    }

    window.unlinkJobPopover = async function() {
        var expId = parseInt(document.getElementById('jobPopoverExpenseId').value);
        if (!expId) return;
        if (!confirm('Remove the job link from this expense?')) return;
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'reassign_job', csrf_token: CSRF, id: expId, job_id: null }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            closeJobPopover();
            loadExpenses(currentPage);
        } catch(e) { alert('Could not unlink: ' + e.message); }
    };

    window.closeJobPopover = function() {
        document.getElementById('jobAssignPopover').style.display = 'none';
    };

    window.saveJobPopover = async function() {
        var expId = parseInt(document.getElementById('jobPopoverExpenseId').value);
        var jobVal = document.getElementById('jobPopoverInput').value.trim();
        var jobId = jobVal ? parseInt(jobVal) : null;
        if (!expId) return;
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'reassign_job', csrf_token: CSRF, id: expId, job_id: jobId }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            closeJobPopover();
            loadExpenses(currentPage);
        } catch(e) { alert('Could not save: ' + e.message); }
    };

    // Close popover when clicking outside
    document.addEventListener('click', function(e) {
        var pop = document.getElementById('jobAssignPopover');
        if (pop && pop.style.display !== 'none' && !pop.contains(e.target)) {
            closeJobPopover();
        }
    });

    // ── Edit Expense (modal) ─────────────────────────────────────
    window.editExpense = async function(id) {
        try {
            var r = await fetch('/crm/api/expenses.php?action=get&id=' + id);
            var d = await r.json();
            if (!d.success) throw new Error(d.error);

            var e = d.expense;
            document.getElementById('expenseModalTitle').textContent = 'Edit Expense';
            document.getElementById('expenseId').value = e.id;
            document.getElementById('expReceiptMediaId').value = e.receipt_media_id || '';
            document.getElementById('expDate').value = e.expense_date;
            document.getElementById('expDate').dispatchEvent(new Event('input', { bubbles: true }));
            document.getElementById('expDate').dispatchEvent(new Event('change', { bubbles: true }));
            document.getElementById('expVendorSearch').value = e.vendor_name || e.vendor_name_raw || '';
            document.getElementById('expVendorId').value = e.vendor_id || '';
            document.getElementById('expPayment').value = e.payment_method || '';
            document.getElementById('expAmount').value = e.amount;
            document.getElementById('expGst').value = e.gst_amount;
            document.getElementById('expTotal').value = e.total;
            window.mwExpSavedTotal = parseFloat(e.total) || 0;   // Attach is judged on the SAVED total (the server's rule)
            document.getElementById('expAcctCategory').value = e.accounting_category || '';
            document.getElementById('expGbpCategory').value = e.gbp_category || '';
            // Job link — populate the search field display and hidden ID
            // The chip says WHICH place and WHAT kind of plan ("Oakridge Gardens, maintenance"); the plan number is only the tooltip (Tim, 2026-12-02).
            var jobWho  = e.job_property_name || e.job_contact_name || e.job_address || '';
            var jobText = [jobWho, e.job_service_type].filter(Boolean).join(' \u2014 ');
            setJobLink(e.job_id || null, e.job_plan_number || (e.job_id ? '#' + e.job_id : null), null, null, jobText || null);
            document.getElementById('expApproved').checked = (e.status === 'approved' || e.status === 'forwarded');
            document.getElementById('expStatusText').textContent =
                e.status === 'approved' ? 'Approved' :
                e.status === 'forwarded' ? 'Sent' :
                e.status === 'rejected' ? 'Rejected' :
                e.status === 'pending_approval' ? 'Pending Approval' : 'Draft';
            window._currentExpenseStatus = e.status;
            var approveBtn = document.getElementById('expApproveBtn');
            var rejectBtn = document.getElementById('expRejectBtn');
            var sendBtn = document.getElementById('expSendBtn');
            var canAct = e.status !== 'approved' && e.status !== 'rejected' && e.status !== 'forwarded';
            if (approveBtn) approveBtn.style.display = canAct ? '' : 'none';
            if (rejectBtn) rejectBtn.style.display = canAct ? '' : 'none';
            var fileBtn = document.getElementById('expFileBookedBtn');   // only a receipt dated in a closed period (the server says so: in_closed_period)
            if (fileBtn) fileBtn.style.display = (canAct && e.in_closed_period) ? '' : 'none';
            if (sendBtn) sendBtn.style.display = (e.status === 'approved') ? '' : 'none';
            var personalGrp = document.getElementById('expPersonalGroup');
            if (personalGrp) personalGrp.style.display = (e.status === 'rejected' || e.status === 'forwarded' || e.forwarded_to_accounting) ? 'none' : '';
            if (personalGrp && typeof window.mwPersonalRender === 'function') window.mwPersonalRender();
            // Once forwarded to accounting the header is read-only server-side — say so up
            // front instead of letting Save fail with an error toast.
            var isLocked = (e.status === 'forwarded' || !!e.forwarded_to_accounting);
            var saveBtn = document.getElementById('expSaveBtn');
            if (saveBtn) {
                saveBtn.disabled = isLocked;
                saveBtn.title = isLocked ? 'Sent to accounting — header fields are locked' : '';
            }
            var lockNote = document.getElementById('expLockedNote');
            if (lockNote) lockNote.style.display = isLocked ? '' : 'none';
            document.getElementById('expDescription').value = e.description || '';
            document.getElementById('expNotes').value = e.notes || '';

            // PST / Recycling Tax
            var pstEl = document.getElementById('expPst');
            if (pstEl) pstEl.value = e.pst_amount || '0';
            var rtEl = document.getElementById('expRecyclingTax');
            if (rtEl) rtEl.value = e.recycling_tax || '0';

            // Fuel/mileage fields
            toggleFuelSection('exp', e.accounting_category || '');
            var setVal = function(id, val) { var el = document.getElementById(id); if (el) el.value = val || ''; };
            setVal('expOdometerStart', e.odometer_start);
            setVal('expOdometerEnd', e.odometer_end);
            setVal('expFuelLitres', e.fuel_litres);
            setVal('expFuelPrice', e.fuel_price_per_litre);
            calcFuelEconomy();

            // Receipt image — also show/hide Rescan button
            var receiptCol = document.getElementById('expReceiptCol');
            var formCol = document.getElementById('expFormCol');
            var rescanBtn = document.getElementById('expRescanBtn');
            if (e.receipt_path) {
                var isEmail = /html/i.test(e.receipt_mime_type || '');
                var rFrame = document.getElementById('expReceiptFrame');
                document.getElementById('expReceiptImg').closest('.mw-modal-receipt-preview').hidden = isEmail;
                if (rFrame) { rFrame.hidden = !isEmail; rFrame.src = isEmail ? e.receipt_path : 'about:blank'; }
                if (!isEmail) document.getElementById('expReceiptImg').src = e.receipt_path;
                receiptCol.style.display = 'block';
                formCol.className = 'col-lg-7';
                if (rescanBtn) rescanBtn.style.display = '';
            } else {
                receiptCol.style.display = 'none';
                formCol.className = 'col-12';
                if (rescanBtn) rescanBtn.style.display = 'none';
            }

            // Line items — show when receipt exists or items are present
            var lineItems = e.line_items || e.parsed_line_items || [];
            var isStored = e.line_items_stored || false;
            var liSection = document.getElementById('expLineItemsSection');
            var countEl = document.getElementById('expLineItemsCount');
            var tableEl = document.getElementById('expLineItemsTable');
            if (countEl) countEl.textContent = lineItems.length || '0';
            if (tableEl) tableEl.innerHTML = renderLineItemsTable(lineItems, isStored);
            if (liSection) liSection.style.display = (e.receipt_path || lineItems.length > 0) ? 'block' : 'none';
            // Cancel any in-progress add row
            cancelAddLineItem();
            // Split by line — Penny's per-line job / category / stock, or the split saved.
            loadExpenseSplit(e.id, e.status === 'forwarded' || !!e.forwarded_to_accounting);

            if (e.match_confidence > 0) {
                document.getElementById('matchConfidenceRow').style.display = 'block';
                document.getElementById('matchConfidenceBadge').textContent = e.match_confidence + '%';
            } else {
                document.getElementById('matchConfidenceRow').style.display = 'none';
            }

            // Anomaly detection display
            var anomalySection = document.getElementById('expAnomalySection');
            var anomalyContent = document.getElementById('expAnomalyContent');
            if (anomalySection && e.anomaly_score > 0) {
                var score = parseInt(e.anomaly_score);
                var flags = (e.anomaly_flags || '').split(',').filter(Boolean);
                var scoreClass = score > 30 ? 'danger' : score > 15 ? 'warning' : 'info';
                var html = '<div class="d-flex align-items-center mb-2">' +
                    '<span class="badge bg-' + scoreClass + ' me-2">Risk Score: ' + score + '</span>' +
                    '</div>';
                if (flags.length) {
                    html += '<div class="mw-anomaly-flags">' + flags.map(function(f) {
                        return '<span class="badge bg-light text-dark border me-1 mb-1">' + esc(f.trim()) + '</span>';
                    }).join('') + '</div>';
                }
                anomalyContent.innerHTML = html;
                anomalySection.style.display = 'block';
            } else if (anomalySection) {
                anomalySection.style.display = 'none';
            }

            // Penny's read — her pending suggestion where it differs, with Use hers / Keep mine
            // (/crm/js/penny-read.js, loaded on first use; PennyReadService).
            loadPennyRead(e.id);
            // Otto — the supplier stop on the crew's GPS and his job pick (office only; supplier-stop.js).
            loadSupplierStop(e.id);

            renderExpenseMatchArea(e);

            if (window.feather) feather.replace();
            $('#expenseModal').modal('show');
        } catch(e) { alert('Error: ' + e.message); }
    };

    // ── Matched Transaction (bank ↔ expense manual reconciliation) ────────────
    // The automatic matcher only runs once, at bank-statement import time, and
    // only considers approved/forwarded expenses — anything it misses (receipt
    // still draft at import time, amount/date drift) stays unmatched forever
    // with no rescan. This lets a user close that gap by hand.
    function renderExpenseMatchArea(e) {
        var area = document.getElementById('expMatchArea');
        if (!area) return;
        var m = e.matched_transaction;
        if (m) {
            area.innerHTML =
                '<div class="mw-match-item">' +
                    '<div class="mw-match-info">' +
                        '<div class="mw-match-desc">' + esc(m.description || 'Bank transaction') + '</div>' +
                        '<div class="mw-match-meta">' + esc(m.date) + ' &middot; $' + parseFloat(m.amount).toFixed(2) +
                            (m.bank_account ? ' &middot; ' + esc(m.bank_account) : '') + '</div>' +
                    '</div>' +
                    '<div class="mw-match-apply">' +
                        '<button type="button" class="mw-match-dismiss" onclick="mwDetachExpenseMatch(' + m.transaction_id + ', ' + e.id + ')">Detach</button>' +
                    '</div>' +
                '</div>';
        } else {
            area.innerHTML =
                '<div class="text-muted small mb-2">No bank transaction linked yet.</div>' +
                '<button type="button" class="btn btn-sm btn-outline-primary" onclick="mwFindExpenseMatch(' + e.id + ')">' +
                    '<i data-feather="search"></i> Find Match</button>';
            // Look for it straight away when the receipt is opened (Tim, 2026-10-19) — once per opening, after the
            // form has its amount and date; it only lists candidates, attaching is still a click.
            window.__mwAutoMatched = window.__mwAutoMatched || {};
            if (!window.__mwAutoMatched[e.id] || Date.now() - window.__mwAutoMatched[e.id] > 5000) {   // each opening, never a loop
                window.__mwAutoMatched[e.id] = Date.now();
                setTimeout(function () { if (document.getElementById('expMatchArea')) window.mwFindExpenseMatch(e.id); }, 150);
            }
        }
        if (window.feather) feather.replace();
    }

    window.mwFindExpenseMatch = async function(expenseId) {
        var area = document.getElementById('expMatchArea');
        if (!area) return;
        area.innerHTML = '<div class="text-muted small"><span class="spinner-border spinner-border-sm"></span> Searching&hellip;</div>';
        try {
            var fTot = (document.getElementById('expTotal') || {}).value || '';
            var fDate = (document.getElementById('expDate') || {}).value || '';
            var r = await fetch('/crm/api/accounting-reconciliation.php?action=expense_candidates&expense_id=' + expenseId
                + '&total=' + encodeURIComponent(fTot) + '&date=' + encodeURIComponent(fDate));
            var d = await r.json();
            if (!d.ok) throw new Error(d.error || 'Search failed');
            if (!d.candidates.length) {
                area.innerHTML = '<div class="text-muted small mb-2">No matching transactions found.</div>' +
                    '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="mwFindExpenseMatch(' + expenseId + ')">' +
                        '<i data-feather="refresh-cw"></i> Retry</button>';
                if (window.feather) feather.replace();
                return;
            }
            area.innerHTML = d.candidates.map(function(c) {
                var confClass = c.confidence >= 70 ? 'high' : (c.confidence >= 45 ? 'med' : 'low');
                var reasonsHtml = (c.reasons || []).map(function(rz) {
                    return '<span class="mw-match-reason">' + esc(rz) + '</span>';
                }).join('');
                return '<div class="mw-match-item">' +
                    '<span class="mw-conf-badge mw-conf-' + confClass + '">' + c.confidence + '%</span>' +
                    '<div class="mw-match-info">' +
                        '<div class="mw-match-desc">' + esc(c.description || 'Bank transaction') + '</div>' +
                        '<div class="mw-match-meta">' + esc(c.date) + ' &middot; $' + c.amount.toFixed(2) +
                            (c.bank_account ? ' &middot; ' + esc(c.bank_account) : '') + reasonsHtml +
                        '</div>' +
                    '</div>' +
                    '<div class="mw-match-apply">' +
                        // Same vendor at another amount / date: the receipt was misread — fill the form from the bank
                        // line (check the paper, then Save); Attach only once the totals agree (2026-10-15).
                        (function () {
                            var agree = function (t) { return Math.abs(c.amount - t) <= Math.max(0.5, t * 0.02) + 0.001; };
                            var saved = window.mwExpSavedTotal || 0, form = parseFloat(fTot) || 0;
                            if (agree(saved)) return '<button type="button" class="mw-action-btn mw-action-btn-paid" onclick="mwAttachExpenseMatch(' + c.transaction_id + ', ' + expenseId + ')">Attach</button>';
                            if (agree(form)) return '<button type="button" class="mw-action-btn" disabled title="Save the new total first">Save, then attach</button>';
                            // A meal charged more than its receipt by a plausible tip: fill amount + total + a note (the tax is left as printed).
                            if (c.vendor_only && c.tip) return '<button type="button" class="mw-action-btn" onclick="mwUseBankLine(' + c.amount.toFixed(2) + ', \'' + esc(c.date) + '\', ' + c.tip.tip.toFixed(2) + ', ' + c.tip.amount.toFixed(2) + ')">Use $' + c.amount.toFixed(2) + ' with tip</button>';
                            return c.vendor_only ? '<button type="button" class="mw-action-btn" onclick="mwUseBankLine(' + c.amount.toFixed(2) + ', \'' + esc(c.date) + '\')">Use $' + c.amount.toFixed(2) + '</button>'
                                                 : '<button type="button" class="mw-action-btn" disabled title="The amounts differ">Totals differ</button>';
                        })() +
                    '</div>' +
                '</div>';
            }).join('') +
            '<button type="button" class="mw-match-dismiss mt-2" onclick="editExpense(' + expenseId + ')">Close</button>';
            if (window.feather) feather.replace();
        } catch (err) {
            area.innerHTML = '<div class="text-danger small">Error: ' + esc(err.message) + '</div>';
        }
    };

    /** Put a same-vendor bank line's amount and date in the form (nothing saved): check the paper, then Save, then Attach. */
    window.mwUseBankLine = function(amount, date, tip, preTax) {
        var t = document.getElementById('expTotal'), d = document.getElementById('expDate');
        // With a tip: the pre-tax amount takes it (a tip carries no GST or PST) and the notes say so.
        if (tip && preTax) {
            var a = document.getElementById('expAmount'), n = document.getElementById('expNotes');
            if (a) { a.value = Number(preTax).toFixed(2); a.dispatchEvent(new Event('input', { bubbles: true })); a.dispatchEvent(new Event('change', { bubbles: true })); }
            if (n && n.value.indexOf('Tip $') === -1) n.value = (n.value ? n.value + ' · ' : '') + 'Tip $' + Number(tip).toFixed(2) + ' (bank charge $' + Number(amount).toFixed(2) + ')';
        }
        if (t) { t.value = amount; t.dispatchEvent(new Event('input', { bubbles: true })); t.dispatchEvent(new Event('change', { bubbles: true })); }
        if (d && date) { d.value = date; d.dispatchEvent(new Event('input', { bubbles: true })); d.dispatchEvent(new Event('change', { bubbles: true })); }
        if (window.mwToast) mwToast(tip && preTax
            ? 'Added a $' + Number(tip).toFixed(2) + ' tip: pre-tax $' + Number(preTax).toFixed(2) + ', total $' + amount + ' (tax unchanged). Check the receipt, then Save Expense and Attach.'
            : 'Total set to $' + amount + ' and date to ' + date + ' from the bank — check the receipt, then Save Expense and Attach.');
    };

    window.mwAttachExpenseMatch = async function(transactionId, expenseId) {
        try {
            var r = await fetch('/crm/api/accounting-reconciliation.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'attach_expense', csrf_token: CSRF, transaction_id: transactionId, expense_id: expenseId }),
            });
            var d = await r.json();
            if (!d.ok) throw new Error(d.error || 'Attach failed');
            await editExpense(expenseId);
        } catch (err) {
            alert('Attach error: ' + err.message);
        }
    };

    window.mwDetachExpenseMatch = async function(transactionId, expenseId) {
        if (!confirm('Detach this bank transaction from the receipt?')) return;
        try {
            var r = await fetch('/crm/api/accounting-reconciliation.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'detach_expense', csrf_token: CSRF, transaction_id: transactionId }),
            });
            var d = await r.json();
            if (!d.ok) throw new Error(d.error || 'Detach failed');
            await editExpense(expenseId);
        } catch (err) {
            alert('Detach error: ' + err.message);
        }
    };

    /** Split by line in the edit modal (shared MwExpenseSplit — the same as Penny's card). */
    window._expSplitState = null;
    async function loadExpenseSplit(expenseId, locked) {
        var panel = document.getElementById('expSplitPanel');
        window._expSplitState = null;
        if (!panel) return;
        panel.innerHTML = '';
        if (!window.MwExpenseSplit) return;
        try {
            var r = await fetch('/crm/api/expenses.php?action=split&id=' + encodeURIComponent(expenseId), { cache: 'no-store' });
            var d = await r.json();
            if (!d || !d.success || !d.ready || String(document.getElementById('expenseId').value) !== String(expenseId)) return;
            var cats = Array.prototype.map.call(document.getElementById('expAcctCategory').options, function (o) { return o.value; })
                .filter(function (v) { return v; });
            window._expSplitState = window.MwExpenseSplit.render(panel, d, { categories: cats, autoOn: false, locked: locked });
        } catch (err) { /* the split is a bonus — the form works without it */ }
    }

    window.saveExpense = async function(opts) {
        var id = document.getElementById('expenseId').value;
        function buildData() {
            var d = {
                action: id ? 'update' : 'create',
                csrf_token: CSRF,
                expense_date: document.getElementById('expDate').value,
                vendor_id: document.getElementById('expVendorId').value || null,
                vendor_name_raw: document.getElementById('expVendorSearch').value,
                receipt_media_id: document.getElementById('expReceiptMediaId').value || null,
                payment_method: document.getElementById('expPayment').value,
                amount: document.getElementById('expAmount').value,
                gst_amount: document.getElementById('expGst').value,
                pst_amount: document.getElementById('expPst')?.value || '0',
                recycling_tax: document.getElementById('expRecyclingTax')?.value || '0',
                total: document.getElementById('expTotal').value,
                accounting_category: document.getElementById('expAcctCategory').value,
                gbp_category: document.getElementById('expGbpCategory').value,
                job_id: document.getElementById('expJobId').value || null,
                description: document.getElementById('expDescription').value,
                notes: document.getElementById('expNotes').value,
                odometer_start: document.getElementById('expOdometerStart')?.value || null,
                odometer_end: document.getElementById('expOdometerEnd')?.value || null,
                fuel_litres: document.getElementById('expFuelLitres')?.value || null,
                fuel_price_per_litre: document.getElementById('expFuelPrice')?.value || null,
            };
            if (id) d.id = parseInt(id);
            // Split by line: sent when on, or to end a saved split (the expense gate skips no-ops).
            var sv = id && window.MwExpenseSplit ? window.MwExpenseSplit.value(window._expSplitState) : null;
            if (sv) d.split = sv;
            return d;
        }

        try {
            await withCSRFRetry(async function() {
                var r = await fetch('/crm/api/expenses.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(buildData()),
                });
                var d = await r.json();
                if (!d.success) throw new Error(d.error);
                if (d.warning) alert(d.warning);
            });
            if (!(opts && opts.keepOpen)) {
                $('#expenseModal').modal('hide');
                loadExpenses(currentPage);
                loadStats();
            }
            return true;
        } catch(e) { alert('Error: ' + e.message); return false; }
    };

    // "Already booked — file it": save what is on screen (so the corrections teach), then keep the receipt and book nothing.
    window.fileBookedFromModal = async function() {
        var id = document.getElementById('expenseId').value;
        if (!id) return;
        if (!confirm('This purchase is already in your filed books. Keep the receipt and photo, teach Penny from what is on screen, and book nothing?')) return;
        if (!(await window.saveExpense({ keepOpen: true }))) return;
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'file_booked', csrf_token: CSRF, id: parseInt(id) }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            $('#expenseModal').modal('hide');
            loadApprovals();
            loadExpenses(currentPage);
            loadStats();
        } catch (e) { alert('Error: ' + e.message); }
    };

    /** Penny's read in the edit modal (shared with the iPhone receipt detail via PennyReadService). */
    function loadPennyRead(expenseId) {
        var el = document.getElementById('expPennyRead');
        if (!el) return;
        var go = function () {
            window.MwPennyRead.load(el, expenseId, {
                csrf: CSRF,
                onDone: function (res) {
                    if (typeof loadExpenses === 'function') loadExpenses(typeof currentPage !== 'undefined' ? currentPage : 1);
                    if (res && res.approved) { $('#expenseModal').modal('hide'); } else { window.editExpense(expenseId); }
                }
            });
        };
        if (window.MwPennyRead) return go();
        var sc = document.createElement('script');
        sc.src = '/crm/js/penny-read.js?v=20261013b';
        sc.onload = go;
        document.head.appendChild(sc);
    }

    /** Otto's supplier stop + job pick in the edit modal (SupplierJobSuggestService; shadow mode, one tap). */
    function loadSupplierStop(expenseId) {
        var el = document.getElementById('expSupplierStop');
        if (!el) return;
        var go = function () {
            window.MwSupplierStop.load(el, expenseId, {
                csrf: CSRF,
                onDone: function () {
                    if (typeof loadExpenses === 'function') loadExpenses(typeof currentPage !== 'undefined' ? currentPage : 1);
                    window.editExpense(expenseId);
                }
            });
        };
        if (window.MwSupplierStop) return go();
        var sc = document.createElement('script');
        sc.src = '/crm/js/supplier-stop.js?v=20261013a';
        sc.onload = go;
        document.head.appendChild(sc);
    }

    // ── Approve / Reject / Send from the edit modal ──────────────
    // These route through the same audited endpoints as the desktop Review Queue
    // (action:'approve'/'reject', not the generic action:'update') so self-approval
    // checks and approved_by/approved_at stamping always apply, on any viewport.
    window.approveExpenseFromModal = async function() {
        var id = document.getElementById('expenseId').value;
        if (!id) return;
        var ok = await window.approveExpense(parseInt(id));
        if (ok) $('#expenseModal').modal('hide');
    };

    // ── Personal (2026-10-19): the whole receipt on a shareholder's account, no GST claimed ──
    // The first shareholder (1300, Tim) is the main button; the others are in its menu. Marks it
    // through the gate (action:'mark_personal'), then Penny's approve window for an open receipt.
    var personalChoices = null;
    function personalLoadChoices() {
        if (personalChoices) return Promise.resolve(personalChoices);
        return fetch('/crm/api/expenses.php?action=personal_choices', { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) { personalChoices = (d && d.success && d.shareholders && d.shareholders.length) ? d.shareholders : [{ name: 'Shareholder', account: '1300' }]; return personalChoices; })
            .catch(function () { return [{ name: 'Shareholder', account: '1300' }]; });
    }
    function personalRender() {
        personalLoadChoices().then(function (list) {
            var main = document.getElementById('expPersonalBtn'), menu = document.getElementById('expPersonalMenu');
            if (!main || !menu) return;
            main.textContent = 'Personal (' + list[0].name + ')';
            menu.innerHTML = '';
            list.slice(1).forEach(function (c) {
                var b = document.createElement('button');
                b.type = 'button'; b.className = 'dropdown-item';
                b.textContent = 'Personal (' + c.name + ')';
                b.addEventListener('click', function () { window.markPersonalFromModal(c.account); });
                menu.appendChild(b);
            });
            var split = menu.previousElementSibling;
            if (split) split.style.display = list.length > 1 ? '' : 'none';
        });
    }
    window.mwPersonalRender = personalRender;   // called when a receipt's window is filled in
    window.markPersonalFromModal = async function (account) {
        var id = parseInt(document.getElementById('expenseId').value, 10);
        if (!id) return;
        var grp = document.getElementById('expPersonalGroup');
        if (grp && grp.getAttribute('data-busy') === '1') return;          // one mark at a time
        var parts = grp ? grp.querySelectorAll('button') : [];
        if (grp) grp.setAttribute('data-busy', '1');
        Array.prototype.forEach.call(parts, function (b) { b.disabled = true; });
        try {
            var d = await withCSRFRetry(async function () {
                var r = await fetch('/crm/api/expenses.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'mark_personal', csrf_token: CSRF, id: id, account: account || '' }),
                });
                var j = await r.json();
                if (!j.success) throw new Error(j.error || 'Not marked personal');
                return j;
            });
            var cat = document.getElementById('expAcctCategory');
            if (cat) cat.value = 'Personal';
            if (typeof mwToast === 'function') mwToast('Personal: charged to ' + d.shareholder.name + ' (' + d.shareholder.account + '), no GST claimed');
            // The window is closed either way: what it holds (an old split, unsaved fields) is no longer
            // the receipt, and a Save from it would put that back (review 2026-10-19).
            $('#expenseModal').modal('hide');
            var st = window._currentExpenseStatus;
            if (st !== 'approved' && st !== 'forwarded') await window.approveExpense(id);
            loadExpenses(currentPage);
        } catch (e) {
            alert('Error: ' + e.message);
        } finally {
            if (grp) grp.removeAttribute('data-busy');
            Array.prototype.forEach.call(parts, function (b) { b.disabled = false; });
        }
    };

    window.rejectExpenseFromModal = function() {
        var id = document.getElementById('expenseId').value;
        if (!id) return;
        $('#expenseModal').modal('hide');
        window.showRejectModal(parseInt(id));
    };

    window.sendExpenseFromModal = async function() {
        var id = document.getElementById('expenseId').value;
        if (!id) return;
        var btn = document.getElementById('expSendBtn');
        if (btn) btn.disabled = true;
        try {
            var r = await fetch('/crm/api/receipt-send.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf_token: CSRF, expense_id: parseInt(id) }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error || d.message || 'Send failed');
            $('#expenseModal').modal('hide');
            loadExpenses(currentPage);
            loadStats();
        } catch(e) {
            alert('Error: ' + e.message);
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    // ── Attach Receipt to existing expense ──────────────────────
    (function() {
        var input = document.getElementById('expReceiptUploadInput');
        if (!input) return;
        input.addEventListener('change', async function() {
            var file = this.files[0];
            if (!file) return;
            var btn = document.getElementById('expAttachReceiptBtn');
            var origHtml = btn ? btn.innerHTML : '';
            if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Uploading…'; }
            try {
                var fd = new FormData();
                fd.append('receipt_photo', file);
                fd.append('csrf_token', CSRF);
                var r = await fetch('/crm/api/receipt-intake.php', { method: 'POST', body: fd });
                var d = await r.json();
                if (!d.success) throw new Error(d.error || 'Upload failed');
                // Wire the new media_id into the modal
                document.getElementById('expReceiptMediaId').value = d.media_id;
                // Show the image preview
                var img = document.getElementById('expReceiptImg');
                var receiptCol = document.getElementById('expReceiptCol');
                var formCol = document.getElementById('expFormCol');
                var rescanBtn = document.getElementById('expRescanBtn');
                img.src = d.file_path;
                receiptCol.style.display = 'block';
                formCol.className = 'col-lg-7';
                if (rescanBtn) rescanBtn.style.display = '';
                if (window.feather) feather.replace();
                // The attached receipt is the source: its amounts replace the form's (Tim, 2026-10-15 — City of
                // Vancouver read $9.52, the receipt and bank say $10.00). Date and vendor only fill blanks.
                // Nothing is saved until Save; the toast says what changed.
                var p = d.parsed || {}, s = d.suggestions || {}, changed = [];
                var money = function (v) { var n = parseFloat(v); return isFinite(n) && n >= 0 ? n.toFixed(2) : null; };
                var total = money(p.total);
                if (total !== null) {
                    // Parts first, without the auto-sum (a part the reader missed would rewrite the receipt's total);
                    // a missing subtotal is the total less the taxes; the total goes in last.
                    var val = function (id) { var f = document.getElementById(id); return f ? (parseFloat(f.value) || 0) : 0; };
                    var gst = money(p.gst) !== null ? money(p.gst) : val('expGst').toFixed(2);
                    var pst = money(p.pst) !== null ? money(p.pst) : val('expPst').toFixed(2);
                    var sub = money(p.subtotal) !== null ? money(p.subtotal)
                            : Math.max(0, parseFloat(total) - parseFloat(gst) - parseFloat(pst) - val('expRecyclingTax')).toFixed(2);
                    [['expAmount', sub, 'subtotal'], ['expGst', gst, 'GST'], ['expPst', pst, 'PST'], ['expTotal', total, 'total']].forEach(function (m) {
                        var f = document.getElementById(m[0]);
                        if (!f || money(f.value) === m[1]) return;
                        if (m[2] === 'total') changed.unshift('total ' + (f.value ? '$' + (money(f.value) || f.value) + ' → ' : '') + '$' + m[1]);
                        f.value = m[1];
                        f.classList.add('mw-field-updated');
                    });
                }
                if (p.date) { var df = document.getElementById('expDate'); if (df && !df.value) { df.value = safeDate(p.date); df.dispatchEvent(new Event('input', { bubbles: true })); df.dispatchEvent(new Event('change', { bubbles: true })); } }
                if (s.vendor_name) { var vf = document.getElementById('expVendorSearch'); if (vf && !vf.value) { vf.value = s.vendor_name; var vi = document.getElementById('expVendorId'); if (vi) vi.value = s.vendor_id || ''; } }
                if (typeof window.mwToast === 'function') {
                    window.mwToast(changed.length ? 'From the receipt: ' + (changed[0].indexOf('total') === 0 ? changed[0] : 'amounts updated') + '. Check it, then Save.'
                                                  : (total !== null ? 'Receipt attached — its total matches.' : 'Receipt attached — its total could not be read; check the amounts.'),
                                   total !== null ? 'success' : 'warning', 6000);
                }
            } catch(e) { alert('Receipt upload failed: ' + e.message); }
            finally {
                if (btn) { btn.disabled = false; btn.innerHTML = origHtml; if (window.feather) feather.replace(); }
                input.value = ''; // reset so same file can be re-selected
            }
        });
    })();

    // ── Vendor Search Autocomplete ───────────────────────────────
    function setupVendorSearch(inputId, dropdownId, hiddenId, acctId, gbpId) {
        var input = document.getElementById(inputId);
        var dropdown = document.getElementById(dropdownId);
        if (!input || !dropdown) return;

        var debounce;
        input.addEventListener('input', function() {
            clearTimeout(debounce);
            document.getElementById(hiddenId).value = ''; // Clear vendor_id when user types freely
            var q = this.value.trim();
            if (q.length < 2) { dropdown.classList.remove('show'); return; }
            debounce = setTimeout(async function() {
                try {
                    var r = await fetch('/crm/api/vendors.php?action=search&q=' + encodeURIComponent(q));
                    var d = await r.json();
                    if (d.success && d.vendors.length) {
                        dropdown.innerHTML = d.vendors.map(function(v) {
                            return '<a class="dropdown-item" href="#" data-vid="' + v.id + '" data-vname="' + esc(v.name) + '" data-vacct="' + esc(v.default_accounting_category||'') + '" data-vgbp="' + esc(v.default_gbp_category||'') + '">' + esc(v.name) + '<br><small class="text-muted">' + esc(v.default_accounting_category||'') + '</small></a>';
                        }).join('');

                        // Attach click handlers
                        dropdown.querySelectorAll('.dropdown-item').forEach(function(item) {
                            item.addEventListener('click', function(e) {
                                e.preventDefault();
                                document.getElementById(hiddenId).value = this.dataset.vid;
                                document.getElementById(inputId).value = this.dataset.vname;
                                dropdown.classList.remove('show');
                                if (this.dataset.vacct && document.getElementById(acctId)) {
                                    document.getElementById(acctId).value = this.dataset.vacct;
                                }
                                if (this.dataset.vgbp && document.getElementById(gbpId)) {
                                    document.getElementById(gbpId).value = this.dataset.vgbp;
                                }
                            });
                        });

                        dropdown.classList.add('show');
                    } else {
                        dropdown.classList.remove('show');
                    }
                } catch(e) { dropdown.classList.remove('show'); }
            }, 300);
        });

        document.addEventListener('click', function(e) {
            if (!input.contains(e.target) && !dropdown.contains(e.target)) {
                dropdown.classList.remove('show');
            }
        });
    }

    // ── Job Search Autocomplete ──────────────────────────────────
    function setupJobSearch() {
        var input    = document.getElementById('expJobSearch');
        var dropdown = document.getElementById('jobSearchDropdown');
        if (!input || !dropdown) return;

        var debounce;
        input.addEventListener('input', function() {
            clearTimeout(debounce);
            var q = this.value.trim();
            if (q.length < 2) { dropdown.classList.remove('show'); return; }
            debounce = setTimeout(async function() {
                try {
                    var r = await fetch('/crm/api/expenses.php?action=search_jobs&q=' + encodeURIComponent(q));
                    var d = await r.json();
                    if (d.success && d.jobs.length) {
                        dropdown.innerHTML = d.jobs.map(function(j) {
                            var label = esc(j.plan_number || '#' + j.id);
                            var sub   = [j.service_type, j.contact_name, j.address].filter(Boolean).map(esc).join(' · ');
                            var statusBadge = j.status === 'active'
                                ? '<span class="badge bg-success ms-1" style="font-size:.65rem;">active</span>'
                                : '<span class="badge bg-secondary ms-1" style="font-size:.65rem;">' + esc(j.status) + '</span>';
                            return '<a class="dropdown-item py-1" href="#" data-jid="' + j.id + '" data-jlabel="' + label + '" data-jsub="' + esc(sub) + '" data-jchip="' + esc(chipText) + '">' +
                                '<strong>' + label + '</strong>' + statusBadge +
                                (sub ? '<br><small class="text-muted">' + esc(sub) + '</small>' : '') +
                                '</a>';
                        }).join('');
                        dropdown.querySelectorAll('.dropdown-item').forEach(function(item) {
                            item.addEventListener('click', function(e) {
                                e.preventDefault();
                                setJobLink(this.dataset.jid, this.dataset.jlabel, null, this.dataset.jsub, this.dataset.jchip);
                                dropdown.classList.remove('show');
                            });
                        });
                        dropdown.classList.add('show');
                    } else {
                        dropdown.innerHTML = '<span class="dropdown-item-text text-muted py-1">No matching jobs found</span>';
                        dropdown.classList.add('show');
                    }
                } catch(e) { dropdown.classList.remove('show'); }
            }, 300);
        });

        document.addEventListener('click', function(e) {
            if (!input.contains(e.target) && !dropdown.contains(e.target)) {
                dropdown.classList.remove('show');
            }
        });
    }

    // Sets the job link state in the edit modal
    window.setJobLink = function(jobId, planNumber, serviceType, sub, chipText) {
        var hiddenId = document.getElementById('expJobId');
        var searchEl = document.getElementById('expJobSearch');
        var linkedEl = document.getElementById('expJobLinked');
        var badgeEl  = document.getElementById('expJobLinkedBadge');
        if (!hiddenId || !searchEl) return;

        if (jobId) {
            hiddenId.value = jobId;
            searchEl.value = '';
            var label = planNumber || ('#' + jobId);
            var full = sub ? (label + ' \u2014 ' + sub) : label;
            badgeEl.textContent = chipText || full;   // place and plan type; the plan number and the rest stay in the tooltip
            badgeEl.title = full;
            linkedEl.style.display = '';
            searchEl.placeholder = 'Search to change…';
        } else {
            hiddenId.value = '';
            searchEl.value = '';
            linkedEl.style.display = 'none';
            searchEl.placeholder = 'Search by #, service, or address…';
        }
        // Load margin if a job is linked
        var marginSection = document.getElementById('expMarginSection');
        if (marginSection) marginSection.style.display = 'none';
        if (jobId) loadJobMargin(jobId);
    };

    window.clearJobLink = function() {
        setJobLink(null, null, null, null);
    };

    // ── Vendors Tab ──────────────────────────────────────────────
    async function loadVendors() {
        try {
            var r = await fetch('/crm/api/vendors.php?action=list');
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            renderVendors(d.vendors);
        } catch(e) {
            document.getElementById('vendorsTableBody').innerHTML =
                '<tr><td colspan="7" class="text-center text-danger">' + e.message + '</td></tr>';
        }
    }

    function renderVendors(vendors) {
        var tbody = document.getElementById('vendorsTableBody');
        if (!vendors.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No vendors yet</td></tr>';
            return;
        }

        tbody.innerHTML = vendors.map(function(v) {
            var editBtn = CAN_EDIT
                ? '<button class="btn btn-sm btn-outline-primary" onclick="editVendor(' + v.id + ')" title="Edit"><i data-feather="edit-2" style="width:14px;height:14px;"></i></button>'
                : '';
            var deleteBtn = CAN_EDIT
                ? ' <button class="btn btn-sm btn-outline-danger" onclick="deleteVendor(' + v.id + ', \'' + esc(v.name).replace(/'/g, "\\'") + '\')" title="Delete"><i data-feather="trash-2" style="width:14px;height:14px;"></i></button>'
                : '';

            var productBadge = (v.product_count > 0)
                ? '<span class="badge bg-success">' + v.product_count + '</span>'
                : '<span class="text-muted">—</span>';

            var categoryLabel = esc(v.default_accounting_category || '—');
            var gstBadge = (v.gst_exempt && v.gst_exempt !== '0')
                ? ' <span class="badge bg-warning text-dark" style="font-size:0.65rem;">GST-free</span>'
                : '';

            return '<tr>' +
                '<td><a href="javascript:void(0)" class="mw-vendor-name-link" onclick="event.stopPropagation(); openVendorDetail(' + v.id + ')">' + esc(v.name) + '</a>' + gstBadge + '</td>' +
                '<td><small class="text-muted">' + esc(v.aliases || '—') + '</small></td>' +
                '<td>' + categoryLabel + '</td>' +
                '<td class="text-center">' + productBadge + '</td>' +
                '<td>$' + parseFloat(v.total_spent || 0).toFixed(2) + '</td>' +
                '<td class="text-nowrap">' + editBtn + deleteBtn + '</td>' +
            '</tr>';
        }).join('');

        if (window.feather) feather.replace();
    }

    window.showVendorModal = function(data) {
        document.getElementById('vendorModalTitle').textContent = data ? 'Edit Vendor' : 'Add Vendor';
        document.getElementById('vendorId').value = data?.id || '';
        document.getElementById('vendorName').value = data?.name || '';
        document.getElementById('vendorAliases').value = data?.aliases || '';
        document.getElementById('vendorAcctCategory').value = data?.default_accounting_category || '';
        document.getElementById('vendorGbpCategory').value = data?.default_gbp_category || '';
        document.getElementById('vendorPhone').value = data?.phone || '';
        document.getElementById('vendorWebsite').value = data?.website || '';
        document.getElementById('vendorGstNumber').value = data?.gst_number || '';
        document.getElementById('vendorNotes').value = data?.notes || '';
        document.getElementById('vendorGstExempt').checked = !!(data?.gst_exempt && data.gst_exempt != '0');
        document.getElementById('vendorPstExempt').checked = !!(data?.pst_exempt && data.pst_exempt != '0');
        // Populate address from preferred location (or first location)
        var locs = data?.locations || [];
        var preferred = locs.find(function(l) { return l.is_preferred == 1; }) || locs[0] || null;
        document.getElementById('vendorLocId').value = preferred?.id || '';
        document.getElementById('vendorAddress').value = preferred?.address || '';
        document.getElementById('vendorCity').value = preferred?.city || '';
        var existingLat = (preferred?.lat != null && preferred.lat !== '') ? preferred.lat : '';
        var existingLng = (preferred?.lng != null && preferred.lng !== '') ? preferred.lng : '';
        document.getElementById('vendorLocLat').value = existingLat;
        document.getElementById('vendorLocLng').value = existingLng;
        window._vendorPlacesFired = false;
        var geoStatus = document.getElementById('vendorGeoStatus');
        if (geoStatus) {
            if (existingLat && existingLng) {
                geoStatus.innerHTML = '<span style="color:#2D8659">✓ Geocoded (' + parseFloat(existingLat).toFixed(4) + ', ' + parseFloat(existingLng).toFixed(4) + ')</span>';
            } else if (preferred?.address) {
                geoStatus.innerHTML = '<span style="color:#e85d04">⚠ No GPS — select address from dropdown to geocode</span>';
            } else {
                geoStatus.innerHTML = '';
            }
        }
        var delBtn = document.getElementById('vendorDeleteBtn');
        if (delBtn) delBtn.style.display = data?.id ? '' : 'none';
        $('#vendorModal').modal('show');
    };

    window.editVendor = async function(id) {
        try {
            var r = await fetch('/crm/api/vendors.php?action=get&id=' + id);
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            showVendorModal(d.vendor);
        } catch(e) { alert('Error: ' + e.message); }
    };

    window.saveVendor = async function() {
        var id = document.getElementById('vendorId').value;
        var data = {
            action: id ? 'update' : 'create',
            csrf_token: CSRF,
            name: document.getElementById('vendorName').value,
            aliases: document.getElementById('vendorAliases').value,
            default_accounting_category: document.getElementById('vendorAcctCategory').value,
            default_gbp_category: document.getElementById('vendorGbpCategory').value,
            phone: document.getElementById('vendorPhone').value,
            website: document.getElementById('vendorWebsite').value,
            gst_number: document.getElementById('vendorGstNumber').value,
            notes: document.getElementById('vendorNotes').value,
            gst_exempt: document.getElementById('vendorGstExempt').checked ? 1 : 0,
            pst_exempt: document.getElementById('vendorPstExempt').checked ? 1 : 0,
        };
        if (id) data.id = parseInt(id);

        try {
            var r = await fetch('/crm/api/vendors.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);

            // Save address as preferred location if provided
            var address = document.getElementById('vendorAddress').value.trim();
            var city = document.getElementById('vendorCity').value.trim();
            var locLat = document.getElementById('vendorLocLat').value;
            var locLng = document.getElementById('vendorLocLng').value;
            var vendorId = id ? parseInt(id) : d.vendor_id;
            if (vendorId && (address || city)) {
                var locId = document.getElementById('vendorLocId').value;
                var locPayload = {
                    csrf_token: CSRF,
                    label: 'Main',
                    address: address,
                    city: city,
                    // Only send lat/lng if Places fired OR if existing coords were loaded —
                    // passing null would overwrite good coordinates already in the DB
                    lat: locLat !== '' ? parseFloat(locLat) : null,
                    lng: locLng !== '' ? parseFloat(locLng) : null,
                    is_preferred: 1
                };
                if (locId) {
                    locPayload.action = 'update_location';
                    locPayload.id = parseInt(locId);
                } else {
                    locPayload.action = 'add_location';
                    locPayload.vendor_id = vendorId;
                }
                await fetch('/crm/api/vendors.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(locPayload),
                });
            }

            $('#vendorModal').modal('hide');
            loadVendors();
        } catch(e) { alert('Error: ' + e.message); }
    };

    window.deleteVendor = async function(id, name) {
        if (!confirm('Delete vendor "' + name + '"?\n\nIf this vendor has expenses, it will be deactivated instead of deleted.')) return;
        try {
            var r = await fetch('/crm/api/vendors.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'delete', id: id, csrf_token: CSRF }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            alert(d.message);
            $('#vendorModal').modal('hide');
            loadVendors();
        } catch(e) { alert('Error: ' + e.message); }
    };

    // ── Vendor Detail Panel ────────────────────────────────────────
    var currentVendorDetail = null;

    var vendorDetailOpenedAt = 0;

    window.openVendorDetail = async function(vendorId) {
        var panel = document.getElementById('vendorDetailPanel');
        var overlay = document.getElementById('vendorDetailOverlay');
        panel.style.display = 'flex';
        overlay.style.display = 'block';
        vendorDetailOpenedAt = Date.now();
        // Animate in
        requestAnimationFrame(function() {
            panel.classList.add('mw-vd-open');
            overlay.classList.add('mw-vd-open');
        });

        try {
            var r = await fetch('/crm/api/vendors.php?action=get&id=' + vendorId);
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            currentVendorDetail = d.vendor;
            renderVendorDetail(d.vendor);
        } catch(e) {
            document.querySelector('.mw-vendor-detail-body').innerHTML =
                '<div class="text-danger p-3">' + esc(e.message) + '</div>';
        }
    };

    window.closeVendorDetail = function() {
        // Guard: ignore close if panel was just opened (prevents overlay catching the same click)
        if (Date.now() - vendorDetailOpenedAt < 300) return;
        var panel = document.getElementById('vendorDetailPanel');
        var overlay = document.getElementById('vendorDetailOverlay');
        panel.classList.remove('mw-vd-open');
        overlay.classList.remove('mw-vd-open');
        setTimeout(function() {
            panel.style.display = 'none';
            overlay.style.display = 'none';
        }, 300);
        currentVendorDetail = null;
    };

    window.editVendorFromDetail = function() {
        if (currentVendorDetail) {
            closeVendorDetail();
            showVendorModal(currentVendorDetail);
        }
    };

    function renderVendorDetail(v) {
        // Header
        document.getElementById('vdName').textContent = v.name;
        var badges = '';
        if (v.default_accounting_category) badges += '<span class="badge bg-primary me-1">' + esc(v.default_accounting_category) + '</span>';
        if (v.default_gbp_category) badges += '<span class="badge bg-secondary me-1">' + esc(v.default_gbp_category) + '</span>';
        if (v.gst_exempt && v.gst_exempt !== '0') badges += '<span class="badge bg-warning text-dark me-1">GST Exempt</span>';
        if (v.pst_exempt && v.pst_exempt !== '0') badges += '<span class="badge bg-warning text-dark me-1">PST Exempt</span>';
        document.getElementById('vdBadges').innerHTML = badges;

        // Spend summary
        var spend = v.spend_summary || {};
        document.getElementById('vdTotalSpent').textContent = '$' + parseFloat(spend.total_spent || 0).toFixed(2);
        document.getElementById('vdExpenseCount').textContent = spend.expense_count || 0;
        document.getElementById('vdLastExpense').textContent = spend.last_expense || '—';

        // Products
        var products = v.products || [];
        document.getElementById('vdProductCount').textContent = products.length;
        if (products.length > 0) {
            renderVendorProducts(products);
        } else {
            document.getElementById('vdProductsList').innerHTML =
                '<div class="text-muted small py-2">No products cataloged for this vendor.</div>';
        }

        // Locations
        var locs = v.locations || [];
        document.getElementById('vdLocationCount').textContent = locs.length;
        if (locs.length > 0) {
            document.getElementById('vdLocationsList').innerHTML = locs.map(function(loc) {
                var hours = [];
                if (loc.hours_weekday) hours.push('M-F ' + esc(loc.hours_weekday));
                if (loc.hours_saturday) hours.push('Sat ' + esc(loc.hours_saturday));
                if (loc.hours_sunday) hours.push('Sun ' + esc(loc.hours_sunday));
                var hoursHtml = hours.length ? '<div class="text-muted small">' + hours.join(' &middot; ') + '</div>' : '';
                var phoneHtml = loc.phone ? '<div class="text-muted small"><i data-feather="phone" style="width:10px;height:10px;"></i> ' + esc(loc.phone) + '</div>' : '';
                var notesHtml = loc.notes ? '<div class="text-muted small fst-italic">' + esc(loc.notes) + '</div>' : '';
                var prefHtml = loc.is_preferred == 1 ? ' <span class="badge bg-success" style="font-size:9px;">Preferred</span>' : '';
                var editBtn = CAN_EDIT ? ' <a href="#" class="text-muted small" onclick="event.preventDefault();mwEditLocation(' + loc.id + ')"><i data-feather="edit-2" style="width:10px;height:10px;"></i></a>' : '';
                var noGeoWarn = (!loc.lat || !loc.lng) && (loc.address || loc.city)
                    ? ' <span title="No GPS coordinates — map pin won\'t show. Edit and re-select address." style="color:#e85d04;cursor:help;font-size:10px;">⚠ no GPS</span>'
                    : '';
                return '<div class="mw-vd-location-item" data-loc-id="' + loc.id + '" data-loc=\'' + JSON.stringify(loc).replace(/'/g, '&#39;') + '\'>' +
                    '<div class="d-flex align-items-center gap-1 flex-wrap">' +
                        '<i data-feather="map-pin" style="width:12px;height:12px;"></i> ' +
                        '<span>' + esc(loc.label || loc.address || 'Unnamed') + '</span>' +
                        (loc.city ? ' <small class="text-muted">(' + esc(loc.city) + ')</small>' : '') +
                        prefHtml + noGeoWarn + editBtn +
                    '</div>' +
                    phoneHtml + hoursHtml + notesHtml +
                '</div>';
            }).join('');
        } else {
            document.getElementById('vdLocationsList').innerHTML =
                '<div class="text-muted small py-2">No locations.</div>';
        }

        // Recent expenses
        var expenses = v.recent_expenses || [];
        if (expenses.length > 0) {
            document.getElementById('vdRecentExpenses').innerHTML = expenses.map(function(e) {
                return '<div class="mw-vd-expense-item">' +
                    '<span class="mw-vd-expense-date">' + esc(e.expense_date) + '</span>' +
                    '<span class="mw-vd-expense-cat">' + esc(e.accounting_category || '') + '</span>' +
                    '<span class="mw-vd-expense-amt">$' + parseFloat(e.total).toFixed(2) + '</span>' +
                '</div>';
            }).join('');
        } else {
            document.getElementById('vdRecentExpenses').innerHTML =
                '<div class="text-muted small py-2">No expenses yet.</div>';
        }

        // Website link
        var webBtn = document.getElementById('vdWebsiteBtn');
        if (v.website) {
            webBtn.href = v.website.startsWith('http') ? v.website : 'https://' + v.website;
            webBtn.style.display = '';
        } else {
            webBtn.style.display = 'none';
        }

        // Aliases / notes
        document.getElementById('vdAliases').textContent = v.aliases ? 'OCR aliases: ' + v.aliases : '';
        document.getElementById('vdNotes').textContent = v.notes || '';

        if (window.feather) feather.replace();
    }

    function renderVendorProducts(products) {
        // Group by category
        var grouped = {};
        products.forEach(function(p) {
            var cat = p.category || 'Uncategorized';
            if (!grouped[cat]) grouped[cat] = [];
            grouped[cat].push(p);
        });

        var html = '';
        Object.keys(grouped).sort().forEach(function(cat) {
            html += '<div class="mw-vd-product-group">';
            html += '<div class="mw-vd-product-group-label">' + esc(cat) + '</div>';
            grouped[cat].forEach(function(p) {
                var priceLabel = '';
                if (p.price_per_unit) {
                    priceLabel = '$' + parseFloat(p.price_per_unit).toFixed(2) + '/' + esc(p.unit || 'unit');
                }
                if (p.alt_price && p.alt_unit) {
                    priceLabel += (priceLabel ? ' · ' : '') + '$' + parseFloat(p.alt_price).toFixed(2) + '/' + esc(p.alt_unit);
                }

                var linkHtml = '';
                if (p.product_id && p.linked_product_name) {
                    linkHtml = '<span class="mw-vd-product-link linked" title="Linked to internal product">' +
                        '<i data-feather="link" style="width:11px;height:11px;"></i> ' +
                        esc(p.linked_product_name) +
                        (CAN_EDIT ? ' <a href="javascript:void(0)" class="mw-vd-unlink" onclick="unlinkVendorProduct(' + p.id + ')">x</a>' : '') +
                    '</span>';
                } else if (CAN_EDIT) {
                    linkHtml = '<a href="javascript:void(0)" class="mw-vd-product-link unlinked" onclick="showVendorProductLink(' + p.id + ', this)">' +
                        '<i data-feather="link-2" style="width:11px;height:11px;"></i> Link product' +
                    '</a>';
                }

                html += '<div class="mw-vd-product-item">' +
                    '<div class="mw-vd-product-name">' + esc(p.name) + '</div>' +
                    (priceLabel ? '<div class="mw-vd-product-price">' + priceLabel + '</div>' : '') +
                    linkHtml +
                '</div>';
            });
            html += '</div>';
        });

        document.getElementById('vdProductsList').innerHTML = html;
        if (window.feather) feather.replace();
    }

    // Product linking popover
    var vpPopover = null;

    window.showVendorProductLink = function(vpId, btn) {
        closeVpPopover();
        var pop = document.createElement('div');
        pop.className = 'mw-vd-link-popover';
        pop.innerHTML = '<input type="text" class="form-control form-control-sm" placeholder="Search your products..." autofocus>' +
            '<div class="mw-vd-link-results"></div>';
        pop.dataset.vpId = vpId;

        btn.parentNode.style.position = 'relative';
        btn.parentNode.appendChild(pop);
        vpPopover = pop;

        var input = pop.querySelector('input');
        var debounce = null;
        input.addEventListener('input', function() {
            clearTimeout(debounce);
            debounce = setTimeout(function() { searchProductsForLink(input.value, pop); }, 250);
        });
        input.focus();

        setTimeout(function() {
            document.addEventListener('click', closeVpOnOutside);
        }, 100);
    };

    function closeVpPopover() {
        if (vpPopover) { vpPopover.remove(); vpPopover = null; }
        document.removeEventListener('click', closeVpOnOutside);
    }

    function closeVpOnOutside(e) {
        if (vpPopover && !vpPopover.contains(e.target)) closeVpPopover();
    }

    async function searchProductsForLink(query, pop) {
        if (query.length < 2) {
            pop.querySelector('.mw-vd-link-results').innerHTML = '';
            return;
        }
        try {
            var r = await fetch('/crm/products/api-products.php?action=list-products&search=' + encodeURIComponent(query));
            var d = await r.json();
            var results = pop.querySelector('.mw-vd-link-results');
            if (d.success && d.products && d.products.length > 0) {
                results.innerHTML = d.products.slice(0, 8).map(function(p) {
                    return '<div class="mw-vd-link-item" data-pid="' + p.id + '">' +
                        esc(p.name) + (p.sku ? ' <small class="text-muted">' + esc(p.sku) + '</small>' : '') +
                    '</div>';
                }).join('');
                results.querySelectorAll('.mw-vd-link-item').forEach(function(el) {
                    el.addEventListener('click', function() {
                        linkVendorProduct(parseInt(pop.dataset.vpId), parseInt(this.dataset.pid));
                    });
                });
            } else {
                results.innerHTML = '<div class="text-muted small p-2">No products found</div>';
            }
        } catch(e) { console.error('product search', e); }
    }

    async function linkVendorProduct(vpId, productId) {
        closeVpPopover();
        try {
            var r = await fetch('/crm/api/vendors.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'link_vendor_product', vendor_product_id: vpId, product_id: productId, csrf_token: CSRF }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            // Refresh detail panel
            if (currentVendorDetail) openVendorDetail(currentVendorDetail.id);
        } catch(e) { alert('Link failed: ' + e.message); }
    }

    window.unlinkVendorProduct = async function(vpId) {
        try {
            var r = await fetch('/crm/api/vendors.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'unlink_vendor_product', vendor_product_id: vpId, csrf_token: CSRF }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            if (currentVendorDetail) openVendorDetail(currentVendorDetail.id);
        } catch(e) { alert('Unlink failed: ' + e.message); }
    };

    // ── Send Log ─────────────────────────────────────────────────
    async function loadSendLog() {
        try {
            var r = await fetch('/crm/api/expenses.php?action=list&status=forwarded&per_page=10');
            var d = await r.json();
            if (!d.success) return;

            var tbody = document.getElementById('sendLogBody');
            if (!d.expenses.length) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No forwarded receipts yet</td></tr>';
                return;
            }

            tbody.innerHTML = d.expenses.map(function(e) {
                return '<tr>' +
                    '<td>' + (e.forwarded_at || e.expense_date) + '</td>' +
                    '<td>#' + e.id + ' — ' + esc(e.vendor_name || e.vendor_name_raw || 'Unknown') + '</td>' +
                    '<td class="text-muted"><small>Accounting inbox</small></td>' +
                    '<td><small>Receipt - ' + esc(e.vendor_name || 'Unknown') + ' - $' + parseFloat(e.total).toFixed(2) + '</small></td>' +
                    '<td><span class="badge bg-success">Sent</span></td>' +
                    '<td>' + esc(e.created_by_name || '—') + '</td>' +
                '</tr>';
            }).join('');
        } catch(e) { console.error('loadSendLog', e); }
    }

    // ── Filter helpers ───────────────────────────────────────────
    window.clearFilters = function() {
        document.getElementById('filterDateFrom').value = '';
        document.getElementById('filterDateFrom').dispatchEvent(new Event('input', { bubbles: true }));
        document.getElementById('filterDateFrom').dispatchEvent(new Event('change', { bubbles: true }));
        document.getElementById('filterDateTo').value = '';
        document.getElementById('filterDateTo').dispatchEvent(new Event('input', { bubbles: true }));
        document.getElementById('filterDateTo').dispatchEvent(new Event('change', { bubbles: true }));
        document.getElementById('filterCategory').value = '';
        document.getElementById('filterStatus').value = '';
        document.getElementById('filterSearch').value = '';
        loadExpenses();
    };

    // ── Mobile Expense Helpers ─────────────────────────────────
    window.mobileScrollToCapture = function() {
        var area = document.getElementById('mobileExpenseScrollArea');
        if (area) area.scrollTo({ top: 0, behavior: 'smooth' });
    };

    window.mobileScrollToExpenses = function() {
        var label = document.getElementById('mobileExpenseListLabel');
        if (label) label.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    // Hide capture area + review; scroll to expense history (used on camera cancel)
    window.showExpenseHistory = function() {
        var cap    = document.getElementById('mobileCaptureArea');
        var review = document.getElementById('mobileReviewPanel');
        var spin   = document.getElementById('mobileAnalyzeSpinner');
        var label  = document.getElementById('mobileExpenseListLabel');
        var list   = document.getElementById('mobileExpenseList');
        if (cap)    cap.style.display    = 'none';
        if (review) review.style.display = 'none';
        if (spin)   spin.style.display   = 'none';
        if (label)  label.style.display  = '';
        if (list)   list.style.display   = '';
        setTimeout(function() {
            var target = label || list;
            if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
    };

    window.mobileResetReview = function() {
        var cap = document.getElementById('mobileCaptureArea');
        var review = document.getElementById('mobileReviewPanel');
        var spinner = document.getElementById('mobileAnalyzeSpinner');
        if (review) { review.classList.add('mw-mc-expense-review-exit'); }
        setTimeout(function() {
            if (cap) cap.style.display = 'flex';
            if (review) { review.style.display = 'none'; review.classList.remove('mw-mc-expense-review-exit'); }
            if (spinner) spinner.style.display = 'none';
            restoreSaveButtons();
        }, 200);

        // Clear mobile form fields
        ['mobileRvVendor','mobileRvVendorId','mobileRvAmount','mobileRvGst','mobileRvTotal',
         'mobileRvDate','mobileRvCategory','mobileRvPayment','mobileRvDescription','mobileRvJobId'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.value = '';
        });

        // Clear confidence dots
        ['mobileConfTotal','mobileConfVendor'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.className = 'mw-mc-expense-conf-dot';
        });

        // Hide line items
        var liSection = document.getElementById('mobileLineItemsSection');
        if (liSection) liSection.style.display = 'none';

        // Reset receipt image expand
        var imgWrap = document.getElementById('mobileReceiptWrap');
        if (imgWrap) imgWrap.classList.remove('mw-mc-expense-review-img-expanded');

        // Clear any field error states
        clearMobileFieldError(document.querySelector('#mobileReviewPanel .mw-mc-expense-total-input-wrap'));

        // Reset tax section to collapsed state
        var taxFields = document.getElementById('mobileTaxFields');
        if (taxFields) taxFields.style.display = 'none';
        var taxChev = document.getElementById('mobileTaxChevron');
        if (taxChev) taxChev.style.transform = '';
        var taxTog = document.querySelector('.mw-mc-expense-tax-toggle');
        if (taxTog) taxTog.classList.remove('mw-mc-expense-tax-warn');
        var taxSummary = document.getElementById('mobileTaxSummary');
        if (taxSummary) taxSummary.textContent = 'Add tax breakdown';

        // Clear PST/Recycling (not in the main field clear list above)
        ['mobileRvPst', 'mobileRvRecyclingTax'].forEach(function(id) {
            var el = document.getElementById(id); if (el) el.value = '';
        });

        // Clear job pills + hidden fields
        // mobileJobPills has a static "No Job" button — only remove dynamic pills
        var rvJobPills = document.getElementById('mobileJobPills');
        if (rvJobPills) {
            rvJobPills.querySelectorAll('.mw-mc-expense-job-pill:not(#mobileJobNoneBtn)').forEach(function(p) { p.remove(); });
            var noneBtn = document.getElementById('mobileJobNoneBtn');
            if (noneBtn) noneBtn.classList.add('mw-mc-expense-job-pill-active');
        }
        ['mobileRvPropertyId', 'mobileRvContactId'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.value = '';
        });
        lastJobSuggestions = [];
        selectedJobSuggestion = null;

        // Reset review panel job picker back to No Job
        var rvJobSearch = document.getElementById('mobileRvJobSearch');
        if (rvJobSearch) rvJobSearch.value = '';
        var rvJobDd = document.getElementById('mobileRvJobDropdown');
        if (rvJobDd) rvJobDd.style.display = 'none';

        // Also reset desktop capture area
        resetCapture();
    };

    // Manual entry — show review panel without a photo
    window.mobileManualEntry = function() {
        var cap = document.getElementById('mobileCaptureArea');
        var review = document.getElementById('mobileReviewPanel');
        if (cap) cap.style.display = 'none';
        if (review) {
            review.style.display = 'block';
            review.dataset.mediaId = '';
            review.dataset.ocrText = '';
            review.dataset.ocrParsed = '';
        }
        // Hide image section for manual entry
        var imgWrap = document.getElementById('mobileReceiptWrap');
        if (imgWrap) imgWrap.style.display = 'none';
        // Set OCR badge
        var badge = document.getElementById('mobileOcrBadge');
        if (badge) badge.innerHTML = '<span class="mw-mc-expense-badge-manual">Manual entry</span>';
        // Set today's date
        var dateEl = document.getElementById('mobileRvDate');
        if (dateEl) {
            dateEl.value = localDateYmd();
            dateEl.dispatchEvent(new Event('input', { bubbles: true }));
            dateEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
        // Show job picker with No Job selected (no OCR suggestions for manual entry)
        renderJobPills('mobileJobPills', [], function(job) {
            selectedJobSuggestion = job;
            var jobIdEl = document.getElementById('mobileRvJobId');
            if (jobIdEl) jobIdEl.value = job ? (job.plan_id || '') : '';
        });
        // Focus total
        setTimeout(function() {
            var totalEl = document.getElementById('mobileRvTotal');
            if (totalEl) totalEl.focus();
        }, 300);
    };

    // Toggle receipt image expand/collapse
    window.toggleMobileReceiptExpand = function() {
        var wrap = document.getElementById('mobileReceiptWrap');
        if (wrap) wrap.classList.toggle('mw-mc-expense-review-img-expanded');
    };

    // Toggle mobile line items
    window.toggleMobileLineItems = function() {
        var list = document.getElementById('mobileLineItemsList');
        var chevron = document.getElementById('mobileLineItemsChevron');
        if (list) {
            var isOpen = list.style.display !== 'none';
            list.style.display = isOpen ? 'none' : 'block';
            if (chevron) chevron.style.transform = isOpen ? '' : 'rotate(180deg)';
        }
    };

    // Mobile vendor autocomplete
    (function() {
        var input = document.getElementById('mobileRvVendor');
        var dropdown = document.getElementById('mobileVendorDropdown');
        var hiddenId = 'mobileRvVendorId';
        if (!input || !dropdown) return;

        var debounce;
        input.addEventListener('input', function() {
            clearTimeout(debounce);
            var q = this.value.trim();
            document.getElementById(hiddenId).value = '';
            if (q.length < 2) { dropdown.style.display = 'none'; return; }
            debounce = setTimeout(async function() {
                try {
                    var r = await fetch('/crm/api/vendors.php?action=search&q=' + encodeURIComponent(q));
                    var d = await r.json();
                    if (d.success && d.vendors.length) {
                        dropdown.innerHTML = d.vendors.map(function(v) {
                            return '<div class="mw-mc-expense-vendor-option" data-vid="' + v.id + '" data-vname="' + esc(v.name) + '" data-vacct="' + esc(v.default_accounting_category||'') + '">' +
                                '<span class="mw-mc-expense-vendor-option-name">' + esc(v.name) + '</span>' +
                                (v.default_accounting_category ? '<span class="mw-mc-expense-vendor-option-cat">' + esc(v.default_accounting_category) + '</span>' : '') +
                            '</div>';
                        }).join('');
                        dropdown.querySelectorAll('.mw-mc-expense-vendor-option').forEach(function(opt) {
                            opt.addEventListener('click', function() {
                                document.getElementById(hiddenId).value = this.dataset.vid;
                                input.value = this.dataset.vname;
                                dropdown.style.display = 'none';
                                if (this.dataset.vacct) {
                                    var catEl = document.getElementById('mobileRvCategory');
                                    if (catEl) catEl.value = this.dataset.vacct;
                                }
                            });
                        });
                        dropdown.style.display = 'block';
                    } else {
                        dropdown.style.display = 'none';
                    }
                } catch(e) { dropdown.style.display = 'none'; }
            }, 250);
        });

        document.addEventListener('click', function(e) {
            if (!input.contains(e.target) && !dropdown.contains(e.target)) {
                dropdown.style.display = 'none';
            }
        });
    })();

    // ── Job selection in review panel ──────────────────────────────

    window.mobileSelectJobNone = function() {
        selectedJobSuggestion = null;
        document.getElementById('mobileRvJobId').value = '';
        var propEl = document.getElementById('mobileRvPropertyId');
        if (propEl) propEl.value = '';
        var contEl = document.getElementById('mobileRvContactId');
        if (contEl) contEl.value = '';
        document.querySelectorAll('#mobileJobPills .mw-mc-expense-job-pill').forEach(function(p) {
            p.classList.remove('mw-mc-expense-job-pill-active');
        });
        var noneBtn = document.getElementById('mobileJobNoneBtn');
        if (noneBtn) noneBtn.classList.add('mw-mc-expense-job-pill-active');
    };

    // Search box — review panel job search
    (function() {
        var input = document.getElementById('mobileRvJobSearch');
        var dropdown = document.getElementById('mobileRvJobDropdown');
        if (!input || !dropdown) return;
        var debounce;
        input.addEventListener('input', function() {
            clearTimeout(debounce);
            var q = this.value.trim();
            if (q.length < 2) { dropdown.style.display = 'none'; return; }
            debounce = setTimeout(async function() {
                try {
                    var r = await fetch('/crm/api/expenses.php?action=search_jobs&q=' + encodeURIComponent(q));
                    var d = await r.json();
                    if (d.success && d.jobs && d.jobs.length) {
                        dropdown.innerHTML = d.jobs.map(function(job) {
                            // search_jobs rows are keyed by `id` (job_plans.id) with `address`,
                            // not the GPS-suggestion shape (plan_id / property_address). Reading
                            // the wrong keys here used to save a searched job with an empty job_id.
                            var jobId = job.id || job.plan_id || '';
                            var jobAddr = job.address || job.property_address || '';
                            var label = (job.contact_name || job.plan_number || 'Job') + (job.service_type ? ' — ' + job.service_type : '');
                            var addr = jobAddr ? '<span class="mw-mc-expense-prejob-dd-addr">' + esc(jobAddr) + '</span>' : '';
                            return '<div class="mw-mc-expense-prejob-dd-item"' +
                                ' data-job-id="' + esc(jobId) + '"' +
                                ' data-job-label="' + esc(label) + '"' +
                                ' data-property-id="' + esc(job.property_id||'') + '"' +
                                ' data-contact-id="' + esc(job.contact_id||'') + '">' +
                                '<span class="mw-mc-expense-prejob-dd-name">' + esc(label) + '</span>' + addr +
                            '</div>';
                        }).join('');
                        dropdown.querySelectorAll('.mw-mc-expense-prejob-dd-item').forEach(function(item) {
                            item.addEventListener('click', function() {
                                var id = this.dataset.jobId;
                                var label = this.dataset.jobLabel;
                                var propId = this.dataset.propertyId || '';
                                var contId = this.dataset.contactId || '';
                                // Add/update a transient pill for this searched job
                                var existingTransient = document.getElementById('mobileJobTransient');
                                if (existingTransient) existingTransient.remove();
                                var list = document.getElementById('mobileJobPills');
                                var btn = document.createElement('button');
                                btn.type = 'button';
                                btn.id = 'mobileJobTransient';
                                btn.className = 'mw-mc-expense-job-pill';
                                btn.dataset.jobId = id;
                                btn.dataset.jobLabel = label;
                                btn.dataset.propertyId = propId;
                                btn.dataset.contactId = contId;
                                btn.innerHTML = '<span class="mw-mc-expense-job-pill-name">' + esc(label) + '</span>';
                                btn.addEventListener('click', function() {
                                    document.querySelectorAll('#mobileJobPills .mw-mc-expense-job-pill').forEach(function(p) {
                                        p.classList.remove('mw-mc-expense-job-pill-active');
                                    });
                                    btn.classList.add('mw-mc-expense-job-pill-active');
                                    selectedJobSuggestion = { plan_id: id, property_id: propId, contact_id: contId };
                                    document.getElementById('mobileRvJobId').value = id;
                                    var pEl = document.getElementById('mobileRvPropertyId');
                                    if (pEl) pEl.value = propId;
                                    var cEl = document.getElementById('mobileRvContactId');
                                    if (cEl) cEl.value = contId;
                                });
                                list.appendChild(btn);
                                // Activate new transient pill
                                document.querySelectorAll('#mobileJobPills .mw-mc-expense-job-pill').forEach(function(p) {
                                    p.classList.remove('mw-mc-expense-job-pill-active');
                                });
                                btn.classList.add('mw-mc-expense-job-pill-active');
                                selectedJobSuggestion = { plan_id: id, property_id: propId, contact_id: contId };
                                document.getElementById('mobileRvJobId').value = id;
                                var pEl2 = document.getElementById('mobileRvPropertyId');
                                if (pEl2) pEl2.value = propId;
                                var cEl2 = document.getElementById('mobileRvContactId');
                                if (cEl2) cEl2.value = contId;
                                input.value = '';
                                dropdown.style.display = 'none';
                            });
                        });
                        dropdown.style.display = 'block';
                    } else {
                        dropdown.style.display = 'none';
                    }
                } catch(e) { dropdown.style.display = 'none'; }
            }, 250);
        });
        document.addEventListener('click', function(e) {
            if (!input.contains(e.target) && !dropdown.contains(e.target)) {
                dropdown.style.display = 'none';
            }
        });
    })();

    // One save at a time. The button used to be disabled only AFTER the duplicate-check
    // fetch, and re-enabled for the 600 ms before the batch buttons replaced it, so taps
    // during either window each created another expense for the same photo (#408-#410).
    var mobileSaveInFlight = false;
    window.mobileSaveExpense = async function(andSend) {
        if (mobileSaveInFlight) return;
        var review = document.getElementById('mobileReviewPanel');
        var saveBtn = review.querySelector('.mw-mc-expense-save-btn');
        var activeBtn = saveBtn;
        var saved = false;

        // Prepare line items for saving
        var liPayload = reviewLineItemsPayload('mobile');
        var mobileLiSource = (window.currentMobileLineItemsMeta || {}).source || null;

        var data = {
            action: 'create',
            csrf_token: CSRF,
            expense_date: document.getElementById('mobileRvDate').value || localDateYmd(),
            vendor_id: document.getElementById('mobileRvVendorId').value || null,
            vendor_name_raw: document.getElementById('mobileRvVendor').value,
            payment_method: document.getElementById('mobileRvPayment').value,
            amount: document.getElementById('mobileRvAmount').value,
            gst_amount: document.getElementById('mobileRvGst').value,
            pst_amount: document.getElementById('mobileRvPst')?.value || '0',
            recycling_tax: document.getElementById('mobileRvRecyclingTax')?.value || '0',
            total: document.getElementById('mobileRvTotal').value,
            accounting_category: document.getElementById('mobileRvCategory').value,
            job_id: document.getElementById('mobileRvJobId')?.value || null,
            property_id: document.getElementById('mobileRvPropertyId')?.value || null,
            contact_id: document.getElementById('mobileRvContactId')?.value || null,
            description: document.getElementById('mobileRvDescription').value,
            receipt_media_id: review ? (review.dataset.mediaId || null) : null,
            receipt_lat: currentGpsLat,
            receipt_lng: currentGpsLng,
            raw_ocr_json: review ? (review.dataset.ocrText || null) : null,
            ocr_parsed: review ? (review.dataset.ocrParsed || null) : null,
            // Mobile is capture-only — submit for desktop review, never straight to draft/sent
            status: 'pending_approval',
            line_items: liPayload,
            line_items_source: mobileLiSource,
        };

        if (!data.total || parseFloat(data.total) <= 0) {
            var totalWrap = document.querySelector('#mobileReviewPanel .mw-mc-expense-total-input-wrap');
            setMobileFieldError(totalWrap);
            document.getElementById('mobileRvTotal').focus();
            return;
        }

        // Disable before anything async — the duplicate check below is a network round trip.
        mobileSaveInFlight = true;
        if (activeBtn) { activeBtn.disabled = true; activeBtn.classList.add('mw-mc-expense-btn-loading'); }

        try {
            // Duplicate check at save time
            var okToSave = await confirmDuplicateCheck(
                data.vendor_name_raw, data.vendor_id, data.total, data.expense_date, null
            );
            if (!okToSave) return;

            var d = await withCSRFRetry(async function() {
                var r = await fetch('/crm/api/expenses.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(data),
                });
                if (r.status === 401 || r.redirected) {
                    window.location.href = '/loginAuth/login_secure.php';
                    throw new Error('Session expired');
                }
                var result = await r.json().catch(function() {
                    throw new Error('Session expired — please refresh the page and try again.');
                });
                if (!result.success) throw new Error(result.error);
                return result;
            });

            if (andSend && d.expense_id) {
                var sr = await fetch('/crm/api/receipt-send.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ csrf_token: CSRF, expense_id: d.expense_id }),
                });
                var sd = await sr.json();
                if (!sd.success) {
                    mobileToast('Saved, but send failed', true);
                }
            }

            // Haptic feedback on save
            haptic('save');
            mobileToast(d.deduplicated ? 'Already saved' : (andSend ? 'Saved & sent!' : 'Expense saved!'));
            saved = true;   // the button stays disabled until the batch buttons replace it

            // Batch mode: show "Snap Another" / "Done" instead of auto-resetting
            setTimeout(function() {
                loadExpenses(1);
                loadStats();
                if (andSend) loadSendLog();
                showBatchButtons();
                mobileSaveInFlight = false;
            }, 600);
        } catch(e) {
            haptic('error');
            var userMsg = (e.message && e.message.indexOf('SQLSTATE') !== -1)
                ? 'Could not save — please try again or reload the page'
                : ('Error: ' + e.message);
            mobileToast(userMsg, true);
        } finally {
            if (!saved) {
                mobileSaveInFlight = false;
                if (activeBtn) { activeBtn.disabled = false; activeBtn.classList.remove('mw-mc-expense-btn-loading'); }
            }
        }
    };

    function renderMobileExpenses(expenses) {
        var list = document.getElementById('mobileExpenseList');
        if (!list) return;
        mobileLastRenderedExpenses = expenses || [];

        if (!expenses || !expenses.length) {
            list.innerHTML = '<div class="mw-mc-empty">' +
                '<div class="mw-mc-empty-icon"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity="0.3"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg></div>' +
                '<div class="mw-mc-empty-text">No expenses yet</div>' +
                '<div class="mw-mc-empty-sub">Snap a receipt to get started</div>' +
                '</div>';
            return;
        }

        // Group by date
        var grouped = {};
        expenses.slice(0, 30).forEach(function(e) {
            var d = e.expense_date || 'Unknown';
            if (!grouped[d]) grouped[d] = [];
            grouped[d].push(e);
        });

        var html = '';
        Object.keys(grouped).forEach(function(date) {
            // Format date label
            var dateObj = new Date(date + 'T12:00:00');
            var today = new Date();
            var yesterday = new Date(today);
            yesterday.setDate(yesterday.getDate() - 1);
            var dateLabel = date;
            if (dateObj.toDateString() === today.toDateString()) dateLabel = 'Today';
            else if (dateObj.toDateString() === yesterday.toDateString()) dateLabel = 'Yesterday';
            else dateLabel = dateObj.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });

            // Sum for this date group
            var dayTotal = grouped[date].reduce(function(sum, e) { return sum + parseFloat(e.total || 0); }, 0);

            html += '<div class="mw-mc-expense-date-group">' +
                '<div class="mw-mc-expense-date-header">' +
                    '<span class="mw-mc-expense-date-label">' + dateLabel + '</span>' +
                    '<span class="mw-mc-expense-date-total">$' + dayTotal.toFixed(2) + '</span>' +
                '</div>';

            grouped[date].forEach(function(e) {
                var vendorName = e.vendor_name || e.vendor_name_raw || 'Unknown';
                var statusIcon = '';
                if (e.status === 'forwarded' || e.forwarded_to_accounting) {
                    statusIcon = '<span class="mw-mc-expense-item-sent" title="Sent to accounting"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg></span>';
                } else if (e.status === 'approved') {
                    statusIcon = '<span class="mw-mc-expense-item-approved" title="Approved"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="16 10 11 16 8 13"/></svg></span>';
                }

                var thumbHtml = '';
                if (e.receipt_path) {
                    thumbHtml = '<div class="mw-mc-expense-item-thumb"><img src="' + esc(e.receipt_path) + '" alt="" loading="lazy"></div>';
                } else {
                    thumbHtml = '<div class="mw-mc-expense-item-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></div>';
                }

                var catLabel = e.accounting_category ? '<span class="mw-mc-expense-item-cat">' + esc(e.accounting_category) + '</span>' : '';

                // Confidence dot for mobile — OCR extraction trust signal
                var mConf = parseInt(e.match_confidence) || 0;
                var mConfDot = '';
                if (mConf >= 70) mConfDot = '<span class="mw-mc-conf-dot mw-mc-conf-high" title="High OCR confidence (' + mConf + '%)"></span>';
                else if (mConf >= 40) mConfDot = '<span class="mw-mc-conf-dot mw-mc-conf-medium" title="Medium OCR confidence (' + mConf + '%)"></span>';
                else if (mConf > 0) mConfDot = '<span class="mw-mc-conf-dot mw-mc-conf-low" title="Low OCR confidence (' + mConf + '%)"></span>';

                // Anomaly risk icon — same thresholds as the desktop table view
                var mAnomaly = parseInt(e.anomaly_score) || 0;
                var mAnomalyHtml = '';
                if (mAnomaly > 30) {
                    mAnomalyHtml = '<span class="mw-anomaly-icon mw-anomaly-high" title="High risk: ' + esc(e.anomaly_flags || '') + '"><i data-feather="alert-triangle" style="width:12px;height:12px;"></i></span>';
                } else if (mAnomaly > 15) {
                    mAnomalyHtml = '<span class="mw-anomaly-icon mw-anomaly-med" title="Medium risk: ' + esc(e.anomaly_flags || '') + '"><i data-feather="alert-circle" style="width:12px;height:12px;"></i></span>';
                }

                var selectCbHtml = mobileSelectMode
                    ? '<div class="mw-mc-expense-item-select" onclick="event.stopPropagation(); toggleMobileExpenseSelect(' + e.id + ')">' +
                        '<input type="checkbox" ' + (mobileSelectedIds.has(e.id) ? 'checked' : '') + ' onclick="event.stopPropagation(); toggleMobileExpenseSelect(' + e.id + ')">' +
                      '</div>'
                    : '';

                html += '<div class="mw-mc-expense-item' + (mobileSelectMode && mobileSelectedIds.has(e.id) ? ' mw-mc-expense-item-selected' : '') + '" data-expense-id="' + e.id + '" onclick="' + (mobileSelectMode ? 'toggleMobileExpenseSelect(' + e.id + ')' : 'editExpense(' + e.id + ')') + '">' +
                    selectCbHtml +
                    thumbHtml +
                    '<div class="mw-mc-expense-item-left">' +
                        '<div class="mw-mc-expense-item-vendor">' + esc(vendorName) + mAnomalyHtml + '</div>' +
                        '<div class="mw-mc-expense-item-meta">' + catLabel +
                            (e.job_id ? '<span class="mw-mc-expense-item-job">Job #' + e.job_id + '</span>' : '') +
                        '</div>' +
                    '</div>' +
                    '<div class="mw-mc-expense-item-right">' +
                        '<div class="mw-mc-expense-item-amount">' + mConfDot + '$' + parseFloat(e.total).toFixed(2) + '</div>' +
                        statusIcon +
                    '</div>' +
                '</div>';
            });

            html += '</div>';
        });

        list.innerHTML = html;
        if (window.feather) feather.replace();
    }

    // Mobile auto-calc total (amount + gst + pst + recycling = total)
    // Also reverse-calcs subtotal when total is edited and subtotal is empty.
    (function() {
        var mAmtEl   = document.getElementById('mobileRvAmount');
        var mGstEl   = document.getElementById('mobileRvGst');
        var mPstEl   = document.getElementById('mobileRvPst');
        var mRtEl    = document.getElementById('mobileRvRecyclingTax');
        var mTotalEl = document.getElementById('mobileRvTotal');
        if (mAmtEl && mGstEl) {
            function mCalc() {
                var amt = parseFloat(mAmtEl.value) || 0;
                var gst = parseFloat(mGstEl.value) || 0;
                var pst = mPstEl ? (parseFloat(mPstEl.value) || 0) : 0;
                var rt  = mRtEl  ? (parseFloat(mRtEl.value)  || 0) : 0;
                if (mTotalEl) mTotalEl.value = (amt + gst + pst + rt).toFixed(2);
            }
            mAmtEl.addEventListener('input', mCalc);
            mGstEl.addEventListener('input', mCalc);
            if (mPstEl) mPstEl.addEventListener('input', mCalc);
            if (mRtEl)  mRtEl.addEventListener('input', mCalc);
        }
        // Reverse calc: total edited → back-fill subtotal if it's empty
        if (mTotalEl && mAmtEl) {
            mTotalEl.addEventListener('input', function() {
                if (parseFloat(mAmtEl.value) > 0) return;
                var sub = parseFloat(this.value || 0)
                    - parseFloat(mGstEl ? (mGstEl.value || 0) : 0)
                    - parseFloat(mPstEl ? (mPstEl.value || 0) : 0)
                    - parseFloat(mRtEl  ? (mRtEl.value  || 0) : 0);
                if (sub > 0) mAmtEl.value = sub.toFixed(2);
            });
        }
    })();

    // ── Job Suggestion Pills ────────────────────────────────────
    // "No Job" is a static HTML button (id=mobileJobNoneBtn) — this function
    // only adds/removes dynamically injected OCR-suggestion pills after it.
    function renderJobPills(containerId, jobs, onSelect) {
        var container = document.getElementById(containerId);
        if (!container) return;

        // Remove any previously-injected dynamic pills (keep static No Job btn)
        container.querySelectorAll('.mw-mc-expense-job-pill:not(#mobileJobNoneBtn)').forEach(function(p) {
            p.remove();
        });

        var noneBtn = document.getElementById('mobileJobNoneBtn');

        if (!jobs || jobs.length === 0) {
            // No OCR suggestions — activate No Job
            if (noneBtn) noneBtn.classList.add('mw-mc-expense-job-pill-active');
            onSelect(null);
            return;
        }

        // Keep "No Job" active by default — user must explicitly pick a job
        if (noneBtn) noneBtn.classList.add('mw-mc-expense-job-pill-active');

        // Append OCR-suggested job pills (none pre-selected)
        jobs.forEach(function(job, idx) {
            var label = (job.contact_name || 'Job') + (job.service_type ? ' — ' + job.service_type : '');
            var sub = job.property_address || '';
            if (sub.length > 30) sub = sub.substring(0, 30) + '…';
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'mw-mc-expense-job-pill';
            btn.dataset.jobIdx = idx;
            btn.innerHTML = '<span class="mw-mc-expense-job-pill-name">' + esc(label) + '</span>' +
                (sub ? '<span class="mw-mc-expense-job-pill-addr">' + esc(sub) + '</span>' : '');
            btn.addEventListener('click', function() {
                container.querySelectorAll('.mw-mc-expense-job-pill').forEach(function(p) {
                    p.classList.remove('mw-mc-expense-job-pill-active');
                });
                btn.classList.add('mw-mc-expense-job-pill-active');
                onSelect(jobs[idx]);
            });
            container.appendChild(btn);
        });

        // No auto-selection — leave job_id blank until user taps a pill
        onSelect(null);
    }

    function formatPaymentLabel(method) {
        var labels = {
            'company_card': 'Company Card',
            'credit_card': 'Credit Card',
            'debit': 'Debit',
            'cash': 'Cash',
            'etransfer': 'E-Transfer',
            'cheque': 'Cheque',
        };
        return labels[method] || method || '';
    }

    // ── Bidirectional Tax Math ────────────────────────────────
    window.recalcMobileTotal = function() {
        var sub = parseFloat(document.getElementById('mobileRvAmount').value) || 0;
        var gst = parseFloat(document.getElementById('mobileRvGst').value) || 0;
        var pst = parseFloat(document.getElementById('mobileRvPst').value) || 0;
        var rec = parseFloat(document.getElementById('mobileRvRecyclingTax').value) || 0;
        var total = sub + gst + pst + rec;
        var totalEl = document.getElementById('mobileRvTotal');
        if (totalEl) {
            totalEl.value = total > 0 ? total.toFixed(2) : '';
            if (total > 0) window.clearMobileFieldError(totalEl.closest('.mw-mc-expense-total-input-wrap'));
        }
        updateMobileTaxSummary();
    };

    window.recalcMobileSubtotal = function() {
        var total = parseFloat(document.getElementById('mobileRvTotal').value) || 0;
        var gst = parseFloat(document.getElementById('mobileRvGst').value) || 0;
        var pst = parseFloat(document.getElementById('mobileRvPst').value) || 0;
        var rec = parseFloat(document.getElementById('mobileRvRecyclingTax').value) || 0;
        var sub = total - gst - pst - rec;
        var amtEl = document.getElementById('mobileRvAmount');
        if (amtEl) amtEl.value = sub > 0 ? sub.toFixed(2) : '';
        updateMobileTaxSummary();
    };

    window.setMobileFieldError = function(el) {
        if (el) el.classList.add('mw-mc-field-error');
    };

    window.clearMobileFieldError = function(el) {
        if (el) el.classList.remove('mw-mc-field-error');
    };

    // ── Tax Section — summary label + toggle ─────────────────
    function updateMobileTaxSummary() {
        var gst      = parseFloat(document.getElementById('mobileRvGst').value) || 0;
        var pst      = parseFloat(document.getElementById('mobileRvPst').value) || 0;
        var recycling = parseFloat(document.getElementById('mobileRvRecyclingTax').value) || 0;
        var total    = gst + pst + recycling;
        var summary  = document.getElementById('mobileTaxSummary');
        if (!summary) return;
        if (total <= 0) {
            summary.textContent = 'Add tax breakdown';
        } else if (pst <= 0 && recycling <= 0) {
            summary.textContent = 'GST $' + gst.toFixed(2);
        } else {
            summary.textContent = 'Taxes $' + total.toFixed(2);
        }
    }

    window.toggleMobileTaxes = function() {
        var fields  = document.getElementById('mobileTaxFields');
        var chevron = document.getElementById('mobileTaxChevron');
        if (!fields) return;
        var open = fields.style.display !== 'none';
        fields.style.display = open ? 'none' : 'block';
        if (chevron) chevron.style.transform = open ? '' : 'rotate(180deg)';
        if (open) updateMobileTaxSummary();
    };

    // ── Haptic Feedback ───────────────────────────────────────
    function haptic(type) {
        if (!navigator.vibrate) return;
        switch (type) {
            case 'snap':  navigator.vibrate(50); break;
            case 'save':  navigator.vibrate([50, 30, 50]); break;
            case 'error': navigator.vibrate(200); break;
            default:      navigator.vibrate(30);
        }
    }

    // ── Batch Mode (Snap Another / Done) ────────────────────
    // The pristine Save / Save & Send markup is cached once at load so it can be
    // restored for every subsequent capture. Without this, showBatchButtons()
    // permanently replaced the row after the first save and the 2nd+ receipt
    // had no Save action at all — its data was silently lost on Done/Snap Another.
    var _saveRowOriginalHtml = (function() {
        var saveRow = document.querySelector('.mw-mc-expense-save-row');
        return saveRow ? saveRow.innerHTML : '';
    })();

    function restoreSaveButtons() {
        var saveRow = document.querySelector('.mw-mc-expense-save-row');
        if (!saveRow || !_saveRowOriginalHtml) return;
        if (saveRow.innerHTML !== _saveRowOriginalHtml) saveRow.innerHTML = _saveRowOriginalHtml;
    }

    function showBatchButtons() {
        var saveRow = document.querySelector('.mw-mc-expense-save-row');
        if (!saveRow) return;
        saveRow.innerHTML =
            '<button type="button" class="mw-mc-expense-save-btn mw-mc-batch-btn" onclick="batchSnapAnother()">' +
                '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 19a2 2 0 01-2 2H3a2 2 0 01-2-2V8a2 2 0 012-2h4l2-3h6l2 3h4a2 2 0 012 2z"/><circle cx="12" cy="13" r="4"/></svg>' +
                ' Snap Another' +
            '</button>' +
            '<button type="button" class="mw-mc-expense-send-btn" onclick="batchDone()">' +
                '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>' +
                ' Done' +
            '</button>';
    }

    window.batchSnapAnother = function() {
        haptic('snap');
        mobileResetReview();
        triggerCamera();
    };

    window.batchDone = function() {
        mobileResetReview();
    };

    // ── Swipe-to-Delete on Mobile Expense Items ─────────────
    function initSwipeDelete() {
        var list = document.getElementById('mobileExpenseList');
        if (!list) return;

        var startX = 0, startY = 0, currentItem = null, deltaX = 0;

        list.addEventListener('touchstart', function(e) {
            var item = e.target.closest('.mw-mc-expense-item');
            if (!item) return;
            startX = e.touches[0].clientX;
            startY = e.touches[0].clientY;
            currentItem = item;
            deltaX = 0;
        }, { passive: true });

        list.addEventListener('touchmove', function(e) {
            if (!currentItem) return;
            var dx = e.touches[0].clientX - startX;
            var dy = e.touches[0].clientY - startY;
            // Only track horizontal swipe
            if (Math.abs(dy) > Math.abs(dx)) { currentItem = null; return; }
            deltaX = dx;
            if (dx < 0) {
                currentItem.style.transform = 'translateX(' + Math.max(dx, -100) + 'px)';
                currentItem.style.willChange = 'transform';
            }
        }, { passive: true });

        list.addEventListener('touchend', function() {
            if (!currentItem) return;
            if (deltaX < -80) {
                // Show delete button
                currentItem.style.transform = 'translateX(-80px)';
                if (!currentItem.querySelector('.mw-mc-swipe-delete')) {
                    var btn = document.createElement('button');
                    btn.className = 'mw-mc-swipe-delete';
                    btn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg>';
                    btn.onclick = function(e) {
                        e.stopPropagation();
                        var expId = currentItem.getAttribute('data-expense-id');
                        if (expId && confirm('Delete this expense?')) {
                            deleteExpenseById(parseInt(expId));
                        }
                        currentItem.style.transform = '';
                        var existingBtn = currentItem.querySelector('.mw-mc-swipe-delete');
                        if (existingBtn) existingBtn.remove();
                    };
                    currentItem.appendChild(btn);
                }
            } else {
                currentItem.style.transform = '';
                var btn = currentItem.querySelector('.mw-mc-swipe-delete');
                if (btn) btn.remove();
            }
            currentItem = null;
        }, { passive: true });
    }

    async function deleteExpenseById(id) {
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'delete', csrf_token: CSRF, id: id }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            haptic('save');
            mobileToast('Expense deleted');
            loadExpenses(1);
            loadStats();
        } catch(e) {
            haptic('error');
            mobileToast('Delete failed: ' + e.message, true);
        }
    }

    // Init swipe-delete after DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSwipeDelete);
    } else {
        setTimeout(initSwipeDelete, 100);
    }

    function mobileToast(msg, isError) {
        var toast = document.getElementById('mobileExpenseToast');
        var textEl = document.getElementById('mobileExpenseToastText');
        if (!toast || !textEl) return;
        textEl.textContent = msg;
        toast.className = 'mw-mc-expense-toast mw-mc-expense-toast-show' + (isError ? ' mw-mc-expense-toast-error' : '');
        clearTimeout(toast._hideTimer);
        toast._hideTimer = setTimeout(function() {
            toast.classList.remove('mw-mc-expense-toast-show');
        }, isError ? 5000 : 2800);
    }

    // Update mobile stats from the stats API
    function updateMobileStats(stats) {
        var el;
        el = document.getElementById('mobileStatTotal');
        if (el && stats.total_amount !== undefined) el.textContent = '$' + parseFloat(stats.total_amount).toFixed(0);
        el = document.getElementById('mobileStatCount');
        if (el && stats.total_count !== undefined) el.textContent = stats.total_count;
        el = document.getElementById('mobileStatDrafts');
        if (el && stats.draft_count !== undefined) el.textContent = stats.draft_count;
        el = document.getElementById('mobileStatSent');
        if (el && stats.forwarded_count !== undefined) el.textContent = stats.forwarded_count;
    }

    // ── Lightbox ─────────────────────────────────────────────────
    window.openLightbox = function(src) {
        if (!src) return;
        var currentZoom = 1;
        var currentRotation = 0;

        var overlay = document.createElement('div');
        overlay.className = 'mw-receipt-lightbox';
        overlay.innerHTML =
            '<div class="mw-lightbox-toolbar">' +
                '<button class="mw-lightbox-btn" onclick="event.stopPropagation();lbZoom(0.25)" title="Zoom in (+ key)">+</button>' +
                '<button class="mw-lightbox-btn" onclick="event.stopPropagation();lbZoom(-0.25)" title="Zoom out (- key)">&minus;</button>' +
                '<button class="mw-lightbox-btn" onclick="event.stopPropagation();lbRotate()" title="Rotate (R key)">&#8635;</button>' +
                '<a class="mw-lightbox-btn" href="' + src + '" download title="Download">&#8681;</a>' +
                '<button class="mw-lightbox-btn mw-lightbox-close-btn" onclick="event.stopPropagation();closeLightbox()">&times;</button>' +
            '</div>' +
            '<img src="' + src + '" alt="Receipt" class="mw-lightbox-img" id="lightboxImg">';

        overlay.addEventListener('click', function(e) {
            if (e.target === overlay) closeLightbox();
        });

        document.body.appendChild(overlay);

        // Pinch-to-zoom support
        var lastPinchDist = 0;
        overlay.addEventListener('touchstart', function(e) {
            if (e.touches.length === 2) {
                var dx = e.touches[0].pageX - e.touches[1].pageX;
                var dy = e.touches[0].pageY - e.touches[1].pageY;
                lastPinchDist = Math.sqrt(dx * dx + dy * dy);
            }
        }, { passive: true });
        overlay.addEventListener('touchmove', function(e) {
            if (e.touches.length === 2) {
                var dx = e.touches[0].pageX - e.touches[1].pageX;
                var dy = e.touches[0].pageY - e.touches[1].pageY;
                var dist = Math.sqrt(dx * dx + dy * dy);
                if (lastPinchDist > 0) {
                    var diff = (dist - lastPinchDist) * 0.005;
                    currentZoom = Math.max(0.5, Math.min(5, currentZoom + diff));
                    applyTransform();
                }
                lastPinchDist = dist;
            }
        }, { passive: true });

        function applyTransform() {
            var img = document.getElementById('lightboxImg');
            if (img) img.style.transform = 'scale(' + currentZoom + ') rotate(' + currentRotation + 'deg)';
        }

        window.lbZoom = function(delta) {
            currentZoom = Math.max(0.5, Math.min(5, currentZoom + delta));
            applyTransform();
        };

        window.lbRotate = function() {
            currentRotation = (currentRotation + 90) % 360;
            applyTransform();
        };

        window.closeLightbox = function() {
            overlay.remove();
            document.removeEventListener('keydown', keyHandler);
            delete window.lbZoom;
            delete window.lbRotate;
            delete window.closeLightbox;
        };

        var keyHandler = function(e) {
            if (e.key === 'Escape') closeLightbox();
            else if (e.key === '+' || e.key === '=') lbZoom(0.25);
            else if (e.key === '-' || e.key === '_') lbZoom(-0.25);
            else if (e.key === 'r' || e.key === 'R') lbRotate();
        };
        document.addEventListener('keydown', keyHandler);
    };

    // ── Line Items ──────────────────────────────────────────────
    window.toggleLineItems = function(prefix) {
        var list = document.getElementById(prefix + 'LineItemsList');
        if (list) list.style.display = list.style.display === 'none' ? 'block' : 'none';
    };

    // ── Review-panel line items (pre-save, editable on both cards) ────
    // Every item keeps `ocr_name` (what the parser produced), and the review card can
    // rename it, flag it `removed` ("not an item") or add a `manual` row. The save
    // payload carries all three so ReceiptLearning records them as per-vendor lessons.
    function normalizeReviewLineItems(items) {
        return (items || []).map(function(li) {
            var copy = Object.assign({}, li);
            if (copy.ocr_name === undefined || copy.ocr_name === null) copy.ocr_name = copy.name || '';
            copy.removed = !!copy.removed;
            copy.manual  = !!copy.manual;
            return copy;
        });
    }

    function lineItemsMetaFromParsed(p) {
        return {
            quality:   p.line_items_quality || 'none',
            items_sum: p.items_sum != null ? parseFloat(p.items_sum) : null,
            subtotal:  p.subtotal != null && p.subtotal !== '' ? parseFloat(p.subtotal) : (p.total != null ? parseFloat(p.total) : null),
            source:    p.line_items_source || null,
            escalated: !!p.escalation_reason,
        };
    }

    function reviewLineItemsSum(items) {
        return (items || []).reduce(function(s, li) {
            if (li.removed) return s;
            return s + (parseFloat(li.amount || li.line_total || 0) || 0);
        }, 0);
    }

    function lineItemsMetaHtml(items, meta) {
        if (!meta) return '';
        var parts = [];
        if (meta.source === 'llm') parts.push('<span class="badge bg-info text-dark">AI extracted — please verify</span>');
        else if (meta.source === 'vision' && meta.escalated) parts.push('<span class="badge bg-light text-muted border">Re-read with Vision</span>');
        var sum = reviewLineItemsSum(items);
        if (meta.subtotal != null && meta.subtotal > 0 && items && items.some(function(li){ return !li.removed; })) {
            var tol = Math.max(0.05, meta.subtotal * 0.01);
            if (Math.abs(sum - meta.subtotal) > tol) {
                parts.push('<span class="text-warning"><i data-feather="alert-triangle" style="width:12px;height:12px;"></i> Items total $' + sum.toFixed(2) + ' ≠ subtotal $' + meta.subtotal.toFixed(2) + ' — a line may be missing or mis-read</span>');
            } else {
                parts.push('<span class="text-success"><i data-feather="check" style="width:12px;height:12px;"></i> Items add up to the subtotal</span>');
            }
        }
        return parts.join(' &nbsp; ');
    }

    function reviewItemsArray(scope) {
        return scope === 'mobile' ? (window.currentMobileLineItems || []) : (window.currentReviewLineItems || []);
    }

    window.reviewLiRename = function(scope, idx, value) {
        var arr = reviewItemsArray(scope);
        if (!arr[idx]) return;
        arr[idx].name = value;
        // Desktop renames live in the input; mobile re-renders (prompt-based)
        if (scope === 'mobile') renderMobileReviewLineItems();
    };

    window.reviewLiToggleRemoved = function(scope, idx) {
        var arr = reviewItemsArray(scope);
        if (!arr[idx]) return;
        if (arr[idx].manual && !arr[idx].removed) {
            // A manual row being removed just disappears — nothing to teach
            arr.splice(idx, 1);
        } else {
            arr[idx].removed = !arr[idx].removed;
        }
        if (scope === 'mobile') renderMobileReviewLineItems(); else renderDesktopReviewLineItems();
    };

    window.reviewLiAdd = function(scope) {
        var name = prompt('Item name (as printed on the receipt)');
        if (!name || !name.trim()) return;
        var amt = prompt('Line total ($)', '');
        var arr = reviewItemsArray(scope);
        arr.push({ name: name.trim(), ocr_name: '', manual: true, removed: false, amount: (parseFloat(amt) || 0).toFixed(2), quantity: 1, unit_price: null, sku_raw: null, product_id: null });
        if (scope === 'mobile') { window.currentMobileLineItems = arr; renderMobileReviewLineItems(); }
        else { window.currentReviewLineItems = arr; renderDesktopReviewLineItems(); }
    };

    window.reviewLiPromptRename = function(scope, idx) {
        var arr = reviewItemsArray(scope);
        if (!arr[idx]) return;
        var v = prompt('Item name', arr[idx].name || '');
        if (v !== null && v.trim()) reviewLiRename(scope, idx, v.trim());
    };

    function renderDesktopReviewLineItems() {
        var items = window.currentReviewLineItems || [];
        var rvLiSection = document.getElementById('rvLineItemsSection');
        if (!rvLiSection) return;
        var active = items.filter(function(li) { return !li.removed; }).length;
        document.getElementById('rvLineItemsCount').textContent = active;
        var table = document.getElementById('rvLineItemsList').querySelector('table');
        table.innerHTML = renderLineItemsTable(items, false, 'review');
        var meta = document.getElementById('rvLineItemsMeta');
        if (meta) meta.innerHTML = lineItemsMetaHtml(items, window.currentReviewLineItemsMeta);
        document.getElementById('rvLineItemsList').style.display = 'block';
        rvLiSection.style.display = 'block';
        if (window.feather) feather.replace();
    }

    function renderMobileReviewLineItems() {
        var items = window.currentMobileLineItems || [];
        var mLiSection = document.getElementById('mobileLineItemsSection');
        var mLiList = document.getElementById('mobileLineItemsList');
        var mLiCount = document.getElementById('mobileLineItemsCount');
        var mMeta = document.getElementById('mobileLineItemsMeta');
        if (!mLiSection || !mLiList) return;
        var active = items.filter(function(li) { return !li.removed; }).length;
        if (mLiCount) mLiCount.textContent = active;
        mLiList.innerHTML = items.map(function(item, idx) {
            var amt = parseFloat(item.amount || item.line_total || 0);
            var qty = parseFloat(item.quantity || 1);
            var qtyLabel = qty > 1 ? ' <small class="text-muted">x' + qty + '</small>' : '';
            var linked = item.product_id ? ' <span class="mw-mc-expense-line-item-linked" title="Auto-linked to a CRM product">⛓</span>' : '';
            return '<div class="mw-mc-expense-line-item' + (item.removed ? ' mw-mc-expense-line-item-removed' : '') + (item.manual ? ' mw-mc-expense-line-item-manual' : '') + '">' +
                '<button type="button" class="mw-mc-expense-line-item-name" onclick="reviewLiPromptRename(\'mobile\', ' + idx + ')" title="Tap to rename">' + esc(item.name) + qtyLabel + linked + '</button>' +
                '<span class="mw-mc-expense-line-item-amt' + (amt < 0 ? ' mw-mc-expense-line-item-neg' : '') + '">$' + amt.toFixed(2) + '</span>' +
                '<button type="button" class="mw-mc-expense-line-item-x" onclick="reviewLiToggleRemoved(\'mobile\', ' + idx + ')" aria-label="' + (item.removed ? 'Restore item' : 'Not an item') + '">' + (item.removed ? '↩' : '✕') + '</button>' +
            '</div>';
        }).join('') +
        '<button type="button" class="mw-mc-expense-line-item-add" onclick="reviewLiAdd(\'mobile\')">+ Add missed item</button>';
        if (mMeta) mMeta.innerHTML = lineItemsMetaHtml(items, window.currentMobileLineItemsMeta);
        mLiSection.style.display = 'block';
        if (window.feather) feather.replace();
    }

    function reviewLineItemsPayload(scope) {
        return reviewItemsArray(scope).map(function(li) {
            return {
                name: li.name || 'Unknown',
                ocr_name: li.ocr_name || '',
                removed: !!li.removed,
                manual: !!li.manual,
                quantity: li.quantity || 1,
                unit_price: li.unit_price || null,
                line_total: li.amount || li.line_total || 0,
                sku_raw: li.sku_raw || null,
                product_id: li.product_id || null,
            };
        });
    }

    // What this receipt's items don't account for: subtotal (or total − GST − PST) less the lines. Only in the edit
    // modal, for someone who can add items. A pick from the vendor's list then fills it (Tim 2026-11-06,
    // ExpenseLineItemService::remainderLine).
    function _liGap(items) {
        if (!document.querySelector('.mw-add-item-btn')) return 0;
        var v = function (id) { return parseFloat((document.getElementById(id) || {}).value) || 0; };
        var sub = v('expAmount') > 0 ? v('expAmount') : v('expTotal') - v('expGst') - v('expPst');
        var sum = (items || []).reduce(function (a, i) { return a + (i.removed ? 0 : parseFloat(i.line_total || i.amount || 0)); }, 0);
        var gap = Math.round((sub - sum) * 100) / 100;
        return gap >= 0.01 ? gap : 0;
    }
    function _liGapRow(gap, none) {
        var vName = ((document.getElementById('expVendorSearch') || {}).value || '').trim();
        return '<tr class="mw-li-gap"><td colspan="6"><span>' + (none ? 'No items read' : '$' + gap.toFixed(2) + ' of this receipt has no item') +
            '</span> <button type="button" class="btn btn-sm btn-outline-primary mw-li-gap-btn" onclick="showAddLineItemRow()">' +
            esc(vName ? 'Pick from ' + vName + '\u2019s list' : 'Pick from the list') + '</button></td></tr>';
    }

    function renderLineItemsTable(items, stored, editableScope) {
        window._currentLineItems = items || [];
        if (!items || !items.length) {
            if (!editableScope && _liGap([]) > 0) return _liGapRow(_liGap([]), true);
            var emptyMsg = '<tr><td colspan="5" class="text-muted text-center py-2" style="font-size:.8rem;">No items detected — use <strong>Rescan</strong> or <strong>+ Add Item</strong></td></tr>';
            if (editableScope) {
                emptyMsg += '<tr><td colspan="5" class="text-center py-1"><button type="button" class="btn btn-sm btn-outline-secondary mw-li-add-btn" onclick="reviewLiAdd(\'' + editableScope + '\')">+ Add missed item</button></td></tr>';
            }
            return emptyMsg;
        }
        var hasQty = items.some(function(i) { return i.quantity && parseFloat(i.quantity) !== 1; });
        var hasUp  = items.some(function(i) { return i.unit_price && parseFloat(i.unit_price) > 0; });

        var header = '<tr class="mw-li-header"><th>Item</th>';
        if (hasQty) header += '<th class="text-center">Qty</th>';
        if (hasUp)  header += '<th class="text-end">Unit $</th>';
        header += '<th class="text-end">Total</th>';
        header += '<th class="text-center">Your product</th>';  // Always show: the business's own product, not the supplier catalogue
        header += '<th></th>';                                  // Edit/Delete col
        header += '</tr>';

        var rows = items.map(function(item, idx) {
            var total = parseFloat(item.line_total || item.amount || 0);
            var qty   = parseFloat(item.quantity || 1);
            var up    = item.unit_price ? parseFloat(item.unit_price) : null;
            var totalClass = total < 0 ? 'text-danger' : '';
            var liId  = item.id || '';
            var editable = !!editableScope && !liId;

            var row = '<tr data-li-id="' + liId + '"' + (item.removed ? ' class="mw-li-removed"' : '') + '>';
            if (editable) {
                row += '<td><input type="text" class="form-control form-control-sm mw-li-name-input" value="' + esc(item.name || '') + '" ' +
                       (item.removed ? 'disabled ' : '') +
                       'oninput="reviewLiRename(\'' + editableScope + '\', ' + idx + ', this.value)" title="Edit the item name — corrections teach the parser">';
                if (item.sku_raw) row += ' <small class="text-muted">(' + esc(item.sku_raw) + ')</small>';
                if (item.manual) row += ' <span class="badge bg-light text-muted border" style="font-size:.65rem;">added</span>';
                if (item.name_source === 'learned') row += ' <span class="badge bg-light text-success border" style="font-size:.65rem;" title="Renamed from a learned correction">learned</span>';
                row += '</td>';
            } else {
                row += '<td>' + esc(item.name);
                if (item.sku_raw) row += ' <small class="text-muted">(' + esc(item.sku_raw) + ')</small>';
                if (item.is_adjustment) row += ' <span class="badge bg-light text-muted border" style="font-size:.65rem;">adjustment</span>';
                row += '</td>';
            }
            if (hasQty) row += '<td class="text-center">' + (qty !== 1 ? qty : '') + '</td>';
            if (hasUp)  row += '<td class="text-end">'  + (up ? '$' + up.toFixed(2) : '') + '</td>';
            row += '<td class="text-end ' + totalClass + '">';
            var origUp = item.original_unit_price ? parseFloat(item.original_unit_price) : null;
            if (origUp) {
                var origTotal = origUp * qty;
                if (origTotal > total) {
                    row += '<span class="text-muted text-decoration-line-through" style="font-size:.75rem;margin-right:4px;">$' + origTotal.toFixed(2) + '</span>';
                }
            }
            row += '$' + total.toFixed(2) + '</td>';

            // Product link column — always present
            row += '<td class="text-center" style="min-width:90px;">';
            if (item.is_adjustment) {
                row += '<span class="text-muted" style="font-size:.7rem;">n/a</span>';
            } else if (item.product_id) {
                var autoTitle = item.product_source ? ' (auto-linked by ' + esc(item.product_source) + ')' : '';
                row += '<span class="badge bg-success mw-li-product-badge" title="' + esc(item.product_name || '') + autoTitle + '">' + esc(item.product_name || (editable ? 'Auto-linked' : 'Linked')) + '</span>';
                if (liId) row += ' <button type="button" class="btn btn-link btn-sm p-0 mw-li-unlink" onclick="unlinkProduct(' + liId + ')" title="Unlink">&times;</button>';
            } else if (liId) {
                row += '<button type="button" class="btn btn-outline-secondary btn-sm mw-li-link" style="font-size:.7rem;padding:1px 6px;" onclick="showProductSearch(' + liId + ', this)">Link</button>';
            } else {
                row += '<span class="text-muted" style="font-size:.75rem;">Save first</span>';
            }
            row += '</td>';

            // Edit/Delete column — stored items get edit/delete; pre-save items get "not an item"
            row += '<td class="text-center text-nowrap">';
            if (liId) row += '<button type="button" class="btn btn-link btn-sm p-0 me-1" onclick="editLineItemRow(' + liId + ', this)" title="Edit"><i data-feather="edit-2" style="width:12px;height:12px;"></i></button>';
            if (liId) row += '<button type="button" class="btn btn-link btn-sm p-0 text-danger" onclick="deleteLineItem(' + liId + ')" title="Remove"><i data-feather="trash-2" style="width:12px;height:12px;"></i></button>';
            if (editable) row += '<button type="button" class="btn btn-link btn-sm p-0 ' + (item.removed ? 'text-success' : 'text-danger') + '" onclick="reviewLiToggleRemoved(\'' + editableScope + '\', ' + idx + ')" title="' + (item.removed ? 'Restore' : 'Not an item — teaches the parser to skip this line') + '"><i data-feather="' + (item.removed ? 'rotate-ccw' : 'x') + '" style="width:12px;height:12px;"></i></button>';
            row += '</td>';

            row += '</tr>';
            return row;
        }).join('');

        if (editableScope) {
            rows += '<tr><td colspan="6" class="text-start py-1"><button type="button" class="btn btn-sm btn-outline-secondary mw-li-add-btn" onclick="reviewLiAdd(\'' + editableScope + '\')">+ Add missed item</button></td></tr>';
        } else if (_liGap(items) > 0) {
            rows += _liGapRow(_liGap(items), false);
        }

        // Saved lines of the open receipt: their shared-catalogue link, filled in after the table is drawn.
        if (stored && !editableScope && typeof window.mwCatalogFill === 'function') setTimeout(window.mwCatalogFill, 0);
        return header + rows;
    }


    // ── Shared catalogue on each saved line (ReceiptCatalogService, 2026-10-19) ─────
    // Penny links lines by herself (a learned SKU / wording, an exact name); a likely product is asked
    // as "Is this …?"; nothing alike → "Add to catalogue". Each answer teaches her the vendor's wording.
    var mwCatFamilies = [], mwCatCanDecide = false, mwCatSeq = 0;
    function mwCatHow(m) { return m === 'alias' ? 'Penny knew it' : (m === 'exact' ? 'matched by name' : (m === 'added' ? 'added by you' : 'confirmed')); }
    function mwCatMoney(v) { return '$' + Number(v || 0).toFixed(2); }
    function mwCatUnit(v, label) { return v == null || !label ? '' : ' ($' + Number(v).toFixed(2) + esc(label.substring(1)) + ')'; }
    // Which link is which: the supplier catalogue (shared, what the supplier sells) vs the business's own product (what is sold or stocked).
    function mwCatOwn(id, o) {
        var pre = '<div class="mw-li-own">Your product: ';
        if (!o) return '';
        if (o.state === 'linked') return pre + '<strong>' + esc(o.name) + '</strong> <span class="text-success" aria-label="linked">&#10003; linked</span></div>';
        if (!mwCatCanDecide && o.state === 'suggested') return pre + '<span class="text-muted">' + esc(o.name) + '? (the office can confirm)</span></div>';
        if (o.state === 'suggested') {
            return pre + '<strong>' + esc(o.name) + '</strong>? <button type="button" class="btn btn-outline-success btn-sm py-0 px-2" data-cat-act="own-yes" data-cat-product="' + o.product_id + '">Link</button></div>';
        }
        return pre + '<span class="text-muted">not linked</span> <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="showProductSearch(' + id + ', this)">Link</button></div>';
    }
    function mwCatCell(id, c) {
        if (!c || !c.eligible) return '';
        var h = '<div class="mw-li-cat small mt-1" data-cat-line="' + id + '">';
        if (c.product) {
            h += 'Supplier catalogue: <strong>' + esc(c.product.name) + '</strong> <span class="text-success" aria-label="matched">&#10003;</span> <span class="text-muted">(' + esc(mwCatHow(c.match)) + ')</span>'
               + (mwCatCanDecide ? ' <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-cat-act="find">change</button>' : '')
               + ' <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-cat-act="history" data-cat-product="' + c.product.id + '">price history</button>';
            h += mwCatOwn(id, c.own);
            if (c.hint) {
                h += '<div class="mw-li-hint">Last paid ' + mwCatMoney(c.hint.last.price) + ' at ' + esc(c.hint.last.vendor) + ' (' + esc(c.hint.last.date) + ')'
                   + mwCatUnit(c.hint.last.per_unit_value, c.hint.last.per_unit_label) + ' · cheapest ' + mwCatMoney(c.hint.cheapest.price) + ' at ' + esc(c.hint.cheapest.vendor)
                   + mwCatUnit(c.hint.cheapest.per_unit_value, c.hint.cheapest.per_unit_label) + '</div>';
            }
        } else if (!mwCatCanDecide) {
            return '';
        } else if (c.suggested) {
            h += 'Is this <strong>' + esc(c.suggested.name) + '</strong>? '
               + '<button type="button" class="btn btn-outline-success btn-sm py-0 px-2" data-cat-act="yes" data-cat-product="' + c.suggested.id + '">Yes</button> '
               + '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-cat-act="no">No</button> '
               + '<button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-cat-act="find">another one</button>';
        } else {
            h += (c.match === 'none' ? '<span class="text-muted">Not in the catalogue.</span> ' : '')
               + '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-cat-act="add">Add to catalogue</button> '
               + '<button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-cat-act="find">find it</button>';
        }
        return h + '<div data-cat-panel></div></div>';
    }
    function mwCatPaint(lines) {
        var table = document.getElementById('expLineItemsTable');
        if (!table || !lines) return;
        Object.keys(lines).forEach(function (id) {
            var row = table.querySelector('tr[data-li-id="' + id + '"]');
            if (!row || !row.cells[0]) return;
            var old = row.cells[0].querySelector('.mw-li-cat');
            if (old) old.remove();
            row.cells[0].insertAdjacentHTML('beforeend', mwCatCell(id, lines[id]));
            var el = row.cells[0].querySelector('.mw-li-cat');
            if (el) el._cat = lines[id];
        });
    }
    window.mwCatalogFill = function () {
        var id = parseInt((document.getElementById('expenseId') || {}).value || '0', 10);
        if (!id) return;
        fetch('/crm/api/expenses.php?action=catalog_lines&id=' + id, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (d && d.success && d.ready) { mwCatFamilies = d.families || []; mwCatCanDecide = !!d.can_decide; mwCatPaint(d.lines); } })
            .catch(function () { /* the table stands without it */ });
    };
    async function mwCatPost(body) {
        return withCSRFRetry(async function () {
            var r = await fetch('/crm/api/expenses.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
                                                          body: JSON.stringify(Object.assign({ csrf_token: CSRF }, body)) });
            var j = await r.json();
            if (!j.success) throw new Error(j.error || j.message || 'Not saved');
            return j;
        });
    }
    document.addEventListener('click', async function (ev) {
        var b = ev.target.closest('[data-cat-act]');
        if (!b) return;
        var box = b.closest('.mw-li-cat');
        if (!box) return;
        var line = parseInt(box.getAttribute('data-cat-line'), 10), act = b.getAttribute('data-cat-act');
        var panel = box.querySelector('[data-cat-panel]'), c = box._cat || {};
        if (act === 'history') {
            panel.innerHTML = '<div class="mw-li-hint mt-1">Loading price history…</div>';
            fetch('/crm/api/expenses.php?action=catalog_price_history&product_id=' + encodeURIComponent(b.getAttribute('data-cat-product')), { credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    var rows = (d && d.by_vendor) || [];
                    var body = rows.map(function (x) {
                        var per = x.cheapest_per_unit == null ? '—' : '$' + Number(x.cheapest_per_unit).toFixed(2) + esc((x.per_unit_label || '').substring(1));
                        return '<tr><td>' + esc(x.vendor) + '</td><td>' + mwCatMoney(x.last_price) + '<div class="mw-li-hint">' + esc(x.last_date) + '</div></td>'
                            + '<td>' + mwCatMoney(x.cheapest_price) + '</td><td>' + per + '</td><td>' + Number(x.count || 0) + '</td></tr>';
                    }).join('');
                    panel.innerHTML = '<div class="mw-li-history"><table class="table table-sm mb-1"><thead><tr><th>Vendor</th><th>Last paid</th><th>Cheapest</th><th>Per unit</th><th>Times bought</th></tr></thead><tbody>'
                        + (body || '<tr><td colspan="5" class="text-muted">No other purchases yet.</td></tr>')
                        + '</tbody></table><button type="button" class="btn btn-link btn-sm p-0" data-cat-act="close">Close</button></div>';
                }).catch(function () { panel.innerHTML = '<div class="text-danger mt-1">Price history could not be loaded.</div>'; });
            return;
        }
        if (act === 'close') { panel.innerHTML = ''; return; }
        if (act === 'find') {
            panel.innerHTML = '<div class="d-flex mt-1 mw-li-cat-fields"><input type="search" class="form-control form-control-sm" data-cat-q placeholder="Search the catalogue" aria-label="Search the catalogue"></div><div data-cat-results></div>';
            var q = panel.querySelector('[data-cat-q]'), t = null;
            q.value = (c.add && c.add.name) || '';
            var run = function () {
                var my = ++mwCatSeq, out = panel.querySelector('[data-cat-results]');
                fetch('/crm/api/expenses.php?action=catalog_search&q=' + encodeURIComponent(q.value), { credentials: 'same-origin', cache: 'no-store' })
                    .then(function (r) { return r.json(); })
                    .catch(function () { return { results: [], failed: true }; })
                    .then(function (d) {
                        if (my !== mwCatSeq || !out.isConnected) return;               // an older search answering late
                        if (d && d.failed) { out.innerHTML = '<div class="text-danger mt-1">The search failed — try again.</div>'; return; }
                        var res = (d && d.results) || [];
                        panel.querySelector('[data-cat-results]').innerHTML = res.length ? res.map(function (x) {
                            return '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 mt-1 me-1" data-cat-act="pick" data-cat-product="' + x.id + '">' + esc(x.name) + '</button>';
                        }).join('') : '<div class="text-muted mt-1">Nothing like that yet — use Add to catalogue.</div>';
                    });
            };
            q.addEventListener('input', function () { clearTimeout(t); t = setTimeout(run, 300); });
            q.focus(); if (q.value) run();
            return;
        }
        if (act === 'add') {
            var opts = mwCatFamilies.map(function (f) { return '<option value="' + esc(f.slug) + '"' + (c.add && c.add.family === f.slug ? ' selected' : '') + '>' + esc(f.name) + '</option>'; }).join('');
            var size = (c.add && c.add.size) || {}, units = ['l', 'ml', 'kg', 'g', 'm', 'cm', 'pc'];
            var unitOpts = units.map(function (u) { return '<option value="' + u + '"' + (size.unit === u ? ' selected' : '') + '>' + u + '</option>'; }).join('');
            panel.innerHTML = '<div class="d-flex flex-wrap mt-1 mw-li-cat-fields">'
                + '<input type="text" class="form-control form-control-sm mw-li-cat-name" data-cat-name aria-label="Product name" value="' + esc((c.add && c.add.name) || '') + '">'
                + '<input type="text" class="form-control form-control-sm mw-li-cat-brand" data-cat-brand aria-label="Brand (optional)" placeholder="Brand (optional)">'
                + '<select class="form-control form-control-sm mw-li-cat-family" data-cat-family aria-label="Kind of product">' + opts + '</select>'
                + '<input type="number" min="0" step="0.001" class="form-control form-control-sm mw-li-cat-size" data-cat-size-qty aria-label="Package size" placeholder="Size" value="' + esc(size.qty == null ? '' : size.qty) + '">'
                + '<select class="form-control form-control-sm mw-li-cat-unit" data-cat-size-unit aria-label="Package size unit">' + unitOpts + '</select>'
                + '<button type="button" class="btn btn-success btn-sm" data-cat-act="save">Add</button></div>';
            var nm = panel.querySelector('[data-cat-name]');
            if (nm) nm.focus();
            return;
        }
        var body = { line_id: line };
        if (act === 'own-yes') { body.action = 'own_product_confirm'; body.product_id = parseInt(b.getAttribute('data-cat-product'), 10); }
        else if (act === 'yes' || act === 'pick') { body.action = 'catalog_confirm'; body.product_id = parseInt(b.getAttribute('data-cat-product'), 10); }
        else if (act === 'no') body.action = 'catalog_dismiss';
        else if (act === 'save') {
            body.action = 'catalog_add';
            body.name = (panel.querySelector('[data-cat-name]') || {}).value || '';
            body.brand = (panel.querySelector('[data-cat-brand]') || {}).value || '';
            body.family = (panel.querySelector('[data-cat-family]') || {}).value || '';
            body.size_qty = (panel.querySelector('[data-cat-size-qty]') || {}).value || '';
            body.size_unit = (panel.querySelector('[data-cat-size-unit]') || {}).value || '';
        } else return;
        if (box.getAttribute('data-busy') === '1') return;             // Yes and No can't both go
        box.setAttribute('data-busy', '1');
        var all = box.querySelectorAll('button');
        Array.prototype.forEach.call(all, function (x) { x.disabled = true; });
        try {
            var d = await mwCatPost(body);
            if (act === 'own-yes') {                                   // the Your product column and this line both change: redraw the receipt
                if (typeof mwToast === 'function' && d.product) mwToast('Linked to ' + d.product.name + ' — the next line like it will link itself');
                var expId = parseInt((document.getElementById('expenseId') || {}).value || '0', 10);
                if (expId) editExpense(expId);
                return;
            }
            mwCatPaint(d.lines);
            if (typeof mwToast === 'function' && d.product) mwToast('Catalogue: ' + d.product.name + ' — Penny will link it by herself next time');
        } catch (e) {
            box.removeAttribute('data-busy');
            Array.prototype.forEach.call(all, function (x) { x.disabled = false; });
            alert('Error: ' + e.message);
        }
    });

    // ── Product Linking ──────────────────────────────────────────
    var activePopover = null;

    window.showProductSearch = function(lineItemId, btn) {
        closeProductPopover();
        var pop = document.createElement('div');
        pop.className = 'mw-product-search-popover';
        pop.innerHTML = '<input type="text" class="form-control form-control-sm" placeholder="Search products..." autofocus>' +
            '<div class="mw-product-search-results"></div>';
        pop.dataset.liId = lineItemId;

        // Position near the button
        btn.parentNode.style.position = 'relative';
        btn.parentNode.appendChild(pop);
        activePopover = pop;

        var input = pop.querySelector('input');
        var results = pop.querySelector('.mw-product-search-results');
        var debounce;

        input.addEventListener('input', function() {
            clearTimeout(debounce);
            var q = this.value.trim();
            if (q.length < 2) { results.innerHTML = ''; return; }
            debounce = setTimeout(async function() {
                try {
                    var r = await fetch('/crm/products/api-products.php?action=list-products&search=' + encodeURIComponent(q));
                    var d = await r.json();
                    if (d.success && d.products && d.products.length) {
                        results.innerHTML = d.products.slice(0, 8).map(function(p) {
                            return '<div class="mw-product-search-item" data-pid="' + p.id + '">' +
                                esc(p.name) +
                                (p.sku ? ' <small class="text-muted">' + esc(p.sku) + '</small>' : '') +
                                (p.track_inventory == 1 ? ' <small class="text-success">(tracked)</small>' : '') +
                            '</div>';
                        }).join('');
                        results.querySelectorAll('.mw-product-search-item').forEach(function(el) {
                            el.addEventListener('click', function() {
                                linkProduct(lineItemId, parseInt(this.dataset.pid));
                            });
                        });
                    } else {
                        results.innerHTML = '<div class="text-muted small p-2">No products found</div>';
                    }
                } catch(e) { results.innerHTML = ''; }
            }, 250);
        });

        input.focus();

        // Close on outside click
        setTimeout(function() {
            document.addEventListener('click', closeOnOutsideClick);
        }, 10);
    };

    function closeOnOutsideClick(e) {
        if (activePopover && !activePopover.contains(e.target)) {
            closeProductPopover();
        }
    }

    function closeProductPopover() {
        if (activePopover) {
            activePopover.remove();
            activePopover = null;
        }
        document.removeEventListener('click', closeOnOutsideClick);
    }

    async function linkProduct(lineItemId, productId) {
        closeProductPopover();
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'link_product',
                    csrf_token: CSRF,
                    line_item_id: lineItemId,
                    product_id: productId,
                }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            // Refresh the edit modal to show updated link
            var expId = document.getElementById('expenseId').value;
            if (expId) editExpense(parseInt(expId));
        } catch(e) { alert('Link failed: ' + e.message); }
    }

    window.unlinkProduct = async function(lineItemId) {
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'link_product',
                    csrf_token: CSRF,
                    line_item_id: lineItemId,
                    product_id: null,
                }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            var expId = document.getElementById('expenseId').value;
            if (expId) editExpense(parseInt(expId));
        } catch(e) { alert('Unlink failed: ' + e.message); }
    };

    // ── Rescan from Review Panel (re-OCR before saving) ────────────
    // Uses the expense API's rescan action against the already-saved expense.
    // Falls back to re-invoking the intake endpoint if the expense isn't saved yet.
    window.rescanFromReview = async function() {
        var mediaId = document.getElementById('intakeMediaId').value;
        if (!mediaId) return;
        var btn = document.getElementById('rvRescanBtn');
        var origHtml = btn ? btn.innerHTML : '';
        if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status"></span> Scanning…'; }
        try {
            // Re-POST to receipt-intake with existing media_id to re-run OCR pipeline
            var formData = new FormData();
            formData.append('csrf_token', CSRF);
            formData.append('rescan_media_id', mediaId);
            var r = await fetch('/crm/api/receipt-intake.php', { method: 'POST', body: formData });
            var d = await r.json();
            if (!d.success) throw new Error(d.error || 'Rescan failed');

            // Update OCR badge
            var statusEl = document.getElementById('ocrStatusBadge');
            if (d.ocr_available && d.ocr_text) {
                var srcLabel = d.ocr_source === 'tesseract' ? ' (local)' : d.ocr_source === 'vision' ? ' (AI)' : '';
                statusEl.innerHTML = '<span class="badge bg-success">OCR extracted' + srcLabel + '</span>';
            }

            // Re-fill form fields (only blank fields — don't clobber manual edits)
            var p = d.parsed || {};
            var s = d.suggestions || {};
            if (p.date    && !document.getElementById('rvDate').value)   { document.getElementById('rvDate').value   = safeDate(p.date); document.getElementById('rvDate').dispatchEvent(new Event('input', { bubbles: true })); document.getElementById('rvDate').dispatchEvent(new Event('change', { bubbles: true })); }
            if (p.total   && !document.getElementById('rvTotal').value)  document.getElementById('rvTotal').value  = p.total;
            if (p.gst     && !document.getElementById('rvGst').value)    document.getElementById('rvGst').value    = p.gst;
            if (p.subtotal && !document.getElementById('rvAmount').value) document.getElementById('rvAmount').value = p.subtotal;
            if (s.vendor_name && !document.getElementById('rvVendorSearch').value) {
                document.getElementById('rvVendorSearch').value = s.vendor_name;
                document.getElementById('rvVendorId').value    = s.vendor_id || '';
            }
            if (s.accounting_category && !document.getElementById('rvAcctCategory').value)
                document.getElementById('rvAcctCategory').value = s.accounting_category;

            // Update stored OCR text
            document.getElementById('intakeOcrText').value   = d.ocr_text || '';
            document.getElementById('intakeOcrParsed').value = d.parsed ? JSON.stringify(d.parsed) : '';

            // Refresh line items in review panel
            var lineItems = (p.line_items) ? p.line_items : [];
            window.currentReviewLineItems = lineItems;
            var liSection = document.getElementById('rvLineItemsSection');
            var liList    = document.getElementById('rvLineItemsList');
            if (lineItems.length > 0 && liSection && liList) {
                document.getElementById('rvLineItemsCount').textContent = lineItems.length;
                liList.querySelector('table').innerHTML = renderLineItemsTable(lineItems, false);
                liSection.style.display = 'block';
            }
            if (window.feather) feather.replace();

            if (btn) {
                btn.innerHTML = '<i data-feather="check" style="width:12px;height:12px;margin-right:3px;"></i> Updated';
                btn.classList.replace('btn-outline-secondary', 'btn-outline-success');
                if (window.feather) feather.replace();
                setTimeout(function() {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                    btn.classList.replace('btn-outline-success', 'btn-outline-secondary');
                    if (window.feather) feather.replace();
                }, 2500);
            }
        } catch(err) {
            alert('Rescan failed: ' + err.message);
            if (btn) { btn.disabled = false; btn.innerHTML = origHtml; if (window.feather) feather.replace(); }
        }
    };

    // ── Rescan Receipt ──────────────────────────────────────────────
    window.rescanReceipt = async function() {
        var expId = document.getElementById('expenseId').value;
        if (!expId) return;
        var btn = document.getElementById('expRescanBtn');
        var origHtml = btn ? btn.innerHTML : '';
        if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status"></span> Scanning…'; }
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'rescan', csrf_token: CSRF, expense_id: parseInt(expId) }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error || 'Rescan failed');

            var msg = 'Rescan complete';
            if (d.ocr_source) msg += ' (via ' + d.ocr_source + ')';

            // Apply parsed suggestions to the form
            if (d.parsed) {
                var p = d.parsed;
                if (p.date)    { var df = document.getElementById('expDate');   if(df && !df.value) { df.value = p.date; df.dispatchEvent(new Event('input', { bubbles: true })); df.dispatchEvent(new Event('change', { bubbles: true })); } }
                if (p.total)   { var tf = document.getElementById('expTotal');  if(tf && !tf.value) tf.value = p.total; }
                if (p.gst)     { var gf = document.getElementById('expGst');    if(gf && !gf.value) gf.value = p.gst; }
                if (p.subtotal){ var sf = document.getElementById('expAmount'); if(sf && !sf.value) sf.value = p.subtotal; }
            }
            if (d.suggestions && d.suggestions.accounting_category) {
                var cf = document.getElementById('expAcctCategory');
                if (cf && !cf.value) cf.value = d.suggestions.accounting_category;
            }
            // Stored amounts that couldn't be true (negative subtotal, tax ≥ total) were replaced by
            // this read on the server (ExpenseRescanService::amountRepair) — show them.
            if (d.amounts_repaired && d.amounts_repaired.after) {
                var fix = d.amounts_repaired.after;
                [['expAmount', 'amount'], ['expGst', 'gst_amount'], ['expPst', 'pst_amount']].forEach(function (m) {
                    var f = document.getElementById(m[0]);
                    if (f && fix[m[1]] != null) { f.value = Number(fix[m[1]]).toFixed(2); f.dispatchEvent(new Event('input', { bubbles: true })); }
                });
                msg += ' · amounts corrected';
            }
            // Penny's read follows the rescan (re-read on the server when she had one open).
            loadPennyRead(parseInt(expId));

            // Update line items table — items are now persisted server-side,
            // so render with stored=true to show Link buttons immediately
            var lineItems = (d.parsed && d.parsed.line_items) ? d.parsed.line_items : [];
            var isStored  = d.line_items_stored || false;
            var tableEl   = document.getElementById('expLineItemsTable');
            var countEl   = document.getElementById('expLineItemsCount');
            var liSection = document.getElementById('expLineItemsSection');
            if (tableEl) tableEl.innerHTML = renderLineItemsTable(lineItems, isStored);
            if (countEl) countEl.textContent = lineItems.length || '0';
            if (liSection) liSection.style.display = 'block';

            // Show a brief success badge on the button
            var itemLabel = lineItems.length ? ' · ' + lineItems.length + ' item' + (lineItems.length !== 1 ? 's' : '') : '';
            if (btn) {
                btn.innerHTML = '<i data-feather="check" style="width:12px;height:12px;margin-right:3px;"></i> Done' + itemLabel;
                btn.classList.replace('btn-outline-secondary', 'btn-outline-success');
                if (window.feather) feather.replace();
                setTimeout(function() {
                    btn.innerHTML = origHtml;
                    btn.disabled = false;
                    btn.classList.replace('btn-outline-success', 'btn-outline-secondary');
                    if (window.feather) feather.replace();
                }, 3000);
            } else {
                if (window.feather) feather.replace();
            }
        } catch(err) {
            alert('Rescan error: ' + err.message);
            if (btn) { btn.disabled = false; btn.innerHTML = origHtml; if(window.feather) feather.replace(); }
        }
    };

    // ── Add Line Item (manual) ──────────────────────────────────────
    // ── Smart Add Item Panel ─────────────────────────────────────────

    function _aipClearFields() {
        ['newItemName','newItemQty','newItemUnitPrice','newItemTotal'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.value = id === 'newItemQty' ? '1' : '';
        });
        var badge = document.getElementById('expAipBadge');
        if (badge) badge.style.display = 'none';
        document.querySelectorAll('.mw-aip-chip.is-selected').forEach(function(c) { c.classList.remove('is-selected'); });
    }

    window.showAddLineItemRow = function() {
        var panel = document.getElementById('expAddItemPanel');
        if (!panel) return;
        panel.style.display = 'block';
        _aipClearFields();
        var searchEl = document.getElementById('expAipSearch');
        if (searchEl) {
            searchEl.value = '';
            var vName = ((document.getElementById('expVendorSearch') || {}).value || '').trim();
            searchEl.placeholder = vName ? 'Search ' + vName + ' items\u2026' : 'Search products\u2026';
            searchEl.focus();
        }

        var vendorId = parseInt((document.getElementById('expVendorId') || {}).value) || 0;
        var catalog = document.getElementById('expAipCatalog');
        if (catalog) { catalog.innerHTML = ''; catalog.style.display = 'none'; }
        // This vendor's usual items show at once; nothing else until something is typed.
        if (vendorId) _aipLoadProducts(vendorId, '');
    };

    window.cancelAddLineItem = function() {
        var panel = document.getElementById('expAddItemPanel');
        if (panel) panel.style.display = 'none';
        _aipClearFields();
    };

    // The picker's list (ExpenseLookupService::vendorItemSuggestions via ?action=item_suggestions):
    // this vendor's usual items first (past receipt lines + SKU memory, by how often / how lately),
    // then its catalogue, other CRM products only on a typed search (Chevron #355, 2026-10-13 —
    // a gas-station coffee was offered Crusher Dust and Road Base).
    var _aipSeq = 0;
    async function _aipLoadProducts(vendorId, q) {
        var catalog = document.getElementById('expAipCatalog');
        if (!catalog) return;
        var seq = ++_aipSeq;
        try {
            var r = await fetch('/crm/api/expenses.php?action=item_suggestions&vendor_id=' + (vendorId || 0) +
                                '&q=' + encodeURIComponent(q || ''), { credentials: 'same-origin', cache: 'no-store' });
            var d = await r.json();
            if (seq !== _aipSeq || !d.success) return;
            _aipRenderGroups(d, q || '');
        } catch(e) { /* silent — free-text entry still works */ }
    }

    function _aipRenderGroups(d, q) {
        var catalog = document.getElementById('expAipCatalog');
        if (!catalog) return;
        var vName = ((document.getElementById('expVendorSearch') || {}).value || '').trim();
        var chip = function (name, price, unit) {
            var p = parseFloat(price) || 0;
            return '<button type="button" class="mw-aip-chip"' +
                ' data-name="' + escHtml(name || '') + '" data-unit="' + escHtml(unit || '') + '"' +
                ' data-price="' + escHtml(p ? p.toFixed(2) : '') + '" onclick="selectAipChip(this)">' + escHtml(name) +
                (p ? ' <span class="mw-aip-chip-price">$' + p.toFixed(2) + (unit ? '/' + escHtml(unit) : '') + '</span>' : '') +
                '</button>';
        };
        var html = '';
        if ((d.usual || []).length) {
            html += '<div class="mw-aip-cat-label">' + escHtml(vName ? 'Usual at ' + vName : 'Usual items') + '</div><div class="mw-aip-chips">';
            d.usual.forEach(function (i) { html += chip(i.name, i.price, ''); });
            html += '</div>';
        }
        if ((d.catalogue || []).length) {
            html += '<div class="mw-aip-cat-label">' + escHtml(vName ? vName + ' catalogue' : 'Catalogue') + '</div><div class="mw-aip-chips">';
            d.catalogue.forEach(function (p) { html += chip(p.name, p.price_per_unit, p.unit); });
            html += '</div>';
        }
        if ((d.other || []).length) {
            html += '<div class="mw-aip-cat-label">Other products</div><div class="mw-aip-chips">';
            d.other.forEach(function (p) { html += chip(p.name, null, ''); });
            html += '</div>';
        }
        if (!html) {
            if (!q) { catalog.innerHTML = ''; catalog.style.display = 'none'; return; }
            html = '<div class="mw-aip-no-products">No matches \u2014 type a custom name below.</div>';
        }
        catalog.innerHTML = html;
        catalog.style.display = 'block';
    }

    window.selectAipChip = function(chipEl) {
        var name  = chipEl.dataset.name  || '';
        var price = parseFloat(chipEl.dataset.price) || 0;

        // Fill form fields then commit immediately \u2014 no extra button click needed
        var nameEl = document.getElementById('newItemName');
        var qtyEl  = document.getElementById('newItemQty');
        var upEl   = document.getElementById('newItemUnitPrice');
        var totEl  = document.getElementById('newItemTotal');

        if (nameEl) nameEl.value = name;
        if (qtyEl)  qtyEl.value  = '1';
        if (upEl)   upEl.value   = price ? price.toFixed(2) : '';
        // What the items don't yet account for goes on this line (the server works out amount and quantity);
        // a receipt that already adds up gets one at the list price, as before.
        var fill = _liGap(window._currentLineItems) > 0;
        if (totEl)  totEl.value  = fill ? '' : (price ? price.toFixed(2) : '');

        commitAddLineItem(fill);
    };

    // Wire search input
    var _aipGlobalTimer = null;
    (function() {
        var searchEl = document.getElementById('expAipSearch');
        if (!searchEl) return;
        searchEl.addEventListener('input', function() {
            var q = searchEl.value.trim();
            var vendorId = parseInt((document.getElementById('expVendorId') || {}).value) || 0;

            // Mirror typed text into name field so free-text entry works
            var nameEl = document.getElementById('newItemName');
            if (nameEl && !document.querySelector('.mw-aip-chip.is-selected')) {
                nameEl.value = q;
            }

            // Vendor: its usual items + catalogue filtered as you type; other CRM products join
            // only from 2 characters. No vendor: CRM products from 2 characters, as before.
            clearTimeout(_aipGlobalTimer);
            if (!vendorId && q.length < 2) {
                var catalog = document.getElementById('expAipCatalog');
                if (catalog) { catalog.innerHTML = ''; catalog.style.display = 'none'; }
                return;
            }
            _aipGlobalTimer = setTimeout(function() { _aipLoadProducts(vendorId, q); }, 200);
        });
    }());

    window.commitAddLineItem = async function(fillRemainder) {
        fillRemainder = fillRemainder === true;
        var expId = document.getElementById('expenseId').value;
        if (!expId) return;
        var name = (document.getElementById('newItemName').value || '').trim();
        if (!name) { document.getElementById('newItemName').focus(); return; }
        var qty  = parseFloat(document.getElementById('newItemQty').value) || 1;
        var up   = document.getElementById('newItemUnitPrice').value;
        var tot  = document.getElementById('newItemTotal').value;
        // Auto-calc total if blank (not when the server fills what the items don't yet account for)
        if (!tot && up && !fillRemainder) tot = (parseFloat(up) * qty).toFixed(2);

        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'add_line_item',
                    csrf_token: CSRF,
                    expense_id: parseInt(expId),
                    name: name,
                    quantity: qty,
                    unit_price: up || null,
                    line_total: tot || null,
                    fill_remainder: fillRemainder,
                }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            // Reload modal to show new item with Link button
            editExpense(parseInt(expId));
        } catch(err) { alert('Could not add item: ' + err.message); }
    };

    window.deleteLineItem = async function(lineItemId) {
        if (!confirm('Remove this line item?')) return;
        var expId = document.getElementById('expenseId').value;
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'delete_line_item', csrf_token: CSRF, line_item_id: lineItemId }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            if (expId) editExpense(parseInt(expId));
        } catch(err) { alert('Delete failed: ' + err.message); }
    };

    // ── Edit an existing line item in place ───────────────────────
    // The table's Qty/Unit-$ columns are conditionally rendered
    // (hasQty/hasUp above), so instead of swapping individual <td>s we
    // replace the whole row with one wide cell holding a small form —
    // same input styling as the Add Item panel.
    window.editLineItemRow = function(lineItemId, btn) {
        var tr = btn.closest('tr');
        var table = tr.closest('table');
        var headerCells = table.querySelector('.mw-li-header');
        var colCount = headerCells ? headerCells.children.length : 5;
        var item = (window._currentLineItems || []).find(function(i) { return i.id == lineItemId; }) || {};
        var qty = item.quantity != null ? item.quantity : 1;
        var up = item.unit_price != null ? item.unit_price : '';
        var tot = item.line_total != null ? item.line_total : (item.amount != null ? item.amount : '');

        tr.innerHTML = '<td colspan="' + colCount + '">' +
            '<div class="mw-add-item-row" style="border:none;margin:0;padding:0;">' +
                '<input type="text" class="form-control form-control-sm" id="editLiName_' + lineItemId + '" placeholder="Item name" value="' + esc(String(item.name || '')).replace(/"/g, '&quot;') + '">' +
                '<input type="number" class="form-control form-control-sm" id="editLiQty_' + lineItemId + '" placeholder="Qty" min="0.001" step="0.001" value="' + qty + '" style="width:70px;">' +
                '<input type="number" class="form-control form-control-sm" id="editLiUp_' + lineItemId + '" placeholder="$/unit" min="0" step="0.01" value="' + up + '" style="width:80px;">' +
                '<input type="number" class="form-control form-control-sm" id="editLiTotal_' + lineItemId + '" placeholder="Total" min="0" step="0.01" value="' + tot + '" style="width:80px;">' +
                '<button type="button" class="btn btn-sm btn-success" onclick="commitEditLineItem(' + lineItemId + ')"><i data-feather="check" style="width:12px;height:12px;"></i></button>' +
                '<button type="button" class="mw-modal-close" onclick="cancelEditLineItem()" title="Cancel"><i data-feather="x"></i></button>' +
            '</div>' +
        '</td>';
        if (window.feather) feather.replace();
        var nameEl = document.getElementById('editLiName_' + lineItemId);
        if (nameEl) nameEl.focus();
    };

    window.cancelEditLineItem = function() {
        var expId = document.getElementById('expenseId').value;
        if (expId) editExpense(parseInt(expId));
    };

    window.commitEditLineItem = async function(lineItemId) {
        var nameEl = document.getElementById('editLiName_' + lineItemId);
        var name = (nameEl.value || '').trim();
        if (!name) { nameEl.focus(); return; }
        var qty = parseFloat(document.getElementById('editLiQty_' + lineItemId).value) || 1;
        var up  = document.getElementById('editLiUp_' + lineItemId).value;
        var tot = document.getElementById('editLiTotal_' + lineItemId).value;
        if (!tot && up) tot = (parseFloat(up) * qty).toFixed(2);

        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'update_line_item',
                    csrf_token: CSRF,
                    line_item_id: lineItemId,
                    name: name,
                    quantity: qty,
                    unit_price: up || null,
                    line_total: tot || null,
                }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            var expId = document.getElementById('expenseId').value;
            if (expId) editExpense(parseInt(expId));
        } catch(err) { alert('Could not update item: ' + err.message); }
    };

    // ── GST Math Auto-fix ─────────────────────────────────────────
    window.autoFixGstMath = function(prefix) {
        var amt = parseFloat(document.getElementById(prefix + 'Amount').value) || 0;
        var total = parseFloat(document.getElementById(prefix + 'Total').value) || 0;
        var pstEl = document.getElementById(prefix + 'Pst');
        var pst = pstEl ? (parseFloat(pstEl.value) || 0) : 0;
        var recyclingEl = document.getElementById(prefix + 'RecyclingTax');
        var recyclingTax = recyclingEl ? (parseFloat(recyclingEl.value) || 0) : 0;
        // Recalculate GST as total - subtotal - pst - recycling tax
        var gst = Math.max(0, total - amt - pst - recyclingTax);
        document.getElementById(prefix + 'Gst').value = gst.toFixed(2);
        var warn = document.getElementById(prefix + 'GstMathWarning');
        if (warn) warn.style.display = 'none';
    };

    // ── Fuel Section Toggle ──────────────────────────────────────
    function toggleFuelSection(prefix, category) {
        var section = document.getElementById(prefix + 'FuelSection');
        if (!section) return;
        section.style.display = (category && category.toLowerCase() === 'fuel') ? 'block' : 'none';
    }

    function calcFuelEconomy() {
        var start = parseInt(document.getElementById('expOdometerStart')?.value) || 0;
        var end = parseInt(document.getElementById('expOdometerEnd')?.value) || 0;
        var litres = parseFloat(document.getElementById('expFuelLitres')?.value) || 0;
        var calcEl = document.getElementById('expFuelCalc');
        if (!calcEl) return;

        if (start > 0 && end > start) {
            var distance = end - start;
            document.getElementById('expFuelDistance').textContent = distance.toLocaleString();
            if (litres > 0) {
                var economy = (litres / (distance / 100)).toFixed(1);
                document.getElementById('expFuelEconomy').textContent = economy;
            } else {
                document.getElementById('expFuelEconomy').textContent = '—';
            }
            calcEl.style.display = 'block';
        } else {
            calcEl.style.display = 'none';
        }
    }

    // ── Job Margin Loading ──────────────────────────────────────
    async function loadJobMargin(jobId) {
        var section = document.getElementById('expMarginSection');
        var content = document.getElementById('expMarginContent');
        if (!section || !content) return;
        try {
            var r = await fetch('/crm/api/expenses.php?action=job_margin&plan_id=' + jobId);
            var d = await r.json();
            if (d.success && d.margin) {
                content.innerHTML = buildMarginHtml(d.margin);
                section.style.display = 'block';
            }
        } catch(e) { /* non-critical */ }
    }

    function buildMarginHtml(m) {
        var matPct = parseFloat(m.material_margin_pct || 0);
        var matClass = matPct >= 20 ? 'success' : matPct >= 0 ? 'warning' : 'danger';
        var matPctLabel = m.material_margin_pct !== null
            ? (matPct >= 0 ? '+' : '') + matPct.toFixed(1) + '% margin'
            : 'No quote data';

        // Header row: overall margin badge
        var html = '<div class="mw-margin-header">';
        if (m.quote_number) {
            html += '<span class="mw-margin-plan-label"><i data-feather="file-text" style="width:12px;height:12px;"></i> ' + esc(m.plan_title || 'Job') + '</span>';
            html += '<a href="/crm/quotes/view.php?id=' + (m.plan_id || '') + '" class="mw-margin-quote-link" target="_blank">' + esc(m.quote_number) + '</a>';
        }
        html += '<span class="badge bg-' + matClass + ' ms-auto">' + matPctLabel + '</span>';
        html += '</div>';

        // Materials breakdown bar
        if (m.quoted_materials > 0) {
            var fillPct = Math.min((parseFloat(m.actual_materials) / parseFloat(m.quoted_materials)) * 100, 120);
            var barClass = fillPct > 100 ? 'bg-danger' : fillPct > 80 ? 'bg-warning' : 'bg-success';
            html += '<div class="mw-margin-bar-wrap">';
            html += '<div class="mw-margin-bar-label"><span>Materials: $' + parseFloat(m.actual_materials).toFixed(2) + ' spent</span><span>Quoted: $' + parseFloat(m.quoted_materials).toFixed(2) + '</span></div>';
            html += '<div class="progress mw-margin-bar"><div class="progress-bar ' + barClass + '" style="width:' + Math.min(fillPct, 100) + '%;"></div></div>';
            html += '</div>';
        }

        // Category breakdown table (only if there's data)
        var rows = [];
        if (parseFloat(m.actual_fuel || 0) > 0)     rows.push(['Fuel',           m.actual_fuel]);
        if (parseFloat(m.actual_disposal || 0) > 0) rows.push(['Disposal/Dump',  m.actual_disposal]);
        if (parseFloat(m.actual_tools || 0) > 0)    rows.push(['Tools/Equipment', m.actual_tools]);

        if (rows.length) {
            html += '<table class="mw-margin-breakdown-table">';
            rows.forEach(function(row) {
                html += '<tr><td>' + esc(row[0]) + '</td><td class="text-end">$' + parseFloat(row[1]).toFixed(2) + '</td></tr>';
            });
            html += '<tr class="mw-margin-breakdown-total"><td>Total Expenses</td><td class="text-end fw-bold">$' + parseFloat(m.actual_total).toFixed(2) + '</td></tr>';
            html += '</table>';
        }

        // Expense count footnote
        if (m.expense_count > 0) {
            html += '<p class="mw-margin-footnote">' + m.expense_count + ' expense' + (m.expense_count === 1 ? '' : 's') + ' recorded on this job</p>';
        }

        return html;
    }

    // ── Budget Variance ────────────────────────────────────────
    async function loadBudgetVariance() {
        try {
            var r = await fetch('/crm/api/expenses.php?action=budget_status');
            var d = await r.json();
            if (!d.success || !d.budgets || !d.budgets.length) return;

            var cardsEl = document.getElementById('budgetCards');
            if (!cardsEl) return;

            cardsEl.innerHTML = d.budgets.map(function(b) {
                var pct = parseFloat(b.pct || 0);
                var isNoBudget = b.status === 'no_budget';
                var barClass = b.status === 'critical' ? 'bg-danger' : b.status === 'warning' ? 'bg-warning' : isNoBudget ? 'bg-secondary' : 'bg-success';
                var spentLabel = '$' + parseFloat(b.spent || 0).toFixed(0);
                var budgetLabel = isNoBudget ? '<span class="text-muted" style="font-size:0.7rem;">no limit</span>' : ('/ $' + parseFloat(b.budget).toFixed(0));
                return '<div class="col-md-3 col-6 mb-2">' +
                    '<div class="card mw-budget-card">' +
                        '<div class="card-body py-2 px-3">' +
                            '<div class="d-flex justify-content-between align-items-center">' +
                                '<small class="text-muted">' + esc(b.category) + '</small>' +
                                '<small class="fw-bold">' + spentLabel + ' ' + budgetLabel + '</small>' +
                            '</div>' +
                            (isNoBudget
                                ? '<div class="mt-1" style="height:6px;background:#e9ecef;border-radius:3px;"><div style="width:100%;height:100%;background:#6c757d;border-radius:3px;opacity:0.4;"></div></div>'
                                : '<div class="progress mt-1" style="height:6px;"><div class="progress-bar ' + barClass + '" style="width:' + Math.min(pct, 100) + '%;"></div></div>'
                            ) +
                        '</div>' +
                    '</div>' +
                '</div>';
            }).join('');

            cardsEl.style.display = 'flex';
        } catch(e) { /* non-critical */ }
    }

    // ── CSV Export ──────────────────────────────────────────────
    window.exportCSV = function() {
        var params = new URLSearchParams({ format: 'csv' });
        var dateFrom = document.getElementById('filterDateFrom').value;
        var dateTo = document.getElementById('filterDateTo').value;
        var cat = document.getElementById('filterCategory').value;
        var status = document.getElementById('filterStatus').value;
        var search = document.getElementById('filterSearch').value;
        if (dateFrom) params.set('date_from', dateFrom);
        if (dateTo) params.set('date_to', dateTo);
        if (cat) params.set('category', cat);
        if (status) params.set('status', status);
        if (search) params.set('search', search);
        window.location.href = '/crm/api/expense-export.php?' + params;
    };

    // ── Approvals Tab ──────────────────────────────────────────
    async function loadApprovals() {
        try {
            var r = await fetch('/crm/api/expenses.php?action=pending_approval');
            var d = await r.json();
            if (!d.success) return;

            // Update badge count
            var badge = document.getElementById('approvalBadgeCount');
            if (badge) {
                if (d.total > 0) {
                    badge.textContent = d.total;
                    badge.style.display = 'inline';
                } else {
                    badge.style.display = 'none';
                }
            }

            var tbody = document.getElementById('approvalsTableBody');
            if (!tbody) return;

            if (!d.expenses.length) {
                tbody.innerHTML = '<tr><td colspan="8" class="text-center py-4 text-muted">No expenses awaiting approval</td></tr>';
                return;
            }

            tbody.innerHTML = d.expenses.map(function(e) {
                var vendorName = e.vendor_name || e.vendor_name_raw || '—';
                var score = parseInt(e.anomaly_score) || 0;
                var scoreClass = score > 30 ? 'danger' : score > 15 ? 'warning' : 'info';
                var flags = (e.anomaly_flags || '').split(',').filter(Boolean);
                var flagsHtml = flags.map(function(f) {
                    return '<span class="badge bg-light text-dark border me-1">' + esc(f.trim()) + '</span>';
                }).join('');

                return '<tr>' +
                    '<td>' + e.expense_date + '</td>' +
                    '<td>' + esc(vendorName) + '</td>' +
                    '<td><small>' + esc(e.accounting_category || '—') + '</small></td>' +
                    '<td class="text-end fw-bold">$' + parseFloat(e.total).toFixed(2) + '</td>' +
                    '<td><span class="badge bg-' + scoreClass + '">' + score + '</span></td>' +
                    '<td>' + flagsHtml + '</td>' +
                    '<td><small>' + esc(e.created_by_name || '—') + '</small></td>' +
                    '<td class="text-end text-nowrap">' +
                        '<button class="btn btn-sm btn-outline-success me-1" onclick="approveExpense(' + e.id + ')" title="Approve"><i data-feather="check" style="width:14px;height:14px;"></i></button>' +
                        '<button class="btn btn-sm btn-outline-danger me-1" onclick="showRejectModal(' + e.id + ')" title="Reject"><i data-feather="x" style="width:14px;height:14px;"></i></button>' +
                        '<button class="btn btn-sm btn-outline-primary" onclick="editExpense(' + e.id + ')" title="View"><i data-feather="eye" style="width:14px;height:14px;"></i></button>' +
                    '</td>' +
                '</tr>';
            }).join('');

            if (window.feather) feather.replace();
        } catch(e) { console.error('loadApprovals', e); }
    }

    window.approveExpense = async function(id) {
        // Penny's approve window: her face, her brain, and what this approval teaches her (penny-approve.js).
        var ok = window.MwPennyApprove ? await window.MwPennyApprove.confirm(id) : confirm('Approve this expense?');
        if (!ok) return false;
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'approve', csrf_token: CSRF, id: id }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            loadApprovals();
            loadExpenses(currentPage);
            return true;
        } catch(e) { alert('Error: ' + e.message); return false; }
    };

    // ── Emailed Receipts — pending review panel ───────────────────
    async function submitReceiptInbox(btn, payload) {
        var row = btn.closest('.mw-ri-row');
        var btns = row.querySelectorAll('button');
        btns.forEach(function(b){ b.disabled = true; });
        try {
            var body = new URLSearchParams(Object.assign({ csrf_token: CSRF }, payload));
            var r = await fetch('/crm/api/receipt-inbox-confirm.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
            });
            var d = await r.json();
            if (!d.ok) throw new Error(d.message || 'Failed');
            // Remove the row; update the count badge; refresh the expenses list.
            row.remove();
            var card = document.getElementById('receipt-inbox');
            var countEl = card ? card.querySelector('.mw-ri-count') : null;
            if (countEl) {
                var n = Math.max(0, parseInt(countEl.textContent, 10) - 1);
                countEl.textContent = n;
                if (n === 0 && card) card.remove();
            }
            if (typeof loadExpenses === 'function') loadExpenses(currentPage);
        } catch(e) {
            alert('Error: ' + e.message);
            btns.forEach(function(b){ b.disabled = false; });
        }
    }

    window.approveReceiptInbox = function(btn) {
        var row = btn.closest('.mw-ri-row');
        submitReceiptInbox(btn, {
            action: 'approve',
            expense_id: row.getAttribute('data-expense-id'),
            vendor_id: (row.querySelector('.mw-ri-vendor') || {}).value || '',
            expense_date: (row.querySelector('.mw-ri-date') || {}).value || '',
            total: (row.querySelector('.mw-ri-total') || {}).value || '',
            gst_amount: (row.querySelector('.mw-ri-gst') || {}).value || '',
            pst_amount: (row.querySelector('.mw-ri-pst') || {}).value || '',
            accounting_category: (row.querySelector('.mw-ri-category') || {}).value || '',
        });
    };

    window.dismissReceiptInbox = function(btn) {
        if (!confirm('Dismiss this emailed receipt? It will not be added to your books.')) return;
        var row = btn.closest('.mw-ri-row');
        submitReceiptInbox(btn, { action: 'dismiss', expense_id: row.getAttribute('data-expense-id') });
    };

    window.showRejectModal = function(id) {
        document.getElementById('rejectExpenseId').value = id;
        document.getElementById('rejectReason').value = '';
        $('#rejectModal').modal('show');
    };

    window.confirmReject = async function() {
        var id = document.getElementById('rejectExpenseId').value;
        var reason = document.getElementById('rejectReason').value.trim();
        if (!reason) { alert('Please enter a reason'); return; }
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'reject', csrf_token: CSRF, id: parseInt(id), rejection_reason: reason }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error);
            $('#rejectModal').modal('hide');
            loadApprovals();
            loadExpenses(currentPage);
        } catch(e) { alert('Error: ' + e.message); }
    };

    // ── Team Score Widget ─────────────────────────────────────────
    async function loadTeamScoreWidget() {
        var widget = document.getElementById('mw-team-score-widget');
        if (!widget) return;
        try {
            var r = await fetch('/crm/api/gamification.php?action=leaderboard');
            var d = await r.json();
            if (!d.success || !d.leaderboard || !d.leaderboard.length) return;

            // Find which team the current user belongs to
            var userId = <?php echo (int)($user['id'] ?? 0); ?>;
            var myTeam = null;

            // Get the current user's team membership
            var tr = await fetch('/crm/api/gamification.php?action=teams');
            var td = await tr.json();
            if (td.success) {
                (td.teams || []).forEach(function(t) {
                    (t.members || []).forEach(function(m) {
                        if (m.id === userId) myTeam = t;
                    });
                });
            }

            if (!myTeam) return; // User not on any team — hide widget

            // Find this team in the leaderboard
            var myEntry = d.leaderboard.find(function(e) { return e.team_id === myTeam.id; });
            if (!myEntry) return;

            var score     = Math.round(parseFloat(myEntry.total_score || 0));
            var rank      = myEntry.rank || '—';
            var rankLabel = rank === 1 ? '🥇 #1' : rank === 2 ? '🥈 #2' : rank === 3 ? '🥉 #3' : '#' + rank;
            var rankClass = rank === 1 ? 'bg-warning text-dark' : rank <= 3 ? 'bg-secondary' : 'bg-light text-dark';

            document.getElementById('mw-tsw-name').textContent  = myEntry.team_name || myTeam.name;
            document.getElementById('mw-tsw-score').textContent = score;
            var rankEl = document.getElementById('mw-tsw-rank');
            rankEl.textContent  = rankLabel;
            rankEl.className    = 'mw-tsw-rank badge ' + rankClass;

            // Colour the score by performance
            var scoreEl = document.getElementById('mw-tsw-score');
            scoreEl.style.color = score >= 80 ? 'var(--mw-lime)' : score >= 50 ? '#fbbf24' : '#ef4444';

            widget.style.display = 'flex';
        } catch(e) { /* non-critical — widget just stays hidden */ }
    }

    // ── Review Queue (Ready-to-Forward QB queue) ─────────────────
    var _reviewQueueSelected = new Set();

    async function loadReviewQueue() {
        var tbody = document.getElementById('reviewQueueBody');
        var footer = document.getElementById('reviewQueueFooter');
        var badge = document.getElementById('reviewQueueBadgeCount');
        if (!tbody) return;

        try {
            var r = await fetch('/crm/api/expenses.php?action=review_queue');
            var d = await r.json();
            if (!d.success) return;

            _reviewQueueSelected.clear();
            document.getElementById('forwardSelectedBtn').style.display = 'none';

            if (badge) {
                if (d.total > 0) { badge.textContent = d.total; badge.style.display = 'inline'; }
                else { badge.style.display = 'none'; }
            }
            if (footer) {
                footer.textContent = d.total + ' expense' + (d.total === 1 ? '' : 's') + ' ready to forward' +
                    (d.total_amount ? ' · $' + parseFloat(d.total_amount).toFixed(2) + ' total' : '');
            }

            if (!d.expenses || !d.expenses.length) {
                tbody.innerHTML = '<tr><td colspan="9" class="text-center py-5 text-muted"><i data-feather="check-circle" style="width:24px;height:24px;display:block;margin:0 auto 8px;"></i>All clear — nothing waiting to forward</td></tr>';
                if (window.feather) feather.replace();
                return;
            }

            tbody.innerHTML = d.expenses.map(function(e) {
                var vendor = esc(e.vendor_name || e.vendor_name_raw || '—');
                var jobLabel = e.job_id ? '<span class="badge bg-light text-dark border">#' + e.job_id + '</span>' : '—';
                var receiptIcon = e.receipt_media_id
                    ? '<a href="/crm/api/serve-receipt.php?id=' + e.receipt_media_id + '" target="_blank" title="View receipt"><i data-feather="image" style="width:14px;height:14px;color:var(--mw-green);"></i></a>'
                    : '<span class="text-muted" title="No receipt">—</span>';
                var savedAge = e.created_at ? '<span title="' + esc(e.created_at) + '">' + relativeTime(e.created_at) + '</span>' : '—';

                return '<tr>' +
                    '<td><input type="checkbox" class="rq-check" data-id="' + e.id + '" onchange="rqCheckChanged()"></td>' +
                    '<td>' + esc(e.expense_date || '—') + '</td>' +
                    '<td>' + vendor + '</td>' +
                    '<td><small class="text-muted">' + esc(e.accounting_category || '—') + '</small></td>' +
                    '<td>' + jobLabel + '</td>' +
                    '<td class="text-end fw-bold">$' + parseFloat(e.total).toFixed(2) + '</td>' +
                    '<td class="text-center">' + receiptIcon + '</td>' +
                    '<td><small>' + savedAge + '</small></td>' +
                    '<td class="text-end text-nowrap">' +
                        '<button class="btn btn-sm btn-outline-success me-1" onclick="forwardSingleFromQueue(' + e.id + ')" title="Forward to QB"><i data-feather="send" style="width:13px;height:13px;"></i></button>' +
                        '<button class="btn btn-sm btn-outline-primary" onclick="editExpense(' + e.id + ')" title="View"><i data-feather="eye" style="width:13px;height:13px;"></i></button>' +
                    '</td>' +
                '</tr>';
            }).join('');

            if (window.feather) feather.replace();
        } catch(e) { console.error('loadReviewQueue', e); }
    }

    window.rqToggleAll = function(checked) {
        document.querySelectorAll('.rq-check').forEach(function(cb) {
            cb.checked = checked;
            if (checked) _reviewQueueSelected.add(parseInt(cb.dataset.id));
            else _reviewQueueSelected.delete(parseInt(cb.dataset.id));
        });
        rqUpdateForwardBtn();
    };

    window.rqCheckChanged = function() {
        _reviewQueueSelected.clear();
        document.querySelectorAll('.rq-check:checked').forEach(function(cb) {
            _reviewQueueSelected.add(parseInt(cb.dataset.id));
        });
        rqUpdateForwardBtn();
    };

    function rqUpdateForwardBtn() {
        var btn = document.getElementById('forwardSelectedBtn');
        if (!btn) return;
        if (_reviewQueueSelected.size > 0) {
            btn.style.display = 'inline-flex';
            btn.innerHTML = '<i data-feather="send" style="width:14px;height:14px;"></i> Forward ' + _reviewQueueSelected.size + ' to QB';
            if (window.feather) feather.replace();
        } else {
            btn.style.display = 'none';
        }
    }

    window.forwardSelectedToQB = async function() {
        if (!_reviewQueueSelected.size) return;
        var ids = Array.from(_reviewQueueSelected);
        if (!confirm('Forward ' + ids.length + ' expense' + (ids.length === 1 ? '' : 's') + ' to QuickBooks?')) return;

        var btn = document.getElementById('forwardSelectedBtn');
        if (btn) { btn.disabled = true; btn.textContent = 'Forwarding…'; }

        try {
            // Use batch_forward — one API call for the whole batch
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'batch_forward', csrf_token: CSRF, expense_ids: ids }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error || 'Batch forward failed');
            var msg = d.sent + ' forwarded';
            if (d.failed > 0) msg += ', ' + d.failed + ' failed';
            showToast(msg, d.failed > 0 ? 'warning' : 'success');
        } catch(e) {
            alert('Error: ' + e.message);
        }

        _reviewQueueSelected.clear();
        loadReviewQueue();
        loadSendLog();
        loadExpenses(currentPage);
        loadQbStatusWidget();

        if (btn) { btn.disabled = false; btn.textContent = 'Forward Selected to QB'; }
    };

    window.forwardSingleFromQueue = async function(id) {
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'batch_forward', csrf_token: CSRF, expense_ids: [id] }),
            });
            var d = await r.json();
            if (!d.success) throw new Error(d.error || d.message);
            showToast('Forwarded to QB', 'success');
            loadReviewQueue();
            loadSendLog();
            loadExpenses(currentPage);
            loadQbStatusWidget();
        } catch(e) { alert('Error: ' + e.message); }
    };

    // QB Status Widget (loads in send-log tab area)
    window.loadQbStatusWidget = async function() {
        var el = document.getElementById('mw-qb-status-widget');
        if (!el) return;
        try {
            var r = await fetch('/crm/api/expenses.php?action=qb_status');
            var d = await r.json();
            if (!d.success) return;
            var s = d.status;
            var methodBadge = s.method === 'email'
                ? '<span class="badge bg-secondary">Email</span>'
                : '<span class="badge bg-success">API</span>';
            var connBadge = s.enabled
                ? '<span class="badge bg-success ms-1">Enabled</span>'
                : '<span class="badge bg-danger ms-1">Disabled</span>';
            el.innerHTML = [
                '<div class="d-flex align-items-center gap-3 flex-wrap">',
                '  <div><small class="text-muted d-block">Method</small>' + methodBadge + connBadge + '</div>',
                '  <div><small class="text-muted d-block">Sent (30d)</small><strong class="text-success">' + (s.sent_30d || 0) + '</strong></div>',
                '  <div><small class="text-muted d-block">Failed (30d)</small><strong class="' + (s.failed_30d > 0 ? 'text-danger' : 'text-muted') + '">' + (s.failed_30d || 0) + '</strong></div>',
                '  <div><small class="text-muted d-block">Pending</small><strong class="text-warning">' + (s.pending_count || 0) + '</strong></div>',
                s.last_sent_at ? '  <div><small class="text-muted d-block">Last sent</small><small>' + relativeTime(s.last_sent_at) + '</small></div>' : '',
                s.retry_eligible > 0 ? '  <button class="btn btn-xs btn-outline-warning ms-auto" onclick="retryFailedSends()">Retry ' + s.retry_eligible + ' failed</button>' : '',
                '</div>',
            ].join('');
        } catch(e) {}
    };

    window.retryFailedSends = async function() {
        try {
            var r = await fetch('/crm/api/expenses.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'qb_retry', csrf_token: CSRF }),
            });
            var d = await r.json();
            showToast(d.message || 'Retry complete', d.sent > 0 ? 'success' : 'info');
            loadQbStatusWidget();
            loadSendLog();
        } catch(e) { alert('Retry error: ' + e.message); }
    };

    function relativeTime(dateStr) {
        if (!dateStr) return '—';
        var diff = Math.floor((Date.now() - new Date(dateStr).getTime()) / 1000);
        if (diff < 60) return 'just now';
        if (diff < 3600) return Math.floor(diff / 60) + 'm ago';
        if (diff < 86400) return Math.floor(diff / 3600) + 'h ago';
        return Math.floor(diff / 86400) + 'd ago';
    }

    /**
     * Normalise a date string to YYYY-MM-DD for <input type="date">.
     * OCR can return dates in many formats (DD/MM/YYYY, "Feb 20 2026", etc.).
     * An invalid value on a date input triggers "did not match expected pattern".
     */
    function safeDate(raw) {
        var today = localDateYmd();
        if (!raw) return today;
        var s = String(raw).trim();

        // Already YYYY-MM-DD — validate and return
        if (/^\d{4}-\d{2}-\d{2}$/.test(s)) {
            var d = new Date(s + 'T00:00:00');
            return isNaN(d.getTime()) ? today : s;
        }

        // DD/MM/YYYY or DD-MM-YYYY
        var m = s.match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/);
        if (m) {
            var part1 = parseInt(m[1], 10), part2 = parseInt(m[2], 10), yr = m[3];
            var day, mon;
            // If first part > 12 it must be the day (DD/MM); else assume DD/MM too
            day = part1; mon = part2;
            if (mon > 12) { day = part2; mon = part1; } // swap if month > 12
            var iso = yr + '-' + String(mon).padStart(2,'0') + '-' + String(day).padStart(2,'0');
            var d2 = new Date(iso + 'T00:00:00');
            return isNaN(d2.getTime()) ? today : iso;
        }

        // Try native Date parsing as last resort ("Feb 20, 2026", "20 Feb 2026", etc.)
        var d3 = new Date(s);
        if (!isNaN(d3.getTime())) {
            return d3.toISOString().slice(0, 10);
        }

        return today;
    }

    // ── Enhanced Lightbox with Zoom/Rotate ─────────────────────
    // (Replaces the basic lightbox defined above)

    // ── Utility ──────────────────────────────────────────────────
    function esc(s) {
        if (!s) return '';
        var div = document.createElement('div');
        div.textContent = s;
        // Quotes too: esc() also fills attribute values (title="…", value="…") — review 2026-10-19.
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // ── Vendor Location Management ──────────────────────────────────────────
    var _currentVendorId = null;

    // Expose to global scope for onclick handlers
    window.mwShowAddLocation = function() {
        _currentVendorId = document.getElementById('vdVendorName')?.dataset?.vendorId;
        if (!_currentVendorId) return;
        document.getElementById('vdLocEditId').value = '';
        document.getElementById('vdLocLabel').value = '';
        document.getElementById('vdLocAddress').value = '';
        document.getElementById('vdLocCity').value = '';
        document.getElementById('vdLocPhone').value = '';
        document.getElementById('vdLocHoursWeekday').value = '';
        document.getElementById('vdLocHoursSat').value = '';
        document.getElementById('vdLocHoursSun').value = '';
        document.getElementById('vdLocNotes').value = '';
        document.getElementById('vdLocPreferred').checked = false;
        document.getElementById('vdLocLat').value = '';
        document.getElementById('vdLocLng').value = '';
        document.getElementById('vdLocationForm').style.display = '';
    };

    window.mwEditLocation = function(locId) {
        var el = document.querySelector('[data-loc-id="' + locId + '"]');
        if (!el) return;
        var loc = JSON.parse(el.dataset.loc);
        _currentVendorId = document.getElementById('vdVendorName')?.dataset?.vendorId;
        document.getElementById('vdLocEditId').value = loc.id;
        document.getElementById('vdLocLabel').value = loc.label || '';
        document.getElementById('vdLocAddress').value = loc.address || '';
        document.getElementById('vdLocCity').value = loc.city || '';
        document.getElementById('vdLocPhone').value = loc.phone || '';
        document.getElementById('vdLocHoursWeekday').value = loc.hours_weekday || '';
        document.getElementById('vdLocHoursSat').value = loc.hours_saturday || '';
        document.getElementById('vdLocHoursSun').value = loc.hours_sunday || '';
        document.getElementById('vdLocNotes').value = loc.notes || '';
        document.getElementById('vdLocPreferred').checked = loc.is_preferred == 1;
        document.getElementById('vdLocLat').value = loc.lat || '';
        document.getElementById('vdLocLng').value = loc.lng || '';
        document.getElementById('vdLocationForm').style.display = '';
    };

    window.mwCancelLocation = function() {
        document.getElementById('vdLocationForm').style.display = 'none';
    };

    // Google Places Autocomplete for vendor edit/create modal
    var _vendorAddressAcReady = false;
    var _vendorModalAcBound  = false;
    function initVendorAddressAutocomplete() {
        if (_vendorAddressAcReady) return;
        var input = document.getElementById('vendorAddress');
        if (!input) return;
        if (typeof google === 'undefined' || !google.maps || !google.maps.places) {
            setTimeout(initVendorAddressAutocomplete, 300);
            return;
        }
        var ac = new google.maps.places.Autocomplete(input, {
            types: ['address'],
            componentRestrictions: { country: ['ca'] },
            fields: ['address_components', 'geometry']
        });
        ac.addListener('place_changed', function() {
            var place = ac.getPlace();
            if (!place || !place.address_components) return;
            var street = '', city = '';
            for (var i = 0; i < place.address_components.length; i++) {
                var c = place.address_components[i];
                if (c.types.indexOf('street_number') !== -1) street = c.long_name + ' ';
                if (c.types.indexOf('route') !== -1) street += c.long_name;
                if (c.types.indexOf('locality') !== -1) city = c.long_name;
            }
            if (street.trim()) input.value = street.trim();
            var cityEl = document.getElementById('vendorCity');
            if (cityEl && city) cityEl.value = city;
            if (place.geometry && place.geometry.location) {
                var lat = place.geometry.location.lat();
                var lng = place.geometry.location.lng();
                document.getElementById('vendorLocLat').value = lat;
                document.getElementById('vendorLocLng').value = lng;
                window._vendorPlacesFired = true;
                var geoStatus = document.getElementById('vendorGeoStatus');
                if (geoStatus) {
                    geoStatus.innerHTML = '<span style="color:#2D8659">✓ Geocoded (' + lat.toFixed(4) + ', ' + lng.toFixed(4) + ')</span>';
                }
            }
        });
        _vendorAddressAcReady = true;
    }
    function bindVendorModalAc() {
        if (_vendorModalAcBound) return;
        _vendorModalAcBound = true;
        $('#vendorModal').on('shown.bs.modal', initVendorAddressAutocomplete);
    }

    // Google Places Autocomplete for vendor location address field
    function initVdLocAutocomplete() {
        var input = document.getElementById('vdLocAddress');
        if (!input) return;
        if (typeof google === 'undefined' || !google.maps || !google.maps.places) {
            setTimeout(initVdLocAutocomplete, 300);
            return;
        }
        var ac = new google.maps.places.Autocomplete(input, {
            types: ['address'],
            componentRestrictions: { country: ['ca'] },
            fields: ['address_components', 'geometry']
        });
        ac.addListener('place_changed', function() {
            var place = ac.getPlace();
            if (!place || !place.address_components) return;
            var street = '', city = '';
            for (var i = 0; i < place.address_components.length; i++) {
                var c = place.address_components[i];
                if (c.types.indexOf('street_number') !== -1) street = c.long_name + ' ';
                if (c.types.indexOf('route') !== -1) street += c.long_name;
                if (c.types.indexOf('locality') !== -1) city = c.long_name;
            }
            if (street.trim()) input.value = street.trim();
            var cityEl = document.getElementById('vdLocCity');
            if (cityEl && city) cityEl.value = city;
            if (place.geometry && place.geometry.location) {
                document.getElementById('vdLocLat').value = place.geometry.location.lat();
                document.getElementById('vdLocLng').value = place.geometry.location.lng();
            }
        });
    }
    initVdLocAutocomplete();

    window.mwSaveLocation = async function() {
        var editId = document.getElementById('vdLocEditId').value;
        var vendorId = _currentVendorId;
        if (!vendorId) return;

        var rawLat = document.getElementById('vdLocLat').value;
        var rawLng = document.getElementById('vdLocLng').value;
        var payload = {
            csrf_token: CSRF,
            label: document.getElementById('vdLocLabel').value.trim(),
            address: document.getElementById('vdLocAddress').value.trim(),
            city: document.getElementById('vdLocCity').value.trim(),
            phone: document.getElementById('vdLocPhone').value.trim(),
            hours_weekday: document.getElementById('vdLocHoursWeekday').value.trim(),
            hours_saturday: document.getElementById('vdLocHoursSat').value.trim(),
            hours_sunday: document.getElementById('vdLocHoursSun').value.trim(),
            notes: document.getElementById('vdLocNotes').value.trim(),
            is_preferred: document.getElementById('vdLocPreferred').checked ? 1 : 0,
            lat: rawLat !== '' ? parseFloat(rawLat) : null,
            lng: rawLng !== '' ? parseFloat(rawLng) : null
        };

        if (!payload.label && !payload.address) {
            alert('Please enter a label or address.');
            return;
        }

        var action, url;
        if (editId) {
            payload.action = 'update_location';
            payload.id = editId;
        } else {
            payload.action = 'add_location';
            payload.vendor_id = vendorId;
        }

        try {
            var resp = await fetch('/crm/api/vendors.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            var data = await resp.json();
            if (!data.success) throw new Error(data.error || 'Save failed');
            document.getElementById('vdLocationForm').style.display = 'none';
            // Refresh vendor detail
            openVendorDetail(vendorId);
        } catch(e) {
            if (e.message && e.message.includes('CSRF')) {
                var ok = await refreshCSRF();
                if (ok) { payload.csrf_token = CSRF; return window.mwSaveLocation(); }
            }
            alert('Error saving location: ' + e.message);
        }
    };

    // Store vendor ID when detail panel opens
    var _origOpenVendorDetail = typeof openVendorDetail === 'function' ? openVendorDetail : null;

    // Go
    // ── OCR Learning Widget ───────────────────────────────────────
    var ocrWidgetOpen = false;

    window.toggleOcrWidget = function() {
        ocrWidgetOpen = !ocrWidgetOpen;
        document.getElementById('ocrWidgetBody').style.display = ocrWidgetOpen ? 'block' : 'none';
        var chev = document.getElementById('ocrWidgetChevron');
        if (chev) chev.style.transform = ocrWidgetOpen ? 'rotate(180deg)' : '';
    };

    async function loadOcrLearning() {
        try {
            var r = await fetch('/crm/api/expenses.php?action=ocr_learning_stats');
            var d = await r.json();
            if (!d.success) return;

            var widget = document.getElementById('ocrLearningWidget');
            if (!widget) return;

            // Show widget
            widget.style.display = 'block';
            if (typeof feather !== 'undefined') feather.replace();

            if (d.total_lessons === 0) {
                document.getElementById('ocrNoData').style.display = 'block';
                return;
            }

            // Headline stats
            document.getElementById('ocrStatLessons').textContent = d.total_lessons;
            document.getElementById('ocrStatVendors').textContent = d.vendors_tracked;
            document.getElementById('ocrStatAccuracy').textContent = d.avg_accuracy !== null ? d.avg_accuracy + '%' : '—';

            // Accuracy badge in header
            if (d.avg_accuracy !== null) {
                var badge = document.getElementById('ocrAccuracyBadge');
                badge.textContent = d.avg_accuracy + '% accurate';
                badge.className = 'badge mw-ocr-badge ' + (d.avg_accuracy >= 90 ? 'mw-ocr-badge-high' : d.avg_accuracy >= 70 ? 'mw-ocr-badge-mid' : 'mw-ocr-badge-low');
                badge.style.display = '';
            }

            // Vendor accuracy bars
            var barsEl = document.getElementById('ocrVendorBars');
            if (d.vendors && d.vendors.length) {
                var html = '';
                d.vendors.forEach(function(v) {
                    var acc = v.accuracy !== null ? v.accuracy : 0;
                    var barClass = acc >= 90 ? 'mw-ocr-bar-high' : acc >= 70 ? 'mw-ocr-bar-mid' : 'mw-ocr-bar-low';
                    var label = v.accuracy !== null ? v.accuracy + '%' : 'new';
                    html += '<div class="mw-ocr-vendor-row">'
                          +   '<div class="mw-ocr-vendor-name">' + escHtml(v.name) + '</div>'
                          +   '<div class="mw-ocr-bar-wrap">'
                          +     '<div class="mw-ocr-bar ' + barClass + '" style="width:' + Math.min(100, acc) + '%"></div>'
                          +   '</div>'
                          +   '<div class="mw-ocr-vendor-pct">' + label + '</div>'
                          +   '<div class="mw-ocr-vendor-receipts">' + v.receipts + ' receipt' + (v.receipts !== 1 ? 's' : '') + '</div>'
                          + '</div>';
                });
                barsEl.innerHTML = html;
            }

            // Sparkline
            if (d.monthly && d.monthly.length > 1) {
                var maxCount = Math.max.apply(null, d.monthly.map(function(m) { return m.count; }));
                var sparkHtml = '';
                d.monthly.forEach(function(m) {
                    var h = maxCount > 0 ? Math.round((m.count / maxCount) * 36) : 4;
                    sparkHtml += '<div class="mw-ocr-spark-col">'
                               +   '<div class="mw-ocr-spark-bar" style="height:' + h + 'px;" title="' + m.label + ': ' + m.count + ' lessons"></div>'
                               +   '<div class="mw-ocr-spark-lbl">' + escHtml(m.label) + '</div>'
                               + '</div>';
                });
                document.getElementById('ocrSparkline').innerHTML = sparkHtml;
                document.getElementById('ocrSparklineWrap').style.display = 'block';
            }

        } catch(e) { /* non-critical */ }
    }

    function escHtml(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
</script>

<!-- Expense Merge Modal -->
<div class="modal fade" id="expenseMergeModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-xl" role="document">
    <div class="modal-content">
      <div class="modal-header" style="background: var(--mw-orange); color: #fff;">
        <h5 class="modal-title"><i data-feather="git-merge" style="width:18px;height:18px;"></i> Merge Duplicate Expenses</h5>
        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body" id="expMergeModalBody">
        <div class="text-center py-4">
          <div class="spinner-border text-primary" role="status"></div>
          <p class="mt-2 text-muted">Loading expense details...</p>
        </div>
      </div>
      <div class="modal-footer" id="expMergeModalFooter" style="display: none;">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-warning" id="expMergeConfirmBtn" onclick="executeExpenseMerge()">
          <i data-feather="git-merge" style="width:14px;height:14px;"></i> Merge Expenses
        </button>
      </div>
    </div>
  </div>
</div>

<?php include 'includes/appstack_footer.php'; ?>
