/* Appointments page: Visitor/Buyer booking flow, confirmation, upcoming & history. */

document.addEventListener('DOMContentLoaded', async () => {
    const root = document.getElementById('appointmentsRoot');
    const esc = Shop.escapeHtml;

    const params = new URLSearchParams(location.search);
    const panel = params.get('panel') === '1';
    let visit, token, draft = {};
    let initData = null;
    let selectedService = '';
    let selectedStoreId = '';
    let selectedDate = '';
    let selectedTime = '';
    let slots = [];
    let confirmation = null;
    let buyerLists = null; // { upcoming, history } when logged in

    async function fetchJson(url, payload = null) {
        const options = payload === null
            ? { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } }
            : {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload)
            };

        const res = await fetch(url, options);
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'Request failed.');
        }
        return data;
    }

    async function loadInit() {
        try {
            initData = await fetchJson('php/appointments.php?action=init');
            selectedService = initData.services[0]?.id || 'eye_exam';
            selectedStoreId = String(initData.user?.preferred_store_id || initData.stores[0]?.id || '');
            selectedDate = initData.min_date;
            if (panel) {
                const res = await fetch('php/admin/operations.php?section=appointments');
                if (!res.ok) return location.replace('login.html');
                const calendar = await res.json();
                token = calendar.token;
                initData.logged_in = false;
                initData.user = null;
                if (params.get('move')) {
                    visit = calendar.rows.find(r => r.id === params.get('move'));
                    if (!visit || !['requested','confirmed'].includes(visit.status)) {
                        root.textContent = 'Visit unavailable. Reopen the calendar.';
                        return;
                    }
                    selectedStoreId = String(visit.store_id);
                    selectedService = visit.appointment_type;
                    draft = {name:visit.contact_name, email:visit.contact_email, phone:visit.contact_phone, reason:visit.reason};
                }
            }

            if (initData.logged_in) {
                buyerLists = await fetchJson('php/appointments.php?action=list');
            }

            await loadSlots();
            render();
        } catch (error) {
            console.error('Appointments init error:', error);
            root.innerHTML = '<div class="info-card"><p class="text-danger mb-0">We could not load appointments right now. Please try again later.</p></div>';
        }
    }

    async function loadSlots() {
        if (!selectedStoreId || !selectedDate || !selectedService) {
            slots = [];
            return;
        }
        try {
            const res = await fetchJson(
                'php/appointments.php?' + new URLSearchParams({
                    action: 'slots',
                    store_id: selectedStoreId,
                    date: selectedDate,
                    service: selectedService
                })
            );
            slots = res.slots || [];
            if (!slots.some(s => s.time === selectedTime && s.available)) {
                selectedTime = '';
            }
        } catch (err) {
            slots = [];
            selectedTime = '';
        }
    }

    function appointmentStatusBadge(status) {
        const map = {
            requested: ['Requested', 'status-pending'],
            confirmed: ['Confirmed', 'status-confirmed'],
            completed: ['Completed', 'status-delivered'],
            cancelled: ['Cancelled', 'status-cancelled'],
            no_show: ['No-show', 'status-cancelled']
        };
        const [label, cls] = map[status] || [status, ''];
        return `<span class="status-badge ${cls}">${esc(label)}</span>`;
    }

    function renderConfirmation() {
        if (!confirmation) return '';
        return `
            <div class="info-card mb-4 border-success" role="status">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <h2 class="h5 mb-0">Booking request submitted — pending confirmation</h2>
                    <span class="status-badge status-pending">${esc(confirmation.booking_reference)}</span>
                </div>
                <p class="mb-2">
                    We have registered your <strong>${esc(confirmation.service_name)}</strong> request for
                    <strong>${esc(Shop.formatDate(confirmation.date))}</strong> at <strong>${esc(confirmation.time)}</strong>.
                </p>
                <p class="small text-muted mb-2">
                    Store: ${esc(confirmation.store.name)} (${esc(confirmation.store.street)}, ${esc(confirmation.store.city)})<br>
                    Contact: ${esc(confirmation.contact_name)} &middot; ${esc(confirmation.contact_email)}
                    ${confirmation.contact_phone ? ' &middot; ' + esc(confirmation.contact_phone) : ''}
                </p>
                <button type="button" class="btn btn-sm btn-light-green" id="bookAnotherBtn">Book another appointment</button>
            </div>`;
    }

    function renderBookingForm() {
        const servicesHtml = initData.services.map(s => `
            <label class="option-card">
                <input type="radio" class="form-check-input" name="aptService" value="${esc(s.id)}"${s.id === selectedService ? ' checked' : ''}>
                <span class="option-card-body">
                    <span class="option-card-title">${esc(s.name)}</span>
                    <span class="option-card-text">${esc(s.description)} (${s.duration_minutes} min)</span>
                </span>
            </label>`).join('');

        const storeOptions = initData.stores.map(st =>
            `<option value="${st.id}"${String(st.id) === String(selectedStoreId) ? ' selected' : ''}>${esc(st.name)} — ${esc(st.street)}, ${esc(st.city)}</option>`
        ).join('');

        const availableCount = slots.filter(s => s.available).length;
        const slotsHtml = slots.length
            ? `<div class="d-flex flex-wrap gap-2">
                ${slots.map(s => `
                    <input type="radio" class="btn-check" name="aptTime" id="slot-${esc(s.time)}"
                           value="${esc(s.time)}" ${s.time === selectedTime ? 'checked' : ''} ${s.available ? '' : 'disabled'}>
                    <label class="btn variant-btn${s.available ? '' : ' variant-out'}" for="slot-${esc(s.time)}">
                        ${esc(s.time)}
                    </label>`).join('')}
               </div>
               ${availableCount === 0 ? '<p class="small text-muted mt-2 mb-0">No free slots on this date. Please pick another date or store.</p>' : ''}`
            : '<p class="small text-muted mb-0">Choose a store and date to view available times.</p>';

        const u = panel ? draft : initData.user;

        return `
            <div class="info-card">
                <h2 class="h5 mb-3">Book an appointment</h2>
                <form id="appointmentForm" novalidate>
                    <fieldset class="checkout-step">
                        <legend>1. Choose service</legend>
                        ${servicesHtml}
                    </fieldset>

                    <fieldset class="checkout-step">
                        <legend>2. Store, date &amp; available time</legend>
                        <div class="row g-3 mb-3">
                            <div class="col-md-7">
                                <label for="aptStore" class="form-label">Store</label>
                                <select id="aptStore" class="form-select">${storeOptions}</select>
                            </div>
                            <div class="col-md-5">
                                <label for="aptDate" class="form-label">Date</label>
                                <input type="date" id="aptDate" class="form-control"
                                       min="${esc(initData.min_date)}" max="${esc(initData.max_date)}"
                                       value="${esc(selectedDate)}">
                            </div>
                        </div>
                        <p class="form-label mb-2">Available times</p>
                        <div id="slotsContainer">${slotsHtml}</div>
                    </fieldset>

                    <fieldset class="checkout-step mb-3">
                        <legend>3. Contact details</legend>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="aptName" class="form-label">Full name</label>
                                <input type="text" id="aptName" class="form-control" maxlength="120" required value="${esc(u ? u.name : '')}">
                            </div>
                            <div class="col-md-6">
                                <label for="aptEmail" class="form-label">Email address</label>
                                <input type="email" id="aptEmail" class="form-control" maxlength="254" required value="${esc(u ? u.email : '')}">
                            </div>
                            <div class="col-md-6">
                                <label for="aptPhone" class="form-label">Phone <span class="text-muted">(optional)</span></label>
                                <input type="tel" id="aptPhone" class="form-control" maxlength="30" value="${esc(u ? u.phone : '')}">
                            </div>
                            <div class="col-md-6">
                                <label for="aptReason" class="form-label">Notes / reason <span class="text-muted">(optional)</span></label>
                                <input type="text" id="aptReason" class="form-control" maxlength="500" value="${esc(draft.reason || '')}" placeholder="e.g. blurry distance vision, trial lenses">
                            </div>
                        </div>
                    </fieldset>

                    <p id="aptFormMessage" class="small text-danger mb-2" role="alert"></p>
                    <button type="submit" class="btn btn-coral" id="aptSubmitBtn">Request appointment</button>
                </form>
            </div>`;
    }

    function renderAppointmentItem(item, allowCancel) {
        return `
            <div class="info-card mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                    <div>
                        <span class="fw-bold">${esc(item.service_name)}</span>
                        ${item.booking_reference ? `<span class="small text-muted ms-2">${esc(item.booking_reference)}</span>` : ''}
                    </div>
                    ${appointmentStatusBadge(item.status)}
                </div>
                <p class="small mb-1">
                    <strong>When:</strong> ${esc(Shop.formatDate(item.starts_at))} &ndash; ${esc(item.ends_time)}<br>
                    <strong>Where:</strong> ${esc(item.store.name)} (${esc(item.store.street)}, ${esc(item.store.city)})
                </p>
                ${item.reason ? `<p class="small text-muted mb-2">Notes: ${esc(item.reason)}</p>` : ''}
                ${item.has_prescription ? '<a href="account.html?tab=prescriptions" class="small text-decoration-underline me-3">View prescription</a>' : ''}
                ${allowCancel && item.can_cancel
                    ? `<button type="button" class="btn btn-sm btn-outline-danger mt-1" data-apt-cancel="${esc(item.id)}">Cancel appointment</button>`
                    : ''}
            </div>`;
    }

    function renderBuyerSidebar() {
        if (!initData.logged_in) {
            return `
                <div class="info-card">
                    <h2 class="h5 mb-2">Track your appointments</h2>
                    <p class="small text-muted mb-3">
                        Visitors can book directly here, or log in to view upcoming appointments and past visit history in one place.
                    </p>
                    <a href="login.html" class="btn btn-navy btn-sm me-2">Log in</a>
                    <a href="register.html" class="btn btn-light-green btn-sm">Register</a>
                </div>`;
        }

        const upcoming = buyerLists?.upcoming || [];
        const history = buyerLists?.history || [];

        return `
            <h2 class="h5 mb-3">Upcoming appointments (${upcoming.length})</h2>
            <p id="aptListMessage" class="small mb-2" role="status"></p>
            ${upcoming.length
                ? upcoming.map(item => renderAppointmentItem(item, true)).join('')
                : '<div class="info-card mb-4"><p class="small text-muted mb-0">You have no upcoming appointments.</p></div>'}

            <h2 class="h5 mt-4 mb-3">Appointment history (${history.length})</h2>
            ${history.length
                ? history.map(item => renderAppointmentItem(item, false)).join('')
                : '<div class="info-card"><p class="small text-muted mb-0">No past or cancelled appointments yet.</p></div>'}`;
    }

    function render() {
        root.innerHTML = `
            ${renderConfirmation()}
            <div class="row g-4">
                <div class="col-lg-7">${renderBookingForm()}</div>
                <div class="col-lg-5">${panel ? '<a href="admin/dashboard.html?section=appointments" class="btn btn-navy">Return to calendar</a><p class="mt-3">Use the customer’s registered email to link their visit. Other addresses create guest visits.</p>' : renderBuyerSidebar()}</div>
            </div>`;
        if (panel) {
            const form = root.querySelector('#appointmentForm');
            form.querySelectorAll('input[id^="apt"]').forEach(input => {
                if (input.type==='radio') return;
                if (input.id==='aptDate') return;
                input.oninput=()=>{draft[input.id.slice(3).toLowerCase()]=input.value;};
                if (visit) input.readOnly=true;
            });
            if (visit) {
                form.querySelectorAll('[name="aptService"], #aptStore').forEach(n=>n.disabled=true);
                form.querySelector('#aptSubmitBtn').textContent='Save new time';
                root.querySelector('.h5.mb-3').textContent='Reschedule appointment';
            }
        }
        wireEvents();
    }

    function wireEvents() {
        document.getElementById('bookAnotherBtn')?.addEventListener('click', () => {
            confirmation = null;
            render();
        });

        root.querySelectorAll('input[name="aptService"]').forEach(radio => {
            radio.addEventListener('change', async () => {
                selectedService = radio.value;
                await loadSlots();
                render();
            });
        });

        document.getElementById('aptStore')?.addEventListener('change', async e => {
            selectedStoreId = e.target.value;
            await loadSlots();
            render();
        });

        document.getElementById('aptDate')?.addEventListener('change', async e => {
            selectedDate = e.target.value;
            await loadSlots();
            render();
        });

        root.querySelectorAll('input[name="aptTime"]').forEach(radio => {
            radio.addEventListener('change', () => {
                selectedTime = radio.value;
            });
        });

        document.getElementById('appointmentForm')?.addEventListener('submit', async e => {
            e.preventDefault();
            const msg = document.getElementById('aptFormMessage');
            const btn = document.getElementById('aptSubmitBtn');
            msg.textContent = '';

            if (!selectedTime) {
                msg.textContent = 'Please select an available time slot.';
                return;
            }

            btn.disabled = true;
            btn.textContent = 'Booking\u2026';

            try {
                const res = await fetchJson('php/appointments.php', {
                    action: 'book',
                    ...(panel ? {panel_token:token, move:visit?.id, original_start:visit?.starts_at} : {}),
                    service: selectedService,
                    store_id: Number(selectedStoreId),
                    date: selectedDate,
                    time: selectedTime,
                    contact_name: document.getElementById('aptName').value.trim(),
                    contact_email: document.getElementById('aptEmail').value.trim(),
                    contact_phone: document.getElementById('aptPhone').value.trim(),
                    reason: document.getElementById('aptReason').value.trim()
                });

                if (visit) return location.assign('admin/dashboard.html?section=appointments');
                draft = {};
                confirmation = res.appointment;
                selectedTime = '';

                if (initData.logged_in) {
                    buyerLists = await fetchJson('php/appointments.php?action=list');
                }
                await loadSlots();
                render();
                window.scrollTo({ top: 0, behavior: 'smooth' });
            } catch (err) {
                msg.textContent = err.message;
                btn.disabled = false;
                btn.textContent = 'Request appointment';
            }
        });

        root.querySelectorAll('[data-apt-cancel]').forEach(btn => {
            btn.addEventListener('click', async () => {
                if (!confirm('Cancel this appointment?')) return;
                try {
                    const res = await fetchJson('php/appointments.php', {
                        action: 'cancel',
                        id: btn.dataset.aptCancel
                    });
                    buyerLists = { upcoming: res.upcoming, history: res.history };
                    await loadSlots();
                    render();
                    const listMsg = document.getElementById('aptListMessage');
                    if (listMsg) {
                        listMsg.textContent = res.message;
                        listMsg.className = 'small text-success mb-2';
                    }
                } catch (err) {
                    const listMsg = document.getElementById('aptListMessage');
                    if (listMsg) {
                        listMsg.textContent = err.message;
                        listMsg.className = 'small text-danger mb-2';
                    }
                }
            });
        });
    }

    await loadInit();
});
