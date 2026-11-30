/**
 * Mowology — Offline Receipt Queue
 * ──────────────────────────────────
 * Uses IndexedDB to queue receipt photos when the device is offline.
 * Automatically syncs via Background Sync API when connectivity restores.
 * Falls back to manual retry if Background Sync is not supported.
 *
 * Database: mowology-receipts  (version 1)
 * Store:    pending-receipts   (keyPath: id, autoIncrement)
 *
 * Each record: { id, blob, lat, lng, csrf, jobId, timestamp }
 *
 * Usage:
 *   OfflineReceipts.init()           — open DB, set up listeners
 *   OfflineReceipts.queue(file, lat, lng, csrf, jobId)  — save to IDB + register sync
 *   OfflineReceipts.getPendingCount() — returns Promise<number>
 *   OfflineReceipts.syncNow()        — manually trigger upload of all pending
 */
(function() {
    'use strict';

    var DB_NAME    = 'mowology-receipts';
    var DB_VERSION = 1;
    var STORE_NAME = 'pending-receipts';
    var db = null;
    var _storeHealed = false;
    var _isSyncing = false; // re-entrancy guard — prevents syncNow ↔ updatePendingBadge infinite loop

    /**
     * Open / create the IndexedDB database.
     * Returns a Promise<IDBDatabase>.
     */
    function openDB() {
        return new Promise(function(resolve, reject) {
            if (db) { resolve(db); return; }
            if (!window.indexedDB) { reject(new Error('IndexedDB not supported')); return; }

            var request = indexedDB.open(DB_NAME, DB_VERSION);

            request.onupgradeneeded = function(e) {
                var database = e.target.result;
                if (!database.objectStoreNames.contains(STORE_NAME)) {
                    database.createObjectStore(STORE_NAME, { keyPath: 'id', autoIncrement: true });
                }
            };

            request.onsuccess = function(e) {
                var opened = e.target.result;
                if (!opened.objectStoreNames.contains(STORE_NAME)) {
                    // A store-less DB at version 1 — older mw-sync-status.js opened this name with no
                    // version and so CREATED it empty; onupgradeneeded never runs again at v1 and every
                    // transaction threw "One of the specified object stores was not found". It holds
                    // nothing, so drop it and open again (once).
                    opened.close();
                    if (_storeHealed) { reject(new Error('IndexedDB store missing')); return; }
                    _storeHealed = true;
                    var del = indexedDB.deleteDatabase(DB_NAME);
                    del.onsuccess = function () { openDB().then(resolve, reject); };
                    del.onerror = del.onblocked = function () { reject(new Error('IndexedDB store missing')); };
                    return;
                }
                db = opened;
                resolve(db);
            };

            request.onerror = function() {
                reject(new Error('Failed to open IndexedDB'));
            };
        });
    }

    /**
     * Queue a receipt photo for later upload.
     * @param {File|Blob} file  — the receipt image
     * @param {number|null} lat — GPS latitude
     * @param {number|null} lng — GPS longitude
     * @param {string} csrf     — CSRF token
     * @param {number|null} jobId — job to link the receipt to, if one was selected before going offline
     * @param {number|null} capturedAt — when the photo was taken (epoch ms; the camera file's own time). Sent as captured_at so
     *        a receipt that waits in this queue still carries the real purchase time for the at-purchase location check.
     * @returns {Promise<number>} — the stored record ID
     */
    function queue(file, lat, lng, csrf, jobId, capturedAt) {
        return openDB().then(function(database) {
            return new Promise(function(resolve, reject) {
                var tx = database.transaction(STORE_NAME, 'readwrite');
                var store = tx.objectStore(STORE_NAME);

                var record = {
                    blob: file,
                    lat: lat || null,
                    lng: lng || null,
                    csrf: csrf || '',
                    jobId: jobId || null,
                    capturedAt: capturedAt || null,
                    timestamp: Date.now()
                };

                var req = store.add(record);
                req.onsuccess = function() {
                    resolve(req.result);
                };
                req.onerror = function() {
                    reject(new Error('Failed to queue receipt'));
                };

                tx.oncomplete = function() {
                    // Register for background sync if supported
                    registerSync();
                    // Update the offline indicator
                    updatePendingBadge();
                };
            });
        });
    }

    /**
     * Get count of pending receipts.
     * @returns {Promise<number>}
     */
    function getPendingCount() {
        return openDB().then(function(database) {
            return new Promise(function(resolve) {
                var tx = database.transaction(STORE_NAME, 'readonly');
                var store = tx.objectStore(STORE_NAME);
                var countReq = store.count();
                countReq.onsuccess = function() {
                    resolve(countReq.result);
                };
                countReq.onerror = function() {
                    resolve(0);
                };
            });
        }).catch(function() {
            return 0;
        });
    }

    /**
     * Register a background sync tag so the service worker
     * retries uploads when the device comes back online.
     */
    function registerSync() {
        if ('serviceWorker' in navigator && 'SyncManager' in window) {
            navigator.serviceWorker.ready.then(function(reg) {
                return reg.sync.register('receipt-upload');
            }).catch(function() {
                // Background sync not available — manual fallback
            });
        }
    }

    /**
     * Manually upload all pending receipts (fallback when Background Sync unavailable).
     * @returns {Promise<{uploaded: number, failed: number}>}
     */
    function syncNow() {
        // Bug #1 fix: guard against re-entrant calls from updatePendingBadge()
        if (_isSyncing) return Promise.resolve({ uploaded: 0, failed: 0 });
        _isSyncing = true;
        return openDB().then(function(database) {
            return new Promise(function(resolve) {
                var tx = database.transaction(STORE_NAME, 'readonly');
                var store = tx.objectStore(STORE_NAME);
                var getAll = store.getAll();

                getAll.onsuccess = function() {
                    var receipts = getAll.result || [];
                    if (!receipts.length) {
                        _isSyncing = false;
                        resolve({ uploaded: 0, failed: 0 });
                        return;
                    }

                    var uploaded = 0;
                    var failed = 0;
                    var chain = Promise.resolve();

                    receipts.forEach(function(receipt) {
                        chain = chain.then(function() {
                            return uploadOne(receipt).then(function(ok) {
                                if (ok) {
                                    uploaded++;
                                    return deleteRecord(receipt.id);
                                } else {
                                    failed++;
                                }
                            });
                        });
                    });

                    chain.then(function() {
                        _isSyncing = false;
                        if (uploaded > 0) {
                            // At least one succeeded — refresh badge (may re-sync any remaining)
                            updatePendingBadge();
                        } else {
                            // All failed — update count display only; don't re-trigger sync
                            // to avoid a tight retry loop when the server is unreachable.
                            getPendingCount().then(function(count) {
                                var badge = document.getElementById('mw-offline-pending-count');
                                if (badge) badge.textContent = count;
                            });
                        }
                        resolve({ uploaded: uploaded, failed: failed });
                    });
                };

                getAll.onerror = function() {
                    _isSyncing = false;
                    resolve({ uploaded: 0, failed: 0 });
                };
            });
        }).catch(function() {
            _isSyncing = false;
            return { uploaded: 0, failed: 0 };
        });
    }

    /**
     * Upload a single receipt record to the intake API.
     * @param {object} receipt — record from IndexedDB
     * @returns {Promise<boolean>} — true if upload succeeded
     */
    function uploadOne(receipt) {
        // A receipt leaves the queue only when its expense exists (Codex review 2026-10-14: it was
        // deleted after the photo upload even when the expense save failed — the receipt was lost).
        // The photo upload's answer is kept on the record, so a retry only re-tries the expense; the
        // server answers "already saved" for a photo that already has one.
        return freshCsrf(receipt).then(function(csrf) {
            var intakeStep = receipt.intake
                ? Promise.resolve(receipt.intake)
                : postIntake(receipt, csrf).then(function(intake) {
                      if (intake && intake.success && intake.media_id) {
                          return updateRecord(receipt.id, { intake: intake }).then(function() { return intake; });
                      }
                      return null;
                  });
            return intakeStep.then(function(intake) {
                if (!intake) return false;
                return createDraftFromIntake(intake, receipt, csrf);
            });
        }).catch(function() { return false; });
    }

    /** The page's live token, else a fresh one from the server — a stored token goes stale. */
    function freshCsrf(receipt) {
        if (typeof window.CSRF === 'string' && window.CSRF) return Promise.resolve(window.CSRF);
        return fetch('/crm/api/get-csrf.php', { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(d) { return (d && d.token) || receipt.csrf || ''; })
            .catch(function() { return receipt.csrf || ''; });
    }

    function postIntake(receipt, csrf) {
        var formData = new FormData();
        formData.append('receipt_photo', receipt.blob, 'receipt.jpg');
        formData.append('csrf_token', csrf);
        if (receipt.lat) formData.append('lat', receipt.lat);
        if (receipt.lng) formData.append('lng', receipt.lng);
        if (receipt.jobId) formData.append('job_id', receipt.jobId);
        var shutter = receipt.capturedAt || receipt.timestamp;   // older queued records have only the time they were queued
        if (shutter) formData.append('captured_at', String(shutter));
        return fetch('/crm/api/receipt-intake.php', { method: 'POST', body: formData })
            .then(function(r) { return r.ok ? r.json() : null; })
            .catch(function() { return null; });
    }

    /** Merge fields into a queued record. */
    function updateRecord(id, fields) {
        return openDB().then(function(database) {
            return new Promise(function(resolve) {
                var tx = database.transaction(STORE_NAME, 'readwrite');
                var store = tx.objectStore(STORE_NAME);
                var get = store.get(id);
                get.onsuccess = function() {
                    var rec = get.result;
                    if (rec) { Object.keys(fields).forEach(function(k) { rec[k] = fields[k]; }); store.put(rec); }
                };
                tx.oncomplete = function() { resolve(); };
                tx.onerror = function() { resolve(); };
            });
        }).catch(function() {});
    }

    /**
     * Create a draft expense from a replayed intake result — mirrors the fields the
     * mobile review card would have sent, minus any human corrections.
     * @param {object} intake — receipt-intake.php JSON
     * @param {object} receipt — queued record (lat/lng/jobId)
     * @param {string} csrf
     * @returns {Promise<boolean>} true once the expense exists
     */
    function createDraftFromIntake(intake, receipt, csrf) {
        if (!intake || !intake.success || !intake.media_id) return Promise.resolve(false);
        var p = intake.parsed || {};
        var s = intake.suggestions || {};
        var total = parseFloat(p.total) || 0;
        var gst   = parseFloat(p.gst) || 0;
        var pst   = parseFloat(p.pst) || 0;
        var sub   = parseFloat(p.subtotal) || (total > 0 ? Math.max(0, total - gst - pst) : 0);
        var date  = /^\d{4}-\d{2}-\d{2}$/.test(p.date || '') ? p.date : new Date().toISOString().slice(0, 10);

        var payload = {
            action: 'create',
            csrf_token: csrf,
            expense_date: date,
            vendor_id: s.vendor_id || null,
            vendor_name_raw: s.vendor_name || p.vendor_hint || '',
            payment_method: p.payment_method || '',
            amount: sub.toFixed(2),
            gst_amount: gst.toFixed(2),
            pst_amount: pst.toFixed(2),
            total: total.toFixed(2),
            accounting_category: s.accounting_category || '',
            job_id: receipt.jobId || null,
            description: 'Auto-saved from offline queue — please review',
            receipt_media_id: intake.media_id,
            receipt_lat: receipt.lat || null,
            receipt_lng: receipt.lng || null,
            raw_ocr_json: intake.ocr_text || null,
            ocr_parsed: intake.parsed ? JSON.stringify(intake.parsed) : null,
            status: 'pending_approval',
            line_items_source: p.line_items_source || null,
            line_items: (p.line_items || []).map(function(item) {
                return {
                    name: item.name || 'Unknown Item',
                    ocr_name: item.ocr_name || item.name || '',
                    quantity: item.quantity || 1,
                    unit_price: item.unit_price || null,
                    line_total: item.line_total || item.amount || 0,
                    sku_raw: item.sku_raw || null,
                    product_id: item.product_id || null
                };
            })
        };

        return fetch('/crm/api/expenses.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        }).then(function(r) { return r.json(); }).then(function(d) {
            if (!d || !d.success) {
                console.warn('[offline-receipts] receipt uploaded but the expense did not save — kept, will retry:', d && d.error);
                return false;
            }
            return true;   // created, or "already saved" for this photo
        }).catch(function(e) {
            console.warn('[offline-receipts] expense save error — kept, will retry', e);
            return false;
        });
    }

    /**
     * Delete a single record from the pending store.
     * @param {number} id
     * @returns {Promise<void>}
     */
    function deleteRecord(id) {
        return openDB().then(function(database) {
            return new Promise(function(resolve) {
                var tx = database.transaction(STORE_NAME, 'readwrite');
                tx.objectStore(STORE_NAME).delete(id);
                tx.oncomplete = function() { resolve(); };
                tx.onerror = function() { resolve(); };
            });
        });
    }

    /**
     * Update the offline pending badge in the UI.
     * Called after queue/sync operations and on online/offline events.
     */
    function updatePendingBadge() {
        getPendingCount().then(function(count) {
            var banner = document.getElementById('mw-offline-banner');
            var badge = document.getElementById('mw-offline-pending-count');

            if (count > 0) {
                if (badge) badge.textContent = count;
                // Show banner even when online if there are pending items
                if (banner && !isOnline()) {
                    banner.style.display = 'flex';
                } else if (banner && isOnline() && count > 0) {
                    // Online but still has pending — trigger sync
                    banner.style.display = 'flex';
                    banner.classList.add('mw-offline-syncing');
                    var bannerText = banner.querySelector('.mw-offline-text');
                    if (bannerText) bannerText.textContent = 'Syncing ' + count + ' receipt(s)...';
                    syncNow().then(function(result) {
                        if (result.uploaded > 0) {
                            if (bannerText) bannerText.textContent = result.uploaded + ' receipt(s) synced!';
                            banner.classList.remove('mw-offline-syncing');
                            banner.classList.add('mw-offline-success');
                            setTimeout(function() {
                                banner.style.display = 'none';
                                banner.classList.remove('mw-offline-success');
                            }, 3000);
                            // Reload expenses list to show synced items
                            if (typeof loadExpenses === 'function') loadExpenses();
                        }
                    });
                }
            } else {
                if (banner && isOnline()) {
                    banner.style.display = 'none';
                }
            }
        });
    }

    /**
     * Returns true if the device appears to be online.
     * Prefers MwNative.network.isOnline (Capacitor Network plugin — reliable on Android)
     * over navigator.onLine which is unreliable in Android WebView.
     */
    function isOnline() {
        if (window.MwNative && typeof window.MwNative.network === 'object') {
            return window.MwNative.network.isOnline !== false;
        }
        return navigator.onLine !== false;
    }

    /**
     * Initialize: open DB, attach online/offline listeners,
     * listen for service worker sync messages.
     *
     * iOS PWA note: Background Sync API is not supported on iOS Safari/PWA.
     * Android Capacitor note: navigator.onLine is unreliable in WebView; use
     * MwNative.network.onStatusChange() instead (bridged below).
     * We compensate by triggering syncNow() on:
     *   - window 'online' event (browser / iOS PWA)
     *   - MwNative.network.onStatusChange (Android Capacitor)
     *   - document 'visibilitychange' (app foregrounded — all platforms)
     *   - window 'focus' (desktop + some mobile browsers)
     * This ensures pending receipts are uploaded as soon as the device has
     * connectivity and the user returns to the app, even without a service worker.
     */
    function init() {
        openDB().catch(function() {
            // IndexedDB not available — offline receipts disabled
        });

        // ── Online / Offline events (browser / iOS PWA) ──
        // AbortController so all listeners unbind on pagehide (D5).
        var _orAbort = new AbortController();
        var _orSig = { signal: _orAbort.signal };

        window.addEventListener('online', function() {
            var banner = document.getElementById('mw-offline-banner');
            if (banner) {
                banner.classList.remove('mw-offline-offline');
                banner.classList.add('mw-offline-syncing');
            }
            // Auto-sync pending receipts when connectivity restored
            updatePendingBadge();
        }, _orSig);

        window.addEventListener('offline', function() {
            var banner = document.getElementById('mw-offline-banner');
            if (banner) {
                banner.style.display = 'flex';
                banner.classList.add('mw-offline-offline');
                banner.classList.remove('mw-offline-syncing', 'mw-offline-success');
                var bannerText = banner.querySelector('.mw-offline-text');
                if (bannerText) {
                    getPendingCount().then(function(count) {
                        bannerText.textContent = count > 0
                            ? 'Offline — ' + count + ' receipt(s) pending'
                            : 'Offline — receipts will queue automatically';
                    });
                }
            }
        }, _orSig);

        window.addEventListener('pagehide', function () {
            try { _orAbort.abort(); } catch (e) { /* ignore */ }
        }, { once: true });

        // ── Android Capacitor: bridge MwNative.network → sync trigger ──
        // navigator.onLine is unreliable in Android WebView; the Capacitor Network
        // plugin fires MwNative.network.onStatusChange() reliably instead.
        // capacitor-bridge.js loads before this script, but MwNative.network.init()
        // runs synchronously so onStatusChange is safe to call here.
        if (window.MwNative && window.MwNative.network) {
            window.MwNative.network.onStatusChange(function(connected) {
                var banner = document.getElementById('mw-offline-banner');
                if (connected) {
                    if (banner) {
                        banner.classList.remove('mw-offline-offline');
                        banner.classList.add('mw-offline-syncing');
                    }
                    updatePendingBadge(); // will trigger syncNow() if pending items exist
                } else {
                    if (banner) {
                        banner.style.display = 'flex';
                        banner.classList.add('mw-offline-offline');
                        banner.classList.remove('mw-offline-syncing', 'mw-offline-success');
                        var bannerText = banner.querySelector('.mw-offline-text');
                        if (bannerText) {
                            getPendingCount().then(function(count) {
                                bannerText.textContent = count > 0
                                    ? 'Offline — ' + count + ' receipt(s) pending'
                                    : 'Offline — receipts will queue automatically';
                            });
                        }
                    }
                }
            });
        }

        // ── iOS PWA / Android: sync when app is foregrounded ──
        // visibilitychange fires when the user switches back to the app.
        document.addEventListener('visibilitychange', function() {
            if (document.visibilityState === 'visible' && isOnline()) {
                getPendingCount().then(function(count) {
                    if (count > 0) {
                        updatePendingBadge(); // Will trigger syncNow() if online + pending
                    }
                });
            }
        });

        // ── Additional fallback: window focus (desktop + some mobile browsers) ──
        window.addEventListener('focus', function() {
            if (isOnline()) {
                getPendingCount().then(function(count) {
                    if (count > 0) {
                        updatePendingBadge();
                    }
                });
            }
        });

        // ── Listen for service worker sync completion messages ──
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.addEventListener('message', function(e) {
                if (e.data && e.data.type === 'receipts-synced') {
                    updatePendingBadge();
                    // Reload the expense list to show synced receipts
                    if (typeof loadExpenses === 'function') loadExpenses();
                }
            });
        }

        // Initial badge update on page load
        updatePendingBadge();
    }

    // ── Public API ──
    window.OfflineReceipts = {
        init: init,
        queue: queue,
        remove: deleteRecord,
        getPendingCount: getPendingCount,
        syncNow: syncNow,
        updatePendingBadge: updatePendingBadge
    };

})();
