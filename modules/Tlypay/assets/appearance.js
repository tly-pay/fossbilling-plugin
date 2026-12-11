(() => {
    const form = document.getElementById('tly-appearance');
    if (!form) return;
    const frame = form.querySelector('iframe');
    const fallback = form.querySelector('[data-fallback]');
    const coins = Array.from(form.querySelectorAll('[name="icons[]"]'));
    const names = form.elements.coin_names;
    const selected = () => coins.filter(input => input.checked);
    const snapshot = () => JSON.stringify([selected().map(input => input.value), names.checked]);
    const saved = snapshot();
    const note = form.querySelector('[data-note]');
    function update(refresh) {
        const dirty = saved !== snapshot();
        form.querySelector('[value="appearance"]').disabled = !dirty;
        form.querySelector('[data-dirty]').hidden = !dirty;
        const marks = selected();
        const unavailable = marks.filter(input => input.dataset.accepted === '0').map(input => input.value.toUpperCase());
        note.textContent = marks.length === 0 ? note.dataset.empty :
            unavailable.length ? note.dataset.unsupported + ' ' + unavailable.join(', ') : '';
        const wallet = form.querySelector('[data-wallet]');
        if (wallet) wallet.hidden = unavailable.length === 0;
        if (refresh) {
            const url = new URL(frame.src);
            url.searchParams.delete('marks[]');
            url.searchParams.set('edit', '1');
            url.searchParams.set('names', names.checked ? '1' : '0');
            for (const input of marks) url.searchParams.append('marks[]', input.value);
            fallback.href = frame.src = url.href;
        }
    }
    let observer;
    frame.addEventListener('load', () => {
        observer?.disconnect();
        const card = frame.contentDocument?.querySelector('[data-tly-preview]');
        fallback.hidden = !!card;
        frame.hidden = !card;
        if (card) {
            const fit = () => { frame.style.height = Math.ceil(card.getBoundingClientRect().height) + 'px'; };
            fit();
            observer = new ResizeObserver(fit);
            observer.observe(card);
        }
    });
    form.addEventListener('change', () => update(true));
    update(false);
})();
