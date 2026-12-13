{{--
    The side rail on a tablet or phone. Below 900px wide every role's rail
    gives the page the whole screen, which on its own would leave no way to
    move between tabs (ISO/IEC 25023 PAd-1-G). Here the rail becomes a
    drawer: a menu button at the start of the page's top bar slides it in over
    the page; the shade behind it, Escape, or a jump link within the page
    slides it out. Wider than 900px nothing here applies and the rail stays
    open as before.

    Every rail partial includes this just before its <aside data-rail>. The
    rail is found by that attribute and never by its own class, so this file
    names no rail's classes: it can never put the retired Deworming rail's
    class on a converted page. The button and the shade are made by the script, so
    a page's markup (and the tests that count its <aside>s) is unchanged.
    Screen only: printed pages stay plain.
--}}
@once
<style>
.rail-menu-btn, .rail-scrim { display: none; }
@media screen and (max-width: 900px) {
	html aside[data-rail] {
		display: flex !important;
		flex-direction: column;
		transform: translateX(-100%);
		visibility: hidden;
		z-index: 1300;
		transition: transform .24s cubic-bezier(.22, .61, .36, 1), visibility 0s linear .24s;
	}
	html.rail-open aside[data-rail] {
		transform: none;
		visibility: visible;
		box-shadow: 0 0 48px rgba(16, 32, 24, .28);
		transition: transform .24s cubic-bezier(.22, .61, .36, 1);
	}
	html .rail-scrim {
		display: block;
		position: fixed;
		inset: 0;
		z-index: 1299;
		background: rgba(16, 32, 24, .42);
		opacity: 0;
		pointer-events: none;
		transition: opacity .24s;
	}
	html.rail-open .rail-scrim { opacity: 1; pointer-events: auto; }
	html.rail-open body { overflow: hidden; }
	html .rail-menu-btn {
		display: inline-grid;
		place-items: center;
		flex: 0 0 auto;
		width: 40px;
		height: 40px;
		margin: 0 10px 0 0;
		padding: 0;
		border: 1px solid var(--lg-border, #DCE5DF);
		border-radius: 10px;
		background: var(--lg-surface, #FFFFFF);
		color: var(--lg-emerald-deep, #14532D);
		cursor: pointer;
	}
	html .rail-menu-btn:focus-visible { outline: 2px solid var(--lg-emerald, #166534); outline-offset: 2px; }
	html .rail-menu-btn svg { width: 20px; height: 20px; }
	/* A page with no top bar keeps the button in the corner. */
	html .rail-menu-btn.is-floating {
		position: fixed;
		top: 12px;
		left: 12px;
		z-index: 1250;
		box-shadow: 0 4px 14px rgba(16, 32, 24, .14);
	}
}
@media (prefers-reduced-motion: reduce) {
	html aside[data-rail], html .rail-scrim { transition: none !important; }
}
</style>
<script @nonce>
(function () {
	var root = document.documentElement;
	var narrow = window.matchMedia('(max-width: 900px)');

	function build() {
		var rail = document.querySelector('aside[data-rail]');
		if (!rail || document.querySelector('.rail-menu-btn')) return;
		if (!rail.id) rail.id = 'appRail';

		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'rail-menu-btn';
		button.setAttribute('aria-label', 'Menu');
		button.setAttribute('aria-controls', rail.id);
		button.setAttribute('aria-expanded', 'false');
		button.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>';

		var bar = document.querySelector('.topbar, .asb-topbar');
		if (bar) {
			bar.insertBefore(button, bar.firstChild);
		} else {
			button.classList.add('is-floating');
			document.body.appendChild(button);
		}

		var scrim = document.createElement('div');
		scrim.className = 'rail-scrim';
		scrim.setAttribute('aria-hidden', 'true');
		document.body.appendChild(scrim);

		function setOpen(open) {
			root.classList.toggle('rail-open', open);
			button.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (open) {
				var first = rail.querySelector('a[href], button');
				if (first) first.focus({ preventScroll: true });
			} else if (rail.contains(document.activeElement)) {
				button.focus({ preventScroll: true });
			}
		}

		button.addEventListener('click', function () { setOpen(!root.classList.contains('rail-open')); });
		scrim.addEventListener('click', function () { setOpen(false); });
		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && root.classList.contains('rail-open')) setOpen(false);
		});
		// A jump within this page (the Control Center's sections) leaves the
		// page in view, so the drawer steps aside; a link to another page
		// simply navigates.
		rail.addEventListener('click', function (event) {
			var link = event.target.closest('a[href]');
			if (link && link.hash && link.pathname === location.pathname) setOpen(false);
		});
		// Wider than 900px the rail is a panel again; a page restored from
		// the back button opens with the drawer shut.
		var widen = function () { if (!narrow.matches) setOpen(false); };
		if (narrow.addEventListener) narrow.addEventListener('change', widen); else narrow.addListener(widen);
		window.addEventListener('pageshow', function () { root.classList.remove('rail-open'); button.setAttribute('aria-expanded', 'false'); });
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', build); else build();
})();
</script>
@endonce
