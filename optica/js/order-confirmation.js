/*
 * Order page: shows one order (used right after checkout and as the order
 * detail from "My orders"). While the order is unpaid it shows the (demo)
 * payment form inside #paymentAction and sends it to php/payment.php.
 */

document.addEventListener('DOMContentLoaded', async () => {

    const root = document.getElementById('orderRoot');
    const esc = Shop.escapeHtml;
    const params = new URLSearchParams(location.search);

    const number = params.get('number') || '';
    const justPlaced = params.get('placed') === '1';
    const justPaid = params.get('paid') === '1';

    if (!/^\d{1,18}$/.test(number)) {
        showMessage('We could not find that order.');
        return;
    }

    try {
        const response = await fetch('php/orders.php?' + new URLSearchParams({ action: 'get', number }), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        });

        if (response.status === 401) {
            root.innerHTML = `
                <p class="mb-3">Please log in to see your order.</p>
                <a href="login.html" class="btn btn-navy">Log in</a>`;
            return;
        }

        const result = await response.json();

        if (response.status === 404) {
            showMessage('We could not find that order.');
            return;
        }

        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Request failed.');
        }

        render(result.order);
        setUpPayment(result.order);

    } catch (error) {
        console.error('Order error:', error);
        showMessage('We could not load your order. Please try again later.');
    }

    function showMessage(text) {
        root.innerHTML = `
            <p class="mb-3">${esc(text)}</p>
            <a href="orders.html" class="btn btn-navy">My orders</a>`;
    }

    function addressHtml(address) {
        return `
            ${esc(address.recipient_name)}<br>
            ${esc(address.street)}${address.street_extra ? ', ' + esc(address.street_extra) : ''}<br>
            ${esc(address.postal_code)} ${esc(address.city)}${address.region ? ', ' + esc(address.region) : ''}
            ${address.phone ? '<br>' + esc(address.phone) : ''}`;
    }

    function deliveryHtml(order) {
        const delivery = order.delivery;
        let where = '';

        if (delivery.is_pickup && delivery.store) {
            where = `Pick up at ${esc(delivery.store.name)}<br>
                     ${esc(delivery.store.street)}, ${esc(delivery.store.city)}`;
        } else if (delivery.address) {
            where = addressHtml(delivery.address);
        }

        const shipment = delivery.shipment;
        let tracking = '';
        if (shipment) {
            const parts = [];
            if (shipment.carrier) parts.push(`Carrier: <strong>${esc(shipment.carrier)}</strong>`);
            if (shipment.status) parts.push(`Shipment status: <strong>${esc(Shop.orderStatusLabel(shipment.status, false))}</strong>`);
            if (shipment.tracking_number) parts.push(`Tracking number: <code>${esc(shipment.tracking_number)}</code>`);
            if (shipment.shipped_at) parts.push(`Shipped: ${esc(Shop.formatDate(shipment.shipped_at))}`);
            if (shipment.delivered_at) parts.push(`Delivered: ${esc(Shop.formatDate(shipment.delivered_at))}`);
            if (parts.length) {
                tracking = `<div class="small mt-2 pt-2 border-top">${parts.join('<br>')}</div>`;
            }
        }

        return `
            <p class="fw-semibold mb-1">${esc(delivery.name)}</p>
            <p class="mb-2">${where}</p>
            ${tracking}`;
    }

    function trackingProgressHtml(order) {
        if (order.status === 'cancelled' || order.status === 'refunded') {
            return `
                <div class="info-card mb-4">
                    <h2 class="h6 mb-1">Order &amp; shipment tracking</h2>
                    <p class="small text-danger mb-0">This order was ${esc(order.status)}.</p>
                </div>`;
        }

        const steps = order.delivery.is_pickup
            ? [
                ['pending', 'Order placed'],
                ['confirmed', 'Paid & confirmed'],
                ['processing', 'Preparing'],
                ['ready', 'Ready for pickup'],
                ['delivered', 'Collected']
            ]
            : [
                ['pending', 'Order placed'],
                ['confirmed', 'Paid & confirmed'],
                ['processing', 'Preparing'],
                ['shipped', 'Shipped'],
                ['delivered', 'Delivered']
            ];

        const orderMap = { pending: 0, confirmed: 1, processing: 2, ready: 3, shipped: 3, delivered: 4 };
        const currentIdx = orderMap[order.status] ?? 0;

        return `
            <div class="info-card mb-4">
                <h2 class="h6 mb-3">Order &amp; shipment tracking</h2>
                <ol class="tracking-steps">
                    ${steps.map(([, title], idx) => `
                        <li class="tracking-step${idx < currentIdx ? ' is-done' : (idx === currentIdx ? ' is-current' : '')}">
                            <span class="tracking-dot" aria-hidden="true"></span>
                            <span class="tracking-label">${esc(title)}</span>
                        </li>`).join('')}
                </ol>
            </div>`;
    }

    function render(order) {
        const label = Shop.orderStatusLabel(order.status, order.awaiting_payment);

        const banner = justPaid ? `
            <div class="product-note mb-4" role="status">
                Payment received. Thank you! Your order is confirmed and your PDF invoice has been generated.
            </div>` : justPlaced ? `
            <div class="product-note mb-4" role="status">
                Thank you! We have received your order.
            </div>` : '';

        let payment = '';

        if (order.awaiting_payment) {
            const minutes = Math.ceil(order.seconds_left / 60);

            payment = `
                <div class="product-note mb-4" role="status">
                    ${order.seconds_left > 0
                        ? `This order is waiting for payment. We will keep your items for about ${minutes} ${minutes === 1 ? 'minute' : 'minutes'}.`
                        : 'The time to pay has run out. The order may be cancelled at any moment.'}
                </div>
                <div id="paymentAction"></div>`;
        }

        const paidWith = order.payment && order.payment.status === 'paid'
            ? `<p class="small text-muted mb-3">Paid with ${esc(order.payment_options.methods[order.payment.method] || order.payment.method)}.</p>`
            : '';

        const items = order.items.map(item => `
            <li class="order-line">
                <div class="order-line-image">
                    ${item.image ? `<img src="${esc(item.image)}" alt="">` : ''}
                </div>
                <div class="order-line-info">
                    <p class="mb-0 fw-semibold">${esc(item.product_name)}</p>
                    ${item.variant ? `<p class="mb-0 small text-muted">${esc(item.variant)}</p>` : ''}
                    ${item.prescription_label ? `<p class="mb-0 small text-muted">Rx: ${esc(item.prescription_label)}</p>` : ''}
                    <p class="mb-0 small text-muted">${item.quantity} &times; ${Shop.formatPrice(item.unit_price)}</p>
                </div>
                <div class="text-end">
                    <p class="mb-0 fw-semibold">${Shop.formatPrice(item.line_total)}</p>
                    ${item.discount > 0 ? `<p class="mb-0 small text-success">&minus;${Shop.formatPrice(item.discount)} discount</p>` : ''}
                </div>
            </li>`).join('');

        const history = order.history.map(entry => `
            <li>
                <span class="fw-semibold">${esc(Shop.orderStatusLabel(entry.new_status, false))}</span>
                <span class="text-muted small"> - ${esc(Shop.formatDate(entry.changed_label))}</span>
            </li>`).join('');

        root.innerHTML = `
            ${banner}

            <div class="d-flex flex-wrap align-items-center gap-3 mb-4">
                <h1 class="section-title mb-0">Order #${order.order_number}</h1>
                <span class="status-badge status-${esc(order.status)}">${esc(label)}</span>
            </div>
            <p class="text-muted">Placed on ${esc(Shop.formatDate(order.placed_at))}</p>

            ${trackingProgressHtml(order)}
            ${payment}

            <div class="row g-4">
                <div class="col-lg-7">
                    <h2 class="h5 mb-3">Items</h2>
                    <ul class="list-unstyled order-lines">${items}</ul>
                </div>

                <div class="col-lg-5">
                    <div class="cart-summary mb-4">
                        <h2 class="h5 mb-3">Summary</h2>
                        <dl class="d-flex justify-content-between mb-2">
                            <dt class="fw-normal">Subtotal</dt><dd class="mb-0">${Shop.formatPrice(order.subtotal)}</dd>
                        </dl>
                        ${order.discount_total > 0 ? `
                        <dl class="d-flex justify-content-between mb-2 text-success">
                            <dt class="fw-normal">Discount${order.coupon_code ? ' (' + esc(order.coupon_code) + ')' : ''}</dt>
                            <dd class="mb-0">&minus;${Shop.formatPrice(order.discount_total)}</dd>
                        </dl>` : ''}
                        <dl class="d-flex justify-content-between mb-2">
                            <dt class="fw-normal">Shipping</dt>
                            <dd class="mb-0">${order.shipping_total > 0 ? Shop.formatPrice(order.shipping_total) : 'Free'}</dd>
                        </dl>
                        <dl class="cart-total d-flex justify-content-between mb-2">
                            <dt>Total</dt><dd class="mb-0">${Shop.formatPrice(order.grand_total)}</dd>
                        </dl>
                        <p class="small text-muted mb-0">Includes ${Shop.formatPrice(order.tax_total)} VAT.</p>
                        ${paidWith ? '<hr>' + paidWith.replace('mb-3', 'mb-0') : ''}
                    </div>

                    <div class="cart-summary mb-4">
                        <h2 class="h5 mb-3">Delivery</h2>
                        ${deliveryHtml(order)}
                    </div>

                    ${order.note ? `
                    <div class="cart-summary mb-4">
                        <h2 class="h5 mb-2">Your note</h2>
                        <p class="mb-0">${esc(order.note)}</p>
                    </div>` : ''}

                    <h2 class="h6">History</h2>
                    <ul class="list-unstyled mb-0">${history}</ul>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-5">
                <a href="php/invoice.php?number=${order.order_number}" target="_blank" rel="noopener" class="btn btn-coral">Download invoice (PDF)</a>
                <button type="button" id="emailInvoiceBtn" class="btn btn-navy">Email invoice (PDF)</button>
                <a href="orders.html" class="btn btn-light-green">All my orders</a>
                <a href="catalog.html" class="btn btn-light-green">Keep shopping</a>
            </div>
            <p id="invoiceEmailMessage" class="small mt-2 mb-0" role="status"></p>`;

        document.getElementById('emailInvoiceBtn')?.addEventListener('click', async () => {
            const btn = document.getElementById('emailInvoiceBtn');
            const msg = document.getElementById('invoiceEmailMessage');
            btn.disabled = true;
            btn.textContent = 'Sending\u2026';
            msg.textContent = '';
            msg.className = 'small mt-2 mb-0';

            try {
                const res = await fetch('php/invoice.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ action: 'email_invoice', order_number: order.order_number })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.message || 'Could not send invoice.');
                }
                msg.textContent = data.message;
                msg.className = 'small mt-2 mb-0 text-success';
            } catch (err) {
                msg.textContent = err.message;
                msg.className = 'small mt-2 mb-0 text-danger';
            } finally {
                btn.disabled = false;
                btn.textContent = 'Email invoice (PDF)';
            }
        });
    }
    // ---------- Payment (demo provider: nothing real is charged) ----------

    function setUpPayment(order) {

        const box = document.getElementById('paymentAction');

        if (!box || order.seconds_left <= 0) return;

        const options = Object.entries(order.payment_options.methods).map(([code, name], index) => `
            <label class="option-card">
                <input class="form-check-input" type="radio" name="payMethod" value="${esc(code)}"${index === 0 ? ' checked' : ''}>
                <span class="option-card-body">
                    <span class="option-card-title">${esc(name)}</span>
                </span>
            </label>`).join('');

        const decline = order.payment_options.demo_mode ? `
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="simulateDecline">
                <label class="form-check-label small" for="simulateDecline">
                    Demo: simulate a declined payment
                </label>
            </div>` : '';

        box.innerHTML = `
            <form id="paymentForm" class="checkout-step mb-4" novalidate>
                <fieldset>
                    <legend class="checkout-legend">Payment</legend>
                    ${order.payment_options.demo_mode
                        ? '<p class="small text-muted">This is a demo shop: no real payment is made and no card details are needed.</p>' : ''}
                    <div class="d-grid gap-2 mb-3">${options}</div>
                    ${decline}
                    <p id="paymentMessage" class="text-danger" role="alert"></p>
                    <button type="submit" class="btn btn-navy" id="payButton">
                        Pay ${Shop.formatPrice(order.grand_total)}
                    </button>
                </fieldset>
            </form>`;

        const form = document.getElementById('paymentForm');
        const message = document.getElementById('paymentMessage');
        const button = document.getElementById('payButton');

        form.addEventListener('submit', async event => {
            event.preventDefault();

            message.textContent = '';
            button.disabled = true;

            try {
                const response = await fetch('php/payment.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        order_number: order.order_number,
                        method: form.querySelector('input[name="payMethod"]:checked')?.value,
                        simulate_decline: !!document.getElementById('simulateDecline')?.checked
                    })
                });

                const result = await response.json();

                if (response.ok && result.success) {
                    // Reload the order: it now shows as paid and confirmed
                    location.href = 'order-confirmation.html?number=' + encodeURIComponent(order.order_number) + '&paid=1';
                    return;
                }

                message.textContent = result.message || 'We could not process your payment.';

                if (result.expired) {
                    setTimeout(() => location.reload(), 2500);
                    return;
                }

            } catch (error) {
                console.error('Payment error:', error);
                message.textContent = 'We could not process your payment. Please try again.';
            }

            button.disabled = false;
        });
    }
});
