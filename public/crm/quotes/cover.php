<?php
/**
 * Cover page for a client's quotes — edit the words on the left, see the real PDF on the right.
 *
 *   quotes/cover.php?contact_id=N   or   quotes/cover.php?company_id=N
 *
 * One section per property with its open quote's client notes. Intro, notes and closing are editable; the
 * preview is the actual PDF (re-made as you type). Download gives the same file; Save keeps it on the system as a
 * numbered version; "Email to client" saves a version and sends it with the ticked quotes' PDFs.
 * Logic: QuoteCoverService (sections, form cleaning), QuoteCoverDocumentService (save, history, email),
 * PdfGenerator::coverPdfBytes (the PDF).
 */
require_once dirname(__DIR__) . '/../loginAuth/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once APP_ROOT . '/Modules/Quotes/Services/QuoteCoverService.php';
require_once APP_ROOT . '/Modules/Quotes/Services/QuoteCoverDocumentService.php';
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
$docs = new QuoteCoverDocumentService($db);
$clientParams = $contactId ? 'contact_id=' . $contactId : 'company_id=' . $companyId;

// A saved copy, downloaded again (the file is found from the saved row, never from a path in the URL).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['download'])) {
    $row = $docs->get((int)$_GET['download']);
    $path = ($row && QuoteCoverDocumentService::belongsTo($row, $contactId, $companyId)) ? $docs->pdfPath($row) : null;
    if ($path === null) {
        http_response_code(404);
        die('That saved cover was not found.');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $row['pdf_file'] . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

// Who the email goes to by default: the first quote's own recipient (the quote contact, not the billing contact).
$defaultTo = '';
try {
    foreach ($sections as $s0) {
        if (!empty($s0['quote_id'])) {
            require_once APP_ROOT . '/Modules/Quotes/Services/QuoteService.php';
            $q0 = (new QuoteService($db))->getWithContact((int)$s0['quote_id']);
            $defaultTo = (string)(($q0 ? (new QuoteService($db))->resolveContact($q0)['email'] : '') ?? '');
            break;
        }
    }
    if ($defaultTo === '' && $contactId) {
        $ce = $db->prepare('SELECT email FROM contacts WHERE id = ?');
        $ce->execute([$contactId]);
        $defaultTo = (string)$ce->fetchColumn();
    }
} catch (\Throwable $e) { /* leave it blank, the owner types it */ }

// PDF: preview (inline, for the right-hand pane), download, or save / email (answered as JSON). Built from what the form posted.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mode = $_POST['mode'] ?? '';
    $mode = in_array($mode, ['download', 'save', 'send_check', 'send'], true) ? $mode : 'preview';
    $json = in_array($mode, ['save', 'send_check', 'send'], true);
    $reply = static function (array $data, int $code = 200): void {
        http_response_code($code);
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');
        echo json_encode($data);
        exit;
    };
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        if ($json) {
            $reply(['ok' => false, 'message' => 'Your session expired. Reload the page.'], 403);
        }
        http_response_code(403);
        die('Your session expired. Reload the page.');
    }
    $clean = QuoteCoverService::fromForm($_POST, $sections);
    $clean['client'] = $clientName;
    $clean['date'] = date('F j, Y');
    $quoteIds = QuoteCoverDocumentService::eligibleQuoteIds((array)($_POST['send_quote'] ?? []), $sections);

    if ($mode === 'send_check') {
        $to = QuoteCoverDocumentService::cleanTo((string)($_POST['send_to'] ?? ''));
        if ($to === null) {
            $reply(['ok' => false, 'message' => 'Type the email address to send to.']);
        }
        $labels = [];
        foreach ($sections as $s1) {
            if (!empty($s1['quote_id']) && in_array((int)$s1['quote_id'], $quoteIds, true)) {
                $labels[] = 'Quote ' . $s1['quote_number'] . ' - ' . $s1['heading'];
            }
        }
        $reply(['ok' => true, 'to' => $to, 'cc' => $docs->ccFor($quoteIds, $contactId, $to), 'quotes' => $labels,
                'subject' => QuoteCoverDocumentService::cleanSubject((string)($_POST['send_subject'] ?? ''), QuoteCoverDocumentService::defaultSubject($clientName))]);
    }

    try {
        require_once dirname(__DIR__) . '/includes/pdf_bootstrap.php';
        require_once dirname(__DIR__) . '/includes/PdfGenerator.php';
        $bytes = (new PdfGenerator())->coverPdfBytes($clean);
    } catch (\Throwable $e) {
        error_log('quotes/cover: ' . $e->getMessage());
        if ($json) {
            $reply(['ok' => false, 'message' => 'Could not make the PDF just now.'], 500);
        }
        http_response_code(500);
        die('Could not make the PDF just now.');
    }

    if ($json) {
        // A second send to the same address within two minutes is refused BEFORE another version is saved.
        if ($mode === 'send') {
            $toNow = QuoteCoverDocumentService::cleanTo((string)($_POST['send_to'] ?? ''));
            if ($toNow === null) {
                $reply(['ok' => false, 'message' => 'That email address does not look right.']);
            }
            if ($docs->recentSend($contactId, $companyId, $toNow)) {
                $reply(['ok' => false, 'message' => 'This was just sent to ' . $toNow . '. Wait a couple of minutes before sending it again.']);
            }
        }
        $saved = $docs->save($contactId, $companyId, $clientName, $clean, $bytes, (int)($user['id'] ?? 0) ?: null);
        if (!$saved['ok']) {
            $reply(['ok' => false, 'message' => $saved['error']]);
        }
        $out = ['ok' => true, 'id' => $saved['id'], 'version' => $saved['version'],
                'download' => 'cover.php?' . $clientParams . '&download=' . $saved['id'], 'message' => 'Saved as version ' . $saved['version'] . '.'];
        if ($mode === 'send') {
            $sent = $docs->send((int)$saved['id'], $quoteIds, (string)($_POST['send_to'] ?? ''), (string)($_POST['send_subject'] ?? ''),
                                (string)($_POST['send_message'] ?? ''), $user, $contactId, $companyId);
            $out['ok'] = $sent['ok'];
            $out['sent'] = $sent['ok'];
            $out['message'] = $sent['ok'] ? $sent['message'] . ' Saved as version ' . $saved['version'] . '.'
                                          : $sent['message'] . ' (Version ' . $saved['version'] . ' was saved.)';
        }
        $reply($out);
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
$prefill = null;   // "Open" on a saved version puts its wording back on the page
if (isset($_GET['cover_id'])) {
    $prow = $docs->get((int)$_GET['cover_id']);
    if ($prow && QuoteCoverDocumentService::belongsTo($prow, $contactId, $companyId)) {
        $prefill = QuoteCoverDocumentService::prefillFromRow($prow);
        $intro = $prefill['intro'] !== '' ? $prefill['intro'] : $intro;
        $closing = $prefill['closing'] !== '' ? $prefill['closing'] : $closing;
    }
}
$savedCovers = $docs->listForClient($contactId, $companyId);
$pageTitle = 'Cover page - ' . $clientName;
$activePage = 'quotes';
?>
<?php include dirname(__DIR__) . '/includes/appstack_head.php'; ?>

          <div class="mw-page-header">
              <a href="<?php echo htmlspecialchars($backUrl); ?>" class="mw-back-link">&larr; Back to <?php echo htmlspecialchars($clientName); ?></a>
              <h1 class="h3">Cover page for <?php echo htmlspecialchars($clientName); ?></h1>
              <p class="text-muted mb-0">Edit on the left. The right is the PDF the client will get. Save keeps it on the system; Email sends it with the quotes you tick.</p>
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
                                  <input type="checkbox" name="include[<?php echo $pid; ?>]" value="1"<?php echo ($prefill === null || !empty($prefill['include'][$pid])) ? ' checked' : ''; ?>>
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
                              <textarea name="notes[<?php echo $pid; ?>]" class="form-control" rows="3" maxlength="5000" aria-label="Notes for <?php echo htmlspecialchars($s['heading']); ?>"><?php echo htmlspecialchars($prefill !== null && isset($prefill['notes'][$pid]) ? $prefill['notes'][$pid] : $s['notes']); ?></textarea>
                          </div>
                      <?php endforeach; ?>

                      <label class="mw-detail-label mt-3" for="coverClosing">Closing</label>
                      <textarea id="coverClosing" name="closing" class="form-control" rows="2" maxlength="1000"><?php echo htmlspecialchars($closing); ?></textarea>

                      <div class="mw-cover-actions">
                          <button type="button" class="btn btn-outline-primary" id="coverDownload">Download PDF</button>
                          <button type="button" class="btn btn-outline-primary" id="coverSave">Save</button>
                          <button type="button" class="btn btn-primary" id="coverEmailOpen">Email to client&hellip;</button>
                          <span class="text-muted" id="coverStatus" role="status"></span>
                      </div>
                  </div>
              </form>

              <div class="mw-cover-preview card">
                  <iframe name="coverPreview" id="coverPreview" title="Cover page preview"></iframe>
              </div>
          </div>

          <?php $quoteSections = array_values(array_filter($sections, static fn($x) => !empty($x['quote_id']))); ?>
          <div class="card mw-cover-send" id="coverSend" style="display:none;">
              <div class="card-body">
                  <h5>Email to client</h5>
                  <p class="text-muted small mb-3">One email: the cover page above plus the PDF of each quote you tick, with a link to read and approve each one online. This saves the cover as a new version first.</p>
                  <div class="row">
                      <div class="col-md-5 mb-2">
                          <label class="mw-detail-label" for="sendTo">To</label>
                          <input type="email" id="sendTo" class="form-control" value="<?php echo htmlspecialchars($defaultTo); ?>" placeholder="client@example.com" autocomplete="off">
                      </div>
                      <div class="col-md-7 mb-2">
                          <label class="mw-detail-label" for="sendSubject">Subject</label>
                          <input type="text" id="sendSubject" class="form-control" maxlength="200" value="<?php echo htmlspecialchars(QuoteCoverDocumentService::defaultSubject($clientName)); ?>">
                      </div>
                  </div>
                  <label class="mw-detail-label" for="sendMessage">Message</label>
                  <textarea id="sendMessage" class="form-control mb-3" rows="6" maxlength="4000"><?php echo htmlspecialchars(QuoteCoverDocumentService::defaultMessage($clientName)); ?></textarea>
                  <div class="mw-detail-label">Quotes to attach</div>
                  <?php if (!$quoteSections): ?>
                      <p class="text-muted small">There are no open quotes on this client&rsquo;s properties, so only the cover would go.</p>
                  <?php endif; ?>
                  <?php foreach ($quoteSections as $qs): ?>
                      <label class="d-block mb-1">
                          <input type="checkbox" class="mw-send-quote" value="<?php echo (int)$qs['quote_id']; ?>" checked>
                          Quote <?php echo htmlspecialchars($qs['quote_number']); ?><?php echo $qs['total'] !== null ? ' &middot; $' . number_format($qs['total'], 2) : ''; ?>
                          &middot; <?php echo htmlspecialchars($qs['heading']); ?>
                      </label>
                  <?php endforeach; ?>
                  <div class="mt-3" id="sendConfirm" style="display:none;"></div>
                  <div class="mw-cover-actions mt-3">
                      <button type="button" class="btn btn-primary" id="sendReview">Review</button>
                      <button type="button" class="btn btn-success" id="sendNow" style="display:none;">Send now</button>
                      <button type="button" class="btn btn-link" id="sendCancel">Cancel</button>
                      <span class="text-muted" id="sendStatus" role="status"></span>
                  </div>
              </div>
          </div>

          <div class="card mt-3">
              <div class="card-body">
                  <h5>Saved covers</h5>
                  <?php if (!$savedCovers): ?>
                      <p class="text-muted mb-0" id="coverSavedEmpty">Nothing saved yet. Save or email puts a numbered copy here.</p>
                  <?php endif; ?>
                  <ul class="list-unstyled mb-0" id="coverSavedList">
                  <?php foreach ($savedCovers as $sc): ?>
                      <li class="mb-2">
                          <strong>Version <?php echo (int)$sc['version']; ?></strong>
                          <span class="text-muted">&middot; <?php echo htmlspecialchars(date('M j, Y g:i a', strtotime((string)$sc['created_at']))); ?></span>
                          &middot; <a href="cover.php?<?php echo $clientParams; ?>&amp;download=<?php echo (int)$sc['id']; ?>">Download</a>
                          &middot; <a href="cover.php?<?php echo $clientParams; ?>&amp;cover_id=<?php echo (int)$sc['id']; ?>">Open to edit</a>
                          <?php foreach ($sc['sends'] as $sd): ?>
                              <div class="text-muted small">Emailed to <?php echo htmlspecialchars($sd['to_email']); ?> on <?php echo htmlspecialchars(date('M j, Y g:i a', strtotime((string)$sd['sent_at']))); ?></div>
                          <?php endforeach; ?>
                      </li>
                  <?php endforeach; ?>
                  </ul>
              </div>
          </div>

<script>
(function () {
    var form = document.getElementById('coverForm');
    var status = document.getElementById('coverStatus');
    var timer = null;
    var csrf = form.elements['csrf_token'].value;
    function submitTo(mode, target) {
        form.elements['mode'].value = mode;
        form.target = target;
        form.submit();
    }
    function preview() {
        status.textContent = 'Updating preview…';
        submitTo('preview', 'coverPreview');
        form.elements['mode'].value = 'preview';
    }
    document.getElementById('coverPreview').addEventListener('load', function () { status.textContent = ''; });
    form.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(preview, 700); });
    form.addEventListener('submit', function (e) { /* Enter in a field must not leave the page */ });
    document.getElementById('coverDownload').addEventListener('click', function () {
        submitTo('download', '_self');
        form.target = 'coverPreview';
        form.elements['mode'].value = 'preview';
    });

    // Save / email talk to the same page and get JSON back, so the preview and your edits stay put.
    function post(mode, extra, done, statusEl) {
        var fd = new FormData(form);
        fd.set('mode', mode);
        Object.keys(extra || {}).forEach(function (k) {
            [].concat(extra[k]).forEach(function (v) { fd.append(k, v); });
        });
        fetch(location.href.split('#')[0], { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(done)
            .catch(function () { statusEl.textContent = 'Could not reach the server. Nothing was sent. Try again.'; });
    }
    function addSavedRow(r, sentTo) {
        var list = document.getElementById('coverSavedList');
        var empty = document.getElementById('coverSavedEmpty');
        if (empty) empty.style.display = 'none';
        var li = document.createElement('li');
        li.className = 'mb-2';
        li.innerHTML = '<strong>Version ' + r.version + '</strong> <span class="text-muted">&middot; just now</span> &middot; <a href="' + r.download + '">Download</a>';
        if (sentTo) {
            var d = document.createElement('div');
            d.className = 'text-muted small';
            d.textContent = 'Emailed to ' + sentTo + ' just now';
            li.appendChild(d);
        }
        list.insertBefore(li, list.firstChild);
    }
    var saveBtn = document.getElementById('coverSave');
    saveBtn.addEventListener('click', function () {
        saveBtn.disabled = true;
        status.textContent = 'Saving…';
        post('save', {}, function (r) {
            saveBtn.disabled = false;
            status.textContent = r.message || '';
            if (r.ok) addSavedRow(r, null);
        }, status);
    });

    var panel = document.getElementById('coverSend');
    var sStatus = document.getElementById('sendStatus');
    var confirmBox = document.getElementById('sendConfirm');
    var review = document.getElementById('sendReview');
    var now = document.getElementById('sendNow');
    function sendFields() {
        var ids = [].slice.call(document.querySelectorAll('.mw-send-quote:checked')).map(function (c) { return c.value; });
        return { send_to: document.getElementById('sendTo').value, send_subject: document.getElementById('sendSubject').value,
                 send_message: document.getElementById('sendMessage').value, 'send_quote[]': ids };
    }
    function resetConfirm() { confirmBox.style.display = 'none'; now.style.display = 'none'; review.style.display = ''; sStatus.textContent = ''; }
    panel.addEventListener('input', resetConfirm);
    panel.addEventListener('change', resetConfirm);
    document.getElementById('coverEmailOpen').addEventListener('click', function () {
        panel.style.display = '';
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        document.getElementById('sendTo').focus();
    });
    document.getElementById('sendCancel').addEventListener('click', function () { panel.style.display = 'none'; resetConfirm(); });
    review.addEventListener('click', function () {
        sStatus.textContent = 'Checking…';
        post('send_check', sendFields(), function (r) {
            if (!r.ok) { sStatus.textContent = r.message; return; }
            var esc = function (t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; };
            confirmBox.innerHTML = '<div class="alert alert-warning mb-0"><strong>Ready to send.</strong><br>To: ' + esc(r.to) +
                '<br>Copied: ' + (r.cc.length ? esc(r.cc.join(', ')) : 'nobody') +
                '<br>Subject: ' + esc(r.subject) +
                '<br>Attached: the cover page' + (r.quotes.length ? ', plus ' + r.quotes.map(esc).join('; ') : ' only (no quotes ticked)') + '</div>';
            confirmBox.style.display = '';
            now.style.display = '';
            review.style.display = 'none';
            sStatus.textContent = '';
        }, sStatus);
    });
    now.addEventListener('click', function () {
        now.disabled = true;
        sStatus.textContent = 'Sending…';
        post('send', sendFields(), function (r) {
            now.disabled = false;
            sStatus.textContent = r.message || '';
            if (r.ok) {
                addSavedRow(r, document.getElementById('sendTo').value);
                confirmBox.style.display = 'none';
                now.style.display = 'none';
            }
        }, sStatus);
    });
    preview();
})();
</script>

<?php include dirname(__DIR__) . '/includes/appstack_footer.php'; ?>
