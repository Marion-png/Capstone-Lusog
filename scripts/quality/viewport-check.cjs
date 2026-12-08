// Usage: node scripts/quality/viewport-check.cjs <base url> <out dir> [curl cookie jar of a signed-in tester]
// Needs playwright (npm install playwright in a scratch folder, NODE_PATH to it). ISO/IEC 25023 PAd-1-G.
//
// Device sizes: every page at phone (360 px), tablet (768 px) and desktop
// (1,366 px) width, in the installed Chrome and Edge. A page passes a size when
//   - it loads (200, still signed in, no script errors),
//   - it fits: no sideways scroll and nothing cut off at the right edge,
//   - it can be navigated: on a signed-in page every link of the side menu
//     can be reached. On a desktop the menu is on screen; on a tablet or
//     phone the menu button opens it, every link then sits on screen, and
//     Escape closes it again. A page with no menu at any size is left by the
//     link in its header, which must then be on screen.
// A size is met when every page passes it in both browsers.
//
// Against a local server (APP_ENV=local) the role pages open in a prototype
// session; against the deployed site give a cookie jar (one role's pages).
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const [base, outDir, jarFile] = process.argv.slice(2);
if (!base || !outDir) {
  console.error('Usage: node viewport-check.cjs <base url> <out dir> [cookie jar]');
  process.exit(2);
}

const BROWSERS = [['chrome', 'chrome'], ['edge', 'msedge']];
const SIZES = [
  ['phone', { viewport: { width: 360, height: 800 }, isMobile: true, hasTouch: true }],
  ['tablet', { viewport: { width: 768, height: 1024 }, isMobile: true, hasTouch: true }],
  ['desktop', { viewport: { width: 1366, height: 768 } }],
];
const PUBLIC = ['login', 'account-request', 'terms', 'admin-login'];
const SIGNED_IN = [
  'dashboard/school-nurse', 'dashboard/student-health-records', 'dashboard/consultation-log',
  'dashboard/medicine-inventory', 'dashboard/school-nurse/consent-forms', 'dashboard/school-nurse/deworming',
  'dashboard/clinic-staff', 'dashboard/clinic-teacher', 'dashboard/class-adviser',
  'dashboard/school-head', 'dashboard/feedingcor-dashboard', 'dashboard/system-admin',
];
// ONLY=page,page re-checks a few pages; the figure for PAd-1-G is from a full run.
const PAGES = [...PUBLIC, ...SIGNED_IN].filter(p => !process.env.ONLY || process.env.ONLY.split(',').includes(p));

const host = new URL(base).hostname;
const cookies = jarFile ? fs.readFileSync(jarFile, 'utf8').split(/\r?\n/)
  .map(l => l.replace(/^#HttpOnly_/, ''))
  .filter(l => l && !l.startsWith('#'))
  .map(l => l.split('\t'))
  .filter(p => p.length >= 7)
  .map(p => ({ name: p[5], value: p[6], domain: p[0].replace(/^\./, '') || host, path: p[2], secure: p[3] === 'TRUE', httpOnly: true })) : [];

// Fit: sideways scroll and content cut at (or past) the right edge.
function measureFit() {
  const vw = window.innerWidth;
  const pageWidth = Math.max(document.documentElement.scrollWidth, document.body ? document.body.scrollWidth : 0);
  const scrolls = el => { for (let a = el.parentElement; a; a = a.parentElement) { const s = getComputedStyle(a); if (/(auto|scroll)/.test(s.overflowX) && a.scrollWidth > a.clientWidth) return true; } return false; };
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
    const control = el.matches(CONTROL);
    if (el.children.length && !control) continue;
    if (!control && el.closest('[aria-hidden="true"]')) continue;
    const r = el.getBoundingClientRect();
    if (r.width <= 1 || r.height <= 1 || r.bottom < 0) continue;
    if (r.right > vw + 1 && !scrolls(el) && !hiddenAway(el)) {
      const txt = (el.innerText || el.getAttribute('aria-label') || el.tagName).trim().slice(0, 40);
      cut.push(`${el.tagName.toLowerCase()}${el.className && typeof el.className === 'string' ? '.' + el.className.split(' ')[0] : ''} "${txt}"`);
    }
  }
  return { vw, overflow: pageWidth - vw, cut: cut.slice(0, 5), cutCount: cut.length, path: location.pathname };
}

// The side menu's links, each either reachable (shown, inside the screen's
// width) or not. The menu itself scrolls, so a link below the fold counts.
function measureRail() {
  const vw = window.innerWidth;
  const rail = document.querySelector('aside[data-rail]');
  const shown = el => { for (let a = el; a; a = a.parentElement) { const s = getComputedStyle(a); if (s.display === 'none' || s.visibility === 'hidden' || s.opacity === '0') return false; } return true; };
  if (!rail) {
    // A page without a menu at any size (the nurse's Consent Forms) is left
    // by the link in its header, so that link must be on screen.
    const back = [...document.querySelectorAll('header a[href]')].find(a => { const r = a.getBoundingClientRect(); return shown(a) && r.width >= 1 && r.left >= -1 && r.right <= vw + 1 && r.top >= -1; });
    return { rail: false, backLink: back ? back.innerText.trim().slice(0, 30) : null };
  }
  const rr = rail.getBoundingClientRect();
  const links = [...rail.querySelectorAll('a[href]')];
  const unreachable = links.filter(a => { const r = a.getBoundingClientRect(); return !shown(a) || r.width < 1 || r.left < -1 || r.right > vw + 1; })
    .map(a => (a.innerText || a.getAttribute('title') || a.getAttribute('href')).trim().slice(0, 30));
  const button = document.querySelector('.rail-menu-btn');
  let buttonReachable = false;
  if (button) { const b = button.getBoundingClientRect(); buttonReachable = shown(button) && b.width >= 24 && b.left >= -1 && b.right <= vw + 1 && b.top >= -1; }
  return { rail: true, railOnScreen: shown(rail) && rr.left >= -1 && rr.right <= vw + 1, links: links.length, unreachable, button: !!button, buttonReachable,
    expanded: button ? button.getAttribute('aria-expanded') : null };
}

(async () => {
  fs.mkdirSync(outDir, { recursive: true });
  const rows = [];

  for (const [name, channel] of BROWSERS) {
    let browser;
    try { browser = await chromium.launch({ channel }); } catch (e) {
      for (const [size] of SIZES) rows.push({ browser: name, size, page: '(launch)', status: null, jsErrors: ['could not start: ' + String(e.message).split('\n')[0]], overflowPx: 0, cutCount: 0, cut: [], nav: null });
      continue;
    }
    const version = browser.version();

    for (const [size, options] of SIZES) {
      const narrow = options.viewport.width <= 900;
      for (const p of PAGES) {
        const signedIn = SIGNED_IN.includes(p);
        const context = await browser.newContext({ ...options });
        if (cookies.length && signedIn) await context.addCookies(cookies);
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(String(e.message).slice(0, 140)));

        let status = null;
        try {
          const resp = await page.goto(`${base.replace(/\/$/, '')}/${p}`, { waitUntil: 'networkidle', timeout: 120000 });
          status = resp ? resp.status() : null;
        } catch (e) { errors.push('navigation: ' + String(e.message).split('\n')[0].slice(0, 100)); }
        await page.waitForTimeout(400);

        const fit = await page.evaluate(measureFit);
        const shot = `${name}-${size}-${p.replace(/\//g, '-')}`;
        await page.screenshot({ path: path.join(outDir, `${shot}.png`) });

        // Navigation, signed-in pages only (the public pages have no menu).
        let nav = null;
        if (signedIn) {
          const closed = await page.evaluate(measureRail);
          nav = { closed };
          if (!closed.rail) {
            nav.ok = !!closed.backLink;
            nav.why = closed.backLink ? null : 'no side menu and no header link on screen';
            nav.via = closed.backLink ? `header link "${closed.backLink}"` : null;
          } else if (!narrow) {
            nav.ok = closed.railOnScreen && closed.unreachable.length === 0;
            if (!nav.ok) nav.why = closed.railOnScreen ? 'links off screen: ' + closed.unreachable.join(', ') : 'menu not on screen';
          } else if (!closed.button || !closed.buttonReachable) {
            nav.ok = false; nav.why = closed.button ? 'menu button off screen' : 'no menu button';
          } else {
            await page.click('.rail-menu-btn');
            await page.waitForTimeout(450);
            const open = await page.evaluate(measureRail);
            await page.screenshot({ path: path.join(outDir, `${shot}-menu.png`) });
            await page.keyboard.press('Escape');
            await page.waitForTimeout(450);
            const shut = await page.evaluate(measureRail);
            nav.open = open; nav.shut = shut;
            nav.ok = open.railOnScreen && open.links > 0 && open.unreachable.length === 0 && open.expanded === 'true'
              && !shut.railOnScreen && shut.expanded === 'false';
            if (!nav.ok) nav.why = !open.railOnScreen ? 'menu did not open on screen'
              : open.unreachable.length ? 'links off screen: ' + open.unreachable.join(', ')
              : shut.railOnScreen ? 'Escape did not close the menu' : 'menu state not announced';
          }
        }

        rows.push({ browser: name, version, size, width: options.viewport.width, page: p, status, landed: fit.path,
          signedOut: signedIn && /login/.test(fit.path), overflowPx: fit.overflow, cutCount: fit.cutCount, cut: fit.cut, jsErrors: errors, nav });
        await context.close();
      }
    }
    await browser.close();
  }

  fs.writeFileSync(path.join(outDir, 'results.json'), JSON.stringify(rows, null, 2));
  const sizeOk = {};
  for (const r of rows) {
    const ok = r.status === 200 && !r.signedOut && r.overflowPx <= 1 && r.cutCount === 0 && r.jsErrors.length === 0 && (!r.nav || r.nav.ok);
    sizeOk[r.size] = (sizeOk[r.size] ?? true) && ok;
    console.log([ok ? 'PASS' : 'FAIL', r.browser, r.size, r.page, r.status, r.signedOut ? 'SIGNED-OUT' : '', 'overflow=' + r.overflowPx, 'cut=' + r.cutCount,
      r.nav ? (r.nav.ok ? (r.nav.via ? 'nav=' + r.nav.via : 'menu=ok') : 'menu=' + r.nav.why) : '', (r.cut || []).join(' | '), r.jsErrors.join(' | ')].join('  '));
  }
  const sizes = Object.keys(sizeOk);
  console.log(`\nPAd-1-G: ${sizes.filter(s => sizeOk[s]).length} / ${sizes.length} sizes, every page fits and can be navigated (${sizes.map(s => `${s} ${sizeOk[s] ? 'pass' : 'FAIL'}`).join(', ')})`);
})().catch(e => { console.error(e); process.exit(1); });
