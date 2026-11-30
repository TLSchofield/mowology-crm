<?php
/**
 * From your invoices — Penny reads an invoice the owner already has and suggests services for the Services list.
 * Thin page: all reading, storing and saving lives in InvoiceLearnService behind /crm/api/expenses-invoice-learn
 * (app/Modules/Expenses/Api/invoice-learn.php); the browser side is /crm/js/invoice-learn.js.
 * Reference data only: nothing here creates an invoice, a payment, income or a ledger row.
 */
require_once dirname(__DIR__) . '/../loginAuth/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireLogin();
requirePermission('billing.edit');
$user = getCurrentUser();

$pageTitle = 'From your invoices';
$activePage = 'products';
$apiUrl = '/api/expenses/invoice-learn';
?>
<?php include dirname(__DIR__) . '/includes/appstack_head.php'; ?>

          <div class="mb-3">
            <a href="products-manager.php" class="small">&larr; Products &amp; Services</a>
            <h1 class="h3 mb-1">From your invoices</h1>
            <p class="text-muted mb-0">Choose photos or PDFs of an invoice you already have. Penny reads it and suggests services for your list. You pick what to keep.</p>
          </div>

          <div id="mwIlRoot" class="mw-il" data-api="<?= h($apiUrl) ?>" data-csrf="<?= h(generateCSRFToken()) ?>" data-services-url="products-manager.php">

            <div id="mwIlOffline" class="alert alert-warning mw-il-hidden" role="status">You're offline. Connect to send an invoice to Penny.</div>

            <section id="mwIlWaiting" class="card mb-3 mw-il-hidden" aria-labelledby="mwIlWaitingTitle">
              <div class="card-body">
                <h2 id="mwIlWaitingTitle" class="h5 mb-2">Waiting for you</h2>
                <p class="text-muted small mb-2">Penny has already read these. Pick one to finish it.</p>
                <ul id="mwIlWaitingList" class="list-unstyled mb-0"></ul>
              </div>
            </section>

            <section id="mwIlUpload" class="card mb-3" aria-labelledby="mwIlUploadTitle">
              <div class="card-body">
                <h2 id="mwIlUploadTitle" class="h5 mb-2">Choose the invoice pages</h2>
                <p class="text-muted small mb-3">Up to 6 photos or PDFs, 10 MB each. Keep them in order, first page first.</p>
                <div class="mw-il-drop" id="mwIlDrop">
                  <label class="btn btn-outline-primary mb-2" for="mwIlFiles">Choose pages</label>
                  <input type="file" id="mwIlFiles" class="mw-il-file" accept="image/jpeg,image/png,image/webp,application/pdf" multiple>
                  <div class="small text-muted">or drop them here</div>
                </div>
                <ol id="mwIlPages" class="mw-il-pages list-unstyled mt-3 mb-0"></ol>
                <div id="mwIlUploadError" class="alert alert-danger mt-3 mw-il-hidden" role="alert"></div>
                <div class="mt-3">
                  <button type="button" id="mwIlRead" class="btn btn-primary" disabled>Read this invoice</button>
                </div>
                <p class="small text-muted mt-3 mb-0">This only adds services to your list. It never creates an invoice or takes a payment.</p>
              </div>
            </section>

            <section id="mwIlReading" class="card mb-3 mw-il-hidden" aria-live="polite">
              <div class="card-body">
                <h2 class="h5 mb-1">Penny is reading your invoice</h2>
                <p class="text-muted mb-0">This can take up to a minute. You can leave this page open.</p>
              </div>
            </section>

            <section id="mwIlReview" class="card mb-3 mw-il-hidden" aria-labelledby="mwIlReviewTitle">
              <div class="card-body">
                <h2 id="mwIlReviewTitle" class="h5 mb-1">Penny found <span id="mwIlCount">0</span></h2>
                <p id="mwIlSource" class="text-muted small mb-3"></p>
                <div id="mwIlRows" class="mw-il-rows"></div>
                <div id="mwIlConfirmError" class="alert alert-danger mt-3 mw-il-hidden" role="alert"></div>
                <div class="mt-3 d-flex flex-wrap mw-il-actions">
                  <button type="button" id="mwIlConfirm" class="btn btn-primary">Add to my services</button>
                  <button type="button" id="mwIlDiscard" class="btn btn-link">Not now</button>
                </div>
                <p class="small text-muted mt-3 mb-0">Prices are what the invoice charged. Change any you like before you add them.</p>
              </div>
            </section>

            <section id="mwIlNothing" class="card mb-3 mw-il-hidden" aria-live="polite">
              <div class="card-body">
                <h2 class="h5 mb-1">I didn't find any services with a price</h2>
                <p class="text-muted mb-3">Try a clearer photo, or include every page.</p>
                <button type="button" id="mwIlNothingBack" class="btn btn-primary">Try another invoice</button>
              </div>
            </section>

            <section id="mwIlDone" class="card mb-3 mw-il-hidden" aria-live="polite">
              <div class="card-body">
                <h2 class="h5 mb-1" id="mwIlDoneTitle">Done</h2>
                <p class="text-muted mb-3" id="mwIlDoneText"></p>
                <a href="products-manager.php" class="btn btn-primary mr-2">See my services</a>
                <button type="button" id="mwIlDoneBack" class="btn btn-link">Read another invoice</button>
              </div>
            </section>

          </div>

          <script src="/crm/js/mw-api-toast.js?v=20261130a"></script>
          <script src="/crm/js/invoice-learn.js?v=20261130a"></script>

<?php include dirname(__DIR__) . '/includes/appstack_footer.php'; ?>
