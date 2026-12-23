(() => {
    'use strict';
    const root = document.getElementById('public-auth');
    if (!root) return;
    const tabs = [...root.querySelectorAll('[data-auth-tab]')];
    const panes = [...root.querySelectorAll('[data-auth-pane]')];
    const intros = [...root.querySelectorAll('[data-auth-intro]')];
    const picker = root.querySelector('[data-hotel-picker]');
    const selected = root.querySelector('[data-hotel-selected]');
    const customerForm = selected.querySelector('form');
    const hotelName = selected.querySelector('[data-hotel-name]');
    const pages = {login: 'login', hotel: 'register', customer: 'customer_register'};
    let mode = tabs.find(tab => tab.classList.contains('is-active'))?.dataset.authTab || 'login';
    let hotel = selected.dataset.hotelSlug ? {slug: selected.dataset.hotelSlug, name: hotelName.textContent} : null;

    root.querySelector('.m-auth-tabs').setAttribute('role', 'tablist');
    tabs.forEach(tab => {
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', 'auth-pane-' + tab.dataset.authTab);
    });
    panes.forEach(pane => {
        pane.setAttribute('role', 'tabpanel');
        pane.setAttribute('aria-labelledby', 'auth-tab-' + pane.dataset.authPane);
    });

    function hotelUrl(slug) {
        const url = new URL(window.location.href);
        url.search = '';
        url.hash = '';
        url.searchParams.set('tenant', slug);
        url.searchParams.set('page', 'customer_register');
        return url;
    }
    function showHotel(value) {
        if (hotel?.slug !== value?.slug) customerForm.reset();
        hotel = value;
        picker.hidden = !!hotel;
        selected.hidden = !hotel;
        selected.dataset.hotelSlug = hotel?.slug || '';
        hotelName.textContent = hotel?.name || '';
        customerForm.setAttribute('action', hotel ? hotelUrl(hotel.slug).href : '?page=customer_register');
    }
    function showMode(next) {
        if (!Object.hasOwn(pages, next)) return;
        mode = next;
        tabs.forEach(tab => {
            const active = tab.dataset.authTab === mode;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', String(active));
            tab.removeAttribute('aria-current');
            tab.tabIndex = active ? 0 : -1;
        });
        panes.forEach(pane => { pane.hidden = pane.dataset.authPane !== mode; });
        intros.forEach(intro => { intro.hidden = intro.dataset.authIntro !== mode; });
    }
    function save(replace = false) {
        const url = mode === 'customer' && hotel ? hotelUrl(hotel.slug) : new URL(window.location.href);
        if (!(mode === 'customer' && hotel)) {
            url.search = '';
            url.hash = '';
            url.searchParams.set('page', pages[mode]);
        }
        const state = {multicashAuth: {mode, hotel}};
        if (replace) history.replaceState(state, '', url);
        else history.pushState(state, '', url);
    }
    function clearSearch() {
        const input = picker.querySelector('#hotel-search-input');
        input.value = '';
        input.dispatchEvent(new Event('input', {bubbles: true}));
    }
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', event => {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            if (mode !== tab.dataset.authTab) { showMode(tab.dataset.authTab); save(); }
        });
        tab.addEventListener('keydown', event => {
            let next;
            if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
            else if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = tabs.length - 1;
            else return;
            event.preventDefault();
            showMode(tabs[next].dataset.authTab);
            save();
            tabs[next].focus();
        });
    });
    root.addEventListener('click', event => {
        const link = event.target.closest('#hotel-search-results a, [data-change-hotel]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        if (link.matches('[data-change-hotel]')) {
            event.preventDefault();
            showHotel(null);
            clearSearch();
            save();
            picker.querySelector('input[type="search"]').focus();
            return;
        }
        const slug = new URL(link.href).searchParams.get('tenant');
        if (!slug || !/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/.test(slug)) return;
        event.preventDefault();
        showHotel({slug, name: link.textContent.trim()});
        clearSearch();
        save();
        customerForm.querySelector('input[name="name"]').focus();
    });
    window.addEventListener('popstate', event => {
        const state = event.state?.multicashAuth ?? event.state?.cashplusAuth;
        if (state && Object.hasOwn(pages, state.mode)) {
            showHotel(state.hotel || null);
            showMode(state.mode);
        } else {
            const page = new URL(window.location.href).searchParams.get('page');
            showMode(Object.keys(pages).find(key => pages[key] === page) || 'login');
        }
    });
    showMode(mode);
    history.replaceState({multicashAuth: {mode, hotel}}, '', window.location.href);
})();
