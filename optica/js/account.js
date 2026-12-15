/* My Account: Personal Data, Saved Addresses, Prescriptions, Preferences & Payment Info. */

document.addEventListener('DOMContentLoaded', async () => {
    const root = document.getElementById('accountRoot');
    const esc = Shop.escapeHtml;

    const VALID_TABS = ['profile', 'addresses', 'prescriptions', 'preferences'];
    const urlTab = new URLSearchParams(location.search).get('tab');
    let activeTab = VALID_TABS.includes(urlTab) ? urlTab : 'profile';

    const clinical = new URLSearchParams(location.search).get('clinical') === '1';
    let patient = null;
    let account = null;
    let prescriptions = [];
    let editingAddressId = null;
    let editingRxId = null;

    async function apiJson(url, payload = null) {
        if (patient && payload && url === 'php/prescriptions.php') payload = {...payload, ...patient};
        const options = payload === null
            ? { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } }
            : {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload)
            };

        const response = await fetch(url, options);
        if (response.status === 401) {
            if (clinical) throw Error('Session expired. Please sign in again.');
            return { unauthorized: true };
        }
        const data = await response.json();
        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Request failed.');
        }
        return data;
    }

    function showLoginPrompt() {
        root.innerHTML = `
            <div class="info-card">
                <p class="mb-3">Please log in to access your account settings, addresses, and prescriptions.</p>
                <div class="d-flex flex-wrap gap-2">
                    <a href="login.html" class="btn btn-navy">Log in</a>
                    <a href="register.html" class="btn btn-light-green">Create an account</a>
                </div>
            </div>`;
    }

    async function loadAll() {
        try {
            const acc = await apiJson('php/account.php');
            if (acc.unauthorized) {
                showLoginPrompt();
                return;
            }
            account = acc;

            const rx = await apiJson('php/prescriptions.php');
            prescriptions = rx.prescriptions || [];

            const subtitle = document.getElementById('accountSubtitle');
            if (subtitle && account.user) {
                subtitle.textContent = `Signed in as ${account.user.first_name} ${account.user.last_name} (${account.user.email})`;
            }

            render();
        } catch (error) {
            console.error('Account load error:', error);
            root.innerHTML = '<div class="info-card"><p class="text-danger mb-0">We could not load your account right now. Please try again later.</p></div>';
        }
    }

    function setTab(tab) {
        if (!VALID_TABS.includes(tab)) return;
        activeTab = tab;
        const params = new URLSearchParams(location.search);
        params.set('tab', tab);
        history.replaceState(null, '', '?' + params.toString());
        render();
    }

    function showBanner(elementId, text, isError = false) {
        const el = document.getElementById(elementId);
        if (!el) return;
        el.textContent = text || '';
        el.className = 'small mt-2 mb-0 ' + (isError ? 'text-danger' : 'text-success');
    }

    function renderTabs() {
        const tabs = [
            ['profile', 'Personal Data'],
            ['addresses', `Saved Addresses (${account.addresses.length})`],
            ['prescriptions', `Prescriptions (${prescriptions.length})`],
            ['preferences', 'Preferences & Payment']
        ];

        return `
            <ul class="nav nav-pills flex-wrap gap-2 mb-4" role="tablist">
                ${tabs.map(([id, label]) => `
                    <li class="nav-item" role="presentation">
                        <button type="button"
                                class="btn ${activeTab === id ? 'btn-navy' : 'btn-light-green'}"
                                data-tab="${id}"
                                role="tab"
                                aria-selected="${activeTab === id ? 'true' : 'false'}">
                            ${esc(label)}
                        </button>
                    </li>`).join('')}
            </ul>`;
    }

    function renderProfileTab() {
        const u = account.user;
        return `
            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="info-card">
                        <h2 class="h5 mb-3">Personal details</h2>
                        <form id="profileForm" novalidate>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="profFirstName" class="form-label">First name</label>
                                    <input type="text" id="profFirstName" class="form-control" maxlength="100" required value="${esc(u.first_name)}">
                                </div>
                                <div class="col-md-6">
                                    <label for="profLastName" class="form-label">Last name</label>
                                    <input type="text" id="profLastName" class="form-control" maxlength="100" required value="${esc(u.last_name)}">
                                </div>
                                <div class="col-md-7">
                                    <label for="profEmail" class="form-label">Email address</label>
                                    <input type="email" id="profEmail" class="form-control" maxlength="254" required value="${esc(u.email)}">
                                </div>
                                <div class="col-md-5">
                                    <label for="profPhone" class="form-label">Phone <span class="text-muted">(optional)</span></label>
                                    <input type="tel" id="profPhone" class="form-control" maxlength="30" value="${esc(u.phone || '')}">
                                </div>
                            </div>
                            <p id="profileMessage" class="small mt-2 mb-0" role="status"></p>
                            <button type="submit" class="btn btn-coral mt-3">Save details</button>
                        </form>
                    </div>
                </div>

                <div class="col-lg-5">
                    <div class="info-card">
                        <h2 class="h5 mb-3">Change password</h2>
                        <form id="passwordForm" novalidate>
                            <div class="mb-3">
                                <label for="currPassword" class="form-label">Current password</label>
                                <input type="password" id="currPassword" class="form-control" autocomplete="current-password" required>
                            </div>
                            <div class="mb-3">
                                <label for="newPassword" class="form-label">New password</label>
                                <input type="password" id="newPassword" class="form-control" autocomplete="new-password" minlength="8" required>
                                <div class="form-text">Minimum 8 characters.</div>
                            </div>
                            <div class="mb-3">
                                <label for="confirmNewPassword" class="form-label">Confirm new password</label>
                                <input type="password" id="confirmNewPassword" class="form-control" autocomplete="new-password" required>
                            </div>
                            <p id="passwordMessage" class="small mt-2 mb-0" role="status"></p>
                            <button type="submit" class="btn btn-navy mt-2">Update password</button>
                        </form>
                    </div>
                </div>
            </div>`;
    }

    function renderAddressesTab() {
        const editing = editingAddressId
            ? account.addresses.find(a => a.id === editingAddressId) || null
            : null;

        const countries = Object.entries(account.countries)
            .map(([code, name]) => `<option value="${esc(code)}"${editing && editing.country_code === code ? ' selected' : ''}>${esc(name)}</option>`)
            .join('');

        const listHtml = account.addresses.length
            ? account.addresses.map(a => `
                <div class="info-card mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                        <div>
                            <span class="fw-bold">${esc(a.label || 'Address')}</span>
                            ${a.is_default ? '<span class="status-badge status-confirmed ms-2">Default</span>' : ''}
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            ${a.is_default ? '' : `<button type="button" class="btn btn-sm btn-light-green" data-addr-default="${esc(a.id)}">Set default</button>`}
                            <button type="button" class="btn btn-sm btn-navy" data-addr-edit="${esc(a.id)}">Edit</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" data-addr-delete="${esc(a.id)}">Delete</button>
                        </div>
                    </div>
                    <p class="mb-0 small">
                        <strong>${esc(a.recipient_name)}</strong><br>
                        ${esc(a.street)}${a.street_extra ? ', ' + esc(a.street_extra) : ''}<br>
                        ${esc(a.postal_code)} ${esc(a.city)}${a.region ? ', ' + esc(a.region) : ''} (${esc(a.country_code)})
                        ${a.phone ? '<br>' + esc(a.phone) : ''}
                    </p>
                </div>`).join('')
            : '<div class="info-card"><p class="text-muted mb-0">You have not saved any delivery addresses yet.</p></div>';

        return `
            <div class="row g-4">
                <div class="col-lg-6">
                    <h2 class="h5 mb-3">Your saved addresses</h2>
                    <p id="addressListMessage" class="small mb-2" role="status"></p>
                    ${listHtml}
                </div>

                <div class="col-lg-6">
                    <div class="info-card">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h2 class="h5 mb-0">${editing ? 'Edit address' : 'Add a new address'}</h2>
                            ${editing ? '<button type="button" class="btn btn-sm btn-link p-0" id="cancelAddressEdit">Cancel edit</button>' : ''}
                        </div>
                        <form id="addressForm" novalidate>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="addrLabel" class="form-label">Label</label>
                                    <input type="text" id="addrLabel" class="form-control" maxlength="50" placeholder="Home, Work..." value="${esc(editing ? (editing.label || '') : 'Home')}">
                                </div>
                                <div class="col-md-6">
                                    <label for="addrRecipient" class="form-label">Full name</label>
                                    <input type="text" id="addrRecipient" class="form-control" maxlength="160" required value="${esc(editing ? editing.recipient_name : `${account.user.first_name} ${account.user.last_name}`)}">
                                </div>
                                <div class="col-md-6">
                                    <label for="addrPhone" class="form-label">Phone <span class="text-muted">(optional)</span></label>
                                    <input type="tel" id="addrPhone" class="form-control" maxlength="30" value="${esc(editing ? (editing.phone || '') : (account.user.phone || ''))}">
                                </div>
                                <div class="col-md-6">
                                    <label for="addrCountry" class="form-label">Country</label>
                                    <select id="addrCountry" class="form-select">${countries}</select>
                                </div>
                                <div class="col-12">
                                    <label for="addrStreet" class="form-label">Street address</label>
                                    <input type="text" id="addrStreet" class="form-control" maxlength="180" required value="${esc(editing ? editing.street : '')}">
                                </div>
                                <div class="col-12">
                                    <label for="addrExtra" class="form-label">Apartment, floor, etc. <span class="text-muted">(optional)</span></label>
                                    <input type="text" id="addrExtra" class="form-control" maxlength="180" value="${esc(editing ? (editing.street_extra || '') : '')}">
                                </div>
                                <div class="col-md-5">
                                    <label for="addrCity" class="form-label">City</label>
                                    <input type="text" id="addrCity" class="form-control" maxlength="100" required value="${esc(editing ? editing.city : '')}">
                                </div>
                                <div class="col-md-4">
                                    <label for="addrRegion" class="form-label">Province <span class="text-muted">(optional)</span></label>
                                    <input type="text" id="addrRegion" class="form-control" maxlength="100" value="${esc(editing ? (editing.region || '') : '')}">
                                </div>
                                <div class="col-md-3">
                                    <label for="addrPostal" class="form-label">Postal code</label>
                                    <input type="text" id="addrPostal" class="form-control" maxlength="5" inputmode="numeric" required value="${esc(editing ? editing.postal_code : '')}">
                                </div>
                                <div class="col-12">
                                    <div class="form-check">
                                        <input type="checkbox" id="addrDefault" class="form-check-input" ${editing && editing.is_default ? 'checked' : ''}>
                                        <label for="addrDefault" class="form-check-label">Set as default delivery address</label>
                                    </div>
                                </div>
                            </div>
                            <p id="addressFormMessage" class="small mt-2 mb-0" role="status"></p>
                            <button type="submit" class="btn btn-coral mt-3">${editing ? 'Save changes' : 'Add address'}</button>
                        </form>
                    </div>
                </div>
            </div>`;
    }

    function eyeRowHtml(eyeLabel, code, eyeData) {
        const val = key => eyeData && eyeData[key] !== null && eyeData[key] !== undefined ? String(eyeData[key]) : '';
        return `
            <tr>
                <th scope="row">${eyeLabel} (${code})</th>
                <td><input type="number" step="0.25" min="-20" max="20" class="form-control form-control-sm" aria-label="${code} Sphere" id="rx${code}Sphere" placeholder="-1.50" value="${esc(val('sphere'))}"></td>
                <td><input type="number" step="0.25" min="-10" max="10" class="form-control form-control-sm" aria-label="${code} Cyl" id="rx${code}Cyl" placeholder="-0.75" value="${esc(val('cylinder'))}"></td>
                <td><input type="number" step="1" min="0" max="180" class="form-control form-control-sm" aria-label="${code} Axis" id="rx${code}Axis" placeholder="90" value="${esc(val('axis'))}"></td>
                <td><input type="number" step="0.25" min="0" max="5" class="form-control form-control-sm" aria-label="${code} Add" id="rx${code}Add" placeholder="1.00" value="${esc(val('addition'))}"></td>
            </tr>`;
    }

    function formatEyeTableVal(eyeData) {
        if (!eyeData) return '<span class="text-muted">Not entered</span>';
        const fmt = v => v === null || v === undefined ? '—' : (v > 0 ? `+${v.toFixed(2)}` : v.toFixed(2));
        return `SPH ${fmt(eyeData.sphere)} | CYL ${fmt(eyeData.cylinder)} | AXIS ${eyeData.axis !== null ? eyeData.axis + '°' : '—'} | ADD ${fmt(eyeData.addition)}`;
    }

    function renderPrescriptionsTab() {
        const editing = editingRxId
            ? prescriptions.find(p => p.id === editingRxId) || null
            : null;
        const today = new Date().toISOString().slice(0, 10);

        const listHtml = prescriptions.length
            ? prescriptions.map(rx => `
                <div class="info-card mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                        <div>
                            <span class="fw-bold">Issued ${esc(Shop.formatDate(rx.issued_at))}</span>
                            ${rx.is_expired
                                ? '<span class="status-badge status-cancelled ms-2">Expired</span>'
                                : '<span class="status-badge status-confirmed ms-2">Valid</span>'}
                            ${rx.is_clinical ? '<span class="status-badge ms-1">Optician</span>' : ''}
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-navy" data-rx-edit="${esc(rx.id)}">Edit</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" data-rx-delete="${esc(rx.id)}">Delete</button>
                        </div>
                    </div>
                    <p class="small mb-1"><strong>Right eye (OD):</strong> ${formatEyeTableVal(rx.eyes.OD)}</p>
                    <p class="small mb-1"><strong>Left eye (OI):</strong> ${formatEyeTableVal(rx.eyes.OI)}</p>
                    <p class="small text-muted mb-0">
                        ${rx.pd_distance_mm ? `PD: ${rx.pd_distance_mm} mm &middot; ` : ''}
                        ${rx.prescriber_name ? `Prescriber: ${esc(rx.prescriber_name)} &middot; ` : ''}
                        ${rx.clinic_name ? `Clinic: ${esc(rx.clinic_name)} &middot; ` : ''}
                        ${rx.expires_at ? `Valid until ${esc(Shop.formatDate(rx.expires_at))}` : 'No expiry date'}
                    </p>
                    ${rx.notes ? `<p class="small mt-2 mb-0">${esc(rx.notes)}</p>` : ''}
                </div>`).join('')
            : '<div class="info-card"><p class="text-muted mb-0">No prescriptions saved yet. Add one here so you can attach it to prescription lenses and contact lenses.</p></div>';

        return `
            <div class="row g-4">
                <div class="col-lg-6">
                    <h2 class="h5 mb-3">Saved prescriptions</h2>
                    <p id="rxListMessage" class="small mb-2" role="status"></p>
                    ${listHtml}
                </div>

                <div class="col-lg-6">
                    <div class="info-card">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h2 class="h5 mb-0">${editing ? 'Edit prescription' : 'Add a prescription'}</h2>
                            ${editing ? '<button type="button" class="btn btn-sm btn-link p-0" id="cancelRxEdit">Cancel edit</button>' : ''}
                        </div>
                        <form id="rxForm" novalidate>
                            <div class="row g-3 mb-3">
                                <div class="col-md-4">
                                    <label for="rxIssuedAt" class="form-label">Issued date</label>
                                    <input type="date" id="rxIssuedAt" class="form-control" max="${today}" required value="${esc(editing ? editing.issued_at : today)}">
                                </div>
                                <div class="col-md-4">
                                    <label for="rxExpiresAt" class="form-label">Expiry date <span class="text-muted">(opt.)</span></label>
                                    <input type="date" id="rxExpiresAt" class="form-control" value="${esc(editing && editing.expires_at ? editing.expires_at : '')}">
                                </div>
                                <div class="col-md-4">
                                    <label for="rxPd" class="form-label">PD (mm) <span class="text-muted">(40-80)</span></label>
                                    <input type="number" step="0.5" min="40" max="80" id="rxPd" class="form-control" placeholder="63.0" value="${esc(editing && editing.pd_distance_mm !== null ? String(editing.pd_distance_mm) : '')}">
                                </div>
                            </div>

                            <div class="table-responsive mb-3">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">Eye</th>
                                            <th scope="col">Sphere</th>
                                            <th scope="col">Cylinder</th>
                                            <th scope="col">Axis</th>
                                            <th scope="col">Add</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        ${eyeRowHtml('Right', 'OD', editing ? editing.eyes.OD : null)}
                                        ${eyeRowHtml('Left', 'OI', editing ? editing.eyes.OI : null)}
                                    </tbody>
                                </table>
                            </div>

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="rxPrescriber" class="form-label">Optician / prescriber <span class="text-muted">(optional)</span></label>
                                    <input type="text" id="rxPrescriber" class="form-control" maxlength="160" value="${esc(editing && editing.prescriber_name ? editing.prescriber_name : '')}">
                                </div>
                                <div class="col-md-6">
                                    <label for="rxClinic" class="form-label">Clinic / store <span class="text-muted">(optional)</span></label>
                                    <input type="text" id="rxClinic" class="form-control" maxlength="160" value="${esc(editing && editing.clinic_name ? editing.clinic_name : '')}">
                                </div>
                                <div class="col-12">
                                    <label for="rxNotes" class="form-label">Notes <span class="text-muted">(optional)</span></label>
                                    <textarea id="rxNotes" class="form-control" rows="2" maxlength="500">${esc(editing && editing.notes ? editing.notes : '')}</textarea>
                                </div>
                            </div>
                            <p id="rxFormMessage" class="small mt-2 mb-0" role="status"></p>
                            <button type="submit" class="btn btn-coral mt-3">${editing ? 'Save prescription' : 'Add prescription'}</button>
                        </form>
                    </div>
                </div>
            </div>`;
    }

    function renderPreferencesTab() {
        const p = account.profile;
        const stores = account.stores.map(s =>
            `<option value="${s.id}"${p.preferred_store_id === Number(s.id) ? ' selected' : ''}>${esc(s.name)} (${esc(s.city)})</option>`
        ).join('');

        const methods = Object.entries(account.payment_options.methods)
            .map(([, label]) => `<li>${esc(label)}</li>`).join('');

        return `
            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="info-card">
                        <h2 class="h5 mb-3">Customer preferences</h2>
                        <form id="preferencesForm" novalidate>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="prefBirthDate" class="form-label">Birth date <span class="text-muted">(optional)</span></label>
                                    <input type="date" id="prefBirthDate" class="form-control" value="${esc(p.birth_date || '')}">
                                </div>
                                <div class="col-md-6">
                                    <label for="prefStore" class="form-label">Preferred store</label>
                                    <select id="prefStore" class="form-select">
                                        <option value="">No preference</option>
                                        ${stores}
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label for="prefContact" class="form-label">Preferred contact channel</label>
                                    <select id="prefContact" class="form-select">
                                        <option value="email"${p.preferred_contact === 'email' ? ' selected' : ''}>Email</option>
                                        <option value="phone"${p.preferred_contact === 'phone' ? ' selected' : ''}>Phone call</option>
                                        <option value="sms"${p.preferred_contact === 'sms' ? ' selected' : ''}>SMS</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <div class="form-check mb-2">
                                        <input type="checkbox" id="prefReminders" class="form-check-input"${p.appointment_reminders ? ' checked' : ''}>
                                        <label for="prefReminders" class="form-check-label">Receive appointment reminders</label>
                                    </div>
                                    <div class="form-check">
                                        <input type="checkbox" id="prefMarketing" class="form-check-input"${p.marketing_opt_in ? ' checked' : ''}>
                                        <label for="prefMarketing" class="form-check-label">Receive seasonal offers and optical care news</label>
                                    </div>
                                </div>
                                <div class="col-12">
                                    <label for="prefNotes" class="form-label">Optical / service notes <span class="text-muted">(optional)</span></label>
                                    <textarea id="prefNotes" class="form-control" rows="2" maxlength="500">${esc(p.notes || '')}</textarea>
                                </div>
                            </div>
                            <p id="prefMessage" class="small mt-2 mb-0" role="status"></p>
                            <button type="submit" class="btn btn-coral mt-3">Save preferences</button>
                        </form>
                    </div>
                </div>

                <div class="col-lg-5">
                    <div class="info-card">
                        <h2 class="h5 mb-3">Payment methods</h2>
                        <p class="small text-muted">
                            For your security, ESVISION never stores card numbers or CVV codes. Payments are processed at checkout using:
                        </p>
                        <ul class="small mb-3">${methods}</ul>
                        ${account.payment_options.demo_mode
                            ? '<p class="product-note mb-0">Demo payment mode is active: checkout uses a simulated payment confirmation without charging a card.</p>'
                            : ''}
                    </div>
                </div>
            </div>`;
    }

    function render() {
        let body = '';
        if (activeTab === 'profile') body = renderProfileTab();
        else if (activeTab === 'addresses') body = renderAddressesTab();
        else if (activeTab === 'prescriptions') body = renderPrescriptionsTab();
        else body = renderPreferencesTab();

        root.innerHTML = clinical
            ? '<p class="fw-bold">Customer · '+esc(patient.patient_email)+'</p><a class="btn btn-light-green mb-3" href="account.html?clinical=1">Change customer</a>' + body
            : renderTabs() + body;
        if (clinical) root.querySelectorAll('[data-rx-delete]').forEach(b=>b.remove());
        else prescriptions.filter(rx=>rx.is_clinical).forEach(rx=>{
            root.querySelectorAll('[data-rx-delete],[data-rx-edit]').forEach(b=>{
                if ((b.dataset.rxDelete || b.dataset.rxEdit)===rx.id) b.remove();
            });
        });
        wireEvents();
    }

    function wireEvents() {
        root.querySelectorAll('[data-tab]').forEach(btn => {
            btn.addEventListener('click', () => setTab(btn.dataset.tab));
        });

        const profileForm = document.getElementById('profileForm');
        if (profileForm) {
            profileForm.addEventListener('submit', async e => {
                e.preventDefault();
                showBanner('profileMessage', '');
                try {
                    const res = await apiJson('php/account.php', {
                        action: 'update_profile',
                        first_name: document.getElementById('profFirstName').value.trim(),
                        last_name: document.getElementById('profLastName').value.trim(),
                        email: document.getElementById('profEmail').value.trim(),
                        phone: document.getElementById('profPhone').value.trim()
                    });
                    account = res;
                    render();
                    showBanner('profileMessage', res.message);
                } catch (err) {
                    showBanner('profileMessage', err.message, true);
                }
            });
        }

        const passwordForm = document.getElementById('passwordForm');
        if (passwordForm) {
            passwordForm.addEventListener('submit', async e => {
                e.preventDefault();
                showBanner('passwordMessage', '');
                try {
                    const res = await apiJson('php/account.php', {
                        action: 'change_password',
                        current_password: document.getElementById('currPassword').value,
                        new_password: document.getElementById('newPassword').value,
                        confirm_password: document.getElementById('confirmNewPassword').value
                    });
                    passwordForm.reset();
                    showBanner('passwordMessage', res.message);
                } catch (err) {
                    showBanner('passwordMessage', err.message, true);
                }
            });
        }

        const prefForm = document.getElementById('preferencesForm');
        if (prefForm) {
            prefForm.addEventListener('submit', async e => {
                e.preventDefault();
                showBanner('prefMessage', '');
                try {
                    const res = await apiJson('php/account.php', {
                        action: 'update_preferences',
                        birth_date: document.getElementById('prefBirthDate').value,
                        preferred_store_id: document.getElementById('prefStore').value || null,
                        preferred_contact: document.getElementById('prefContact').value,
                        appointment_reminders: document.getElementById('prefReminders').checked,
                        marketing_opt_in: document.getElementById('prefMarketing').checked,
                        notes: document.getElementById('prefNotes').value.trim()
                    });
                    account = res;
                    render();
                    showBanner('prefMessage', res.message);
                } catch (err) {
                    showBanner('prefMessage', err.message, true);
                }
            });
        }

        const addrForm = document.getElementById('addressForm');
        if (addrForm) {
            addrForm.addEventListener('submit', async e => {
                e.preventDefault();
                showBanner('addressFormMessage', '');
                try {
                    const res = await apiJson('php/account.php', {
                        action: 'save_address',
                        id: editingAddressId,
                        label: document.getElementById('addrLabel').value.trim(),
                        recipient_name: document.getElementById('addrRecipient').value.trim(),
                        phone: document.getElementById('addrPhone').value.trim(),
                        country_code: document.getElementById('addrCountry').value,
                        street: document.getElementById('addrStreet').value.trim(),
                        street_extra: document.getElementById('addrExtra').value.trim(),
                        city: document.getElementById('addrCity').value.trim(),
                        region: document.getElementById('addrRegion').value.trim(),
                        postal_code: document.getElementById('addrPostal').value.trim(),
                        is_default: document.getElementById('addrDefault').checked
                    });
                    account = res;
                    editingAddressId = null;
                    render();
                    showBanner('addressListMessage', res.message);
                } catch (err) {
                    showBanner('addressFormMessage', err.message, true);
                }
            });
        }

        document.getElementById('cancelAddressEdit')?.addEventListener('click', () => {
            editingAddressId = null;
            render();
        });

        root.querySelectorAll('[data-addr-edit]').forEach(btn => {
            btn.addEventListener('click', () => {
                editingAddressId = btn.dataset.addrEdit;
                render();
            });
        });

        root.querySelectorAll('[data-addr-default]').forEach(btn => {
            btn.addEventListener('click', async () => {
                try {
                    const res = await apiJson('php/account.php', { action: 'set_default_address', id: btn.dataset.addrDefault });
                    account = res;
                    render();
                    showBanner('addressListMessage', res.message);
                } catch (err) {
                    showBanner('addressListMessage', err.message, true);
                }
            });
        });

        root.querySelectorAll('[data-addr-delete]').forEach(btn => {
            btn.addEventListener('click', async () => {
                if (!confirm('Delete this saved address?')) return;
                try {
                    const res = await apiJson('php/account.php', { action: 'delete_address', id: btn.dataset.addrDelete });
                    account = res;
                    if (editingAddressId === btn.dataset.addrDelete) editingAddressId = null;
                    render();
                    showBanner('addressListMessage', res.message);
                } catch (err) {
                    showBanner('addressListMessage', err.message, true);
                }
            });
        });

        const rxForm = document.getElementById('rxForm');
        if (rxForm) {
            const readEye = code => ({
                sphere: document.getElementById(`rx${code}Sphere`).value,
                cylinder: document.getElementById(`rx${code}Cyl`).value,
                axis: document.getElementById(`rx${code}Axis`).value,
                addition: document.getElementById(`rx${code}Add`).value
            });

            rxForm.addEventListener('submit', async e => {
                e.preventDefault();
                showBanner('rxFormMessage', '');
                try {
                    const res = await apiJson('php/prescriptions.php', {
                        action: 'save',
                        id: editingRxId,
                        issued_at: document.getElementById('rxIssuedAt').value,
                        expires_at: document.getElementById('rxExpiresAt').value,
                        pd_distance_mm: document.getElementById('rxPd').value,
                        prescriber_name: document.getElementById('rxPrescriber').value.trim(),
                        clinic_name: document.getElementById('rxClinic').value.trim(),
                        notes: document.getElementById('rxNotes').value.trim(),
                        eyes: { OD: readEye('OD'), OI: readEye('OI') }
                    });
                    prescriptions = res.prescriptions || [];
                    editingRxId = null;
                    render();
                    showBanner('rxListMessage', res.message);
                } catch (err) {
                    showBanner('rxFormMessage', err.message, true);
                }
            });
        }

        document.getElementById('cancelRxEdit')?.addEventListener('click', () => {
            editingRxId = null;
            render();
        });

        root.querySelectorAll('[data-rx-edit]').forEach(btn => {
            btn.addEventListener('click', () => {
                editingRxId = btn.dataset.rxEdit;
                render();
            });
        });

        root.querySelectorAll('[data-rx-delete]').forEach(btn => {
            btn.addEventListener('click', async () => {
                if (!confirm('Delete this prescription?')) return;
                try {
                    const res = await apiJson('php/prescriptions.php', { action: 'delete', id: btn.dataset.rxDelete });
                    prescriptions = res.prescriptions || [];
                    if (editingRxId === btn.dataset.rxDelete) editingRxId = null;
                    render();
                    showBanner('rxListMessage', res.message);
                } catch (err) {
                    showBanner('rxListMessage', err.message, true);
                }
            });
        });
    }

    if (!clinical) return loadAll();
    const response = await fetch('php/admin/check_access.php');
    const access = await response.json();
    if (!response.ok || !access.sections.some(s=>['*','prescriptions'].includes(s))) {
        return location.replace('index.html');
    }
    activeTab = 'prescriptions';
    document.querySelector('main h1').textContent = 'Customer prescriptions';
    document.getElementById('accountSubtitle').innerHTML =
        '<a href="admin/dashboard.html?section=appointments">Return to calendar</a>';
    root.innerHTML = '<form class="info-card" id="lookup"><label for="patient">Customer email</label>' +
        '<input type="email" required class="form-control mb-3" id="patient" autocomplete="off">' +
        '<button class="btn btn-navy">Find customer</button><p id="lookupError" role="alert"></p></form>';
    root.querySelector('form').onsubmit = async event => {
        event.preventDefault();
        const button = event.currentTarget.querySelector('button');
        button.disabled = true;
        const query = {patient_email:document.getElementById('patient').value.trim(), panel_token:access.token};
        try {
            const result = await apiJson('php/prescriptions.php', {...query, action:'lookup'});
            patient = {...query, patient_id:result.patient_id};
            prescriptions = result.prescriptions;
            render();
        } catch (error) {
            button.disabled = false;
            showBanner('lookupError',error.message,true);
        }
    };
});
