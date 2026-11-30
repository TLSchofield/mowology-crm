<?php
/**
 * Invoice template test bench (admin only).
 * Left: a staged form. Right: the real invoice PDF template, re-rendered live.
 * "Read site" proposes a logo and brand colours from a tenant's website; a person picks.
 * Nothing here is saved — state lives in the browser. Reset puts Mowology's look back.
 */
require_once dirname(__DIR__) . '/../loginAuth/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once APP_ROOT . '/Modules/Settings/Services/BrandScrapeService.php';
require_once APP_ROOT . '/Modules/Settings/Services/TenantBrand.php';
require_once APP_ROOT . '/Modules/Settings/Services/InvoiceWording.php';

requireLogin();
$user = getCurrentUser();
if (($user['role'] ?? '') !== 'admin') {
    header('Location: /crm/dashboard_appstack.php');
    exit;
}

// ---------------------------------------------------------------- AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in) || !verifyCSRFToken((string)($in['csrf'] ?? ''))) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Session expired. Reload the page.']);
        exit;
    }

    if (($in['action'] ?? '') === 'scrape') {
        header('Content-Type: application/json');
        echo json_encode((new BrandScrapeService())->scrape((string)($in['url'] ?? '')));
        exit;
    }

    if (($in['action'] ?? '') === 'wording') {
        $b = is_array($in['brand'] ?? null) ? $in['brand'] : [];
        $ctx = ['company_phone' => (string)($b['phone'] ?? ''), 'company_email' => (string)($b['email'] ?? ''), 'etransfer_email' => (string)($b['etransfer'] ?? '')];
        $map = ['msg_header' => 'invoice_message_header', 'msg_payment' => 'invoice_payment_instructions', 'msg_terms' => 'invoice_terms_text', 'msg_footer' => 'invoice_footer_text'];
        $defaults = InvoiceWording::defaults($ctx);
        $out = ['ok' => true, 'defaults' => [], 'hints' => []];
        foreach ($map as $k => $col) {
            $out['defaults'][$k] = $defaults[$col];
            $out['hints'][$k] = InvoiceWording::hints($col, (string)($b[$k] ?? ''), $ctx);
        }
        header('Content-Type: application/json');
        echo json_encode($out);
        exit;
    }

    if (($in['action'] ?? '') === 'render') {
        $b = is_array($in['brand'] ?? null) ? $in['brand'] : [];
        $str = function ($k, $max = 600) use ($b) { return mb_substr(trim((string)($b[$k] ?? '')), 0, $max); };
        $hex = function ($k) use ($b) { $v = (string)($b[$k] ?? ''); return preg_match('/^#[0-9a-fA-F]{6}\z/', $v) ? $v : ''; };
        $logo = (string)($b['logo_src'] ?? '');
        if (!preg_match('#^data:image/(png|jpeg|gif);base64,[A-Za-z0-9+/=]+\z#', $logo) || strlen($logo) > 2000000) { $logo = ''; }

        $business = [
            'company_name' => $str('name', 120) ?: 'Your Business',
            'company_phone' => $str('phone', 40),
            'company_email' => $str('email', 120),
            'company_website' => $str('website', 120),
            'company_address' => $str('address', 250),
            'company_tagline' => $str('tagline', 160),
            'gst_registration' => $str('gst', 40),
            'invoice_message_header' => $str('msg_header'),
            'invoice_payment_instructions' => $str('msg_payment'),
            'invoice_terms_text' => $str('msg_terms'),
            'invoice_footer_text' => $str('msg_footer'),
        ];
        // The live template reads $brand (TenantBrand). No logo and no colours = Mowology's own look;
        // otherwise a tenant brand: its logo (a data URI here, so no file is needed) and readable colours.
        $cp = $hex('color_primary');
        if ($logo === '' && $cp === '') {
            $brand = TenantBrand::resolve([], true, dirname(__DIR__, 2));
        } else {
            $brand = TenantBrand::resolve(['brand_color_primary' => $cp, 'brand_color_secondary' => $hex('color_secondary')], false, dirname(__DIR__, 2));
            $brand['logoFile'] = $logo;
            $brand['logoAlt'] = $business['company_name'];
        }
        $status = in_array($b['status'] ?? '', ['sent', 'paid', 'overdue'], true) ? $b['status'] : 'sent';

        $invoice = [
            'invoice_number' => 'INV-2026-0001', 'status' => $status,
            'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+14 days')),
            'company_name' => 'Maple Court Strata', 'billing_entity_name' => '', 'bill_to_name' => '',
            'contact_first' => 'Jordan', 'contact_last' => 'Lee', 'contact_phone' => '', 'billing_phone' => '',
            'billing_address' => '123 Example Street', 'billing_city' => 'Vancouver', 'billing_province' => 'BC',
            'billing_postal_code' => 'V5K 0A1', 'property_name' => 'Maple Court', 'property_address' => '123 Example Street',
            'property_city' => 'Vancouver', 'job_title' => 'Monthly grounds care', 'plan_number' => '',
            'notes' => '', 'payment_terms' => 'Net 14', 'payment_date' => $status === 'paid' ? date('Y-m-d') : '',
            'payment_method' => $status === 'paid' ? 'e-Transfer' : '', 'payment_reference' => '',
            'subtotal' => 520.00, 'tax_rate' => 0.05, 'tax_amount' => 26.00, 'total' => 546.00,
            'amount_paid' => $status === 'paid' ? 546.00 : 0, 'balance_due' => $status === 'paid' ? 0 : 546.00,
        ];
        $lineItems = [
            ['description' => 'Lawn mowing and edging', 'service_date' => date('Y-m-d'), 'plan_title' => '', 'quantity' => 1, 'unit_price' => 320.00, 'line_total' => 320.00],
            ['description' => 'Hedge trimming', 'service_date' => date('Y-m-d'), 'plan_title' => '', 'quantity' => 2, 'unit_price' => 100.00, 'line_total' => 200.00],
        ];

        extract(['invoice' => $invoice, 'lineItems' => $lineItems, 'business' => $business, 'brand' => $brand, 'projectRoot' => dirname(__DIR__, 2)]);
        ob_start();
        include dirname(__DIR__) . '/templates/pdf/invoice.php';
        $body = ob_get_clean();
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html><head><meta charset="utf-8"></head><body style="margin:0;background:#fff">'
           . '<div style="max-width:760px;margin:0 auto;padding:28px 32px;font-family:Helvetica,Arial,sans-serif">' . $body . '</div></body></html>';
        exit;
    }
    http_response_code(400);
    exit;
}

$pageTitle = 'Invoice Template Test';
$activePage = 'settings';
$csrf = generateCSRFToken();
?>
<?php include dirname(__DIR__) . '/includes/appstack_head.php'; ?>

<div class="mw-page-header">
  <h1 class="h3 mb-1">Invoice template test bench</h1>
  <p class="text-muted mb-0">Form on the left, the real invoice on the right. Nothing here is saved.</p>
</div>

<div class="mw-itt-split">
  <div class="mw-itt-form" id="ittForm">

    <section class="mw-itt-stage">
      <h2><span class="mw-itt-num">1</span> Website</h2>
      <div class="mw-itt-row">
        <input type="text" id="siteUrl" class="form-control" placeholder="claudias-website.ca" autocomplete="off">
        <button type="button" class="btn btn-primary" id="readSite">Read site</button>
      </div>
      <div id="scrapeMsg" class="mw-itt-msg"></div>
    </section>

    <section class="mw-itt-stage">
      <h2><span class="mw-itt-num">2</span> Logo</h2>
      <div id="logoChoices" class="mw-itt-logos"><span class="text-muted">Read a site, or upload one.</span></div>
      <div id="logoAdvice" class="mw-itt-advice" hidden></div>
      <div class="mw-itt-row">
        <input type="file" id="logoFile" accept="image/png,image/jpeg,image/gif" class="form-control-file">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="logoClear">No logo</button>
      </div>
    </section>

    <section class="mw-itt-stage">
      <h2><span class="mw-itt-num">3</span> Brand colours</h2>
      <div id="swatches" class="mw-itt-swatches"><span class="text-muted">Colours found on the site appear here.</span></div>
      <div class="mw-itt-row">
        <label>Main <input type="color" id="colorPrimary" value="<?php echo TenantBrand::STOCK_PRIMARY; ?>"></label>
        <label>Accent <input type="color" id="colorSecondary" value="<?php echo TenantBrand::STOCK_SECONDARY; ?>"></label>
        <span class="text-muted small">Click a swatch to set Main; shift-click sets Accent.</span>
      </div>
    </section>

    <section class="mw-itt-stage">
      <h2><span class="mw-itt-num">4</span> Business details</h2>
      <div class="mw-itt-grid">
        <label>Name<input type="text" class="form-control" data-f="name" value="Mowology"></label>
        <label>Tagline<input type="text" class="form-control" data-f="tagline"></label>
        <label>Phone<input type="text" class="form-control" data-f="phone" value="(778) 846-9273"></label>
        <label>Email<input type="text" class="form-control" data-f="email" value="office@mowology.ca"></label>
        <label>Website<input type="text" class="form-control" data-f="website" value="mowology.ca"></label>
        <label>e-Transfer email<input type="text" class="form-control" data-f="etransfer" placeholder="Where customers send e-Transfers"></label>
        <label>GST number<input type="text" class="form-control" data-f="gst"></label>
        <label class="mw-itt-wide">Address<input type="text" class="form-control" data-f="address" value="Vancouver, BC"></label>
      </div>
    </section>

    <section class="mw-itt-stage">
      <h2><span class="mw-itt-num">5</span> Wording</h2>
      <div class="mw-itt-row"><button type="button" class="btn btn-outline-secondary btn-sm" id="useSuggested">Use suggested wording</button><span class="text-muted small">Fills all four boxes. You can change any of it.</span></div>
      <label>Message at top<textarea class="form-control" rows="2" data-f="msg_header"></textarea></label>
      <div class="mw-itt-hint" data-hint="msg_header" hidden></div>
      <label>How to pay<textarea class="form-control" rows="2" data-f="msg_payment"></textarea></label>
      <div class="mw-itt-hint" data-hint="msg_payment" hidden></div>
      <label>Terms<textarea class="form-control" rows="2" data-f="msg_terms"></textarea></label>
      <div class="mw-itt-hint" data-hint="msg_terms" hidden></div>
      <label>Footer<textarea class="form-control" rows="2" data-f="msg_footer"></textarea></label>
      <div class="mw-itt-hint" data-hint="msg_footer" hidden></div>
    </section>

    <section class="mw-itt-stage">
      <h2><span class="mw-itt-num">6</span> Preview as</h2>
      <div class="mw-itt-row">
        <select id="statusSel" class="form-control" style="max-width:200px">
          <option value="sent">Sent (amount due)</option>
          <option value="overdue">Overdue</option>
          <option value="paid">Paid</option>
        </select>
        <button type="button" class="btn btn-outline-secondary" id="resetMow">Reset to Mowology</button>
      </div>
    </section>
  </div>

  <div class="mw-itt-preview">
    <div class="mw-itt-previewbar"><span id="renderState">Rendering…</span></div>
    <iframe id="ittFrame" title="Invoice preview"></iframe>
  </div>
</div>

<script>
(function () {
  var CSRF = <?php echo json_encode($csrf); ?>;
  var STOCK = <?php echo json_encode([TenantBrand::STOCK_PRIMARY, TenantBrand::STOCK_SECONDARY]); ?>;
  var MOW = { name:'Mowology', tagline:'', phone:'(778) 846-9273', email:'office@mowology.ca', website:'mowology.ca', gst:'', address:'Vancouver, BC',
              msg_header:'', msg_payment:'', msg_terms:'', msg_footer:'', etransfer:'', color_primary:'', color_secondary:'', logo_src:'', status:'sent' };
  var state = Object.assign({}, MOW);
  var timer = null, seq = 0;
  var $ = function (id) { return document.getElementById(id); };

  function render() {
    var my = ++seq;
    $('renderState').textContent = 'Updating…';
    fetch(location.href, { method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
      body: JSON.stringify({ csrf:CSRF, action:'render', brand:state }) })
      .then(function (r) { return r.text(); })
      .then(function (html) { if (my !== seq) return; $('ittFrame').srcdoc = html; $('renderState').textContent = 'Live preview'; })
      .catch(function () { $('renderState').textContent = 'Preview failed'; });
  }
  function queue() { clearTimeout(timer); timer = setTimeout(function () { render(); loadWording(false); }, 250); }

  // Suggested wording and hints come from the server (InvoiceWording), the same text the apps will use.
  var wseq = 0;
  function loadWording(fill) {
    var mine = ++wseq;
    return fetch(location.href, { method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
      body: JSON.stringify({ csrf:CSRF, action:'wording', brand:state }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok || (mine !== wseq && !fill)) { return; }
        if (fill) { Object.keys(d.defaults).forEach(function (k) { state[k] = d.defaults[k]; }); syncInputs(); }
        document.querySelectorAll('[data-hint]').forEach(function (el) {
          var h = d.hints[el.dataset.hint] || [];
          el.hidden = !h.length; el.textContent = h.join(' ');
        });
        if (fill) { render(); }
      });
  }

  function syncInputs() {
    document.querySelectorAll('[data-f]').forEach(function (el) { el.value = state[el.dataset.f] || ''; });
    $('colorPrimary').value = state.color_primary || STOCK[0];
    $('colorSecondary').value = state.color_secondary || STOCK[1];
    $('statusSel').value = state.status;
  }

  document.querySelectorAll('[data-f]').forEach(function (el) {
    el.addEventListener('input', function () { state[el.dataset.f] = el.value; queue(); });
  });
  $('colorPrimary').addEventListener('input', function (e) { state.color_primary = e.target.value.toUpperCase(); queue(); });
  $('colorSecondary').addEventListener('input', function (e) { state.color_secondary = e.target.value.toUpperCase(); queue(); });
  $('useSuggested').addEventListener('click', function () { loadWording(true); });
  $('statusSel').addEventListener('change', function (e) { state.status = e.target.value; queue(); });
  $('resetMow').addEventListener('click', function () { state = Object.assign({}, MOW); syncInputs(); $('logoChoices').innerHTML = '<span class="text-muted">Read a site, or upload one.</span>'; $('swatches').innerHTML = '<span class="text-muted">Colours found on the site appear here.</span>'; $('scrapeMsg').textContent = ''; render(); });
  $('logoClear').addEventListener('click', function () { state.logo_src = ''; queue(); });

  $('logoFile').addEventListener('change', function (e) {
    var f = e.target.files[0]; if (!f) return;
    if (f.size > 1500000) { alert('Logo is over 1.5 MB.'); return; }
    var fr = new FileReader();
    fr.onload = function () {
      var im = new Image();
      im.onload = function () { var g = gradeUpload(im.width, im.height); advise(g[0], g[1]); };
      im.src = fr.result;
      state.logo_src = fr.result; queue();
    };
    fr.readAsDataURL(f);
  });

  function advise(q, text) {
    var el = $('logoAdvice');
    el.hidden = (q === 'good' || !text);
    el.className = 'mw-itt-advice mw-itt-advice-' + q;
    el.textContent = text;
  }
  // Same grading as the server (BrandScrapeService::assessLogo): logo sits in a 190 x 64 box.
  function gradeUpload(w, h) {
    var ratio = 1 / Math.min(190 / w, 64 / h);
    var needW = Math.ceil(128 * w / h);
    if (ratio >= 2) { return ['good', '']; }
    if (ratio >= 1) { return ['ok', 'It looks fine on screen but may print slightly soft. A PNG of about ' + needW + ' x 128 pixels or larger would be sharper.']; }
    return ['low', 'It is too small and will look blurry on an invoice. Upload a PNG of about ' + needW + ' x 128 pixels or more.'];
  }

  function showResult(d) {
    var msg = [];
    // A tenant is not Mowology: anything the site did not give is cleared, never left as Mowology's value.
    state.name = d.name || '';
    state.phone = d.phone || '';
    state.email = d.email || '';
    state.address = d.address || '';
    state.tagline = '';
    state.gst = '';
    var missing = ['name', 'phone', 'email', 'address'].filter(function (k) { return !state[k]; });
    state.website = (d.url || '').replace(/^https?:\/\//, '').replace(/\/$/, '');

    var lc = $('logoChoices'); lc.innerHTML = ''; advise('good', '');
    (d.logos || []).forEach(function (l, i) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'mw-itt-logo';
      b.innerHTML = '<img alt="logo option"><small>' + l.width + '×' + l.height + '</small><em class="mw-itt-q mw-itt-q-' + l.quality + '">' + ({good:'Sharp', ok:'Small', low:'Too small'})[l.quality] + '</em>';
      b.firstChild.src = l.data_uri;
      b.addEventListener('click', function () { advise(l.quality, l.advice); state.logo_src = l.data_uri; lc.querySelectorAll('.mw-itt-logo').forEach(function (x) { x.classList.remove('on'); }); b.classList.add('on'); queue(); });
      lc.appendChild(b);
      if (i === 0) { b.click(); }
    });
    if (!(d.logos || []).length) { lc.innerHTML = '<span class="text-muted">No logo found. Upload one.</span>'; }

    var sw = $('swatches'); sw.innerHTML = '';
    (d.colours || []).forEach(function (c) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'mw-itt-swatch'; b.title = c.hex + ' · ' + c.source;
      b.style.background = c.hex; b.innerHTML = '<small>' + c.hex + '</small>';
      b.addEventListener('click', function (ev) {
        if (ev.shiftKey) { state.color_secondary = c.hex; } else { state.color_primary = c.hex; }
        syncInputs(); queue();
      });
      sw.appendChild(b);
    });
    if ((d.colours || []).length) { state.color_primary = d.colours[0].hex; if (d.colours[1]) { state.color_secondary = d.colours[1].hex; } }
    syncInputs();
    loadWording(true);
    $('scrapeMsg').textContent = (d.notes || []).concat(missing.length ? ['Not found on the site, so left blank: ' + missing.join(', ') + '.'] : []).join(' ');
    render();
  }

  $('readSite').addEventListener('click', function () {
    var btn = this; btn.disabled = true; $('scrapeMsg').textContent = 'Reading the site…';
    fetch(location.href, { method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
      body: JSON.stringify({ csrf:CSRF, action:'scrape', url:$('siteUrl').value }) })
      .then(function (r) { return r.json(); })
      .then(function (d) { btn.disabled = false; if (!d.ok) { $('scrapeMsg').textContent = d.error || 'Failed.'; return; } showResult(d); })
      .catch(function () { btn.disabled = false; $('scrapeMsg').textContent = 'Could not reach the server.'; });
  });
  $('siteUrl').addEventListener('keydown', function (e) { if (e.key === 'Enter') { $('readSite').click(); } });

  syncInputs(); render(); loadWording(false);
})();
</script>

<?php include dirname(__DIR__) . '/includes/appstack_footer.php'; ?>
