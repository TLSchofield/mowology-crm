<?php
/**
 * Create Contract
 * Can be reached from an accepted quote (quote_id in GET), directly from a client
 * page (?contact_id=X&property_id=Y), or manually from the Contracts list.
 *
 * Wizard flow (manual): 1) pick contact  2) pick property  3) fill details
 */
require_once dirname(__DIR__) . '/../loginAuth/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';

requireLogin();
$user = getCurrentUser();
requirePermission('jobs.edit');

$db = getDB();

// ── Pre-fill from quote if provided ──────────────────────────────────────
$quoteId = intval($_GET['quote_id'] ?? 0);
$quote   = null;

if ($quoteId) {
    $stmt = $db->prepare("
        SELECT q.*,
               p.address AS property_address, p.city AS property_city,
               p.site_contact_id,
               COALESCE(q.contact_id, qr.contact_id, p.site_contact_id) AS resolved_contact_id,
               COALESCE(qc.first_name, qrc.first_name, pc.first_name) AS contact_first,
               COALESCE(qc.last_name,  qrc.last_name,  pc.last_name)  AS contact_last,
               c.company_name AS quote_company_name
        FROM quotes q
        JOIN properties p ON q.property_id = p.id
        LEFT JOIN quote_requests qr  ON qr.quote_id  = q.id
        LEFT JOIN contacts qc        ON qc.id  = q.contact_id
        LEFT JOIN contacts qrc       ON qrc.id = qr.contact_id
        LEFT JOIN contacts pc        ON pc.id  = p.site_contact_id
        LEFT JOIN companies c        ON c.id   = q.company_id
        WHERE q.id = ? AND q.status = 'accepted'
    ");
    $stmt->execute([$quoteId]);
    $quote = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($quote) {
        $existing = $db->prepare("SELECT id, contract_number FROM contracts WHERE quote_id = ? LIMIT 1");
        $existing->execute([$quoteId]);
        $existingContract = $existing->fetch(PDO::FETCH_ASSOC);
        if (!$existingContract) {
            // A quote ticked onto a multi-property contract is on that contract too (not only the primary one).
            try {
                $onBundle = $db->prepare("SELECT c.id, c.contract_number FROM contract_quotes cq JOIN contracts c ON c.id = cq.contract_id WHERE cq.quote_id = ? LIMIT 1");
                $onBundle->execute([$quoteId]);
                $existingContract = $onBundle->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (PDOException $e) {
                // migration 1473 not run here yet: no multi-property contracts exist
            }
        }
        if ($existingContract) {
            header("Location: view.php?id={$existingContract['id']}&from=quote");
            exit;
        }

        // Snow & salt contract quotes get the same set-up as signing online does
        // (per-visit contract + daily route plan, one rate billed per run). The
        // generic form would put every rate on one plan and bill the sum.
        // It writes a contract and a plan, so it runs only on the confirm button
        // (POST + CSRF) — never on a page load or a prefetch (Fable review 2026-10-12).
        require_once APP_ROOT . '/Modules/Contracts/Services/SnowContractService.php';
        $isSnowQuote = SnowContractService::isSnowContractQuote($quote);
        if ($isSnowQuote
            && $_SERVER['REQUEST_METHOD'] === 'POST'
            && ($_POST['action'] ?? '') === 'snow_setup'
            && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
            require_once CRM_INCLUDES . '/plan-functions.php';
            $snowSetup = (new SnowContractService($db))->setupFromSignedQuote($quoteId);
            if (!empty($snowSetup['contract_id']) && in_array($snowSetup['status'], ['done', 'already'], true)) {
                header("Location: view.php?id={$snowSetup['contract_id']}&created=1");
                exit;
            }
            $snowSetupError = 'Automatic snow & salt set-up did not finish: ' . ($snowSetup['detail'] ?? $snowSetup['status']);
        }
    }
}

// ── Other accepted contract quotes for the same client (one contract, several properties) ──
require_once APP_ROOT . '/Modules/Contracts/Services/ContractBundleService.php';
$otherQuotes = ($quote && !empty($quote['is_contract']) && empty($isSnowQuote))
    ? (new ContractBundleService($db))->eligibleQuotes($quoteId)
    : [];

// ── Pre-fill from direct URL params (?contact_id=X&property_id=Y) ────────
$directContactId  = intval($_GET['contact_id']  ?? 0);
$directPropertyId = intval($_GET['property_id'] ?? 0);

$prefilledContactId   = 0;
$prefilledContactName = '';
$prefilledPropertyId  = 0;
$prefilledProperties  = [];

if ($quote) {
    $prefilledContactId   = intval($quote['resolved_contact_id'] ?? 0);
    $prefilledContactName = trim(($quote['contact_first'] ?? '') . ' ' . ($quote['contact_last'] ?? ''));
    $prefilledPropertyId  = intval($quote['property_id'] ?? 0);
} elseif ($directContactId) {
    $stmt = $db->prepare("SELECT id, first_name, last_name FROM contacts WHERE id = ?");
    $stmt->execute([$directContactId]);
    $dc = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($dc) {
        $prefilledContactId   = $directContactId;
        $prefilledContactName = trim($dc['first_name'] . ' ' . $dc['last_name']);
        $prefilledPropertyId  = $directPropertyId;
        $prefilledProperties = getPropertiesForContact($directContactId, $db, true);
    }
}

// ── Terms templates ───────────────────────────────────────────────────────
require_once APP_ROOT . '/Modules/Contracts/Services/ContractTermsService.php';
$termsSvc       = new ContractTermsService($db);
$termsTemplates = $termsSvc->listTemplates(true);

// ── POST: create contract ─────────────────────────────────────────────────
$error = $snowSetupError ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'snow_setup' && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $data = [
        'property_id'    => intval($_POST['property_id'] ?? 0),
        'contact_id'     => intval($_POST['contact_id'] ?? 0),
        'quote_id'       => intval($_POST['quote_id'] ?? 0) ?: null,
        'title'          => trim($_POST['title'] ?? ''),
        'billing_cycle'  => $_POST['billing_cycle'] ?? 'monthly',
        'billing_amount' => $_POST['billing_amount'] ?? '',
        'invoice_timing' => in_array($_POST['invoice_timing'] ?? '', ['after_visit','end_of_month','upfront'], true) ? $_POST['invoice_timing'] : 'after_visit',
        'start_date'     => $_POST['start_date'] ?? '',
        'end_date'       => $_POST['end_date'] ?? '',
        'renewal_date'   => $_POST['renewal_date'] ?? '',
        'renewal_increase_pct' => $_POST['renewal_increase_pct'] ?? '',
        'notes'          => trim($_POST['notes'] ?? ''),
        'terms_template_id' => intval($_POST['terms_template_id'] ?? 0) ?: null,
    ];

    // Seasonal templates decide two things the form should not be trusted with:
    // a snow contract must never auto-renew, and its end date is the end of the
    // season, not whatever was typed. "Nov 1 to Mar 31" is a billing boundary,
    // not a sentence in the terms.
    if (!empty($data['terms_template_id'])) {
        $tpl = $termsSvc->getTemplate((int)$data['terms_template_id']);
        if ($tpl) {
            if ($termsSvc->forcesNoAutoRenew($tpl)) {
                $data['auto_renew']   = 0;
                $data['renewal_date'] = '';
            }
            $window = $termsSvc->seasonWindow($tpl, $data['start_date'] ?: null);
            if ($window && empty($data['end_date'])) {
                $data['end_date'] = $window['end'];
            }
        }
    }

    // Ticked extra quotes: one contract over several properties. The server re-checks that each is an
    // eligible quote for this client; the posted per-property amounts are what gets billed.
    $bundleIds     = [];
    $bundleMonthly = [];
    $bundleError   = '';
    $postedExtra   = array_map('intval', (array)($_POST['bundle_quote_ids'] ?? []));
    if ($postedExtra && !empty($data['quote_id'])) {
        $bundleSvc = new ContractBundleService($db);
        $allowed   = array_map('intval', array_column($bundleSvc->eligibleQuotes((int)$data['quote_id']), 'id'));
        $extra     = array_values(array_intersect($postedExtra, $allowed));
        if ($extra) {
            $bundleIds = array_merge([(int)$data['quote_id']], $extra);
            foreach ($bundleIds as $bid) {
                $bundleMonthly[$bid] = $_POST['bundle_monthly'][$bid] ?? null;
                if ($bundleMonthly[$bid] === null || $bundleMonthly[$bid] === '' || !is_numeric($bundleMonthly[$bid])) {
                    $bundleError = 'Each property needs an amount. Add an end date so the monthly amounts can be worked out, or type them in.';
                }
            }
        }
    }

    if ($bundleError !== '') {
        $result = ['success' => false, 'contract_id' => null, 'contract_number' => null, 'errors' => [$bundleError]];
    } else {
        // Contract and its property rows are saved together or not at all.
        if ($bundleIds) $db->beginTransaction();
        $result = createContract($data, (int)$user['id']);
        if ($bundleIds) {
            if ($result['success']) {
                $att = $bundleSvc->attach((int)$result['contract_id'], $bundleIds, $bundleMonthly);
                if ($att['ok']) {
                    $db->commit();
                } else {
                    $db->rollBack();
                    $result = ['success' => false, 'contract_id' => null, 'contract_number' => null, 'errors' => $att['errors']];
                }
            } elseif ($db->inTransaction()) {
                $db->rollBack();
            }
        }
    }

    if ($result['success']) {
        $contractId = $result['contract_id'];
        if (!empty($data['quote_id'])) {
            // A contract quote signed online already carries the client's signature
            // and "I agree" — the contract inherits it rather than asking again.
            try {
                require_once APP_ROOT . '/Modules/Contracts/Services/ContractService.php';
                (new ContractService($db))->adoptQuoteSignature((int)$contractId, (int)$data['quote_id'], (int)$user['id']);
            } catch (\Throwable $e) {
                error_log("[contracts/create] quote signature not carried to contract {$contractId}: " . $e->getMessage());
            }
            // Several properties: build the plans for each ticked quote in turn (create-from-quote follows the queue).
            $queueParam = count($bundleIds) > 1 ? '&queue=' . implode(',', array_slice($bundleIds, 1)) : '';
            header("Location: ../jobs/create-from-quote.php?quote_id={$data['quote_id']}&contract_id={$contractId}{$queueParam}");
        } else {
            header("Location: view.php?id={$contractId}&created=1");
        }
        exit;
    } else {
        $error = implode(' ', $result['errors']);
    }
}

$csrfToken = generateCSRFToken();

// Defaults from quote
$defaultPropertyId  = $quote['property_id']  ?? $directPropertyId;
$defaultContactId   = $prefilledContactId;
$defaultTitle       = $quote ? ($quote['title'] ?: '') : '';
$defaultStartDate   = $quote && $quote['accepted_at'] ? date('Y-m-d', strtotime($quote['accepted_at'])) : date('Y-m-d');
// Quotes store their total in `amount` (total_amount was never written, so this
// always prefilled $0.00). No thousands separator: "1,024.28" posts as 1.
$defaultBillingAmt  = $quote ? number_format((float)($quote['amount'] ?? 0), 2, '.', '') : '';
$defaultBillingCycle = 'monthly';
require_once APP_ROOT . '/Modules/Contracts/Services/ContractService.php';
$defaultRenewalPct  = ContractService::defaultRenewalIncreasePct($db);
$contactName        = $prefilledContactName;
$propertyAddress    = $quote ? trim(($quote['property_address'] ?? '') . ', ' . ($quote['property_city'] ?? '')) : '';

$pageTitle  = 'New Contract';
$activePage = 'contracts';
?>
<?php include dirname(__DIR__) . '/includes/appstack_head.php'; ?>

          <a href="<?php echo $quoteId ? '../quotes/view.php?id=' . $quoteId : '../contracts_appstack.php'; ?>" class="mw-back-link">
              &larr; <?php echo $quoteId ? 'Back to Quote' : 'Back to Contracts'; ?>
          </a>

          <h1 class="h3 mb-1">New Contract</h1>
          <p class="text-muted mb-4">
              <?php if ($quote): ?>
                  From <strong><?php echo htmlspecialchars($quote['quote_number']); ?></strong>
                  &mdash; <?php echo htmlspecialchars($contactName); ?>
                  &mdash; <?php echo htmlspecialchars($propertyAddress); ?>
              <?php else: ?>
                  Select a contact and property, then fill in the contract details.
              <?php endif; ?>
          </p>

          <?php if ($error): ?>
              <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
          <?php endif; ?>

          <?php if ($quote && !empty($isSnowQuote) && empty($snowSetupError)): ?>
              <div class="card mb-3">
                  <div class="card-header"><h5 class="card-title mb-0">Snow &amp; salt contract</h5></div>
                  <div class="card-body">
                      <p class="mb-3">This quote is a snow &amp; salt contract. Setting it up creates a per-visit contract and the daily route plan, billed one rate per run — the same set-up as when a client signs online.</p>
                      <form method="POST">
                          <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                          <input type="hidden" name="action" value="snow_setup">
                          <button type="submit" class="btn btn-primary">Set up snow &amp; salt contract</button>
                      </form>
                  </div>
              </div>
          <?php else: ?>
          <form method="POST" id="contractForm">
              <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
              <input type="hidden" name="quote_id"    value="<?php echo (int)$quoteId; ?>">
              <input type="hidden" name="contact_id"  id="hiddenContactId" value="<?php echo (int)$defaultContactId; ?>">
              <input type="hidden" name="property_id" id="hiddenPropertyId" value="<?php echo (int)$defaultPropertyId; ?>">

              <div class="row">
                  <div class="col-md-8">

                      <?php if ($quote): ?>
                          <!-- Quote-originated: show locked contact/property -->
                          <div class="card mb-3">
                              <div class="card-header"><h5 class="card-title mb-0">Client &amp; Property</h5></div>
                              <div class="card-body">
                                  <div class="mw-form-row">
                                      <label class="mw-form-label">Client</label>
                                      <div class="mw-form-value text-muted">
                                          <?php if (!empty($quote['quote_company_name'])): ?>
                                              <strong><?php echo htmlspecialchars($quote['quote_company_name']); ?></strong>
                                              <?php if (!empty($quote['accepted_by_name'])): ?>
                                                  <div style="font-size:0.85em;">
                                                      Signed by <?php echo htmlspecialchars($quote['accepted_by_name']); ?><?php
                                                      if (!empty($quote['accepted_by_title'])) echo ', ' . htmlspecialchars($quote['accepted_by_title']);
                                                      ?>
                                                  </div>
                                              <?php elseif ($contactName) : ?>
                                                  <div style="font-size:0.85em;">Contact: <?php echo htmlspecialchars($contactName); ?></div>
                                              <?php endif; ?>
                                          <?php else: ?>
                                              <?php echo htmlspecialchars($contactName); ?>
                                          <?php endif; ?>
                                      </div>
                                  </div>
                                  <div class="mw-form-row">
                                      <label class="mw-form-label">Property</label>
                                      <div class="mw-form-value text-muted"><?php echo htmlspecialchars($propertyAddress); ?></div>
                                  </div>
                              </div>
                          </div>

                      <?php else: ?>
                          <!-- Manual / direct-link: wizard steps 1 & 2 -->
                          <div class="card mb-3" id="clientPropertyCard">
                              <div class="card-header"><h5 class="card-title mb-0">Step 1 — Select Client</h5></div>
                              <div class="card-body">

                                  <!-- Contact search -->
                                  <div class="mw-form-row">
                                      <label class="mw-form-label" for="clientSearchInput">Contact <span class="text-danger">*</span></label>
                                      <div class="mw-client-search-wrapper">
                                          <input type="text" id="clientSearchInput" class="form-control"
                                                 placeholder="Type to search contacts…"
                                                 autocomplete="off"
                                                 value="<?php echo htmlspecialchars($contactName); ?>">
                                          <div id="clientSearchResults" class="mw-client-search-results"></div>
                                      </div>
                                      <small class="form-text text-muted" id="contactHint">
                                          <?php echo $prefilledContactId ? '' : 'Start typing a name or email.'; ?>
                                      </small>
                                  </div>

                                  <!-- Property cards (step 2, revealed after contact chosen) -->
                                  <div class="mw-form-row" id="propertyRow" style="<?php echo $prefilledContactId ? '' : 'display:none'; ?>">
                                      <label class="mw-form-label">Property <span class="text-danger">*</span></label>
                                      <div id="propertyList" class="mw-property-list">
                                          <?php foreach ($prefilledProperties as $prop): ?>
                                              <div class="mw-property-card<?php echo ($defaultPropertyId == $prop['id']) ? ' selected' : ''; ?>"
                                                   data-property-id="<?php echo (int)$prop['id']; ?>">
                                                  <i data-feather="map-pin"></i>
                                                  <div class="mw-property-card-info">
                                                      <span class="mw-property-card-addr"><?php echo htmlspecialchars($prop['address'] . ', ' . $prop['city']); ?></span>
                                                      <?php if ($prop['property_type']): ?>
                                                          <span class="mw-property-card-type"><?php echo htmlspecialchars($prop['property_type']); ?></span>
                                                      <?php endif; ?>
                                                  </div>
                                              </div>
                                          <?php endforeach; ?>
                                      </div>
                                      <div id="addPropertyBtnRow" class="mt-2" style="display:none;">
                                          <button type="button" class="btn btn-sm btn-outline-secondary" id="addPropertyBtn">
                                              <i data-feather="plus" style="width:13px;height:13px;"></i> Add new property
                                          </button>
                                      </div>
                                      <small class="form-text text-muted" id="propertyHint"></small>
                                  </div>

                                  <!-- Selection summary chip (shows after both chosen) -->
                                  <div id="selectionSummary" class="mt-2" style="display:none;">
                                      <div class="alert alert-success py-2 px-3 mb-0 d-flex justify-content-between align-items-center">
                                          <span id="selectionText"></span>
                                          <button type="button" class="btn btn-sm btn-link text-muted p-0 ml-2" id="clearSelectionBtn"
                                                  title="Change contact/property">
                                              <i data-feather="x" style="width:14px;height:14px;"></i>
                                          </button>
                                      </div>
                                  </div>

                              </div>
                          </div>
                      <?php endif; ?>

                      <?php if ($otherQuotes): ?>
                      <!-- One contract over several properties: tick the quotes that belong on it. Unticked quotes stay ordinary quotes. -->
                      <div class="card mb-3" id="bundleCard">
                          <div class="card-header">
                              <h5 class="card-title mb-0">Other properties on this contract</h5>
                              <small class="text-muted">This client has more accepted contract quotes. Tick the ones that belong on this contract. Unticked quotes stay separate.</small>
                          </div>
                          <div class="card-body p-0">
                              <table class="table table-sm mb-0" id="bundleTable">
                                  <thead>
                                      <tr>
                                          <th style="width:36px;"></th>
                                          <th>Property</th>
                                          <th class="text-right">Quote</th>
                                          <th class="text-right" style="width:150px;" id="bundleAmtHead">Per month</th>
                                      </tr>
                                  </thead>
                                  <tbody>
                                      <tr class="bundle-row" data-primary="1" data-subtotal="<?php echo htmlspecialchars(number_format((float)($quote['subtotal'] ?? 0), 2, '.', '')); ?>">
                                          <td><input type="checkbox" checked disabled aria-label="This quote is on the contract"></td>
                                          <td>
                                              <strong><?php echo htmlspecialchars($propertyAddress); ?></strong>
                                              <div class="small text-muted"><?php echo htmlspecialchars($quote['quote_number']); ?> &middot; this quote</div>
                                          </td>
                                          <td class="text-right">$<?php echo number_format((float)($quote['subtotal'] ?? 0), 2); ?></td>
                                          <td><input type="number" step="0.01" min="0" class="form-control form-control-sm text-right bundle-amt"
                                                     name="bundle_monthly[<?php echo (int)$quoteId; ?>]" disabled></td>
                                      </tr>
                                      <?php foreach ($otherQuotes as $oq): ?>
                                      <tr class="bundle-row" data-subtotal="<?php echo htmlspecialchars(number_format((float)($oq['subtotal'] ?? 0), 2, '.', '')); ?>">
                                          <td><input type="checkbox" class="bundle-tick" name="bundle_quote_ids[]" value="<?php echo (int)$oq['id']; ?>"
                                                     aria-label="Put <?php echo htmlspecialchars($oq['quote_number']); ?> on this contract"></td>
                                          <td>
                                              <strong><?php echo htmlspecialchars(trim($oq['property_address'] . ($oq['property_city'] ? ', ' . $oq['property_city'] : ''))); ?></strong>
                                              <div class="small text-muted"><?php echo htmlspecialchars($oq['quote_number']); ?><?php echo $oq['title'] ? ' &middot; ' . htmlspecialchars($oq['title']) : ''; ?></div>
                                          </td>
                                          <td class="text-right">$<?php echo number_format((float)($oq['subtotal'] ?? 0), 2); ?></td>
                                          <td><input type="number" step="0.01" min="0" class="form-control form-control-sm text-right bundle-amt"
                                                     name="bundle_monthly[<?php echo (int)$oq['id']; ?>]" disabled></td>
                                      </tr>
                                      <?php endforeach; ?>
                                  </tbody>
                                  <tfoot>
                                      <tr>
                                          <th colspan="3" class="text-right" id="bundleTotalLabel">Contract total per month (before GST)</th>
                                          <th class="text-right" id="bundleTotal">&mdash;</th>
                                      </tr>
                                  </tfoot>
                              </table>
                              <p class="small text-muted px-3 py-2 mb-0" id="bundleHint"></p>
                          </div>
                      </div>
                      <?php endif; ?>

                      <!-- Contract Details (step 3) -->
                      <div class="card mb-3" id="detailsCard"
                           style="<?php echo (!$quote && !$defaultPropertyId) ? 'display:none;' : ''; ?>">
                          <div class="card-header">
                              <h5 class="card-title mb-0"><?php echo $quote ? 'Contract Details' : 'Step 2 — Contract Details'; ?></h5>
                          </div>
                          <div class="card-body">

                              <div class="mw-form-row">
                                  <label class="mw-form-label" for="title">Contract Title <span class="text-muted">(optional)</span></label>
                                  <input type="text" id="title" name="title" class="form-control"
                                         value="<?php echo htmlspecialchars($defaultTitle); ?>"
                                         placeholder="e.g. Full-Service Landscaping 2026">
                              </div>

                              <div class="mw-form-row">
                                  <label class="mw-form-label" for="start_date">Start Date <span class="text-danger">*</span></label>
                                  <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#start_date" aria-haspopup="true" aria-expanded="false">
                                      <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                      <span class="mw-datepicker-date" data-mw-dp-label></span>
                                      <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                  </button>
                                  <input type="date" id="start_date" name="start_date" class="form-control" hidden
                                         value="<?php echo htmlspecialchars($defaultStartDate); ?>" required>
                              </div>

                              <?php if ($termsTemplates): ?>
                              <div class="mw-form-row">
                                  <label class="mw-form-label" for="terms_template_id">Terms &amp; Conditions</label>
                                  <select id="terms_template_id" name="terms_template_id" class="form-control">
                                      <option value="">Use the default for this service</option>
                                      <?php foreach ($termsTemplates as $t): ?>
                                          <option value="<?php echo (int)$t['id']; ?>"
                                                  data-season="<?php echo htmlspecialchars((string)($t['season_end'] ?? '')); ?>"
                                                  data-norenew="<?php echo !empty($t['forces_no_auto_renew']) ? '1' : '0'; ?>">
                                              <?php echo htmlspecialchars($t['name']); ?><?php
                                                  echo !empty($t['season_start']) && !empty($t['season_end'])
                                                      ? ' (' . htmlspecialchars($t['season_start']) . ' to ' . htmlspecialchars($t['season_end']) . ')'
                                                      : ''; ?>
                                          </option>
                                      <?php endforeach; ?>
                                  </select>
                                  <small class="text-muted d-block mt-1" id="termsHint">
                                      The client sees these in full and must tick to agree before they can sign.
                                  </small>
                              </div>
                              <?php endif; ?>

                              <div class="row">
                                  <div class="col-sm-6">
                                      <div class="mw-form-row">
                                          <label class="mw-form-label" for="end_date">End Date <span class="text-muted">(optional)</span></label>
                                          <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#end_date" aria-haspopup="true" aria-expanded="false">
                                              <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                              <span class="mw-datepicker-date" data-mw-dp-label></span>
                                              <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                          </button>
                                          <input type="date" id="end_date" name="end_date" class="form-control" hidden>
                                      </div>
                                  </div>
                                  <div class="col-sm-6">
                                      <div class="mw-form-row">
                                          <label class="mw-form-label" for="renewal_date">Renewal Date <span class="text-muted">(optional)</span></label>
                                          <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#renewal_date" aria-haspopup="true" aria-expanded="false">
                                              <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                              <span class="mw-datepicker-date" data-mw-dp-label></span>
                                              <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                          </button>
                                          <input type="date" id="renewal_date" name="renewal_date" class="form-control" hidden>
                                      </div>
                                  </div>
                              </div>

                              <div class="mw-form-row">
                                  <label class="mw-form-label" for="renewal_increase_pct">Annual Increase %</label>
                                  <div class="input-group">
                                      <input type="number" id="renewal_increase_pct" name="renewal_increase_pct" class="form-control"
                                             step="0.1" min="0" max="50"
                                             value="<?php echo htmlspecialchars(number_format((float)$defaultRenewalPct, 1, '.', '')); ?>">
                                      <div class="input-group-append"><span class="input-group-text">%</span></div>
                                  </div>
                                  <small class="form-text text-muted">Applied to the billing amount on each renewal.</small>
                              </div>

                              <div class="mw-form-row">
                                  <label class="mw-form-label" for="notes">Notes <span class="text-muted">(optional)</span></label>
                                  <textarea id="notes" name="notes" class="form-control" rows="3"
                                            placeholder="Internal notes about this contract…"></textarea>
                              </div>

                          </div>
                      </div>

                  </div><!-- /col-md-8 -->

                  <div class="col-md-4">
                      <div class="card mb-3" id="billingCard"
                           style="<?php echo (!$quote && !$defaultPropertyId) ? 'display:none;' : ''; ?>">
                          <div class="card-header"><h5 class="card-title mb-0">Billing</h5></div>
                          <div class="card-body">

                              <div class="mw-form-row">
                                  <label class="mw-form-label" for="billing_cycle">Billing Cycle</label>
                                  <select id="billing_cycle" name="billing_cycle" class="form-control">
                                      <?php foreach (['monthly' => 'Monthly', 'per_visit' => 'Per Visit', 'seasonal' => 'Seasonal', 'annual' => 'Annual', 'custom' => 'Custom'] as $bcVal => $bcLabel): ?>
                                      <option value="<?php echo $bcVal; ?>"<?php echo $bcVal === $defaultBillingCycle ? ' selected' : ''; ?>><?php echo $bcLabel; ?></option>
                                      <?php endforeach; ?>
                                  </select>
                              </div>

                              <div class="mw-form-row">
                                  <label class="mw-form-label" for="billing_amount">Contract Value</label>
                                  <div class="input-group">
                                      <div class="input-group-prepend">
                                          <span class="input-group-text">$</span>
                                      </div>
                                      <input type="number" id="billing_amount" name="billing_amount"
                                             class="form-control" min="0" step="0.01"
                                             value="<?php echo htmlspecialchars($defaultBillingAmt); ?>"
                                             placeholder="0.00">
                                  </div>
                                  <small class="form-text text-muted">What the client pays per billing cycle.</small>
                              </div>

                              <div class="mw-form-row">
                                  <label class="mw-form-label">Invoice Timing</label>
                                  <div class="mw-invoice-timing-selector mw-invoice-timing-compact">
                                      <?php
                                      $timingOptions = [
                                          'after_visit'  => ['label' => 'After Each Visit',  'desc' => 'Invoice per completed visit', 'icon' => 'check-circle'],
                                          'end_of_month' => ['label' => 'End of Month',       'desc' => 'Group visits, invoice monthly', 'icon' => 'calendar'],
                                          'upfront'      => ['label' => 'Upfront / Prepay',   'desc' => 'Invoice before service begins', 'icon' => 'credit-card'],
                                      ];
                                      foreach ($timingOptions as $val => $opt): ?>
                                      <label class="mw-timing-option <?php echo $val === 'after_visit' ? 'mw-timing-active' : ''; ?>">
                                          <input type="radio" name="invoice_timing" value="<?php echo $val; ?>"
                                                 <?php echo $val === 'after_visit' ? 'checked' : ''; ?>
                                                 onchange="document.querySelectorAll('[name=invoice_timing]').forEach(function(el){el.closest('.mw-timing-option').classList.remove('mw-timing-active')});this.closest('.mw-timing-option').classList.add('mw-timing-active')">
                                          <span class="mw-timing-icon"><i data-feather="<?php echo $opt['icon']; ?>"></i></span>
                                          <span class="mw-timing-text">
                                              <strong><?php echo $opt['label']; ?></strong>
                                              <small><?php echo $opt['desc']; ?></small>
                                          </span>
                                      </label>
                                      <?php endforeach; ?>
                                  </div>
                              </div>

                          </div>
                      </div>

                      <div id="submitCard" style="<?php echo (!$quote && !$defaultPropertyId) ? 'display:none;' : ''; ?>">
                          <div class="d-grid">
                              <button type="submit" class="btn btn-primary btn-block">
                                  <i data-feather="pen-tool" style="width:14px;height:14px;"></i>
                                  Create Contract<?php echo $quoteId ? ' &amp; Add Plans' : ''; ?>
                              </button>
                          </div>
                          <p class="text-muted text-center small mt-2">
                              <?php if ($quoteId): ?>
                                  You'll be taken to the plan builder next.
                              <?php else: ?>
                                  You can add service plans after creating the contract.
                              <?php endif; ?>
                          </p>
                      </div>
                  </div>

              </div><!-- /row -->
          </form>
          <?php endif; ?>

<?php if ($quote && $otherQuotes): ?>
<script>
(function () {
    var table = document.getElementById('bundleTable');
    if (!table) return;
    var rows      = Array.prototype.slice.call(table.querySelectorAll('.bundle-row'));
    var totalEl   = document.getElementById('bundleTotal');
    var totalLbl  = document.getElementById('bundleTotalLabel');
    var amtHead   = document.getElementById('bundleAmtHead');
    var hintEl    = document.getElementById('bundleHint');
    var cycleEl   = document.getElementById('billing_cycle');
    var startEl   = document.getElementById('start_date');
    var endEl     = document.getElementById('end_date');
    var billingEl = document.getElementById('billing_amount');

    // Same rule as ContractBundleService::termMonths (start to end inclusive, nearest month, at least 1).
    function termMonths() {
        if (!startEl.value || !endEl.value) return 0;
        var s = new Date(startEl.value + 'T00:00:00Z'), e = new Date(endEl.value + 'T00:00:00Z');
        if (isNaN(s) || isNaN(e) || e < s) return 0;
        return Math.max(1, Math.round(((e - s) / 86400000 + 1) / 30.4375));
    }
    function money(n) { return '$' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function ticked(row) { return row.dataset.primary === '1' || row.querySelector('.bundle-tick').checked; }
    function anyExtra() { return rows.some(function (r) { return r.dataset.primary !== '1' && ticked(r); }); }

    function refresh(recalcAll) {
        var monthly = cycleEl.value === 'monthly';
        var months  = termMonths();
        var extra   = anyExtra();
        amtHead.textContent  = monthly ? 'Per month' : 'Per ' + cycleEl.options[cycleEl.selectedIndex].text.toLowerCase();
        totalLbl.textContent = 'Contract total ' + (monthly ? 'per month' : 'per billing cycle') + ' (before GST)';
        var total = 0, missing = false;
        rows.forEach(function (row) {
            var input = row.querySelector('.bundle-amt');
            var on = ticked(row) && extra;
            input.disabled = !on;
            if (!on) { input.value = ''; delete input.dataset.touched; return; }
            if (recalcAll || !input.dataset.touched) {
                var sub = parseFloat(row.dataset.subtotal) || 0;
                if (!monthly)        input.value = sub.toFixed(2);
                else if (months > 0) input.value = (Math.round(sub / months * 100) / 100).toFixed(2);
                else if (!input.dataset.touched) input.value = '';
            }
            var v = parseFloat(input.value);
            if (isNaN(v)) missing = true; else total += v;
        });
        if (extra) {
            totalEl.textContent = missing ? '—' : money(total);
            billingEl.readOnly = true;
            if (!missing) billingEl.value = total.toFixed(2);
            hintEl.textContent = (monthly && months === 0)
                ? 'Set an end date and each property’s monthly amount is worked out from its quote. You can also type the amounts in.'
                : (monthly ? 'Each quote total ÷ ' + months + ' months. Change any amount to override it. The contract bills this total each month, with a line per property.'
                           : 'Each quote total is that property’s amount for the billing cycle. Change any amount to override it.');
        } else {
            totalEl.textContent = '—';
            billingEl.readOnly = false;
            hintEl.textContent = 'Tick another property to put it on this contract. With none ticked this is an ordinary contract for one property.';
        }
    }

    rows.forEach(function (row) {
        var tick = row.querySelector('.bundle-tick');
        if (tick) tick.addEventListener('change', function () { refresh(false); });
        row.querySelector('.bundle-amt').addEventListener('input', function (e) { e.target.dataset.touched = '1'; refresh(false); });
    });
    [cycleEl, startEl, endEl].forEach(function (el) {
        ['change', 'input'].forEach(function (ev) { el.addEventListener(ev, function () { refresh(false); }); });
    });
    // The date pickers may not fire events; settle the amounts against the final dates just before saving.
    var form = document.getElementById('contractForm');
    if (form) form.addEventListener('submit', function () { refresh(false); });
    refresh(false);
})();
</script>
<?php endif; ?>

<?php if (!$quote): ?>
<script>
(function () {
    const contactInput    = document.getElementById('clientSearchInput');
    const searchResults   = document.getElementById('clientSearchResults');
    const hiddenContactId = document.getElementById('hiddenContactId');
    const hiddenPropertyId= document.getElementById('hiddenPropertyId');
    const propertyRow     = document.getElementById('propertyRow');
    const propertyList    = document.getElementById('propertyList');
    const detailsCard     = document.getElementById('detailsCard');
    const billingCard     = document.getElementById('billingCard');
    const submitCard      = document.getElementById('submitCard');
    const selectionSummary= document.getElementById('selectionSummary');
    const selectionText   = document.getElementById('selectionText');
    const clearBtn        = document.getElementById('clearSelectionBtn');
    const cardHeader      = document.querySelector('#clientPropertyCard .card-header h5');

    let searchTimer = null;
    let loadedProperties = [];
    let selectedContactName = <?php echo json_encode($prefilledContactName); ?>;

    // ── Visibility helpers ────────────────────────────────────────────────
    function showDetailsSection() {
        detailsCard.style.display  = '';
        billingCard.style.display  = '';
        submitCard.style.display   = '';
        feather.replace();
    }
    function hideDetailsSection() {
        detailsCard.style.display  = 'none';
        billingCard.style.display  = 'none';
        submitCard.style.display   = 'none';
    }

    function showSelectionSummary(contactName, propertyLabel) {
        selectionText.textContent = contactName + ' — ' + propertyLabel;
        selectionSummary.style.display = '';
        propertyRow.style.display      = 'none';
        contactInput.parentElement.parentElement.style.display = 'none'; // hide contact row
        cardHeader.textContent = 'Client & Property';
        feather.replace();
        showDetailsSection();
    }

    // ── Property card helpers ─────────────────────────────────────────────
    const ICON_MAP_PIN = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>';

    function selectPropertyCard(card) {
        propertyList.querySelectorAll('.mw-property-card').forEach(c => c.classList.remove('selected'));
        card.classList.add('selected');
        const val = parseInt(card.dataset.propertyId, 10);
        hiddenPropertyId.value = val;
        const prop = loadedProperties.find(p => p.id === val);
        const addrEl = card.querySelector('.mw-property-card-addr');
        const propLabel = prop ? (prop.address + ', ' + prop.city) : (addrEl ? addrEl.textContent : 'Property #' + val);
        showSelectionSummary(selectedContactName, propLabel);
    }

    function attachPropertyCardHandlers() {
        propertyList.querySelectorAll('.mw-property-card').forEach(card => {
            card.addEventListener('click', function () { selectPropertyCard(this); });
        });
    }

    function resetWizard() {
        contactInput.value = '';
        hiddenContactId.value  = '';
        hiddenPropertyId.value = '';
        selectedContactName    = '';
        loadedProperties       = [];
        propertyList.innerHTML = '';
        propertyRow.style.display      = 'none';
        selectionSummary.style.display = 'none';
        contactInput.parentElement.parentElement.style.display = ''; // show contact row
        cardHeader.textContent = 'Step 1 — Select Client';
        if (window._hideAddPropertyBtn) window._hideAddPropertyBtn();
        hideDetailsSection();
        contactInput.focus();
    }

    clearBtn.addEventListener('click', resetWizard);

    // ── Contact search ────────────────────────────────────────────────────
    function escHtml(s) {
        const d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    // SVG icons (inline, no feather dependency)
    const ICON_MAIL = `<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><polyline points="22,4 12,13 2,4"/></svg>`;
    const ICON_PHONE = `<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07A19.5 19.5 0 0 1 4.69 10a19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 3.6 1.28h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L7.91 8.92a16 16 0 0 0 6 6l.92-.92a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>`;
    const ICON_HOME = `<svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9,22 9,12 15,12 15,22"/></svg>`;
    const ICON_SEARCH_OFF = `<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="8" y1="11" x2="14" y2="11"/></svg>`;

    function initials(name) {
        return name.trim().split(/\s+/).map(w => w[0]).join('').substring(0, 2).toUpperCase();
    }

    function metaIcon(sublabel) {
        if (!sublabel) return '';
        const isPhone = /^[\d\s\(\)\+\-]+$/.test(sublabel.trim());
        return isPhone ? ICON_PHONE : ICON_MAIL;
    }

    function renderResults(results) {
        if (!results.length) {
            searchResults.innerHTML = `
                <div class="mw-client-no-results">
                    ${ICON_SEARCH_OFF}
                    <span>No contacts found</span>
                </div>`;
        } else {
            searchResults.innerHTML = results.map(r => {
                const propLabel = r.property_count === 1 ? '1 property' : r.property_count + ' properties';
                const propPill  = r.property_count > 0
                    ? `<span class="mw-client-result-prop-pill">${ICON_HOME} ${propLabel}</span>`
                    : '';
                const meta = r.sublabel
                    ? `<span class="mw-client-result-meta">${metaIcon(r.sublabel)} ${escHtml(r.sublabel)}</span>`
                    : '';
                return `
                <div class="mw-client-result" data-id="${r.id}" data-name="${escHtml(r.label)}">
                    <div class="mw-client-result-avatar">${escHtml(initials(r.label))}</div>
                    <div class="mw-client-result-body">
                        <div class="mw-client-result-name">${escHtml(r.label)}</div>
                        ${meta}
                    </div>
                    ${propPill}
                </div>`;
            }).join('');
        }
        searchResults.style.display = 'block';

        // Attach click handlers
        searchResults.querySelectorAll('.mw-client-result[data-id]').forEach(el => {
            el.addEventListener('click', function () {
                selectContact(parseInt(this.dataset.id, 10), this.dataset.name);
            });
        });
    }

    function selectContact(contactId, contactName) {
        hiddenContactId.value  = contactId;
        contactInput.value     = contactName;
        selectedContactName    = contactName;
        searchResults.style.display = 'none';
        hiddenPropertyId.value = '';

        // Load properties
        cardHeader.textContent = 'Step 2 — Select Property';
        propertyRow.style.display = '';
        propertyList.innerHTML = '<div class="mw-property-loading">Loading…</div>';
        document.getElementById('contactHint').textContent = '';

        fetch('../api/client-search.php?action=properties&contact_id=' + contactId)
            .then(r => r.json())
            .then(data => {
                loadedProperties = data.properties || [];
                if (!loadedProperties.length) {
                    propertyList.innerHTML = '<div class="mw-no-properties">No active properties for this contact.</div>';
                } else {
                    propertyList.innerHTML = loadedProperties.map(p => {
                        const typeLabel = (p.property_type || '').replace('_', ' ');
                        return `<div class="mw-property-card" data-property-id="${p.id}">`
                            + ICON_MAP_PIN
                            + `<div class="mw-property-card-info">`
                            + `<span class="mw-property-card-addr">${escHtml(p.address + ', ' + p.city)}</span>`
                            + (typeLabel ? `<span class="mw-property-card-type">${escHtml(typeLabel)}</span>` : '')
                            + `</div></div>`;
                    }).join('');
                    attachPropertyCardHandlers();

                    // Auto-select if only one property
                    if (loadedProperties.length === 1) {
                        selectPropertyCard(propertyList.querySelector('.mw-property-card'));
                    }
                }
                if (window._showAddPropertyBtn) window._showAddPropertyBtn();
            });
    }

    contactInput.addEventListener('input', function () {
        const q = this.value.trim();
        clearTimeout(searchTimer);
        if (hiddenContactId.value) {
            // User is editing after a selection — reset
            hiddenContactId.value = '';
            hiddenPropertyId.value = '';
            propertyRow.style.display = 'none';
            hideDetailsSection();
        }
        if (q.length < 1) {
            searchResults.innerHTML = '';
            searchResults.style.display = 'none';
            return;
        }
        searchTimer = setTimeout(() => {
            fetch('../api/client-search.php?action=search&q=' + encodeURIComponent(q) + '&type=contact')
                .then(r => r.json())
                .then(data => renderResults(data.results || []));
        }, 200);
    });

    contactInput.addEventListener('focus', function () {
        if (searchResults.innerHTML && !hiddenContactId.value) {
            searchResults.style.display = 'block';
        }
    });

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.mw-client-search-wrapper')) {
            searchResults.style.display = 'none';
        }
    });

    // ── If pre-filled (direct link), trigger property load ────────────────
    <?php if ($prefilledContactId && !$directPropertyId): ?>
    // Contact pre-filled but no property yet — just show property step
    (function () {
        cardHeader.textContent = 'Step 2 — Select Property';
        propertyRow.style.display = '';
        // properties already rendered server-side — attach click handlers
        loadedProperties = <?php echo json_encode(array_values($prefilledProperties)); ?>;
        attachPropertyCardHandlers();
        if (loadedProperties.length === 1) {
            selectPropertyCard(propertyList.querySelector('.mw-property-card'));
        }
        if (window._showAddPropertyBtn) window._showAddPropertyBtn();
    })();
    <?php elseif ($prefilledContactId && $directPropertyId): ?>
    // Both pre-filled — show summary immediately
    (function () {
        loadedProperties = <?php echo json_encode(array_values($prefilledProperties)); ?>;
        const prop = loadedProperties.find(p => p.id === <?php echo (int)$directPropertyId; ?>);
        const propLabel = prop ? (prop.address + ', ' + prop.city) : 'Property #<?php echo (int)$directPropertyId; ?>';
        showSelectionSummary(selectedContactName, propLabel);
    })();
    <?php endif; ?>

    // Expose for use by add-property modal script
    window._selectPropertyCard = selectPropertyCard;
})();
</script>
<?php endif; ?>

<!-- Add Property Modal -->
<div class="modal fade" id="addPropertyModal" tabindex="-1" role="dialog" aria-labelledby="addPropertyModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addPropertyModalLabel">Add New Property</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <div id="addPropertyError" class="alert alert-danger d-none mb-3"></div>
                <div class="form-group">
                    <label>Street Address <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="newPropAddress" placeholder="e.g. 123 Main St" autocomplete="off">
                </div>
                <div class="row">
                    <div class="col-sm-8">
                        <div class="form-group">
                            <label>City <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="newPropCity" placeholder="e.g. Vancouver" autocomplete="off">
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="form-group">
                            <label>Province</label>
                            <input type="text" class="form-control" id="newPropProvince" value="BC" maxlength="2" autocomplete="off">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-6">
                        <div class="form-group mb-0">
                            <label>Postal Code</label>
                            <input type="text" class="form-control" id="newPropPostal" placeholder="V1A 1A1" autocomplete="off">
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="form-group mb-0">
                            <label>Property Type</label>
                            <select class="form-control" id="newPropType">
                                <option value="">— select —</option>
                                <option value="residential">Residential</option>
                                <option value="commercial">Commercial</option>
                                <option value="strata">Strata</option>
                                <option value="acreage">Acreage</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="saveNewPropertyBtn">
                    <i data-feather="save" style="width:14px;height:14px;"></i> Save Property
                </button>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    const addPropertyBtnRow = document.getElementById('addPropertyBtnRow');
    const addPropertyBtn    = document.getElementById('addPropertyBtn');
    const saveBtn           = document.getElementById('saveNewPropertyBtn');
    const errEl             = document.getElementById('addPropertyError');

    if (!addPropertyBtn) return; // quote-originated page — no button

    addPropertyBtn.addEventListener('click', function () {
        errEl.classList.add('d-none');
        document.getElementById('newPropAddress').value  = '';
        document.getElementById('newPropCity').value     = '';
        document.getElementById('newPropProvince').value = 'BC';
        document.getElementById('newPropPostal').value   = '';
        document.getElementById('newPropType').value     = '';
        $('#addPropertyModal').modal('show');
        setTimeout(function () { document.getElementById('newPropAddress').focus(); }, 400);
    });

    saveBtn.addEventListener('click', function () {
        const address  = document.getElementById('newPropAddress').value.trim();
        const city     = document.getElementById('newPropCity').value.trim();
        const province = document.getElementById('newPropProvince').value.trim() || 'BC';
        const postal   = document.getElementById('newPropPostal').value.trim();
        const type     = document.getElementById('newPropType').value;
        const csrfToken = document.querySelector('input[name="csrf_token"]').value;
        const contactId = parseInt(document.getElementById('hiddenContactId').value, 10);

        errEl.classList.add('d-none');

        if (!address || !city) {
            errEl.textContent = 'Street address and city are required.';
            errEl.classList.remove('d-none');
            return;
        }

        saveBtn.disabled = true;
        saveBtn.innerHTML = 'Saving…';

        fetch('../api/client-search.php?action=create-property', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ csrf_token: csrfToken, contact_id: contactId, address, city, province, postal_code: postal, property_type: type })
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<i data-feather="save" style="width:14px;height:14px;"></i> Save Property';
            feather.replace();

            if (!data.success) {
                errEl.textContent = data.error || 'Failed to save property.';
                errEl.classList.remove('d-none');
                return;
            }

            // Add the new property card and auto-select it
            const p = data.property;
            const typeLabel = (p.property_type || '').replace('_', ' ');
            const ICON_PIN = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>';
            const pl = document.getElementById('propertyList');
            const card = document.createElement('div');
            card.className = 'mw-property-card';
            card.dataset.propertyId = p.id;
            card.innerHTML = ICON_PIN
                + '<div class="mw-property-card-info">'
                + '<span class="mw-property-card-addr">' + p.address + ', ' + p.city + '</span>'
                + (typeLabel ? '<span class="mw-property-card-type">' + typeLabel + '</span>' : '')
                + '</div>';
            pl.appendChild(card);
            card.addEventListener('click', function () {
                if (window._selectPropertyCard) window._selectPropertyCard(this);
            });
            if (window._selectPropertyCard) window._selectPropertyCard(card);

            $('#addPropertyModal').modal('hide');
        })
        .catch(function () {
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<i data-feather="save" style="width:14px;height:14px;"></i> Save Property';
            feather.replace();
            errEl.textContent = 'Network error. Please try again.';
            errEl.classList.remove('d-none');
        });
    });

    // Expose show-button function so the main wizard JS can call it
    window._showAddPropertyBtn = function () {
        addPropertyBtnRow.style.display = '';
        feather.replace();
    };
    window._hideAddPropertyBtn = function () {
        addPropertyBtnRow.style.display = 'none';
    };
})();
</script>

<script>
// Mirror the server-side seasonal guard in the UI. The server still enforces
// it — this only stops the end date and renewal fields looking editable when
// the chosen terms are going to overrule them anyway.
(function () {
    var sel  = document.getElementById('terms_template_id');
    var hint = document.getElementById('termsHint');
    if (!sel || !hint) return;
    var base = hint.textContent;
    sel.addEventListener('change', function () {
        var opt = sel.options[sel.selectedIndex];
        if (opt && opt.getAttribute('data-norenew') === '1') {
            var end = opt.getAttribute('data-season') || '';
            hint.textContent = base + ' This is a seasonal agreement: auto-renew is switched off'
                + (end ? ' and it ends on ' + end + ' of the season it starts in' : '') + '.';
        } else {
            hint.textContent = base;
        }
    });
})();
</script>

<?php include dirname(__DIR__) . '/includes/appstack_footer.php'; ?>
