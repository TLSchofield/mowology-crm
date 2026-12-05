#!/usr/bin/env node
// Design-rules walker: the RENDERED half of the button rules in docs/design/buttons/BUTTONS.md.
// Loads the office CRM pages in real Chrome (Ittai design switched on), at desktop and phone width, and measures every
// button in the browser. No model, nothing estimated. The source half is scripts/guardian/rules.py (button-* rules).
//
// Ratchet, like the Guardian rules: existing violations are recorded in scripts/design-rules/baseline.json and may only go DOWN.
//   node scripts/design-rules/check-buttons.mjs              check (exit 0 ok, 1 new violations, 2 NOT RUN)
//   node scripts/design-rules/check-buttons.mjs --baseline   record the current counts
//   node scripts/design-rules/check-buttons.mjs --tighten    lock in improvements (refuses if anything got worse)
//   --base http://localhost:8123                             site to walk (default http://localhost:$LOCAL_SITE_PORT or :8000)
// Login: env DESIGN_RULES_EMAIL / DESIGN_RULES_PASSWORD, else the admin line of scripts/local/.credentials.local.
// Needs playwright-core in ~/.mowology-guardian/node_modules (scripts/guardian/install.sh) and Google Chrome.
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { fileURLToPath } from 'node:url';

// The rule ids this walker enforces. tests/Unit/Docs/ButtonRulesEnforcedTest.php checks every one is mapped from BUTTONS.md.
export const RULE_IDS = ['size', 'flat', 'fill', 'disabled', 'label', 'focus-ring', 'one-filled', 'filled-not-last', 'edge'];

const HERE = path.dirname(fileURLToPath(import.meta.url));
const BASELINE = path.join(HERE, 'baseline.json');
const argv = process.argv.slice(2);
const flag = (n) => argv.includes(n);
const opt = (n, d) => (argv.includes(n) ? argv[argv.indexOf(n) + 1] : d);

// Office pages that need no record id. Add a page here when it ships; the ratchet then holds it.
const PAGES = [
  ['dashboard', '/crm/dashboard_appstack.php'],
  ['schedule', '/crm/jobs/schedule.php'],
  ['quotes', '/crm/quotes/index.php'],
  ['invoices', '/crm/invoices/index.php'],
  ['clients', '/crm/clients_appstack.php'],
  ['settings', '/crm/settings.php'],
  ['users', '/crm/users_appstack.php'],
  ['supplier price lists', '/crm/suppliers/price-lists.php'],
];
const WIDTHS = [1440, 1024, 768, 390];   // the project display sizes (375 is covered by 390: the layout breakpoints are 600 and 1024)

function notRun(why) { console.log('design rules: NOT RUN: ' + why); process.exit(2); }

const base = opt('--base', 'http://localhost:' + (process.env.LOCAL_SITE_PORT || '8000'));
let email = process.env.DESIGN_RULES_EMAIL, password = process.env.DESIGN_RULES_PASSWORD;
if (!email || !password) {
  const f = path.join(HERE, '..', 'local', '.credentials.local');
  if (fs.existsSync(f)) {
    for (const line of fs.readFileSync(f, 'utf8').split('\n')) {
      const p = line.trim().split(/\s+/);
      if (p[0] === 'admin' && p.length >= 3) { email = p[1]; password = p[2]; break; }
    }
  }
}
if (!email || !password) notRun('no login (set DESIGN_RULES_EMAIL and DESIGN_RULES_PASSWORD, or create scripts/local/.credentials.local)');

const home = process.env.GUARDIAN_HOME || path.join(os.homedir(), '.mowology-guardian');
let chromium;
try { chromium = createRequire(path.join(home, 'noop.js'))('playwright-core').chromium; }
catch { notRun('playwright-core is not installed in ' + home + ' (scripts/guardian/install.sh)'); }

// Runs inside the page. Returns { rule: [ {what, detail} ], count } for every broken rule.
function measure() {
  const vis = (el) => { const r = el.getBoundingClientRect(); const c = getComputedStyle(el); return r.width > 0 && r.height > 0 && c.visibility !== 'hidden' && c.display !== 'none'; };
  const name = (el) => ((el.getAttribute('aria-label') || el.textContent || el.title || el.id || el.tagName).trim().replace(/\s+/g, ' ')).slice(0, 40);
  const rgb = (v) => { const s = document.createElement('span'); s.style.color = v; document.body.appendChild(s); const c = getComputedStyle(s).color; s.remove(); return c; };
  const tok = (n) => getComputedStyle(document.body).getPropertyValue(n).trim();
  const brand = rgb(tok('--it-brand') || '#233A5E'), tenant = tok('--it-tenant') ? rgb(tok('--it-tenant')) : '';
  const out = { size: [], flat: [], fill: [], disabled: [], label: [], 'one-filled': [], 'filled-not-last': [], edge: [] };
  // Chrome serialises legacy colours as rgb()/rgba() but colour-mix() and modern syntax as color(srgb r g b / a): read both.
  const parse = (s) => {
    let m = s.match(/rgba?\(([^)]+)\)/);
    if (m) { const p = m[1].split(/[,\s/]+/).filter(Boolean).map((x) => parseFloat(x)); return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 }; }
    m = s.match(/color\(srgb\s+([^)]+)\)/);
    if (m) { const p = m[1].split(/[\s/]+/).filter(Boolean).map((x) => parseFloat(x)); return { r: p[0] * 255, g: p[1] * 255, b: p[2] * 255, a: p.length > 3 ? p[3] : 1 }; }
    return null;
  };
  const over = (fg, bg) => ({ r: fg.a * fg.r + (1 - fg.a) * bg.r, g: fg.a * fg.g + (1 - fg.a) * bg.g, b: fg.a * fg.b + (1 - fg.a) * bg.b, a: 1 });
  const lum = (c) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }; return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b); };
  const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  const bgOf = (el) => { for (let e = el.parentElement; e; e = e.parentElement) { const c = parse(getComputedStyle(e).backgroundColor); if (c && c.a > 0.99) return c; } return { r: 255, g: 255, b: 255, a: 1 }; };
  // One notion of "block" for both the one-filled and the filled-last rules: a modal, else a card, else a form, else the page.
  const block = (b) => b.closest('.modal-content') || b.closest('.card') || b.closest('form') || document.body;
  const w = window.innerWidth;
  const btns = [...document.querySelectorAll('.btn')].filter(vis);
  const isFilled = (b) => /\bbtn-(primary|success|danger)\b|\bmw-btn-(green|primary)\b/.test(b.className);
  const filled = [];
  for (const b of btns) {
    const c = getComputedStyle(b), r = b.getBoundingClientRect();
    const link = b.classList.contains('btn-link');
    const dense = b.classList.contains('btn-sm') || b.classList.contains('btn-xs');
    const off = b.disabled || b.classList.contains('disabled') || b.getAttribute('aria-disabled') === 'true';
    const need = link ? 0 : (w < 1024 ? 48 : (dense ? 36 : 44));
    if (need && r.height < need - 0.5) out.size.push({ what: name(b), detail: Math.round(r.height) + 'px, needs ' + need });
    if (c.boxShadow !== 'none') out.flat.push({ what: name(b), detail: 'box-shadow ' + c.boxShadow.slice(0, 40) });
    if (isFilled(b) && !off) {
      filled.push(b);
      const danger = b.classList.contains('btn-danger');
      const bg = parse(c.backgroundColor), want = parse(brand);
      const same = bg && want && Math.abs(bg.r - want.r) < 1 && Math.abs(bg.g - want.g) < 1 && Math.abs(bg.b - want.b) < 1;
      if (!danger && !same) out.fill.push({ what: name(b), detail: 'fill ' + c.backgroundColor + ', brand is ' + brand });
    } else if (!off && tenant && tenant !== brand && c.backgroundColor === tenant) {
      out.fill.push({ what: name(b), detail: 'tenant colour fill ' + c.backgroundColor });
    }
    if (!off && !isFilled(b) && !link && parseFloat(c.borderTopWidth) > 0) {
      const bc = parse(c.borderTopColor), bg = bgOf(b);
      if (!bc) out.edge.push({ what: name(b), detail: 'border colour not readable: ' + c.borderTopColor });
      else if (bc.a > 0.05) { const r3 = ratio(over(bc, bg), bg); if (r3 < 3) out.edge.push({ what: name(b), detail: 'border ' + c.borderTopColor + ' is ' + r3.toFixed(2) + ':1, needs 3:1' }); }
    }
    if (off && parseFloat(c.opacity) !== 1) out.disabled.push({ what: name(b), detail: 'opacity ' + c.opacity });
    const text = (b.textContent || '').trim();
    if (/^(submit|ok|okay|go|click here)$/i.test(text)) out.label.push({ what: name(b), detail: 'generic label' });
    else if (!text && !b.getAttribute('aria-label') && !b.title && !b.querySelector('img[alt]:not([alt=""])')) out.label.push({ what: b.className.slice(0, 40), detail: 'no accessible name' });
  }
  const groups = new Map();
  for (const b of filled) { const g = block(b); groups.set(g, (groups.get(g) || []).concat(b)); }
  for (const [, list] of groups) if (list.length > 1) out['one-filled'].push({ what: name(list[0]), detail: list.length + ' filled buttons in one block' });
  for (const b of filled) {
    const r = b.getBoundingClientRect();
    const after = [...block(b).querySelectorAll('.btn')].filter((s) => s !== b && vis(s) && !isFilled(s) && !s.classList.contains('btn-link') && Math.abs(s.getBoundingClientRect().top - r.top) < 6 && s.getBoundingClientRect().left > r.left + 1);
    if (after.length) out['filled-not-last'].push({ what: name(b), detail: 'a button sits to its right: ' + name(after[0]) });
  }
  out.count = btns.length;
  return out;
}

// Real keyboard focus: Tab through the page and read the ring on every button reached (by element identity, not by label).
async function focusRings(page) {
  const bad = [];
  await page.keyboard.press('Shift');
  let reached = 0;
  for (let i = 0; i < 150 && reached < 8; i++) {
    await page.keyboard.press('Tab');
    const r = await page.evaluate(() => {
      const e = document.activeElement;
      if (!e || !e.classList || !e.classList.contains('btn') || e.classList.contains('btn-link') || e.dataset.drSeen) return null;
      e.dataset.drSeen = '1';
      const c = getComputedStyle(e);
      return { id: (e.getAttribute('aria-label') || e.textContent || e.className).trim().replace(/\s+/g, ' ').slice(0, 40), style: c.outlineStyle, width: parseFloat(c.outlineWidth), visible: e.matches(':focus-visible') };
    });
    if (!r) continue;
    reached++;
    if (!r.visible || r.style === 'none' || r.width < 2) bad.push({ what: r.id, detail: 'focus ring ' + r.style + ' ' + r.width + 'px' });
  }
  if (!reached && await page.evaluate(() => [...document.querySelectorAll('.btn')].some((b) => !b.disabled && !b.classList.contains('btn-link') && b.getBoundingClientRect().width > 0))) {
    bad.push({ what: 'page', detail: 'no button could be reached with Tab in 150 presses' });
  }
  return bad;
}

// Keys that mean "the walk itself failed", never a rule count. They can never be baselined.
const HARD = ['page-error', 'not-in-shell', 'no-buttons'];
const ABOUT = 'Design-rules ratchet: existing button-rule violations per page and width. Counts may only go DOWN (node scripts/design-rules/check-buttons.mjs --tighten). Never raise a number to make a check pass.';

let browser;
try {
  for (let attempt = 1; !browser; attempt++) {   // a loaded machine sometimes fails the first launch
    try { browser = await chromium.launch({ channel: 'chrome', headless: true }); }
    catch (e) { if (attempt >= 3) throw e; await new Promise((r) => setTimeout(r, 4000)); }
  }
  const ctx = await browser.newContext();
  ctx.setDefaultTimeout(90000); ctx.setDefaultNavigationTimeout(90000);
  // DESIGN_RULES_BLOCK=<file name> drops one stylesheet: the negative control that proves this walker catches a missing button layer.
  const block = process.env.DESIGN_RULES_BLOCK || '';
  await ctx.route('**/*', (route) => {
    const u = new URL(route.request().url());
    if (!['localhost', '127.0.0.1'].includes(u.hostname) || (block && u.pathname.includes(block))) return route.abort();
    return route.continue();
  });
  const page = await ctx.newPage();
  await ctx.addCookies([{ name: 'it_design', value: '1', url: base }]);
  await page.goto(base + '/loginAuth/login.php');
  await page.fill('input[name="email"]', email);
  await page.fill('input[name="password"]', password);
  await page.click('button[type="submit"]');
  await page.waitForLoadState('load');
  if (page.url().includes('login')) { await browser.close(); notRun('login failed for ' + email + ' at ' + base); }

  var result = {}, examples = {};
  for (const [pname, ppath] of PAGES) {
    for (const w of WIDTHS) {
      await page.setViewportSize({ width: w, height: 900 });
      const resp = await page.goto(base + ppath, { waitUntil: 'load' });
      await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});   // late-rendered toolbars are measured too
      await page.waitForTimeout(400);
      const key = pname + '@' + w;
      if (!resp || resp.status() !== 200) { result[key] = { 'page-error': resp ? resp.status() : 0 }; continue; }
      if (!(await page.evaluate(() => document.body.classList.contains('it-shell')))) { result[key] = { 'not-in-shell': 1 }; continue; }
      const m = await page.evaluate(measure);
      if (!m.count) { result[key] = { 'no-buttons': 1 }; continue; }
      m['focus-ring'] = await focusRings(page);
      result[key] = {};
      for (const id of RULE_IDS) if (m[id] && m[id].length) { result[key][id] = m[id].length; (examples[key] = examples[key] || {})[id] = m[id].slice(0, 3); }
    }
  }
  await browser.close();
} catch (e) {
  try { await browser.close(); } catch { /* already closed */ }
  notRun('the browser walk failed: ' + String(e && e.message ? e.message : e).split('\n')[0] + ' (a loaded machine can time out: run it again)');
}

// A page with buttons at some widths but none at others (a collapsed phone layout) is fine; a page with none at ANY width proves nothing and fails.
for (const [pname] of PAGES) {
  const keys = WIDTHS.map((w) => pname + '@' + w);
  const measured = keys.filter((k) => result[k] && !HARD.some((h) => result[k][h]));
  if (measured.length) for (const k of keys) if (result[k] && result[k]['no-buttons']) result[k] = {};
}
const hard = Object.entries(result).flatMap(([key, r]) => Object.keys(r).filter((k) => HARD.includes(k)).map((k) => [key, k, r[k]]));
for (const [key, k, v] of hard) console.log('PAGE ' + k.padEnd(14) + key + ' (' + v + '): the page could not be measured; this is never baselined');

if (flag('--baseline') || flag('--tighten')) {
  if (hard.length) { console.log('refusing to write the baseline: ' + hard.length + ' page(s) could not be measured'); process.exit(1); }
}
if (flag('--baseline')) {
  fs.writeFileSync(BASELINE, JSON.stringify({ _about: ABOUT, counts: result }, null, 1));
  console.log('baseline written for ' + Object.keys(result).length + ' page/width pairs'); process.exit(0);
}
const baseline = fs.existsSync(BASELINE) ? JSON.parse(fs.readFileSync(BASELINE, 'utf8')).counts : {};
const worse = [], better = [];
for (const [key, rules] of Object.entries(result)) {
  for (const [id, n] of Object.entries(rules)) { if (HARD.includes(id)) continue; const b = (baseline[key] || {})[id] || 0; if (n > b) worse.push([key, id, b, n]); }
  for (const [id, b] of Object.entries(baseline[key] || {})) if (((rules)[id] || 0) < b) better.push([key, id, b, (rules[id] || 0)]);
}
if (flag('--tighten')) {
  if (worse.length) { console.log('refusing to tighten: there are new violations'); process.exit(1); }
  fs.writeFileSync(BASELINE, JSON.stringify({ _about: ABOUT, counts: result }, null, 1));
  console.log('tightened: ' + better.length + ' improvement(s) locked in'); process.exit(0);
}
for (const [key, id, b, n] of worse) {
  console.log('RULE ' + id.padEnd(16) + key + ': ' + n + ' (baseline ' + b + ')');
  for (const e of ((examples[key] || {})[id] || [])) console.log('       ' + e.what + ' — ' + e.detail);
}
if (better.length) console.log('note: ' + better.length + ' page/width pair(s) improved; run --tighten to lock it in');
if (worse.length || hard.length) { console.log('design rules: ' + (worse.length + hard.length) + ' problem(s). Fix them; do not raise the baseline.'); process.exit(1); }
console.log('design rules: ok (' + Object.keys(result).length + ' page/width pairs, ' + better.length + ' improved)');
