/*
 * Catalog page: filters, search, sorting and pagination.
 * The state lives in the URL, so results can be shared and bookmarked.
 */

document.addEventListener('DOMContentLoaded', async () => {

    const $ = id => document.getElementById(id);

    const form = $('filtersForm');
    const grid = $('productGrid');
    const pagination = $('pagination');
    const sortSelect = $('sortSelect');

    const PER_PAGE = 12;

    let filters = null;
    let requestId = 0;
    let typingTimer = null;

    const state = readUrl();

    // ---------- URL <-> state ----------

    function readUrl() {
        const params = new URLSearchParams(location.search);

        return {
            q: params.get('q') || '',
            category: params.get('category') || '',
            brand: (params.get('brand') || '').split(',').filter(Boolean),
            min_price: params.get('min_price') || '',
            max_price: params.get('max_price') || '',
            in_stock: params.get('in_stock') === '1',
            offers: params.get('offers') === '1',
            sort: params.get('sort') || 'newest',
            page: parseInt(params.get('page') || '1', 10) || 1
        };
    }

    function toParams() {
        const params = {};

        if (state.q) params.q = state.q;
        if (state.category) params.category = state.category;
        if (state.brand.length) params.brand = state.brand.join(',');
        if (state.min_price !== '') params.min_price = state.min_price;
        if (state.max_price !== '') params.max_price = state.max_price;
        if (state.in_stock) params.in_stock = '1';
        if (state.offers) params.offers = '1';
        if (state.sort !== 'newest') params.sort = state.sort;
        if (state.page > 1) params.page = String(state.page);

        return params;
    }

    function updateUrl() {
        const query = new URLSearchParams(toParams()).toString();
        history.replaceState(null, '', query ? `?${query}` : location.pathname);
    }

    // ---------- Filter controls ----------

    function renderFilters() {
        const radio = (value, label, count) => `
            <div class="form-check">
                <input class="form-check-input" type="radio" name="category"
                       id="cat-${Shop.escapeHtml(value || 'all')}" value="${Shop.escapeHtml(value)}">
                <label class="form-check-label" for="cat-${Shop.escapeHtml(value || 'all')}">
                    ${Shop.escapeHtml(label)}${count !== null ? ` <span class="text-muted">(${count})</span>` : ''}
                </label>
            </div>`;

        $('categoryFilter').innerHTML =
            radio('', 'All', null) +
            filters.categories.map(c => radio(c.slug, c.name, c.product_count)).join('');

        $('brandFilter').innerHTML = filters.brands.map(b => `
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="brand"
                       id="brand-${Shop.escapeHtml(b.slug)}" value="${Shop.escapeHtml(b.slug)}">
                <label class="form-check-label" for="brand-${Shop.escapeHtml(b.slug)}">
                    ${Shop.escapeHtml(b.name)} <span class="text-muted">(${b.product_count})</span>
                </label>
            </div>`).join('');

        $('minPrice').placeholder = `Min ${Math.floor(filters.price_range.min)}`;
        $('maxPrice').placeholder = `Max ${Math.ceil(filters.price_range.max)}`;
    }

    function stateToControls() {
        $('searchInput').value = state.q;
        $('minPrice').value = state.min_price;
        $('maxPrice').value = state.max_price;
        $('inStockOnly').checked = state.in_stock;
        $('offersOnly').checked = state.offers;
        sortSelect.value = state.sort;

        const selected = form.querySelector(`input[name="category"][value="${CSS.escape(state.category)}"]`)
            || form.querySelector('input[name="category"][value=""]');
        selected.checked = true;

        form.querySelectorAll('input[name="brand"]').forEach(box => {
            box.checked = state.brand.includes(box.value);
        });
    }

    // Keep only valid, non-negative numbers for the price fields
    function cleanPrice(value) {
        const text = value.trim();
        return text !== '' && !isNaN(text) && Number(text) >= 0 ? text : '';
    }

    function controlsToState() {
        state.q = $('searchInput').value.trim();
        state.category = form.querySelector('input[name="category"]:checked')?.value || '';
        state.brand = [...form.querySelectorAll('input[name="brand"]:checked')].map(box => box.value);
        state.min_price = cleanPrice($('minPrice').value);
        state.max_price = cleanPrice($('maxPrice').value);
        state.in_stock = $('inStockOnly').checked;
        state.offers = $('offersOnly').checked;
        state.sort = sortSelect.value;
        state.page = 1;
    }

    // ---------- Loading and rendering ----------

    async function load() {
        const currentRequest = ++requestId;
        grid.setAttribute('aria-busy', 'true');

        try {
            const data = await Shop.api({ action: 'list', per_page: PER_PAGE, ...toParams() });

            // Ignore answers that arrive after a newer request
            if (currentRequest !== requestId) return;

            state.page = data.pagination.page;
            renderResults(data);
            updateUrl();

        } catch (error) {
            if (currentRequest !== requestId) return;

            console.error('Catalog error:', error);
            grid.innerHTML = '<p class="text-muted">We could not load the products. Please try again later.</p>';
            pagination.innerHTML = '';
            $('resultCount').textContent = '';

        } finally {
            if (currentRequest === requestId) grid.removeAttribute('aria-busy');
        }
    }

    function renderResults(data) {
        const { products, pagination: info } = data;

        // Title
        const category = filters.categories.find(c => c.slug === state.category);
        let title = 'All products';

        if (state.q) {
            title = `Results for \u201C${state.q}\u201D`;
        } else if (category) {
            title = category.name;
        }

        $('catalogTitle').textContent = title;
        document.title = `${title} - ESVISION`;

        $('resultCount').textContent =
            info.total === 1 ? '1 product' : `${info.total} products`;

        // Grid
        if (!products.length) {
            grid.innerHTML = `
                <div class="col-12">
                    <p class="mb-3">No products match your filters.</p>
                    <button type="button" class="btn btn-navy" id="emptyClear">Clear filters</button>
                </div>`;
            pagination.innerHTML = '';
            return;
        }

        grid.innerHTML = products.map(Shop.productCard).join('');
        renderPagination(info);
    }

    // Page numbers: all of them when few, otherwise first, last and neighbours
    function renderPagination({ page, pages }) {
        if (pages <= 1) {
            pagination.innerHTML = '';
            return;
        }

        const numbers = [];

        for (let n = 1; n <= pages; n++) {
            if (pages <= 7 || n === 1 || n === pages || Math.abs(n - page) <= 1) {
                numbers.push(n);
            } else if (numbers[numbers.length - 1] !== '...') {
                numbers.push('...');
            }
        }

        const item = (label, target, { active = false, disabled = false } = {}) => `
            <li class="page-item${active ? ' active' : ''}${disabled ? ' disabled' : ''}">
                <button type="button" class="page-link" data-page="${target}"
                        ${active ? 'aria-current="page"' : ''} ${disabled ? 'disabled' : ''}>
                    ${label}
                </button>
            </li>`;

        pagination.innerHTML =
            item('Previous', page - 1, { disabled: page === 1 }) +
            numbers.map(n => n === '...'
                ? '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>'
                : item(n, n, { active: n === page })).join('') +
            item('Next', page + 1, { disabled: page === pages });
    }

    function clearFilters() {
        Object.assign(state, {
            q: '', category: '', brand: [], min_price: '', max_price: '',
            in_stock: false, offers: false, sort: 'newest', page: 1
        });
        stateToControls();
        load();
    }

    // ---------- Events ----------

    form.addEventListener('submit', event => event.preventDefault());

    // Text and price fields wait until the visitor stops typing
    form.addEventListener('input', event => {
        if (!event.target.matches('#searchInput, #minPrice, #maxPrice')) return;

        clearTimeout(typingTimer);
        typingTimer = setTimeout(() => {
            controlsToState();
            load();
        }, 400);
    });

    // Radios, checkboxes and the sort menu apply at once
    form.addEventListener('change', event => {
        if (event.target.matches('input[type="radio"], input[type="checkbox"]')) {
            controlsToState();
            load();
        }
    });

    sortSelect.addEventListener('change', () => {
        controlsToState();
        load();
    });

    $('clearFilters').addEventListener('click', clearFilters);

    grid.addEventListener('click', event => {
        if (event.target.id === 'emptyClear') clearFilters();
    });

    pagination.addEventListener('click', event => {
        const button = event.target.closest('button[data-page]');
        if (!button) return;

        state.page = parseInt(button.dataset.page, 10);
        load();
        window.scrollTo({ top: 0 });
    });

    // ---------- Start ----------

    try {
        filters = await Shop.api({ action: 'filters' });
    } catch (error) {
        console.error('Filters error:', error);
        grid.innerHTML = '<p class="text-muted">We could not load the shop. Please try again later.</p>';
        return;
    }

    renderFilters();
    stateToControls();
    load();
});

document.addEventListener('DOMContentLoaded',()=>{
    const min=document.getElementById('minPrice'), max=document.getElementById('maxPrice');
    if(!min || !max) return;
    const message=document.createElement('p');
    message.setAttribute('role','alert');
    message.className='text-danger small';
    max.closest('fieldset').append(message);
    function checkRange(){
        const invalid=min.valueAsNumber>max.valueAsNumber;
        message.textContent=invalid?'Maximum price must be at least the minimum.':
            (min.valueAsNumber<0 || max.valueAsNumber<0?'Prices cannot be negative.':'');
        max.setAttribute('aria-invalid',String(invalid || max.valueAsNumber<0));
        min.setAttribute('aria-invalid',String(min.valueAsNumber<0));
    }
    for (const field of [min,max]) field.addEventListener('input',checkRange);
    document.getElementById('clearFilters').addEventListener('click',checkRange);
});
