
document.addEventListener('DOMContentLoaded', async () => {

    const navbarContainer = document.getElementById('navbar-container');

    if (!navbarContainer) {
        return;
    }

    try {

        // Load the navbar
        const navbarResponse = await fetch('navbar.html');

        if (!navbarResponse.ok) {
            throw new Error('Failed to load navbar.');
        }

        navbarContainer.innerHTML = await navbarResponse.text();

        // Check the current session
        const sessionResponse = await fetch('php/check_session.php', {
            method: 'GET',
            headers: {
                'Accept': 'application/json'
            },
            credentials: 'same-origin',
            cache: 'no-store'
        });

        if (!sessionResponse.ok) {
            throw new Error('Failed to check session.');
        }

        const sessionData = await sessionResponse.json();

        const guestMenu = document.getElementById('guestMenu');
        const userMenu = document.getElementById('userMenu');
        const userName = document.getElementById('userName');
        const adminPanelLink = document.getElementById('adminPanelLink');

        // Update navbar based on login status
        if (sessionData.logged_in) {

            guestMenu.classList.add('d-none');

            userMenu.classList.remove('d-none');
            userMenu.classList.add('d-flex');

            const role = sessionData.user.role;
            if (['admin','optician','staff'].includes(role)) {
                if (role !== 'admin') {
                    adminPanelLink.href = 'admin/dashboard.html?section=' + (role === 'staff' ? 'orders' : 'appointments');
                    adminPanelLink.textContent = role === 'staff' ? 'Staff panel' : 'Optician panel';
                }
                adminPanelLink.classList.remove('d-none');
            }

        } else {

            guestMenu.classList.remove('d-none');

            userMenu.classList.add('d-none');
            userMenu.classList.remove('d-flex');
        }

        // Handle logout
        const logoutButton = document.getElementById('logoutButton');

        if (logoutButton) {

            logoutButton.addEventListener('click', async () => {

                logoutButton.disabled = true;

                try {

                    const formData = new FormData();
                    formData.append('action', 'logout');

                    const response = await fetch('php/authentication.php', {
                        method: 'POST',
                        body: formData,
                        headers: {
                            'Accept': 'application/json'
                        }
                    });

                    const result = await response.json();

                    if (!response.ok || !result.success) {
                        throw new Error('Logout failed.');
                    }

                    window.location.href = 'index.html';

                } catch (error) {

                    console.error('Logout error:', error);

                    logoutButton.disabled = false;
                    alert('Unable to log out. Please try again.');
                }
            });
        }

    } catch (error) {

        console.error('Navbar error:', error);
    }
});
