/* CourierFlow Staff Panel — Operational validation and monitoring of couriers, vehicles, and certificates (PHP REST API + MySQL). */
(() => {
    'use strict';

    const api = window.CFApi;
    const $ = id => document.getElementById(id);
    const esc = api.esc;

    let me = null;
    let couriers = [];
    let vehicles = [];
    let recentNotifications = [];
    let readAlertIds = new Set();

    const approvalBadge = status => {
        const cls = status === 'Approved' ? 'available' : status === 'Rejected' ? 'rejected' : 'busy';
        return `<span class="badge badge-${cls}">${esc(status || 'Pending')}</span>`;
    };

    // =========================================================================
    // DATE & CERTIFICATE COMPLIANCE HELPERS
    // =========================================================================
    function todayISO() {
        const now = new Date();
        const y = now.getFullYear();
        const m = String(now.getMonth() + 1).padStart(2, '0');
        const d = String(now.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
    }

    function addDaysISO(days) {
        const dt = new Date();
        dt.setDate(dt.getDate() + days);
        const y = dt.getFullYear();
        const m = String(dt.getMonth() + 1).padStart(2, '0');
        const d = String(dt.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
    }

    function formatDateDDMMYYYY(value) {
        if (!value) return '—';
        const str = String(value).trim();
        const isoMatch = /^(\d{4})-(\d{2})-(\d{2})/.exec(str);
        if (isoMatch) return `${isoMatch[3]}/${isoMatch[2]}/${isoMatch[1]}`;
        return api.date(value);
    }

    function evaluateCertificateDate(dateStr) {
        if (!dateStr) return { state: 'expired', label: 'Missing / Expired' };
        const today = todayISO();
        const soon = addDaysISO(45);
        if (dateStr < today) return { state: 'expired', label: 'Expired' };
        if (dateStr <= soon) return { state: 'outdated', label: 'Outdated / Expiring soon' };
        return { state: 'valid', label: 'Valid' };
    }

    function evaluateVehicleCertificates(vehicle) {
        const ins = evaluateCertificateDate(vehicle.insurance_expiry_date);
        const insp = evaluateCertificateDate(vehicle.inspection_expiry_date);
        const overall = (ins.state === 'expired' || insp.state === 'expired')
            ? 'expired'
            : (ins.state === 'outdated' || insp.state === 'outdated')
                ? 'outdated'
                : 'valid';
        return { ins, insp, overall };
    }

    function buildAllAlertsAndNotifications() {
        const liveAlerts = [];
        vehicles.forEach(v => {
            const cert = evaluateVehicleCertificates(v);
            if (cert.overall === 'expired') {
                const parts = [];
                if (cert.ins.state === 'expired') parts.push(`Insurance expired on ${formatDateDDMMYYYY(v.insurance_expiry_date)}`);
                if (cert.insp.state === 'expired') parts.push(`Inspection expired on ${formatDateDDMMYYYY(v.inspection_expiry_date)}`);
                const alertId = `alert-exp-${v.id}`;
                liveAlerts.push({
                    id: alertId,
                    type: 'expired',
                    title: `Expired Certificate · ${v.model} (${v.license_plate})`,
                    message: `${parts.join(' · ')}. Vehicle cannot be approved or dispatched until updated.`,
                    vehicleId: v.id,
                    createdAt: v.created_at,
                    read: readAlertIds.has(alertId)
                });
            } else if (cert.overall === 'outdated') {
                const parts = [];
                if (cert.ins.state === 'outdated') parts.push(`Insurance expires ${formatDateDDMMYYYY(v.insurance_expiry_date)}`);
                if (cert.insp.state === 'outdated') parts.push(`Inspection expires ${formatDateDDMMYYYY(v.inspection_expiry_date)}`);
                const alertId = `alert-soon-${v.id}`;
                liveAlerts.push({
                    id: alertId,
                    type: 'outdated',
                    title: `Expiring Soon · ${v.model} (${v.license_plate})`,
                    message: `${parts.join(' · ')}. Schedule renewal before expiry.`,
                    vehicleId: v.id,
                    createdAt: v.created_at,
                    read: readAlertIds.has(alertId)
                });
            }
        });
        return [...liveAlerts, ...recentNotifications];
    }

    let toastTimer = null;
    function toast(message) {
        const el = $('toast');
        if (!el) return;
        el.textContent = message;
        el.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { el.hidden = true; }, 4500);
    }

    function warnBanner(message) {
        const el = $('storageWarning');
        if (!el) return;
        el.textContent = message || '';
        el.hidden = !message;
    }

    function confirmAction(text) {
        const dialog = $('confirmDialog');
        if (!dialog) return Promise.resolve(window.confirm(text));
        $('confirmText').textContent = text;
        dialog.showModal();
        return new Promise(resolve => {
            dialog.addEventListener('close', () => resolve(dialog.returnValue === 'confirm'), { once: true });
        });
    }

    // =========================================================================
    // API DATA LOADING
    // =========================================================================
    async function loadAll() {
        const [courierRows, vehicleRows] = await Promise.all([
            api.get('/users?role=courier'),
            api.get('/vehicles')
        ]);
        couriers = Array.isArray(courierRows) ? courierRows : [];
        vehicles = Array.isArray(vehicleRows) ? vehicleRows : [];
        render();
    }

    // =========================================================================
    // RENDER FUNCTIONS
    // =========================================================================
    function renderStats() {
        const pendingCouriers = couriers.filter(c => c.approval_status === 'Pending').length;
        const approvedCouriers = couriers.filter(c => c.approval_status === 'Approved').length;
        const pendingVehicles = vehicles.filter(v => v.approval_status === 'Pending').length;
        const approvedVehicles = vehicles.filter(v => v.approval_status === 'Approved').length;
        const flaggedVehicles = vehicles.filter(v => evaluateVehicleCertificates(v).overall !== 'valid').length;
        const allNotifs = buildAllAlertsAndNotifications();
        const unreadCount = allNotifs.filter(n => !n.read).length;

        const data = [
            ['Courier approvals', pendingCouriers, `${approvedCouriers} approved · ${couriers.length} total couriers`],
            ['Vehicle approvals', pendingVehicles, `${approvedVehicles} approved in shared pool`],
            ['Certificate alerts', flaggedVehicles, `${unreadCount} unread compliance notifications`],
            ['Approved fleet pool', approvedVehicles, `${vehicles.length} total submitted vehicles`]
        ];

        $('stats').innerHTML = data.map(([title, value, note]) =>
            `<div class="dashboard-card"><h3>${title}</h3><strong>${value}</strong><p>${note}</p></div>`
        ).join('');

        if ($('navCount')) $('navCount').textContent = pendingCouriers || couriers.length;
        if ($('navVehicleCount')) $('navVehicleCount').textContent = pendingVehicles || vehicles.length;
        if ($('navNotifCount')) $('navNotifCount').textContent = unreadCount;
        if ($('headerNotifBadge')) $('headerNotifBadge').textContent = unreadCount;
    }

    function renderNotifications() {
        const container = $('notificationList');
        if (!container) return;

        const filter = $('notifFilter') ? $('notifFilter').value : 'all';
        const allItems = buildAllAlertsAndNotifications();
        const filtered = allItems.filter(item => {
            if (filter === 'all') return true;
            if (filter === 'unread') return !item.read;
            return item.type === filter;
        });

        if (!filtered.length) {
            container.innerHTML = '<p class="empty-state">No certificate alerts or notifications match this filter.</p>';
            return;
        }

        container.innerHTML = filtered.map(item => {
            const badgeClass = item.type === 'expired'
                ? 'badge-rejected'
                : item.type === 'outdated'
                    ? 'badge-busy'
                    : 'badge-accepted';
            const badgeLabel = item.type === 'expired'
                ? '⚠ Expired Certificate'
                : item.type === 'outdated'
                    ? '⏳ Outdated / Expiring Soon'
                    : '✓ Document Updated';

            return `<article class="notification-card ${item.read ? 'is-read' : 'is-unread'} notif-type-${esc(item.type)}">
                <div class="notification-card-main">
                    <div class="notification-card-top">
                        <span class="badge ${badgeClass}">${badgeLabel}</span>
                        ${!item.read ? '<span class="unread-dot" title="Unread notification">NEW</span>' : ''}
                        <span class="small">${esc(item.createdAt ? formatDateDDMMYYYY(item.createdAt) : '')}</span>
                    </div>
                    <h3>${esc(item.title)}</h3>
                    <p>${esc(item.message)}</p>
                </div>
                <div class="notification-card-actions">
                    ${item.vehicleId ? `<a href="#vehicle-${esc(item.vehicleId)}" class="btn btn-outline" data-action="inspect-vehicle" data-id="${esc(item.vehicleId)}">Inspect vehicle</a>` : ''}
                    ${!item.read ? `<button type="button" class="text-button" data-action="mark-notif-read" data-id="${esc(item.id)}">Mark as read</button>` : '<span class="small">Read</span>'}
                </div>
            </article>`;
        }).join('');
    }

    function renderCouriers() {
        const query = ($('courierSearch')?.value || '').trim().toLocaleLowerCase('en');
        const approvalFilter = $('courierApprovalFilter') ? $('courierApprovalFilter').value : 'all';

        const found = couriers.filter(c => {
            const matchesApproval = approvalFilter === 'all' || (c.approval_status || 'Pending') === approvalFilter;
            const matchesQuery = [c.name, c.username, c.nif, c.phone, c.email, c.id]
                .join(' ')
                .toLocaleLowerCase('en')
                .includes(query);
            return matchesApproval && matchesQuery;
        });

        $('courierList').innerHTML = found.map(c => {
            const submittedByCourier = vehicles.filter(v => Number(v.courier_id) === Number(c.id));
            const initials = api.initials(c.name) || 'CR';
            const appStatus = c.approval_status || 'Pending';

            return `<article class="courier-card" id="courier-${esc(c.id)}">
                <div class="courier-heading">
                    <span class="courier-avatar" aria-hidden="true">${esc(initials)}</span>
                    <div>
                        <h3>${esc(c.name)}</h3>
                        <p class="small">#${esc(c.id)} · @${esc(c.username || 'courier')}</p>
                    </div>
                    <div class="badge-stack">
                        ${approvalBadge(appStatus)}
                    </div>
                </div>

                <div class="submission-details">
                    <div><span>Email</span><strong>${esc(c.email)}</strong></div>
                    <div><span>Phone</span><strong>${esc(c.phone || '—')}</strong></div>
                    <div><span>NIF (Tax ID)</span><strong>${esc(c.nif || '—')}</strong></div>
                    <div><span>Submitted</span><strong>${esc(formatDateDDMMYYYY(c.created_at))}</strong></div>
                </div>

                <p class="card-label">Submitted vehicles · ${submittedByCourier.length}</p>
                <div class="parcel-chips">${submittedByCourier.length ? submittedByCourier.map(v => `<span class="parcel-chip">${esc(v.model)} (${esc(v.license_plate)}) · ${esc(v.approval_status)}</span>`).join('') : '<p class="small">No vehicles submitted</p>'}</div>

                ${c.approved_by_name ? `<p class="small" style="margin-bottom: 6px;">Reviewed by: <strong>${esc(c.approved_by_name)}</strong></p>` : ''}

                <div class="approval-actions">
                    <button class="btn btn-approve" data-action="approve-courier" data-id="${esc(c.id)}" ${appStatus === 'Approved' ? 'disabled' : ''}>
                        Approve courier
                    </button>
                    <button class="btn btn-reject" data-action="reject-courier" data-id="${esc(c.id)}" ${appStatus === 'Rejected' ? 'disabled' : ''}>
                        Reject
                    </button>
                </div>

                <div class="card-actions">
                    <button class="text-button" data-action="edit" data-id="${esc(c.id)}">Edit courier details</button>
                    <button class="text-button danger" data-action="delete" data-id="${esc(c.id)}">Delete</button>
                </div>
            </article>`;
        }).join('') || '<p class="empty-state">No couriers match your filters.</p>';
    }

    function renderVehicles() {
        const container = $('vehicleList');
        if (!container) return;

        const query = ($('vehicleSearch')?.value || '').trim().toLocaleLowerCase('en');
        const filter = $('approvalFilter') ? $('approvalFilter').value : 'all';
        const certFilter = $('certificateFilter') ? $('certificateFilter').value : 'all';

        const filtered = vehicles.filter(v => {
            const cert = evaluateVehicleCertificates(v);
            const matchesApproval = filter === 'all' || v.approval_status === filter;
            const matchesCert = certFilter === 'all' || cert.overall === certFilter;
            const matchesQuery = [v.model, v.license_plate, v.vehicle_type, v.submitted_by_courier_name]
                .join(' ')
                .toLocaleLowerCase('en')
                .includes(query);
            return matchesApproval && matchesCert && matchesQuery;
        });

        if (!filtered.length) {
            container.innerHTML = `<p class="empty-state">${vehicles.length ? 'No vehicles match the selected filters.' : 'No vehicles have been submitted by couriers yet.'}</p>`;
            return;
        }

        container.innerHTML = filtered.map(v => {
            const statusClass = v.approval_status === 'Approved' ? 'available' : v.approval_status === 'Rejected' ? 'rejected' : 'busy';
            const cert = evaluateVehicleCertificates(v);

            const certBanner = cert.overall === 'expired'
                ? `<div class="cert-alert-banner cert-alert-expired">⚠ <strong>Certificate Expired:</strong> ${cert.ins.state === 'expired' ? 'Insurance' : ''}${cert.ins.state === 'expired' && cert.insp.state === 'expired' ? ' &amp; ' : ''}${cert.insp.state === 'expired' ? 'Inspection' : ''} expired. Update required before approval/dispatch.</div>`
                : cert.overall === 'outdated'
                    ? `<div class="cert-alert-banner cert-alert-outdated">⏳ <strong>Expiring Soon:</strong> ${cert.ins.state === 'outdated' ? 'Insurance' : ''}${cert.ins.state === 'outdated' && cert.insp.state === 'outdated' ? ' &amp; ' : ''}${cert.insp.state === 'outdated' ? 'Inspection' : ''} certificate is nearing expiration.</div>`
                    : '<div class="cert-alert-banner cert-alert-valid">✓ Insurance &amp; inspection certificates are valid.</div>';

            return `<article class="vehicle-card ${cert.overall !== 'valid' ? 'vehicle-card-flagged' : ''}" id="vehicle-${esc(v.id)}">
                <div class="vehicle-card-badges">
                    <span class="badge badge-${statusClass}">${esc(v.approval_status)}</span>
                    ${cert.overall === 'expired'
                        ? '<span class="badge badge-rejected">⚠ Expired Docs</span>'
                        : cert.overall === 'outdated'
                            ? '<span class="badge badge-busy">⏳ Docs Expiring Soon</span>'
                            : '<span class="badge badge-available">✓ Docs Valid</span>'}
                </div>
                <h3>${esc(v.model)}</h3>
                <span class="plate">${esc(v.license_plate)}</span>
                <p>${esc(v.vehicle_type)} · Submitted by <strong>${esc(v.submitted_by_courier_name || 'Courier')}</strong></p>

                <div class="submission-details">
                    <div><span>Max Weight</span><strong>${esc(v.max_weight_kg)} kg</strong></div>
                    <div><span>Max Volume</span><strong>${esc(v.max_volume_m3)} m³</strong></div>
                    <div class="cert-cell-${cert.ins.state}">
                        <span>Insurance Exp.</span>
                        <strong>${esc(formatDateDDMMYYYY(v.insurance_expiry_date))} ${cert.ins.state === 'expired' ? '⚠' : cert.ins.state === 'outdated' ? '⏳' : ''}</strong>
                    </div>
                    <div class="cert-cell-${cert.insp.state}">
                        <span>Inspection Exp.</span>
                        <strong>${esc(formatDateDDMMYYYY(v.inspection_expiry_date))} ${cert.insp.state === 'expired' ? '⚠' : cert.insp.state === 'outdated' ? '⏳' : ''}</strong>
                    </div>
                    <div><span>Insurance Doc</span><strong>${esc(v.insurance_document_name)}</strong></div>
                    <div><span>Inspection Doc</span><strong>${esc(v.inspection_document_name)}</strong></div>
                </div>

                ${certBanner}

                ${v.approved_by_name ? `<p class="small" style="margin-top: 8px;">Reviewed by: <strong>${esc(v.approved_by_name)}</strong></p>` : ''}

                <div class="approval-actions">
                    <button class="btn btn-approve" data-action="approve-vehicle" data-id="${esc(v.id)}" ${v.approval_status === 'Approved' ? 'disabled' : ''}>
                        Approve vehicle
                    </button>
                    <button class="btn btn-reject" data-action="reject-vehicle" data-id="${esc(v.id)}" ${v.approval_status === 'Rejected' ? 'disabled' : ''}>
                        Reject
                    </button>
                </div>

                <div class="card-actions">
                    <button class="text-button" data-action="update-vehicle-docs" data-id="${esc(v.id)}">Update certificates</button>
                    <button class="text-button danger" data-action="delete-vehicle" data-id="${esc(v.id)}">Delete</button>
                </div>
            </article>`;
        }).join('');
    }

    function render() {
        renderStats();
        renderNotifications();
        renderCouriers();
        renderVehicles();
    }

    // =========================================================================
    // DIALOGS & ACTIONS
    // =========================================================================
    function openCourierDialog(id) {
        const form = $('courierForm');
        form.reset();
        $('formError').textContent = '';
        const courier = id ? couriers.find(c => Number(c.id) === Number(id)) : null;
        $('courierTitle').textContent = courier ? 'Edit courier' : 'Add courier';
        for (const key of ['id', 'name', 'username', 'nif', 'phone', 'email', 'approval_status']) {
            const field = form.elements.namedItem(key);
            if (!field) continue;
            field.value = courier ? (courier[key] ?? '') : (key === 'approval_status' ? 'Pending' : '');
        }
        $('courierDialog').showModal();
    }

    function openVehicleDocUpdate(vehicleId) {
        const vehicle = vehicles.find(v => Number(v.id) === Number(vehicleId));
        if (!vehicle) return;
        const form = $('docUpdateForm');
        form.reset();
        $('docUpdateError').textContent = '';
        $('docUpdateDescription').textContent = `${vehicle.model} · ${vehicle.license_plate} (Submitted by ${vehicle.submitted_by_courier_name || 'Courier'})`;
        form.elements.namedItem('vehicleId').value = vehicle.id;
        form.elements.namedItem('insurance_expiry_date').value = vehicle.insurance_expiry_date || '';
        form.elements.namedItem('insurance_expiry_doc').value = vehicle.insurance_document_name || '';
        form.elements.namedItem('inspection_expiry_date').value = vehicle.inspection_expiry_date || '';
        form.elements.namedItem('inspection_expiry_doc').value = vehicle.inspection_document_name || '';
        $('docUpdateDialog').showModal();
    }

    $('courierForm')?.addEventListener('submit', async event => {
        event.preventDefault();
        $('formError').textContent = '';
        const data = Object.fromEntries(new FormData(event.currentTarget));
        const id = Number(data.id);
        const payload = {
            name: (data.name || '').trim(),
            username: (data.username || '').trim(),
            email: (data.email || '').trim(),
            phone: (data.phone || '').trim(),
            nif: (data.nif || '').trim(),
            role: 'courier',
            approval_status: data.approval_status || 'Pending'
        };

        try {
            if (id) {
                await api.put(`/users/${id}`, payload);
                toast(`Courier ${payload.name} updated.`);
            } else {
                const created = await api.post('/users', payload);
                const extra = created.temporary_password ? ` Temporary password: ${created.temporary_password}` : '';
                toast(`Courier ${created.name} created.${extra}`);
            }
            $('courierDialog').close();
            await loadAll();
        } catch (err) {
            $('formError').textContent = err.message || 'Unable to save courier.';
        }
    });

    $('docUpdateForm')?.addEventListener('submit', async event => {
        event.preventDefault();
        $('docUpdateError').textContent = '';
        const data = Object.fromEntries(new FormData(event.currentTarget));
        const id = Number(data.vehicleId);
        try {
            const updated = await api.put(`/vehicles/${id}`, {
                insurance_expiry_date: (data.insurance_expiry_date || '').trim(),
                insurance_document_name: (data.insurance_expiry_doc || '').trim(),
                inspection_expiry_date: (data.inspection_expiry_date || '').trim(),
                inspection_document_name: (data.inspection_expiry_doc || '').trim()
            });
            recentNotifications.unshift({
                id: `upd-${Date.now()}`,
                type: 'updated',
                title: `Certificates Updated · ${updated.model} (${updated.license_plate})`,
                message: `Insurance exp. ${formatDateDDMMYYYY(updated.insurance_expiry_date)} (${updated.insurance_document_name}) · Inspection exp. ${formatDateDDMMYYYY(updated.inspection_expiry_date)} (${updated.inspection_document_name}).`,
                vehicleId: updated.id,
                createdAt: new Date().toISOString(),
                read: false
            });
            $('docUpdateDialog').close();
            toast(`Certificates updated for ${updated.model} (${updated.license_plate}).`);
            await loadAll();
        } catch (err) {
            $('docUpdateError').textContent = err.message || 'Unable to update vehicle certificates.';
        }
    });

    document.addEventListener('click', async event => {
        const closeTarget = event.target.closest('[data-close]');
        if (closeTarget) {
            $(closeTarget.dataset.close)?.close();
            return;
        }

        const actionEl = event.target.closest('[data-action]');
        if (!actionEl) return;
        const action = actionEl.dataset.action;
        const id = actionEl.dataset.id;

        try {
            if (action === 'approve-courier') {
                await api.post(`/users/${id}/approve`);
                toast('Courier approved.');
                await loadAll();
            } else if (action === 'reject-courier') {
                await api.post(`/users/${id}/reject`);
                toast('Courier rejected.');
                await loadAll();
            } else if (action === 'edit') {
                openCourierDialog(id);
            } else if (action === 'delete') {
                const c = couriers.find(x => Number(x.id) === Number(id));
                if (await confirmAction(`Delete courier ${c ? c.name : '#' + id}?`)) {
                    await api.del(`/users/${id}`);
                    toast('Courier deleted.');
                    await loadAll();
                }
            } else if (action === 'approve-vehicle') {
                await api.post(`/vehicles/${id}/approve`);
                toast('Vehicle approved for the shared pool.');
                await loadAll();
            } else if (action === 'reject-vehicle') {
                await api.post(`/vehicles/${id}/reject`);
                toast('Vehicle rejected.');
                await loadAll();
            } else if (action === 'update-vehicle-docs') {
                openVehicleDocUpdate(id);
            } else if (action === 'delete-vehicle') {
                const v = vehicles.find(x => Number(x.id) === Number(id));
                if (await confirmAction(`Delete vehicle ${v ? `${v.model} (${v.license_plate})` : '#' + id}?`)) {
                    await api.del(`/vehicles/${id}`);
                    toast('Vehicle deleted.');
                    await loadAll();
                }
            } else if (action === 'mark-notif-read') {
                readAlertIds.add(id);
                const found = recentNotifications.find(n => n.id === id);
                if (found) found.read = true;
                render();
            }
        } catch (err) {
            toast(err.message || 'Action failed.');
        }
    });

    $('addCourier')?.addEventListener('click', () => openCourierDialog(null));
    $('markAllReadBtn')?.addEventListener('click', () => {
        buildAllAlertsAndNotifications().forEach(n => {
            readAlertIds.add(n.id);
            n.read = true;
        });
        render();
        toast('All alerts marked as read.');
    });

    ['courierSearch', 'courierApprovalFilter', 'courierFilter', 'vehicleSearch', 'approvalFilter', 'certificateFilter', 'notifFilter'].forEach(id => {
        $(id)?.addEventListener('input', render);
        $(id)?.addEventListener('change', render);
    });

    const resetBtn = $('resetDemo');
    if (resetBtn) {
        resetBtn.textContent = 'Refresh from server';
        resetBtn.addEventListener('click', async () => {
            await loadAll();
            toast('Staff panel refreshed from the server.');
        });
    }

    // Highlight active sidebar link
    function syncNav() {
        const hash = (location.hash || '#overview').slice(1);
        document.querySelectorAll('[data-nav]').forEach(link => {
            link.classList.toggle('active', link.dataset.nav === hash);
        });
    }
    window.addEventListener('hashchange', syncNav);
    syncNav();

    // =========================================================================
    // INITIALIZATION (GET /api/me -> load couriers + vehicles)
    // =========================================================================
    (async function init() {
        try {
            me = await api.get('/me');
            if (!['staff', 'admin'].includes(me.role)) {
                warnBanner(`You are logged in as ${me.role}. Log in with a Staff or Admin account to use this panel.`);
                return;
            }
            if ($('staffWorkspaceLabel')) $('staffWorkspaceLabel').textContent = `Staff · ${me.name}`;
            if ($('staffAvatar')) $('staffAvatar').textContent = api.initials(me.name) || 'ST';
            await loadAll();
        } catch (err) {
            if (err.status === 401 || err.status === 403) {
                window.location.replace('login.html');
                return;
            }
            warnBanner(err.message || 'Unable to connect to the CourierFlow server.');
        }
    })();
})();
