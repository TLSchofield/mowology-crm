<?php
/**
 * Cover page for a client's quotes — edit the words on the left, see the real PDF on the right.
 *
 *   quotes/cover.php?contact_id=N   or   quotes/cover.php?company_id=N
 *
 * One section per property with its open quote's client notes. Intro, notes and closing are editable; the
 * preview is the actual PDF (re-made as you type), and Download gives the same file. Nothing is saved.
 * Logic: QuoteCoverService (sections, form cleaning) + PdfGenerator::coverPdfBytes (the PDF).
 */
require_once dirname(__DIR__) . '/../loginAuth/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once APP_ROOT . '/Modules/Quotes/Services/QuoteCoverService.php';
requireLogin();
$user = getCurrentUser();
$db = getDB();

if (!function_exists('userHasPermission') || !userHasPermission('billing.edit')) {
    http_response_code(403);
    die('You do not have permission to make cover pages.');
}

$contactId = (int)($_GET['contact_id'] ?? 0) ?: null;
$companyId = $contactId ? null : ((int)($_GET['company_id'] ?? 0) ?: null);
if (!$contactId && !$companyId) {
    header('Location: ../clients_appstack.php');
    exit;
}

$clientName = '';
if ($contactId) {
    $st = $db->prepare('SELECT first_name, last_name FROM contacts WHERE id = ?');
    $st->execute([$contactId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    $clientName = $c ? trim($c['first_name'] . ' ' . $c['last_name']) : '';
    $backUrl = '../clients_appstack.php?action=view_contact&id=' . $contactId;
} else {
    $st = $db->prepare('SELECT company_name FROM companies WHERE id = ?');
    $st->execute([$companyId]);
    $clientName = (string)$st->fetchColumn();
    $backUrl = '../clients_appstack.php?action=view_company&id=' . $companyId;
}
if ($clientName === '') {
    header('Location: ../clients_appstack.php');
    exit;
}

$svc = new QuoteCoverService($db);
$sections = $svc->sections($contactId, $companyId);

// PDF: preview (inline, for the right-hand pane) or download. Built from what the form posted.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        die('Your session expired. Reload the page.');
    }
    $mode = ($_POST['mode'] ?? '') === 'download' ? 'download' : 'preview';
    $clean = QuoteCoverService::fromForm($_POST, $sections);
    $clean['client'] = $clientName;
    $clean['date'] = date('F j, Y');
    try {
        require_once dirname(__DIR__) . '/includes/pdf_bootstrap.php';
        require_once dirname(__DIR__) . '/includes/PdfGenerator.php';
        $bytes = (new PdfGenerator())->coverPdfBytes($clean);
    } catch (\Throwable $e) {
        error_log('quotes/cover: ' . $e->getMessage());
        http_response_code(500);
        die('Could not make the PDF just now.');
    }
    $fname = 'Quotes-' . (trim(preg_replace('/[^A-Za-z0-9]+/', '-', $clientName), '-') ?: 'client') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . ($mode === 'download' ? 'attachment' : 'inline') . '; filename="' . $fname . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, no-store');
    echo $bytes;
    exit;
}

$csrfToken = generateCSRFToken();
$intro = QuoteCoverService::defaultIntro($clientName);
$closing = QuoteCoverService::defaultClosing();
$pageTitle = 'Cover page - ' . $clientName;
$activePage = 'quotes';
?>
<?php include dirname(__DIR__) . '/includes/appstack_head.php'; ?>

          <div class="mw-page-header">
              <a href="<?php echo htmlspecialchars($backUrl); ?>" class="mw-back-link">&larr; Back to <?php echo htmlspecialchars($clientName); ?></a>
              <h1 class="h3">Cover page for <?php echo htmlspecialchars($clientName); ?></h1>
              <p class="text-muted mb-0">Edit on the left. The right is the PDF the client will get. Nothing is saved; download it when it reads right.</p>
          </div>

          <div class="mw-cover-split">
              <form method="POST" id="coverForm" class="mw-cover-edit card">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                  <input type="hidden" name="mode" value="preview">
                  <div class="card-body">
                      <label class="mw-detail-label" for="coverIntro">Opening</label>
                      <textarea id="coverIntro" name="intro" class="form-control" rows="6" maxlength="4000"><?php echo htmlspecialchars($intro); ?></textarea>

                      <h5 class="mt-4">Properties</h5>
                      <?php if (!$sections): ?>
                          <p class="text-muted">This client has no properties yet.</p>
                      <?php endif; ?>
                      <?php foreach ($sections as $s): $pid = (int)$s['property_id']; ?>
                          <div class="mw-cover-prop">
                              <label class="mw-cover-prop-head">
                                  <input type="checkbox" name="include[<?php echo $pid; ?>]" value="1" checked>
                                  <?php echo htmlspecialchars($s['heading']); ?>
                              </label>
                              <div class="text-muted mw-cover-prop-sub">
                                  <?php if ($s['quote_number'] !== ''): ?>
                                      Quote <?php echo htmlspecialchars($s['quote_number']); ?><?php echo $s['total'] !== null ? ' · $' . number_format($s['total'], 2) : ''; ?>
                                      · <a href="view.php?id=<?php echo (int)$s['quote_id']; ?>">open quote</a>
                                  <?php else: ?>
                                      No open quote for this property
                                  <?php endif; ?>
                              </div>
                              <textarea name="notes[<?php echo $pid; ?>]" class="form-control" rows="3" maxlength="5000" aria-label="Notes for <?php echo htmlspecialchars($s['heading']); ?>"><?php echo htmlspecialchars($s['notes']); ?></textarea>
                          </div>
                      <?php endforeach; ?>

                      <label class="mw-detail-label mt-3" for="coverClosing">Closing</label>
                      <textarea id="coverClosing" name="closing" class="form-control" rows="2" maxlength="1000"><?php echo htmlspecialchars($closing); ?></textarea>

                      <div class="mw-cover-actions">
                          <button type="button" class="btn btn-primary" id="coverDownload">Download PDF</button>
                          <span class="text-muted" id="coverStatus" role="status"></span>
                      </div>
                  </div>
              </form>

              <div class="mw-cover-preview card">
                  <iframe name="coverPreview" id="coverPreview" title="Cover page preview"></iframe>
              </div>
          </div>

<script>
(function () {
    var form = document.getElementById('coverForm');
    var status = document.getElementById('coverStatus');
    var timer = null;
    function submitTo(mode, target) {
        form.elements['mode'].value = mode;
        form.target = target;
        form.submit();
    }
    function preview() {
        status.textContent = 'Updating preview…';
        submitTo('preview', 'coverPreview');
    }
    document.getElementById('coverPreview').addEventListener('load', function () { status.textContent = ''; });
    form.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(preview, 700); });
    form.addEventListener('submit', function (e) { /* Enter in a field must not leave the page */ });
    document.getElementById('coverDownload').addEventListener('click', function () {
        submitTo('download', '_self');
        form.target = 'coverPreview';
    });
    preview();
})();
</script>

<?php include dirname(__DIR__) . '/includes/appstack_footer.php'; ?>
