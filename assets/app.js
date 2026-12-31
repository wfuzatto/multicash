function initializeAppContent(root) {
    root.querySelectorAll('[data-integration-token-card]').forEach((card) => {
        const input = card.querySelector('[data-integration-token-value]');
        const toggleToken = card.querySelector('[data-toggle-integration-token]');
        const copy = card.querySelector('[data-copy-integration-token]');
        const status = card.querySelector('[data-copy-token-status]');
        if (!input || !toggleToken || !copy || toggleToken.dataset.bound === '1') return;
        toggleToken.dataset.bound = '1';
        const updateButtons = () => {
            const visible = input.value !== '';
            toggleToken.textContent = visible ? 'Ocultar token' : 'Mostrar token';
            copy.disabled = !visible;
        };
        updateButtons();
        toggleToken.closest('form').addEventListener('submit', async (event) => {
            event.preventDefault();
            status.textContent = '';
            if (input.value !== '') {
                input.value = '';
                input.defaultValue = '';
                updateButtons();
                return;
            }
            toggleToken.disabled = true;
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
                toggleToken.disabled = false;
            }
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

    const lookup = root.querySelector('[data-customer-lookup]');
    if (lookup && lookup.dataset.bound !== '1') {
        lookup.dataset.bound = '1';
        const list = root.querySelector('#customer-matches') || document.getElementById('customer-matches');
        let timer;
        let request;
        lookup.addEventListener('input', () => {
            clearTimeout(timer);
            if (request) request.abort();
            list?.replaceChildren();
            const term = lookup.value.trim();
            if (term.length < 3 || !list) return;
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

    root.querySelectorAll('[data-confirm]').forEach((button) => {
        if (button.dataset.confirmBound === '1') return;
        button.dataset.confirmBound = '1';
        button.addEventListener('click', (event) => {
            if (!window.confirm(button.dataset.confirm)) event.preventDefault();
        });
    });
    root.querySelectorAll('input[readonly]').forEach((input) => {
        if (input.dataset.selectBound === '1') return;
        input.dataset.selectBound = '1';
        input.addEventListener('focus', () => input.select());
    });
    document.dispatchEvent(new CustomEvent('multicash:content-ready', {detail:{root}}));
    const metaBox = root.querySelector('[data-meta-connect]');
    if (metaBox && typeof window.initializeMetaConnect === 'function') {
        window.initializeMetaConnect(root);
    } else if (metaBox && !document.querySelector('script[data-meta-connect-loader]')) {
        const script = document.createElement('script');
        script.src = 'assets/meta-connect.js';
        script.dataset.metaConnectLoader = '1';
        script.onload = () => window.initializeMetaConnect?.(root);
        document.head.append(script);
    }
}

const overlayPages = new Set(['customer','credit','redeem','checkout','reservation','rule','reward','reward_redeem','draw','campaign','notice','review','survey_settings']);
const navParents = {customer:'customers',credit:'transactions',redeem:'transactions',checkout:'transactions',rule:'rules',notice:'notifications',draw:'draws',campaign:'campaigns',reward:'rewards',reward_redeem:'rewards',reservation:'reservations',review:'reviews',survey_settings:'surveys',whatsapp_connect:'channels'};

function pageFromUrl(value) {
    return new URL(value, window.location.href).searchParams.get('page') || 'dashboard';
}

function routeIsOverlay(value) {
    return overlayPages.has(pageFromUrl(value));
}

function setCurrentNavigation(value) {
    const page = navParents[pageFromUrl(value)] || pageFromUrl(value);
    document.querySelectorAll('.sidebar nav a').forEach((link) => {
        const active = pageFromUrl(link.href) === page;
        link.classList.toggle('active', active);
        if (active) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    });
}

function parsePanelResponse(response, body) {
    const contentType = response.headers.get('content-type') || '';
    if (contentType.includes('application/json')) {
        try {
            const result = JSON.parse(body);
            if (typeof result.html === 'string') return result;
        } catch (error) {}
    }
    const parsed = new DOMParser().parseFromString(body, 'text/html');
    const content = parsed.querySelector('.workspace .content');
    if (!content) return null;
    return {html: content.innerHTML, title: parsed.title || 'Multicash', page: pageFromUrl(response.url)};
}

async function requestPanel(value, options = {}) {
    const url = new URL(value, window.location.href);
    const shell = document.querySelector('.shell');
    const main = document.querySelector('.workspace .content');
    if (!shell || !main) return null;
    shell.classList.add('is-loading');
    try {
        const response = await fetch(url, {
            credentials: 'same-origin', cache: 'no-store', redirect: 'follow',
            headers: {'Accept':'application/json, text/html;q=0.9','X-Multicash-Panel':'1'}
        });
        const body = await response.text();
        const result = parsePanelResponse(response, body);
        if (!result) {
            window.location.assign(response.url || url.href);
            return null;
        }
        const finalUrl = response.url || url.href;
        if (options.overlay) {
            showPanelDialog(result, finalUrl, options);
        } else {
            renderPanelMain(result, finalUrl);
        }
        return {result, finalUrl};
    } catch (error) {
        if (error.name !== 'AbortError') window.location.assign(url.href);
        return null;
    } finally {
        shell.classList.remove('is-loading');
    }
}

function renderPanelMain(result, url) {
    const main = document.querySelector('.workspace .content');
    if (!main) return;
    main.innerHTML = result.html;
    document.title = result.title || 'Painel · Multicash';
    initializeAppContent(main);
    setCurrentNavigation(url);
}

function ensurePanelDialog() {
    let dialog = document.getElementById('multicash-action-dialog');
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.id = 'multicash-action-dialog';
    dialog.className = 'app-dialog';
    dialog.innerHTML = '<section class="app-dialog-panel"><header class="app-dialog-header"><h2 data-dialog-title>Detalhes</h2><button type="button" class="secondary small" data-dialog-close aria-label="Fechar janela">Fechar</button></header><div class="app-dialog-content" data-dialog-content></div></section>';
    document.body.append(dialog);
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) closePanelDialog(true);
        if (event.target.closest('[data-dialog-close]')) closePanelDialog(true);
    });
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        closePanelDialog(true);
    });
    return dialog;
}

function showPanelDialog(result, url, options = {}) {
    const dialog = ensurePanelDialog();
    const content = dialog.querySelector('[data-dialog-content]');
    const template = document.createElement('template');
    template.innerHTML = result.html;
    const title = template.content.querySelector('.page-title h1, h1')?.textContent.trim() || 'Ação do hotel';
    dialog.querySelector('[data-dialog-title]').textContent = title;
    content.replaceChildren(template.content.cloneNode(true));
    initializeAppContent(content);
    if (!dialog.open) dialog.showModal();
    if (options.push !== false) {
        const state = {multicashPanel:true, overlay:true, background:window.location.href};
        history.pushState(state, '', url);
    } else if (options.replace !== false) {
        const state = history.state?.overlay ? history.state : {multicashPanel:true, overlay:true, background:history.state?.background || document.referrer};
        history.replaceState(state, '', url);
    }
    setCurrentNavigation(url);
    dialog.querySelector('[data-dialog-close]').focus();
}

function closePanelDialog(useHistory) {
    const dialog = document.getElementById('multicash-action-dialog');
    if (!dialog?.open) return;
    if (useHistory && history.state?.overlay) {
        history.back();
        return;
    }
    dialog.close();
}

function navigatePanel(url, options = {}) {
    const absolute = new URL(url, window.location.href);
    const overlay = options.overlay ?? routeIsOverlay(absolute.href);
    if (overlay) {
        return requestPanel(absolute.href, {overlay:true, push:options.push !== false});
    }
    if (document.getElementById('multicash-action-dialog')?.open) {
        const dialog = document.getElementById('multicash-action-dialog');
        dialog.close();
        history.replaceState({multicashPanel:true}, '', absolute.href);
        return requestPanel(absolute.href, {overlay:false});
    }
    if (options.push !== false) history.pushState({multicashPanel:true}, '', absolute.href);
    return requestPanel(absolute.href, {overlay:false});
}

function initializePlatformPanel() {
    if (!document.querySelector('.m-platform')) return;
    document.addEventListener('submit', async (event) => {
        const form = event.target;
        const current = form instanceof HTMLFormElement ? form.closest('.m-platform') : null;
        if (!current || form.dataset.ajax === 'off' || form.target) return;
        event.preventDefault();
        if (form.dataset.submitting === '1') return;
        form.dataset.submitting = '1';
        const buttons = [...form.querySelectorAll('button[type="submit"],button:not([type])')];
        buttons.forEach((button) => { button.disabled = true; });
        try {
            const response = await fetch(form.action || window.location.href, {
                method:'POST', body:new FormData(form), credentials:'same-origin', cache:'no-store', redirect:'follow',
                headers:{'Accept':'text/html','X-Multicash-Panel':'1'}
            });
            const html = await response.text();
            const parsed = new DOMParser().parseFromString(html, 'text/html');
            const next = parsed.querySelector('.m-platform');
            if (!next) { window.location.assign(response.url || window.location.href); return; }
            current.replaceWith(next);
            initializeAppContent(next);
            document.title = parsed.title || document.title;
            history.replaceState({multicashPlatform:true}, '', response.url || window.location.href);
            next.querySelector('.alert')?.scrollIntoView({behavior:'smooth',block:'center'});
        } catch (error) {
            const alert = document.createElement('p');
            alert.className = 'alert error';
            alert.textContent = 'Não foi possível concluir a solicitação. Confira a conexão e tente novamente.';
            current.prepend(alert);
        } finally {
            delete form.dataset.submitting;
            buttons.forEach((button) => { button.disabled = false; });
        }
    });
}

function initializeSingleScreenPanel() {
    initializeAppContent(document);
    initializePlatformPanel();
    const shell = document.querySelector('.shell');
    const main = document.querySelector('.workspace .content');
    if (!shell || !main) return;
    initializeAppContent(main);

    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (!link.closest('.workspace .content, .sidebar nav, #multicash-action-dialog') || link.target || link.hasAttribute('download')) return;
        const url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin || url.pathname !== window.location.pathname || url.hash && url.search === window.location.search) return;
        const query = url.searchParams;
        if (query.has('export') || query.has('portal') || query.has('api') || query.has('mcp')) return;
        if (!query.has('page')) return;
        event.preventDefault();
        const shell = document.querySelector('.shell');
        if (link.closest('.sidebar nav') && shell?.classList.contains('menu-open')) {
            shell.classList.remove('menu-open');
            document.querySelector('.menu-toggle')?.setAttribute('aria-expanded', 'false');
        }
        navigatePanel(url.href);
    });

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.closest('.workspace .content, #multicash-action-dialog')) return;
        if (form.dataset.ajax === 'off' || form.target || form.querySelector('[data-toggle-integration-token]')) return;
        event.preventDefault();
        if (form.dataset.submitting === '1') return;
        form.dataset.submitting = '1';
        const buttons = [...form.querySelectorAll('button[type="submit"],button:not([type])')];
        buttons.forEach((button) => { button.disabled = true; });
        const data = new FormData(form);
        try {
            const response = await fetch(form.action || window.location.href, {
                method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store', redirect: 'follow',
                headers: {'Accept':'application/json, text/html;q=0.9','X-Multicash-Panel':'1'}
            });
            const body = await response.text();
            const result = parsePanelResponse(response, body);
            const finalUrl = response.url || form.action || window.location.href;
            if (!result) {
                const dialog = document.getElementById('multicash-action-dialog');
                if (dialog?.open) {
                    dialog.close();
                    history.replaceState({multicashPanel:true}, '', finalUrl);
                }
                window.location.assign(finalUrl);
                return;
            }
            if (document.getElementById('multicash-action-dialog')?.open && routeIsOverlay(finalUrl)) {
                showPanelDialog(result, finalUrl, {push:false, replace:true});
            } else {
                const dialog = document.getElementById('multicash-action-dialog');
                if (dialog?.open) dialog.close();
                history.replaceState({multicashPanel:true}, '', finalUrl);
                renderPanelMain(result, finalUrl);
                document.querySelector('.workspace .content')?.scrollIntoView({behavior:'smooth',block:'start'});
            }
        } catch (error) {
            const host = form.closest('.app-dialog-content') || document.querySelector('.workspace .content');
            if (host) {
                const alert = document.createElement('p');
                alert.className = 'alert error';
                alert.setAttribute('role','alert');
                alert.textContent = 'Não foi possível concluir a solicitação. Confira a conexão e tente novamente.';
                host.prepend(alert);
            }
        } finally {
            delete form.dataset.submitting;
            buttons.forEach((button) => { button.disabled = false; });
        }
    });

    window.addEventListener('popstate', (event) => {
        const dialog = document.getElementById('multicash-action-dialog');
        if (event.state?.overlay) {
            navigatePanel(window.location.href, {overlay:true,push:false});
        } else if (dialog?.open) {
            dialog.close();
            setCurrentNavigation(window.location.href);
        } else {
            navigatePanel(window.location.href, {overlay:false,push:false});
        }
    });

    const toggle = document.querySelector('.menu-toggle');
    if (toggle) {
        const setExpanded = (expanded) => {
            toggle.setAttribute('aria-expanded', String(expanded));
            toggle.setAttribute('aria-label', expanded ? 'Recolher menu' : 'Expandir menu');
        };
        toggle.addEventListener('click', () => {
            setExpanded(shell.classList.toggle('menu-open'));
        });
        document.addEventListener('click', (event) => {
            if (event.target.closest('.workspace .content') && shell.classList.contains('menu-open')) {
                shell.classList.remove('menu-open');
                setExpanded(false);
            }
            if (!event.target.closest('.sidebar, .menu-toggle') && shell.classList.contains('menu-open')) {
                shell.classList.remove('menu-open');
                setExpanded(false);
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !document.getElementById('multicash-action-dialog')?.open) {
                shell.classList.remove('menu-open');
                setExpanded(false);
                toggle.focus();
            }
        });
        window.addEventListener('resize', () => {
            shell.classList.remove('menu-open');
            setExpanded(false);
        });
    }
}

document.addEventListener('DOMContentLoaded', initializeSingleScreenPanel);

document.addEventListener('click', (event) => {
    const add = event.target.closest('[data-add-question]');
    const remove = event.target.closest('[data-remove-question]');
    if (remove) remove.closest('[data-question-row]')?.remove();
    if (!add) return;
    const editor = add.closest('[data-survey-editor]');
    const list = editor.querySelector('[data-question-list]');
    if (list.children.length >= 20) return;
    const index = 'new' + Date.now() + Math.random().toString(36).slice(2, 8);
    const template = editor.querySelector('[data-question-template]');
    const fragment = template.content.cloneNode(true);
    fragment.querySelectorAll('[name]').forEach((input) => {
        input.name = input.name.replace('__INDEX__', index);
    });
    list.append(fragment);
    list.lastElementChild.querySelector('input')?.focus();
});
