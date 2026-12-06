/* CourierFlow Admin Panel — operational KPIs, system analytics, pricing & logistics KPIs,
   Staff approvals and personal information. All data comes from the PHP REST API and MySQL. */
(() => {
    'use strict';

    const api = window.CFApi;
    const { esc, money, date } = api;
    const $ = id => document.getElementById(id);

    let staff = [];
    let me = null;
    let toastTimer;

    const approvalBadge = status => {
        const cls = status === 'Approved' ? 'available' : status === 'Rejected' ? 'rejected' : 'busy';
        return `<span class="badge badge-${cls}">${esc(status || 'Pending')}</span>`;
    };

    const routeBadge = status => {
        const cls = status === 'Completed' ? 'delivered'
            : status === 'In Progress' ? 'picked_up'
            : status === 'Cancelled' ? 'rejected'
            : status === 'RTO Hold' ? 'busy' : 'unassigned';
        return `<span class="badge badge-${cls}">${esc(status)}</span>`;
    };

    function toast(message) {
        $('toast').textContent = message;
        $('toast').hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { $('toast').hidden = true; }, 6000);
    }

    function warn(message) {
        $('storageWarning').textContent = message || '';
        $('storageWarning').hidden = !message;
    }

    function handleError(error) {
        if (error.status === 401 || error.status === 403) {
            $('adminAuth').hidden = false;
            return;
        }
        warn(error.message);
    }

    // =========================================================================
    // HEADER + PERSONAL INFORMATION (GET/PUT /me)
    // =========================================================================
    async function loadMe() {
        me = await api.get('/me');
        if (me.role !== 'admin') {
            $('adminAuth').textContent = `You are logged in as ${me.role}. Log in with an administrator account to use the admin panel.`;
            $('adminAuth').hidden = false;
        }
        renderHeaderAndProfile();
    }

    function renderHeaderAndProfile() {
        $('adminWorkspaceLabel').textContent = `Admin · ${me.name}`;
        $('adminAvatar').textContent = api.initials(me.name) || 'AD';
        if (document.activeElement?.form !== $('adminProfileForm')) {
            $('adminName').value = me.name || '';
            $('adminUsername').value = me.username || '';
            $('adminEmail').value = me.email || '';
            $('adminPhone').value = me.phone || '';
            $('adminNif').value = me.nif || '';
            $('adminDepartment').value = me.department || '';
        }
    }

    $('adminProfileForm').addEventListener('submit', async event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(event.currentTarget));
        try {
            me = await api.put('/me', data);
            renderHeaderAndProfile();
            $('adminProfileMessage').hidden = true;
            toast('Administrator personal information saved.');
        } catch (e) {
            $('adminProfileMessage').textContent = e.message;
            $('adminProfileMessage').hidden = false;
        }
    });

    // =========================================================================
    // OPERATIONAL KPIS + SYSTEM ANALYTICS (GET /admin/overview)
    // =========================================================================
    async function loadOverview() {
        const m = await api.get('/admin/overview');
        const u = m.users;
        const orders = m.orders;
        const count = status => orders.filter(o => o.status === status).length;
        const counts = {
            waiting: count('Pending'), initiated: count('Initiated'), in_progress: count('In Progress'),
            rto: count('RTO Hold'), completed: count('Completed'), cancelled: count('Cancelled')
        };
        const completionRate = orders.length ? Math.round(counts.completed / orders.length * 100) : 0;

        const primaryKpis = [
            ['Total Staff Members', u.staff.total, `${u.staff.Approved} approved · ${u.staff.Pending} pending review`],
            ['Total Couriers', u.courier.total, `${u.courier.Approved} approved · ${u.courier.Pending} pending Staff review`],
            ['Total Clients', u.client.total, `${u.client.Approved} approved accounts`],
            ['Total Orders', orders.length, `${counts.in_progress} In Progress · ${counts.completed} Completed`]
        ];
        $('stats').innerHTML = primaryKpis.map(([title, value, note]) =>
            `<div class="dashboard-card"><h3>${title}</h3><strong>${esc(value)}</strong><p>${esc(note)}</p></div>`).join('');

        const secondaryKpis = [
            ['Pending Staff Approvals', u.staff.Pending, u.staff.Pending ? 'Awaiting Admin governance decision' : 'All Staff accounts reviewed'],
            ['Orders on the road', counts.initiated + counts.in_progress, `${counts.waiting} waiting for a courier · ${counts.rto} on RTO hold`],
            ['Shared Fleet Pool', `${m.vehicles.approved}/${m.vehicles.total}`, 'Approved vehicles available to couriers'],
            ['Paid Order Volume', money(m.order_value.booked), `${money(m.order_value.completed)} delivered · ${completionRate}% completion rate`]
        ];
        $('operationalStats').innerHTML = secondaryKpis.map(([title, value, note]) =>
            `<div class="dashboard-card"><h3>${title}</h3><strong>${esc(value)}</strong><p>${esc(note)}</p></div>`).join('');

        $('navCount').textContent = u.staff.Pending;

        const total = Math.max(1, orders.length);
        const bar = (label, value, color, pct = Math.round(value / total * 100)) => `
            <div class="analytics-bar-row">
                <div class="analytics-bar-label"><span>${esc(label)}</span><strong>${value} (${pct}%)</strong></div>
                <div class="analytics-bar-track"><div class="analytics-bar-fill" style="width:${Math.max(value ? 6 : 0, pct)}%; background:${color};"></div></div>
            </div>`;
        $('routeAnalyticsBars').innerHTML = [
            bar('Pending (waiting for payment or courier)', counts.waiting, '#94a3b8'),
            bar('Initiated (accepted, not started)', counts.initiated, '#64748b'),
            bar('In Progress (on an active route)', counts.in_progress, '#d97706'),
            bar('RTO Hold (weight discrepancy)', counts.rto, '#ea580c'),
            bar('Completed (delivered)', counts.completed, '#16a34a'),
            bar('Cancelled (returned to origin)', counts.cancelled, '#dc2626')
        ].join('');

        const people = Math.max(1, u.client.total + u.courier.total + u.staff.total);
        const roleBar = (label, value, color, pct) => `
            <div class="analytics-bar-row">
                <div class="analytics-bar-label"><span>${esc(label)}</span><strong>${value}</strong></div>
                <div class="analytics-bar-track"><div class="analytics-bar-fill" style="width:${Math.max(8, pct)}%; background:${color};"></div></div>
            </div>`;
        $('roleAnalyticsBars').innerHTML = [
            roleBar(`Clients (${u.client.Approved} approved)`, u.client.total, '#2563eb', Math.round(u.client.total / people * 100)),
            roleBar(`Couriers (${u.courier.Approved} approved · ${u.courier.Pending} pending)`, u.courier.total, '#0891b2', Math.round(u.courier.total / people * 100)),
            roleBar(`Staff Members (${u.staff.Approved} approved · ${u.staff.Pending} pending)`, u.staff.total, '#7c3aed', Math.round(u.staff.total / people * 100)),
            roleBar(`Shared Fleet Vehicles (${m.vehicles.approved} approved)`, m.vehicles.total, '#16a34a', Math.round(m.vehicles.approved / Math.max(1, m.vehicles.total) * 100))
        ].join('');

        $('routeAnalyticsTable').innerHTML = orders.length ? orders.map(o => `
            <tr>
                <td><strong>#${o.id}</strong><p class="small">${esc(o.client_name)} · ${esc(date(o.created_at))}</p></td>
                <td class="route">${esc(o.origin_address)}<span>→ ${esc(o.destination_address)}</span></td>
                <td>${routeBadge(o.status)}<p class="small">${esc(o.payment_status)}</p></td>
                <td>${esc(o.courier_name || 'Unassigned')}</td>
                <td><span class="small"><strong>${o.vehicle ? `${esc(o.vehicle.model)} (${esc(o.vehicle.license_plate)})` : 'Not on a route yet'}</strong></span></td>
                <td><strong>${money(o.total_price)}</strong></td>
            </tr>`).join('') : '<tr><td colspan="6">No orders yet.</td></tr>';
    }

    // =========================================================================
    // PRICING & LOGISTICS KPIS (GET/PUT pricing, GET /stats/logistics)
    // =========================================================================
    function pricingMessage(text, kind) {
        const box = $('laMessage');
        box.className = `lg-banner ${kind}`;
        box.textContent = text;
        box.hidden = !text;
    }

    async function loadPricing() {
        const s = await api.get('/pricing');
        $('laBase').value = s.base_fee;
        $('laKm').value = s.rate_per_km;
        $('laKg').value = s.rate_per_kg;
    }

    $('laPricingForm').addEventListener('submit', async event => {
        event.preventDefault();
        try {
            const s = await api.put('/admin/pricing', { base_fee: Number($('laBase').value), rate_per_km: Number($('laKm').value), rate_per_kg: Number($('laKg').value) });
            pricingMessage(`Saved. New orders cost ${money(s.base_fee)} + ${money(s.rate_per_km)}/km + ${money(s.rate_per_kg)}/kg.`, 'ok');
        } catch (e) {
            pricingMessage(e.status === 401 ? 'Log in as an administrator to change prices.' : e.message, 'error');
        }
    });

    async function loadKpis() {
        try {
            const k = await api.get('/stats/logistics');
            const s = k.orders_by_status;
            const tiles = [
                ['Completed orders', s.Completed], ['In transit', k.orders_in_transit], ['Waiting for courier', s.Pending],
                ['On RTO hold', s['RTO Hold']], ['RTO rate', k.rto_rate_pct + '%'], ['Active couriers', k.active_couriers],
                ['Couriers on route', k.couriers_on_route], ['Avg. delivery time', k.average_delivery_minutes === null ? '—' : Math.round(k.average_delivery_minutes) + ' min'],
                ...k.vehicles_by_type.map(v => [`${v.type} vehicles`, v.total])
            ];
            $('laKpis').innerHTML = tiles.map(([label, value]) => `<div class="lg-kpi"><strong>${esc(value)}</strong><span>${esc(label)}</span></div>`).join('');
            $('laRevenue').innerHTML = k.revenue_by_month.length
                ? '<table class="lg-table">' + k.revenue_by_month.map(r => `<tr><td>${esc(r.month)}</td><td>${money(r.revenue)}</td></tr>`).join('') + '</table>'
                : '<p class="lg-hint">No payments yet.</p>';
        } catch (e) {
            $('laKpis').innerHTML = `<p class="lg-hint">${e.status === 401 || e.status === 403 ? 'Log in as staff or admin to see live logistics KPIs.' : esc(e.message)}</p>`;
        }
    }

    // =========================================================================
    // STAFF APPROVALS & DIRECTORY (/admin/staff)
    // =========================================================================
    async function loadStaff() {
        staff = await api.get('/admin/staff');
        renderStaff();
    }

    function renderStaff() {
        const container = $('staffList');
        const query = $('staffSearch').value.trim().toLocaleLowerCase('en');
        const filter = $('staffApprovalFilter').value;

        const found = staff.filter(s => (filter === 'all' || s.approval_status === filter) &&
            [s.name, s.username, s.nif, s.department, s.phone, s.email, s.id].join(' ').toLocaleLowerCase('en').includes(query));

        if (!found.length) {
            container.innerHTML = '<p class="empty-state">No Staff members match your current filters.</p>';
            return;
        }

        container.innerHTML = found.map(s => `<article class="courier-card" id="staff-${s.id}">
                <div class="courier-heading">
                    <span class="courier-avatar" aria-hidden="true">${esc(api.initials(s.name))}</span>
                    <div>
                        <h3>${esc(s.name)}</h3>
                        <p class="small">ST-${s.id} · @${esc(s.username)}</p>
                    </div>
                    ${approvalBadge(s.approval_status)}
                </div>
                <div class="submission-details">
                    <div><span>Department / Role</span><strong>${esc(s.department || '—')}</strong></div>
                    <div><span>NIF (Tax ID)</span><strong>${esc(s.nif || '—')}</strong></div>
                    <div><span>Email</span><strong>${esc(s.email)}</strong></div>
                    <div><span>Phone</span><strong>${esc(s.phone || '—')}</strong></div>
                    <div><span>Submitted Date</span><strong>${esc(date(s.created_at).split(',')[0])}</strong></div>
                    <div><span>Reviewed By</span><strong>${esc(s.approved_by || (s.approval_status === 'Pending' ? 'Awaiting Admin review' : '—'))}</strong></div>
                </div>
                <div class="approval-actions">
                    <button class="btn btn-approve" data-action="approve-staff" data-id="${s.id}" ${s.approval_status === 'Approved' ? 'disabled' : ''}>Approve staff</button>
                    <button class="btn btn-reject" data-action="reject-staff" data-id="${s.id}" ${s.approval_status === 'Rejected' ? 'disabled' : ''}>Reject</button>
                </div>
                <div class="card-actions">
                    <button class="text-button" data-action="edit-staff" data-id="${s.id}">Edit personal information</button>
                    <button class="text-button danger" data-action="delete-staff" data-id="${s.id}">Delete</button>
                </div>
            </article>`).join('');
    }

    async function updateStaffApproval(id, action) {
        try {
            const s = await api.post(`/admin/staff/${id}/${action}`);
            toast(`Staff member ${s.name} ${s.approval_status.toLowerCase()}.`);
            await Promise.all([loadStaff(), loadOverview()]);
        } catch (e) { handleError(e); }
    }

    function editStaff(id) {
        const form = $('staffForm');
        form.reset();
        $('formError').textContent = '';
        const member = staff.find(s => s.id === id);
        $('staffTitle').textContent = member ? 'Edit staff personal information' : 'Add staff member';
        for (const key of ['id', 'name', 'username', 'nif', 'phone', 'email', 'department', 'approval_status']) {
            const field = form.elements.namedItem(key);
            if (field) field.value = member?.[key] ?? (key === 'approval_status' ? 'Pending' : '');
        }
        $('staffDialog').showModal();
    }

    $('staffForm').addEventListener('submit', async event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(event.currentTarget));
        const id = Number(data.id);
        delete data.id;
        try {
            if (id) {
                await api.put(`/admin/staff/${id}`, data);
                toast('Staff personal information updated.');
            } else {
                const r = await api.post('/admin/staff', data);
                toast(`New Staff member added. One-time password: ${r.temporary_password} (give it to ${r.staff.name}).`);
            }
            $('staffDialog').close();
            await Promise.all([loadStaff(), loadOverview()]);
        } catch (e) {
            $('formError').textContent = e.message;
        }
    });

    function confirmAction(title, text) {
        $('confirmTitle').textContent = title;
        $('confirmText').textContent = text;
        const dialog = $('confirmDialog');
        dialog.returnValue = 'cancel';
        dialog.showModal();
        return new Promise(resolve => dialog.addEventListener('close', () => resolve(dialog.returnValue === 'confirm'), { once: true }));
    }

    async function deleteStaff(id) {
        const member = staff.find(s => s.id === id);
        if (!member) return;
        if (!await confirmAction('Delete Staff member?', `${member.name} (ST-${member.id}) will be removed from the Staff directory and can no longer log in.`)) return;
        try {
            await api.del(`/admin/staff/${id}`);
            toast('Staff member deleted.');
            await Promise.all([loadStaff(), loadOverview()]);
        } catch (e) { toast(e.message); }
    }

    // =========================================================================
    // EVENTS + NAVIGATION
    // =========================================================================
    document.addEventListener('click', event => {
        const close = event.target.closest('[data-close]');
        if (close) $(close.dataset.close)?.close();

        const button = event.target.closest('[data-action]');
        if (!button) return;
        const id = Number(button.dataset.id);
        const action = button.dataset.action;

        if (action === 'approve-staff') updateStaffApproval(id, 'approve');
        else if (action === 'reject-staff') updateStaffApproval(id, 'reject');
        else if (action === 'edit-staff') editStaff(id);
        else if (action === 'delete-staff') deleteStaff(id);
    });

    $('addStaff').addEventListener('click', () => editStaff());
    $('staffSearch').addEventListener('input', renderStaff);
    $('staffApprovalFilter').addEventListener('change', renderStaff);

    function nav() {
        const section = location.hash.slice(1) || 'overview';
        document.querySelectorAll('[data-nav]').forEach(link => {
            const active = link.dataset.nav === section;
            link.classList.toggle('active', active);
            if (active) link.setAttribute('aria-current', 'location');
            else link.removeAttribute('aria-current');
        });
    }
    window.addEventListener('hashchange', nav);

    nav();
    loadMe()
        .then(() => Promise.all([loadOverview(), loadStaff(), loadPricing(), loadKpis()]))
        .catch(handleError);
    // Keep the KPIs and the route table current while the admin watches the dashboard.
    setInterval(() => { if ($('adminAuth').hidden) loadOverview().catch(() => {}); }, 20000);
})();
