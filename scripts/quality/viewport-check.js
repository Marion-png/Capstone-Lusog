// Usage: node scripts/quality/viewport-check.js <curl cookie jar of a signed-in tester> <out dir>
// Needs puppeteer-core (npm install puppeteer-core in a scratch folder, NODE_PATH to it). PAd-1-G, PAd-2-G.
// For each browser x width x page: status, redirected to sign-in, JS errors,
// horizontal page overflow, visible content cut off at the right edge.
const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const [jarFile, outDir] = process.argv.slice(2);
const BASE = 'https://sigla-web.up.railway.app';
const BROWSERS = {
  chrome: 'C:/Program Files/Google/Chrome/Application/chrome.exe',
  edge: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
};
const WIDTHS = [[360, 800, 'phone', true], [768, 1024, 'tablet', true], [1366, 768, 'desktop', false]];
const PAGES = [
  ['login', false], ['account-request', false], ['terms', false], ['admin-login', false],
  ['dashboard/school-nurse', true], ['dashboard/student-health-records', true], ['dashboard/consultation-log', true],
  ['dashboard/medicine-inventory', true], ['dashboard/school-nurse/consent-forms', true],
];

const cookies = fs.readFileSync(jarFile, 'utf8').split(/\r?\n/)
  .map(l => l.replace(/^#HttpOnly_/, ''))
  .filter(l => l && !l.startsWith('#'))
  .map(l => l.split('\t'))
  .filter(p => p.length >= 7)
  .map(p => ({ name: p[5], value: p[6], domain: p[0].replace(/^\./, ''), path: p[2], secure: p[3] === 'TRUE', httpOnly: true }));

(async () => {
  fs.mkdirSync(outDir, { recursive: true });
  const rows = [];
  for (const [bname, exe] of Object.entries(BROWSERS)) {
    const browser = await puppeteer.launch({ executablePath: exe, headless: true, args: ['--no-sandbox'] });
    const version = await browser.version();
    for (const [w, h, label, mobile] of WIDTHS) {
      for (const [p, signed] of PAGES) {
        const ctx = await browser.createBrowserContext();
        const page = await ctx.newPage();
        if (signed) await page.setCookie(...cookies);
        await page.setViewport({ width: w, height: h, isMobile: mobile, hasTouch: mobile, deviceScaleFactor: 1 });
        const errors = [];
        page.on('pageerror', e => errors.push(String(e.message).slice(0, 120)));
        let status = null;
        try {
          const resp = await page.goto(`${BASE}/${p}`, { waitUntil: 'networkidle2', timeout: 60000 });
          status = resp ? resp.status() : null;
        } catch (e) { errors.push('navigation: ' + e.message.slice(0, 80)); }
        await new Promise(r => setTimeout(r, 400));
        const m = await page.evaluate(() => {
          const vw = window.innerWidth;
          const pageWidth = Math.max(document.documentElement.scrollWidth, document.body ? document.body.scrollWidth : 0);
          const scrolls = el => { for (let a = el.parentElement; a; a = a.parentElement) { const s = getComputedStyle(a); if (/(auto|scroll)/.test(s.overflowX) && a.scrollWidth > a.clientWidth) return true; } return false; };
          const hiddenAway = el => { for (let a = el; a; a = a.parentElement) { const s = getComputedStyle(a); if (s.visibility === 'hidden' || s.display === 'none' || (s.transform && s.transform !== 'none' && a.getBoundingClientRect().right <= 0)) return true; } return false; };
          const cut = [];
          for (const el of document.querySelectorAll('body *')) {
            if (el.children.length) continue;                       // leaves only
            const r = el.getBoundingClientRect();
            if (!r.width || !r.height || r.bottom < 0) continue;
            if (r.right > vw + 1 && r.left < vw && !scrolls(el) && !hiddenAway(el)) {
              const txt = (el.innerText || el.getAttribute('aria-label') || el.tagName).trim().slice(0, 40);
              cut.push(`${el.tagName.toLowerCase()}${el.className && typeof el.className === 'string' ? '.' + el.className.split(' ')[0] : ''} "${txt}"`);
            }
          }
          return { vw, pageWidth, overflow: pageWidth - vw, cut: cut.slice(0, 5), cutCount: cut.length, path: location.pathname };
        });
        const shot = path.join(outDir, `${bname}-${label}-${p.replace(/\//g, '-')}.png`);
        await page.screenshot({ path: shot, fullPage: false });
        rows.push({ browser: bname, version, width: w, label, page: p, status, landed: m.path, signedOut: signed && /login/.test(m.path),
          overflowPx: m.overflow, cutCount: m.cutCount, cut: m.cut, jsErrors: errors });
        await ctx.close();
      }
    }
    await browser.close();
  }
  fs.writeFileSync(path.join(outDir, 'results.json'), JSON.stringify(rows, null, 2));
  for (const r of rows) {
    const ok = r.status === 200 && !r.signedOut && r.overflowPx <= 1 && r.cutCount === 0 && r.jsErrors.length === 0;
    console.log([ok ? 'PASS' : 'FAIL', r.browser, r.label, r.page, r.status, r.signedOut ? 'SIGNED-OUT' : '', 'overflow=' + r.overflowPx, 'cut=' + r.cutCount, r.cut.join(' | '), r.jsErrors.join(' | ')].join('  '));
  }
})().catch(e => { console.error(e); process.exit(1); });
