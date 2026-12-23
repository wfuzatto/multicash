document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-integration-token-card]').forEach((card) => {
        const input = card.querySelector('[data-integration-token-value]');
        const show = card.querySelector('[data-show-integration-token]');
        const copy = card.querySelector('[data-copy-integration-token]');
        const hide = card.querySelector('[data-hide-integration-token]');
        const status = card.querySelector('[data-copy-token-status]');
        if (!input || !show || !copy || !hide) return;
        const updateButtons = () => {
            const visible = input.value !== '';
            show.hidden = visible;
            copy.disabled = !visible;
            hide.hidden = !visible;
        };
        updateButtons();
        show.closest('form').addEventListener('submit', async (event) => {
            event.preventDefault();
            show.disabled = true;
            status.textContent = '';
            try {
                const form = event.currentTarget;
                const response = await fetch(form.getAttribute('action') || window.location.href, {
                    method: 'POST', body: new FormData(form), credentials: 'same-origin',
                    headers: {'Accept': 'application/json'}, cache: 'no-store', redirect: 'error'
                });
                if (!response.ok) throw new Error('Falha ao recuperar token.');
                const result = await response.json();
                if (typeof result.token !== 'string' || !/^cpint_[a-f0-9]{64}$/.test(result.token)) throw new Error('Token inválido.');
                input.value = result.token;
                updateButtons();
            } catch (error) {
                status.textContent = 'Não foi possível mostrar o token. Recarregue a página e tente novamente.';
            } finally {
                show.disabled = false;
            }
        });
        hide.addEventListener('click', () => {
            input.value = '';
            input.defaultValue = '';
            status.textContent = '';
            updateButtons();
        });
        copy.addEventListener('click', async () => {
            if (!input.value) return;
            try {
                await navigator.clipboard.writeText(input.value);
                status.textContent = 'Token copiado.';
            } catch (error) {
                input.focus();
                input.select();
                status.textContent = 'Selecione e copie o token.';
            }
        });
    });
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
