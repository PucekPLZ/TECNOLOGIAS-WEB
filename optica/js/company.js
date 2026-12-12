/*
 * Company pages: brands, stores and the contact form.
 * Each block only runs on the page that has its elements.
 */

document.addEventListener('DOMContentLoaded', () => {
    loadBrands();
    loadStores();
    setUpContactForm();
});

const esc = value => Shop.escapeHtml(value);

// Only web links are allowed in href attributes
function safeUrl(url) {
    return /^https?:\/\//i.test(url || '') ? url : '';
}

// ---------- Brands page ----------

async function loadBrands() {

    const list = document.getElementById('brandsList');

    if (!list) return;

    try {
        const data = await Shop.api({ action: 'brands' });

        if (!data.brands.length) {
            list.innerHTML = '<p class="text-muted">There are no brands to show yet.</p>';
            return;
        }

        list.innerHTML = data.brands.map(brand => {
            const site = safeUrl(brand.website);

            return `
            <div class="col-sm-6 col-lg-4">
                <div class="info-card h-100 d-flex flex-column">
                    <h2 class="h5">${esc(brand.name)}</h2>
                    <p class="flex-grow-1">${esc(brand.description || '')}</p>
                    <p class="small text-muted">${brand.product_count} ${brand.product_count === 1 ? 'product' : 'products'}</p>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="catalog.html?brand=${encodeURIComponent(brand.slug)}" class="btn btn-navy btn-sm">
                            View products<span class="visually-hidden"> by ${esc(brand.name)}</span>
                        </a>
                        ${site ? `<a href="${esc(site)}" class="btn btn-light-green btn-sm" target="_blank" rel="noopener">
                            Website<span class="visually-hidden"> of ${esc(brand.name)}</span></a>` : ''}
                    </div>
                </div>
            </div>`;
        }).join('');

    } catch (error) {
        console.error('Brands error:', error);
        list.innerHTML = '<p class="text-muted">We could not load the brands. Please try again later.</p>';
    }
}

// ---------- Stores page ----------

async function loadStores() {

    const list = document.getElementById('storesList');

    if (!list) return;

    try {
        const data = await Shop.api({ action: 'stores' });

        if (!data.stores.length) {
            list.innerHTML = '<p class="text-muted">There are no stores to show yet.</p>';
            return;
        }

        list.innerHTML = data.stores.map(store => {
            const address = [store.street, [store.postal_code, store.city].filter(Boolean).join(' ')]
                .filter(Boolean).join(', ');
            const map = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(address);

            return `
            <div class="col-md-6">
                <div class="info-card h-100">
                    <h2 class="h5">${esc(store.name)}</h2>
                    <p class="mb-2">${esc(store.street)}<br>${esc(store.postal_code || '')} ${esc(store.city)}</p>
                    ${store.phone ? `<p class="mb-1">Phone: <a href="tel:${esc(store.phone.replace(/[^+\d]/g, ''))}">${esc(store.phone)}</a></p>` : ''}
                    ${store.email ? `<p class="mb-3">Email: <a href="mailto:${esc(store.email)}">${esc(store.email)}</a></p>` : ''}
                    <a href="${esc(map)}" class="btn btn-light-green btn-sm" target="_blank" rel="noopener">
                        Open in Maps<span class="visually-hidden"> (${esc(store.name)})</span>
                    </a>
                </div>
            </div>`;
        }).join('');

    } catch (error) {
        console.error('Stores error:', error);
        list.innerHTML = '<p class="text-muted">We could not load the stores. Please try again later.</p>';
    }
}

// ---------- Contact page ----------

async function setUpContactForm() {

    const form = document.getElementById('contactForm');

    if (!form) return;

    const fields = {
        name: document.getElementById('contactName'),
        email: document.getElementById('contactEmail'),
        subject: document.getElementById('contactSubject'),
        message: document.getElementById('contactMessage')
    };
    const errorBox = document.getElementById('contactError');
    const button = document.getElementById('contactButton');

    // Pre-fill the form for a logged-in customer
    try {
        const response = await fetch('php/contact.php', { credentials: 'same-origin', cache: 'no-store' });
        const data = await response.json();

        if (data.success && data.user) {
            fields.name.value = data.user.name;
            fields.email.value = data.user.email;
        }
    } catch (error) {
        console.error('Contact pre-fill error:', error);
    }

    // The same rules as the server, to give an answer before sending
    function validate() {
        const rules = {
            name: value => value.length < 2 ? 'Please enter your name (at least 2 characters).' : '',
            email: value => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) ? '' : 'Please enter a valid email address.',
            subject: value => value.length < 3 ? 'Please enter a subject (at least 3 characters).' : '',
            message: value => value.length < 10 ? 'Your message must have at least 10 characters.' : ''
        };

        let firstInvalid = null;

        Object.entries(fields).forEach(([key, input]) => {
            const problem = rules[key](input.value.trim());

            input.classList.toggle('is-invalid', problem !== '');
            input.setAttribute('aria-invalid', problem !== '' ? 'true' : 'false');
            input.parentElement.querySelector('.invalid-feedback').textContent = problem;

            if (problem && !firstInvalid) firstInvalid = input;
        });

        if (firstInvalid) firstInvalid.focus();

        return firstInvalid === null;
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();

        errorBox.textContent = '';

        if (!validate()) return;

        button.disabled = true;

        try {
            const response = await fetch('php/contact.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    name: fields.name.value,
                    email: fields.email.value,
                    subject: fields.subject.value,
                    message: fields.message.value,
                    website: document.getElementById('contactWebsite').value
                })
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Request failed.');
            }

            form.classList.add('d-none');
            const done = document.getElementById('contactDone');
            done.classList.remove('d-none');
            done.setAttribute('tabindex', '-1');
            done.focus();
            return;

        } catch (error) {
            errorBox.textContent = error.message || 'We could not send your message. Please try again.';
        }

        button.disabled = false;
    });
}
