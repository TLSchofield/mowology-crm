<?php
/**
 * Contract View
 * Shows contract details, billing terms, and all child plans.
 */
require_once dirname(__DIR__) . '/../loginAuth/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';

requireLogin();
$user = getCurrentUser();
requirePermission('jobs.view');

$db = getDB();

$contractId = intval($_GET['id'] ?? 0);
if (!$contractId) {
    header('Location: ../contracts_appstack.php');
    exit;
}

$contract = getContractById($contractId);
if (!$contract) {
    $_SESSION['alert'] = ['type' => 'error', 'message' => 'Contract not found.'];
    header('Location: ../contracts_appstack.php');
    exit;
}

// ── POST: status changes ─────────────────────────────────────────────────
$message     = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $action = $_POST['action'] ?? '';

    // Changing a contract is office work: jobs.edit (managers hold it, crew hold jobs.view).
    // Price, billing cycle, payer and PM-billing changes also need billing.edit (Fable review 2026-10-12).
    if (in_array($action, ['pause_contract', 'resume_contract', 'cancel_contract', 'update_contract'], true)
        && !userHasPermission('jobs.edit')) {
        $message     = 'You do not have permission to change contracts.';
        $messageType = 'error';
        $action      = '';
    }

    if (($action === 'pause_contract' && $contract['status'] === 'active') || ($action === 'resume_contract' && $contract['status'] === 'paused')) {
        $pause = $action === 'pause_contract';
        $db->prepare("UPDATE contracts SET status = ?, updated_at = NOW() WHERE id = ?")
           ->execute([$pause ? 'paused' : 'active', $contractId]);
        if (!$pause && function_exists('pipelineStageEvent')) pipelineStageEvent('contract', (int)$contractId);
        // A snow contract's daily route pauses and resumes with it.
        require_once APP_ROOT . '/Modules/Contracts/Services/SnowContractService.php';
        require_once CRM_INCLUDES . '/plan-functions.php';
        $routes = (new SnowContractService($db))->pauseRoutesForContract((int)$contractId, (int)$user['id'], $pause);
        $message     = ($pause ? 'Contract paused.' : 'Contract resumed.')
                     . ($routes === null ? ' Its route could not be ' . ($pause ? 'paused' : 'resumed') . ' — check the schedule.'
                       : ($routes > 0 ? ' Its daily route ' . ($pause ? 'is paused too.' : 'is back on the schedule.') : ''));
        $messageType = $routes === null ? 'warning' : 'success';
        $contract    = getContractById($contractId);
    }

    if ($action === 'cancel_contract') {
        $db->prepare("UPDATE contracts SET status = 'cancelled', updated_at = NOW() WHERE id = ?")
           ->execute([$contractId]);
        // A snow contract's daily route comes off the schedule with it.
        require_once APP_ROOT . '/Modules/Contracts/Services/SnowContractService.php';
        require_once CRM_INCLUDES . '/plan-functions.php';
        $stopped = (new SnowContractService($db))->stopRoutesForContract((int)$contractId);
        $message     = $stopped === null ? 'Contract cancelled, but its route could not be stopped — check the schedule.' : 'Contract cancelled.';
        $messageType = $stopped === null ? 'warning' : 'success';
        $contract    = getContractById($contractId);
    }

    if ($action === 'update_contract') {
        $canBilling = userHasPermission('billing.edit');
        $data = [
            'title'                => trim($_POST['title'] ?? ''),
            'billing_cycle'        => $_POST['billing_cycle'] ?? 'monthly',
            'billing_amount'       => $_POST['billing_amount'] ?? '',
            'start_date'           => $_POST['start_date'] ?? '',
            'end_date'             => $_POST['end_date'] ?? '',
            'renewal_date'         => $_POST['renewal_date'] ?? '',
            'auto_renew'           => !empty($_POST['auto_renew']) ? 1 : 0,
            'renewal_increase_pct' => $_POST['renewal_increase_pct'] ?? '0',
            'notes'                => trim($_POST['notes'] ?? ''),
            'contact_id'           => !empty($_POST['contact_id']) ? (int)$_POST['contact_id'] : null,
        ];
        if (!$canBilling) {
            // Without billing.edit the money and payer fields stay as they are.
            $data['billing_cycle']        = $contract['billing_cycle'];
            $data['billing_amount']       = $contract['billing_amount'] === null ? '' : (string)$contract['billing_amount'];
            $data['renewal_increase_pct'] = (string)($contract['renewal_increase_pct'] ?? '0');
            $data['contact_id']           = null; // updateContract leaves contact_id alone when null
        }
        $result = updateContract($contractId, $data, (int)$user['id']);

        // PM-billing write-through: set the property's billing entity, management
        // company, and property-manager person from this one screen, and derive
        // the canonical client_id. One place to configure PM-managed billing.
        $propId = (int)($contract['property_id'] ?? 0);
        if ($result['success'] && $propId && $canBilling) {
            try {
                $pcols = [];
                foreach ($db->query("SHOW COLUMNS FROM properties")->fetchAll(PDO::FETCH_COLUMN) as $c) { $pcols[$c] = true; }
                $beName    = trim($_POST['billing_entity_name'] ?? '');
                $pmCompany = !empty($_POST['property_manager_id']) ? (int)$_POST['property_manager_id'] : null;
                $pmPerson  = !empty($_POST['site_contact_id'])     ? (int)$_POST['site_contact_id']     : null;
                $pset = []; $ppar = [];
                if (array_key_exists('site_contact_id', $pcols))     { $pset[] = 'site_contact_id = ?';     $ppar[] = $pmPerson; }
                if (array_key_exists('billing_entity_name', $pcols)) { $pset[] = 'billing_entity_name = ?'; $ppar[] = ($beName !== '' ? $beName : null); }
                if (array_key_exists('property_manager_id', $pcols)) { $pset[] = 'property_manager_id = ?'; $ppar[] = $pmCompany; }
                // Canonical account link, derived from the management company.
                if (array_key_exists('client_id', $pcols) && $pmCompany) {
                    $cs = $db->prepare("SELECT id FROM clients WHERE legacy_company_id = ? ORDER BY id LIMIT 1");
                    $cs->execute([$pmCompany]);
                    $cid = (int)$cs->fetchColumn();
                    if ($cid) { $pset[] = 'client_id = ?'; $ppar[] = $cid; }
                }
                if ($pset) { $ppar[] = $propId; $db->prepare("UPDATE properties SET " . implode(', ', $pset) . " WHERE id = ?")->execute($ppar); }
            } catch (Throwable $e) { /* non-critical — contract still saved */ }
        }

        if ($result['success']) {
            $contract    = getContractById($contractId);
            $plans       = getContractPlans($contractId);
            $message     = 'Contract updated successfully.';
            $messageType = 'success';
        } else {
            $message     = implode(' ', $result['errors']);
            $messageType = 'error';
        }
    }

    if ($action === 'add_client_credit') {
        if (!userHasPermission('billing.edit')) {
            $message     = 'You do not have permission to record payments.';
            $messageType = 'error';
        } else {
            $creditClientId = (int)($contract['client_id'] ?? 0);
            $depositAmount  = floatval($_POST['credit_amount'] ?? 0);
            $depositNote    = trim($_POST['credit_note'] ?? '');

            if (!$creditClientId) {
                $message     = 'This contract has no linked client account yet — cannot record a prepayment.';
                $messageType = 'error';
            } elseif ($depositAmount <= 0) {
                $message     = 'Enter an amount greater than zero.';
                $messageType = 'error';
            } else {
                require_once APP_ROOT . '/Modules/Accounting/Services/ClientCreditService.php';
                try {
                    $creditSvc = new ClientCreditService($db);
                    $creditSvc->addDeposit(
                        $creditClientId,
                        $depositAmount,
                        $depositNote !== '' ? $depositNote : 'Prepayment recorded from contract',
                        (int)$user['id']
                    );
                    logActivityExtended((int)$user['id'], 'Client credit recorded', formatCurrency($depositAmount) . ' — ' . ($depositNote ?: 'Prepayment'));
                    $message     = 'Recorded ' . formatCurrency($depositAmount) . ' as prepaid credit.';
                    $messageType = 'success';
                } catch (Throwable $e) {
                    error_log('add_client_credit error: ' . $e->getMessage());
                    $message     = 'Could not record the credit. Please try again.';
                    $messageType = 'error';
                }
            }
        }
    }
}

// Flash message from redirect
if (isset($_GET['created']))   { $message = 'Contract created successfully!'; $messageType = 'success'; }
if (isset($_GET['plan_added'])) { $message = 'Plan added to contract.'; $messageType = 'success'; }
if (isset($_GET['from']) && $_GET['from'] === 'quote') { $message = 'Contract already exists for this quote.'; $messageType = 'info'; }

$plans = getContractPlans($contractId);

// ── Billing stats (invoices linked directly via contract_id OR via plan_id → job_plans.contract_id) ─────────
$billingStmt = $db->prepare("
    SELECT
        COALESCE(SUM(i.total), 0)                                                      AS total_billed,
        COALESCE(SUM(i.total - i.balance_due), 0)                                      AS total_collected,
        COALESCE(SUM(i.balance_due), 0)                                                AS total_outstanding,
        COUNT(*)                                                                        AS invoice_count,
        SUM(CASE WHEN i.status NOT IN ('paid','cancelled') THEN 1 ELSE 0 END)          AS open_count
    FROM invoices i
    LEFT JOIN job_plans jp ON i.plan_id = jp.id
    WHERE (i.contract_id = ? OR jp.contract_id = ?)
    AND i.status != 'cancelled'
");
$billingStmt->execute([$contractId, $contractId]);
$billing = $billingStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'total_billed' => 0, 'total_collected' => 0, 'total_outstanding' => 0,
    'invoice_count' => 0, 'open_count' => 0,
];

// ── Client prepaid credit balance (client-scoped — not tied to this contract alone) ──
$clientCreditBalance = null;
if (!empty($contract['client_id'])) {
    require_once APP_ROOT . '/Modules/Accounting/Services/ClientCreditService.php';
    $clientCreditBalance = (new ClientCreditService($db))->getBalance((int)$contract['client_id']);
}

$recentInvStmt = $db->prepare("
    SELECT i.id, i.invoice_number, i.issue_date, i.total, i.status
    FROM invoices i
    LEFT JOIN job_plans jp ON i.plan_id = jp.id
    WHERE (i.contract_id = ? OR jp.contract_id = ?)
    AND i.status != 'cancelled'
    ORDER BY i.issue_date DESC
    LIMIT 5
");
$recentInvStmt->execute([$contractId, $contractId]);
$recentInvoices = $recentInvStmt->fetchAll(PDO::FETCH_ASSOC);

// ── Next service date across all plans ───────────────────────────────────
$nextService = null;
foreach ($plans as $plan) {
    if (!empty($plan['next_visit_date'])) {
        if ($nextService === null || $plan['next_visit_date'] < $nextService) {
            $nextService = $plan['next_visit_date'];
        }
    }
}

// Reconciliation: plans store per-visit pricing, the contract bills on a cycle
// (monthly / annual / etc.). Normalise each plan's per-visit estimated_amount
// to the contract's billing cycle so the comparison is apples-to-apples.
//
// One-time plans contribute their full estimated_amount once (the contract
// reconcile is informational for those — they don't recur).
$DAYS_PER_MONTH = 30.4375;
$DAYS_PER_YEAR  = 365.25;

$cycleDays = [
    'monthly'   => $DAYS_PER_MONTH,
    'per_visit' => 0, // handled separately
    'seasonal'  => $DAYS_PER_MONTH * 6, // ~ 6 month season
    'annual'    => $DAYS_PER_YEAR,
    'custom'    => $DAYS_PER_MONTH, // assume monthly for custom
];

$contractCycle = $contract['billing_cycle'] ?? 'monthly';
$cycleDayCount = $cycleDays[$contractCycle] ?? $DAYS_PER_MONTH;

$visitsPerCycle = function(array $p) use ($cycleDayCount): float {
    if (empty($p['is_recurring'])) {
        // One-time plan — counts once at full value
        return 1.0;
    }
    $interval = max(1, (int)($p['recurrence_interval'] ?? 1));
    $unit     = $p['recurrence_interval_unit'] ?? 'weeks';
    switch ($unit) {
        case 'days':   $intervalDays = $interval;           break;
        case 'weeks':  $intervalDays = $interval * 7;       break;
        case 'months': $intervalDays = $interval * 30.4375; break;
        case 'years':  $intervalDays = $interval * 365.25;  break;
        default:       $intervalDays = $interval * 7;
    }
    return $intervalDays > 0 ? ($cycleDayCount / $intervalDays) : 0.0;
};

$plansAllocated = 0.0;
foreach ($plans as $p) {
    $perVisit = (float)($p['estimated_amount'] ?? 0);
    $plansAllocated += $perVisit * $visitsPerCycle($p);
}

$contractBilling = (float)($contract['billing_amount'] ?? 0);
$reconcileDiff   = $contractBilling - $plansAllocated;

$billingCycleLabels = [
    'monthly'   => 'Monthly',
    'per_visit' => 'Per Visit',
    'seasonal'  => 'Seasonal',
    'annual'    => 'Annual',
    'custom'    => 'Custom',
];

// ── PM-billing config for the Edit Contract modal (set it from one screen) ──
$propBilling   = ['billing_entity_name' => '', 'property_manager_id' => 0, 'site_contact_id' => 0];
$pmCompanies   = [];
$pmContacts    = [];
if (!empty($contract['property_id'])) {
    try {
        $pb = $db->prepare("SELECT billing_entity_name, property_manager_id, site_contact_id FROM properties WHERE id = ?");
        $pb->execute([(int)$contract['property_id']]);
        if ($row = $pb->fetch(PDO::FETCH_ASSOC)) { $propBilling = array_merge($propBilling, $row); }
    } catch (Throwable $e) { /* columns may be absent on this build */ }
    try {
        $pmCompanies = $db->query("SELECT id, company_name FROM companies WHERE account_status = 'active' ORDER BY company_name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $pmCompanies = []; }
    try {
        $pmContacts = $db->query("SELECT id, first_name, last_name, email FROM contacts WHERE COALESCE(is_active,1)=1 ORDER BY last_name, first_name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $pmContacts = []; }
}

// ── Property border check ─────────────────────────────────────────────────
$hasPropCoords = !empty($contract['latitude']) && !empty($contract['longitude']);
$hasBorder     = false;
if ($contract['property_id'] && $hasPropCoords) {
    $bStmt = $db->prepare("
        SELECT id FROM job_geofences
        WHERE property_id = ? AND zone_type = 'arrival_border'
        LIMIT 1
    ");
    $bStmt->execute([$contract['property_id']]);
    $hasBorder = (bool)$bStmt->fetchColumn();
}
$firstPlanId = !empty($plans) ? (int)$plans[0]['id'] : 0;

$csrfToken  = generateCSRFToken();
$pageTitle  = $contract['contract_number'] . ' — Contract';
$activePage = 'contracts';

// Load Leaflet if we'll show the border draw modal
if ($hasPropCoords && !$hasBorder) {
    $extraHead  = '<link rel="stylesheet" href="/crm/js/leaflet/leaflet.min.css">';
    $extraHead .= '<script src="/crm/js/leaflet/leaflet.min.js"></script>';
}
?>
<?php include dirname(__DIR__) . '/includes/appstack_head.php'; ?>

          <a href="../contracts_appstack.php" class="mw-back-link">&larr; All Contracts</a>

          <?php if ($message): ?>
              <div class="alert alert-<?php echo $messageType === 'error' ? 'danger' : ($messageType === 'info' ? 'info' : ($messageType === 'warning' ? 'warning' : 'success')); ?> mb-3">
                  <?php echo htmlspecialchars($message); ?>
              </div>
          <?php endif; ?>

          <?php if ($hasPropCoords && !$hasBorder): ?>
          <!-- ── Property Border Prompt ──────────────────────────────────────── -->
          <div class="mw-border-prompt mb-4">
              <div class="mw-border-prompt-icon">
                  <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24"
                       fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <polygon points="7.86 2 16.14 2 22 7.86 22 16.14 16.14 22 7.86 22 2 16.14 2 7.86 7.86 2"/>
                      <line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
                  </svg>
              </div>
              <div class="mw-border-prompt-body">
                  <div class="mw-border-prompt-title">No property border drawn</div>
                  <div class="mw-border-prompt-text">
                      Crew cannot auto clock-in without a property boundary. Draw it once — it activates GPS tracking for every plan at this property.
                  </div>
              </div>
              <button type="button" class="mw-border-prompt-btn" data-toggle="modal" data-target="#ctrBorderModal">
                  Draw Border Now
              </button>
          </div>
          <?php elseif ($hasPropCoords && $hasBorder): ?>
          <div class="mw-border-ok mb-3">
              <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24"
                   fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                  <polyline points="20 6 9 17 4 12"/>
              </svg>
              Property border drawn — crew auto clock-in is active
              <?php if ($firstPlanId): ?>
                  <a href="../jobs/view.php?id=<?php echo $firstPlanId; ?>" class="mw-border-ok-link">Manage zones →</a>
              <?php endif; ?>
          </div>
          <?php endif; ?>

          <!-- ── Header ─────────────────────────────────────────────────────── -->
          <div class="mw-page-header">
              <div>
                  <h1 class="h3 mb-0"><?php echo htmlspecialchars($contract['contract_number']); ?></h1>
                  <div class="mt-2">
                      <?php echo getStatusBadge($contract['status'], 'contract'); ?>
                      <span class="ml-2 text-muted">
                          <?php echo htmlspecialchars(trim($contract['first_name'] . ' ' . $contract['last_name'])); ?>
                          &mdash;
                          <?php echo htmlspecialchars($contract['property_address'] . ', ' . $contract['property_city']); ?>
                      </span>
                  </div>
              </div>
              <div class="mw-header-actions">
                  <?php
                  $addPlanUrl = $contract['quote_id']
                      ? '../jobs/create-from-quote.php?quote_id=' . (int)$contract['quote_id'] . '&contract_id=' . $contractId
                      : '../jobs/create.php?contract_id=' . $contractId . '&property_id=' . (int)$contract['property_id'] . '&contact_id=' . (int)$contract['contact_id'];
                  ?>
                  <a href="pdf.php?id=<?php echo $contractId; ?>&amp;inline=1" target="_blank" rel="noopener"
                     class="btn btn-outline-secondary" title="Open the contract as a PDF to print or email">
                      <i data-feather="printer" style="width:14px;height:14px;"></i> PDF
                  </a>
                  <a href="<?php echo $addPlanUrl; ?>" class="btn btn-primary">
                      <i data-feather="plus" style="width:14px;height:14px;"></i> Add Plan
                  </a>
                  <?php if (in_array($contract['status'], ['active', 'paused'])): ?>
                      <button type="button" class="btn btn-outline-secondary"
                              data-toggle="modal" data-target="#editContractModal">
                          <i data-feather="edit-2" style="width:14px;height:14px;"></i> Edit Contract
                      </button>
                  <?php endif; ?>
                  <?php if ($contract['status'] === 'active'): ?>
                      <form method="POST" class="d-inline">
                          <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                          <button type="submit" name="action" value="pause_contract" class="btn btn-warning">Pause</button>
                      </form>
                  <?php elseif ($contract['status'] === 'paused'): ?>
                      <form method="POST" class="d-inline">
                          <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                          <button type="submit" name="action" value="resume_contract" class="btn btn-success">Resume</button>
                      </form>
                  <?php endif; ?>
                  <?php if (in_array($contract['status'], ['active', 'paused'])): ?>
                      <form method="POST" class="d-inline"
                            onsubmit="return confirm('Cancel this contract? Plans will remain but billing stops.')">
                          <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                          <button type="submit" name="action" value="cancel_contract" class="btn btn-outline-danger">Cancel Contract</button>
                      </form>
                  <?php endif; ?>
              </div>
          </div>

          <!-- ── Summary Row ─────────────────────────────────────────────────── -->
          <div class="row mb-4">
              <div class="col-6 col-md-4 col-lg-2">
                  <div class="card">
                      <div class="card-body">
                          <div class="mw-stat-label">Plans</div>
                          <div class="mw-stat-value" style="color: var(--mw-green);">
                              <?php echo count($plans); ?>
                          </div>
                      </div>
                  </div>
              </div>
              <div class="col-6 col-md-4 col-lg-2">
                  <div class="card">
                      <div class="card-body">
                          <div class="mw-stat-label">Billing Rate</div>
                          <div class="mw-stat-value">
                              <?php if ($contract['billing_amount']): ?>
                                  $<?php echo number_format((float)$contract['billing_amount'], 2); ?>
                                  <small class="text-muted d-block" style="font-size:.75rem;">
                                      <?php echo $billingCycleLabels[$contract['billing_cycle']] ?? $contract['billing_cycle']; ?>
                                  </small>
                              <?php else: ?>
                                  <span class="text-muted">—</span>
                              <?php endif; ?>
                          </div>
                      </div>
                  </div>
              </div>
              <div class="col-6 col-md-4 col-lg-2">
                  <div class="card">
                      <div class="card-body">
                          <div class="mw-stat-label">Total Billed</div>
                          <div class="mw-stat-value">
                              <?php if ((float)$billing['total_billed'] > 0): ?>
                                  $<?php echo number_format((float)$billing['total_billed'], 0); ?>
                              <?php else: ?>
                                  <span class="text-muted">—</span>
                              <?php endif; ?>
                          </div>
                      </div>
                  </div>
              </div>
              <div class="col-6 col-md-4 col-lg-2">
                  <div class="card">
                      <div class="card-body">
                          <div class="mw-stat-label">Collected</div>
                          <div class="mw-stat-value" style="color: var(--mw-green);">
                              <?php if ((float)$billing['total_collected'] > 0): ?>
                                  $<?php echo number_format((float)$billing['total_collected'], 0); ?>
                              <?php else: ?>
                                  <span class="text-muted">—</span>
                              <?php endif; ?>
                          </div>
                      </div>
                  </div>
              </div>
              <div class="col-6 col-md-4 col-lg-2">
                  <div class="card">
                      <div class="card-body">
                          <div class="mw-stat-label">Outstanding</div>
                          <div class="mw-stat-value" <?php if ((float)$billing['total_outstanding'] > 0) echo 'style="color: var(--mw-orange);"'; ?>>
                              <?php if ((float)$billing['total_outstanding'] > 0): ?>
                                  $<?php echo number_format((float)$billing['total_outstanding'], 0); ?>
                              <?php else: ?>
                                  <span class="text-muted">—</span>
                              <?php endif; ?>
                          </div>
                      </div>
                  </div>
              </div>
              <div class="col-6 col-md-4 col-lg-2">
                  <div class="card">
                      <div class="card-body">
                          <div class="mw-stat-label">Next Service</div>
                          <div class="mw-stat-value">
                              <?php if ($nextService): ?>
                                  <?php echo date('M j', strtotime($nextService)); ?>
                              <?php else: ?>
                                  <span class="text-muted">—</span>
                              <?php endif; ?>
                          </div>
                      </div>
                  </div>
              </div>
          </div>

          <?php
          // One contract over several properties (contract_quotes): each property's share of the monthly amount.
          require_once APP_ROOT . '/Modules/Contracts/Services/ContractBundleService.php';
          $bundleRows = (new ContractBundleService($db))->rowsForContract((int)$contract['id']);
          if (count($bundleRows) > 1):
              $plansByQuote = [];
              foreach ($plans as $bp) { $plansByQuote[(int)($bp['quote_id'] ?? 0)] = ($plansByQuote[(int)($bp['quote_id'] ?? 0)] ?? 0) + 1; }
              $bundleSum = 0.0;
          ?>
          <div class="card mb-4" id="contract-properties">
              <div class="card-header">
                  <h5 class="card-title mb-0">
                      <i data-feather="map-pin" style="width:16px;height:16px;vertical-align:-2px;"></i>
                      Properties on this contract
                  </h5>
              </div>
              <div class="card-body p-0">
                  <table class="table table-sm mb-0">
                      <thead>
                          <tr>
                              <th>Property</th>
                              <th>Quote</th>
                              <th class="text-right"><?php echo htmlspecialchars($billingCycleLabels[$contractCycle] ?? 'Monthly'); ?> (before GST)</th>
                              <th></th>
                          </tr>
                      </thead>
                      <tbody>
                          <?php foreach ($bundleRows as $br): $bundleSum += (float)$br['monthly_amount']; ?>
                          <tr>
                              <td><?php echo htmlspecialchars(trim($br['property_address'] . ($br['property_city'] ? ', ' . $br['property_city'] : ''))); ?></td>
                              <td><a href="../quotes/view.php?id=<?php echo (int)$br['quote_id']; ?>"><?php echo htmlspecialchars($br['quote_number']); ?></a></td>
                              <td class="text-right">$<?php echo number_format((float)$br['monthly_amount'], 2); ?></td>
                              <td class="text-right">
                                  <?php if (empty($plansByQuote[(int)$br['quote_id']])): ?>
                                      <a class="btn btn-sm btn-outline-primary" href="../jobs/create-from-quote.php?quote_id=<?php echo (int)$br['quote_id']; ?>&amp;contract_id=<?php echo (int)$contract['id']; ?>">Create plans</a>
                                  <?php else: ?>
                                      <span class="small text-muted"><?php echo (int)$plansByQuote[(int)$br['quote_id']]; ?> plan<?php echo $plansByQuote[(int)$br['quote_id']] === 1 ? '' : 's'; ?></span>
                                  <?php endif; ?>
                              </td>
                          </tr>
                          <?php endforeach; ?>
                      </tbody>
                      <tfoot>
                          <tr>
                              <th colspan="2" class="text-right">Contract total</th>
                              <th class="text-right">$<?php echo number_format($bundleSum, 2); ?></th>
                              <th></th>
                          </tr>
                      </tfoot>
                  </table>
                  <?php if (abs($bundleSum - $contractBilling) >= 0.01): ?>
                      <p class="small text-danger px-3 py-2 mb-0">These amounts add to $<?php echo number_format($bundleSum, 2); ?> but the contract bills $<?php echo number_format($contractBilling, 2); ?>, so the invoice shows one line instead of one per property.</p>
                  <?php else: ?>
                      <p class="small text-muted px-3 py-2 mb-0">Each monthly invoice is one payment with a line for each property.</p>
                  <?php endif; ?>
              </div>
          </div>
          <?php endif; ?>

          <!-- ── Service Plans + Billing Summary ──────────────────────────────── -->
          <div class="row mb-4">
          <div class="col-md-8">
          <div class="card">
              <div class="card-header d-flex align-items-center justify-content-between">
                  <h5 class="card-title mb-0">
                      <i data-feather="briefcase" style="width:16px;height:16px;vertical-align:-2px;"></i>
                      Service Plans
                  </h5>
                  <a href="<?php echo $addPlanUrl; ?>" class="btn btn-sm btn-outline-primary">
                      <i data-feather="plus" style="width:12px;height:12px;"></i> Add Plan
                  </a>
              </div>
              <div class="card-body p-0">
                  <?php if (empty($plans)): ?>
                      <div class="text-center p-4 text-muted">
                          <i data-feather="inbox" style="width:32px;height:32px;opacity:.3;"></i>
                          <p class="mt-2 mb-0">No plans yet.</p>
                                  <a href="<?php echo $addPlanUrl; ?>" class="btn btn-primary mt-3">
                                  <i data-feather="plus" style="width:14px;height:14px;"></i> Create First Plan
                              </a>
                      </div>
                  <?php else: ?>
                      <div class="table-responsive">
                          <table class="table table-hover mb-0">
                              <thead>
                                  <tr>
                                      <th>Plan</th>
                                      <th>Service</th>
                                      <th>Schedule</th>
                                      <th>Visits</th>
                                      <th>Work Zone</th>
                                      <th>Status</th>
                                      <th></th>
                                  </tr>
                              </thead>
                              <tbody>
                                  <?php foreach ($plans as $plan): ?>
                                      <tr>
                                          <td>
                                              <a href="../jobs/view.php?id=<?php echo (int)$plan['id']; ?>" class="font-weight-bold">
                                                  <?php echo htmlspecialchars($plan['plan_number']); ?>
                                              </a>
                                              <?php if ($plan['title']): ?>
                                                  <div class="text-muted small"><?php echo htmlspecialchars($plan['title']); ?></div>
                                              <?php endif; ?>
                                          </td>
                                          <td>
                                              <span class="mw-badge-status" style="background: var(--mw-light); color: var(--mw-dark);">
                                                  <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $plan['service_type']))); ?>
                                              </span>
                                          </td>
                                          <td>
                                              <?php if ($plan['is_recurring']): ?>
                                                  <span class="text-success">
                                                      <?php echo ucfirst($plan['recurrence_pattern'] ?? 'recurring'); ?>
                                                  </span>
                                              <?php else: ?>
                                                  <span class="text-muted">One-time</span>
                                              <?php endif; ?>
                                              <?php if ($plan['next_visit_date']): ?>
                                                  <div class="text-muted small">
                                                      Next: <?php echo date('M j', strtotime($plan['next_visit_date'])); ?>
                                                  </div>
                                              <?php endif; ?>
                                          </td>
                                          <td>
                                              <?php echo (int)$plan['visits_completed']; ?>
                                              <span class="text-muted">/ <?php echo (int)$plan['total_visits']; ?></span>
                                          </td>
                                          <td>
                                              <?php if ($plan['has_work_zone']): ?>
                                                  <span style="color: var(--mw-green);">
                                                      <i data-feather="map-pin" style="width:13px;height:13px;"></i> Set
                                                  </span>
                                              <?php else: ?>
                                                  <span class="text-muted">—</span>
                                              <?php endif; ?>
                                          </td>
                                          <td><?php echo getStatusBadge($plan['status'], 'plan'); ?></td>
                                          <td class="text-right">
                                              <a href="../jobs/view.php?id=<?php echo (int)$plan['id']; ?>"
                                                 class="btn btn-sm btn-outline-secondary">View</a>
                                          </td>
                                      </tr>
                                  <?php endforeach; ?>
                              </tbody>
                          </table>
                      </div>
                  <?php endif; ?>
              </div>
              <?php if ($contractBilling > 0): ?>
              <?php $cycleLabel = $billingCycleLabels[$contractCycle] ?? 'Monthly'; ?>
              <div class="mw-contract-reconcile">
                  <div class="mw-reconcile-item">
                      <span class="mw-reconcile-label">Plans allocated (<?php echo strtolower($cycleLabel); ?>)</span>
                      <span class="mw-reconcile-value">$<?php echo number_format($plansAllocated, 2); ?></span>
                  </div>
                  <div class="mw-reconcile-sep"></div>
                  <div class="mw-reconcile-item">
                      <span class="mw-reconcile-label">Contract <?php echo htmlspecialchars($cycleLabel); ?></span>
                      <span class="mw-reconcile-value">$<?php echo number_format($contractBilling, 2); ?></span>
                  </div>
                  <div class="mw-reconcile-sep"></div>
                  <div class="mw-reconcile-item">
                      <span class="mw-reconcile-label"><?php echo $reconcileDiff >= 0 ? 'Unallocated' : 'Over by'; ?></span>
                      <span class="mw-reconcile-value <?php echo abs($reconcileDiff) < 0.01 ? 'mw-reconcile--balanced' : ($reconcileDiff > 0 ? 'mw-reconcile--under' : 'mw-reconcile--over'); ?>">
                          <?php echo $reconcileDiff >= 0 ? '$' . number_format($reconcileDiff, 2) : '-$' . number_format(abs($reconcileDiff), 2); ?>
                      </span>
                  </div>
              </div>
              <?php endif; ?>
          </div>
          </div><!-- /.col-md-8 -->

          <!-- ── Billing Summary ──────────────────────────────────────────────── -->
          <div class="col-md-4">
              <div class="card">
                  <div class="card-header d-flex align-items-center justify-content-between">
                      <h5 class="card-title mb-0">
                          <i data-feather="dollar-sign" style="width:16px;height:16px;vertical-align:-2px;"></i>
                          Billing Summary
                      </h5>
                      <?php
                      $timingLabels = ['after_visit' => 'After Visit', 'end_of_month' => 'End of Month', 'upfront' => 'Upfront'];
                      $timing = $contract['invoice_timing'] ?? 'after_visit';
                      ?>
                      <div class="d-flex align-items-center" style="gap:8px;">
                          <span class="mw-invoice-timing-badge mw-timing-<?php echo htmlspecialchars($timing); ?>">
                              <?php echo htmlspecialchars($timingLabels[$timing] ?? $timing); ?>
                          </span>
                          <?php if ($contract['status'] === 'active' && !empty($plans) && userHasPermission('billing.edit')): ?>
                          <a href="../invoices/create.php?plan_id=<?php echo (int)$plans[0]['id']; ?>"
                             class="btn btn-sm mw-btn-primary">
                              <i data-feather="file-plus" style="width:12px;height:12px;"></i>
                              Raise Invoice
                          </a>
                          <?php endif; ?>
                      </div>
                  </div>
                  <div class="card-body">
                      <?php
                      $totalBilled       = (float)$billing['total_billed'];
                      $totalCollected    = (float)$billing['total_collected'];
                      $totalOutstanding  = (float)$billing['total_outstanding'];
                      $pctCollected      = $totalBilled > 0 ? round(($totalCollected / $totalBilled) * 100) : 0;
                      ?>
                      <div class="mw-billing-stats">
                          <div class="mw-billing-stat">
                              <div class="mw-billing-stat-label">Total Billed</div>
                              <div class="mw-billing-stat-value">$<?php echo number_format($totalBilled, 2); ?></div>
                          </div>
                          <div class="mw-billing-stat">
                              <div class="mw-billing-stat-label">Collected</div>
                              <div class="mw-billing-stat-value is-green">$<?php echo number_format($totalCollected, 2); ?></div>
                          </div>
                          <div class="mw-billing-stat">
                              <div class="mw-billing-stat-label">Outstanding</div>
                              <div class="mw-billing-stat-value <?php echo $totalOutstanding > 0 ? 'is-orange' : ''; ?>">$<?php echo number_format($totalOutstanding, 2); ?></div>
                          </div>
                      </div>

                      <?php if ($totalBilled > 0): ?>
                          <div class="mw-billing-progress" aria-label="<?php echo $pctCollected; ?>% collected">
                              <div class="mw-billing-progress-fill" style="width: <?php echo (int)$pctCollected; ?>%;"></div>
                          </div>
                      <?php endif; ?>

                      <div class="mw-billing-meta">
                          <span><strong><?php echo $pctCollected; ?>%</strong> collected</span>
                          <span class="mw-billing-meta-sep"></span>
                          <span><strong><?php echo (int)$billing['open_count']; ?></strong> open</span>
                          <span class="mw-billing-meta-sep"></span>
                          <span><strong><?php echo (int)$billing['invoice_count']; ?></strong> total</span>
                      </div>

                      <?php if ($clientCreditBalance !== null): ?>
                          <div class="mw-billing-section-label mt-3">Client Prepaid Credit</div>
                          <div class="mw-billing-stats">
                              <div class="mw-billing-stat">
                                  <div class="mw-billing-stat-label">Available Balance</div>
                                  <div class="mw-billing-stat-value <?php echo $clientCreditBalance > 0 ? 'is-green' : ''; ?>">
                                      $<?php echo number_format($clientCreditBalance, 2); ?>
                                  </div>
                              </div>
                          </div>
                          <?php if (userHasPermission('billing.edit')): ?>
                          <form method="POST" class="form-inline mt-2" style="gap:8px;">
                              <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                              <input type="hidden" name="action" value="add_client_credit">
                              <div class="input-group input-group-sm mr-2" style="width:130px;">
                                  <div class="input-group-prepend"><span class="input-group-text">$</span></div>
                                  <input type="number" step="0.01" min="0.01" name="credit_amount" class="form-control" placeholder="Amount" required>
                              </div>
                              <input type="text" name="credit_note" class="form-control form-control-sm mr-2" style="width:220px;" placeholder="e.g. Cheque #1042, paid 2026-04-15">
                              <button type="submit" class="btn btn-sm btn-outline-primary">Record Prepayment</button>
                          </form>
                          <?php endif; ?>
                      <?php endif; ?>

                      <?php if (!empty($recentInvoices)): ?>
                          <div class="mw-billing-section-label">Recent Invoices</div>
                          <div class="mw-billing-invoice-list">
                              <?php foreach ($recentInvoices as $inv): ?>
                                  <a href="../invoices/view.php?id=<?php echo (int)$inv['id']; ?>" class="mw-billing-invoice-row">
                                      <div class="mw-billing-invoice-left">
                                          <div class="mw-billing-invoice-num"><?php echo htmlspecialchars($inv['invoice_number']); ?></div>
                                          <div class="mw-billing-invoice-date"><?php echo date('M j, Y', strtotime($inv['issue_date'])); ?></div>
                                      </div>
                                      <div class="mw-billing-invoice-right">
                                          <div class="mw-billing-invoice-amount">$<?php echo number_format((float)$inv['total'], 2); ?></div>
                                          <div><?php echo getStatusBadge($inv['status'], 'invoice'); ?></div>
                                      </div>
                                  </a>
                              <?php endforeach; ?>
                          </div>
                          <a href="../invoices/index.php?contract=<?php echo $contractId; ?>" class="mw-billing-view-all">
                              View all invoices <i data-feather="arrow-right" style="width:12px;height:12px;vertical-align:-1px;"></i>
                          </a>
                      <?php else: ?>
                          <div class="mw-billing-empty">
                              <i data-feather="file-text" style="width:24px;height:24px;opacity:.3;"></i>
                              <div>No invoices yet</div>
                          </div>
                          <?php if ($contract['status'] === 'active' && !empty($plans) && userHasPermission('billing.edit')): ?>
                          <a href="../invoices/create.php?plan_id=<?php echo (int)$plans[0]['id']; ?>"
                             class="btn btn-sm mw-btn-primary w-100 mt-2">
                              <i data-feather="file-plus" style="width:12px;height:12px;margin-right:4px;"></i>
                              Raise First Invoice
                          </a>
                          <?php endif; ?>
                      <?php endif; ?>
                  </div>
              </div>
          </div><!-- /.col-md-4 -->
          </div><!-- /.row -->

          <!-- ── Contract Details ─────────────────────────────────────────────── -->
          <div class="row">
              <div class="col-md-6">
                  <div class="card mb-4">
                      <div class="card-header"><h5 class="card-title mb-0">Property &amp; Client</h5></div>
                      <div class="card-body">
<?php
                          // Resolve display name using the Client/Account spine first:
                          // client_display_name + "C/O" managing firm if managed, else the
                          // billing entity, else the contact's personal name.
                          $ctrContactName = trim(($contract['first_name'] ?? '') . ' ' . ($contract['last_name'] ?? ''));
                          $ctrEntity      = trim((string)($contract['billing_entity_name'] ?? ''));
                          $ctrClientName  = '';
                          if ($ctrEntity && !empty($contract['client_display_name'])) {
                              $ctrClientName = $ctrEntity . ' C/O ' . $contract['client_display_name'];
                          } elseif (!empty($contract['client_display_name'])) {
                              $ctrClientName = $contract['client_display_name'];
                              if (!empty($contract['client_manager_name'])) {
                                  $ctrClientName .= ' C/O ' . $contract['client_manager_name'];
                              }
                          } elseif ($ctrEntity) {
                              $ctrClientName = $ctrEntity;
                          }
                          if (!$ctrClientName) $ctrClientName = $ctrContactName;

                          $clientInitials = strtoupper(substr($contract['first_name'] ?? '', 0, 1) . substr($contract['last_name'] ?? '', 0, 1));
                          $fullAddress    = trim(
                              ($contract['property_address'] ?? '') . ', ' .
                              ($contract['property_city'] ?? '') . ', ' .
                              ($contract['property_province'] ?? '') . ' ' .
                              ($contract['property_postal'] ?? '')
                          );
                          $mapsUrl        = 'https://maps.google.com/?q=' . urlencode($fullAddress);
                          $preferredLabels = [
                              'email'  => ['label' => 'Prefers email', 'icon' => 'mail'],
                              'phone'  => ['label' => 'Prefers phone', 'icon' => 'phone'],
                              'sms'    => ['label' => 'Prefers SMS',   'icon' => 'message-circle'],
                              'mobile' => ['label' => 'Prefers SMS',   'icon' => 'message-circle'],
                          ];
                          $preferredKey = strtolower((string)($contract['contact_preferred_method'] ?? ''));
                          $preferred    = $preferredLabels[$preferredKey] ?? null;
                          ?>

                          <!-- Property block -->
                          <div class="mw-info-block">
                              <div class="mw-info-block-header">
                                  <span class="mw-info-block-icon"><i data-feather="map-pin"></i></span>
                                  <span class="mw-info-block-label">Property</span>
                                  <?php if ($contract['property_id']): ?>
                                      <a href="/crm/properties/view.php?id=<?php echo (int)$contract['property_id']; ?>"
                                         class="mw-info-block-link">View →</a>
                                  <?php endif; ?>
                              </div>
                              <div class="mw-info-block-body">
                                  <div class="mw-info-primary"><?php echo htmlspecialchars($contract['property_address']); ?></div>
                                  <div class="mw-info-secondary">
                                      <?php echo htmlspecialchars(trim(
                                          ($contract['property_city'] ?? '') .
                                          ($contract['property_province'] ? ', ' . $contract['property_province'] : '') .
                                          ($contract['property_postal'] ? '  ' . $contract['property_postal'] : '')
                                      )); ?>
                                  </div>
                                  <?php if (!empty($contract['billing_entity_name'])): ?>
                                      <div class="mw-info-tag">
                                          <i data-feather="tag" style="width:11px;height:11px;vertical-align:-1px;"></i>
                                          <?php echo htmlspecialchars($contract['billing_entity_name']); ?>
                                      </div>
                                  <?php endif; ?>
                                  <div class="mw-info-actions">
                                      <a href="<?php echo htmlspecialchars($mapsUrl); ?>" target="_blank" rel="noopener" class="mw-info-action">
                                          <i data-feather="navigation" style="width:12px;height:12px;"></i> Map
                                      </a>
                                  </div>
                              </div>
                          </div>

                          <!-- Client block -->
                          <div class="mw-info-block">
                              <div class="mw-info-block-header">
                                  <span class="mw-info-block-icon"><i data-feather="user"></i></span>
                                  <span class="mw-info-block-label">Client</span>
                                  <?php if (!empty($contract['contact_id']) && $ctrClientName): ?>
                                      <a href="/crm/clients_appstack.php?action=view_contact&id=<?php echo (int)$contract['contact_id']; ?>"
                                         class="mw-info-block-link">View →</a>
                                  <?php endif; ?>
                              </div>
                              <div class="mw-info-block-body">
                                  <div class="mw-client-row">
                                      <div class="mw-client-avatar"><?php echo htmlspecialchars($clientInitials ?: '?'); ?></div>
                                      <div>
                                          <div class="mw-info-primary">
                                              <?php if (!empty($contract['contact_id']) && $ctrClientName): ?>
                                                  <a href="/crm/clients_appstack.php?action=view_contact&id=<?php echo (int)$contract['contact_id']; ?>"><?php echo htmlspecialchars($ctrClientName); ?></a>
                                              <?php else: ?>
                                                  <?php echo htmlspecialchars($ctrClientName ?: '—'); ?>
                                              <?php endif; ?>
                                          </div>
                                          <?php if (!empty($contract['billing_company_name'])): ?>
                                              <div class="mw-info-secondary">
                                                  <i data-feather="briefcase" style="width:11px;height:11px;vertical-align:-1px;"></i>
                                                  <?php echo htmlspecialchars($contract['billing_company_name']); ?>
                                              </div>
                                          <?php endif; ?>
                                      </div>
                                  </div>

                                  <?php if ($preferred): ?>
                                      <div class="mw-info-tag mw-info-tag--preferred">
                                          <i data-feather="<?php echo $preferred['icon']; ?>" style="width:11px;height:11px;vertical-align:-1px;"></i>
                                          <?php echo htmlspecialchars($preferred['label']); ?>
                                      </div>
                                  <?php endif; ?>

                                  <div class="mw-contact-links">
                                      <?php if ($contract['contact_email']): ?>
                                          <a href="mailto:<?php echo htmlspecialchars($contract['contact_email']); ?>" class="mw-contact-link">
                                              <i data-feather="mail" style="width:12px;height:12px;"></i>
                                              <?php echo htmlspecialchars($contract['contact_email']); ?>
                                          </a>
                                      <?php endif; ?>
                                      <?php if (!empty($contract['contact_mobile'])): ?>
                                          <a href="tel:<?php echo htmlspecialchars(preg_replace('/[^\d+]/', '', $contract['contact_mobile'])); ?>" class="mw-contact-link">
                                              <i data-feather="smartphone" style="width:12px;height:12px;"></i>
                                              <?php echo htmlspecialchars($contract['contact_mobile']); ?>
                                              <span class="mw-contact-link-tag">mobile</span>
                                          </a>
                                      <?php endif; ?>
                                      <?php if ($contract['contact_phone'] && $contract['contact_phone'] !== ($contract['contact_mobile'] ?? '')): ?>
                                          <a href="tel:<?php echo htmlspecialchars(preg_replace('/[^\d+]/', '', $contract['contact_phone'])); ?>" class="mw-contact-link">
                                              <i data-feather="phone" style="width:12px;height:12px;"></i>
                                              <?php echo htmlspecialchars($contract['contact_phone']); ?>
                                          </a>
                                      <?php endif; ?>
                                  </div>
                              </div>
                          </div>

                          <?php if ($contract['notes']): ?>
                              <div class="mw-info-block">
                                  <div class="mw-info-block-header">
                                      <span class="mw-info-block-icon"><i data-feather="message-square"></i></span>
                                      <span class="mw-info-block-label">Notes</span>
                                  </div>
                                  <div class="mw-info-block-body">
                                      <div class="mw-info-notes"><?php echo nl2br(htmlspecialchars($contract['notes'])); ?></div>
                                  </div>
                              </div>
                          <?php endif; ?>
                      </div>
                  </div>
              </div>
              <div class="col-md-6">
                  <div class="card mb-4">
                      <div class="card-header"><h5 class="card-title mb-0">Origin &amp; Audit</h5></div>
                      <div class="card-body">
                          <ul class="mw-audit-list">
                              <?php if ($contract['quote_id']): ?>
                                  <li class="mw-audit-row">
                                      <span class="mw-icon-box"><i data-feather="file-text"></i></span>
                                      <div class="mw-audit-meta">
                                          <span class="mw-audit-label">Source Quote</span>
                                          <span class="mw-audit-value">
                                              <a href="../quotes/view.php?id=<?php echo (int)$contract['quote_id']; ?>">
                                                  <?php echo htmlspecialchars($contract['quote_number'] ?? 'View Quote'); ?>
                                              </a>
                                          </span>
                                      </div>
                                  </li>
                              <?php endif; ?>
                              <li class="mw-audit-row">
                                  <span class="mw-icon-box"><i data-feather="user"></i></span>
                                  <div class="mw-audit-meta">
                                      <span class="mw-audit-label">Created By</span>
                                      <span class="mw-audit-value"><?php echo htmlspecialchars($contract['created_by_name'] ?? '—'); ?></span>
                                  </div>
                              </li>
                              <li class="mw-audit-row">
                                  <span class="mw-icon-box"><i data-feather="calendar"></i></span>
                                  <div class="mw-audit-meta">
                                      <span class="mw-audit-label">Created</span>
                                      <span class="mw-audit-value"><?php echo date('M j, Y', strtotime($contract['created_at'])); ?></span>
                                  </div>
                              </li>
                              <li class="mw-audit-row">
                                  <span class="mw-icon-box"><i data-feather="refresh-cw"></i></span>
                                  <div class="mw-audit-meta">
                                      <span class="mw-audit-label">Auto-Renew</span>
                                      <?php if ($contract['auto_renew'] ?? 0): ?>
                                          <span class="mw-audit-value mw-audit-value--on">Enabled<?php if (($contract['renewal_increase_pct'] ?? 0) > 0): ?><span class="mw-audit-value--muted"> &mdash; +<?php echo number_format((float)$contract['renewal_increase_pct'], 1); ?>% on renewal</span><?php endif; ?></span>
                                      <?php else: ?>
                                          <span class="mw-audit-value mw-audit-value--muted">Off</span>
                                      <?php endif; ?>
                                  </div>
                              </li>
                              <?php if (!empty($contract['last_renewed_at'])): ?>
                                  <li class="mw-audit-row">
                                      <span class="mw-icon-box"><i data-feather="clock"></i></span>
                                      <div class="mw-audit-meta">
                                          <span class="mw-audit-label">Last Renewed</span>
                                          <span class="mw-audit-value"><?php echo date('M j, Y', strtotime($contract['last_renewed_at'])); ?></span>
                                      </div>
                                  </li>
                              <?php endif; ?>
                          </ul>
                      </div>
                  </div>
              </div>
          </div>

<!-- ══════════════════════════════════════════════════════
     EDIT CONTRACT MODAL
     ══════════════════════════════════════════════════════ -->
<div class="modal fade" id="editContractModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                <input type="hidden" name="action" value="update_contract">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i data-feather="edit-2" style="width:16px;height:16px;vertical-align:-2px;margin-right:6px;"></i>
                        Edit Contract
                    </h5>
                    <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                </div>
                <div class="modal-body">

                    <!-- Client / Contact -->
                    <div class="form-group">
                        <label class="form-label">Client <small class="text-muted">(reassign contract holder)</small></label>
                        <input type="hidden" name="contact_id" id="editCtrContactId"
                               value="<?php echo (int)($contract['contact_id'] ?? 0); ?>">
                        <div style="position:relative;">
                            <input type="text" id="editCtrContactSearch" class="form-control"
                                   autocomplete="off"
                                   placeholder="Search by name or email…"
                                   value="<?php echo htmlspecialchars(trim(($contract['first_name'] ?? '') . ' ' . ($contract['last_name'] ?? ''))); ?>">
                            <div id="editCtrContactResults" class="mw-client-search-results"
                                 style="display:none;position:absolute;z-index:1060;width:100%;background:#fff;border:1px solid #dee2e6;border-radius:4px;max-height:200px;overflow-y:auto;box-shadow:0 4px 12px rgba(0,0,0,.1);"></div>
                        </div>
                    </div>

                    <!-- Row 1: Title + Billing Cycle -->
                    <div class="row">
                        <div class="col-sm-8">
                            <div class="form-group">
                                <label class="form-label">Contract Title</label>
                                <input type="text" name="title" class="form-control"
                                       value="<?php echo htmlspecialchars($contract['title'] ?? ''); ?>"
                                       placeholder="e.g. Lawn Care – 2026 Season">
                            </div>
                        </div>
                        <div class="col-sm-4">
                            <div class="form-group">
                                <label class="form-label">Billing Cycle</label>
                                <select name="billing_cycle" class="form-control">
                                    <?php
                                    $cycleOpts = ['monthly' => 'Monthly', 'per_visit' => 'Per Visit', 'seasonal' => 'Seasonal', 'annual' => 'Annual', 'custom' => 'Custom'];
                                    foreach ($cycleOpts as $val => $label):
                                    ?>
                                        <option value="<?php echo $val; ?>"<?php echo ($contract['billing_cycle'] ?? 'monthly') === $val ? ' selected' : ''; ?>>
                                            <?php echo $label; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($contract['property_id'])): ?>
                    <!-- PM-managed billing — set it here, writes through to the property -->
                    <div class="form-group" style="background:var(--mw-light,#E8F3F0);border-radius:8px;padding:12px 14px;margin-bottom:1rem;">
                        <div class="mb-2" style="font-weight:600;font-size:.85rem;color:var(--mw-forest,#0D3B2E);">
                            <i data-feather="briefcase" style="width:14px;height:14px;vertical-align:-2px;margin-right:5px;"></i>
                            PM-Managed Billing <span class="text-muted" style="font-weight:400;">(prints “Entity C/O Management Company” on invoices)</span>
                        </div>
                        <div class="row">
                            <div class="col-sm-6">
                                <label class="form-label">Billing Entity <small class="text-muted">(strata / building name)</small></label>
                                <input type="text" name="billing_entity_name" class="form-control"
                                       value="<?php echo htmlspecialchars($propBilling['billing_entity_name'] ?? ''); ?>"
                                       placeholder="e.g. Oakridge Gardens">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">Management Company</label>
                                <select name="property_manager_id" class="form-control mw-searchable" data-placeholder="Search companies…" data-none-label="No management company">
                                    <option value="">— none —</option>
                                    <?php foreach ($pmCompanies as $co):
                                        $sel = (int)($propBilling['property_manager_id'] ?? 0) === (int)$co['id'] ? ' selected' : '';
                                    ?>
                                    <option value="<?php echo (int)$co['id']; ?>"<?php echo $sel; ?>><?php echo htmlspecialchars($co['company_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="row mt-2">
                            <div class="col-sm-6">
                                <label class="form-label">Property Manager <small class="text-muted">(person)</small></label>
                                <select name="site_contact_id" class="form-control mw-searchable" data-placeholder="Search contacts…" data-none-label="No contact">
                                    <option value="">— none —</option>
                                    <?php foreach ($pmContacts as $c):
                                        $cl = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));
                                        if (!empty($c['email'])) $cl .= ' · ' . $c['email'];
                                        $sel = (int)($propBilling['site_contact_id'] ?? 0) === (int)$c['id'] ? ' selected' : '';
                                    ?>
                                    <option value="<?php echo (int)$c['id']; ?>"<?php echo $sel; ?>><?php echo htmlspecialchars($cl); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <small class="text-muted d-block mt-2">Saved to the property — invoices to this building bill the management company’s accounts.</small>
                    </div>
                    <?php endif; ?>

                    <!-- Row 2: Contract Value + Start Date + End Date -->
                    <div class="row">
                        <div class="col-sm-4">
                            <div class="form-group">
                                <label class="form-label">Contract Value</label>
                                <div class="input-group">
                                    <div class="input-group-prepend"><span class="input-group-text">$</span></div>
                                    <input type="number" name="billing_amount" class="form-control"
                                           step="0.01" min="0"
                                           value="<?php echo htmlspecialchars($contract['billing_amount'] ?? ''); ?>"
                                           placeholder="0.00">
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-4">
                            <div class="form-group">
                                <label class="form-label">Start Date <span class="text-danger">*</span></label>
                                <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#start_date" aria-haspopup="true" aria-expanded="false">
                                    <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    <span class="mw-datepicker-date" data-mw-dp-label></span>
                                    <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>
                                <input type="date" id="start_date" name="start_date" class="form-control" required hidden
                                       value="<?php echo htmlspecialchars($contract['start_date'] ?? ''); ?>">
                            </div>
                        </div>
                        <div class="col-sm-4">
                            <div class="form-group">
                                <label class="form-label">End Date <small class="text-muted">(optional)</small></label>
                                <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#end_date" aria-haspopup="true" aria-expanded="false">
                                    <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    <span class="mw-datepicker-date" data-mw-dp-label></span>
                                    <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>
                                <input type="date" id="end_date" name="end_date" class="form-control" hidden
                                       value="<?php echo htmlspecialchars($contract['end_date'] ?? ''); ?>">
                            </div>
                        </div>
                    </div>

                    <!-- Row 3: Renewal Date + Annual Increase % -->
                    <div class="row">
                        <div class="col-sm-6">
                            <div class="form-group">
                                <label class="form-label">Renewal Date</label>
                                <button type="button" class="mw-datepicker-trigger" data-mw-dp-commit="input" data-mw-dp-target="#renewal_date" aria-haspopup="true" aria-expanded="false">
                                    <svg class="mw-datepicker-cal-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    <span class="mw-datepicker-date" data-mw-dp-label></span>
                                    <svg class="mw-datepicker-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>
                                <input type="date" id="renewal_date" name="renewal_date" class="form-control" hidden
                                       value="<?php echo htmlspecialchars($contract['renewal_date'] ?? ''); ?>">
                                <small class="form-text text-muted">Cron auto-renews on or after this date.</small>
                            </div>
                        </div>
                        <div class="col-sm-6">
                            <div class="form-group">
                                <label class="form-label">Annual Increase %</label>
                                <div class="input-group">
                                    <input type="number" name="renewal_increase_pct" class="form-control"
                                           step="0.1" min="0" max="50"
                                           value="<?php echo htmlspecialchars(number_format((float)($contract['renewal_increase_pct'] ?? 0), 1)); ?>"
                                           placeholder="0.0">
                                    <div class="input-group-append"><span class="input-group-text">%</span></div>
                                </div>
                                <small class="form-text text-muted">Applied to billing amount on each renewal.</small>
                            </div>
                        </div>
                    </div>

                    <!-- Row 4: Auto-Renew toggle -->
                    <div class="mw-contract-toggle mb-3">
                        <label class="mw-contract-toggle-label">
                            <input type="checkbox" name="auto_renew" value="1"
                                   <?php echo !empty($contract['auto_renew']) ? 'checked' : ''; ?>>
                            <span class="mw-contract-toggle-track"></span>
                            <span class="mw-contract-toggle-text">
                                <strong>Auto-Renew</strong>
                                <small class="d-block text-muted">Contract renews automatically on the renewal date.</small>
                            </span>
                        </label>
                    </div>

                    <!-- Row 5: Notes -->
                    <div class="form-group mb-0">
                        <label class="form-label">Notes</label>
                        <textarea name="notes" class="form-control" rows="3"><?php echo htmlspecialchars($contract['notes'] ?? ''); ?></textarea>
                    </div>

                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">
                        <i data-feather="save" style="width:14px;height:14px;"></i> Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($hasPropCoords && !$hasBorder): ?>
<!-- ══════════════════════════════════════════════════════
     PROPERTY BORDER DRAW MODAL
     ══════════════════════════════════════════════════════ -->
<div class="modal fade" id="ctrBorderModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog mw-modal-fullscreen" role="document">
        <div class="modal-content">

            <div class="modal-header py-2 px-3">
                <h5 class="modal-title">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                         fill="none" stroke="var(--mw-orange)" stroke-width="2" stroke-linecap="round"
                         stroke-linejoin="round" style="vertical-align:-2px;margin-right:6px;">
                        <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                        <circle cx="12" cy="10" r="3"/>
                    </svg>
                    Draw Property Border
                    <span class="text-muted font-weight-normal small ml-2">
                        <?php echo htmlspecialchars($contract['property_address'] . ', ' . $contract['property_city']); ?>
                    </span>
                </h5>
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
            </div>

            <!-- Map fills modal body -->
            <div style="flex:1;position:relative;overflow:hidden;">
                <div id="ctr-border-map" style="position:absolute;inset:0;width:100%;height:100%;"></div>
            </div>

            <!-- Footer: hint + controls -->
            <div class="modal-footer py-2 px-3 d-flex align-items-center" style="flex-shrink:0;gap:8px;">
                <div id="ctr-hint" class="mw-wz-hint mw-wz-hint--info flex-grow-1 mr-2"
                     style="border-radius:5px;margin:0;">
                    <span id="ctr-hint-text">Click <strong>Draw Border</strong> then click the map to trace the property boundary.</span>
                </div>
                <div class="flex-shrink-0 d-flex" style="gap:6px;">
                    <button class="btn btn-sm btn-outline-secondary" id="ctr-cancel-btn"
                            style="display:none;" onclick="ctrCancelDraw()">Cancel Draw</button>
                    <button class="btn btn-sm btn-outline-success" id="ctr-finish-btn"
                            style="display:none;" onclick="ctrFinishDraw()" disabled>✓ Finish Drawing</button>
                    <button class="btn btn-sm btn-outline-primary" id="ctr-draw-btn"
                            onclick="ctrStartDraw()" disabled>Draw Border</button>
                    <button class="btn btn-sm btn-success" id="ctr-save-btn"
                            style="display:none;" onclick="ctrSave()">
                        <span id="ctr-save-spinner" style="display:none;">⏳ </span>Save Border
                    </button>
                </div>
            </div>

        </div>
    </div>
</div>

<script src="/crm/js/geofence/geofence-manager.js?v=3"></script>
<script>
(function() {
    var CTR_PROP_ID  = <?php echo (int)$contract['property_id']; ?>;
    var CTR_PROP_LAT = <?php echo (float)($contract['latitude']  ?? 49.2827); ?>;
    var CTR_PROP_LNG = <?php echo (float)($contract['longitude'] ?? -123.1207); ?>;
    var CTR_CSRF     = <?php echo json_encode(generateCSRFToken()); ?>;
    var CTR_API      = '/crm/api/geofence.php';

    var ctrMgr        = null;
    var ctrRing       = null;
    var ctrIsSaving   = false;
    var ctrVertices   = 0;

    document.addEventListener('DOMContentLoaded', function() {
        $('#ctrBorderModal').on('shown.bs.modal', function() {
            ctrInitMap();
        });
        $('#ctrBorderModal').on('hidden.bs.modal', function() {
            if (ctrMgr) { ctrMgr.destroy(); ctrMgr = null; }
            ctrRing     = null;
            ctrVertices = 0;
        });
    });

    function ctrInitMap() {
        if (ctrMgr) { ctrMgr.destroy(); ctrMgr = null; }
        ctrMgr = new GeofenceManager({
            mapContainer: 'ctr-border-map',
            apiBase:      CTR_API,
            csrfToken:    CTR_CSRF,
            planId:       null,
            mode:         'edit',
            center:       [CTR_PROP_LAT, CTR_PROP_LNG],
            zoom:         18,
            strokeColor:  '#e85d04',
            fillColor:    '#e85d04',
            onDraw: function(ring) {
                ctrRing = ring;
                // Show save button
                document.getElementById('ctr-draw-btn').style.display   = 'inline-flex';
                document.getElementById('ctr-cancel-btn').style.display  = 'none';
                document.getElementById('ctr-finish-btn').style.display  = 'none';
                document.getElementById('ctr-save-btn').style.display    = 'inline-flex';
                ctrSetHint('Border traced (' + ring.length + ' points). Click <strong>Save Border</strong> to activate auto clock-in.', 'success');
            },
        });
        ctrMgr.init();

        // Track vertices so we can enable Finish button after 3+
        if (ctrMgr._map) {
            ctrMgr._map.on('click', function() {
                if (ctrVertices >= 0) {
                    ctrVertices++;
                    var fBtn = document.getElementById('ctr-finish-btn');
                    if (fBtn) fBtn.disabled = (ctrVertices < 3);
                }
            });
        }

        document.getElementById('ctr-draw-btn').disabled = false;
        ctrSetHint('Click <strong>Draw Border</strong> then click the map to trace the property boundary. Double-click to close the shape.', 'info');
    }

    window.ctrStartDraw = function() {
        if (!ctrMgr) return;
        ctrRing     = null;
        ctrVertices = 0;
        ctrMgr.startDraw();
        document.getElementById('ctr-draw-btn').style.display   = 'none';
        document.getElementById('ctr-cancel-btn').style.display  = 'inline-flex';
        document.getElementById('ctr-finish-btn').style.display  = 'inline-flex';
        document.getElementById('ctr-save-btn').style.display    = 'none';
        document.getElementById('ctr-finish-btn').disabled = true;
        ctrSetHint('Click map to add corner points. Double-click (or Finish) to close the shape.', 'draw');
    };

    window.ctrFinishDraw = function() {
        if (!ctrMgr) return;
        ctrMgr.finishDraw();
    };

    window.ctrCancelDraw = function() {
        if (!ctrMgr) return;
        ctrVertices = 0;
        ctrMgr.cancelDraw();
        ctrMgr.setPolygon([]);
        document.getElementById('ctr-draw-btn').style.display   = 'inline-flex';
        document.getElementById('ctr-cancel-btn').style.display  = 'none';
        document.getElementById('ctr-finish-btn').style.display  = 'none';
        document.getElementById('ctr-save-btn').style.display    = 'none';
        ctrSetHint('Cancelled. Click <strong>Draw Border</strong> to try again.', 'info');
    };

    window.ctrSave = function() {
        if (!ctrRing || ctrIsSaving) return;
        ctrIsSaving = true;
        var spinner = document.getElementById('ctr-save-spinner');
        var saveBtn = document.getElementById('ctr-save-btn');
        if (spinner) spinner.style.display = 'inline';
        if (saveBtn) saveBtn.disabled = true;
        ctrSetHint('Saving property border…', 'info');

        fetch(CTR_API, {
            method:      'POST',
            headers:     { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body:        JSON.stringify({
                action:      'save_zone',
                csrf_token:  CTR_CSRF,
                property_id: CTR_PROP_ID,
                zone_type:   'arrival_border',
                plan_id:     null,
                ring:        ctrRing,
                label:       null,
            }),
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (!data.success) throw new Error(data.error || 'Save failed');
            // Reload so the banner disappears and the green indicator shows
            window.location.reload();
        })
        .catch(function(err) {
            ctrIsSaving = false;
            if (spinner) spinner.style.display = 'none';
            if (saveBtn) saveBtn.disabled = false;
            ctrSetHint('Save failed: ' + err.message, 'error');
        });
    };

    function ctrSetHint(html, variant) {
        var el   = document.getElementById('ctr-hint');
        var span = document.getElementById('ctr-hint-text');
        if (!el || !span) return;
        span.innerHTML = html;
        el.className = 'mw-wz-hint mw-wz-hint--' + (variant || 'info') + ' flex-grow-1 mr-2';
        el.style.borderRadius = '5px';
        el.style.margin = '0';
    }
})();
</script>
<?php endif; ?>

<script>
(function () {
    var searchInput  = document.getElementById('editCtrContactSearch');
    var hiddenId     = document.getElementById('editCtrContactId');
    var resultsBox   = document.getElementById('editCtrContactResults');
    if (!searchInput) return;

    var debounceTimer;
    searchInput.addEventListener('input', function () {
        clearTimeout(debounceTimer);
        var q = this.value.trim();
        hiddenId.value = '';
        if (q.length < 2) { resultsBox.style.display = 'none'; return; }
        debounceTimer = setTimeout(function () {
            fetch('/crm/api/client-search.php?action=search&type=contact&q=' + encodeURIComponent(q))
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    resultsBox.innerHTML = '';
                    var items = (data && data.results) ? data.results : [];
                    if (!items.length) {
                        resultsBox.innerHTML = '<div style="padding:8px 12px;color:#6c757d;font-size:13px;">No results</div>';
                        resultsBox.style.display = 'block';
                        return;
                    }
                    items.forEach(function (c) {
                        var item = document.createElement('div');
                        item.style.cssText = 'padding:8px 12px;cursor:pointer;font-size:13px;border-bottom:1px solid #f0f0f0;';
                        item.textContent = c.label + (c.sublabel ? ' — ' + c.sublabel : '');
                        item.addEventListener('mousedown', function (e) {
                            e.preventDefault();
                            searchInput.value = c.label;
                            hiddenId.value    = c.id;
                            resultsBox.style.display = 'none';
                        });
                        item.addEventListener('mouseover',  function () { this.style.background = '#f8f9fa'; });
                        item.addEventListener('mouseout',   function () { this.style.background = ''; });
                        resultsBox.appendChild(item);
                    });
                    resultsBox.style.display = 'block';
                })
                .catch(function () { resultsBox.style.display = 'none'; });
        }, 250);
    });

    searchInput.addEventListener('blur', function () {
        setTimeout(function () { resultsBox.style.display = 'none'; }, 150);
    });
})();
</script>

<?php include dirname(__DIR__) . '/includes/appstack_footer.php'; ?>
