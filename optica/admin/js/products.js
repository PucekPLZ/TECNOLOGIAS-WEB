
document.addEventListener('DOMContentLoaded', () => {
    const tableBody = document.getElementById('productsTableBody');
    const searchInput = document.getElementById('productSearch');
    const statusSelect = document.getElementById('productStatus');
    const productCount = document.getElementById('productCount');

    const addProductForm = document.getElementById('addProductForm');
    const categorySelect = document.getElementById('productCategory');
    const brandSelect = document.getElementById('productBrand');
    const saveButton = document.getElementById('saveProductButton');
    const modalElement = document.getElementById('addProductModal');

    if (!tableBody) return;

    async function loadProducts() {
        tableBody.innerHTML = `
            <tr><td colspan="7" class="empty-state">Loading products...</td></tr>
        `;

        try {
            const params = new URLSearchParams({
                search: searchInput.value.trim(),
                status: statusSelect.value
            });

            const response = await fetch(`../php/admin/products.php?${params}`, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Optica-Request': 'products' }
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Unable to load products.');
            }

            const products = result.products;
            productCount.textContent = `${products.length} product(s) found`;

            if (products.length === 0) {
                tableBody.innerHTML = `
                    <tr><td colspan="7" class="empty-state">No products found.</td></tr>
                `;
                return;
            }

            tableBody.innerHTML = products.map(product => `
                <tr>
                    <td class="fw-semibold">${escapeHTML(product.name)}</td>
                    <td>${escapeHTML(product.category_name || '—')}</td>
                    <td>${escapeHTML(product.brand_name || '—')}</td>
                    <td>${escapeHTML(product.product_type)}</td>
                    <td>${product.price !== null ? Number(product.price).toFixed(2) + ' €' : '—'}</td>
                    <td>
                        <span class="status-pill">${escapeHTML(product.status)}</span>
                    </td>
                    <td class="text-nowrap">
                        <button class="btn btn-sm btn-outline-secondary edit-product-button"
                                data-id="${escapeHTML(product.id)}" type="button">
                            <i class="bi bi-pencil"></i> Edit
                        </button>
                        <button class="btn btn-sm btn-outline-danger delete-product-button"
                                data-id="${escapeHTML(product.id)}"
                                data-name="${escapeHTML(product.name)}" type="button">
                            <i class="bi bi-trash"></i> Delete
                        </button>
                    </td>
                </tr>
            `).join('');

        } catch (error) {
            console.error('Products error:', error);
            tableBody.innerHTML = `
                <tr><td colspan="7" class="empty-state text-danger">
                    Unable to load products.
                </td></tr>
            `;
            productCount.textContent = '';
        }
    }

    async function loadFormOptions() {
        categorySelect.innerHTML = '<option value="">Loading categories...</option>';
        brandSelect.innerHTML = '<option value="">Loading brands...</option>';

        const response = await fetch('../php/admin/products.php?action=options', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Optica-Request': 'products' }
        });

        const result = await response.json();

        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Unable to load form options.');
        }

        categorySelect.innerHTML = '<option value="">Select category</option>';

        result.categories.forEach(category => {
            const option = document.createElement('option');
            option.value = category.id;
            option.textContent = category.name;
            categorySelect.appendChild(option);
        });

        brandSelect.innerHTML = '<option value="">No brand</option>';

        result.brands.forEach(brand => {
            const option = document.createElement('option');
            option.value = brand.id;
            option.textContent = brand.name;
            brandSelect.appendChild(option);
        });
    }

    function showFormAlert(message, type = 'danger') {
        document.getElementById('addProductAlert').innerHTML = `
            <div class="alert alert-${type}" role="alert">
                ${escapeHTML(message)}
            </div>
        `;
    }

    function showPageAlert(message, type = 'success') {
        document.getElementById('admin-alert').innerHTML = `
            <div class="alert alert-${type} alert-dismissible fade show" role="alert">
                ${escapeHTML(message)}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        `;
    }

    function escapeHTML(value) {
        return String(value).replace(/[&<>"']/g, character => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        })[character]);
    }

    function resetProductForm() {
        addProductForm.reset();
        document.getElementById('productFormAction').value = 'create';
        document.getElementById('editProductId').value = '';
        document.getElementById('addProductModalLabel').textContent = 'Add product';
        saveButton.innerHTML = '<i class="bi bi-check-lg me-2"></i>Save product';
        document.getElementById('addProductAlert').innerHTML = '';
    }

    async function openEditProduct(productId) {
        resetProductForm();

        try {
            await loadFormOptions();

            const response = await fetch(
                `../php/admin/products.php?action=single&id=${encodeURIComponent(productId)}`,
                {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Optica-Request': 'products' }
                }
            );

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Unable to load product.');
            }

            const product = result.product;

            document.getElementById('productFormAction').value = 'update';
            document.getElementById('editProductId').value = product.id;
            document.getElementById('addProductModalLabel').textContent = 'Edit product';

            document.getElementById('productName').value = product.name;
            categorySelect.value = product.category_id;
            brandSelect.value = product.brand_id || '';
            document.getElementById('productType').value = product.product_type;
            document.getElementById('productStatusNew').value = product.status;
            document.getElementById('productShortDescription').value = product.short_description || '';
            document.getElementById('productDescription').value = product.description || '';
            document.getElementById('productSku').value = product.sku || '';
            document.getElementById('productPrice').value = product.price ?? '';
            document.getElementById('requiresPrescription').checked =
                Number(product.requires_prescription) === 1;

            bootstrap.Modal.getOrCreateInstance(modalElement).show();

        } catch (error) {
            console.error('Edit product error:', error);
            showPageAlert(error.message, 'danger');
        }
    }

    async function deleteProduct(productId, productName) {
        const confirmed = window.confirm(
            `Are you sure you want to delete "${productName}"?\n\nThis action cannot be undone.`
        );

        if (!confirmed) return;

        try {
            const formData = new FormData();
            formData.append('action', 'delete');
            formData.append('product_id', productId);

            const response = await fetch('../php/admin/products.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Optica-Request': 'products' },
                body: formData
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Unable to delete product.');
            }

            showPageAlert(result.message);
            await loadProducts();

        } catch (error) {
            console.error('Delete product error:', error);
            showPageAlert(error.message, 'danger');
        }
    }

    document.getElementById('addProductButton').addEventListener('click', async () => {
        resetProductForm();

        try {
            await loadFormOptions();
        } catch (error) {
            showFormAlert(error.message);
        }
    });

    tableBody.addEventListener('click', event => {
        const editButton = event.target.closest('.edit-product-button');
        const deleteButton = event.target.closest('.delete-product-button');

        if (editButton) {
            openEditProduct(editButton.dataset.id);
        }

        if (deleteButton) {
            deleteProduct(deleteButton.dataset.id, deleteButton.dataset.name);
        }
    });

    addProductForm.addEventListener('submit', async event => {
        event.preventDefault();

        saveButton.disabled = true;
        saveButton.innerHTML =
            '<span class="spinner-border spinner-border-sm me-2"></span>Saving...';

        try {
            const formData = new FormData(addProductForm);

            const response = await fetch('../php/admin/products.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Optica-Request': 'products' },
                body: formData
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Unable to save product.');
            }

            bootstrap.Modal.getOrCreateInstance(modalElement).hide();
            resetProductForm();
            await loadProducts();

            showPageAlert(result.message);

        } catch (error) {
            console.error('Save product error:', error);
            showFormAlert(error.message);
        } finally {
            saveButton.disabled = false;
            saveButton.innerHTML = '<i class="bi bi-check-lg me-2"></i>Save product';
        }
    });

    modalElement.addEventListener('hidden.bs.modal', resetProductForm);

    searchInput.addEventListener('input', loadProducts);
    statusSelect.addEventListener('change', loadProducts);

    loadProducts();
});
