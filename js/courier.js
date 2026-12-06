/* CourierFlow Courier Workspace — dispatch proposals (60 s), route pooling with vehicle capacity check,
   multi-stop route execution, re-weighting / RTO, e-POD signature and delivery history.
   All data comes from the PHP REST API (api/index.php) and the MySQL database. */
(() => {
    'use strict';
    const api = window.CFApi;
    const { esc, money, kg, num, date, pill } = api;
    const $ = id => document.getElementById(id);
    const PROPOSAL_POLL_MS = 5000;
    const DATA_POLL_MS = 15000;

    let proposals = [];
    let pool = { orders: [], vehicles: [], active_route: null };
    let route = null;
    let myOrders = [];
    let selectedVehicleId = null;
    let map = null, markers = null, bounds = null;
    let toastTimer = null, pollTimer = null, dataTimer = null, tickTimer = null;

    // =========================================================================
    // FEEDBACK
    // =========================================================================
    function toast(text) {
        $('toast').textContent = text;
        $('toast').hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { $('toast').hidden = true; }, 4500);
    }

    function banner(text, kind = 'info') {
        const box = $('courierMessage');
        box.className = `lg-banner ${kind}`;
        box.textContent = text || '';
        box.hidden = !text;
    }

    function handleError(error) {
        if (error.status === 401 || error.status === 403) {
            clearInterval(pollTimer); clearInterval(dataTimer);
            $('courierAuth').textContent = error.status === 403 ? error.message : 'Log in with an approved courier account to receive and deliver orders.';
            $('courierAuth').hidden = false;
            return;
        }
        const extra = error.details && error.details.problems ? ' ' + error.details.problems.join('. ') : '';
        banner(error.message + extra, 'error');
    }

    async function act(fn, okText) {
        try {
            const result = await fn();
            banner('');
            if (okText) toast(typeof okText === 'function' ? okText(result) : okText);
            await refreshAll();
            return result;
        } catch (e) {
            handleError(e);
            return null;
        }
    }

    function stops(order) {
        return `<div class="history-stops-grid">
            <div class="stop">
                <span class="stop-letter">A</span>
                <h4>Pick up from</h4>
                <p>${esc(order.origin_address)}</p>
                <p class="subtle">GPS: ${order.origin.join(', ')}</p>
            </div>
            <div class="stop drop">
                <span class="stop-letter">B</span>
                <h4>${order.status === 'Completed' ? 'Delivered to' : 'Deliver to'}</h4>
                <p>${esc(order.destination_address)}</p>
                <p class="subtle">GPS: ${order.destination.join(', ')}</p>
            </div>
        </div>`;
    }

    function productPills(order) {
        if (!order.products || !order.products.length) return '';
        return `<div class="route-products-list">${order.products.map(p =>
            `<span class="route-product-pill">${esc(p.description)} (${num(p.weight_kg)} kg · ${num(p.volume_m3)} m³)</span>`).join('')}</div>`;
    }

    const loadOf = o => ({ weight: o.actual_weight_kg ?? o.declared_weight_kg, volume: o.volume_m3 });

    // =========================================================================
    // HEADER IDENTITY (GET /me)
    // =========================================================================
    async function renderHeaderIdentity() {
        try {
            const me = await api.get('/me');
            $('courierWorkspaceLabel').textContent = `Courier · ${me.name}`;
            $('courierAvatar').textContent = api.initials(me.name) || 'CR';
        } catch (_) { /* the 401 banner is shown by the data calls */ }
    }

    // =========================================================================
    // AVAILABLE JOBS = DISPATCH PROPOSALS (WP3, 60 s to answer)
    // =========================================================================
    async function loadProposals() {
        proposals = await api.get('/courier/proposals');
        const now = Date.now();
        proposals.forEach(p => { p.deadline = now + p.seconds_left * 1000; });
        // Re-draw only when the list changed (the 1-second tick updates the timers), so open items and their maps stay put.
        const key = proposals.map(p => p.proposal_id).join(',');
        if (key !== renderedProposals) renderProposals();
        renderedProposals = key;
        renderStats();
    }
    let renderedProposals = null;

    const secondsLeft = p => Math.max(0, Math.round((p.deadline - Date.now()) / 1000));

    function match(order, query) {
        return [order.id, order.origin_address, order.destination_address, ...(order.products || []).map(p => p.description)]
            .join(' ').toLowerCase().includes(query.trim().toLowerCase());
    }

    function proposalItem(p, isOpen) {
        const o = p.order;
        const left = secondsLeft(p);
        return `<details class="history-item" data-id="${o.id}" data-proposal="${p.proposal_id}" ${isOpen ? 'open' : ''}>
            <summary class="history-summary">
                <div class="history-summary-left">
                    <span class="history-chevron" aria-hidden="true">▸</span>
                    <strong class="history-id">#${o.id}</strong>
                    <span class="history-item-tag">${kg(o.declared_weight_kg)} · ${num(o.volume_m3)} m³ · ${o.distance_km} km</span>
                </div>
                <div class="history-summary-middle">
                    <span class="history-route-summary">
                        <span>${esc(o.origin_address)}</span>
                        <span class="history-arrow">→</span>
                        <span>${esc(o.destination_address)}</span>
                    </span>
                </div>
                <div class="history-summary-right">
                    <span class="fee">${money(o.total_price)}</span>
                    <span class="proposal-timer">Respond in <span class="lg-countdown ${left <= 15 ? 'urgent' : ''}" data-countdown>${left}s</span></span>
                    ${pill('Pending')}
                </div>
            </summary>
            <div class="history-body">
                <div class="lg-timer-bar"><span data-bar style="width:${Math.min(100, left / 60 * 100)}%"></span></div>
                ${stops(o)}
                ${productPills(o)}
                <div class="active-action-container" style="display:flex; gap:10px; flex-wrap:wrap;">
                    <button class="btn btn-primary" data-accept="${p.proposal_id}">Accept delivery</button>
                    <button class="btn btn-outline" data-decline="${p.proposal_id}">Decline</button>
                </div>
                <div class="history-mini-map-box">
                    <div class="history-mini-map" data-plat="${o.origin[0]}" data-plng="${o.origin[1]}" data-dlat="${o.destination[0]}" data-dlng="${o.destination[1]}"></div>
                </div>
            </div>
        </details>`;
    }

    function renderProposals() {
        const list = $('availableList');
        const openIds = new Set(Array.from(list.querySelectorAll('details[open]'), d => d.dataset.id));
        const sort = $('jobSort').value;
        const found = proposals.filter(p => match(p.order, $('jobSearch').value));
        found.sort((a, b) => sort === 'pay' ? b.order.total_price - a.order.total_price
            : sort === 'weight' ? a.order.declared_weight_kg - b.order.declared_weight_kg
            : sort === 'id' ? a.order.id - b.order.id : a.deadline - b.deadline);
        list.innerHTML = found.length
            ? found.map(p => proposalItem(p, openIds.has(String(p.order.id)))).join('')
            : `<div class="empty-state"><strong>${proposals.length ? 'No matching jobs' : 'No delivery proposals right now'}</strong>${proposals.length ? 'Try another ID, address or product.' : 'New paid orders near your last drop-off appear here automatically.'}</div>`;
        attachMiniMaps(list);
    }

    // Updates the countdowns every second without calling the server.
    function tick() {
        let expired = false;
        document.querySelectorAll('#availableList [data-proposal]').forEach(item => {
            const p = proposals.find(x => x.proposal_id === Number(item.dataset.proposal));
            if (!p) return;
            const left = secondsLeft(p);
            const label = item.querySelector('[data-countdown]');
            label.textContent = left + 's';
            label.classList.toggle('urgent', left <= 15);
            item.querySelector('[data-bar]').style.width = Math.min(100, left / 60 * 100) + '%';
            if (left === 0) expired = true;
        });
        if (expired) {
            proposals = proposals.filter(p => p.deadline > Date.now());
            renderProposals();
            renderStats();
            toast('A proposal expired and was passed to the next courier.');
        }
    }

    // =========================================================================
    // ROUTE POOLING (WP2): accepted orders + vehicle selection with capacity check
    // =========================================================================
    async function loadPool() {
        pool = await api.get('/courier/pool');
        renderPool();
    }

    function selectedOrderIds() {
        return Array.from(document.querySelectorAll('[data-pool-order]:checked'), i => Number(i.value));
    }

    function selectedTotals() {
        const ids = selectedOrderIds();
        return pool.orders.filter(o => ids.includes(o.id)).reduce((t, o) => {
            const l = loadOf(o);
            return { weight: t.weight + l.weight, volume: t.volume + l.volume };
        }, { weight: 0, volume: 0 });
    }

    function compatibility(vehicle, totals) {
        if (vehicle.in_use) return { ok: false, reason: 'In use on another route' };
        const w = totals.weight > vehicle.max_weight_kg, v = totals.volume > vehicle.max_volume_m3;
        if (w && v) return { ok: false, reason: 'Maximum weight and volume exceeded' };
        if (w) return { ok: false, reason: 'Maximum weight exceeded' };
        if (v) return { ok: false, reason: 'Maximum volume exceeded' };
        return { ok: true, reason: 'Compatible' };
    }

    function renderPool() {
        const hasActive = Boolean(pool.active_route);
        $('poolBlocked').hidden = !hasActive;
        $('poolForm').hidden = hasActive;
        const checked = new Set(selectedOrderIds());
        $('poolOrders').innerHTML = pool.orders.length ? pool.orders.map(o => `
            <div class="history-item">
                <label class="history-summary lg-check" style="cursor:pointer">
                    <input type="checkbox" value="${o.id}" data-pool-order ${checked.has(o.id) ? 'checked' : ''}>
                    <span class="history-summary-left">
                        <strong class="history-id">#${o.id}</strong>
                        <span class="history-item-tag">${kg(loadOf(o).weight)} · ${num(o.volume_m3)} m³ · ${o.distance_km} km</span>
                    </span>
                    <span class="history-route-summary"><span>${esc(o.origin_address)}</span><span class="history-arrow">→</span><span>${esc(o.destination_address)}</span></span>
                    <span class="fee">${money(o.total_price)}</span>
                </label>
            </div>`).join('')
            : '<div class="empty-state"><strong>No accepted orders</strong>Accept a delivery proposal above to add it here.</div>';
        renderVehicleSelector();
    }

    function renderVehicleSelector() {
        const totals = selectedTotals();
        const box = $('vehicleSelector');
        if (!pool.orders.length) { box.innerHTML = ''; updatePreview(); return; }
        if (!pool.vehicles.length) {
            box.innerHTML = '<div class="route-vehicle-box"><p class="subtle">No approved vehicles with valid documents are available in the shared pool.</p></div>';
            updatePreview();
            return;
        }
        const selectedVehicle = pool.vehicles.find(v => v.id === selectedVehicleId);
        if (selectedVehicle && !compatibility(selectedVehicle, totals).ok) selectedVehicleId = null;
        box.innerHTML = `<div class="route-vehicle-box">
            <div class="route-vehicle-header">
                <div>
                    <h4>Vehicle for this route <span style="color:#dc2626;">*</span></h4>
                    <p class="subtle">Shared fleet pool · only approved vehicles with valid insurance and inspection.</p>
                </div>
                <span class="route-req-pill">Selected orders: <strong>${num(totals.weight)} kg</strong> · <strong>${num(totals.volume)} m³</strong></span>
            </div>
            <div class="vehicle-selector-list" role="group" aria-label="Approved vehicles">
                ${pool.vehicles.map(v => {
                    const c = compatibility(v, totals);
                    const isSelected = c.ok && v.id === selectedVehicleId;
                    const meta = `<div class="vehicle-option-meta">
                        <span>Capacity: <strong>${num(v.max_weight_kg)} kg</strong> · <strong>${num(v.max_volume_m3)} m³</strong></span>
                        <span>Route load: <strong>${num(totals.weight)} kg</strong> · <strong>${num(totals.volume)} m³</strong></span></div>`;
                    const title = `<div class="vehicle-option-title"><span class="vehicle-radio-indicator" aria-hidden="true"></span>
                        <strong>${esc(v.model)}</strong><span class="vehicle-plate-tag">${esc(v.license_plate)}</span>
                        <span class="vehicle-type-tag">${esc(v.vehicle_type)}</span></div>`;
                    if (!c.ok) {
                        return `<div class="vehicle-selector-option is-incompatible" aria-disabled="true" title="${esc(c.reason)}">
                            <div class="vehicle-option-main">${title}<span class="compat-badge compat-error">${esc(c.reason)}</span></div>${meta}</div>`;
                    }
                    return `<button type="button" class="vehicle-selector-option ${isSelected ? 'is-selected' : ''}" data-select-vehicle="${v.id}" aria-pressed="${isSelected}">
                        <div class="vehicle-option-main">${title}<span class="compat-badge ${isSelected ? 'compat-selected' : 'compat-ok'}">${isSelected ? '✓ Selected for route' : 'Compatible'}</span></div>${meta}</button>`;
                }).join('')}
            </div>
        </div>`;
        updatePreview();
    }

    function meter(label, value, max, unit) {
        const pct = max > 0 ? value / max * 100 : 0;
        const cls = pct > 100 ? 'over' : pct > 85 ? 'high' : '';
        return `<div class="lg-meter"><div class="lg-item-head"><span>${label}</span><span>${num(value)} / ${num(max)} ${unit} (${pct.toFixed(0)}%)</span></div>
            <div class="lg-meter-bar"><span class="${cls}" style="width:${Math.min(100, pct)}%"></span></div></div>`;
    }

    // Asks the server to validate the selection against the vehicle capacity (nothing is saved).
    let previewToken = 0;
    async function updatePreview() {
        const ids = selectedOrderIds();
        const box = $('poolCapacity');
        const token = ++previewToken;
        $('createRoute').disabled = true;
        if (!pool.orders.length) { box.innerHTML = ''; return; }
        if (!ids.length || !selectedVehicleId) {
            box.innerHTML = `<p class="subtle" style="color:#b45309; font-weight:600;">⚠ ${!ids.length ? 'Tick at least one accepted order' : 'Select a compatible vehicle'} to create the route.</p>`;
            return;
        }
        try {
            const c = await api.post('/routes/preview', { vehicle_id: selectedVehicleId, order_ids: ids });
            if (token !== previewToken) return;
            box.innerHTML = meter('Weight', c.total_weight_kg, c.max_weight_kg, 'kg') + meter('Volume', c.total_volume_m3, c.max_volume_m3, 'm³')
                + (c.fits ? '<p class="lg-banner ok">Fits the vehicle.</p>' : `<p class="lg-banner error">${c.problems.map(esc).join('<br>')}</p>`);
            $('createRoute').disabled = !c.fits;
        } catch (e) { handleError(e); }
    }

    async function createRoute() {
        $('createRoute').disabled = true;
        const created = await act(() => api.post('/routes', { vehicle_id: selectedVehicleId, order_ids: selectedOrderIds() }),
            r => `Route #${r.route.id} created with ${r.orders.length} order(s), ${r.route.total_distance_km} km. Start it in Active deliverables.`);
        if (created) { selectedVehicleId = null; location.hash = '#active'; }
        else updatePreview();
    }

    // =========================================================================
    // ACTIVE DELIVERABLES = CURRENT ROUTE (start, weigh, collect, deliver with e-POD)
    // =========================================================================
    async function loadRoute() {
        route = pool.active_route ? await api.get('/routes/' + pool.active_route.id) : null;
        renderRoute();
    }

    function stopItem(s, isOpen) {
        const r = route.route;
        const o = route.orders.find(x => x.id === s.order_id) || {};
        const done = Boolean(s.arrived_at);
        const isPickup = s.type === 'Pickup';
        const pickupDone = route.stops.some(x => x.order_id === s.order_id && x.type === 'Pickup' && x.arrived_at);
        const weighed = o.actual_weight_kg !== null && o.actual_weight_kg !== undefined;
        const canWeigh = !done && ['Initiated', 'In Progress'].includes(o.status) && (isPickup || !weighed);
        const canAct = r.status === 'In Progress' && !done && o.status === 'In Progress' && (isPickup || pickupDone) && weighed;
        const hint = r.status !== 'In Progress' ? (done ? '' : 'Start the route to work on this stop.')
            : done || o.status !== 'In Progress' ? ''
            : !isPickup && !pickupDone ? 'Collect this parcel first (its pickup stop).'
            : !weighed ? `Weigh the parcel first, then mark it ${isPickup ? 'collected' : 'delivered'}.` : '';
        const address = isPickup ? o.origin_address : o.destination_address;
        return `<details class="history-item ${isOpen ? 'selected' : ''}" name="active-deliverable" data-stop-id="${s.id}" ${isOpen ? 'open' : ''}>
            <summary class="history-summary">
                <div class="history-summary-left">
                    <span class="history-chevron" aria-hidden="true">▸</span>
                    <span class="lg-stop-num ${done ? 'done' : isPickup ? 'pickup' : 'dropoff'}">${s.sequence}</span>
                    <strong class="history-id">${isPickup ? 'Pickup' : 'Drop-off'} · #${s.order_id}</strong>
                </div>
                <div class="history-summary-middle"><span class="history-route-summary"><span>${esc(address)}</span></span></div>
                <div class="history-summary-right">
                    ${done ? `<span class="history-date">Done ${esc(date(s.arrived_at))}</span>` : ''}
                    ${pill(o.status)}
                </div>
            </summary>
            <div class="history-body">
                <p class="history-package-meta"><span class="history-item-tag">declared ${kg(o.declared_weight_kg)}${weighed ? ` · measured ${kg(o.actual_weight_kg)}` : ''} · ${num(o.volume_m3)} m³ · ${money(o.total_price)}</span></p>
                ${stops(o)}
                ${productPills(o)}
                ${o.status === 'RTO Hold' ? '<p class="lg-banner warn">Weight discrepancy: halt this delivery. Waiting for the client to pay the RTO fee.</p>' : ''}
                <div class="active-action-container" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                    ${canWeigh ? `<span class="lg-inline">Measured weight <input type="number" min="0.01" step="0.01" placeholder="kg" data-weigh-input="${o.id}" value="${o.actual_weight_kg ?? ''}">
                        <button class="btn btn-outline" data-weigh="${o.id}">Submit weight</button></span>` : ''}
                    ${canAct ? `<button class="btn btn-primary" data-stop="${s.id}" data-stop-type="${s.type}" data-order="${o.id}">${isPickup ? 'Parcel collected' : 'Complete delivery (e-POD)'}</button>` : ''}
                    ${hint ? `<span class="subtle">${esc(hint)}</span>` : ''}
                </div>
            </div>
        </details>`;
    }

    let openStopId = null;
    function renderRoute() {
        if (!route) {
            $('routeSummary').innerHTML = '';
            $('activeList').innerHTML = '<div class="empty-state"><strong>No active route</strong>Accept proposals, then build a route in Available jobs.</div>';
            $('mapTitle').textContent = 'Delivery map';
            $('mapMessage').textContent = 'Create a route to see its stops on the map.';
            drawRouteMap(null);
            return;
        }
        const r = route.route;
        const cap = route.capacity;
        const v = route.vehicle;
        $('mapTitle').textContent = `Route #${r.id} · ${route.stops.length} stops`;
        $('routeSummary').innerHTML = `<div class="route-vehicle-box route-vehicle-readonly">
            <div class="route-vehicle-header">
                <h4>Route #${r.id} ${pill(r.status)}</h4>
                <span class="route-req-pill">${route.orders.length} order(s) · ${route.map.distance_km} km${route.map.duration_min ? ' · ~' + Math.round(route.map.duration_min) + ' min' : ''}</span>
            </div>
            <div class="route-summary-details">
                <span><strong>Vehicle:</strong> ${v ? `${esc(v.vehicle_type)} · ${esc(v.model)} (${esc(v.license_plate)})` : '—'}</span>
                <span><strong>Started:</strong> ${r.started_at ? esc(date(r.started_at)) : 'not yet'}</span>
            </div>
            ${cap ? meter('Load', cap.total_weight_kg, cap.max_weight_kg, 'kg') : ''}
            ${r.status === 'Initiated' ? `<div class="active-action-container" style="display:flex; gap:10px; flex-wrap:wrap;">
                <button class="btn btn-primary" data-route-start>Start route (In Progress)</button>
                <button class="btn btn-outline" data-route-cancel>Cancel route</button></div>` : ''}
        </div>`;
        const remainingOnly = $('activeFilter').value === 'remaining';
        const visible = route.stops.filter(s => !remainingOnly || !s.arrived_at);
        if (!visible.some(s => s.id === openStopId)) {
            const next = route.stops.find(s => !s.arrived_at);
            openStopId = next ? next.id : null;
        }
        $('activeList').innerHTML = visible.length ? visible.map(s => stopItem(s, s.id === openStopId)).join('')
            : '<div class="empty-state"><strong>All stops done</strong>The route is complete.</div>';
        $('activeList').querySelectorAll('details[data-stop-id]').forEach(d => d.addEventListener('toggle', () => {
            if (d.open) openStopId = Number(d.dataset.stopId);
        }));
        drawRouteMap(route);
    }

    function drawRouteMap(data) {
        if (!window.L) {
            $('deliveryMap').classList.add('map-unavailable');
            $('deliveryMap').textContent = 'Map unavailable. Addresses and GPS coordinates are shown in the stop details.';
            $('fitMap').disabled = true;
            return;
        }
        if (!map) {
            map = L.map('deliveryMap', { scrollWheelZoom: false }).setView([41.1500, -8.6200], 13);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
            }).addTo(map);
            markers = L.layerGroup().addTo(map);
        }
        markers.clearLayers();
        bounds = null;
        $('fitMap').disabled = !data;
        if (!data || !data.stops.length) return;
        const line = L.polyline(data.map.geometry, { color: '#2563eb', weight: 5, opacity: 0.85, dashArray: data.map.source === 'osrm' ? null : '8 8' }).addTo(markers);
        data.stops.forEach(s => {
            const color = s.arrived_at ? '#94a3b8' : s.type === 'Pickup' ? '#2563eb' : '#16a34a';
            L.marker([s.lat, s.lng], { icon: L.divIcon({ className: '', html: `<div class="lg-marker" style="background:${color}">${s.sequence}</div>`, iconSize: [26, 26], iconAnchor: [13, 13] }) })
                .bindPopup(`<strong>${s.sequence}. ${s.type}</strong><br>Order #${s.order_id}`).addTo(markers);
        });
        bounds = line.getBounds();
        map.invalidateSize();
        map.fitBounds(bounds, { padding: [45, 45], maxZoom: 15, animate: false });
        $('mapMessage').textContent = `${data.map.source === 'osrm' ? 'Road route' : 'Straight lines (OSRM unavailable)'}: ${data.map.distance_km} km. Grey numbers are done.`;
    }

    // =========================================================================
    // DELIVERY HISTORY (GET /courier/orders)
    // =========================================================================
    async function loadMyOrders() {
        myOrders = await api.get('/courier/orders');
        renderHistory();
        renderStats();
    }

    function historyItem(o) {
        const hasSig = Boolean(o.signature_url);
        return `<details class="history-item" data-id="${o.id}">
            <summary class="history-summary">
                <div class="history-summary-left">
                    <span class="history-chevron" aria-hidden="true">▸</span>
                    <strong class="history-id">#${o.id}</strong>
                    <span class="history-item-tag">${kg(loadOf(o).weight)} · ${num(o.volume_m3)} m³ · ${o.distance_km} km</span>
                </div>
                <div class="history-summary-middle">
                    <span class="history-route-summary"><span>${esc(o.origin_address)}</span><span class="history-arrow">→</span><span>${esc(o.destination_address)}</span></span>
                </div>
                <div class="history-summary-right">
                    <span class="fee">${money(o.total_price)}</span>
                    <span class="history-date">${esc(date(o.delivered_at || o.created_at))}</span>
                    ${pill(o.status)}
                    ${hasSig ? '<span class="pod-pill">✍ e-POD</span>' : ''}
                </div>
            </summary>
            <div class="history-body">
                ${stops(o)}
                ${productPills(o)}
                <div class="route-vehicle-box route-vehicle-readonly">
                    <div class="route-summary-details">
                        <span><strong>Vehicle:</strong> ${o.vehicle ? `${esc(o.vehicle.vehicle_type)} · ${esc(o.vehicle.model)} (${esc(o.vehicle.license_plate)})` : '—'}</span>
                        <span><strong>Route status:</strong> ${esc(o.route_status || '—')}</span>
                    </div>
                </div>
                <div class="history-details-bottom">
                    <div class="history-timeline-box">
                        <h4>Delivery Timeline</h4>
                        <div class="timeline">${o.timeline.map(e => `<p>${esc(e.label)} · ${esc(date(e.at))}</p>`).join('')}</div>
                    </div>
                    ${hasSig ? `<div class="proof-card history-pod-box">
                        <h4>Proof of Delivery (e-POD)</h4>
                        <img src="${esc(o.signature_url)}" alt="Electronic Proof of Delivery" class="signature-preview-img">
                    </div>` : ''}
                    <div class="history-mini-map-box">
                        <div class="history-mini-map" data-plat="${o.origin[0]}" data-plng="${o.origin[1]}" data-dlat="${o.destination[0]}" data-dlng="${o.destination[1]}"></div>
                    </div>
                </div>
            </div>
        </details>`;
    }

    function renderHistory() {
        const done = myOrders.filter(o => ['Completed', 'Cancelled'].includes(o.status));
        const found = done.filter(o => match(o, $('historySearch').value));
        $('historyList').innerHTML = found.length ? found.map(historyItem).join('')
            : `<div class="empty-state"><strong>No completed deliveries in this view</strong>Delivered orders appear here. Try clearing your search.</div>`;
        attachMiniMaps($('historyList'));
    }

    // Small read-only map (pickup A, drop-off B) loaded when an accordion item is opened.
    function attachMiniMaps(container) {
        container.querySelectorAll('details.history-item').forEach(details => {
            const load = () => {
                const div = details.querySelector('.history-mini-map');
                if (!div || div._miniMapDone || !window.L) return;
                div._miniMapDone = true;
                setTimeout(() => {
                    const mini = L.map(div, { dragging: false, zoomControl: false, scrollWheelZoom: false, doubleClickZoom: false,
                        touchZoom: false, boxZoom: false, keyboard: false, attributionControl: false });
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 18 }).addTo(mini);
                    const A = L.latLng(+div.dataset.plat, +div.dataset.plng), B = L.latLng(+div.dataset.dlat, +div.dataset.dlng);
                    L.circleMarker(A, { radius: 7, color: '#fff', weight: 2, fillColor: '#2563eb', fillOpacity: 1 }).bindTooltip('Pickup').addTo(mini);
                    L.circleMarker(B, { radius: 7, color: '#fff', weight: 2, fillColor: '#16a34a', fillOpacity: 1 }).bindTooltip('Drop-off').addTo(mini);
                    L.polyline([A, B], { color: '#94a3b8', weight: 2, dashArray: '5 5' }).addTo(mini);
                    mini.fitBounds([A, B], { padding: [22, 22] });
                }, 50);
            };
            details.addEventListener('toggle', () => { if (details.open) load(); });
            if (details.open) load();
        });
    }

    // =========================================================================
    // DASHBOARD
    // =========================================================================
    function renderStats() {
        const completed = myOrders.filter(o => o.status === 'Completed');
        const active = myOrders.filter(o => ['Initiated', 'In Progress', 'RTO Hold'].includes(o.status)).length;
        $('statAvailable').textContent = $('availableCount').textContent = proposals.length;
        $('statActive').textContent = $('activeCount').textContent = active;
        $('statCompleted').textContent = completed.length;
        $('statEarnings').textContent = money(completed.reduce((sum, o) => sum + o.total_price, 0));
    }

    // =========================================================================
    // DIALOGS (confirmation + e-POD signature pad)
    // =========================================================================
    async function confirmAction(title, text, label) {
        const dialog = $('confirmDialog');
        $('confirmTitle').textContent = title;
        $('confirmText').textContent = text;
        $('confirmButton').textContent = label;
        dialog.returnValue = 'cancel';
        dialog.showModal();
        return new Promise(resolve => dialog.addEventListener('close', () => resolve(dialog.returnValue === 'confirm'), { once: true }));
    }

    function requestSignature(orderLabel) {
        return new Promise(resolve => {
            const dialog = $('signatureDialog');
            const canvas = $('signatureCanvas');
            const errorMsg = $('signatureError');
            $('signatureOrderCode').textContent = orderLabel;
            errorMsg.hidden = true;
            dialog.showModal();

            const rect = canvas.getBoundingClientRect();
            const dpr = window.devicePixelRatio || 1;
            canvas.width = Math.round((rect.width || 450) * dpr);
            canvas.height = Math.round((rect.height || 180) * dpr);
            const ctx = canvas.getContext('2d');
            ctx.scale(dpr, dpr);
            ctx.strokeStyle = '#0f172a';
            ctx.lineWidth = 2.5;
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';

            let isDrawing = false, hasDrawn = false;
            const pos = e => { const r = canvas.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top }; };
            canvas.onpointerdown = e => { isDrawing = true; const p = pos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); try { canvas.setPointerCapture(e.pointerId); } catch (_) {} };
            canvas.onpointermove = e => { if (!isDrawing) return; const p = pos(e); ctx.lineTo(p.x, p.y); ctx.stroke(); hasDrawn = true; errorMsg.hidden = true; };
            canvas.onpointerup = canvas.onpointercancel = e => { isDrawing = false; try { canvas.releasePointerCapture(e.pointerId); } catch (_) {} };
            $('clearSignatureBtn').onclick = () => { ctx.clearRect(0, 0, rect.width, rect.height); hasDrawn = false; errorMsg.hidden = true; };

            function finish(value) {
                canvas.onpointerdown = canvas.onpointermove = canvas.onpointerup = canvas.onpointercancel = null;
                $('clearSignatureBtn').onclick = $('cancelSignatureBtn').onclick = $('confirmSignatureBtn').onclick = null;
                dialog.removeEventListener('cancel', onCancel);
                resolve(value);
            }
            function onCancel() { finish(null); }
            $('cancelSignatureBtn').onclick = () => { dialog.close('cancel'); finish(null); };
            $('confirmSignatureBtn').onclick = () => {
                if (!hasDrawn) { errorMsg.hidden = false; return; }
                const dataUrl = canvas.toDataURL('image/png');
                dialog.close('confirm');
                finish(dataUrl);
            };
            dialog.addEventListener('cancel', onCancel, { once: true });
        });
    }

    // =========================================================================
    // EVENTS
    // =========================================================================
    document.addEventListener('click', async event => {
        const t = event.target.closest('button');
        if (!t || !t.closest('main')) return;
        if (t.dataset.selectVehicle) {
            selectedVehicleId = Number(t.dataset.selectVehicle);
            renderVehicleSelector();
        } else if (t.dataset.accept) {
            act(() => api.post(`/proposals/${t.dataset.accept}/accept`), o => `Order #${o.id} accepted. Add it to a route below.`);
        } else if (t.dataset.decline) {
            act(() => api.post(`/proposals/${t.dataset.decline}/decline`), 'Declined. The order goes to the next nearest courier.');
        } else if (t.id === 'createRoute') {
            createRoute();
        } else if (t.hasAttribute('data-route-start')) {
            act(() => api.post(`/routes/${route.route.id}/start`), 'Route started. Drive safe!');
        } else if (t.hasAttribute('data-route-cancel')) {
            if (await confirmAction(`Cancel route #${route.route.id}?`, 'The route is deleted and its orders go back to your accepted orders, so you can build a new route.', 'Cancel route')) {
                act(() => api.post(`/routes/${route.route.id}/cancel`), 'Route cancelled. Orders are back in your accepted list.');
            }
        } else if (t.dataset.weigh) {
            const value = document.querySelector(`[data-weigh-input="${t.dataset.weigh}"]`).value;
            act(() => api.post(`/orders/${t.dataset.weigh}/reweigh`, { measured_weight_kg: Number(value) }), r => r.message);
        } else if (t.dataset.stop) {
            if (t.dataset.stopType === 'Dropoff') {
                const signature = await requestSignature(`order #${t.dataset.order}`);
                if (!signature) return; // no delivery without the recipient's signature
                act(() => api.post(`/routes/${route.route.id}/stops/${t.dataset.stop}/complete`, { signature }), `Order #${t.dataset.order} delivered. Added to your history with e-POD.`);
            } else {
                act(() => api.post(`/routes/${route.route.id}/stops/${t.dataset.stop}/complete`), `Parcel #${t.dataset.order} collected.`);
            }
        }
    });

    document.addEventListener('change', event => {
        if (event.target.matches('[data-pool-order]')) renderVehicleSelector();
    });
    $('jobSearch').addEventListener('input', renderProposals);
    $('jobSort').addEventListener('change', renderProposals);
    $('historySearch').addEventListener('input', renderHistory);
    $('activeFilter').addEventListener('change', renderRoute);
    $('fitMap').addEventListener('click', () => {
        if (map && bounds) map.fitBounds(bounds, { padding: [45, 45], maxZoom: 15 });
    });

    function nav() {
        const section = location.hash.slice(1) || 'dashboard';
        document.querySelectorAll('[data-section]').forEach(link => {
            const active = link.dataset.section === section;
            link.classList.toggle('active', active);
            if (active) link.setAttribute('aria-current', 'location');
            else link.removeAttribute('aria-current');
        });
        if (section === 'active' && map) setTimeout(() => { map.invalidateSize(); if (bounds) map.fitBounds(bounds, { padding: [45, 45], maxZoom: 15 }); }, 250);
    }
    window.addEventListener('hashchange', nav);

    // =========================================================================
    // INITIALIZATION + polling (proposals every 5 s, the rest every 15 s)
    // =========================================================================
    async function refreshAll() {
        await loadProposals();
        await loadPool();
        await Promise.all([loadRoute(), loadMyOrders()]);
        $('courierAuth').hidden = true;
    }

    renderHeaderIdentity();
    nav();
    refreshAll().then(() => {
        pollTimer = setInterval(() => loadProposals().catch(handleError), PROPOSAL_POLL_MS);
        // Skip the background refresh while the courier is typing a weight, so the field is not reset.
        dataTimer = setInterval(() => {
            if (document.activeElement && document.activeElement.matches('[data-weigh-input]')) return;
            loadPool().then(() => Promise.all([loadRoute(), loadMyOrders()])).catch(() => {});
        }, DATA_POLL_MS);
        tickTimer = setInterval(tick, 1000);
    }).catch(handleError);
})();
