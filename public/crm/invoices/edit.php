<?php
/**
 * Edit Invoice
 * ─────────────
 * Lets a user with billing.edit update an existing invoice's editable
 * fields. Paid invoices are blocked (use record-payment.php for those).
 *
 * Editable:
 *   - issue_date, due_date, status
 *   - service_* and billing_* address blocks (+ address_differs)
 *   - invoice_line_items (full CRUD — DELETE + re-INSERT inside a tx)
 *   - notes, internal_notes
 *
 * NOT editable here (protected):
 *   - invoice_number, created_at, created_by
 *   - company_id / contact_id (customer identity is locked)
 *   - amount_paid, balance_due (managed by record-payment.php)
 *   - sent_at, viewed_at, paid_at, payment_method, payment_reference
 *   - access_token, pdf_filename, pdf_path
 *
 * Side effects of a successful save:
 *   - subtotal / tax_amount / total_amount / total recomputed from
 *     line items server-side; form totals are display hints only
 *   - balance_due = total_amount - amount_paid
 *   - pdf_path = NULL, pdf_version = 0, pdf_generated_at = NULL so the
 *     next "Regenerate PDF" / download produces a fresh copy
 *     (getPdfPath() only trusts pdf_path — clearing just the version/
 *     timestamp fields was a no-op for cache invalidation)
 *   - activity_log entry via logActivityExtended(..., 'Invoice updated')
 */
require_once dirname(__DIR__) . '/../loginAuth/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once APP_ROOT . '/Modules/Invoices/Services/InvoiceLineItems.php';

requireLogin();
$user = getCurrentUser();
requirePermission('billing.edit');

$db = getDB();
$error = '';
$flash = '';

$invoiceId = isset($_GET['id']) ? intval($_GET['id']) : 0;
if (!$invoiceId) {
    header('Location: index.php');
    exit;
}

// ── Load existing invoice + related data ─────────────────────────────────────
$stmt = $db->prepare("
    SELECT
        i.*,
        c.company_name,
        COALESCE(ct.first_name, dc.first_name) as contact_first,
        COALESCE(ct.last_name, dc.last_name) as contact_last,
        COALESCE(ct.email, dc.email) as contact_email,
        p.address as property_address,
        p.city as property_city,
        p.postal_code as property_postal,
        u.full_name as created_by_name
    FROM invoices i
    LEFT JOIN companies c ON i.company_id = c.id
    LEFT JOIN contacts ct ON c.primary_contact_id = ct.id
    LEFT JOIN contacts dc ON i.contact_id = dc.id
    LEFT JOIN properties p ON i.property_id = p.id
    LEFT JOIN users u ON i.created_by = u.id
    WHERE i.id = ?
");
$stmt->execute([$invoiceId]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    header('Location: index.php');
    exit;
}

// Paid invoices are locked — force user down the refund / void path.
if ($invoice['status'] === 'paid') {
    header('Location: view.php?id=' . $invoiceId . '&flash=paid_lock');
    exit;
}

// Existing line items (pre-fill the editor)
$stmt = $db->prepare("SELECT id, description, quantity, unit_price, line_total, sort_order, visit_id, service_date, title FROM invoice_line_items WHERE invoice_id = ? ORDER BY sort_order, id");
$stmt->execute([$invoiceId]);
$lineItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Existing recipients — used to pre-fill the Recipients editor
$stmt = $db->prepare("
    SELECT ic.id, ic.contact_id, ic.contact_role, ic.email_address,
           ic.invoice_sent_at, ic.invoice_opened_at, ic.bounced,
           TRIM(CONCAT(COALESCE(c.first_name,''), ' ', COALESCE(c.last_name,''))) AS display_name
    FROM invoice_contacts ic
    LEFT JOIN contacts c ON ic.contact_id = c.id
    WHERE ic.invoice_id = ?
    ORDER BY ic.id
");
$stmt->execute([$invoiceId]);
$recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ── Handle form submission ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please reload the page and try again.';
    } else {
        // Scalar fields
        $issueDate     = $_POST['issue_date'] ?? $invoice['issue_date'];
        $dueDate       = $_POST['due_date']   ?? $invoice['due_date'];
        $newStatus     = $_POST['status']     ?? $invoice['status'];
        $notes         = trim($_POST['notes'] ?? '');
        $internalNotes = trim($_POST['internal_notes'] ?? '');
        $billToName    = trim($_POST['bill_to_name'] ?? '');
        if ($billToName === '') $billToName = null; // NULL means "use default"

        $serviceAddress    = trim($_POST['service_address'] ?? '');
        $serviceCity       = trim($_POST['service_city'] ?? '');
        $serviceProvince   = trim($_POST['service_province'] ?? '');
        $servicePostalCode = trim($_POST['service_postal_code'] ?? '');

        $billingAddress    = trim($_POST['billing_address'] ?? '');
        $billingCity       = trim($_POST['billing_city'] ?? '');
        $billingProvince   = trim($_POST['billing_province'] ?? '');
        $billingPostalCode = trim($_POST['billing_postal_code'] ?? '');

        $addressDiffers = (
            $serviceAddress     !== $billingAddress    ||
            $serviceCity        !== $billingCity       ||
            $serviceProvince    !== $billingProvince   ||
            $servicePostalCode  !== $billingPostalCode
        ) ? 1 : 0;

        // 0.05 only when the invoice has no rate at all (NULL); a 0% invoice stays 0%, and a business not registered for GST charges none.
        require_once APP_ROOT . '/Modules/Accounting/Services/TaxEngine.php';
        $taxRate = TaxEngine::chargedRate($db, $invoice['tax_rate'] === null ? 0.05 : floatval($invoice['tax_rate']));

        // Status is restricted to non-paid values — "paid" must come from
        // record-payment.php which also updates amount_paid + paid_at.
        $allowedStatuses = ['draft', 'sent', 'viewed', 'partial', 'overdue', 'cancelled'];
        if (!in_array($newStatus, $allowedStatuses, true)) {
            $newStatus = $invoice['status'] === 'paid' ? 'paid' : 'draft';
        }

        // Recipients — parallel arrays from the recipients editor.
        // Each row has: rcpt_id (existing invoice_contacts.id or empty for new),
        //              rcpt_email (editable text), rcpt_name (display only),
        //              rcpt_contact_id (preserved from original row so
        //              we keep the FK link to contacts when available).
        $postRcptIds       = $_POST['rcpt_id']         ?? [];
        $postRcptEmails    = $_POST['rcpt_email']      ?? [];
        $postRcptNames     = $_POST['rcpt_name']       ?? [];
        $postRcptContacts  = $_POST['rcpt_contact_id'] ?? [];

        $cleanRecipients = [];
        $rcptCount = max(count($postRcptIds), count($postRcptEmails));
        for ($i = 0; $i < $rcptCount; $i++) {
            $email = trim((string)($postRcptEmails[$i] ?? ''));
            if ($email === '') continue; // skip blanks (user removed the row)
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Recipient email "' . htmlspecialchars($email) . '" is not valid.';
                break;
            }
            $cleanRecipients[] = [
                'id'         => intval($postRcptIds[$i] ?? 0),
                'contact_id' => intval($postRcptContacts[$i] ?? 0),
                'name'       => trim((string)($postRcptNames[$i] ?? '')),
                'email'      => $email,
            ];
        }

        // Line items — parsing shared with create.php (InvoiceLineItems).
        $parsedLines     = InvoiceLineItems::fromPost($_POST);
        $cleanLineItems  = $parsedLines['items'];
        $runningSubtotal = $parsedLines['subtotal'];

        if (empty($cleanLineItems)) {
            $error = 'Please keep at least one line item.';
        } else {
            $newSubtotal  = round($runningSubtotal, 2);
            $newTaxAmount = round($newSubtotal * $taxRate, 2);
            $newTotal     = round($newSubtotal + $newTaxAmount, 2);
            $amountPaid   = round(floatval($invoice['amount_paid'] ?? 0), 2);
            $newBalance   = round(max(0.0, $newTotal - $amountPaid), 2);

            try {
                $db->beginTransaction();

                // Update invoice scalar fields
                $db->prepare("
                    UPDATE invoices
                    SET issue_date        = ?,
                        due_date          = ?,
                        status            = ?,
                        service_address   = ?,
                        service_city      = ?,
                        service_province  = ?,
                        service_postal_code = ?,
                        billing_address   = ?,
                        billing_city      = ?,
                        billing_province  = ?,
                        billing_postal_code = ?,
                        address_differs   = ?,
                        notes             = ?,
                        internal_notes    = ?,
                        bill_to_name      = ?,
                        subtotal          = ?,
                        tax_rate          = ?,
                        tax_amount        = ?,
                        total_amount      = ?,
                        total             = ?,
                        balance_due       = ?,
                        pdf_path          = NULL,
                        pdf_version       = 0,
                        pdf_generated_at  = NULL,
                        updated_at        = NOW()
                    WHERE id = ?
                ")->execute([
                    $issueDate,
                    $dueDate,
                    $newStatus,
                    $serviceAddress,
                    $serviceCity,
                    $serviceProvince,
                    $servicePostalCode,
                    $billingAddress,
                    $billingCity,
                    $billingProvince,
                    $billingPostalCode,
                    $addressDiffers,
                    $notes,
                    $internalNotes,
                    $billToName,
                    $newSubtotal,
                    $taxRate,
                    $newTaxAmount,
                    $newTotal,
                    $newTotal,
                    $newBalance,
                    $invoiceId,
                ]);

                // ── Recipients: stable-diff update ────────────────────
                // UPDATE existing invoice_contacts rows in place so we
                // preserve invoice_sent_at / invoice_opened_at / bounced
                // timestamps. Rows not referenced in the POST are
                // DELETEd. New rows without an id get INSERTed.
                $keptIds = [];
                foreach ($cleanRecipients as $r) {
                    if ($r['id'] > 0) {
                        $db->prepare("
                            UPDATE invoice_contacts
                            SET email_address = ?,
                                contact_id    = ?
                            WHERE id = ? AND invoice_id = ?
                        ")->execute([
                            $r['email'],
                            $r['contact_id'] > 0 ? $r['contact_id'] : null,
                            $r['id'],
                            $invoiceId,
                        ]);
                        $keptIds[] = $r['id'];
                    } else {
                        $db->prepare("
                            INSERT INTO invoice_contacts
                                (invoice_id, contact_id, contact_role, email_address)
                            VALUES (?, ?, 'primary_recipient', ?)
                        ")->execute([
                            $invoiceId,
                            $r['contact_id'] > 0 ? $r['contact_id'] : null,
                            $r['email'],
                        ]);
                        $keptIds[] = (int)$db->lastInsertId();
                    }
                }

                // Delete any prior recipients the user removed
                if (!empty($keptIds)) {
                    $placeholders = implode(',', array_fill(0, count($keptIds), '?'));
                    $params = array_merge([$invoiceId], $keptIds);
                    $db->prepare("
                        DELETE FROM invoice_contacts
                        WHERE invoice_id = ?
                          AND id NOT IN ({$placeholders})
                    ")->execute($params);
                } elseif (!empty($recipients)) {
                    // User cleared every recipient row. Block it — an
                    // invoice with no recipients can't be sent.
                    throw new RuntimeException('Please keep at least one recipient.');
                }

                // Replace line items. title/visit_id/service_date are
                // round-tripped via hidden inputs so they survive edits.
                $db->prepare("DELETE FROM invoice_line_items WHERE invoice_id = ?")->execute([$invoiceId]);

                $liStmt = $db->prepare("
                    INSERT INTO invoice_line_items
                        (invoice_id, title, description, quantity, unit_price, line_total,
                         visit_id, service_date, sort_order)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                foreach ($cleanLineItems as $idx => $li) {
                    $liStmt->execute([
                        $invoiceId,
                        $li['title'],
                        $li['description'],
                        $li['quantity'],
                        $li['unit_price'],
                        $li['line_total'],
                        $li['visit_id'],
                        $li['service_date'],
                        $idx,
                    ]);
                }

                // Build a short "what changed" string for the activity log
                $changes = [];
                if ($invoice['issue_date']     !== $issueDate)     $changes[] = "issue {$invoice['issue_date']} → {$issueDate}";
                if ($invoice['due_date']       !== $dueDate)       $changes[] = "due {$invoice['due_date']} → {$dueDate}";
                if ($invoice['status']         !== $newStatus)     $changes[] = "status {$invoice['status']} → {$newStatus}";
                if (abs(floatval($invoice['total_amount'] ?? 0) - $newTotal) > 0.005) {
                    $changes[] = 'total $' . number_format(floatval($invoice['total_amount'] ?? 0), 2) . ' → $' . number_format($newTotal, 2);
                }
                if (count($lineItems) !== count($cleanLineItems)) {
                    $changes[] = 'line items ' . count($lineItems) . ' → ' . count($cleanLineItems);
                }
                // Recipient-email change summary
                $origEmails = array_map(fn($r) => $r['email_address'] ?? '', $recipients);
                $newEmails  = array_map(fn($r) => $r['email'], $cleanRecipients);
                if ($origEmails !== $newEmails) {
                    $changes[] = 'recipients: ' . (implode(', ', $origEmails) ?: '(none)') . ' → ' . (implode(', ', $newEmails) ?: '(none)');
                }
                $detail = 'Invoice ' . ($invoice['invoice_number'] ?? '#' . $invoiceId) . ' updated';
                if ($changes) $detail .= ' — ' . implode(' · ', $changes);

                logActivityExtended(
                    $user['id'],
                    'Invoice updated',
                    $detail,
                    $invoice['company_id'] ?: null,
                    null,
                    null,
                    $invoiceId,
                    $invoice['plan_id'] ?: null,
                    $invoice['visit_id'] ?: null
                );

                $db->commit();

                header('Location: view.php?id=' . $invoiceId . '&flash=updated');
                exit;

            } catch (Throwable $e) {
                $db->rollBack();
                error_log('Invoice edit error: ' . $e->getMessage());
                $error = 'Error saving invoice. Please try again.';
            }
        }
    }
}

$csrfToken = generateCSRFToken();

$pageTitle  = 'Edit Invoice';
$activePage = 'invoices';
?>
<?php include dirname(__DIR__) . '/includes/appstack_head.php'; ?>

            <a href="view.php?id=<?php echo $invoiceId; ?>" class="mw-back-link">&larr; Back to Invoice</a>

            <h1 class="h3 mb-1">Edit Invoice</h1>
            <p class="text-muted mb-4">
                <?php echo htmlspecialchars($invoice['invoice_number']); ?>
                <?php if (!empty($invoice['company_name'])): ?>
                    &bull; <?php echo htmlspecialchars($invoice['company_name']); ?>
                <?php elseif (!empty($invoice['contact_first']) || !empty($invoice['contact_last'])): ?>
                    &bull; <?php echo htmlspecialchars(trim($invoice['contact_first'] . ' ' . $invoice['contact_last'])); ?>
                <?php endif; ?>
            </p>

            <?php if ($error): ?>
                <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <?php if (floatval($invoice['amount_paid'] ?? 0) > 0 && $invoice['status'] !== 'paid'): ?>
                <div class="alert alert-warning">
                    <strong>Partial payment on file.</strong>
                    $<?php echo number_format(floatval($invoice['amount_paid']), 2); ?> has already been paid.
                    The balance due will recalculate from the new total.
                </div>
            <?php endif; ?>

            <form method="POST" id="invoiceEditForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">

                <div class="card">
                    <div class="card-body">
                        <h3 class="card-title mb-3">Invoice Details</h3>

                        <!-- Bill To (entity name) -->
                        <div class="mw-form-group">
                            <label class="form-label" for="billToName">
                                Bill To <span class="text-muted" style="font-weight:400;">(entity name shown on the invoice)</span>
                            </label>
                            <input type="text" id="billToName" name="bill_to_name" class="form-control"
                                   placeholder="e.g. VR14-50 C/O MACDONALD REALTY"
                                   value="<?php echo htmlspecialchars($invoice['bill_to_name'] ?? ''); ?>">
                            <small class="text-muted">
                                Use this for strata / property-management / numbered-company billing
                                where the entity isn't the same as the day-to-day contact.
                                Leave blank to fall back to the company or contact name.
                            </small>
                        </div>

                        <!-- Customer (locked) -->
                        <div class="mw-form-group">
                            <label class="form-label text-muted" style="font-size:.75rem; text-transform:uppercase; letter-spacing:.5px;">Customer (locked)</label>
                            <div class="form-control" style="background:#f7f7f7;">
                                <?php
                                if (!empty($invoice['company_name'])) {
                                    echo htmlspecialchars($invoice['company_name']);
                                } else {
                                    echo htmlspecialchars(trim($invoice['contact_first'] . ' ' . $invoice['contact_last']) ?: '—');
                                }
                                if (!empty($invoice['contact_email'])) {
                                    echo ' &bull; <span class="text-muted">' . htmlspecialchars($invoice['contact_email']) . '</span>';
                                }
                                ?>
                            </div>
                            <small class="text-muted">Changing the customer on an existing invoice is not allowed. Cancel this invoice and create a new one instead.</small>
                        </div>

                        <!-- Dates + Status -->
                        <div class="mw-form-row three mt-3">
                            <div class="mw-form-group">
                                <label class="form-label">Issue Date</label>
                                <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#issue_date" aria-haspopup="true" aria-expanded="false">
                                    <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    <span class="mw-datepicker-date" data-mw-dp-label></span>
                                    <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>
                                <input type="date" id="issue_date" name="issue_date" class="form-control" hidden
                                       value="<?php echo htmlspecialchars($invoice['issue_date']); ?>" required>
                            </div>
                            <div class="mw-form-group">
                                <label class="form-label">Due Date</label>
                                <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#due_date" aria-haspopup="true" aria-expanded="false">
                                    <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    <span class="mw-datepicker-date" data-mw-dp-label></span>
                                    <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>
                                <input type="date" id="due_date" name="due_date" class="form-control" hidden
                                       value="<?php echo htmlspecialchars($invoice['due_date']); ?>" required>
                            </div>
                            <div class="mw-form-group">
                                <label class="form-label">Status</label>
                                <select name="status" class="form-control">
                                    <?php
                                    $statusOptions = [
                                        'draft'     => 'Draft',
                                        'sent'      => 'Sent',
                                        'viewed'    => 'Viewed',
                                        'partial'   => 'Partial',
                                        'overdue'   => 'Overdue',
                                        'cancelled' => 'Cancelled',
                                    ];
                                    foreach ($statusOptions as $value => $label) {
                                        $sel = ($invoice['status'] === $value) ? ' selected' : '';
                                        echo '<option value="' . $value . '"' . $sel . '>' . $label . '</option>';
                                    }
                                    ?>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ── Addresses ───────────────────────────────────── -->
                <div class="card">
                    <div class="card-body">
                        <h3 class="card-title mb-3">Addresses</h3>

                        <h5 class="mb-3">Service Address <span class="text-muted fw-normal" style="font-size:.85rem;">(where work was performed)</span></h5>
                        <div class="mw-form-row">
                            <div class="mw-form-group full">
                                <label class="form-label">Address</label>
                                <input type="text" name="service_address" class="form-control"
                                       value="<?php echo htmlspecialchars($invoice['service_address'] ?? ''); ?>">
                            </div>
                        </div>
                        <div class="mw-form-row three">
                            <div class="mw-form-group">
                                <label class="form-label">City</label>
                                <input type="text" name="service_city" class="form-control"
                                       value="<?php echo htmlspecialchars($invoice['service_city'] ?? ''); ?>">
                            </div>
                            <div class="mw-form-group">
                                <label class="form-label">Province</label>
                                <select name="service_province" class="form-control">
                                    <?php
                                    $provinces = ['' => '—', 'AB'=>'AB','BC'=>'BC','MB'=>'MB','NB'=>'NB','NL'=>'NL','NS'=>'NS','NT'=>'NT','NU'=>'NU','ON'=>'ON','PE'=>'PE','QC'=>'QC','SK'=>'SK','YT'=>'YT'];
                                    $svcProv = $invoice['service_province'] ?? '';
                                    foreach ($provinces as $code => $label) {
                                        $sel = ($code === $svcProv) ? ' selected' : '';
                                        echo '<option value="' . $code . '"' . $sel . '>' . $label . '</option>';
                                    }
                                    ?>
                                </select>
                            </div>
                            <div class="mw-form-group">
                                <label class="form-label">Postal Code</label>
                                <input type="text" name="service_postal_code" class="form-control"
                                       value="<?php echo htmlspecialchars($invoice['service_postal_code'] ?? ''); ?>">
                            </div>
                        </div>

                        <hr>

                        <div class="custom-control custom-checkbox mb-3">
                            <input type="checkbox" class="custom-control-input" id="differentBillingAddress"
                                   <?php echo !empty($invoice['address_differs']) ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="differentBillingAddress">
                                Billing address differs from service address
                            </label>
                        </div>
                        <div id="billingAddressSection" style="<?php echo !empty($invoice['address_differs']) ? '' : 'display:none;'; ?>">
                            <h5 class="mb-3">Billing Address</h5>
                            <div class="mw-form-row">
                                <div class="mw-form-group full">
                                    <label class="form-label">Address</label>
                                    <input type="text" name="billing_address" class="form-control"
                                           value="<?php echo htmlspecialchars($invoice['billing_address'] ?? ''); ?>">
                                </div>
                            </div>
                            <div class="mw-form-row three">
                                <div class="mw-form-group">
                                    <label class="form-label">City</label>
                                    <input type="text" name="billing_city" class="form-control"
                                           value="<?php echo htmlspecialchars($invoice['billing_city'] ?? ''); ?>">
                                </div>
                                <div class="mw-form-group">
                                    <label class="form-label">Province</label>
                                    <select name="billing_province" class="form-control">
                                        <?php
                                        $billProv = $invoice['billing_province'] ?? '';
                                        foreach ($provinces as $code => $label) {
                                            $sel = ($code === $billProv) ? ' selected' : '';
                                            echo '<option value="' . $code . '"' . $sel . '>' . $label . '</option>';
                                        }
                                        ?>
                                    </select>
                                </div>
                                <div class="mw-form-group">
                                    <label class="form-label">Postal Code</label>
                                    <input type="text" name="billing_postal_code" class="form-control"
                                           value="<?php echo htmlspecialchars($invoice['billing_postal_code'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ── Recipients ────────────────────────────────────── -->
                <div class="card">
                    <div class="card-body">
                        <h3 class="card-title mb-2">Invoice Recipients</h3>
                        <p class="text-muted mb-3" style="font-size:.85rem;">
                            These are the email addresses that receive this invoice when you click
                            <strong>Send to Customer</strong> or <strong>Resend</strong>.
                            Edit the email field directly to change where this specific invoice goes —
                            you don't have to touch the contact or company record.
                        </p>

                        <table class="table table-sm table-bordered mb-0" id="recipientsTable">
                            <thead class="table-light">
                                <tr>
                                    <th style="width:26%;">Name</th>
                                    <th>Email address</th>
                                    <th style="width:14%;">Last sent</th>
                                    <th style="width:46px;"></th>
                                </tr>
                            </thead>
                            <tbody id="recipientsBody">
                                <?php if (empty($recipients)): ?>
                                    <tr class="mw-rcpt-row">
                                        <td><input type="text" name="rcpt_name[]"  class="form-control form-control-sm" placeholder="Name (optional)" value=""></td>
                                        <td>
                                            <input type="email" name="rcpt_email[]" class="form-control form-control-sm" placeholder="billing@example.com" value="" required>
                                            <input type="hidden" name="rcpt_id[]"        value="0">
                                            <input type="hidden" name="rcpt_contact_id[]" value="0">
                                        </td>
                                        <td class="text-muted small">—</td>
                                        <td><button type="button" class="btn btn-sm btn-outline-danger mw-rcpt-remove" title="Remove">&times;</button></td>
                                    </tr>
                                <?php else: foreach ($recipients as $r): ?>
                                    <tr class="mw-rcpt-row">
                                        <td><input type="text" name="rcpt_name[]"  class="form-control form-control-sm" placeholder="Name (optional)" value="<?php echo htmlspecialchars($r['display_name'] ?? ''); ?>"></td>
                                        <td>
                                            <input type="email" name="rcpt_email[]" class="form-control form-control-sm" placeholder="billing@example.com" value="<?php echo htmlspecialchars($r['email_address'] ?? ''); ?>" required>
                                            <input type="hidden" name="rcpt_id[]"        value="<?php echo (int)$r['id']; ?>">
                                            <input type="hidden" name="rcpt_contact_id[]" value="<?php echo (int)($r['contact_id'] ?? 0); ?>">
                                        </td>
                                        <td class="text-muted small">
                                            <?php echo !empty($r['invoice_sent_at']) ? date('M j, g:i a', strtotime($r['invoice_sent_at'])) : '—'; ?>
                                        </td>
                                        <td><button type="button" class="btn btn-sm btn-outline-danger mw-rcpt-remove" title="Remove">&times;</button></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>

                        <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="addRecipientBtn">
                            <i data-feather="plus" class="mr-1"></i> Add Recipient
                        </button>
                    </div>
                </div>

                <!-- ── Line Items ──────────────────────────────────── -->
                <div class="card">
                    <div class="card-body">
                        <h3 class="card-title mb-3">Line Items</h3>
                        <?php if (round((float)($invoice['amount_paid'] ?? 0), 2) <= 0 && in_array($invoice['status'], ['draft', 'sent', 'viewed', 'overdue'], true)): ?>
                            <div class="mb-3">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-mw-invoice-move="<?php echo (int)$invoiceId; ?>">Move to another job</button>
                            </div>
                        <?php endif; ?>
                        <?php $crewTimeVisitId = (int)($invoice['visit_id'] ?? 0); $crewTimeInvoiceId = (int)($invoice['id'] ?? 0); include dirname(__DIR__) . '/includes/invoice-crew-time.php'; ?>

                        <table class="table table-sm table-bordered mb-0" id="lineItemsTable">
                            <thead class="table-light">
                                <tr>
                                    <th>Description</th>
                                    <th style="width:150px;">Service Date</th>
                                    <th style="width:90px;">Qty</th>
                                    <th style="width:120px;">Unit Price</th>
                                    <th style="width:120px;">Line Total</th>
                                    <th style="width:46px;"></th>
                                </tr>
                            </thead>
                            <tbody id="lineItemsBody">
                                <?php
                                // Each row's date field needs a unique id for the datepicker
                                // trigger to target (data-mw-dp-target is a CSS selector, not
                                // scoped to the row) — mirrored client-side by liRowCounter
                                // when JS appends a new row.
                                $liDatePickerMarkup = function (string $id, string $value): string {
                                    return '<button type="button" class="mw-datepicker-trigger mw-datepicker-trigger-sm" data-mw-dp-commit="input" data-mw-dp-target="#' . $id . '" aria-haspopup="true" aria-expanded="false">'
                                        . '<svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>'
                                        . '<span class="mw-datepicker-date" data-mw-dp-label></span>'
                                        . '</button>'
                                        . '<input type="date" id="' . $id . '" name="li_service_date[]" class="form-control form-control-sm" hidden value="' . htmlspecialchars($value) . '">';
                                };
                                ?>
                                <?php if (empty($lineItems)): ?>
                                    <tr class="mw-li-row">
                                        <td><input type="text" name="li_description[]" class="form-control form-control-sm mw-li-desc" value="Services rendered"></td>
                                        <td><?php echo $liDatePickerMarkup('li-service-date-0', ''); ?></td>
                                        <td><input type="number" step="0.01" min="0" name="li_quantity[]" class="form-control form-control-sm mw-li-qty" value="1"></td>
                                        <td><input type="number" step="0.01" min="0" name="li_unit_price[]" class="form-control form-control-sm mw-li-unit" value="0.00"></td>
                                        <td class="mw-li-total text-right font-weight-600 pr-2">$0.00</td>
                                        <td><button type="button" class="btn btn-sm btn-outline-danger mw-li-remove" title="Remove">&times;</button></td>
                                        <input type="hidden" name="li_sort_order[]" value="0">
                                        <input type="hidden" name="li_visit_id[]" value="0">
                                        <input type="hidden" name="li_title[]" value="">
                                    </tr>
                                <?php else: foreach ($lineItems as $idx => $li): ?>
                                    <tr class="mw-li-row">
                                        <td><input type="text" name="li_description[]" class="form-control form-control-sm mw-li-desc" value="<?php echo htmlspecialchars($li['description']); ?>"></td>
                                        <td><?php echo $liDatePickerMarkup('li-service-date-' . $idx, (string) ($li['service_date'] ?? '')); ?></td>
                                        <td><input type="number" step="0.01" min="0" name="li_quantity[]" class="form-control form-control-sm mw-li-qty" value="<?php echo htmlspecialchars((string)$li['quantity']); ?>"></td>
                                        <td><input type="number" step="0.01" min="0" name="li_unit_price[]" class="form-control form-control-sm mw-li-unit" value="<?php echo htmlspecialchars(number_format((float)$li['unit_price'], 2, '.', '')); ?>"></td>
                                        <td class="mw-li-total text-right font-weight-600 pr-2">$<?php echo number_format((float)$li['line_total'], 2); ?></td>
                                        <td><button type="button" class="btn btn-sm btn-outline-danger mw-li-remove" title="Remove">&times;</button></td>
                                        <input type="hidden" name="li_sort_order[]" value="<?php echo (int)($li['sort_order'] ?? $idx); ?>">
                                        <input type="hidden" name="li_visit_id[]" value="<?php echo (int)($li['visit_id'] ?? 0); ?>">
                                        <input type="hidden" name="li_title[]" value="<?php echo htmlspecialchars($li['title'] ?? ''); ?>">
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>

                        <div class="d-flex mt-2" style="gap:8px;flex-wrap:wrap;">
                            <div id="invServicePicker"></div>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="addLineItemBtn">
                                <i data-feather="plus" class="mr-1"></i> Add Line
                            </button>
                        </div>

                        <div class="mw-totals-box mt-3">
                            <div class="mw-totals-row">
                                <span>Subtotal</span>
                                <span class="mw-totals-value" id="editSubtotalDisplay">$0.00</span>
                            </div>
                            <div class="mw-totals-row">
                                <span>GST (<?php echo number_format((float)($invoice['tax_rate'] ?? 0.05) * 100, 0); ?>%)</span>
                                <span class="mw-totals-value" id="editTaxDisplay">$0.00</span>
                            </div>
                            <div class="mw-totals-row grand">
                                <span>Total</span>
                                <span class="mw-totals-value" id="editTotalDisplay">$0.00</span>
                            </div>
                            <?php if (floatval($invoice['amount_paid'] ?? 0) > 0): ?>
                            <div class="mw-totals-row text-muted" style="font-size:.85rem;">
                                <span>Paid to date</span>
                                <span class="mw-totals-value">&minus; $<?php echo number_format(floatval($invoice['amount_paid']), 2); ?></span>
                            </div>
                            <div class="mw-totals-row grand">
                                <span>Balance Due</span>
                                <span class="mw-totals-value" id="editBalanceDisplay">$0.00</span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- ── Notes ─────────────────────────────────────────── -->
                <div class="card">
                    <div class="card-body">
                        <h3 class="card-title mb-3">Notes</h3>

                        <div class="mw-form-group">
                            <label class="form-label">Invoice Notes <span class="text-muted">(shown to customer)</span></label>
                            <textarea name="notes" class="form-control" rows="3"><?php echo htmlspecialchars($invoice['notes'] ?? ''); ?></textarea>
                            <div id="miaNoteHost" class="mw-mia-host"></div>
                        </div>

                        <div class="mw-form-group">
                            <label class="form-label">Internal Notes <span class="text-muted">(not visible to customer)</span></label>
                            <textarea name="internal_notes" class="form-control" rows="2"><?php echo htmlspecialchars($invoice['internal_notes'] ?? ''); ?></textarea>
                        </div>
                    </div>
                </div>

                <div class="mw-form-actions">
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                    <a href="view.php?id=<?php echo $invoiceId; ?>" class="btn btn-secondary">Cancel</a>
                </div>

                <p class="text-muted mt-3" style="font-size:.8rem;">
                    Saving will invalidate the existing PDF. Re-download or re-send the invoice to generate a fresh copy.
                </p>
            </form>

<script src="/crm/js/mw-service-picker.js?v=20261101a"></script>
<script src="/crm/js/mw-mia-invoice-note.js?v=20261101a"></script>
<script src="/crm/js/mw-invoice-move.js?v=20261106a"></script>
<script>
(function () {
    'use strict';

    var AMOUNT_PAID = <?php echo json_encode(round(floatval($invoice['amount_paid'] ?? 0), 2)); ?>;
    var TAX_RATE    = <?php echo json_encode(round(floatval($invoice['tax_rate']    ?? 0.05), 4)); ?>;

    var tbody       = document.getElementById('lineItemsBody');
    var addBtn      = document.getElementById('addLineItemBtn');
    var subDisp     = document.getElementById('editSubtotalDisplay');
    var taxDisp     = document.getElementById('editTaxDisplay');
    var totalDisp   = document.getElementById('editTotalDisplay');
    var balDisp     = document.getElementById('editBalanceDisplay');

    // ── Totals recomputation ────────────────────────────
    function recalc() {
        var subtotal = 0;
        tbody.querySelectorAll('.mw-li-row').forEach(function (row) {
            var q = parseFloat(row.querySelector('.mw-li-qty').value)  || 0;
            var u = parseFloat(row.querySelector('.mw-li-unit').value) || 0;
            var lt = Math.round(q * u * 100) / 100;
            row.querySelector('.mw-li-total').textContent = '$' + lt.toFixed(2);
            subtotal += lt;
        });
        var tax   = Math.round(subtotal * TAX_RATE * 100) / 100;
        var total = subtotal + tax;
        subDisp.textContent   = '$' + subtotal.toFixed(2);
        taxDisp.textContent   = '$' + tax.toFixed(2);
        totalDisp.textContent = '$' + total.toFixed(2);
        if (balDisp) {
            var bal = Math.max(0, total - AMOUNT_PAID);
            balDisp.textContent = '$' + bal.toFixed(2);
        }
    }

    // ── Add / remove rows ──────────────────────────────
    function wireRow(row) {
        row.querySelectorAll('.mw-li-qty, .mw-li-unit').forEach(function (inp) {
            inp.addEventListener('input', recalc);
        });
        var removeBtn = row.querySelector('.mw-li-remove');
        if (removeBtn) {
            removeBtn.addEventListener('click', function () {
                // Keep at least one row so the form is always valid
                if (tbody.querySelectorAll('.mw-li-row').length <= 1) {
                    row.querySelector('.mw-li-desc').value = '';
                    row.querySelector('.mw-li-qty').value  = '1';
                    row.querySelector('.mw-li-unit').value = '0.00';
                    recalc();
                    return;
                }
                row.remove();
                recalc();
            });
        }
    }

    tbody.querySelectorAll('.mw-li-row').forEach(wireRow);

    // "new-N" so a fresh row's date-field id can never collide with a
    // server-rendered "li-service-date-<index>" id — never reused, even
    // after a row is removed.
    var liRowCounter = 0;

    function addRow(data) {
        data = data || {};
        var dateId = 'li-service-date-new-' + (liRowCounter++);
        var row = document.createElement('tr');
        row.className = 'mw-li-row';
        row.innerHTML =
            '<td><input type="text" name="li_description[]" class="form-control form-control-sm mw-li-desc" value=""></td>' +
            '<td>' +
                '<button type="button" class="mw-datepicker-trigger mw-datepicker-trigger-sm" data-mw-dp-commit="input" data-mw-dp-target="#' + dateId + '" aria-haspopup="true" aria-expanded="false">' +
                    '<svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>' +
                    '<span class="mw-datepicker-date" data-mw-dp-label></span>' +
                '</button>' +
                '<input type="date" id="' + dateId + '" name="li_service_date[]" class="form-control form-control-sm" hidden value="">' +
            '</td>' +
            '<td><input type="number" step="0.01" min="0" name="li_quantity[]" class="form-control form-control-sm mw-li-qty" value="1"></td>' +
            '<td><input type="number" step="0.01" min="0" name="li_unit_price[]" class="form-control form-control-sm mw-li-unit" value="0.00"></td>' +
            '<td class="mw-li-total text-right font-weight-600 pr-2">$0.00</td>' +
            '<td><button type="button" class="btn btn-sm btn-outline-danger mw-li-remove" title="Remove">&times;</button></td>' +
            '<input type="hidden" name="li_sort_order[]" value="' + tbody.querySelectorAll('.mw-li-row').length + '">' +
            '<input type="hidden" name="li_visit_id[]" value="0">' +
            '<input type="hidden" name="li_title[]" value="">';
        // Values are set as properties, never concatenated into the HTML above.
        row.querySelector('.mw-li-desc').value = data.description || data.title || '';
        row.querySelector('input[name="li_title[]"]').value = data.title || '';
        if (data.unit_price != null) row.querySelector('.mw-li-unit').value = (parseFloat(data.unit_price) || 0).toFixed(2);
        tbody.appendChild(row);
        wireRow(row);
        if (window.mwInitDatePickers) window.mwInitDatePickers(row);
        row.querySelector('.mw-li-desc').focus();
        recalc();
    }

    addBtn.addEventListener('click', function () { addRow(); });

    if (window.MwServicePicker) {
        var invPicker = MwServicePicker.attach(document.getElementById('invServicePicker'),
            <?php echo json_encode(InvoiceLineItems::catalog($db), JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]'; ?>,
            function (svc) {
                addRow({ title: svc.name, description: svc.description || svc.name, unit_price: svc.base_price });
            });
        // Mia's note suggestion (/crm/api/mia-invoice-suggestion.php)
        var miaNote = document.querySelector('textarea[name="notes"]');
        if (window.MwMiaInvoiceNote && miaNote) {
            MwMiaInvoiceNote.attach({
                note: miaNote, host: document.getElementById('miaNoteHost'), invoiceId: <?php echo (int)$invoiceId; ?>,
                getContext: function () {
                    var seen = {};
                    var services = Array.prototype.map.call(document.querySelectorAll('input[name="li_title[]"], input[name="li_description[]"]'),
                        function (i) { return i.value.trim(); }).filter(function (v) { if (!v || seen[v]) return false; seen[v] = 1; return true; });
                    return { property_id: <?php echo (int)($invoice['property_id'] ?? 0); ?>, contact_id: <?php echo (int)($invoice['contact_id'] ?? 0); ?>,
                             company_id: <?php echo (int)($invoice['company_id'] ?? 0); ?>, services: services };
                }
            });
        }
        // The client's agreed price first (/crm/api/agreed-prices.php), same as invoices/create.php.
        var agreedPid = <?php echo (int)($invoice['property_id'] ?? 0); ?>, agreedCid = <?php echo (int)($invoice['company_id'] ?? 0); ?>;
        if (agreedPid) {
            fetch('/crm/api/agreed-prices.php?property_id=' + agreedPid + (agreedCid ? '&company_id=' + agreedCid : ''), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) { if (d && d.success) invPicker.setAgreed(d.items); })
                .catch(function () {});
        }
    }

    // ── Recipients editor ──────────────────────────────
    var rcptBody  = document.getElementById('recipientsBody');
    var rcptAddBtn = document.getElementById('addRecipientBtn');

    function wireRcptRow(row) {
        var removeBtn = row.querySelector('.mw-rcpt-remove');
        if (!removeBtn) return;
        removeBtn.addEventListener('click', function () {
            // Keep at least one row visible so the form is never empty.
            if (rcptBody.querySelectorAll('.mw-rcpt-row').length <= 1) {
                row.querySelector('input[name="rcpt_email[]"]').value = '';
                row.querySelector('input[name="rcpt_name[]"]').value  = '';
                return;
            }
            row.remove();
        });
    }

    if (rcptBody) {
        rcptBody.querySelectorAll('.mw-rcpt-row').forEach(wireRcptRow);
    }

    if (rcptAddBtn) {
        rcptAddBtn.addEventListener('click', function () {
            var row = document.createElement('tr');
            row.className = 'mw-rcpt-row';
            row.innerHTML =
                '<td><input type="text" name="rcpt_name[]" class="form-control form-control-sm" placeholder="Name (optional)" value=""></td>' +
                '<td>' +
                  '<input type="email" name="rcpt_email[]" class="form-control form-control-sm" placeholder="billing@example.com" value="" required>' +
                  '<input type="hidden" name="rcpt_id[]"        value="0">' +
                  '<input type="hidden" name="rcpt_contact_id[]" value="0">' +
                '</td>' +
                '<td class="text-muted small">&mdash;</td>' +
                '<td><button type="button" class="btn btn-sm btn-outline-danger mw-rcpt-remove" title="Remove">&times;</button></td>';
            rcptBody.appendChild(row);
            wireRcptRow(row);
            row.querySelector('input[name="rcpt_email[]"]').focus();
        });
    }

    // ── Billing address toggle ─────────────────────────
    var billingToggle = document.getElementById('differentBillingAddress');
    var billingSection = document.getElementById('billingAddressSection');
    if (billingToggle && billingSection) {
        billingToggle.addEventListener('change', function () {
            billingSection.style.display = billingToggle.checked ? '' : 'none';
        });
    }

    recalc();
}());
</script>

<?php include dirname(__DIR__) . '/includes/appstack_footer.php'; ?>
