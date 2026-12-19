(() => {
    'use strict';
    const form = document.getElementById('hotel-search-form');
    if (!form) return;
    const input = document.getElementById('hotel-search-input');
    const list = document.getElementById('hotel-search-results');
    const status = document.getElementById('hotel-search-status');
    form.querySelector('button[type="submit"]').hidden = true;
    let timer, controller, generation = 0, active = -1;
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    input.setAttribute('aria-expanded', String(!list.hidden));
    list.setAttribute('role', 'listbox');
    list.querySelectorAll('a').forEach((link, index) => {
        link.id = 'hotel-option-' + index;
        link.setAttribute('role', 'option');
        link.setAttribute('aria-selected', 'false');
        link.tabIndex = -1;
        link.parentElement.setAttribute('role', 'presentation');
    });

    function close() {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
    }
    function dismiss() {
        clearTimeout(timer);
        generation++;
        if (controller) controller.abort();
        close();
    }
    function highlight(index) {
        const options = [...list.querySelectorAll('[role="option"]')];
        if (!options.length) return;
        active = (index + options.length) % options.length;
        options.forEach((option, i) => option.setAttribute('aria-selected', String(i === active)));
        input.setAttribute('aria-activedescendant', options[active].id);
        options[active].scrollIntoView({block: 'nearest'});
    }
    function display(data) {
        list.replaceChildren();
        active = -1;
        input.removeAttribute('aria-activedescendant');
        for (const hotel of data.hotels) {
            const item = document.createElement('li');
            item.setAttribute('role', 'presentation');
            const link = document.createElement('a');
            const url = new URL(window.location.href);
            url.search = '';
            url.searchParams.set('tenant', hotel.slug);
            url.searchParams.set('page', 'customer_register');
            url.hash = '';
            link.href = url.href;
            link.textContent = hotel.name;
            link.id = 'hotel-option-' + list.children.length;
            link.setAttribute('role', 'option');
            link.setAttribute('aria-selected', 'false');
            link.tabIndex = -1;
            item.append(link);
            list.append(item);
        }
        list.hidden = !data.hotels.length;
        input.setAttribute('aria-expanded', String(!list.hidden));
        status.textContent = data.has_more ? 'Há mais resultados. Refine a busca.' :
            data.hotels.length ? 'Selecione o hotel desejado.' : 'Nenhum hotel encontrado.';
    }
    async function search() {
        const term = input.value.trim();
        const current = ++generation;
        if (controller) controller.abort();
        if ([...term.matchAll(/[\p{L}\p{N}]/gu)].length < 3) {
            list.replaceChildren();
            close();
            status.textContent = '';
            return;
        }
        controller = new AbortController();
        const url = new URL(window.location.href);
        url.search = '';
        url.searchParams.set('page', 'hotel_search');
        url.searchParams.set('q', term);
        status.textContent = 'Buscando hotéis…';
        try {
            const response = await fetch(url, {signal: controller.signal, credentials: 'same-origin', cache: 'no-store'});
            if (current !== generation) return;
            if (!response.ok) throw new Error(response.status === 429 ? 'Muitas buscas. Tente novamente mais tarde.' : 'Falha na busca. Tente novamente.');
            const data = await response.json();
            if (current === generation) display(data);
        } catch (error) {
            if (current !== generation || error.name === 'AbortError') return;
            close();
            status.textContent = error.message === 'Muitas buscas. Tente novamente mais tarde.' ? error.message : 'Falha na busca. Tente novamente.';
        }
    }
    input.addEventListener('input', () => {
        clearTimeout(timer);
        generation++;
        if (controller) controller.abort();
        list.replaceChildren();
        close();
        status.textContent = '';
        timer = setTimeout(search, 400);
    });
    input.addEventListener('keydown', event => {
        if (event.key === 'Escape') { dismiss(); return; }
        if (!list.hidden && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            highlight(event.key === 'ArrowDown' ? active + 1 : (active < 0 ? -1 : active - 1));
        } else if (event.key === 'Enter' && active >= 0 && !list.hidden) {
            event.preventDefault();
            list.querySelectorAll('[role="option"]')[active].click();
        }
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        clearTimeout(timer);
        search();
    });
    document.addEventListener('click', event => {
        if (!form.contains(event.target)) dismiss();
    });
})();
