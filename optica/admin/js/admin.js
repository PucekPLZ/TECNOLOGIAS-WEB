document.addEventListener('DOMContentLoaded', async () => {
    const page = document.body.dataset.page || 'dashboard';
    const sidebarHost = document.getElementById('admin-sidebar-container');
    const alertHost = document.getElementById('admin-alert');

    // Verify administrator access before displaying the admin interface.
    try {
        const accessResponse = await fetch('../php/admin/check_access.php', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const accessData = await accessResponse.json();

        if (!accessResponse.ok || !accessData.authorized) {
            window.location.href = accessData.redirect || '../login.html';
            return;
        }

        const name = accessData.user?.name || 'Administrator';
        document.querySelectorAll('[data-admin-name]').forEach(element => element.textContent = name);
        const initials = name.trim().split(/\s+/).slice(0, 2).map(part => part[0]).join('').toUpperCase();
        document.querySelectorAll('[data-admin-initials]').forEach(element => element.textContent = initials || 'A');
        // Load dashboard statistics
        if (page === 'dashboard') {
            try {
                const response = await fetch('../php/admin/dashboard_stats.php', {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' }
                });

                const stats = await response.json();

                if (!response.ok || !stats.success) {
                    throw new Error('Dashboard statistics could not be loaded.');
                }

                document.getElementById('totalProducts').textContent =
                    stats.total_products;

            } catch (error) {
                console.error('Dashboard statistics error:', error);
                document.getElementById('totalProducts').textContent = '—';
            }
        }
    } catch (error) {
        console.error('Admin access check failed:', error);
        if (alertHost) {
            alertHost.innerHTML = '<div class="alert alert-danger admin-alert">Unable to verify administrator access. Please refresh the page.</div>';
        }
        return;
    }

    // Load the shared sidebar component.
    try {
        const response = await fetch('sidebar.html');
        if (!response.ok) throw new Error('Sidebar could not be loaded.');
        sidebarHost.innerHTML = await response.text();
        const activeLink = sidebarHost.querySelector(`[data-page="${page}"]`);
        if (activeLink) activeLink.classList.add('active');

        sidebarHost.querySelectorAll('[data-placeholder]').forEach(link => {
            link.addEventListener('click', event => {
                event.preventDefault();
                const label = link.dataset.placeholder;
                if (alertHost) {
                    alertHost.innerHTML = `<div class="alert alert-info admin-alert">${label} management will be implemented in a later project stage.</div>`;
                }
            });
        });
    } catch (error) {
        console.error('Sidebar error:', error);
    }

    const menuButton = document.getElementById('adminMenuButton');
    if (menuButton) {
        menuButton.addEventListener('click', () => sidebarHost.querySelector('.admin-sidebar')?.classList.toggle('open'));
    }

    const logoutButton = document.getElementById('adminLogoutButton');
    if (logoutButton) {
        logoutButton.addEventListener('click', async () => {
            logoutButton.disabled = true;
            try {
                const body = new URLSearchParams({ action: 'logout' });
                const response = await fetch('../php/authentication.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body
                });
                const result = await response.json();
                if (result.success) window.location.href = '../index.html';
                else throw new Error(result.message || 'Logout failed.');
            } catch (error) {
                logoutButton.disabled = false;
                if (alertHost) alertHost.innerHTML = `<div class="alert alert-danger admin-alert">${error.message}</div>`;
            }
        });
    }
});
