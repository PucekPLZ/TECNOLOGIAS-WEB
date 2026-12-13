/*
 * Cart module, shared by every page.
 *   Cart.get() / add(variantId, qty) / update(variantId, qty) / remove(variantId) / clear()
 *   Cart.applyCoupon(code) / removeCoupon()
 * It also keeps the number badge in the navbar up to date.
 */
const Cart = (() => {

    const ENDPOINT = 'php/cart.php';

    async function request(options = {}, query = '') {
        const response = await fetch(ENDPOINT + query, {
            credentials: 'same-origin',
            cache: 'no-store',
            ...options,
            headers: { 'Accept': 'application/json', ...(options.headers || {}) }
        });

        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Request failed.');
        }

        return data;
    }

    // Send a change and refresh the badge with the new total
    async function change(body) {
        const data = await request({
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        });

        setBadge(data.cart.item_count);
        return data.cart;
    }

    async function get() {
        const data = await request();
        setBadge(data.cart.item_count);
        return data.cart;
    }

    const add = (variantId, quantity, prescriptionId = null) => {
        const body = { action: 'add', variant_id: variantId, quantity };
        if (prescriptionId) body.prescription_id = prescriptionId;
        return change(body);
    };
    const update = (variantId, quantity) => change({ action: 'update', variant_id: variantId, quantity });
    const setPrescription = (variantId, prescriptionId) => change({ action: 'set_prescription', variant_id: variantId, prescription_id: prescriptionId || null });
    const remove = variantId => change({ action: 'remove', variant_id: variantId });
    const clear = () => change({ action: 'clear' });
    const applyCoupon = code => change({ action: 'apply_coupon', code });
    const removeCoupon = () => change({ action: 'remove_coupon' });

    // ---------- Navbar badge ----------

    let lastCount = 0;

    function setBadge(count) {
        lastCount = count;

        const badge = document.getElementById('cartCount');

        if (!badge) return;

        badge.textContent = count;
        badge.classList.toggle('d-none', count < 1);

        const link = document.getElementById('cartLink');
        if (link) link.setAttribute('aria-label', `Cart, ${count} ${count === 1 ? 'item' : 'items'}`);
    }

    async function refreshBadge() {
        try {
            const data = await request({}, '?action=count');
            setBadge(data.count);
        } catch (error) {
            console.error('Cart badge error:', error);
        }
    }

    // The navbar is loaded by navbar.js after the page, so wait for it
    document.addEventListener('DOMContentLoaded', () => {

        if (document.getElementById('cartCount')) {
            refreshBadge();
            return;
        }

        const container = document.getElementById('navbar-container');

        if (!container) return;

        const observer = new MutationObserver(() => {
            if (document.getElementById('cartCount')) {
                observer.disconnect();
                refreshBadge();
            }
        });

        observer.observe(container, { childList: true, subtree: true });
    });

    return { get, add, update, setPrescription, remove, clear, applyCoupon, removeCoupon, refreshBadge };
})();
