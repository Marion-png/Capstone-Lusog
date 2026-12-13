{{-- What used to be handler attributes (onchange="this.form.submit()",
     onsubmit="return confirm(…)", onclick="window.print()"). The
     Content-Security-Policy runs no handler attribute, only scripts carrying
     the response's nonce, so a page marks the element and this does the work:

       <select data-page-autosubmit>      a filter reloads its list when changed
       <form data-page-confirm="…">       asks before the form is sent
       <button data-page-confirm="…">     asks before the click goes through
       <button data-page-print>           prints the page
       <button data-page-close>           closes the window
       <button data-page-copy="id">       copies that field's value

     The data-page- prefix keeps clear of pages' own data-confirm / data-print
     code. Include this in every view (page or partial) that uses one; a page
     that includes it twice still wires it once. ContentSecurityPolicyTest. --}}
<script @nonce>
(() => {
    if (window.lgPageActions) return;
    window.lgPageActions = true;

    document.addEventListener('change', (event) => {
        const field = event.target.closest?.('[data-page-autosubmit]');
        if (field && field.form) field.form.submit();
    });

    // Capture, so a refusal stops the form before any other listener sees it.
    document.addEventListener('submit', (event) => {
        const message = event.target.dataset?.pageConfirm;
        if (message && !window.confirm(message)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    document.addEventListener('click', (event) => {
        const target = event.target.closest?.('[data-page-confirm]:not(form), [data-page-print], [data-page-close], [data-page-copy]');
        if (!target) return;

        if (target.matches('[data-page-confirm]') && !window.confirm(target.dataset.pageConfirm)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (target.matches('[data-page-print]')) window.print();
        if (target.matches('[data-page-close]')) window.close();
        if (target.matches('[data-page-copy]')) {
            const field = document.getElementById(target.dataset.pageCopy);
            if (field) {
                navigator.clipboard.writeText(field.value);
                target.textContent = 'Copied!';
            }
        }
    }, true);
})();
</script>
