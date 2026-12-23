function initializeMetaConnect(root = document) {
    const box = root.querySelector('[data-meta-connect]');
    if (!box || box.dataset.metaInitialized === '1') return;
    box.dataset.metaInitialized = '1';
    const form = box.closest('form');
    const button = box.querySelector('[data-meta-login]');
    const status = box.querySelector('[data-meta-status]');
    let code = '';
    let ids = null;
    let timer;
    const reset = () => {
        clearTimeout(timer);
        code = '';
        ids = null;
        button.disabled = false;
    };
    const finish = () => {
        if (!code || !ids) return;
        clearTimeout(timer);
        form.elements.code.value = code;
        form.elements.waba_id.value = ids.waba;
        form.elements.phone_id.value = ids.phone;
        form.submit();
    };
    window.addEventListener('message', (event) => {
        if (!['https://www.facebook.com','https://web.facebook.com','https://business.facebook.com'].includes(event.origin)) return;
        let message;
        try { message = typeof event.data === 'string' ? JSON.parse(event.data) : event.data; } catch { return; }
        if (!message || message.type !== 'WA_EMBEDDED_SIGNUP') return;
        if (message.event === 'FINISH') {
            const waba = String(message.data?.waba_id || '');
            const phone = String(message.data?.phone_number_id || '');
            if (/^\d+$/.test(waba) && /^\d+$/.test(phone)) {
                ids = {waba, phone};
                finish();
            }
        } else if (message.event === 'CANCEL' || message.event === 'ERROR') {
            reset();
            status.textContent = 'A conexão foi cancelada ou falhou na Meta.';
        }
    });
    window.fbAsyncInit = () => {
        window.FB.init({appId: box.dataset.appId, version: box.dataset.version, autoLogAppEvents: false, xfbml: false});
        button.disabled = false;
        status.textContent = '';
    };
    button.disabled = true;
    status.textContent = 'Carregando a conexão da Meta.';
    const sdk = document.createElement('script');
    sdk.src = 'https://connect.facebook.net/en_US/sdk.js';
    sdk.async = true;
    sdk.crossOrigin = 'anonymous';
    sdk.onerror = () => { status.textContent = 'Não foi possível carregar a Meta. Confira a conexão e tente novamente.'; };
    document.head.append(sdk);
    button.addEventListener('click', () => {
        reset();
        button.disabled = true;
        status.textContent = 'Conclua a conexão na janela da Meta.';
        timer = setTimeout(() => { reset(); status.textContent = 'Tempo esgotado. Tente novamente.'; }, 120000);
        window.FB.login((response) => {
            if (!response.authResponse?.code) {
                reset();
                status.textContent = 'A conexão não foi concluída.';
                return;
            }
            code = response.authResponse.code;
            finish();
        }, {config_id: box.dataset.configId, response_type: 'code', override_default_response_type: true, extras: {setup: {}}});
    });
}

window.initializeMetaConnect = initializeMetaConnect;
document.addEventListener('DOMContentLoaded', () => initializeMetaConnect(document));
document.addEventListener('multicash:content-ready', (event) => initializeMetaConnect(event.detail?.root || document));
