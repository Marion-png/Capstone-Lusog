// Usage: node scripts/quality/browser-engines-check.cjs <base url> <out dir> [curl cookie jar of a signed-in tester]
// Needs playwright (npm install playwright in a scratch folder, NODE_PATH to it,
// then `npx playwright install firefox webkit`). ISO/IEC 25023 PAd-2-G.
//
// The five browsers the staff use, each on every page: status, signed out,
// JS errors, horizontal page overflow, and content (text, pictures, controls)
// cut off at the right edge or left past it.
//   chrome, edge     the installed browsers, desktop width
//   firefox          Playwright's Gecko build (Firefox's engine), desktop width
//   android-chrome   installed Chrome emulating a Pixel 7 (Blink, touch, phone UA)
//   ios-safari       Playwright's WebKit build emulating an iPhone 14 (Safari's engine)
// The last three run the engines those browsers use, not the browsers or
// devices themselves; a real phone stays the confirmation.
//
// Against a local server (`php artisan serve`, APP_ENV=local) the role pages
// open in a prototype session; against the deployed site give a cookie jar.
const fs = require('fs');
const path = require('path');
const { chromium, firefox, webkit, devices } = require('playwright');

const [base, outDir, jarFile] = process.argv.slice(2);
if (!base || !outDir) {
  console.error('Usage: node browser-engines-check.cjs <base url> <out dir> [cookie jar]');
  process.exit(2);
}

const DESKTOP = { viewport: { width: 1366, height: 768 } };
const BROWSERS = [
  ['chrome', () => chromium.launch({ channel: 'chrome' }), DESKTOP],
  ['edge', () => chromium.launch({ channel: 'msedge' }), DESKTOP],
  ['firefox', () => firefox.launch(), DESKTOP],
  ['android-chrome', () => chromium.launch({ channel: 'chrome' }), devices['Pixel 7']],
  ['ios-safari', () => webkit.launch(), devices['iPhone 14']],
];
const PAGES = [
  'login', 'account-request', 'terms', 'admin-login',
  'dashboard/school-nurse', 'dashboard/student-health-records', 'dashboard/consultation-log',
  'dashboard/medicine-inventory', 'dashboard/school-nurse/consent-forms', 'dashboard/data-visualization',
  'dashboard/class-adviser', 'dashboard/school-head', 'dashboard/feedingcor-dashboard',
];
const PUBLIC = new Set(['login', 'account-request', 'terms', 'admin-login']);

const host = new URL(base).hostname;
const cookies = jarFile ? fs.readFileSync(jarFile, 'utf8').split(/\r?\n/)
  .map(l => l.replace(/^#HttpOnly_/, ''))
  .filter(l => l && !l.startsWith('#'))
  .map(l => l.split('\t'))
  .filter(p => p.length >= 7)
  .map(p => ({ name: p[5], value: p[6], domain: p[0].replace(/^\./, '') || host, path: p[2], secure: p[3] === 'TRUE', httpOnly: true })) : [];

(async () => {
  fs.mkdirSync(outDir, { recursive: true });
  const rows = [];

  for (const [name, launch, options] of BROWSERS) {
    let browser;
    try {
      browser = await launch();
    } catch (e) {
      rows.push({ browser: name, page: '(launch)', status: null, jsErrors: ['could not start: ' + String(e.message).split('\n')[0]], overflowPx: 0, cutCount: 0, cut: [] });
      continue;
    }
    const version = browser.version();

    for (const p of PAGES) {
      const context = await browser.newContext({ ...options });
      if (cookies.length && !PUBLIC.has(p)) await context.addCookies(cookies);
      const page = await context.newPage();
      const errors = [];
      page.on('pageerror', e => errors.push(String(e.message).slice(0, 140)));

      let status = null;
      try {
        const resp = await page.goto(`${base.replace(/\/$/, '')}/${p}`, { waitUntil: 'networkidle', timeout: 90000 });
        status = resp ? resp.status() : null;
      } catch (e) { errors.push('navigation: ' + String(e.message).split('\n')[0].slice(0, 100)); }
      await page.waitForTimeout(400);

      const m = await page.evaluate(() => {
        const vw = window.innerWidth;
        const pageWidth = Math.max(document.documentElement.scrollWidth, document.body ? document.body.scrollWidth : 0);
        const scrolls = el => { for (let a = el.parentElement; a; a = a.parentElement) { const s = getComputedStyle(a); if (/(auto|scroll)/.test(s.overflowX) && a.scrollWidth > a.clientWidth) return true; } return false; };
        // Out of sight on purpose: not displayed, invisible, or moved off the
        // screen by a transform (a closed drawer, a toast waiting to slide in).
        const hiddenAway = el => {
          for (let a = el; a; a = a.parentElement) {
            const s = getComputedStyle(a);
            if (s.visibility === 'hidden' || s.display === 'none' || s.opacity === '0') return true;
            if (s.transform && s.transform !== 'none') { const ar = a.getBoundingClientRect(); if (ar.right <= 0 || ar.left >= vw) return true; }
          }
          return false;
        };
        const CONTROL = 'a[href], button, input, select, textarea, [role="button"], [tabindex]:not([tabindex="-1"])';
        const cut = [];
        for (const el of document.querySelectorAll('body *')) {
          // Content is what a person reads or uses: text and pictures at the
          // leaves, and every control even when it holds only an icon.
          // Decoration marked aria-hidden (background rings) is not content.
          const control = el.matches(CONTROL);
          if (el.children.length && !control) continue;
          if (!control && el.closest('[aria-hidden="true"]')) continue;
          const r = el.getBoundingClientRect();
          if (r.width <= 1 || r.height <= 1 || r.bottom < 0) continue;
          // Cut at the right edge, or past it altogether: out of reach either way.
          if (r.right > vw + 1 && !scrolls(el) && !hiddenAway(el)) {
            const txt = (el.innerText || el.getAttribute('aria-label') || el.tagName).trim().slice(0, 40);
            cut.push(`${el.tagName.toLowerCase()}${el.className && typeof el.className === 'string' ? '.' + el.className.split(' ')[0] : ''} "${txt}"`);
          }
        }
        return { vw, overflow: pageWidth - vw, cut: cut.slice(0, 5), cutCount: cut.length, path: location.pathname };
      });

      await page.screenshot({ path: path.join(outDir, `${name}-${p.replace(/\//g, '-')}.png`) });
      rows.push({ browser: name, version, page: p, status, landed: m.path, signedOut: !PUBLIC.has(p) && /login/.test(m.path),
        width: m.vw, overflowPx: m.overflow, cutCount: m.cutCount, cut: m.cut, jsErrors: errors });
      await context.close();
    }
    await browser.close();
  }

  fs.writeFileSync(path.join(outDir, 'results.json'), JSON.stringify(rows, null, 2));
  const passed = {};
  for (const r of rows) {
    const ok = r.status === 200 && !r.signedOut && r.overflowPx <= 1 && r.cutCount === 0 && r.jsErrors.length === 0;
    passed[r.browser] = (passed[r.browser] ?? true) && ok;
    console.log([ok ? 'PASS' : 'FAIL', r.browser, r.page, r.status, r.signedOut ? 'SIGNED-OUT' : '', 'overflow=' + r.overflowPx, 'cut=' + r.cutCount, (r.cut || []).join(' | '), r.jsErrors.join(' | ')].join('  '));
  }
  const names = Object.keys(passed);
  const a = names.filter(n => passed[n]).length;
  console.log(`\nPAd-2-G: ${a} / ${names.length} browsers pass every page (${names.map(n => `${n} ${passed[n] ? 'pass' : 'FAIL'}`).join(', ')})`);
})().catch(e => { console.error(e); process.exit(1); });
