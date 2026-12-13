/*
 * Checkout page: delivery method, address (or pickup store), note and
 * order summary. The server recalculates every amount when the order is
 * placed; the numbers shown here are only for the customer.
 */

document.addEventListener('DOMContentLoaded', async () => {

    const root = document.getElementById('checkoutRoot');
    const esc = Shop.escapeHtml;

    let data = null;                 // answer of checkout.php?action=init
    let method = 'standard';         // chosen delivery method
    let addressChoice = 'new';       // id of a saved address, or "new"
    let sending = false;

    load();

    // ---------- Loading ----------

    async function load(message = '') {
        try {
            const response = await fetch('php/checkout.php?action=init', {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });

            if (response.status === 401) {
                showLogin();
                return;
            }

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Request failed.');
            }

            data = result;
            start(message);

        } catch (error) {
            console.error('Checkout error:', error);
            root.innerHTML = '<p class="text-muted">We could not load the checkout. Please try again later.</p>';
        }
    }

    function showLogin() {
        root.innerHTML = `
            <p class="mb-3">Please log in or create an account to place your order.
               Your cart is saved and will be waiting for you.</p>
            <div class="d-flex flex-wrap gap-2">
                <a href="login.html" class="btn btn-navy">Log in</a>
                <a href="register.html" class="btn btn-light-green">Create an account</a>
            </div>`;
    }

    function showNotice(text, linkHref, linkText) {
        root.innerHTML = `
            <p class="mb-3">${esc(text)}</p>
            <a href="${linkHref}" class="btn btn-navy">${esc(linkText)}</a>`;
    }

    // Decide what to show: notices, or the checkout form
    function start(message) {
        const cart = data.cart;

        if (!cart.items.length) {
            showNotice('Your cart is empty.', 'catalog.html', 'Keep shopping');
            return;
        }

        if (cart.has_issues) {
            showNotice('Some items in your cart are no longer available. Please review your cart first.',
                'cart.html', 'Go to my cart');
            return;
        }

        if (cart.coupon && !cart.coupon.valid) {
            showNotice(`Your coupon ${cart.coupon.code} cannot be used: ${cart.coupon.message} Remove it from your cart to continue.`,
                'cart.html', 'Go to my cart');
            return;
        }

        const canPickup = data.stores.some(store => store.can_fulfil);

        // Keep the previous choice when it is still possible
        if (!data.shipping_methods.some(m => m.id === method) || (method === 'pickup' && !canPickup)) {
            method = 'standard';
        }

        if (!data.addresses.some(a => a.id === addressChoice)) {
            addressChoice = data.addresses.length ? data.addresses[0].id : 'new';
        }

        render();

        if (message) {
            setMessage(message);
        }
    }

    // ---------- Rendering ----------

    function priceText(option) {
        if (option.price > 0) return Shop.formatPrice(option.price);
        return 'Free';
    }

    function methodCard(option) {
        const pickupBlocked = option.id === 'pickup' && !data.stores.some(s => s.can_fulfil);

        let text = option.description;

        if (pickupBlocked) {
            text = 'Not available: no store has all your items in stock.';
        } else if (option.price > 0 && option.free_over) {
            text += `. Free over ${Shop.formatPrice(option.free_over)}`;
        }

        return `
            <label class="option-card${pickupBlocked ? ' option-card-disabled' : ''}">
                <input class="form-check-input" type="radio" name="method" value="${esc(option.id)}"
                       ${option.id === method ? 'checked' : ''} ${pickupBlocked ? 'disabled' : ''}>
                <span class="option-card-body">
                    <span class="option-card-title">${esc(option.name)}</span>
                    <span class="option-card-text">${esc(text)}</span>
                </span>
                <span class="option-card-price">${priceText(option)}</span>
            </label>`;
    }

    function addressCard(address) {
        const line2 = address.street_extra ? `, ${esc(address.street_extra)}` : '';
        const region = address.region ? `, ${esc(address.region)}` : '';

        return `
            <label class="option-card">
                <input class="form-check-input" type="radio" name="address" value="${esc(address.id)}"
                       ${address.id === addressChoice ? 'checked' : ''}>
                <span class="option-card-body">
                    <span class="option-card-title">${esc(address.recipient_name)}</span>
                    <span class="option-card-text">
                        ${esc(address.street)}${line2}<br>
                        ${esc(address.postal_code)} ${esc(address.city)}${region}
                        ${address.phone ? `<br>${esc(address.phone)}` : ''}
                    </span>
                </span>
            </label>`;
    }

    function field(id, label, attrs = '', required = true) {
        return `
            <div class="col-md-6">
                <label for="${id}" class="form-label">${label}${required ? '' : ' <span class="text-muted">(optional)</span>'}</label>
                <input class="form-control" id="${id}" ${attrs}>
            </div>`;
    }

    function newAddressForm() {
        const countries = Object.entries(data.countries)
            .map(([code, name]) => `<option value="${esc(code)}">${esc(name)}</option>`).join('');

        return `
            <div id="newAddress" class="row g-3 mt-1">
                ${field('addrName', 'Full name', 'autocomplete="name" maxlength="160"')}
                ${field('addrPhone', 'Phone', 'type="tel" autocomplete="tel" maxlength="30"', false)}
                <div class="col-12">
                    <label for="addrStreet" class="form-label">Address</label>
                    <input class="form-control" id="addrStreet" autocomplete="address-line1" maxlength="180">
                </div>
                ${field('addrExtra', 'Apartment, floor, etc.', 'autocomplete="address-line2" maxlength="180"', false)}
                ${field('addrCity', 'City', 'autocomplete="address-level2" maxlength="100"')}
                ${field('addrRegion', 'Province', 'autocomplete="address-level1" maxlength="100"', false)}
                ${field('addrPostal', 'Postal code', 'autocomplete="postal-code" inputmode="numeric" maxlength="5"')}
                <div class="col-md-6">
                    <label for="addrCountry" class="form-label">Country</label>
                    <select class="form-select" id="addrCountry">${countries}</select>
                </div>
            </div>`;
    }

    function addressStep() {
        const saved = data.addresses.map(addressCard).join('');

        return `
            <fieldset class="checkout-step" id="addressStep">
                <legend>Delivery address</legend>
                ${saved}
                <label class="option-card">
                    <input class="form-check-input" type="radio" name="address" value="new"
                           ${addressChoice === 'new' ? 'checked' : ''}>
                    <span class="option-card-body">
                        <span class="option-card-title">${data.addresses.length ? 'Use a new address' : 'Enter your address'}</span>
                    </span>
                </label>
                <div id="newAddressBox">${newAddressForm()}</div>
            </fieldset>`;
    }

    function pickupStep() {
        const options = data.stores.map(store => `
            <option value="${store.id}" ${store.can_fulfil ? '' : 'disabled'}>
                ${esc(store.name)} (${esc(store.street)}, ${esc(store.city)})${store.can_fulfil ? '' : ' - not enough stock'}
            </option>`).join('');

        return `
            <fieldset class="checkout-step" id="pickupStep">
                <legend>Pickup store</legend>
                <label for="pickupStore" class="visually-hidden">Pickup store</label>
                <select class="form-select" id="pickupStore">
                    <option value="">Choose a store</option>
                    ${options}
                </select>
            </fieldset>`;
    }

    function prescriptionStep() {
        const rxItems = data.cart.items.filter(item => item.requires_prescription);
        if (!rxItems.length) return '';

        const validRx = data.prescriptions || [];
        if (!validRx.length) {
            return `
                <fieldset class="checkout-step" id="prescriptionStep">
                    <legend>Prescriptions</legend>
                    <div class="product-note">
                        <p class="mb-2">One or more items in your order require a valid prescription, and you don&rsquo;t have an active prescription saved yet.</p>
                        <a href="account.html?tab=prescriptions" class="btn btn-sm btn-navy">Add prescription in My Account</a>
                    </div>
                </fieldset>`;
        }

        const rows = rxItems.map(item => {
            const opts = validRx.map(p =>
                `<option value="${esc(p.id)}"${item.prescription_id === p.id ? ' selected' : ''}>${esc(p.label)}</option>`
            ).join('');
            return `
                <div class="mb-3">
                    <label for="checkoutRx-${esc(item.variant_id)}" class="form-label fw-semibold">
                        ${esc(item.product_name)}${item.variant_name && item.variant_name !== 'Default' ? ' (' + esc(item.variant_name) + ')' : ''}
                    </label>
                    <select class="form-select" id="checkoutRx-${esc(item.variant_id)}" data-rx-variant="${esc(item.variant_id)}">
                        <option value="">Select a saved prescription&hellip;</option>
                        ${opts}
                    </select>
                </div>`;
        }).join('');

        return `
            <fieldset class="checkout-step" id="prescriptionStep">
                <legend>Prescriptions</legend>
                ${rows}
                <a href="account.html?tab=prescriptions" class="small text-decoration-underline">Add or manage prescriptions</a>
            </fieldset>`;
    }

    function render() {
        root.innerHTML = `
            <div class="row g-4">
                <div class="col-lg-7">
                    <form id="checkoutForm" novalidate>

                        <fieldset class="checkout-step">
                            <legend>Delivery method</legend>
                            ${data.shipping_methods.map(methodCard).join('')}
                        </fieldset>

                        ${addressStep()}
                        ${pickupStep()}
                        ${prescriptionStep()}

                        <div class="checkout-step">
                            <label for="orderNote" class="checkout-legend">
                                Note for your order <span class="text-muted">(optional)</span>
                            </label>
                            <textarea id="orderNote" class="form-control" rows="2" maxlength="500"></textarea>
                        </div>

                        <p class="small">Demo checkout only. Use fictitious data. <a href="legal.html#terms" target="_blank" rel="noopener">Terms and privacy (new tab)</a></p>
                        <p id="checkoutMessage" class="text-danger" role="alert"></p>

                        <button type="submit" id="placeOrder" class="btn btn-coral">Place order</button>
                    </form>
                </div>

                <div class="col-lg-5">
                    <div class="cart-summary" id="orderSummary"></div>
                </div>
            </div>`;

        const form = document.getElementById('checkoutForm');

        form.addEventListener('change', event => {
            if (event.target.name === 'method') method = event.target.value;
            if (event.target.name === 'address') addressChoice = event.target.value;
            updateVisibility();
        });

        form.addEventListener('submit', submit);

        updateVisibility();
    }

    // Show only the steps that apply to the chosen delivery method
    function updateVisibility() {
        const needsAddress = currentMethod().needs_address;

        document.getElementById('addressStep').classList.toggle('d-none', !needsAddress);
        document.getElementById('pickupStep').classList.toggle('d-none', needsAddress);
        document.getElementById('newAddressBox').classList.toggle('d-none', addressChoice !== 'new');

        renderSummary();
    }

    function currentMethod() {
        return data.shipping_methods.find(m => m.id === method);
    }

    function grandTotal() {
        return Math.round((data.cart.total + currentMethod().price) * 100) / 100;
    }

    function renderSummary() {
        const cart = data.cart;
        const shipping = currentMethod().price;

        const lines = cart.items.map(item => `
            <li class="d-flex justify-content-between gap-3 mb-2">
                <span>
                    ${esc(item.product_name)}
                    ${item.variant_name && item.variant_name !== 'Default' ? `<span class="text-muted">- ${esc(item.variant_name)}</span>` : ''}
                    <span class="text-muted">&times; ${item.quantity}</span>
                </span>
                <span class="text-nowrap">${Shop.formatPrice(item.line_total)}</span>
            </li>`).join('');

        document.getElementById('orderSummary').innerHTML = `
            <h2 class="h5 mb-3">Order summary</h2>
            <ul class="list-unstyled small mb-3">${lines}</ul>

            <dl class="d-flex justify-content-between mb-2">
                <dt class="fw-normal">Subtotal</dt><dd class="mb-0">${Shop.formatPrice(cart.subtotal)}</dd>
            </dl>
            ${cart.discount > 0 ? `
            <dl class="d-flex justify-content-between mb-2 text-success">
                <dt class="fw-normal">Discount (${esc(cart.coupon.code)})</dt>
                <dd class="mb-0">&minus;${Shop.formatPrice(cart.discount)}</dd>
            </dl>` : ''}
            <dl class="d-flex justify-content-between mb-2">
                <dt class="fw-normal">Shipping</dt><dd class="mb-0">${shipping > 0 ? Shop.formatPrice(shipping) : 'Free'}</dd>
            </dl>
            <dl class="cart-total d-flex justify-content-between mb-3">
                <dt>Total</dt><dd class="mb-0">${Shop.formatPrice(grandTotal())}</dd>
            </dl>

            <p class="small text-muted mb-2">Prices include VAT.</p>
            <p class="small text-muted mb-3">
                You will have ${data.payment_window_minutes} minutes to pay after placing the order.
            </p>
            <a href="cart.html" class="small">Edit my cart</a>`;
    }

    // ---------- Sending ----------

    function setMessage(text, field = null) {
        document.getElementById('checkoutMessage').textContent = text;

        if (field) {
            field.setAttribute('aria-invalid', 'true');
            field.focus();
        }
    }

    function value(id) {
        return document.getElementById(id).value.trim();
    }

    // Quick checks so obvious mistakes are caught before sending (the server checks everything again)
    function readNewAddress() {
        const required = [
            ['addrName', 'Please enter your full name.'],
            ['addrStreet', 'Please enter your address.'],
            ['addrCity', 'Please enter your city.']
        ];

        for (const [id, text] of required) {
            if (!value(id)) {
                setMessage(text, document.getElementById(id));
                return null;
            }
        }

        if (!/^\d{5}$/.test(value('addrPostal'))) {
            setMessage('Please enter a 5-digit postal code.', document.getElementById('addrPostal'));
            return null;
        }

        return {
            recipient_name: value('addrName'),
            phone: value('addrPhone'),
            street: value('addrStreet'),
            street_extra: value('addrExtra'),
            city: value('addrCity'),
            region: value('addrRegion'),
            postal_code: value('addrPostal'),
            country_code: value('addrCountry')
        };
    }

    async function submit(event) {
        event.preventDefault();

        if (sending) return;

        setMessage('');
        document.querySelectorAll('[aria-invalid]').forEach(el => el.removeAttribute('aria-invalid'));

        const payload = {
            action: 'place_order',
            delivery_method: method,
            note: value('orderNote'),
            expected_total: grandTotal()
        };

        if (currentMethod().needs_address) {
            if (addressChoice === 'new') {
                payload.address = readNewAddress();
                if (!payload.address) return;
            } else {
                payload.address_id = addressChoice;
            }
        } else {
            payload.pickup_store_id = Number(value('pickupStore')) || null;

            if (!payload.pickup_store_id) {
                setMessage('Please choose a pickup store.', document.getElementById('pickupStore'));
                return;
            }
        }

        const rxItems = data.cart.items.filter(item => item.requires_prescription);
        if (rxItems.length) {
            const prescriptions = {};
            for (const item of rxItems) {
                const sel = document.getElementById(`checkoutRx-${item.variant_id}`);
                const rxId = sel ? sel.value : item.prescription_id;
                if (!rxId) {
                    setMessage(
                        `Please select a valid prescription for ${item.product_name}.`,
                        sel || null
                    );
                    return;
                }
                prescriptions[item.variant_id] = rxId;
            }
            payload.prescriptions = prescriptions;
        }

        const button = document.getElementById('placeOrder');
        sending = true;
        button.disabled = true;
        button.textContent = 'Placing your order\u2026';

        try {
            const response = await fetch('php/checkout.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload)
            });

            const result = await response.json();

            if (response.status === 401) {
                showLogin();
                return;
            }

            if (!response.ok || !result.success) {
                sending = false;

                // The cart or the prices changed: reload everything and say why
                if (response.status === 409) {
                    await load(result.message);
                    return;
                }

                button.disabled = false;
                button.textContent = 'Place order';
                setMessage(result.message || 'We could not place your order.');
                return;
            }

            window.location.assign(`order-confirmation.html?number=${result.order.order_number}&placed=1`);

        } catch (error) {
            console.error('Place order error:', error);
            sending = false;
            button.disabled = false;
            button.textContent = 'Place order';
            setMessage('We could not place your order. Please check your connection and try again.');
        }
    }
});
