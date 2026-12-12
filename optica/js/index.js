/* Home page: categories, featured products and offers (from the database). */

document.addEventListener('DOMContentLoaded', async () => {

    const categoryTiles = document.getElementById('categoryTiles');
    const featuredList = document.getElementById('featuredProducts');
    const offersList = document.getElementById('offerProducts');

    if (!featuredList || !offersList || !categoryTiles) {
        return;
    }

    try {

        const data = await Shop.api({ action: 'home' });

        categoryTiles.innerHTML = data.categories.map(category => `
            <div class="col-6 col-lg-3">
                <a class="category-tile"
                   href="catalog.html?category=${encodeURIComponent(category.slug)}">
                    ${Shop.escapeHtml(category.name)}
                </a>
            </div>`).join('');

        renderProducts(featuredList, data.featured, 'featuredSection');
        renderProducts(offersList, data.offers, 'offersSection');

    } catch (error) {

        console.error('Home error:', error);

        featuredList.innerHTML =
            '<p class="text-muted">We could not load the products. Please try again later.</p>';

        document.getElementById('offersSection')?.classList.add('d-none');
    }

    // Show the products, or hide the whole section when there are none
    function renderProducts(container, products, sectionId) {

        if (!products.length) {
            document.getElementById(sectionId)?.classList.add('d-none');
            return;
        }

        container.innerHTML = products.map(Shop.productCard).join('');
    }
});
