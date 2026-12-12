/*
 * Shared helpers for the public shop pages
 * (home, catalog, product detail, cart).
 */
const Shop = (() => {

    const currency = new Intl.NumberFormat('es-ES', {
        style: 'currency',
        currency: 'EUR'
    });

    function formatPrice(amount) {
        return currency.format(amount);
    }

    // Escape text before inserting it into HTML
    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    // Call the catalog API and return the parsed JSON
    async function api(params) {
        const response = await fetch(
            'php/catalog.php?' + new URLSearchParams(params),
            { headers: { 'Accept': 'application/json' }, cache: 'no-store' }
        );

        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Request failed.');
        }

        return data;
    }

    // Price line: "From 89,00 €" and the old price when discounted
    function priceHtml(product) {
        const from = product.min_price !== product.max_price ? 'From ' : '';
        let html = `<span class="product-price">${from}${formatPrice(product.min_price)}</span>`;

        if (product.compare_at_price) {
            html += ` <s class="product-price-old">${formatPrice(product.compare_at_price)}</s>`;
        }

        return html;
    }

    // One product card, as a Bootstrap column
    function productCard(product) {
        const badges = [];

        if (product.discount_pct) {
            badges.push(`<span class="product-badge product-badge-sale">-${product.discount_pct}%</span>`);
        }

        if (!product.in_stock) {
            badges.push('<span class="product-badge product-badge-out">Out of stock</span>');
        }

        const brand = product.brand
            ? `<p class="product-card-brand">${escapeHtml(product.brand.name)}</p>`
            : '';

        const image = product.image
            ? `<img src="${escapeHtml(product.image)}" alt="${escapeHtml(product.image_alt)}" loading="lazy">`
            : '';

        return `
            <div class="col-6 col-md-4 col-lg-3">
                <a class="product-card" href="product.html?slug=${encodeURIComponent(product.slug)}">
                    <div class="product-card-image">${image}${badges.join('')}</div>
                    <div class="product-card-body">
                        ${brand}
                        <h3 class="product-card-name">${escapeHtml(product.name)}</h3>
                        <p class="product-card-price">${priceHtml(product)}</p>
                    </div>
                </a>
            </div>`;
    }

    return { formatPrice, escapeHtml, api, priceHtml, productCard };
})();
