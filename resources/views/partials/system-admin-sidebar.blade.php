{{--
    Shared admin sidebar (Super Admin and School Admin). Same panel as every other role's rail
    (resources/css/role-sidebar.css, .asb-*) so the colorway and layout match
    the School Head / Feeding Coordinator side. Pass $active to highlight the
    current item: 'dashboard' | 'audit'.

    The Control Center is one page, so its sections are reached by jump
    links rather than tabs of their own. From the Audit Trail those links
    carry the full route, so they land on the section from either page.

    The panel is a fixed width and never opens or closes on hover — a cursor
    crossing the rail must not move the page's content.
--}}
@php
    $active = $active ?? 'dashboard';
    $saName = trim((string) session('active_name', 'Super Admin')) ?: 'Super Admin';
    $saIsSchoolAdmin = session('active_role') === 'school_admin';
    $saInitials = collect(preg_split('/\s+/', $saName))
        ->filter()
        ->map(fn ($part) => strtoupper(substr($part, 0, 1)))
        ->take(2)
        ->implode('');
    // On the Control Center a jump link is an in-page anchor; anywhere
    // else it has to carry the page as well.
    $saJump = fn (string $anchor) => $active === 'dashboard'
        ? '#'.$anchor
        : route('dashboard.system-admin').'#'.$anchor;
@endphp
@include('partials.lusog-skin')
@include('partials.rail-drawer')
<aside class="asb-sidebar" data-rail>
    <div class="asb-logo">
        <img src="{{ asset('images/sigla-logo.png') }}" alt="SIGLA" class="asb-logo-full">
    </div>

    <nav class="asb-nav">
        <div class="asb-nav-label">Main Menu</div>
        <a href="{{ route('dashboard.system-admin') }}" class="asb-link {{ $active === 'dashboard' ? 'active' : '' }}" title="Control Center">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>
            <span class="asb-link-text">Control Center</span>
        </a>

        <div class="asb-nav-label">Governance</div>
        <a href="{{ $saJump('requests') }}" class="asb-link" title="Account Requests">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
            <span class="asb-link-text">Account Requests</span>
        </a>
        <a href="{{ $saJump('accounts') }}" class="asb-link" title="Accounts">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            <span class="asb-link-text">Accounts</span>
        </a>
        @unless ($saIsSchoolAdmin)
            <a href="{{ $saJump('school-admins') }}" class="asb-link" title="School Admins">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><circle cx="12" cy="10" r="2.5"/><path d="M8.5 16a3.5 3.5 0 0 1 7 0"/></svg>
                <span class="asb-link-text">School Admins</span>
            </a>
        @endunless
        <a href="{{ $saJump('feeding-policy') }}" class="asb-link" title="Feeding Policy">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/></svg>
            <span class="asb-link-text">Feeding Policy</span>
        </a>
        <a href="{{ $saJump('school-calendar') }}" class="asb-link" title="School Calendar">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/><path d="m9 16 2 2 4-4"/></svg>
            <span class="asb-link-text">School Calendar</span>
        </a>

        <div class="asb-nav-label">Oversight</div>
        <a href="{{ route('dashboard.system-admin.audit-logs') }}" class="asb-link {{ $active === 'audit' ? 'active' : '' }}" title="Audit Trail">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/></svg>
            <span class="asb-link-text">Audit Trail</span>
        </a>

        <div class="asb-nav-label">System</div>
        <a href="{{ route('settings') }}" class="asb-link {{ ($active ?? '') === 'settings' ? 'active' : '' }}" title="Settings">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
            <span class="asb-link-text">Settings</span>
        </a>
    </nav>

    <div class="asb-user">
        <div class="asb-avatar">{{ $saInitials ?: 'SA' }}</div>
        <div class="asb-user-meta">
            <div class="asb-user-name">{{ $saName }}</div>
            <div class="asb-user-role">{{ $saIsSchoolAdmin ? 'School Admin' : 'All schools' }}</div>
        </div>
        {{-- Signing out changes state, so it posts a CSRF-protected form
             rather than following a link. --}}
        <form method="POST" action="{{ route('logout') }}" class="asb-logout-form">
            @csrf
            <button type="submit" class="asb-logout" title="Sign out" aria-label="Sign out">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
            </button>
        </form>
    </div>
</aside>
<script @nonce>
(() => {
    const sidebar = document.querySelector('.asb-sidebar');
    if (!sidebar) return;
    const still = window.matchMedia('(prefers-reduced-motion: reduce)');

    sidebar.querySelectorAll('.asb-link').forEach((link) => {
        link.addEventListener('pointerdown', (e) => {
            if (still.matches) return;
            const box = link.getBoundingClientRect();
            const size = Math.max(box.width, box.height);
            const ripple = document.createElement('span');
            ripple.className = 'asb-ripple';
            ripple.style.width = ripple.style.height = size + 'px';
            ripple.style.left = (e.clientX - box.left - size / 2) + 'px';
            ripple.style.top = (e.clientY - box.top - size / 2) + 'px';
            link.appendChild(ripple);
            ripple.addEventListener('animationend', () => ripple.remove());
        });

        link.addEventListener('click', (e) => {
            const href = link.getAttribute('href');
            // An in-page jump scrolls; it never leaves the page, so it must
            // not light up as a tab change.
            if (!href || href.startsWith('#') || link.classList.contains('active')) return;
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
            // Purely visual — the page's own transition handler owns navigation.
            link.classList.add('is-navigating');
        });
    });
})();
</script>
