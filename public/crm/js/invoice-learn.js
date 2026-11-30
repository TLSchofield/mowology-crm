/**
 * From your invoices (web). Browser side of /crm/products/from-invoices.php.
 * Talks to /api/expenses/invoice-learn with the signed-in session + CSRF token.
 * Reference data only: nothing here makes an invoice, payment, income or ledger row.
 * Offline: unavailable without signal; the page says so and keeps the buttons off.
 */
(function () {
    'use strict';

    var root = document.getElementById('mwIlRoot');
    if (!root) return;

    var API = root.getAttribute('data-api');
    var CSRF = root.getAttribute('data-csrf') || window.MW_CSRF_TOKEN || '';
    var MAX_PAGES = 6;
    var MAX_BYTES = 10 * 1024 * 1024;
    var MAX_TOTAL = 24 * 1024 * 1024;
    var TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    var READ_TIMEOUT_MS = 90000;

    function $(id) { return document.getElementById(id); }
    var el = {
        offline: $('mwIlOffline'), waiting: $('mwIlWaiting'), waitingList: $('mwIlWaitingList'),
        upload: $('mwIlUpload'), drop: $('mwIlDrop'), files: $('mwIlFiles'), pages: $('mwIlPages'),
        uploadError: $('mwIlUploadError'), read: $('mwIlRead'),
        reading: $('mwIlReading'), review: $('mwIlReview'), count: $('mwIlCount'), source: $('mwIlSource'),
        rows: $('mwIlRows'), confirmError: $('mwIlConfirmError'), confirm: $('mwIlConfirm'), discard: $('mwIlDiscard'),
        nothing: $('mwIlNothing'), nothingBack: $('mwIlNothingBack'),
        done: $('mwIlDone'), doneTitle: $('mwIlDoneTitle'), doneText: $('mwIlDoneText'), doneBack: $('mwIlDoneBack')
    };

    var picked = [];          // File objects, in order
    var clientKey = '';       // one id per invoice: a retried upload is the same row, never a second read
    var batch = null;         // the batch being reviewed
    var busy = false;

    function newKey() {
        var a = new Uint8Array(12);
        (window.crypto || window.msCrypto).getRandomValues(a);
        return 'web-' + Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }
    function show(node, on) { node.classList.toggle('mw-il-hidden', !on); }
    function showOnly(name) {
        ['upload', 'reading', 'review', 'nothing', 'done'].forEach(function (k) { show(el[k], k === name); });
        show(el.waiting, name === 'upload' && el.waitingList.children.length > 0);
    }
    function say(node, text) { node.textContent = text; show(node, !!text); }
    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
    function toast(data) {
        if (window.MwApiToast) { window.MwApiToast.show(data); }
        else if (window.mwToast) { window.mwToast(data.error || 'Something went wrong. Try again.', 'error'); }
    }
    function plainFail(data, fallback) {
        // Words come from the server's own plain-language errors; anything else gets a short fallback, never raw text.
        return (data && data._status < 500 && typeof data.error === 'string' && data.error.length < 200 && !/[{}<]|exception|sql/i.test(data.error)) ? data.error : fallback;
    }

    function setOffline() {
        var off = navigator.onLine === false;
        show(el.offline, off);
        refreshReadButton();
        el.confirm.disabled = off || busy;
    }

    // ---------- upload ----------
    function addFiles(list) {
        say(el.uploadError, '');
        Array.prototype.forEach.call(list, function (f) {
            if (picked.length >= MAX_PAGES) { say(el.uploadError, 'That is more than ' + MAX_PAGES + ' pages. Pick the first ' + MAX_PAGES + '.'); return; }
            if (TYPES.indexOf(f.type) < 0) { say(el.uploadError, f.name + ' is not a photo or PDF.'); return; }
            if (f.size > MAX_BYTES) { say(el.uploadError, f.name + ' is over 10 MB. Try a smaller photo.'); return; }
            picked.push(f);
        });
        var total = picked.reduce(function (s, f) { return s + f.size; }, 0);
        if (total > MAX_TOTAL) { picked.pop(); say(el.uploadError, 'Those pages are too big together. Try fewer or smaller photos.'); }
        clientKey = ''; // a different set of pages is a different invoice
        renderPages();
    }
    function renderPages() {
        el.pages.textContent = '';
        picked.forEach(function (f, i) {
            var li = document.createElement('li');
            li.className = 'mw-il-page';
            var name = document.createElement('span');
            name.className = 'mw-il-page-name';
            name.textContent = (i + 1) + '. ' + f.name;
            var rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'btn btn-sm btn-link';
            rm.textContent = 'Remove';
            rm.setAttribute('aria-label', 'Remove page ' + (i + 1));
            rm.addEventListener('click', function () { picked.splice(i, 1); clientKey = ''; renderPages(); });
            li.appendChild(name);
            li.appendChild(rm);
            el.pages.appendChild(li);
        });
        refreshReadButton();
    }
    function refreshReadButton() {
        el.read.disabled = picked.length === 0 || busy || navigator.onLine === false;
    }

    function request(method, body, timeoutMs) {
        var ctl = window.AbortController ? new AbortController() : null;
        var timer = ctl ? setTimeout(function () { ctl.abort(); }, timeoutMs || 30000) : null;
        var opts = { method: method, credentials: 'same-origin', headers: { 'X-CSRF-Token': CSRF, 'Accept': 'application/json' } };
        if (body) opts.body = body;
        if (ctl) opts.signal = ctl.signal;
        return fetch(API, opts).then(function (r) {
            return r.json().catch(function () { return { success: false, error: '' }; }).then(function (data) { data._status = r.status; return data; });
        }).then(function (d) { if (timer) clearTimeout(timer); return d; }, function (e) { if (timer) clearTimeout(timer); throw e; });
    }
    function form(fields) {
        var fd = new FormData();
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        fd.append('csrf_token', CSRF);
        return fd;
    }

    function readInvoice() {
        if (busy || !picked.length) return;
        busy = true;
        say(el.uploadError, '');
        if (!clientKey) clientKey = newKey();
        var fd = form({ client_key: clientKey });
        picked.forEach(function (f) { fd.append('pages[]', f, f.name); });
        showOnly('reading');
        request('POST', fd, READ_TIMEOUT_MS).then(function (d) {
            busy = false;
            if (d._status === 401) { toast({ error: 'Please sign in again.' }); showOnly('upload'); return; }
            if (d.success && d.batch) { openBatch(d.batch); return; }
            showOnly('upload');
            say(el.uploadError, plainFail(d, "I couldn't read that one. Try again."));
        }, function () {
            // Timed out or dropped: the same client_key means pressing the button again picks up the same read.
            busy = false;
            showOnly('upload');
            say(el.uploadError, navigator.onLine === false
                ? "You're offline. Connect to send an invoice to Penny."
                : "That took too long. Press Read this invoice again; it won't be read twice.");
        });
    }

    // ---------- review ----------
    function openBatch(b) {
        batch = b;
        if (b.status === 'nothing') { showOnly('nothing'); return; }
        if (b.status === 'failed') {
            showOnly('upload');
            say(el.uploadError, b.error || "I couldn't read that one. Try again.");
            return;
        }
        if (b.status !== 'ready' && b.status !== 'confirmed') {
            // Still being read (a retry caught the first read mid-way): not ready to review yet.
            showOnly('upload');
            say(el.uploadError, 'Penny is still reading this one. Wait a moment, then press Read this invoice again.');
            return;
        }
        if (b.status === 'confirmed') { showDone({ added: 0, already: 0, skipped: 0 }, true); return; }
        renderRows(b);
        showOnly('review');
    }
    function renderRows(b) {
        var rows = b.rows || [];
        el.rows.textContent = '';
        el.count.textContent = plural(rows.length, 'service', 'services');
        var n = b.notes || {}, biz = (n.business || {}), inv = (n.invoice || {});
        var from = [];
        if (biz.name) from.push('From ' + biz.name);
        if (inv.number) from.push('invoice ' + inv.number);
        el.source.textContent = from.join(', ');
        rows.forEach(function (r) {
            var wrap = document.createElement('div');
            wrap.className = 'mw-il-row';
            wrap.setAttribute('data-id', r.id);

            var keepLabel = document.createElement('label');
            keepLabel.className = 'mw-il-keep';
            var keep = document.createElement('input');
            keep.type = 'checkbox';
            keep.checked = true;
            keep.className = 'mw-il-keep-box';
            keep.setAttribute('aria-label', 'Keep ' + (r.name || 'this service'));
            keepLabel.appendChild(keep);

            var name = field('Service', 'text', r.name || '', 'mw-il-name');
            var price = field('Price', 'number', r.price == null ? '' : String(r.price), 'mw-il-price');
            price.input.min = '0'; price.input.step = '0.01'; price.input.setAttribute('inputmode', 'decimal');
            var unit = field('Per', 'text', r.unit || '', 'mw-il-unit');

            wrap.appendChild(keepLabel);
            wrap.appendChild(name.box);
            wrap.appendChild(price.box);
            wrap.appendChild(unit.box);
            if (r.times_seen > 1) {
                var seen = document.createElement('div');
                seen.className = 'mw-il-seen text-muted small';
                seen.textContent = 'On this invoice ' + r.times_seen + ' times. The price is the middle one.';
                wrap.appendChild(seen);
            }
            keep.addEventListener('change', function () { wrap.classList.toggle('mw-il-row-off', !keep.checked); updateConfirm(); });
            el.rows.appendChild(wrap);
        });
        updateConfirm();
    }
    function field(label, type, value, cls) {
        var box = document.createElement('div');
        box.className = 'mw-il-field ' + cls + '-box';
        var l = document.createElement('label');
        l.className = 'small text-muted mb-1';
        l.textContent = label;
        var input = document.createElement('input');
        input.type = type;
        input.className = 'form-control form-control-sm ' + cls;
        input.value = value;
        input.maxLength = 120;
        var id = 'mwIl' + cls + Math.random().toString(36).slice(2, 7);
        input.id = id; l.setAttribute('for', id);
        box.appendChild(l); box.appendChild(input);
        return { box: box, input: input };
    }
    function kept() {
        var out = [];
        Array.prototype.forEach.call(el.rows.querySelectorAll('.mw-il-row'), function (row) {
            if (!row.querySelector('.mw-il-keep-box').checked) return;
            var o = { id: row.getAttribute('data-id') };
            var nm = row.querySelector('.mw-il-name').value.trim();
            var pr = row.querySelector('.mw-il-price').value.trim();
            var un = row.querySelector('.mw-il-unit').value.trim();
            if (nm) o.name = nm;
            if (pr !== '' && !isNaN(parseFloat(pr))) o.price = parseFloat(pr);
            o.unit = un;
            out.push(o);
        });
        return out;
    }
    function updateConfirm() {
        var n = kept().length;
        el.confirm.textContent = n === 0 ? 'Pick at least one' : 'Add ' + n + ' to my services';
        el.confirm.disabled = n === 0 || busy || navigator.onLine === false;
    }

    function confirmKept() {
        var keep = kept();
        if (!batch || !keep.length || busy) return;
        busy = true; updateConfirm(); say(el.confirmError, '');
        request('POST', form({ action: 'confirm', id: String(batch.id), keep: JSON.stringify(keep) }), 30000).then(function (d) {
            busy = false;
            if (d.success) { showDone(d, false); return; }
            updateConfirm();
            say(el.confirmError, plainFail(d, 'Those could not be saved. Try again.'));
        }, function () {
            busy = false; updateConfirm();
            say(el.confirmError, navigator.onLine === false ? "You're offline. Connect to add these." : 'That did not go through. Try again.');
        });
    }
    function discardBatch() {
        if (!batch || busy) return;
        busy = true;
        request('POST', form({ action: 'discard', id: String(batch.id) }), 20000).then(function () {
            busy = false; reset(); loadWaiting();
        }, function () { busy = false; say(el.confirmError, 'That did not go through. Try again.'); });
    }

    function showDone(d, repeat) {
        var added = d.added || 0, already = d.already || 0, skipped = d.skipped || 0;
        el.doneTitle.textContent = repeat ? 'Already added' : (added ? 'Added ' + plural(added, 'service', 'services') : 'Nothing new to add');
        var parts = [];
        if (already) parts.push(plural(already, 'was', 'were') + ' already on your list');
        if (skipped) parts.push(plural(skipped, 'was', 'were') + ' left out');
        el.doneText.textContent = parts.length ? parts.join('; ') + '.' : (repeat ? 'You finished this one earlier.' : 'They are on your Services list now.');
        showOnly('done');
    }

    function reset() {
        picked = []; clientKey = ''; batch = null; el.files.value = '';
        renderPages(); say(el.uploadError, ''); say(el.confirmError, '');
        showOnly('upload');
    }

    // ---------- earlier batches ----------
    function loadWaiting() {
        if (navigator.onLine === false) return;
        request('GET', null, 20000).then(function (d) {
            var list = (d && d.batches) || [];
            el.waitingList.textContent = '';
            list.forEach(function (b) {
                if (b.status !== 'ready') return;
                var li = document.createElement('li');
                li.className = 'mw-il-wait';
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-outline-primary btn-sm';
                var n = (b.rows || []).length;
                var biz = ((b.notes || {}).business || {}).name;
                btn.textContent = (biz ? biz + ': ' : '') + plural(n, 'service', 'services') + ' to review';
                btn.addEventListener('click', function () { openBatch(b); });
                li.appendChild(btn);
                el.waitingList.appendChild(li);
            });
            if (!el.upload.classList.contains('mw-il-hidden')) show(el.waiting, el.waitingList.children.length > 0);
        }, function () { /* quiet: the list is a convenience */ });
    }

    // ---------- wire up ----------
    el.files.addEventListener('change', function () { addFiles(el.files.files); el.files.value = ''; });
    ['dragover', 'dragenter'].forEach(function (ev) {
        el.drop.addEventListener(ev, function (e) { e.preventDefault(); el.drop.classList.add('mw-il-drop-on'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
        el.drop.addEventListener(ev, function (e) { e.preventDefault(); el.drop.classList.remove('mw-il-drop-on'); });
    });
    el.drop.addEventListener('drop', function (e) { if (e.dataTransfer) addFiles(e.dataTransfer.files); });
    el.read.addEventListener('click', readInvoice);
    el.confirm.addEventListener('click', confirmKept);
    el.discard.addEventListener('click', discardBatch);
    el.nothingBack.addEventListener('click', function () { reset(); loadWaiting(); });
    el.doneBack.addEventListener('click', function () { reset(); loadWaiting(); });
    window.addEventListener('online', function () { setOffline(); loadWaiting(); });
    window.addEventListener('offline', setOffline);
    el.rows.addEventListener('input', updateConfirm);

    setOffline();
    showOnly('upload');
    loadWaiting();
})();
