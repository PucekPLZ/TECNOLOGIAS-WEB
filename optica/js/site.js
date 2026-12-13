'use strict';
// No analytics or advertising tags. The only optional cookie remembers this choice.
document.addEventListener('DOMContentLoaded', () => {
    const main = document.querySelector('main') || document.querySelector('form');
    if (main) {
        main.id ||= 'main-content';
        main.tabIndex = -1;
        const skip = document.createElement('a');
        skip.href='#'+main.id;
        skip.className='skip-content';
        skip.textContent='Skip to main content';
        document.body.prepend(skip);
    }
    const footer = document.createElement('footer');
    footer.className='site-notices';
    footer.innerHTML = '<a href="legal.html#notice">Legal notice</a><a href="legal.html#privacy">Privacy</a><a href="legal.html#terms">Terms</a><a href="legal.html#cookies">Cookies</a><button type="button">Cookie settings</button>';
    const panel = document.createElement('section');
    panel.className='cookie-panel';
    panel.setAttribute('aria-label','Cookie settings');
    panel.innerHTML='<strong>Cookie settings</strong><p>We use a session cookie for sign-in and your basket. No advertising or analytics. You can also let this browser remember your choice for 180 days.</p><button type="button">Session only</button> <button type="button">Remember choice</button> <a href="legal.html#cookies">Details</a>';
    document.body.append(footer,panel);
    const settings = footer.querySelector('button');
    const [session,remember] = panel.querySelectorAll('button');
    const key='optica_choice';
    panel.hidden = document.cookie.split('; ').includes(key+'=remember');
    try { panel.hidden ||= sessionStorage.getItem(key)==='session'; } catch {}
    settings.onclick = () => { panel.hidden=false;session.focus(); };
    function choose(save) {
        document.cookie=key+'=remember; Max-Age='+(save?15552000:0)+'; Path=/; SameSite=Lax'+(location.protocol==='https:'?'; Secure':'');
        try { sessionStorage.setItem(key,'session'); } catch {}
        panel.hidden=true;
        settings.focus({preventScroll:true});
    }
    session.onclick=()=>choose(false);
    remember.onclick=()=>choose(true);
    document.addEventListener('submit', event => {
        const form=event.target;
        if (!form.matches('#profileForm,#passwordForm,#addressForm,#rxForm,#preferencesForm,#appointmentForm,#reviewForm')) return;
        if (!form.reportValidity()) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    },true);
});
