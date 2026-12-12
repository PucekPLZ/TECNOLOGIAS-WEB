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

    document.title = `${product.name} - Optica`;
    render();
    renderRelated();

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

        const prescription = product.requires_prescription
            ? '<p class="product-note">This product requires a valid prescription.</p>'
            : '';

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
            await Cart.add(selected.id, quantity);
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
});
