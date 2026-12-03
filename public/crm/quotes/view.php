<?php
/**
 * Quote View - Internal CRM View
 * Thin controller — business logic lives in QuoteService.
 * AppStack layout via shared includes.
 */
require_once dirname(__DIR__) . '/../loginAuth/auth.php';
require_once APP_ROOT . '/Services/Messaging/IdentityMail.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/plan-functions.php';
require_once dirname(__DIR__) . '/includes/messaging.php';
require_once dirname(__DIR__) . '/includes/roi-functions.php';
require_once APP_ROOT . '/Modules/Quotes/Services/QuoteService.php';
require_once APP_ROOT . '/Modules/Quotes/Services/QuoteRecipientService.php';
require_once APP_ROOT . '/Modules/Comms/Services/BuildingManagerService.php';   // Yui: who manages the building
// Note: pdf_bootstrap.php and PdfGenerator.php are loaded lazily below only when PDF generation is needed

requireLogin();
$user = getCurrentUser();
requirePermission('billing.view');

$quoteId = isset($_GET['id']) ? intval($_GET['id']) : 0;

if (!$quoteId) {
    header('Location: index.php');
    exit;
}

$db  = getDB();
$svc = new QuoteService($db);
$recipientSvc = new QuoteRecipientService($db);

$quote = $svc->getWithContact($quoteId);

if (!$quote) {
    header('Location: index.php');
    exit;
}

$lineItems = $svc->getLineItems($quoteId);

// Smart conversion detection: single distinct service_type → one-click; multiple → multi-plan flow
$distinctServiceTypes = array_unique(array_filter(array_column($lineItems, 'service_type')));
$quoteIsSingleService = (count($distinctServiceTypes) <= 1);

// Quote → plan allocation state. A quote's line items are *assigned* to plans
// (quote_line_items.plan_id). getQuoteLineItemsWithStatus() exposes converted_plan_id,
// which is null when an item is unassigned OR its plan was deleted — so orphaned items
// correctly read as available again. This drives the allocation coverage UI below.
$quotePlans        = getPlansForQuote($quoteId);
$quoteItemsStatus  = getQuoteLineItemsWithStatus($quoteId);
$allocTotal        = count($quoteItemsStatus);
$allocAssigned     = 0;
$allocUnassigned   = [];
foreach ($quoteItemsStatus as $qis) {
    if (!empty($qis['converted_plan_id'])) {
        $allocAssigned++;
    } else {
        $allocUnassigned[] = $qis;
    }
}
$allocAvailable = max(0, $allocTotal - $allocAssigned);
$allocPct       = $allocTotal > 0 ? (int)round($allocAssigned / $allocTotal * 100) : 0;
$allocFully     = ($allocTotal > 0 && $allocAvailable === 0 && !empty($quotePlans));
$allocNone      = ($allocAssigned === 0);

// Get activity for this quote
// Note: activity_log.quote_id column may not exist in older databases
$activities = [];
try {
    $stmt = $db->prepare("
        SELECT a.*, u.full_name
        FROM activity_log a
        LEFT JOIN users u ON a.user_id = u.id
        WHERE a.quote_id = ?
        ORDER BY a.created_at DESC
        LIMIT 10
    ");
    $stmt->execute([$quoteId]);
    $activities = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // activity_log table doesn't have quote_id column in this database version
    error_log("Activity log query failed - quote_id column may not exist: " . $e->getMessage());
    $activities = [];
}

// Get notes for this quote
$quoteNotes = getQuoteNotes($quoteId);

// Handle actions
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $message = 'Security token expired. Please refresh the page and try again.';
        $messageType = 'error';
        error_log("CSRF verification failed for quote {$quoteId} send action");
    } else {
    $action = $_POST['action'] ?? '';

    if ($action === 'send') {
      // One place for a send (QuoteSendService, 2026-10-15) — the same steps Sam's iPhone desk uses.
      try {
        require_once APP_ROOT . '/Modules/Quotes/Services/QuoteSendService.php';
        $res = (new QuoteSendService($db))->send($quoteId, $user);
        $message     = $res['ok'] ? $res['message'] : 'Error: ' . $res['message'];
        $messageType = $res['ok'] ? 'success' : 'error';
        if ($res['ok'] && $res['status']) $quote['status'] = $res['status'];
      } catch (\Throwable $e) {
        $message = 'Error sending quote: ' . $e->getMessage();
        $messageType = 'error';
        error_log("Quote send exception for {$quoteId}: " . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
      }
    }

    if ($action === 'approve_verbal' && !QuoteService::canApproveVerbally((string)$quote['status'])) {
        // A second approval would make a second job in the tray (Fable review 2026-10-12).
        $message     = $quote['status'] === 'accepted'
            ? 'This quote is already accepted.'
            : 'This quote was declined. Send it again before recording a verbal yes.';
        $messageType = 'error';
        $action      = '';
    }

    if ($action === 'approve_verbal') {
        $approverName = trim($_POST['approver_name'] ?? '');
        if (empty($approverName)) {
            $resolved     = $svc->resolveContact($quote);
            $approverName = $resolved['name'] ?: 'Customer (verbal)';
        }

        try {
            $oldStatus = $quote['status'];
            $svc->approveVerbal($quoteId, $approverName, $user['name'] ?? '', $_SERVER['REMOTE_ADDR']);
            trackFieldChange('quote', $quoteId, 'status', $oldStatus, 'accepted', $user['id']);
            logActivityExtended($user['id'], 'Quote approved (verbal)', "Approved on behalf of {$approverName} by {$user['name']}", null, null, $quoteId);
            $quote['status'] = 'accepted';
            // Sam's line-by-line summary + a job in the Unscheduled tray (QuoteApprovalService).
            try {
                require_once APP_ROOT . '/Modules/Sales/Services/QuoteApprovalService.php';
                (new QuoteApprovalService($db))->afterApproval($quoteId);
            } catch (Throwable $e) {
                error_log('[quote approval] verbal: ' . $e->getMessage());
            }
            $message         = "Quote approved (verbal confirmation from {$approverName}).";
            $messageType     = 'success';
        } catch (Exception $e) {
            error_log("Quote verbal approval error: " . $e->getMessage());
            $message     = 'Error approving quote. Please try again.';
            $messageType = 'error';
        }
    }

    // The owner declines for the client (a phone no, or silence) or undoes it. Same state the client's own decline
    // makes; sends nothing. QuoteService::decline() / reopen() are the one write path (page + Sam's flow line).
    if (($action === 'decline' || $action === 'reopen') && function_exists('userHasPermission') && !userHasPermission('billing.edit')) {
        $message     = 'You do not have permission to change a quote\'s status.';
        $messageType = 'error';
        $action      = '';
    }
    if ($action === 'decline' || $action === 'reopen') {
        $oldStatus = (string)$quote['status'];
        $reasonKey = (string)($_POST['lost_reason'] ?? '');
        $done      = $action === 'decline' ? $svc->decline($quoteId, $reasonKey) : $svc->reopen($quoteId);
        if ($done) {
            $newStatus = $action === 'decline' ? 'declined' : 'sent';
            trackFieldChange('quote', $quoteId, 'status', $oldStatus, $newStatus, $user['id']);
            $why = ($action === 'decline' && isset(QuoteService::LOST_REASONS[$reasonKey])) ? ' (' . QuoteService::LOST_REASONS[$reasonKey] . ')' : '';
            logActivityExtended($user['id'], $action === 'decline' ? 'Quote declined' : 'Quote reopened',
                ($action === 'decline' ? 'Declined' : 'Reopened') . " by {$user['name']}{$why}", null, null, $quoteId);
            $quote       = $svc->getWithContact($quoteId) ?: $quote;
            $message     = $action === 'decline' ? 'Quote marked declined. Nothing was sent to the client.' : 'Quote reopened (sent).';
            $messageType = 'success';
        } else {
            $message     = $action === 'decline' ? 'Only a sent quote the client has not answered can be declined.' : 'Only a declined quote can be reopened.';
            $messageType = 'error';
        }
    }

    if ($action === 'send_followup') {
        // A stale tab must not email a client about a quote that was declined or answered meanwhile.
        $fuNow = $db->prepare("SELECT status FROM quotes WHERE id = ?");
        $fuNow->execute([$quoteId]);
        if (!QuoteService::canDecline((string)$fuNow->fetchColumn())) {
            $message     = 'That quote is no longer waiting for an answer, so no follow-up was sent.';
            $messageType = 'error';
            $action      = '';
        }
    }

    if ($action === 'send_followup') {
        $customer              = $svc->resolveContact($quote);
        $customerEmail         = $customer['email'];
        $customerPhone         = $customer['phone'];
        $customerName          = $customer['name'];
        $firstName             = $customer['first_name'] ?: 'there';
        $customerConsentsToSms = $customer['contact_id']
            ? hasSmConsent((int)$customer['contact_id'])
            : false;

        if (!$customerEmail) {
            $message     = 'Error: No email address found for this quote contact.';
            $messageType = 'error';
        } else {
            require_once APP_ROOT . '/Services/Messaging/EmailWrapper.php';

            $svc->ensureAccessToken($quoteId, $quote);
            $quoteUrl     = "https://" . $_SERVER['HTTP_HOST'] . "/customer/quote.php?token=" . $quote['access_token'];
            $companyInfo  = EmailWrapper::getCompanyInfo();

            $tplVars = [
                '{{customer_first_name}}' => $firstName,
                '{{customer_name}}'       => $customerName,
                '{{quote_number}}'        => $quote['quote_number'],
                '{{quote_amount}}'        => formatCurrency($quote['amount']),
                '{{quote_valid_until}}'   => formatDate($quote['valid_until']),
                '{{company_name}}'        => $companyInfo['company_name'],
                '{{company_phone}}'       => $companyInfo['company_phone'],
            ];

            $tpl     = loadEmailTemplate('quote_followup', $tplVars);
            $subject = $tpl['subject'] ?? 'Following up on your ' . _idFromName() . ' quote (' . $quote['quote_number'] . ')';
            $body    = EmailWrapper::wrap($tpl['body_html'] ?? '', 'Open the quote', $quoteUrl, $companyInfo);

            $pixelUrl = "https://" . $_SERVER['HTTP_HOST'] . "/crm/api/track-quote-open.php?t=" . urlencode($quote['access_token']);
            $body = str_replace('</body>', '<img src="' . htmlspecialchars($pixelUrl) . '" width="1" height="1" alt="" style="display:none;border:none;" /></body>', $body);

            $ccEmails    = $recipientSvc->ccEmailsForQuote($quote, $customer['contact_id'], $customerEmail);
            $emailResult = sendEmail($customerEmail, $subject, $body, null, '', [], $ccEmails);

            if ($emailResult['success']) {
                $svc->recordFollowUp($quoteId);

                // SMS notification (if consented) — no URL, just a nudge
                if ($customerPhone && $customerConsentsToSms) {
                    $smsMsg = "Hi {$firstName}, following up on " . _idFromName() . " quote #{$quote['quote_number']}. Check your email for the link." . _idSmsTail('Questions? Call');
                    sendSms($customerPhone, $smsMsg);
                }

                logActivityExtended($user['id'], 'Follow-up sent', "Quote follow-up email sent to {$customerEmail}" . ($ccEmails ? ' (cc: ' . implode(', ', $ccEmails) . ')' : ''), null, null, $quoteId);

                $message     = 'Follow-up sent successfully to ' . $customerEmail . '.';
                $messageType = 'success';

                // Reload quote to show updated follow_up_count
                $quote = $svc->getWithContact($quoteId) ?: $quote;
            } else {
                $message = 'Error sending follow-up. Please check the email address and try again.';
                $messageType = 'error';
            }
        }
    }

    if ($action === 'set_recipient') {
        // Who this quote goes to. Changes quotes.contact_id only — never a contact record.
        $result = $recipientSvc->setRecipient($quoteId, (int)($_POST['recipient_contact_id'] ?? 0), (int)$user['id']);
        if ($result['ok']) {
            header("Location: view.php?id={$quoteId}&recipient=1");
            exit;
        }
        $message     = $result['message'];
        $messageType = 'error';
    }

    if ($action === 'line_choice_quote' || $action === 'line_lock') {
        // Client tick boxes on the quote page (QuoteLineChoiceService, migration 1315).
        require_once APP_ROOT . '/Modules/Quotes/Services/QuoteLineChoiceService.php';
        $lc = new QuoteLineChoiceService($db);
        if (QuoteLineChoiceService::ready($db)) {
            if ($action === 'line_choice_quote') {
                $v = (string)($_POST['allow_line_decline'] ?? '');
                $lc->setAllowed($quoteId, $v === '' ? null : $v === '1');
            } else {
                $lc->setLocked($quoteId, (int)($_POST['line_item_id'] ?? 0), !empty($_POST['locked']));
            }
        }
        header("Location: view.php?id={$quoteId}#lineItemsTable");
        exit;
    }

    if ($action === 'line_edit') {
        // Edit one service in place (QuoteService::updateLineItem). Same permission as the status buttons.
        if (!function_exists('userHasPermission') || !userHasPermission('billing.edit')) {
            $message     = 'You do not have permission to change services on this quote.';
            $messageType = 'error';
        } else {
            $lineRes = $svc->updateLineItem($quoteId, (int)($_POST['line_item_id'] ?? 0), $_POST, (int)$user['id']);
            if ($lineRes['ok']) {
                header("Location: view.php?id={$quoteId}&line_saved=1#lineItemsTable");
                exit;
            }
            $message     = $lineRes['message'];
            $messageType = 'error';
            // Keep that line's editor open with what was typed, so the owner can fix it.
            $lineEditOpenId = (int)($_POST['line_item_id'] ?? 0);
            $lineEditValues = $_POST;
        }
    }

    if ($action === 'building_manager') {
        // Yui asked "Is X the property manager for this building?" — the owner's Yes / No.
        if (!empty($quote['property_id']) && function_exists('userHasAnyPermission') && userHasAnyPermission(['clients.edit'])) {
            $bm = new BuildingManagerService($db);
            $bmContact = (int)($_POST['contact_id'] ?? 0);
            if (($_POST['answer'] ?? '') === 'yes') $bm->confirm((int)$quote['property_id'], $bmContact);
            elseif (($_POST['answer'] ?? '') === 'no') $bm->decline((int)$quote['property_id'], $bmContact);
        }
        header("Location: view.php?id={$quoteId}&recipient=1");
        exit;
    }

    if ($action === 'set_cc') {
        $recipientSvc->setCcEnabled($quoteId, !empty($_POST['cc_property_manager']), (int)$user['id']);
        header("Location: view.php?id={$quoteId}&recipient=1");
        exit;
    }

    if ($action === 'set_cc_contact') {
        // Which property manager to copy on this quote ('' = automatic).
        $recipientSvc->setCcContact($quoteId, (int)($_POST['cc_contact_id'] ?? 0) ?: null, (int)$user['id']);
        header("Location: view.php?id={$quoteId}&recipient=1");
        exit;
    }

    if ($action === 'cc_add') {
        // Typed CC addresses: kept on this quote and remembered for the building.
        $res = $recipientSvc->addCcEmails($quoteId, (string)($_POST['cc_emails'] ?? ''), (int)$user['id']);
        if ($res['ok'] && !$res['invalid']) {
            header("Location: view.php?id={$quoteId}&recipient=1");
            exit;
        }
        $message     = $res['message'] . ($res['ok'] && $res['invalid'] ? ' Not added (not an email): ' . implode(', ', $res['invalid']) : '');
        $messageType = 'error';
    }

    if ($action === 'cc_remove') {
        // Off this quote only; the building's remembered list is untouched.
        $recipientSvc->removeCcEmail($quoteId, (string)($_POST['cc_email'] ?? ''), (int)$user['id']);
        header("Location: view.php?id={$quoteId}&recipient=1");
        exit;
    }

    if ($action === 'update_contact') {
        // Update contact details from quote view (AJAX or form)
        $contactId = intval($_POST['contact_id'] ?? 0);
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName = trim($_POST['last_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');

        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

        if (!$contactId) {
            if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'No contact linked to this quote.']); exit; }
            $message = 'No contact linked to this quote.';
            $messageType = 'error';
        } elseif (empty($firstName)) {
            if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'First name is required.']); exit; }
            $message = 'First name is required.';
            $messageType = 'error';
        } else {
            try {
                $stmt = $db->prepare("
                    UPDATE contacts SET
                        first_name = ?,
                        last_name = ?,
                        email = ?,
                        phone = ?
                    WHERE id = ?
                ");
                $stmt->execute([$firstName, $lastName, $email, $phone, $contactId]);

                logActivityExtended($user['id'], 'Contact updated', "Updated contact #{$contactId}: {$firstName} {$lastName}", null, null, $quoteId);

                // If this is an AJAX request, return JSON
                if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => true, 'message' => 'Contact updated.']);
                    exit;
                }

                // Otherwise redirect back
                header("Location: view.php?id={$quoteId}&saved=1");
                exit;
            } catch (Exception $e) {
                error_log("Contact update error: " . $e->getMessage());
                if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => 'Database error.']);
                    exit;
                }
                $message = 'Error updating contact.';
                $messageType = 'error';
            }
        }
    }

    if ($action === 'convert_to_job') {
        $result = createPlanFromQuote($quoteId, (int)$user['id']);
        if ($result['success']) {
            header("Location: ../jobs/view.php?id={$result['plan_id']}&created=1");
            exit;
        } elseif (!empty($result['fully_allocated'])) {
            // Nothing left to convert — every service is already assigned to a plan.
            // Refresh back to the quote so the allocation card shows the existing plans
            // (rather than surfacing a dead-end error from a stale form submit).
            header("Location: view.php?id={$quoteId}&fully_allocated=1");
            exit;
        } else {
            $message = "Error creating plan: " . implode(' ', $result['errors']);
            $messageType = 'error';
        }
    }

    if ($action === 'delete') {
        // Check if any job plans reference this quote
        $stmt = $db->prepare("SELECT COUNT(*) FROM job_plans WHERE quote_id = ?");
        $stmt->execute([$quoteId]);
        $planCount = (int)$stmt->fetchColumn();

        if ($planCount > 0) {
            $message = "Cannot delete this quote — {$planCount} job plan(s) are linked to it. Delete the plans first.";
            $messageType = 'error';
        } else {
            try {
                $db->beginTransaction();

                // Keep the quote's history: cut the link, never delete audit rows (Fable audit #25).
                require_once APP_ROOT . '/Modules/Technology/Services/AuditTrail.php';
                AuditTrail::detachQuote($db, $quoteId);

                // quote_line_items and quote_notes cascade automatically via FK
                $db->prepare("DELETE FROM quotes WHERE id = ?")->execute([$quoteId]);

                $db->commit();

                // Log after commit (quote is gone, log under property/contact context)
                logActivityExtended($user['id'], 'Quote deleted', "Deleted quote {$quote['quote_number']} (#{$quoteId}) — its earlier activity rows are kept with quote_id cleared");

                // Redirect to quotes list
                header("Location: ../quotes_appstack.php?deleted=1");
                exit;
            } catch (Exception $e) {
                $db->rollBack();
                error_log("Quote delete error: " . $e->getMessage());
                $message = 'Error deleting quote. Please try again.';
                $messageType = 'error';
            }
        }
    }
    } // end CSRF verified
} // end POST

$csrfToken = generateCSRFToken();

if (isset($_GET['recipient'])) {
    $message = 'Quote recipient updated.';
    $messageType = 'success';
}

// "Send to" picker + property-manager CC (QuoteRecipientService, migration 1186)
$recipientOptions   = $recipientSvc->pickerOptions($quote);
$recipientResolved  = $svc->resolveContact($quote);
$recipientCurrentId = (int)($recipientResolved['contact_id'] ?? 0);
// Shown even when the box is unticked, so it can be ticked again (a chosen manager wins over the guess).
$recipientCc        = !empty($quote['property_id'])
    ? $recipientSvc->ccForQuote(array_merge($quote, ['cc_property_manager' => 1]), $recipientCurrentId ?: null, $recipientResolved['email'])
    : null;
// Yui: the building's manager on file, or her guess to confirm (BuildingManagerService). Never breaks the page.
$bmOnFile = null;
$bmSuggest = null;
if (!empty($quote['property_id']) && !$recipientCc) {
    try {
        $bmSvc = new BuildingManagerService($db);
        $bmOnFile = $bmSvc->onFile((int)$quote['property_id']);
        if (!$bmOnFile && function_exists('userHasAnyPermission') && userHasAnyPermission(['clients.edit'])) {
            $bmSuggest = $bmSvc->suggest((int)$quote['property_id']);
        }
    } catch (Throwable $e) {
        error_log('Building manager (Yui): ' . get_class($e));
    }
}
$ccChosenId         = (int)($quote['cc_contact_id'] ?? 0);
$ccPickerAvailable  = array_key_exists('cc_contact_id', $quote);
$ccExtraEmails      = $recipientSvc->ccEmailsAvailable() ? $recipientSvc->extraEmailsForQuote($quote) : [];
$ccTypedAvailable   = $recipientSvc->ccEmailsAvailable();
$recipientCcOn      = !array_key_exists('cc_property_manager', $quote) || (int)$quote['cc_property_manager'] === 1;
$recipientCanToggle = array_key_exists('cc_property_manager', $quote);

// Check for saved message
if (isset($_GET['saved'])) {
    $message = 'Quote saved successfully!';
    $messageType = 'success';
}
if (isset($_GET['line_saved'])) {
    $message = 'Service saved. Totals updated.';
    $messageType = 'success';
}
if (isset($_GET['pdf_generated'])) {
    $message = 'PDF generated successfully.';
    $messageType = 'success';
}

$pageTitle = 'Quote ' . htmlspecialchars($quote['quote_number']);
$activePage = 'quotes';
?>
<?php include dirname(__DIR__) . '/includes/appstack_head.php'; ?>

          <!-- Session Alert Display -->
          <?php if (isset($_SESSION['alert'])):
              $alert = $_SESSION['alert'];
              $alertClass = [
                  'error' => 'alert-danger',
                  'warning' => 'alert-warning',
                  'success' => 'alert-success',
                  'info' => 'alert-info'
              ][$alert['type']] ?? 'alert-info';
          ?>
              <div class="alert <?php echo $alertClass; ?> alert-dismissible fade show" role="alert">
                  <strong><?php echo ucfirst($alert['type']); ?>:</strong> <?php echo h($alert['message']); ?>
                  <button type="button" class="btn-close" data-dismiss="alert" aria-label="Close"></button>
              </div>
              <?php unset($_SESSION['alert']); ?>
          <?php endif; ?>

          <a href="index.php" class="mw-back-link">&larr; Back to Quotes</a>

          <!-- PRODUCTION DEBUG PANELS: Auto-collapse unless there are issues -->
          <?php
              // Determine if we should show debug panels
              $showDebug = isset($_GET['debug']) || isset($_GET['_debug']);

              // Show if this was a POST request
              $wasPostRequest = $_SERVER['REQUEST_METHOD'] === 'POST';
          ?>

          <!-- POST Result Message -->
          <?php if ($message): ?>
          <div class="alert <?php echo $messageType === 'success' ? 'alert-success' : 'alert-danger'; ?> alert-dismissible fade show">
              <?php echo htmlspecialchars($message); ?>
              <button type="button" class="btn-close" data-dismiss="alert" aria-label="Close"></button>
          </div>
          <?php elseif ($wasPostRequest): ?>
          <div class="alert alert-warning">
              <strong>Warning:</strong> Form was submitted but no action was taken. This may indicate a session timeout — try refreshing the page.
          </div>
          <?php endif; ?>

          <?php
              // Contact · SMS consent · Access: one quiet line; it only colours when something needs attention.
              // The one ladder (QuoteRecipientService::resolveContact via $recipientResolved) — not a second copy here.
              $debugEmail = $recipientResolved['email'];
              $debugPhone = $recipientResolved['phone'];
              $hasEmailIssue = empty($debugEmail);
              $hasPhoneIssue = empty($debugPhone);
              $smsContactId = !empty($quote['qr_contact_id']) ? $quote['qr_contact_id'] : (!empty($quote['contact_id']) ? $quote['contact_id'] : ($quote['prop_contact_id'] ?? null));
              $smsContactSource = !empty($quote['qr_contact_id']) ? 'quote request' : (!empty($quote['contact_id']) ? 'primary contact' : (!empty($quote['prop_contact_id']) ? 'property contact' : 'none'));
              $smsPrefs = null;
              if ($smsContactId) {
                  $smsStmt = $db->prepare("SELECT receive_sms, consent_sms FROM contacts WHERE id = ?");
                  $smsStmt->execute([$smsContactId]);
                  $smsPrefs = $smsStmt->fetch(PDO::FETCH_ASSOC) ?: null;
              }
              $hasSmsConsent = $smsPrefs && (!empty($smsPrefs['receive_sms']) || !empty($smsPrefs['consent_sms']));
              $checksOpen = $hasEmailIssue || isset($_GET['debug']) || isset($_GET['_debug']);
              $contactState = $hasEmailIssue ? 'bad' : ($hasPhoneIssue && $quote['status'] === 'draft' ? 'warn' : '');
          ?>
          <div class="mw-qv-checks<?php echo $checksOpen ? ' is-open' : ''; ?>" id="mwQvChecks">
              <button type="button" class="mw-qv-checks-bar" onclick="document.getElementById('mwQvChecks').classList.toggle('is-open')" aria-expanded="<?php echo $checksOpen ? 'true' : 'false'; ?>">
                  <span class="mw-qv-check <?php echo $contactState ? 'is-' . $contactState : ''; ?>">Contact<?php echo $hasEmailIssue ? ': no email' : ($contactState === 'warn' ? ': no phone' : ''); ?></span>
                  <span class="mw-qv-check-dot" aria-hidden="true">&middot;</span>
                  <span class="mw-qv-check">SMS consent<?php echo $smsContactId ? ($hasSmsConsent ? ': yes' : ': no') : ': no contact'; ?></span>
                  <span class="mw-qv-check-dot" aria-hidden="true">&middot;</span>
                  <span class="mw-qv-check">Access<?php echo empty($quote['access_token']) ? ': link on first send' : ''; ?></span>
                  <span class="mw-qv-checks-more">Details</span>
              </button>
              <div class="mw-qv-checks-panel">
                  <table class="mw-qv-checks-table">
                      <tr><th>Email</th><td><?php echo $debugEmail ? htmlspecialchars($debugEmail) : 'None: sending will fail'; ?>
                          <small>qr <?php echo htmlspecialchars($quote['qr_email'] ?? '-'); ?> · contact <?php echo htmlspecialchars($quote['contact_email'] ?? '-'); ?> · property <?php echo htmlspecialchars($quote['prop_contact_email'] ?? '-'); ?> · billing <?php echo htmlspecialchars($quote['billing_email'] ?? '-'); ?></small></td></tr>
                      <tr><th>Phone</th><td><?php echo $debugPhone ? htmlspecialchars($debugPhone) : 'None: the text will not send'; ?>
                          <small>qr <?php echo htmlspecialchars($quote['qr_phone'] ?? '-'); ?> · contact <?php echo htmlspecialchars($quote['contact_phone'] ?? '-'); ?> · property <?php echo htmlspecialchars($quote['prop_contact_phone'] ?? '-'); ?> · billing <?php echo htmlspecialchars($quote['billing_phone'] ?? '-'); ?></small></td></tr>
                      <tr><th>SMS consent</th><td><?php
                          if ($smsContactId) {
                              echo $hasSmsConsent ? 'Opted in' : 'Not consented (receive_sms=' . htmlspecialchars((string)($smsPrefs['receive_sms'] ?? '0')) . ', consent_sms=' . htmlspecialchars((string)($smsPrefs['consent_sms'] ?? '0')) . ')';
                              echo ' <small>contact ' . htmlspecialchars((string)$smsContactId) . ' (' . $smsContactSource . ')</small>';
                          } else { echo 'Cannot check: no contact linked'; } ?></td></tr>
                      <tr><th>Access token</th><td><?php echo !empty($quote['access_token']) ? 'Set (' . htmlspecialchars(substr($quote['access_token'], 0, 8)) . '...)' : 'Not set'; ?>
                          <small>expires <?php echo !empty($quote['token_expires_at']) ? htmlspecialchars($quote['token_expires_at']) : 'not set'; ?></small></td></tr>
                  </table>
              </div>
          </div>

          <!-- Message now shown at top of page -->

          <?php
              $qStatus     = (string)$quote['status'];
              $qOpen       = in_array($qStatus, ['sent', 'viewed'], true);
              $daysSent    = $quote['sent_at'] ? (int)floor((time() - strtotime($quote['sent_at'])) / 86400) : 0;
              $fuCount     = (int)($quote['follow_up_count'] ?? 0);
              $canFollowUp = $qOpen && $daysSent >= 2;
              $canEditStatus = !function_exists('userHasPermission') || userHasPermission('billing.edit');
              $lostLabel   = QuoteService::LOST_REASONS[(string)($quote['lost_reason'] ?? '')] ?? '';
              // One primary action by where the quote is; everything else sits in More.
              $primary = $qStatus === 'draft' ? 'send' : ($canFollowUp ? 'followup' : ($qOpen ? 'resend' : ($qStatus === 'declined' && $canEditStatus ? 'reopen' : ($qStatus === 'expired' ? 'resend' : ($qStatus === 'accepted' ? 'accepted' : 'none')))));
              $postBtn = static function (string $action, string $label, string $icon, string $cls, string $csrf, string $confirm = '') {
                  return '<form method="POST" class="d-inline"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '">'
                      . '<input type="hidden" name="action" value="' . $action . '">'
                      . '<button type="submit" class="' . $cls . '"' . ($confirm !== '' ? ' onclick="return confirm(\'' . htmlspecialchars($confirm, ENT_QUOTES) . '\')"' : '') . '>'
                      . ($icon !== '' ? '<i data-feather="' . $icon . '" class="mr-1"></i>' : '') . $label . '</button></form>';
              };
              $fuLabel = 'Send Follow-Up' . ($fuCount > 0 ? ' <small>(#' . ($fuCount + 1) . ')</small>' : '');
              $fuConfirm = 'Send a follow-up email to this customer about quote ' . $quote['quote_number'] . '?';
          ?>
          <div class="mw-page-header mw-qv-head">
              <div>
                  <h1 class="h3 mb-1"><?php echo htmlspecialchars($quote['quote_number']); ?></h1>
                  <div class="mw-qv-sub">
                      <?php echo getStatusBadge($quote['status']); ?>
                      <?php if ($qStatus === 'declined' && $lostLabel !== ''): ?>
                          <span class="mw-qv-reason"><?php echo htmlspecialchars($lostLabel); ?></span>
                      <?php endif; ?>
                      <?php if ($quote['title']): ?>
                          <span class="ml-2 text-muted"><?php echo htmlspecialchars($quote['title']); ?></span>
                      <?php endif; ?>
                  </div>
              </div>
              <div class="mw-header-actions mw-qv-actions">
                  <?php if ($primary === 'send'): ?>
                      <?php echo $postBtn('send', 'Send to Customer', 'send', 'btn btn-primary', $csrfToken); ?>
                  <?php elseif ($primary === 'followup'): ?>
                      <?php echo $postBtn('send_followup', $fuLabel, 'bell', 'btn btn-primary', $csrfToken, $fuConfirm); ?>
                  <?php elseif ($primary === 'resend'): ?>
                      <?php echo $postBtn('send', $qStatus === 'expired' ? 'Resend Link' : 'Resend', 'send', 'btn btn-primary', $csrfToken); ?>
                  <?php elseif ($primary === 'reopen'): ?>
                      <?php echo $postBtn('reopen', 'Reopen', 'rotate-ccw', 'btn btn-primary', $csrfToken, 'Reopen ' . $quote['quote_number'] . '? It goes back to Sent. Nothing is sent to the client.'); ?>
                  <?php elseif ($primary === 'accepted'): ?>
                      <?php if (!empty($quote['is_contract'])): ?>
                          <a href="../contracts/create.php?quote_id=<?php echo $quoteId; ?>" class="btn btn-primary">
                              <i data-feather="pen-tool" class="mr-1"></i> Create Contract
                          </a>
                      <?php elseif ($allocNone): ?>
                          <?php if ($quoteIsSingleService): ?>
                              <?php echo $postBtn('convert_to_job', 'Convert to Job', 'zap', 'btn btn-primary', $csrfToken); ?>
                          <?php else: ?>
                              <a href="../jobs/create-from-quote.php?quote_id=<?php echo $quoteId; ?>" class="btn btn-primary">
                                  <i data-feather="layers" class="mr-1"></i> Create Plans
                              </a>
                          <?php endif; ?>
                      <?php elseif ($allocAvailable > 0): ?>
                          <a href="../jobs/create-from-quote.php?quote_id=<?php echo $quoteId; ?>" class="btn btn-primary">
                              <i data-feather="layers" class="mr-1"></i> Assign Remaining (<?php echo (int)$allocAvailable; ?>)
                          </a>
                      <?php else: ?>
                          <a href="#mw-job-plans" class="btn btn-outline-primary">
                              <i data-feather="check-circle" class="mr-1"></i> View Plans (<?php echo count($quotePlans); ?>)
                          </a>
                      <?php endif; ?>
                  <?php endif; ?>

                  <div class="dropdown mw-qv-more">
                      <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">More</button>
                      <div class="dropdown-menu dropdown-menu-right">
                          <a class="dropdown-item" href="create.php?id=<?php echo $quoteId; ?>">Edit</a>
                          <button type="button" class="dropdown-item" onclick="openPreviewDrawer()" title="See the quote the way the client sees it">Preview as Client</button>
                          <a class="dropdown-item" href="../documents/generate_pdf.php?type=quote&amp;id=<?php echo $quoteId; ?>&amp;action=download">Download PDF</a>
                          <form method="POST" action="../documents/generate_pdf.php?type=quote&amp;id=<?php echo $quoteId; ?>&amp;action=generate">
                              <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                              <button type="submit" class="dropdown-item">Regenerate PDF</button>
                          </form>
                          <?php if ($qOpen && $primary !== 'resend'): ?>
                              <form method="POST"><input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>"><input type="hidden" name="action" value="send"><button type="submit" class="dropdown-item">Resend</button></form>
                          <?php elseif ($qStatus === 'accepted' || $qStatus === 'declined'): ?>
                              <form method="POST"><input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>"><input type="hidden" name="action" value="send"><button type="submit" class="dropdown-item">Resend Link</button></form>
                          <?php endif; ?>
                          <?php if ($canFollowUp && $primary !== 'followup'): ?>
                              <form method="POST"><input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>"><input type="hidden" name="action" value="send_followup"><button type="submit" class="dropdown-item" onclick="return confirm('<?php echo htmlspecialchars($fuConfirm, ENT_QUOTES); ?>')">Send Follow-Up</button></form>
                          <?php endif; ?>
                          <?php if (QuoteService::canApproveVerbally($qStatus) && $qStatus !== 'expired'): ?>
                              <button type="button" class="dropdown-item" onclick="showApproveModal()">Approve (Verbal)</button>
                          <?php endif; ?>
                          <?php if ($canEditStatus && QuoteService::canDecline($qStatus)): ?>
                              <button type="button" class="dropdown-item" onclick="showDeclineModal()">Decline</button>
                          <?php endif; ?>
                          <div class="dropdown-divider"></div>
                          <button type="button" class="dropdown-item mw-qv-danger" onclick="confirmDeleteQuote()">Delete</button>
                      </div>
                  </div>
              </div>
          </div>

          <div class="mw-content-grid">
              <div>
                  <?php // Otto sits to the left of the customer card when the property is missing a pin, border or measurement
                  $ottoPropertyId = (int)($quote['property_id'] ?? 0);
                  $ottoOnlyGaps = true;   // on a quote Otto shows up only when the property still lacks a pin, border or measurement
                  ob_start();
                  if (is_file(dirname(__DIR__) . '/includes/otto-property-card.php')) include dirname(__DIR__) . '/includes/otto-property-card.php';
                  $ottoHtml = trim((string)ob_get_clean()); ?>
                  <div class="mw-cust-row<?php echo $ottoHtml !== '' ? ' has-otto' : ''; ?>">
                  <?php echo $ottoHtml; ?>
                  <!-- Customer Info -->
                  <div class="card">
                      <div class="card-header d-flex justify-content-between align-items-center">
                          <h5 class="card-title mb-0">Customer Information</h5>
                          <?php
                              $editContactId = $quote['qr_contact_id'] ?? $quote['contact_id'] ?? $quote['prop_contact_id'] ?? null;
                          ?>
                          <?php if ($editContactId): ?>
                              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="showContactEditModal()" title="Changes this person's name, email and phone everywhere in the CRM. To send the quote to someone else, use Send to below.">
                                  <i data-feather="edit-2" style="width: 14px; height: 14px;"></i> Edit this contact's details
                              </button>
                          <?php endif; ?>
                      </div>
                      <div class="card-body">
                          <?php
                              // For commercial properties, show company. For residential, show contact name as primary
                              $isResidential = $quote['property_type'] === 'residential';

                              // Name resolution lives in QuoteService::resolveDisplayName():
                              // individual person first (qr → company contact → site contact),
                              // then the strata/company bill-to entity ("Entity C/O Company"),
                              // then 'N/A'. Keeps residential quotes unchanged while fixing the
                              // blank name on company/strata quotes with no linked person.
                              $contactName = $svc->resolveDisplayName($quote);

                              // Email/phone: first non-empty across the same contact ladder,
                              // then company billing fields.
                              $firstNonEmpty = static function (array $vals) {
                                  foreach ($vals as $v) {
                                      if (trim((string)$v) !== '') { return $v; }
                                  }
                                  return 'N/A';
                              };
                              $contactEmail = $firstNonEmpty([
                                  $quote['qr_email'] ?? '', $quote['contact_email'] ?? '',
                                  $quote['prop_contact_email'] ?? '', $quote['billing_email'] ?? '',
                              ]);
                              $contactPhone = $firstNonEmpty([
                                  $quote['qr_phone'] ?? '', $quote['contact_phone'] ?? '',
                                  $quote['prop_contact_phone'] ?? '', $quote['billing_phone'] ?? '',
                              ]);
                          ?>
                          <?php if (!$isResidential && $quote['company_name']): ?>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Company</span>
                              <span class="mw-detail-value"><?php echo htmlspecialchars($quote['company_name']); ?></span>
                          </div>
                          <?php endif; ?>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label"><?php echo $isResidential ? 'Owner Name' : 'Contact'; ?></span>
                              <span class="mw-detail-value"><?php echo htmlspecialchars($contactName); ?></span>
                          </div>
                          <?php // The Send-to block below already names the recipient and their address: no second copy of it.
                          $emailInSendTo = $recipientCurrentId && !empty($recipientResolved['email']) && strcasecmp(trim((string)$contactEmail), trim((string)$recipientResolved['email'])) === 0; ?>
                          <?php if (!$emailInSendTo): ?>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Email</span>
                              <span class="mw-detail-value"><?php echo htmlspecialchars($contactEmail); ?></span>
                          </div>
                          <?php endif; ?>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Phone</span>
                              <span class="mw-detail-value"><?php echo formatPhone($contactPhone); ?></span>
                          </div>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Property</span>
                              <span class="mw-detail-value">
                                  <?php echo htmlspecialchars($quote['property_address'] . ', ' . $quote['property_city']); ?>
                              </span>
                          </div>

                          <!-- Send to: who this quote goes to (changes the quote only, never a contact) -->
                          <div class="mw-quote-recipient">
                              <form method="POST" class="mw-quote-recipient-row">
                                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                  <input type="hidden" name="action" value="set_recipient">
                                  <label class="mw-detail-label" for="recipientPicker">Send to</label>
                                  <select name="recipient_contact_id" id="recipientPicker" class="form-control form-control-sm mw-quote-recipient-select">
                                      <?php if (!$recipientCurrentId): ?><option value="">— pick who gets this quote —</option><?php endif; ?>
                                      <?php foreach ($recipientOptions as $opt): ?>
                                      <option value="<?php echo (int)$opt['id']; ?>"<?php echo (int)$opt['id'] === $recipientCurrentId ? ' selected' : ''; ?>>
                                          <?php echo htmlspecialchars($opt['name'] . ($opt['email'] !== '' ? ' · ' . $opt['email'] : ' · no email') . ' (' . $opt['why'] . ')'); ?>
                                      </option>
                                      <?php endforeach; ?>
                                  </select>
                                  <button type="submit" class="btn btn-sm btn-primary">Use</button>
                              </form>
                              <small class="text-muted d-block">Changes who this quote is sent to. It never edits a contact.</small>

                              <div class="mw-quote-recipient-cc">
                                  <span class="mw-detail-label">CC</span>
                                  <?php if ($recipientCc): ?>
                                      <form method="POST" class="mw-quote-recipient-row">
                                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                          <input type="hidden" name="action" value="set_cc">
                                          <label class="mw-quote-recipient-cc-label">
                                              <input type="checkbox" name="cc_property_manager" value="1" <?php echo $recipientCcOn ? 'checked' : ''; ?> <?php echo $recipientCanToggle ? 'onchange="this.form.submit()"' : 'disabled'; ?>>
                                              <?php echo htmlspecialchars($recipientCc['name'] . ' · ' . $recipientCc['email']); ?>
                                              <span class="text-muted">(<?php echo htmlspecialchars($recipientCc['why']); ?>)</span>
                                          </label>
                                      </form>
                                  <?php elseif ($bmOnFile && (int)$bmOnFile['contact_id'] === $recipientCurrentId): ?>
                                      <span class="text-muted"><?php echo htmlspecialchars($bmOnFile['name']); ?> is this building's manager — already the one it's sent to.</span>
                                  <?php elseif ($bmSuggest): ?>
                                      <form method="POST" class="mw-quote-recipient-row">
                                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                          <input type="hidden" name="action" value="building_manager">
                                          <input type="hidden" name="contact_id" value="<?php echo (int)$bmSuggest['contact_id']; ?>">
                                          <span>Yui: is <strong><?php echo htmlspecialchars($bmSuggest['name']); ?></strong> the property manager for this building?
                                              <span class="text-muted">(<?php echo htmlspecialchars($bmSuggest['why']); ?>)</span></span>
                                          <button type="submit" name="answer" value="yes" class="btn btn-sm btn-primary">Yes</button>
                                          <button type="submit" name="answer" value="no" class="btn btn-sm btn-outline-secondary">No</button>
                                      </form>
                                  <?php else: ?>
                                      <span class="text-muted">No property manager on file for this building.</span>
                                  <?php endif; ?>

                                  <?php if ($ccPickerAvailable): ?>
                                  <form method="POST" class="mw-quote-recipient-row mw-cc-row">
                                      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                      <input type="hidden" name="action" value="set_cc_contact">
                                      <label class="mw-detail-label" for="ccContactPicker">Property manager</label>
                                      <select name="cc_contact_id" id="ccContactPicker" class="form-control form-control-sm mw-quote-recipient-select">
                                          <option value="">Automatic</option>
                                          <?php foreach ($recipientOptions as $opt): if ($opt['email'] === '') continue; ?>
                                          <option value="<?php echo (int)$opt['id']; ?>"<?php echo (int)$opt['id'] === $ccChosenId ? ' selected' : ''; ?>>
                                              <?php echo htmlspecialchars($opt['name'] . ' · ' . $opt['email']); ?>
                                          </option>
                                          <?php endforeach; ?>
                                      </select>
                                      <button type="submit" class="btn btn-sm btn-primary">Use</button>
                                  </form>
                                  <?php endif; ?>

                                  <?php if ($ccTypedAvailable): ?>
                                  <div class="mw-cc-extra">
                                      <?php foreach ($ccExtraEmails as $ccE): ?>
                                      <form method="POST" class="mw-cc-chip">
                                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                          <input type="hidden" name="action" value="cc_remove">
                                          <input type="hidden" name="cc_email" value="<?php echo htmlspecialchars($ccE); ?>">
                                          <span><?php echo htmlspecialchars($ccE); ?></span>
                                          <button type="submit" class="mw-cc-chip-x" title="Remove from this quote" aria-label="Remove <?php echo htmlspecialchars($ccE); ?> from this quote">&times;</button>
                                      </form>
                                      <?php endforeach; ?>
                                  </div>
                                  <form method="POST" class="mw-quote-recipient-row mw-cc-row">
                                      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                      <input type="hidden" name="action" value="cc_add">
                                      <label class="mw-detail-label" for="ccAddInput">Also copy</label>
                                      <input type="text" name="cc_emails" id="ccAddInput" class="form-control form-control-sm mw-quote-recipient-select" placeholder="name@example.com, another@example.com" autocomplete="off">
                                      <button type="submit" class="btn btn-sm btn-primary">Add</button>
                                  </form>
                                  <small class="text-muted d-block">Added addresses are remembered for this building. &times; removes one from this quote only.</small>
                                  <?php endif; ?>
                              </div>
                          </div>
                      </div>
                  </div>

                  </div><!-- /.mw-cust-row -->

                  <?php // Sam the Closer sits to the left of the services: his price beside each line (display only; nothing until migration 1141)
                  ob_start();
                  if (is_file(dirname(__DIR__) . '/includes/closer-panel.php')) include dirname(__DIR__) . '/includes/closer-panel.php';
                  $closerHtml = trim((string)ob_get_clean()); ?>
                  <div class="mw-cust-row<?php echo $closerHtml !== '' ? ' has-otto' : ''; ?>">
                  <?php echo $closerHtml; ?>
                  <!-- Line Items -->
                  <div class="card">
                      <div class="card-header d-flex justify-content-between align-items-center">
                          <h5 class="card-title mb-0">Services</h5>
                          <?php
                          // Client tick boxes (QuoteLineChoiceService): off for contracts, editable until signed.
                          require_once APP_ROOT . '/Modules/Quotes/Services/QuoteLineChoiceService.php';
                          $lcReady = QuoteLineChoiceService::ready($db);
                          $lcEditable = $lcReady && empty($quote['is_contract']) && in_array($quote['status'], ['draft', 'sent', 'viewed'], true);
                          $lcDefault = $lcReady ? (new QuoteLineChoiceService($db))->defaultSetting() : '0';
                          $lcOwn = $quote['allow_line_decline'] ?? null;
                          $lcOn = $lcEditable && ($lcOwn === null ? $lcDefault === '1' : (string)$lcOwn === '1');
                          ?>
                          <div class="d-flex align-items-center" style="gap: 12px; font-size: 12px;">
                              <?php if ($lcEditable): ?>
                              <form method="post" class="mw-line-choice-form">
                                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                  <input type="hidden" name="action" value="line_choice_quote">
                                  <label class="mb-0">Client can untick lines
                                      <select name="allow_line_decline" class="form-control form-control-sm d-inline-block w-auto" onchange="this.form.submit()">
                                          <option value="" <?php echo $lcOwn === null ? 'selected' : ''; ?>>Default (<?php echo $lcDefault === '1' ? 'on' : 'off'; ?>)</option>
                                          <option value="1" <?php echo $lcOwn !== null && (string)$lcOwn === '1' ? 'selected' : ''; ?>>On</option>
                                          <option value="0" <?php echo $lcOwn !== null && (string)$lcOwn === '0' ? 'selected' : ''; ?>>Off</option>
                                      </select>
                                  </label>
                              </form>
                              <?php endif; ?>
                              <span id="mw-reorder-status" class="mw-reorder-status" style="display: none;"></span>
                              <span class="text-muted mw-drag-hint">
                                  <i data-feather="move" style="width: 12px; height: 12px; vertical-align: middle;"></i> Drag to reorder
                              </span>
                          </div>
                      </div>
                      <div class="card-body" style="padding: 0;">
                          <?php
                          // Edit a service in place (QuoteService::updateLineItem): open quotes only, and only for users who can change status.
                          $lineEditAllowed = QuoteService::canEditLines((string)$quote['status'], !empty($quote['is_contract']))
                              && function_exists('userHasPermission') && userHasPermission('billing.edit');
                          $lineEditOpenId  = (int)($lineEditOpenId ?? 0);
                          $lineEditValues  = $lineEditValues ?? [];
                          $sentOrViewed    = in_array((string)$quote['status'], ['sent', 'viewed'], true);
                          ?>
                          <table class="mw-line-items-table mw-sortable-table" id="lineItemsTable">
                              <thead>
                                  <tr>
                                      <th class="mw-drag-col"></th>
                                      <th>Service</th>
                                      <th>Description</th>
                                      <th>Qty</th>
                                      <th class="text-right">Price</th>
                                      <th class="text-right">Total</th>
                                  </tr>
                              </thead>
                              <tbody id="sortableLineItems">
                                  <?php
                                  $currentSection = '__UNSET__';
                                  foreach ($lineItems as $item):
                                      $itemSection = $item['section_name'] ?? null;
                                      if ($itemSection !== $currentSection):
                                          $currentSection = $itemSection;
                                          if ($itemSection !== null):
                                  ?>
                                  <tr class="mw-section-header-row" data-section="<?php echo htmlspecialchars($itemSection); ?>">
                                      <td colspan="6">
                                          <span class="mw-section-label">
                                              <i data-feather="layers" style="width: 13px; height: 13px; margin-right: 5px; vertical-align: middle;"></i><?php echo htmlspecialchars($itemSection); ?>
                                          </span>
                                      </td>
                                  </tr>
                                  <?php endif; endif; ?>
                                  <tr class="mw-sortable-row<?php echo !empty($item['client_declined']) ? ' mw-line-declined' : ''; ?>"
                                      data-item-id="<?php echo (int)$item['id']; ?>"
                                      data-section="<?php echo htmlspecialchars($item['section_name'] ?? ''); ?>"
                                      draggable="true">
                                      <td class="mw-drag-col"><span class="mw-drag-handle" title="Drag to reorder">⠿</span></td>
                                      <td>
                                          <?php echo htmlspecialchars($item['service_type']); ?>
                                          <?php if (!empty($item['client_declined'])): ?>
                                          <span class="badge mw-badge-declined-line">Declined by client</span>
                                          <?php endif; ?>
                                          <?php if ($lineEditAllowed): ?>
                                          <button type="button" class="mw-line-edit-btn"
                                                  data-edit-target="<?php echo (int)$item['id']; ?>"
                                                  aria-expanded="<?php echo $lineEditOpenId === (int)$item['id'] ? 'true' : 'false'; ?>"
                                                  aria-controls="mw-line-edit-<?php echo (int)$item['id']; ?>">Edit</button>
                                          <?php endif; ?>
                                          <?php if ($lcOn && QuoteLineChoiceService::canDecline(['line_total' => $item['line_total'], 'is_upsell' => $item['is_upsell'] ?? 0, 'is_optional' => $item['is_optional'] ?? 0]) ): ?>
                                          <form method="post" class="mw-line-lock-form">
                                              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                              <input type="hidden" name="action" value="line_lock">
                                              <input type="hidden" name="line_item_id" value="<?php echo (int)$item['id']; ?>">
                                              <input type="hidden" name="locked" value="<?php echo empty($item['client_locked']) ? '1' : ''; ?>">
                                              <button type="submit" class="mw-line-lock-btn<?php echo !empty($item['client_locked']) ? ' is-locked' : ''; ?>"
                                                      title="<?php echo empty($item['client_locked']) ? 'Lock: the client can\'t untick this line' : 'Locked: click to let the client untick it'; ?>">
                                                  <?php echo empty($item['client_locked']) ? 'Lock' : 'Locked'; ?>
                                              </button>
                                          </form>
                                          <?php endif; ?>
                                      </td>
                                      <td><?php echo htmlspecialchars($item['description'] ?: '-'); ?></td>
                                      <td><?php echo $item['quantity']; ?></td>
                                      <td class="text-right mw-amount"><?php echo formatCurrency($item['unit_price']); ?></td>
                                      <td class="text-right mw-amount"><?php echo formatCurrency($item['line_total']); ?></td>
                                  </tr>
                                  <?php if ($lineEditAllowed):
                                      $isOpenEdit = $lineEditOpenId === (int)$item['id'];
                                      $ev = $isOpenEdit ? $lineEditValues : [];
                                      $evService = $isOpenEdit ? (string)($ev['service_type'] ?? '') : (string)$item['service_type'];
                                      $evDesc    = $isOpenEdit ? (string)($ev['description'] ?? '') : (string)($item['description'] ?? '');
                                      $evQty     = $isOpenEdit ? (string)($ev['quantity'] ?? '') : rtrim(rtrim(number_format((float)$item['quantity'], 2, '.', ''), '0'), '.');
                                      $evPrice   = $isOpenEdit ? (string)($ev['unit_price'] ?? '') : number_format((float)$item['unit_price'], 2, '.', '');
                                  ?>
                                  <tr class="mw-line-edit-row" id="mw-line-edit-<?php echo (int)$item['id']; ?>" data-edit-for="<?php echo (int)$item['id']; ?>"<?php echo $isOpenEdit ? '' : ' hidden'; ?>>
                                      <td colspan="6">
                                          <form method="post" class="mw-line-edit-form">
                                              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                              <input type="hidden" name="action" value="line_edit">
                                              <input type="hidden" name="line_item_id" value="<?php echo (int)$item['id']; ?>">
                                              <div class="mw-line-edit-grid">
                                                  <label class="mw-line-edit-service">Service
                                                      <input type="text" name="service_type" class="form-control form-control-sm" maxlength="255" required value="<?php echo htmlspecialchars($evService); ?>">
                                                  </label>
                                                  <label class="mw-line-edit-desc">Description
                                                      <textarea name="description" class="form-control form-control-sm" rows="2" maxlength="5000"><?php echo htmlspecialchars($evDesc); ?></textarea>
                                                  </label>
                                                  <label class="mw-line-edit-qty">Qty
                                                      <input type="number" name="quantity" class="form-control form-control-sm" step="any" min="0.01" required value="<?php echo htmlspecialchars($evQty); ?>">
                                                  </label>
                                                  <label class="mw-line-edit-price">Unit price
                                                      <input type="number" name="unit_price" class="form-control form-control-sm" step="0.01" min="0" required value="<?php echo htmlspecialchars($evPrice); ?>">
                                                  </label>
                                              </div>
                                              <p class="mw-line-edit-note">
                                                  <?php if ($sentOrViewed): ?>This quote was already sent. Resend it so the client sees the new price.<?php else: ?>The total is quantity × unit price. Totals update when you save.<?php endif; ?>
                                              </p>
                                              <div class="mw-line-edit-actions">
                                                  <button type="submit" class="btn btn-sm btn-primary">Save service</button>
                                                  <button type="button" class="btn btn-sm btn-outline-secondary mw-line-edit-cancel">Cancel</button>
                                              </div>
                                          </form>
                                      </td>
                                  </tr>
                                  <?php endif; ?>
                                  <?php endforeach; ?>
                              </tbody>
                          </table>

                          <div class="mw-totals" style="padding: 16px 20px;">
                              <div class="mw-total-row">
                                  <span>Subtotal</span>
                                  <span class="mw-totals-value"><?php echo formatCurrency($quote['subtotal'] ?: $quote['amount']); ?></span>
                              </div>
                              <div class="mw-total-row">
                                  <span>GST (<?php echo ($quote['tax_rate'] ?? 0.05) * 100; ?>%)</span>
                                  <span class="mw-totals-value"><?php echo formatCurrency($quote['tax_amount'] ?: 0); ?></span>
                              </div>
                              <div class="mw-total-row mw-grand">
                                  <span>Total</span>
                                  <span class="mw-totals-value"><?php echo formatCurrency($quote['amount']); ?></span>
                              </div>
                          </div>
                      </div>
                  </div>
                  </div><!-- /.mw-cust-row (Sam + services) -->

                  <!-- Job Plans / line-item allocation (accepted quotes only).
                       Shown once a plan exists, or always for multi-service quotes where
                       allocation IS the workflow. A fresh single-service quote relies on
                       the header's one-click "Convert to Job" instead (no duplicate CTA). -->
                  <?php if ($quote['status'] === 'accepted' && $allocTotal > 0 && ($allocAssigned > 0 || !$quoteIsSingleService)): ?>
                  <div class="card mw-alloc-card" id="mw-job-plans">
                      <div class="card-header d-flex justify-content-between align-items-center">
                          <h5 class="card-title mb-0">Job Plans</h5>
                          <span class="mw-alloc-pct"><?php echo $allocPct; ?>%</span>
                      </div>
                      <div class="card-body">
                          <div class="mw-alloc-bar" role="progressbar" aria-valuenow="<?php echo $allocPct; ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Services assigned to plans">
                              <div class="mw-alloc-bar-fill" style="width: <?php echo $allocPct; ?>%;"></div>
                          </div>
                          <p class="mw-alloc-summary">
                              <strong><?php echo $allocAssigned; ?></strong> of <strong><?php echo $allocTotal; ?></strong> services assigned to plans<?php
                                  if ($allocAvailable > 0) {
                                      echo ' · <span class="mw-alloc-available-count">' . (int)$allocAvailable . ' available</span>';
                                  } else {
                                      echo ' · <span class="mw-alloc-complete">fully assigned</span>';
                                  }
                              ?>
                          </p>

                          <?php if (!empty($quotePlans)): ?>
                          <div class="mw-plan-chips">
                              <?php foreach ($quotePlans as $pl): ?>
                              <a class="mw-plan-chip" href="../jobs/view.php?id=<?php echo (int)$pl['id']; ?>" title="<?php echo htmlspecialchars($pl['title'] ?? ''); ?>">
                                  <span class="mw-plan-chip-dot mw-plan-status-<?php echo htmlspecialchars($pl['status'] ?? 'active'); ?>"></span>
                                  <span class="mw-plan-chip-num"><?php echo htmlspecialchars($pl['plan_number']); ?></span>
                                  <span class="mw-plan-chip-meta"><?php echo htmlspecialchars($pl['service_type'] ?: ($pl['title'] ?: 'Plan')); ?></span>
                                  <i data-feather="arrow-right" class="mw-plan-chip-arrow"></i>
                              </a>
                              <?php endforeach; ?>
                          </div>
                          <?php endif; ?>

                          <?php if (!empty($allocUnassigned)): ?>
                          <div class="mw-alloc-unassigned">
                              <div class="mw-alloc-unassigned-title">Not yet assigned</div>
                              <ul class="mw-alloc-unassigned-list">
                                  <?php foreach ($allocUnassigned as $ui): ?>
                                  <li>
                                      <span class="mw-alloc-ui-name"><?php echo htmlspecialchars($ui['service_type'] ?: ($ui['description'] ?: 'Service')); ?></span>
                                      <span class="mw-alloc-ui-amount"><?php echo formatCurrency($ui['line_total']); ?></span>
                                  </li>
                                  <?php endforeach; ?>
                              </ul>
                              <a href="../jobs/create-from-quote.php?quote_id=<?php echo $quoteId; ?>" class="btn btn-primary mw-alloc-cta">
                                  <i data-feather="layers" class="mr-1"></i> <?php echo $allocAssigned === 0 ? 'Assign services to plans' : 'Assign Remaining (' . (int)$allocAvailable . ')'; ?>
                              </a>
                          </div>
                          <?php else: ?>
                          <div class="mw-alloc-done">
                              <i data-feather="check-circle"></i>
                              <span>All services from this quote are assigned to plans.</span>
                          </div>
                          <?php endif; ?>
                      </div>
                  </div>
                  <?php endif; ?>

                  <!-- Signed copies the client sent back (QuoteAcceptService, migration 1366) -->
                  <?php
                  require_once APP_ROOT . '/Modules/Quotes/Services/QuoteAcceptService.php';
                  $signedDocs = (new QuoteAcceptService($db))->documents($quoteId);
                  ?>
                  <?php if ($signedDocs): ?>
                      <div class="card">
                          <div class="card-header">
                              <h5 class="card-title mb-0">Signed copy</h5>
                          </div>
                          <div class="card-body">
                              <?php foreach ($signedDocs as $d): ?>
                                  <p class="mb-1">
                                      <a href="/crm/api/inbound-route.php?mode=attachment&amp;id=<?php echo (int)$d['attachment_id']; ?>" target="_blank" rel="noopener"><?php echo h($d['filename']); ?></a>
                                      <small class="text-muted"> · <?php echo h((string)$d['note']); ?> · <?php echo h(date('M j, Y', strtotime((string)$d['created_at']))); ?></small>
                                  </p>
                              <?php endforeach; ?>
                          </div>
                      </div>
                  <?php endif; ?>

                  <!-- Terms -->
                  <?php if ($quote['terms']): ?>
                      <div class="card">
                          <div class="card-header">
                              <h5 class="card-title mb-0">Terms &amp; Conditions</h5>
                          </div>
                          <div class="card-body">
                              <p class="mb-0" style="white-space: pre-line;"><?php echo htmlspecialchars($quote['terms']); ?></p>
                          </div>
                      </div>
                  <?php endif; ?>

                  <!-- Signature if accepted -->
                  <?php if ($quote['status'] === 'accepted' && $quote['signature_data']): ?>
                      <div class="card">
                          <div class="card-header">
                              <h5 class="card-title mb-0">Customer Signature</h5>
                          </div>
                          <div class="card-body">
                              <div class="mw-signature-section">
                                  <img src="<?php echo htmlspecialchars($quote['signature_data']); ?>" alt="Customer Signature">
                                  <div class="mw-signature-info">
                                      Signed by: <?php echo htmlspecialchars($quote['accepted_by_name']); ?><br>
                                      Date: <?php echo formatDateTime($quote['signature_timestamp']); ?><br>
                                      IP: <?php echo htmlspecialchars($quote['accepted_ip_address']); ?>
                                  </div>
                              </div>
                          </div>
                      </div>
                  <?php endif; ?>
              </div>

              <div>
                  <!-- Quote Details -->
                  <div class="card">
                      <div class="card-header">
                          <h5 class="card-title mb-0">Quote Details</h5>
                      </div>
                      <div class="card-body">
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Created</span>
                              <span class="mw-detail-value"><?php echo formatDateTime($quote['created_at']); ?></span>
                          </div>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Valid Until</span>
                              <span class="mw-detail-value"><?php echo formatDate($quote['valid_until']); ?></span>
                          </div>
                          <?php if ($quote['sent_at']): ?>
                              <div class="mw-detail-row">
                                  <span class="mw-detail-label">Sent</span>
                                  <span class="mw-detail-value"><?php echo formatDateTime($quote['sent_at']); ?></span>
                              </div>
                          <?php endif; ?>
                          <?php if (!empty($quote['email_opened_at'])): ?>
                              <div class="mw-detail-row">
                                  <span class="mw-detail-label">Email Opened</span>
                                  <span class="mw-detail-value"><?php echo formatDateTime($quote['email_opened_at']); ?></span>
                              </div>
                          <?php endif; ?>
                          <?php if ($quote['viewed_at']): ?>
                              <div class="mw-detail-row">
                                  <span class="mw-detail-label">Viewed</span>
                                  <span class="mw-detail-value"><?php echo formatDateTime($quote['viewed_at']); ?> (<?php echo $quote['view_count']; ?>x)</span>
                              </div>
                          <?php endif; ?>
                          <?php if ($quote['accepted_at']): ?>
                              <div class="mw-detail-row">
                                  <span class="mw-detail-label">Accepted</span>
                                  <span class="mw-detail-value"><?php echo formatDateTime($quote['accepted_at']); ?></span>
                              </div>
                          <?php endif; ?>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Created By</span>
                              <span class="mw-detail-value"><?php echo htmlspecialchars($quote['created_by_name'] ?? 'Unknown'); ?></span>
                          </div>
                          <?php if (!empty($quote['pdf_version']) && $quote['pdf_version'] > 0): ?>
                              <div class="mw-detail-row">
                                  <span class="mw-detail-label">PDF Version</span>
                                  <span class="mw-detail-value">
                                      v<?php echo (int)$quote['pdf_version']; ?>
                                      <?php if (!empty($quote['pdf_generated_at'])): ?>
                                          <span class="text-muted ml-1">(<?php echo formatDateTime($quote['pdf_generated_at']); ?>)</span>
                                      <?php endif; ?>
                                  </span>
                              </div>
                          <?php endif; ?>

                          <?php if ($quote['access_token'] && in_array($quote['status'], ['sent', 'viewed', 'accepted'])): ?>
                              <div class="mw-qv-link">
                                  <label class="mw-detail-label" for="mwCustomerLink">Customer link</label>
                                  <div class="mw-qv-link-row">
                                      <input type="text" id="mwCustomerLink" class="form-control form-control-sm" readonly value="<?php echo htmlspecialchars("https://" . $_SERVER['HTTP_HOST'] . "/customer/quote.php?token=" . $quote['access_token']); ?>" onfocus="this.select()">
                                      <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copyCustomerLink(this)">Copy</button>
                                  </div>
                              </div>
                          <?php endif; ?>
                      </div>
                  </div>


                  <!-- Follow-Up Status Card (shown for sent/declined quotes) -->
                  <?php if (in_array($quote['status'], ['sent', 'viewed', 'declined', 'expired'])): ?>
                  <?php
                      $fuDaysSent    = $quote['sent_at'] ? (int)floor((time() - strtotime($quote['sent_at'])) / 86400) : null;
                      $fuEmailOpened = !empty($quote['email_opened_at']);
                      $fuViewed      = !empty($quote['viewed_at']) || !empty($quote['last_viewed_at']);
                      $fuCount       = (int)($quote['follow_up_count'] ?? 0);
                      $fuLastSent    = $quote['follow_up_sent_at'] ?? null;

                      // Urgency colour
                      $fuCardClass = '';
                      if (in_array($quote['status'], ['sent', 'viewed'], true) && $fuDaysSent !== null) {
                          if ($fuDaysSent >= 7)     $fuCardClass = 'mw-followup-card-urgent';
                          elseif ($fuDaysSent >= 3) $fuCardClass = 'mw-followup-card-warning';
                          else                      $fuCardClass = 'mw-followup-card-ok';
                      }
                  ?>
                  <div class="card mw-followup-status-card <?php echo $fuCardClass; ?>">
                      <div class="card-header d-flex justify-content-between align-items-center">
                          <h5 class="card-title mb-0">
                              <i data-feather="activity" style="width:15px;height:15px;vertical-align:-2px;" class="mr-1"></i>
                              Follow-Up Status
                          </h5>
                          <?php if ($quote['status'] === 'sent'): ?>
                          <?php if ($fuDaysSent !== null && $fuDaysSent >= 7): ?>
                              <span class="badge badge-danger">Urgent</span>
                          <?php elseif ($fuDaysSent !== null && $fuDaysSent >= 3): ?>
                              <span class="badge badge-warning">Needs Follow-Up</span>
                          <?php else: ?>
                              <span class="badge badge-success">On Track</span>
                          <?php endif; ?>
                          <?php endif; ?>
                      </div>
                      <div class="card-body">
                          <?php if ($fuDaysSent !== null): ?>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Days Since Sent</span>
                              <span class="mw-detail-value">
                                  <strong><?php echo $fuDaysSent; ?></strong> day<?php echo $fuDaysSent === 1 ? '' : 's'; ?>
                              </span>
                          </div>
                          <?php endif; ?>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Email Opened</span>
                              <span class="mw-detail-value">
                                  <?php if ($fuEmailOpened): ?>
                                      <span style="color: var(--mw-green);">✓ Yes</span>
                                      <small class="text-muted d-block"><?php echo formatDateTime($quote['email_opened_at']); ?></small>
                                  <?php else: ?>
                                      <span class="text-muted">Not yet</span>
                                  <?php endif; ?>
                              </span>
                          </div>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Quote Viewed</span>
                              <span class="mw-detail-value">
                                  <?php if ($fuViewed): ?>
                                      <span style="color: var(--mw-green);">✓ <?php echo (int)($quote['view_count'] ?? 0); ?>x</span>
                                      <small class="text-muted d-block">Last: <?php echo formatDateTime($quote['last_viewed_at'] ?? $quote['viewed_at']); ?></small>
                                  <?php else: ?>
                                      <span class="text-muted">Not yet</span>
                                  <?php endif; ?>
                              </span>
                          </div>
                          <div class="mw-detail-row">
                              <span class="mw-detail-label">Follow-Ups Sent</span>
                              <span class="mw-detail-value">
                                  <?php if ($fuCount > 0): ?>
                                      <strong><?php echo $fuCount; ?></strong>
                                      <?php if ($fuLastSent): ?>
                                          <small class="text-muted d-block">Last: <?php echo formatDateTime($fuLastSent); ?></small>
                                      <?php endif; ?>
                                  <?php else: ?>
                                      <span class="text-muted">None yet</span>
                                  <?php endif; ?>
                              </span>
                          </div>
                          <?php if ($quote['status'] === 'sent' && $fuDaysSent !== null && $fuDaysSent >= 2): ?>
                          <div class="mt-3">
                              <form method="POST" class="d-inline">
                                  <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                                  <input type="hidden" name="action" value="send_followup">
                                  <button type="submit"
                                          class="btn btn-sm btn-warning btn-block"
                                          onclick="return confirm('Send a follow-up email for quote <?php echo htmlspecialchars($quote['quote_number']); ?>?')">
                                      <i data-feather="bell" style="width:13px;height:13px;"></i>
                                      Send Follow-Up<?php echo $fuCount > 0 ? ' #' . ($fuCount + 1) : ''; ?>
                                  </button>
                              </form>
                          </div>
                          <?php elseif ($quote['status'] === 'sent'): ?>
                          <p class="text-muted mt-2 mb-0" style="font-size: 12px;">
                              Follow-up available after 2 days.
                          </p>
                          <?php endif; ?>
                      </div>
                  </div>
                  <?php endif; ?>

                  <!-- Client Notes (shown to the customer on their quote page) -->
                  <?php if (!empty($quote['notes_customer'])): ?>
                      <div class="card">
                          <div class="card-header">
                              <h5 class="card-title mb-0">Client Notes</h5>
                          </div>
                          <div class="card-body">
                              <p class="mb-0 mw-note-content" style="white-space: pre-line;"><?php echo htmlspecialchars($quote['notes_customer']); ?></p>
                          </div>
                      </div>
                  <?php endif; ?>

                  <!-- Internal Notes -->
                  <?php if ($quote['notes_internal']): ?>
                      <div class="card">
                          <div class="card-header">
                              <h5 class="card-title mb-0">Internal Notes</h5>
                          </div>
                          <div class="card-body">
                              <p class="mb-0" style="white-space: pre-line; font-size: 14px;"><?php echo htmlspecialchars($quote['notes_internal']); ?></p>
                          </div>
                      </div>
                  <?php endif; ?>

                  <!-- Notes & Comments -->
                  <div class="card mw-notes-panel">
                      <div class="card-header d-flex justify-content-between align-items-center">
                          <h5 class="card-title mb-0">Notes & Comments</h5>
                          <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleNoteForm()">
                              <i data-feather="plus" style="width: 14px; height: 14px;"></i> Add Note
                          </button>
                      </div>
                      <div class="card-body">
                          <!-- Add Note Form -->
                          <div id="noteForm" class="mw-note-form mb-3" style="display: none;">
                              <div class="mw-form-group mb-2">
                                  <textarea id="noteContent" class="form-control" rows="3" placeholder="Write your note here..." style="font-size: 13px;"></textarea>
                              </div>
                              <div class="mw-form-group mb-3">
                                  <select id="noteType" class="form-control form-control-sm" style="font-size: 13px;">
                                      <option value="general">General Note</option>
                                      <option value="follow_up">Follow-up</option>
                                      <option value="issue">Issue</option>
                                      <option value="customer_request">Customer Request</option>
                                      <option value="internal">Internal</option>
                                  </select>
                              </div>
                              <div class="d-flex gap-2">
                                  <button type="button" class="btn btn-sm btn-primary" onclick="saveNote()">Save Note</button>
                                  <button type="button" class="btn btn-sm btn-secondary" onclick="toggleNoteForm()">Cancel</button>
                              </div>
                          </div>

                          <!-- Notes List -->
                          <?php if (empty($quoteNotes)): ?>
                              <p class="text-muted mb-0" style="font-size: 13px;">No notes yet. Add one to get started.</p>
                          <?php else: ?>
                              <ul class="list-unstyled" id="notesList">
                                  <?php foreach ($quoteNotes as $note): ?>
                                      <li class="mw-note-item mb-3 pb-3 border-bottom">
                                          <div class="mw-note-header d-flex justify-content-between align-items-start mb-1">
                                              <span class="badge <?php echo getNoteTypeClass($note['note_type']); ?>" style="font-size: 11px;">
                                                  <?php echo getNoteTypeLabel($note['note_type']); ?>
                                              </span>
                                              <small class="text-muted"><?php echo timeAgo($note['created_at']); ?></small>
                                          </div>
                                          <div class="mw-note-content" style="font-size: 13px; line-height: 1.5; white-space: pre-wrap;">
                                              <?php echo htmlspecialchars($note['content']); ?>
                                          </div>
                                          <div class="mw-note-footer mt-1">
                                              <small class="text-muted">by <?php echo htmlspecialchars($note['created_by_name'] ?? 'System'); ?></small>
                                          </div>
                                      </li>
                                  <?php endforeach; ?>
                              </ul>
                          <?php endif; ?>
                      </div>
                  </div>

                  <!-- Activity -->
                  <div class="card">
                      <div class="card-header">
                          <h5 class="card-title mb-0">Activity</h5>
                      </div>
                      <div class="card-body">
                          <?php if (empty($activities)): ?>
                              <p class="text-muted mb-0" style="font-size: 14px;">No activity recorded yet.</p>
                          <?php else: ?>
                              <ul class="mw-activity-list">
                                  <?php foreach ($activities as $activity): ?>
                                      <li class="mw-activity-item">
                                          <div><?php echo htmlspecialchars($activity['action']); ?></div>
                                          <div class="mw-activity-time">
                                              <?php echo htmlspecialchars($activity['full_name'] ?? 'System'); ?> -
                                              <?php echo formatDateTime($activity['created_at']); ?>
                                          </div>
                                      </li>
                                  <?php endforeach; ?>
                              </ul>
                          <?php endif; ?>
                      </div>
                  </div>
              </div>
          </div>

          <!-- Decline Modal: the owner's own decline; nothing is sent to the client -->
          <?php if (QuoteService::canDecline((string)$quote['status'])): ?>
          <div class="modal fade" id="declineModal" tabindex="-1" role="dialog">
              <div class="modal-dialog" role="document">
                  <div class="modal-content">
                      <form method="POST">
                          <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                          <input type="hidden" name="action" value="decline">
                          <div class="modal-header">
                              <h5 class="modal-title">Decline <?php echo htmlspecialchars($quote['quote_number']); ?></h5>
                              <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                          </div>
                          <div class="modal-body">
                              <p class="text-muted mb-3">Marks the quote declined and stops the follow-ups. Nothing is sent to the client, and you can reopen it later.</p>
                              <div class="mw-qv-reasons" role="radiogroup" aria-label="Why it was lost (optional)">
                                  <?php foreach (QuoteService::LOST_REASONS as $rk => $rl): ?>
                                  <label class="mw-qv-reason-opt"><input type="radio" name="lost_reason" value="<?php echo htmlspecialchars($rk); ?>"><span><?php echo htmlspecialchars($rl); ?></span></label>
                                  <?php endforeach; ?>
                              </div>
                              <small class="text-muted">Why is optional.</small>
                          </div>
                          <div class="modal-footer">
                              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                              <button type="submit" class="btn btn-danger">Decline quote</button>
                          </div>
                      </form>
                  </div>
              </div>
          </div>
          <?php endif; ?>

          <!-- Approve (Verbal) Modal -->
          <?php if (in_array($quote['status'], ['draft', 'sent', 'viewed'])): ?>
          <div class="modal fade" id="approveModal" tabindex="-1" role="dialog">
              <div class="modal-dialog" role="document">
                  <div class="modal-content">
                      <form method="POST">
                          <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                          <input type="hidden" name="action" value="approve_verbal">
                          <div class="modal-header">
                              <h5 class="modal-title">Approve Quote (Verbal Confirmation)</h5>
                              <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                          </div>
                          <div class="modal-body">
                              <p class="text-muted mb-3">Record verbal approval from the customer. This will mark the quote as accepted without requiring a digital signature.</p>
                              <div class="form-group">
                                  <label for="approverName">Customer Name</label>
                                  <input type="text" class="form-control" id="approverName" name="approver_name"
                                         value="<?php echo htmlspecialchars(trim(($quote['qr_first_name'] ?? $quote['contact_first'] ?? $quote['prop_contact_first'] ?? '') . ' ' . ($quote['qr_last_name'] ?? $quote['contact_last'] ?? $quote['prop_contact_last'] ?? ''))); ?>"
                                         placeholder="Name of person who gave verbal approval">
                              </div>
                          </div>
                          <div class="modal-footer">
                              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                              <button type="submit" class="btn btn-success">
                                  <i data-feather="check-circle" class="mr-1"></i> Confirm Approval
                              </button>
                          </div>
                      </form>
                  </div>
              </div>
          </div>
          <?php endif; ?>

          <!-- Edit Contact Modal -->
          <?php
              $editContactId = $quote['qr_contact_id'] ?? $quote['contact_id'] ?? $quote['prop_contact_id'] ?? null;
              if ($editContactId):
                  // Fetch current contact data for the edit form
                  $editStmt = $db->prepare("SELECT id, first_name, last_name, email, phone FROM contacts WHERE id = ?");
                  $editStmt->execute([$editContactId]);
                  $editContact = $editStmt->fetch(PDO::FETCH_ASSOC);
          ?>
          <?php if ($editContact): ?>
          <div class="modal fade" id="contactEditModal" tabindex="-1" role="dialog">
              <div class="modal-dialog" role="document">
                  <div class="modal-content">
                      <form method="POST" id="contactEditForm">
                          <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                          <input type="hidden" name="action" value="update_contact">
                          <input type="hidden" name="contact_id" value="<?php echo (int)$editContact['id']; ?>">
                          <div class="modal-header">
                              <h5 class="modal-title">Edit this contact's details</h5>
                              <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                          </div>
                          <div class="modal-body">
                              <div class="form-group">
                                  <label for="editFirstName">First Name *</label>
                                  <input type="text" class="form-control" id="editFirstName" name="first_name"
                                         value="<?php echo htmlspecialchars($editContact['first_name']); ?>" required>
                              </div>
                              <div class="form-group">
                                  <label for="editLastName">Last Name</label>
                                  <input type="text" class="form-control" id="editLastName" name="last_name"
                                         value="<?php echo htmlspecialchars($editContact['last_name']); ?>">
                              </div>
                              <div class="form-group">
                                  <label for="editEmail">Email</label>
                                  <input type="email" class="form-control" id="editEmail" name="email"
                                         value="<?php echo htmlspecialchars($editContact['email']); ?>">
                              </div>
                              <div class="form-group">
                                  <label for="editPhone">Phone</label>
                                  <input type="tel" class="form-control" id="editPhone" name="phone"
                                         value="<?php echo htmlspecialchars($editContact['phone']); ?>">
                              </div>
                          </div>
                          <div class="modal-footer">
                              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                              <button type="submit" class="btn btn-primary" id="contactSaveBtn">
                                  <i data-feather="save" class="mr-1"></i> Save Changes
                              </button>
                          </div>
                      </form>
                  </div>
              </div>
          </div>
          <?php endif; ?>
          <?php endif; ?>

          <script>
            const quoteId = <?php echo (int)$quoteId; ?>;
            const csrfToken = '<?php echo htmlspecialchars($csrfToken); ?>';

            // --- Delete Confirmation ---
            function confirmDeleteQuote() {
              if (!confirm('Delete quote <?php echo htmlspecialchars($quote['quote_number']); ?>? This cannot be undone.')) return;
              const form = document.createElement('form');
              form.method = 'POST';
              form.innerHTML = '<input type="hidden" name="csrf_token" value="' + csrfToken + '">' +
                               '<input type="hidden" name="action" value="delete">';
              document.body.appendChild(form);
              form.submit();
            }

            // --- Approve Modal ---
            function showApproveModal() {
              $('#approveModal').modal('show');
            }

            // --- Decline Modal ---
            function showDeclineModal() {
              $('#declineModal').modal('show');
            }

            // --- Copy the customer link ---
            function copyCustomerLink(btn) {
              var f = document.getElementById('mwCustomerLink');
              if (!f) return;
              f.select();
              var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy'; }, 1800); };
              if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(f.value).then(done, function () { document.execCommand('copy'); done(); });
              else { document.execCommand('copy'); done(); }
            }

            // --- Contact Edit Modal ---
            function showContactEditModal() {
              $('#contactEditModal').modal('show');
            }

            // Handle contact edit form via AJAX
            const contactForm = document.getElementById('contactEditForm');
            if (contactForm) {
              contactForm.addEventListener('submit', function(e) {
                e.preventDefault();
                const btn = document.getElementById('contactSaveBtn');
                btn.disabled = true;
                btn.innerHTML = '<i data-feather="loader" class="mr-1"></i> Saving...';

                const formData = new FormData(this);
                fetch('view.php?id=' + quoteId, {
                  method: 'POST',
                  headers: { 'X-Requested-With': 'XMLHttpRequest' },
                  body: formData
                })
                .then(r => r.json())
                .then(data => {
                  if (data.success) {
                    // Reload to show updated info
                    window.location.href = 'view.php?id=' + quoteId + '&saved=1';
                  } else {
                    alert('Error: ' + (data.error || 'Failed to save.'));
                    btn.disabled = false;
                    btn.innerHTML = '<i data-feather="save" class="mr-1"></i> Save Changes';
                  }
                })
                .catch(err => {
                  console.error(err);
                  alert('Error saving contact.');
                  btn.disabled = false;
                  btn.innerHTML = '<i data-feather="save" class="mr-1"></i> Save Changes';
                });
              });
            }

            // --- Notes ---
            function toggleNoteForm() {
              const form = document.getElementById('noteForm');
              form.style.display = form.style.display === 'none' ? 'block' : 'none';
              if (form.style.display === 'block') {
                document.getElementById('noteContent').focus();
              } else {
                document.getElementById('noteContent').value = '';
                document.getElementById('noteType').value = 'general';
              }
            }

            function saveNote() {
              const content = document.getElementById('noteContent').value.trim();
              const noteType = document.getElementById('noteType').value;

              if (!content) {
                alert('Please enter a note.');
                return;
              }

              const formData = new FormData();
              formData.append('quote_id', quoteId);
              formData.append('content', content);
              formData.append('note_type', noteType);
              formData.append('csrf_token', csrfToken);

              fetch('handle-note-save.php', {
                method: 'POST',
                body: formData
              })
              .then(response => response.json())
              .then(data => {
                if (data.success) {
                  addNoteToList(data.note);
                  document.getElementById('noteContent').value = '';
                  document.getElementById('noteType').value = 'general';
                  toggleNoteForm();
                } else {
                  alert('Error: ' + (data.error || 'Failed to save note'));
                }
              })
              .catch(err => {
                console.error('Error:', err);
                alert('Error saving note');
              });
            }

            function addNoteToList(note) {
              const notesList = document.getElementById('notesList');
              const noNotesMsg = document.querySelector('.mw-notes-panel .text-muted');

              if (noNotesMsg && noNotesMsg.textContent.includes('No notes')) {
                noNotesMsg.remove();
              }

              const noteHtml = `
                <li class="mw-note-item mb-3 pb-3 border-bottom">
                  <div class="mw-note-header d-flex justify-content-between align-items-start mb-1">
                    <span class="badge ${note.type_class}" style="font-size: 11px;">
                      ${note.type_label}
                    </span>
                    <small class="text-muted">just now</small>
                  </div>
                  <div class="mw-note-content" style="font-size: 13px; line-height: 1.5; white-space: pre-wrap;">
                    ${note.content}
                  </div>
                  <div class="mw-note-footer mt-1">
                    <small class="text-muted">by ${note.created_by_name}</small>
                  </div>
                </li>
              `;

              if (notesList) {
                notesList.insertAdjacentHTML('afterbegin', noteHtml);
              }
            }

            // ── Edit a service in place (opens the editor row under that line) ──
            document.addEventListener('click', function (e) {
              const editBtn = e.target.closest('.mw-line-edit-btn');
              if (editBtn) {
                const row = document.querySelector('tr.mw-line-edit-row[data-edit-for="' + editBtn.dataset.editTarget + '"]');
                if (!row) return;
                const open = row.hasAttribute('hidden');
                if (open) row.removeAttribute('hidden'); else row.setAttribute('hidden', '');
                editBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open) row.querySelector('input[name="service_type"]').focus();
                return;
              }
              const cancelBtn = e.target.closest('.mw-line-edit-cancel');
              if (cancelBtn) {
                const row = cancelBtn.closest('tr.mw-line-edit-row');
                if (!row) return;
                row.setAttribute('hidden', '');
                const btn = document.querySelector('.mw-line-edit-btn[data-edit-target="' + row.dataset.editFor + '"]');
                if (btn) { btn.setAttribute('aria-expanded', 'false'); btn.focus(); }
              }
            });

            // ── Drag-and-drop line item reordering ─────────────────────────────
            (function () {
              const tbody = document.getElementById('sortableLineItems');
              if (!tbody) return;

              let dragSrc = null;

              // A line's editor row (if any) must stay directly under that line when it is dragged.
              function editRowOf(row) {
                return tbody.querySelector('tr.mw-line-edit-row[data-edit-for="' + row.dataset.itemId + '"]');
              }
              function keepEditRowWith(row) {
                const er = editRowOf(row);
                if (er) row.after(er);
              }

              // Walk backwards to find the section this row belongs to
              function getRowSection(row) {
                let el = row.previousElementSibling;
                while (el) {
                  if (el.classList.contains('mw-section-header-row')) return el.dataset.section || '';
                  if (el.classList.contains('mw-sortable-row'))       return el.dataset.section || '';
                  el = el.previousElementSibling;
                }
                return '';
              }

              function initRow(row) {
                row.addEventListener('dragstart', function (e) {
                  dragSrc = row;
                  e.dataTransfer.effectAllowed = 'move';
                  e.dataTransfer.setData('text/plain', row.dataset.itemId);
                  setTimeout(() => row.classList.add('mw-dragging'), 0);
                });

                row.addEventListener('dragend', function () {
                  row.classList.remove('mw-dragging');
                  tbody.querySelectorAll('.mw-drop-before, .mw-drop-after').forEach(r => r.classList.remove('mw-drop-before', 'mw-drop-after'));
                  dragSrc = null;
                });

                row.addEventListener('dragover', function (e) {
                  e.preventDefault();
                  e.dataTransfer.dropEffect = 'move';
                  if (row !== dragSrc) {
                    tbody.querySelectorAll('.mw-drop-before, .mw-drop-after').forEach(r => r.classList.remove('mw-drop-before', 'mw-drop-after'));
                    const rect = row.getBoundingClientRect();
                    row.classList.add(e.clientY < rect.top + rect.height / 2 ? 'mw-drop-before' : 'mw-drop-after');
                  }
                });

                row.addEventListener('drop', function (e) {
                  e.preventDefault();
                  if (!dragSrc || dragSrc === row) return;
                  row.classList.remove('mw-drop-before', 'mw-drop-after');
                  const rect = row.getBoundingClientRect();
                  if (e.clientY < rect.top + rect.height / 2) {
                    tbody.insertBefore(dragSrc, row);
                  } else {
                    // Below the target means below its editor row too.
                    (editRowOf(row) || row).after(dragSrc);
                  }
                  keepEditRowWith(dragSrc);
                  dragSrc.dataset.section = getRowSection(dragSrc);
                  saveOrder();
                });
              }

              tbody.querySelectorAll('.mw-sortable-row').forEach(initRow);

              // Dropping onto a section header places the item as the first in that section
              tbody.querySelectorAll('.mw-section-header-row').forEach(function (sectionRow) {
                sectionRow.addEventListener('dragover', function (e) {
                  e.preventDefault();
                  e.dataTransfer.dropEffect = 'move';
                  sectionRow.classList.add('mw-drag-over-section');
                });
                sectionRow.addEventListener('dragleave', function () {
                  sectionRow.classList.remove('mw-drag-over-section');
                });
                sectionRow.addEventListener('drop', function (e) {
                  e.preventDefault();
                  sectionRow.classList.remove('mw-drag-over-section');
                  if (!dragSrc) return;
                  sectionRow.after(dragSrc);
                  keepEditRowWith(dragSrc);
                  dragSrc.dataset.section = sectionRow.dataset.section;
                  saveOrder();
                });
              });

              function saveOrder() {
                const allRows = tbody.querySelectorAll('tr');
                const items = [];
                let currentSection = '';
                let sortIndex = 0;

                allRows.forEach(function (row) {
                  if (row.classList.contains('mw-section-header-row')) {
                    currentSection = row.dataset.section || '';
                  } else if (row.classList.contains('mw-sortable-row')) {
                    items.push({
                      id: parseInt(row.dataset.itemId),
                      sort_order: sortIndex++,
                      section_name: currentSection || null
                    });
                  }
                });

                showReorderStatus('saving');

                fetch('../api/quote-reorder.php', {
                  method: 'POST',
                  headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                  },
                  body: JSON.stringify({ quote_id: quoteId, items: items, csrf_token: csrfToken })
                })
                .then(r => r.json())
                .then(data => showReorderStatus(data.success ? 'saved' : 'error'))
                .catch(() => showReorderStatus('error'));
              }

              function showReorderStatus(status) {
                const el = document.getElementById('mw-reorder-status');
                if (!el) return;
                if (status === 'saving') {
                  el.textContent = 'Saving…';
                  el.className = 'mw-reorder-status mw-reorder-saving';
                  el.style.display = 'inline-block';
                } else if (status === 'saved') {
                  el.textContent = '✓ Saved';
                  el.className = 'mw-reorder-status mw-reorder-saved';
                  el.style.display = 'inline-block';
                  setTimeout(() => { el.style.display = 'none'; }, 2000);
                } else {
                  el.textContent = '⚠ Error saving';
                  el.className = 'mw-reorder-status mw-reorder-error';
                  el.style.display = 'inline-block';
                  setTimeout(() => { el.style.display = 'none'; }, 3000);
                }
              }
            })();
          </script>

<!-- ── Client Preview Drawer ──────────────────────────────────────────── -->
<div id="previewDrawerBackdrop" class="mw-preview-backdrop" onclick="closePreviewDrawer()"></div>
<div id="previewDrawer" class="mw-preview-drawer">
    <div class="mw-preview-drawer-header">
        <div class="mw-preview-drawer-title">
            <i data-feather="eye" style="width:16px;height:16px;"></i>
            Client Preview
            <span class="mw-preview-badge">How your client sees this</span>
        </div>
        <div class="mw-preview-drawer-actions">
            <button type="button" class="btn btn-sm btn-outline-light" onclick="refreshPreview()" title="Reload preview (after saving changes)">
                <i data-feather="refresh-cw" style="width:13px;height:13px;vertical-align:middle;margin-right:4px;"></i>Refresh
            </button>
            <button type="button" class="btn btn-sm btn-outline-light" onclick="closePreviewDrawer()" title="Close preview">
                <i data-feather="x" style="width:15px;height:15px;"></i>
            </button>
        </div>
    </div>
    <div class="mw-preview-drawer-body">
        <iframe id="previewIframe" class="mw-preview-iframe" src="" title="Client quote preview"></iframe>
    </div>
</div>

<script>
function openPreviewDrawer() {
    const drawer = document.getElementById('previewDrawer');
    const backdrop = document.getElementById('previewDrawerBackdrop');
    const iframe = document.getElementById('previewIframe');
    const previewUrl = '/customer/quote.php?_preview=<?php echo (int)$quoteId; ?>';
    if (!iframe.src || iframe.src === window.location.href || iframe.getAttribute('data-loaded') !== '1') {
        iframe.src = previewUrl;
        iframe.setAttribute('data-loaded', '1');
    }
    drawer.classList.add('open');
    backdrop.classList.add('open');
    if (typeof feather !== 'undefined') feather.replace();
}

function closePreviewDrawer() {
    document.getElementById('previewDrawer').classList.remove('open');
    document.getElementById('previewDrawerBackdrop').classList.remove('open');
}

function refreshPreview() {
    const iframe = document.getElementById('previewIframe');
    iframe.src = '/customer/quote.php?_preview=<?php echo (int)$quoteId; ?>&_t=' + Date.now();
    const btn = document.querySelector('#previewDrawer .btn-outline-light');
    if (btn) {
        btn.textContent = 'Refreshing…';
        iframe.onload = () => {
            btn.innerHTML = '<i data-feather="refresh-cw" style="width:13px;height:13px;vertical-align:middle;margin-right:4px;"></i>Refresh';
            if (typeof feather !== 'undefined') feather.replace();
        };
    }
}

// Keyboard shortcut: Escape closes drawer
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closePreviewDrawer();
});
</script>

<?php include dirname(__DIR__) . '/includes/appstack_footer.php'; ?>
