document.addEventListener('DOMContentLoaded', async () => {
    const page = document.body.dataset.page === 'products' ? 'products' : new URLSearchParams(location.search).get('section') || 'dashboard';
    const sidebarHost = document.getElementById('admin-sidebar-container');
    const alertHost = document.getElementById('admin-alert');

    let purchasing = false, sections, role;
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

        ({purchasing, sections, role} = accessData);
        if (!sections.includes('*') && !sections.includes(page)) {
            location.replace('dashboard.html?section=' + sections[0]);
            return;
        }
        const badge = document.querySelector('[data-panel-role]');
        if (badge) badge.textContent = role === 'admin' ? 'Administrator' : role === 'staff' ? 'Staff' : 'Optician';
        const name = accessData.user?.name || 'Administrator';
        document.querySelectorAll('[data-admin-name]').forEach(element => element.textContent = name);
        const initials = name.trim().split(/\s+/).slice(0, 2).map(part => part[0]).join('').toUpperCase();
        document.querySelectorAll('[data-admin-initials]').forEach(element => element.textContent = initials || 'A');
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
        if (!sections.includes('*')) {
            sidebarHost.querySelectorAll('[data-page]').forEach(a => {
                if (!sections.includes(a.dataset.page)) a.remove();
            });
            sidebarHost.querySelectorAll('.sidebar-label').forEach(label => label.remove());
            sidebarHost.querySelector('.admin-brand span').textContent = role.toUpperCase();
            sidebarHost.querySelector('.admin-brand').href = 'dashboard.html?section=' + sections[0];
        }
        if (!purchasing) sidebarHost.querySelectorAll('[data-page="suppliers"], [data-page="purchases"]').forEach(a=>a.remove());
        const activeLink = [...sidebarHost.querySelectorAll("[data-page]")].find(a => a.dataset.page === page);
        if (activeLink) activeLink.classList.add('active');

    } catch (error) {
        console.error('Sidebar error:', error);
    }

    const menuButton = document.getElementById('adminMenuButton');
    if (menuButton) {
        const sidebar = sidebarHost.querySelector('.admin-sidebar');
        const toggle = open => {
            sidebar?.classList.toggle('open', open);
            menuButton.setAttribute('aria-expanded', String(open));
            if (open) sidebar?.querySelector('button')?.focus();
            else menuButton.focus();
        };
        menuButton.addEventListener('click', () => toggle(!sidebar?.classList.contains('open')));
        sidebar?.querySelector('button')?.addEventListener('click', () => toggle(false));
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && sidebar?.classList.contains('open')) toggle(false);
        });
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
