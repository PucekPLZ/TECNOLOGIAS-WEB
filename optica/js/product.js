/* Product detail page: variant selection, stock status and add to cart. */

document.addEventListener('DOMContentLoaded', async () => {

    const root = document.getElementById('productRoot');
    const slug = new URLSearchParams(location.search).get('slug');

    const MAX_QUANTITY = 10;

    if (!slug) {
        showMessage('No product was selected.');
        return;
    }

    let product;

    try {
        product = (await Shop.api({ action: 'product', slug })).product;
    } catch (error) {
        console.error('Product error:', error);
        showMessage('We could not find this product.');
        return;
    }

    let selected = product.variants.find(v => v.in_stock) || product.variants[0];
    let customerPrescriptions = null; // null = guest/not loaded, array = logged-in user's prescriptions

    if (product.requires_prescription) {
        try {
            const rxRes = await fetch('php/prescriptions.php', {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });
            if (rxRes.ok) {
                const rxData = await rxRes.json();
                if (rxData.success) {
                    customerPrescriptions = (rxData.prescriptions || []).filter(p => !p.is_expired);
                }
            }
        } catch (err) {
            console.error('Prescription lookup error:', err);
        }
    }

    document.title = `${product.name} - ESVISION`;
    render();
    renderRelated();
    loadReviews();

    // ---------- Rendering ----------

    function showMessage(text) {
        root.innerHTML = `
            <p class="mb-3">${Shop.escapeHtml(text)}</p>
            <a href="catalog.html" class="btn btn-navy">Back to the shop</a>`;
    }

    function variantImage(variant) {
        const own = product.images.find(image => image.variant_id === variant.id);
        const general = product.images.find(image => !image.variant_id);
        return own || general || null;
    }

    function specRows() {
        const rows = [['SKU', selected.sku]];

        if (product.brand) rows.unshift(['Brand', product.brand.name]);
        if (selected.material) rows.push(['Material', selected.material]);
        if (selected.frame_shape) rows.push(['Shape', selected.frame_shape]);
        if (selected.lens_type) rows.push(['Lens type', selected.lens_type]);
        if (selected.sphere !== null) rows.push(['Sphere', selected.sphere.toFixed(2)]);

        return rows.map(([label, value]) => `
            <tr><th scope="row">${Shop.escapeHtml(label)}</th><td>${Shop.escapeHtml(value)}</td></tr>`).join('');
    }

    function render() {
        const rating = product.review_count > 0
            ? `<p class="text-muted mb-2">\u2605 ${product.rating_avg.toFixed(1)}
               (${product.review_count} ${product.review_count === 1 ? 'review' : 'reviews'})</p>`
            : '';

        let prescription = '';
        if (product.requires_prescription) {
            if (Array.isArray(customerPrescriptions)) {
                const options = customerPrescriptions.map(p =>
                    `<option value="${Shop.escapeHtml(p.id)}">${Shop.escapeHtml(p.label)}</option>`
                ).join('');
                prescription = `
                    <div class="product-note mb-3">
                        <p class="fw-semibold mb-2">This product requires a valid prescription.</p>
                        <label for="productPrescription" class="form-label small mb-1">Attach saved prescription</label>
                        <select id="productPrescription" class="form-select form-select-sm mb-2">
                            <option value="">Choose later in cart / checkout</option>
                            ${options}
                        </select>
                        <a href="account.html?tab=prescriptions" class="small text-decoration-underline">
                            ${customerPrescriptions.length ? 'Manage or add a prescription' : 'Add a prescription in My Account'}
                        </a>
                    </div>`;
            } else {
                prescription = '<p class="product-note">This product requires a valid prescription (you can attach it after logging in, in your cart or at checkout).</p>';
            }
        }

        const variants = product.variants.length > 1 ? `
            <fieldset class="mb-4">
                <legend class="filter-title">${product.product_type === 'contact_lenses' ? 'Power' : 'Option'}</legend>
                <div class="d-flex flex-wrap gap-2">
                    ${product.variants.map(v => `
                        <input type="radio" class="btn-check" name="variant" id="variant-${Shop.escapeHtml(v.id)}"
                               value="${Shop.escapeHtml(v.id)}" autocomplete="off"
                               ${v.id === selected.id ? 'checked' : ''}>
                        <label class="btn variant-btn${v.in_stock ? '' : ' variant-out'}"
                               for="variant-${Shop.escapeHtml(v.id)}">${Shop.escapeHtml(v.name)}</label>`).join('')}
                </div>
            </fieldset>` : '';

        root.innerHTML = `
            <nav aria-label="breadcrumb" class="mb-4 small">
                <a href="index.html">Home</a> /
                <a href="catalog.html?category=${encodeURIComponent(product.category.slug)}">${Shop.escapeHtml(product.category.name)}</a> /
                <span>${Shop.escapeHtml(product.name)}</span>
            </nav>

            <div class="row g-5">
                <div class="col-md-6">
                    <div class="product-gallery"><img id="mainImage" alt=""></div>
                </div>

                <div class="col-md-6">
                    ${product.brand ? `<p class="product-card-brand mb-1">${Shop.escapeHtml(product.brand.name)}</p>` : ''}
                    <h1 class="product-title">${Shop.escapeHtml(product.name)}</h1>
                    ${rating}
                    <p class="product-detail-price" id="price"></p>
                    <p>${Shop.escapeHtml(product.short_description || '')}</p>
                    ${prescription}

                    ${variants}

                    <p id="stockStatus" class="fw-semibold" aria-live="polite"></p>

                    <div class="d-flex align-items-end gap-3 mb-3">
                        <div>
                            <label for="quantity" class="filter-title">Quantity</label>
                            <input type="number" id="quantity" class="form-control quantity-input"
                                   min="1" value="1">
                        </div>
                        <button type="button" id="addToCart" class="btn btn-coral">Add to cart</button>
                    </div>

                    <p id="addMessage" class="small" role="status"></p>

                    ${product.description ? `<h2 class="h6 mt-4">Description</h2><p>${Shop.escapeHtml(product.description)}</p>` : ''}

                    <h2 class="h6 mt-4">Details</h2>
                    <table class="table table-sm product-specs"><tbody id="specs"></tbody></table>
                </div>
            </div>`;

        root.querySelectorAll('input[name="variant"]').forEach(input => {
            input.addEventListener('change', () => {
                selected = product.variants.find(v => v.id === input.value);
                updateVariant();
            });
        });

        document.getElementById('addToCart').addEventListener('click', addToCart);

        updateVariant();
    }

    // Refresh everything that depends on the chosen variant
    function updateVariant() {
        const image = variantImage(selected);
        const main = document.getElementById('mainImage');

        main.src = image ? image.url : (product.image || '');
        main.alt = image && image.alt ? image.alt : product.name;

        let price = `<span class="product-price">${Shop.formatPrice(selected.price)}</span>`;

        if (selected.compare_at_price) {
            const discount = Math.round((1 - selected.price / selected.compare_at_price) * 100);
            price += ` <s class="product-price-old">${Shop.formatPrice(selected.compare_at_price)}</s>
                       <span class="product-badge product-badge-sale position-static">-${discount}%</span>`;
        }

        document.getElementById('price').innerHTML = price;
        document.getElementById('specs').innerHTML = specRows();

        const status = document.getElementById('stockStatus');
        const quantity = document.getElementById('quantity');
        const button = document.getElementById('addToCart');

        if (!selected.in_stock) {
            status.textContent = 'Out of stock';
            status.className = 'fw-semibold text-danger';
        } else if (selected.low_stock) {
            status.textContent = `Only ${selected.available} left`;
            status.className = 'fw-semibold text-warning-emphasis';
        } else {
            status.textContent = 'In stock';
            status.className = 'fw-semibold text-success';
        }

        const max = Math.min(MAX_QUANTITY, selected.available);
        quantity.max = String(Math.max(max, 1));
        quantity.value = '1';
        quantity.disabled = !selected.in_stock;
        button.disabled = !selected.in_stock;

        setMessage('');
    }

    function setMessage(text, isError = false) {
        const message = document.getElementById('addMessage');
        message.textContent = text;
        message.className = 'small ' + (isError ? 'text-danger' : 'text-success');
    }

    async function addToCart() {
        const max = Math.min(MAX_QUANTITY, selected.available);
        const quantity = parseInt(document.getElementById('quantity').value, 10);

        if (!Number.isInteger(quantity) || quantity < 1 || quantity > max) {
            setMessage(`Please choose a quantity between 1 and ${max}.`, true);
            return;
        }

        try {
            const rxEl = document.getElementById('productPrescription');
            const prescriptionId = rxEl ? (rxEl.value || null) : null;
            await Cart.add(selected.id, quantity, prescriptionId);
            setMessage('Added to your cart. ');

            const link = document.createElement('a');
            link.href = 'cart.html';
            link.textContent = 'View cart';
            document.getElementById('addMessage').appendChild(link);
        } catch (error) {
            setMessage(error.message || 'We could not add this product.', true);
        }
    }

    function renderRelated() {
        if (!product.related.length) return;

        document.getElementById('relatedProducts').innerHTML = product.related.map(Shop.productCard).join('');
        document.getElementById('relatedSection').classList.remove('d-none');
    }

    async function loadReviews() {
        const section = document.getElementById('reviewsSection');
        if (!section) return;

        try {
            const res = await fetch('php/reviews.php?' + new URLSearchParams({ product_id: product.id }), {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });
            const data = await res.json();
            if (!res.ok || !data.success || !data.enabled) return;

            renderReviews(data);
        } catch (err) {
            console.error('Reviews error:', err);
        }
    }

    function renderReviews(data) {
        const section = document.getElementById('reviewsSection');
        if (!section) return;

        const stars = count => '\u2605'.repeat(count) + '\u2606'.repeat(5 - count);
        const listHtml = data.reviews.length
            ? data.reviews.map(r => `
                <article class="info-card mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                        <div>
                            <span class="review-stars me-2" aria-label="${r.rating} out of 5 stars">${stars(r.rating)}</span>
                            <strong>${Shop.escapeHtml(r.author)}</strong>
                            ${r.verified_purchase ? '<span class="status-badge status-confirmed ms-2">Verified purchase</span>' : ''}
                        </div>
                        <span class="small text-muted">${Shop.escapeHtml(Shop.formatDate(r.created_on))}</span>
                    </div>
                    ${r.title ? `<h3 class="h6 mb-1">${Shop.escapeHtml(r.title)}</h3>` : ''}
                    <p class="small mb-0">${Shop.escapeHtml(r.body)}</p>
                </article>`).join('')
            : '<p class="text-muted">No reviews yet. Be the first to review this product.</p>';

        const my = data.my_review;
        const formHtml = data.logged_in
            ? `
                <div class="info-card">
                    <h3 class="h5 mb-3">${my ? 'Update your review' : 'Write a review'}</h3>
                    <form id="reviewForm" novalidate>
                        <div class="mb-3">
                            <label for="reviewRating" class="form-label">Rating</label>
                            <select id="reviewRating" class="form-select">
                                ${[5, 4, 3, 2, 1].map(n =>
                                    `<option value="${n}"${(my ? my.rating : 5) === n ? ' selected' : ''}>${n} ${n === 1 ? 'star' : 'stars'}</option>`
                                ).join('')}
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="reviewTitle" class="form-label">Title <span class="text-muted">(optional)</span></label>
                            <input type="text" id="reviewTitle" class="form-control" maxlength="120" value="${Shop.escapeHtml(my && my.title ? my.title : '')}">
                        </div>
                        <div class="mb-3">
                            <label for="reviewBody" class="form-label">Your review</label>
                            <textarea id="reviewBody" class="form-control" rows="3" maxlength="1500" required>${Shop.escapeHtml(my ? my.body : '')}</textarea>
                        </div>
                        <p id="reviewMessage" class="small mb-2" role="status"></p>
                        <button type="submit" class="btn btn-coral">${my ? 'Update review' : 'Submit review'}</button>
                    </form>
                </div>`
            : `
                <div class="info-card">
                    <h3 class="h5 mb-2">Write a review</h3>
                    <p class="small text-muted mb-3">Please log in to share your experience with this product.</p>
                    <a href="login.html" class="btn btn-navy btn-sm">Log in</a>
                </div>`;

        section.innerHTML = `
            <h2 class="section-title">Customer reviews ${data.review_count ? `(${data.review_count} &middot; \u2605 ${data.rating_avg.toFixed(1)})` : ''}</h2>
            <div class="row g-4">
                <div class="col-lg-7">${listHtml}</div>
                <div class="col-lg-5">${formHtml}</div>
            </div>`;
        section.classList.remove('d-none');

        const form = document.getElementById('reviewForm');
        if (form) {
            form.addEventListener('submit', async event => {
                event.preventDefault();
                const msg = document.getElementById('reviewMessage');
                msg.textContent = '';
                msg.className = 'small mb-2';

                try {
                    const res = await fetch('php/reviews.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            action: 'save',
                            product_id: product.id,
                            rating: Number(document.getElementById('reviewRating').value),
                            title: document.getElementById('reviewTitle').value.trim(),
                            body: document.getElementById('reviewBody').value.trim()
                        })
                    });
                    const updated = await res.json();
                    if (!res.ok || !updated.success) {
                        throw new Error(updated.message || 'Could not submit review.');
                    }
                    renderReviews(updated);
                    const updatedMsg = document.getElementById('reviewMessage');
                    if (updatedMsg) {
                        updatedMsg.textContent = updated.message;
                        updatedMsg.className = 'small mb-2 text-success';
                    }
                } catch (err) {
                    msg.textContent = err.message;
                    msg.className = 'small mb-2 text-danger';
                }
            });
        }
    }
});
