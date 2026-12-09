
document.addEventListener('DOMContentLoaded', () => {

    const form = document.querySelector('form[action="php/authentication.php"]');

    if (!form) {
        return;
    }

    const action = form.querySelector('input[name="action"]')?.value;
    const submitButton = form.querySelector('button[type="submit"]');

    // Create the message area
    const messageArea = document.createElement('div');
    messageArea.id = 'auth-message';
    messageArea.className = 'mb-3';
    messageArea.setAttribute('role', 'alert');

    form.parentNode.insertBefore(messageArea, form);

    function showMessage(message, type) {
        messageArea.innerHTML = '';

        const alert = document.createElement('div');
        alert.className = `alert alert-${type} mb-0`;
        alert.textContent = message;

        messageArea.appendChild(alert);
    }

    // Display registration confirmation on the login page
    if (action === 'login') {
        const params = new URLSearchParams(window.location.search);

        if (params.get('registered') === '1') {
            showMessage(
                'Your account has been created successfully. You can now log in.',
                'success'
            );
        }
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        messageArea.innerHTML = '';

        // Browser-side validation
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }

        // Prevent multiple submissions
        submitButton.disabled = true;

        const originalButtonText = submitButton.textContent.trim();
        submitButton.textContent = 'Please wait...';

        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                body: new FormData(form),
                headers: {
                    'Accept': 'application/json'
                }
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                showMessage(
                    result.message || 'Something went wrong. Please try again.',
                    'danger'
                );
                return;
            }

            if (result.redirect) {
                window.location.href = result.redirect;
                return;
            }

            showMessage(result.message, 'success');

        } catch (error) {
            showMessage(
                'Unable to connect to the server. Please try again later.',
                'danger'
            );

        } finally {
            submitButton.disabled = false;
            submitButton.textContent = originalButtonText;
        }
    });

});
