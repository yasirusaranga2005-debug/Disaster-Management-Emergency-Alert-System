(() => {
    'use strict';
    const page = document.getElementById('my-account');
    if (!page) return;
    const email = page.querySelector('#mp-email');
    if (email && (location.hash === '#mp-email' || page.querySelector('#mp-old-code'))) {
        const details = email.querySelector('details');
        if (details) details.open = true;
        if (!page.querySelector('#mp-feedback')) email.scrollIntoView({block: 'start'});
    }
    page.querySelector('#mp-feedback')?.focus();
    page.querySelectorAll('form[data-confirm]').forEach(form => {
        form.addEventListener('submit', e => {
            if (!window.confirm(form.dataset.confirm)) e.preventDefault();
        });
    });
    for (const input of page.querySelectorAll('input[type=password]')) {
        const box = document.createElement('div');
        box.className = 'mp-reveal';
        input.before(box);
        const button = document.createElement('button');
        const name = input.labels[0].textContent.toLowerCase();
        button.type = 'button';
        button.setAttribute('aria-controls', input.id);
        function display(visible) {
            input.type = visible ? 'text' : 'password';
            button.textContent = visible ? 'Hide' : 'Show';
            button.setAttribute('aria-label', button.textContent + ' ' + name);
        }
        button.addEventListener('click', () => display(input.type === 'password'));
        document.addEventListener('visibilitychange', () => { if (document.hidden) display(false); });
        box.append(input,button);
        display(false);
    }
    const photo = page.querySelector('#mp-photo'), preview = page.querySelector('#mp-preview');
    let url;
    const reset = () => {
        if (url) URL.revokeObjectURL(url);
        url = null;
        if (preview) { preview.hidden = true; preview.removeAttribute('src'); }
    };
    if (photo && preview) {
        photo.addEventListener('change', () => {
            reset();
            photo.setCustomValidity('');
            const file = photo.files[0];
            if (!file) return;
            if (file.size > 2097152 || !['image/jpeg','image/png'].includes(file.type)) {
                photo.setCustomValidity('Choose a JPG or PNG up to 2 MB.');
                photo.reportValidity();
                return;
            }
            url = URL.createObjectURL(file);
            preview.src = url;
            preview.hidden = false;
        });
    }
    const expiry = page.querySelector('[data-expires]');
    if (expiry && Number(expiry.dataset.expires)) {
        const check = () => {
            if (Date.now() >= Number(expiry.dataset.expires) * 1000) expiry.textContent = 'Location expired. Check Local alerts.';
        };
        check();
        window.setInterval(check,15000);
    }
    window.addEventListener('pagehide', () => {
        reset();
        for (const item of page.querySelectorAll('.mp-reveal input, input[inputmode=numeric], input[type=file]')) item.value = '';
    });
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
})();
