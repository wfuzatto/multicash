document.addEventListener('DOMContentLoaded', () => {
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
