/* "My orders": the customer's order history. */

document.addEventListener('DOMContentLoaded', async () => {

    const root = document.getElementById('ordersRoot');
    const esc = Shop.escapeHtml;

    try {
        const response = await fetch('php/orders.php?action=list', {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        });

        if (response.status === 401) {
            root.innerHTML = `
                <p class="mb-3">Please log in to see your orders.</p>
                <a href="login.html" class="btn btn-navy">Log in</a>`;
            return;
        }

        const result = await response.json();

        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Request failed.');
        }

        if (!result.orders.length) {
            root.innerHTML = `
                <p class="mb-3">You have not placed any orders yet.</p>
                <a href="catalog.html" class="btn btn-navy">Start shopping</a>`;
            return;
        }

        root.innerHTML = `
            <div class="table-responsive">
                <table class="table align-middle orders-table">
                    <caption class="visually-hidden">Your orders, newest first</caption>
                    <thead>
                        <tr>
                            <th scope="col">Order</th>
                            <th scope="col">Date</th>
                            <th scope="col">Items</th>
                            <th scope="col">Delivery</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="text-end">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${result.orders.map(order => `
                        <tr>
                            <th scope="row">
                                <a href="order-confirmation.html?number=${order.order_number}">#${order.order_number}</a>
                            </th>
                            <td>${esc(Shop.formatDate(order.placed_on))}</td>
                            <td>${order.item_count}</td>
                            <td>${esc(order.delivery_method)}</td>
                            <td><span class="status-badge status-${esc(order.status)}">${esc(Shop.orderStatusLabel(order.status, order.status === 'pending'))}</span></td>
                            <td class="text-end">${Shop.formatPrice(order.grand_total)}</td>
                        </tr>`).join('')}
                    </tbody>
                </table>
            </div>`;

    } catch (error) {
        console.error('Orders error:', error);
        root.innerHTML = '<p class="text-muted">We could not load your orders. Please try again later.</p>';
    }
});
