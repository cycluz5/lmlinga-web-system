/**
 * Admin Create Health Worker account — client validation then real POST.
 * Server persists authentication account + role; profile completion is via Edit.
 * The temporary password is generated and emailed by the server; nothing is typed or shown here.
 */

function isValidEmail(value) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}

function isValidMobile(value) {
    const digits = value.replace(/\D/g, '');
    return digits.length >= 10 && digits.length <= 13;
}

function getField(root, name) {
    return root.querySelector(`[data-hw-create-field="${name}"]`);
}

function getError(root, name) {
    return root.querySelector(`[data-hw-create-error="${name}"]`);
}

function fieldValue(root, name) {
    const field = getField(root, name);
    return field && typeof field.value === 'string' ? field.value.trim() : '';
}

function setError(root, name, message) {
    const field = getField(root, name);
    const error = getError(root, name);
    if (!field || !error) {
        return;
    }

    if (message) {
        field.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');
        error.hidden = false;
        error.textContent = message;
        return;
    }

    field.classList.remove('is-invalid');
    field.removeAttribute('aria-invalid');
    error.hidden = true;
    error.textContent = '';
}

function validate(root) {
    const required = ['first_name', 'last_name', 'email', 'mobile', 'role', 'status'];
    let firstInvalid = null;

    required.forEach((name) => {
        const value = fieldValue(root, name);
        let message = '';

        if (!value) {
            message = 'This field is required.';
        } else if (name === 'email' && !isValidEmail(value)) {
            message = 'Enter a valid email address.';
        } else if (name === 'mobile' && !isValidMobile(value)) {
            message = 'Enter a valid mobile number.';
        }

        setError(root, name, message);
        if (message && !firstInvalid) {
            firstInvalid = getField(root, name);
        }
    });

    return firstInvalid;
}

function initCreate(root) {
    const form = root.querySelector('[data-hw-create-form]');
    const alertEl = root.querySelector('[data-hw-create-alert]');

    form?.addEventListener('submit', (event) => {
        const firstInvalid = validate(root);
        if (firstInvalid) {
            event.preventDefault();
            if (alertEl) {
                alertEl.hidden = false;
                alertEl.textContent = 'Please complete all required information before creating this account.';
            }
            firstInvalid.focus();
            return;
        }

        if (alertEl && !alertEl.textContent?.trim()) {
            alertEl.hidden = true;
        }
    });
}

document.querySelectorAll('[data-lml-hw-create]').forEach((root) => {
    initCreate(root);
});
