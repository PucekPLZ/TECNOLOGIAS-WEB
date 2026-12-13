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

        let statusFilter = 'all';

        function trackingCell(order) {
            if (order.status === 'cancelled' || order.status === 'refunded') {
                return '<span class="small text-muted">—</span>';
            }
            const parts = [];
            if (order.shipment_status) {
                parts.push(esc(Shop.orderStatusLabel(order.shipment_status, false)));
            }
            if (order.tracking_number) {
                parts.push(`<code>${esc(order.tracking_number)}</code>`);
            }
            return parts.length
                ? `<span class="small">${parts.join('<br>')}</span>`
                : '<span class="small text-muted">Pending dispatch</span>';
        }

        function renderTable() {
            const filtered = statusFilter === 'all'
                ? result.orders
                : result.orders.filter(o => o.status === statusFilter);

            const rows = filtered.length
                ? filtered.map(order => `
                    <tr>
                        <th scope="row">
                            <a href="order-confirmation.html?number=${order.order_number}">#${order.order_number}</a>
                        </th>
                        <td>${esc(Shop.formatDate(order.placed_on))}</td>
                        <td>${order.item_count}</td>
                        <td>${esc(order.delivery_method)}</td>
                        <td>${trackingCell(order)}</td>
                        <td><span class="status-badge status-${esc(order.status)}">${esc(Shop.orderStatusLabel(order.status, order.status === 'pending'))}</span></td>
                        <td class="text-end">${Shop.formatPrice(order.grand_total)}</td>
                        <td class="text-end text-nowrap">
                            <a href="order-confirmation.html?number=${order.order_number}" class="btn btn-sm btn-light-green me-1">Track</a>
                            <a href="php/invoice.php?number=${order.order_number}" target="_blank" rel="noopener" class="btn btn-sm btn-navy">PDF</a>
                        </td>
                    </tr>`).join('')
                : '<tr><td colspan="8" class="text-muted text-center py-4">No orders match the selected status.</td></tr>';

            root.innerHTML = `
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                    <p class="small text-muted mb-0">Showing ${filtered.length} of ${result.orders.length} orders</p>
                    <div class="d-flex align-items-center gap-2">
                        <label for="orderStatusFilter" class="small fw-semibold mb-0">Filter by status:</label>
                        <select id="orderStatusFilter" class="form-select form-select-sm w-auto">
                            <option value="all"${statusFilter === 'all' ? ' selected' : ''}>All statuses</option>
                            <option value="pending"${statusFilter === 'pending' ? ' selected' : ''}>Pending</option>
                            <option value="confirmed"${statusFilter === 'confirmed' ? ' selected' : ''}>Confirmed</option>
                            <option value="processing"${statusFilter === 'processing' ? ' selected' : ''}>Processing</option>
                            <option value="ready"${statusFilter === 'ready' ? ' selected' : ''}>Ready</option>
                            <option value="shipped"${statusFilter === 'shipped' ? ' selected' : ''}>Shipped</option>
                            <option value="delivered"${statusFilter === 'delivered' ? ' selected' : ''}>Delivered</option>
                            <option value="cancelled"${statusFilter === 'cancelled' ? ' selected' : ''}>Cancelled</option>
                        </select>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table align-middle orders-table">
                        <caption class="visually-hidden">Your orders, newest first</caption>
                        <thead>
                            <tr>
                                <th scope="col">Order</th>
                                <th scope="col">Date</th>
                                <th scope="col">Items</th>
                                <th scope="col">Delivery</th>
                                <th scope="col">Tracking</th>
                                <th scope="col">Status</th>
                                <th scope="col" class="text-end">Total</th>
                                <th scope="col" class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>${rows}</tbody>
                    </table>
                </div>`;

            document.getElementById('orderStatusFilter').addEventListener('change', event => {
                statusFilter = event.target.value;
                renderTable();
            });
        }

        renderTable();

    } catch (error) {
        console.error('Orders error:', error);
        root.innerHTML = '<p class="text-muted">We could not load your orders. Please try again later.</p>';
    }
});
