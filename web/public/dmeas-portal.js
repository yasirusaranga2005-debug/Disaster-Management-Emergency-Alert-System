// Password fields still work when JavaScript is unavailable.
for (const input of document.querySelectorAll('.field input[type="password"]')) {
    const button = document.createElement('button');
    const label = input.id === 'confirm' ? 'confirmation password' : 'password';
    button.type = 'button';
    button.className = 'reveal';
    button.setAttribute('aria-controls', input.id);
    button.innerHTML = '<svg class="icon" aria-hidden="true"><use href="#i-eye"/><path d="M3 3 21 21"/></svg>';

    function toggle(visible) {
        input.type = visible ? 'text' : 'password';
        button.setAttribute('aria-label', (visible ? 'Hide ' : 'Show ') + label);
        button.classList.toggle('visible', visible);
    }
    toggle(false);
    button.addEventListener('click', () => toggle(input.type === 'password'));
    window.addEventListener('pagehide', () => toggle(false));
    input.after(button);
}
