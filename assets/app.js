document.addEventListener('DOMContentLoaded', () => {
    const copyToken = document.querySelector('[data-copy-integration-token]');
    if (copyToken) {
        copyToken.addEventListener('click', async () => {
            const input = document.querySelector('[name="new_integration_token"]');
            const status = document.querySelector('[data-copy-token-status]');
            if (!input) return;
            try {
                await navigator.clipboard.writeText(input.value);
                if (status) status.textContent = 'Token copiado.';
            } catch (error) {
                input.focus();
                input.select();
                if (status) status.textContent = 'Selecione e copie o token.';
            }
        });
    }
    const lookup = document.querySelector('[data-customer-lookup]');
    if (lookup) {
        const list = document.getElementById('customer-matches');
        let timer;
        let request;
        lookup.addEventListener('input', () => {
            clearTimeout(timer);
            if (request) request.abort();
            list.replaceChildren();
            const term = lookup.value.trim();
            if (term.length < 3) return;
            timer = setTimeout(async () => {
                request = new AbortController();
                const url = new URL(lookup.dataset.customerLookup, window.location.href);
                url.searchParams.set('q', term);
                try {
                    const response = await fetch(url, {signal: request.signal, credentials: 'same-origin'});
                    if (!response.ok) return;
                    const matches = await response.json();
                    if (lookup.value.trim() !== term || !Array.isArray(matches)) return;
                    for (const match of matches) {
                        const option = document.createElement('option');
                        option.value = match.name;
                        option.label = match.hint;
                        list.append(option);
                    }
                } catch (error) {
                    if (error.name !== 'AbortError') list.replaceChildren();
                }
            }, 250);
        });
    }
    const toggle = document.querySelector('.menu-toggle');
    const shell = document.querySelector('.shell');
    if (toggle && shell) {
        toggle.addEventListener('click', () => {
            const open = shell.classList.toggle('menu-open');
            toggle.setAttribute('aria-expanded', String(open));
        });
        document.addEventListener('click', (event) => {
            if (shell.classList.contains('menu-open') && !event.target.closest('.sidebar, .menu-toggle')) {
                shell.classList.remove('menu-open');
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                shell.classList.remove('menu-open');
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
    }
    document.querySelectorAll('[data-confirm]').forEach((button) => {
        button.addEventListener('click', (event) => {
            if (!window.confirm(button.dataset.confirm)) event.preventDefault();
        });
    });
    document.querySelectorAll('input[readonly]').forEach((input) => {
        input.addEventListener('focus', () => input.select());
    });
});
