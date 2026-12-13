/* Cart page: list of lines, quantity changes, removal and order summary. */

document.addEventListener('DOMContentLoaded', async () => {

    const root = document.getElementById('cartRoot');
    const message = document.getElementById('cartMessage');
    let customerPrescriptions = null; // null when guest, array when logged in

    async function loadPrescriptionsIfNeeded(cart) {
        if (customerPrescriptions !== null || !cart.items.some(i => i.requires_prescription)) {
            return;
        }
        try {
            const res = await fetch('php/prescriptions.php', {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });
            if (res.ok) {
                const data = await res.json();
                if (data.success) {
                    customerPrescriptions = (data.prescriptions || []).filter(p => !p.is_expired);
                }
            }
        } catch (err) {
            console.error('Prescription load error:', err);
        }
    }

    function showError(text) {
        message.textContent = text || '';
    }

    function lineHtml(item) {
        const name = Shop.escapeHtml(item.product_name);
        const variant = item.variant_name && item.variant_name !== 'Default'
            ? `<p class="mb-1 small text-muted">${Shop.escapeHtml(item.variant_name)}</p>` : '';
        const brand = item.brand
            ? `<p class="product-card-brand mb-0">${Shop.escapeHtml(item.brand)}</p>` : '';
        const old = item.compare_at_price
            ? ` <s class="product-price-old">${Shop.formatPrice(item.compare_at_price)}</s>` : '';
        const issue = item.issue
            ? `<p class="small text-danger mb-1">${Shop.escapeHtml(item.issue_message)}</p>` : '';
        let prescription = '';
        if (item.requires_prescription) {
            if (Array.isArray(customerPrescriptions)) {
                const opts = customerPrescriptions.map(p =>
                    `<option value="${Shop.escapeHtml(p.id)}"${item.prescription_id === p.id ? ' selected' : ''}>${Shop.escapeHtml(p.label)}</option>`
                ).join('');
                prescription = `
                    <div class="mt-1 mb-2">
                        <label for="rx-${Shop.escapeHtml(item.variant_id)}" class="small fw-semibold d-block mb-1">
                            Prescription ${item.prescription_id ? '' : '<span class="text-danger">(required at checkout)</span>'}
                        </label>
                        <select id="rx-${Shop.escapeHtml(item.variant_id)}" class="form-select form-select-sm" data-action="prescription">
                            <option value="">Select a prescription&hellip;</option>
                            ${opts}
                        </select>
                        <a href="account.html?tab=prescriptions" class="small text-decoration-underline">Add or manage prescriptions</a>
                    </div>`;
            } else {
                prescription = '<p class="small mb-1">Prescription required (attach after <a href="login.html" class="text-decoration-underline">logging in</a>).</p>';
            }
        }
        const image = item.image
            ? `<img src="${Shop.escapeHtml(item.image)}" alt="" class="cart-line-image">` : '';

        // An item that is out of stock or unavailable cannot be changed, only removed
        const canEdit = item.issue !== 'unavailable' && item.issue !== 'out_of_stock';

        return `
            <li class="cart-line" data-variant="${Shop.escapeHtml(item.variant_id)}">
                <a href="product.html?slug=${encodeURIComponent(item.slug)}" class="cart-line-media" aria-label="View ${name}">${image}</a>

                <div class="cart-line-info">
                    ${brand}
                    <h2 class="h6 mb-1">
                        <a href="product.html?slug=${encodeURIComponent(item.slug)}">${name}</a>
                    </h2>
                    ${variant}${prescription}${issue}
                    <p class="mb-0">${Shop.formatPrice(item.unit_price)}${old}</p>
                </div>

                <div class="cart-line-actions">
                    <label for="qty-${Shop.escapeHtml(item.variant_id)}" class="visually-hidden">
                        Quantity of ${name}
                    </label>
                    <input type="number" id="qty-${Shop.escapeHtml(item.variant_id)}"
                           class="form-control quantity-input" value="${item.quantity}"
                           min="1" max="${Math.max(item.max_quantity, 1)}"
                           data-action="quantity" ${canEdit ? '' : 'disabled'}>
                    <button type="button" class="btn btn-link text-danger p-0" data-action="remove">
                        Remove<span class="visually-hidden"> ${name}</span>
                    </button>
                </div>

                <p class="cart-line-total mb-0">${item.issue ? '&mdash;' : Shop.formatPrice(item.line_total)}</p>
            </li>`;
    }

    // Coupon box: the applied coupon (if any) and a form to enter a code
    function couponHtml(coupon) {
        const applied = coupon ? `
            <div class="coupon-applied mb-3">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div>
                        <p class="mb-0 fw-semibold">${Shop.escapeHtml(coupon.code)}</p>
                        ${coupon.name ? `<p class="mb-0 small text-muted">${Shop.escapeHtml(coupon.name)}</p>` : ''}
                    </div>
                    <button type="button" class="btn btn-link text-danger p-0 small" id="removeCoupon">
                        Remove<span class="visually-hidden"> coupon ${Shop.escapeHtml(coupon.code)}</span>
                    </button>
                </div>
                ${coupon.valid ? '' : `<p class="small text-danger mt-2 mb-0">${Shop.escapeHtml(coupon.message)}</p>`}
            </div>` : '';

        return `
            ${applied}
            <form id="couponForm" class="mb-3" novalidate>
                <label for="couponCode" class="filter-title">Coupon code</label>
                <div class="input-group">
                    <input type="text" id="couponCode" class="form-control text-uppercase"
                           maxlength="40" autocomplete="off" spellcheck="false">
                    <button type="submit" class="btn btn-light-green">Apply</button>
                </div>
                <p id="couponMessage" class="small text-danger mt-1 mb-0" role="alert"></p>
            </form>`;
    }

    function render(cart) {

        if (!cart.items.length) {
            root.innerHTML = `
                <p class="mb-3">Your cart is empty.</p>
                <a href="catalog.html" class="btn btn-navy">Browse the shop</a>`;
            return;
        }

        root.innerHTML = `
            <div class="row g-4">
                <div class="col-lg-8">
                    <ul class="cart-lines">${cart.items.map(lineHtml).join('')}</ul>
                    <button type="button" class="btn btn-link text-muted p-0 mt-3" id="clearCart">
                        Empty cart
                    </button>
                </div>

                <div class="col-lg-4">
                    <div class="cart-summary">
                        <h2 class="h5 mb-3">Order summary</h2>

                        ${couponHtml(cart.coupon)}

                        <dl class="d-flex justify-content-between mb-2">
                            <dt class="fw-normal">Subtotal (${cart.item_count} ${cart.item_count === 1 ? 'item' : 'items'})</dt>
                            <dd class="mb-0">${Shop.formatPrice(cart.subtotal)}</dd>
                        </dl>

                        ${cart.coupon && cart.coupon.valid && cart.discount > 0 ? `
                        <dl class="d-flex justify-content-between mb-2 text-success">
                            <dt class="fw-normal">Discount (${Shop.escapeHtml(cart.coupon.code)})</dt>
                            <dd class="mb-0">&minus;${Shop.formatPrice(cart.discount)}</dd>
                        </dl>` : ''}

                        <dl class="cart-total d-flex justify-content-between mb-3">
                            <dt>Estimated total</dt>
                            <dd class="mb-0">${Shop.formatPrice(cart.total)}</dd>
                        </dl>

                        <p class="small text-muted">
                            Prices include VAT. Shipping is calculated at checkout.
                        </p>

                        ${cart.has_issues
                            ? '<p class="small text-danger">Please fix the items marked above before you continue.</p>'
                            : ''}

                        <a href="checkout.html"
                           class="btn btn-navy w-100${cart.has_issues || cart.item_count < 1 ? ' disabled' : ''}"
                           ${cart.has_issues || cart.item_count < 1 ? 'aria-disabled="true" tabindex="-1"' : ''}>
                            Continue to checkout
                        </a>
                        <a href="catalog.html" class="btn btn-light-green w-100 mt-2">Keep shopping</a>
                    </div>
                </div>
            </div>`;
    }

    // Run a cart change and redraw; on failure show why and restore the lines
    async function run(task) {
        showError('');

        try {
            const cart = await task();
            await loadPrescriptionsIfNeeded(cart);
            render(cart);
        } catch (error) {
            showError(error.message);

            try {
                const cart = await Cart.get();
                await loadPrescriptionsIfNeeded(cart);
                render(cart);
            } catch (reloadError) {
                console.error('Cart reload error:', reloadError);
            }
        }
    }

    root.addEventListener('change', event => {
        const rxSelect = event.target.closest('select[data-action="prescription"]');
        if (rxSelect) {
            const variantId = rxSelect.closest('.cart-line').dataset.variant;
            run(() => Cart.setPrescription(variantId, rxSelect.value || null));
            return;
        }

        const input = event.target.closest('input[data-action="quantity"]');
        if (!input) return;

        const variantId = input.closest('.cart-line').dataset.variant;
        run(() => Cart.update(variantId, parseInt(input.value, 10)));
    });

    // Apply a coupon: errors stay next to the form so the typed code is not lost
    root.addEventListener('submit', async event => {
        if (event.target.id !== 'couponForm') return;

        event.preventDefault();

        const code = document.getElementById('couponCode').value.trim();
        const couponMessage = document.getElementById('couponMessage');
        const button = event.target.querySelector('button[type="submit"]');

        couponMessage.textContent = '';

        if (!code) {
            couponMessage.textContent = 'Please enter a coupon code.';
            return;
        }

        button.disabled = true;

        try {
            render(await Cart.applyCoupon(code));
        } catch (error) {
            couponMessage.textContent = error.message;
            button.disabled = false;
        }
    });

    root.addEventListener('click', event => {
        if (event.target.id === 'removeCoupon') {
            run(() => Cart.removeCoupon());
            return;
        }

        const remove = event.target.closest('[data-action="remove"]');

        if (remove) {
            const variantId = remove.closest('.cart-line').dataset.variant;
            run(() => Cart.remove(variantId));
            return;
        }

        if (event.target.id === 'clearCart') {
            run(() => Cart.clear());
        }
    });

    try {
        const cart = await Cart.get();
        await loadPrescriptionsIfNeeded(cart);
        render(cart);
    } catch (error) {
        console.error('Cart error:', error);
        root.innerHTML = '<p class="text-muted">We could not load your cart. Please try again later.</p>';
    }
});
