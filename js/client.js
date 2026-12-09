// =====================================
// COURIERFLOW - CLIENT PAGE
// Products, order creation with live price (Leaflet + OSRM), payment, tracking, RTO fee and e-POD.
// All data comes from the PHP REST API (api/index.php) and the MySQL database.
// =====================================

(() => {
    "use strict";

    const api = window.CFApi;
    const { esc, money, kg, num, date, pill } = api;
    const $ = id => document.getElementById(id);

    // Initial map position: FEUP, Porto
    const DEFAULT_CENTER = [41.1780, -8.5980];
    const REFRESH_MS = 10000;

    const ACTIVE_STATUSES = ["Pending", "Initiated", "In Progress", "RTO Hold"];
    const HISTORY_STATUSES = ["Completed", "Cancelled"];

    const CATEGORY_LABELS = {
        electronics: "Electronics",
        clothing: "Clothing",
        documents: "Documents",
        books: "Books",
        other: "Other"
    };

    let products = [];
    let orders = [];
    let loggedIn = true;

    // =====================================
    // HELPERS
    // =====================================

    let toastTimer = null;

    function toast(message) {
        const el = $("toast");
        if (!el) return;
        el.textContent = message;
        el.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { el.hidden = true; }, 4500);
    }

    function banner(text, kind = "info") {
        const box = $("clientMessage");
        box.className = `lg-banner ${kind}`;
        box.textContent = text || "";
        box.hidden = !text;
    }

    function handleError(error) {
        if (error.status === 401 || error.status === 403) {
            loggedIn = false;
            $("clientAuth").hidden = false;
            return;
        }
        banner(error.message, "error");
    }

    function setError(inputId, errorId, message) {
        $(errorId).textContent = message;
        $(inputId).classList.add("input-error");
    }

    function clearError(inputId, errorId) {
        $(errorId).textContent = "";
        $(inputId).classList.remove("input-error");
    }

    function categoryLabel(category) {
        return CATEGORY_LABELS[category] || "Other";
    }

    // =====================================
    // HEADER IDENTITY (GET /me)
    // =====================================

    async function renderHeaderIdentity() {
        try {
            const me = await api.get("/me");
            $("clientWorkspaceLabel").textContent = `Client · ${me.name}`;
            $("clientAvatar").textContent = api.initials(me.name) || "CL";
            if (me.role !== "client") {
                $("clientAuth").textContent = `You are logged in as ${me.role}. Log in with a client account to use this page.`;
                $("clientAuth").hidden = false;
            }
        } catch (e) {
            handleError(e);
        }
    }

    // =====================================
    // PRODUCTS (GET/POST/DELETE /products)
    // =====================================

    async function loadProducts() {
        products = await api.get("/products");
        renderProducts();
        renderStats();
    }

    $("productForm").addEventListener("submit", async event => {
        event.preventDefault();

        const description = $("productDescription").value.trim();
        const category = $("productCategory").value;
        const weightValue = $("productWeight").value.trim();
        const volumeValue = $("productVolume").value.trim();
        const weight = Number(weightValue);
        const volume = Number(volumeValue);

        [
            ["productDescription", "productDescriptionError"],
            ["productCategory", "productCategoryError"],
            ["productWeight", "productWeightError"],
            ["productVolume", "productVolumeError"]
        ].forEach(([input, error]) => clearError(input, error));

        let valid = true;

        if (description === "") {
            setError("productDescription", "productDescriptionError", "Description is required.");
            valid = false;
        }

        if (!CATEGORY_LABELS[category]) {
            setError("productCategory", "productCategoryError", "Select a category.");
            valid = false;
        }

        if (weightValue === "" || !Number.isFinite(weight) || weight <= 0) {
            setError("productWeight", "productWeightError", "Enter a valid positive weight.");
            valid = false;
        }

        if (volumeValue === "" || !Number.isFinite(volume) || volume <= 0) {
            setError("productVolume", "productVolumeError", "Enter a valid positive volume.");
            valid = false;
        }

        if (!valid) return;

        try {
            await api.post("/products", { description, category, weight_kg: weight, volume_m3: volume });
            $("productForm").reset();
            await loadProducts();
            toast(`Product "${description}" added.`);
        } catch (e) {
            handleError(e);
        }
    });

    async function removeProduct(id) {
        try {
            await api.del(`/products/${id}`);
            await loadProducts();
            toast("Product removed.");
        } catch (e) {
            toast(e.message);
        }
    }

    function renderProducts() {
        // Registered products list
        const list = $("productsList");

        if (products.length === 0) {
            list.innerHTML = `<div class="empty-state"><strong>No products yet</strong>Add your first product using the form.</div>`;
        } else {
            list.innerHTML = products.map(p => `
                <div class="client-product-row">
                    <div>
                        <strong>${esc(p.description)}</strong>
                        <span class="history-item-tag">${esc(categoryLabel(p.category))} · ${num(p.weight_kg)} kg · ${num(p.volume_m3)} m³</span>
                    </div>
                    <button type="button" class="btn btn-outline client-remove" data-remove="${p.id}" aria-label="Remove ${esc(p.description)}">Remove</button>
                </div>`).join("");
        }

        // Product selection inside the order form (keep current selection)
        const selection = $("productSelection");
        const checked = new Set(selectedProductIds().map(String));

        if (products.length === 0) {
            selection.innerHTML = "<p>No products available. Register a product first.</p>";
            updateProductDropdownLabel();
            return;
        }

        selection.innerHTML = products.map(p => `
            <label class="product-option">
                <input type="checkbox" name="selectedProducts" value="${p.id}" ${checked.has(String(p.id)) ? "checked" : ""}>
                <span>${esc(p.description)} <small>· ${esc(categoryLabel(p.category))} · ${num(p.weight_kg)} kg · ${num(p.volume_m3)} m³</small></span>
            </label>`).join("");

        updateProductDropdownLabel();
    }

    function selectedProductIds() {
        return Array.from(
            $("productSelection").querySelectorAll('input[name="selectedProducts"]:checked'),
            input => Number(input.value)
        );
    }

    // Dropdown summary text: reflects the current selection
    function updateProductDropdownLabel() {
        const label = $("productDropdownLabel");
        const selected = selectedProductIds();

        if (products.length === 0) {
            label.textContent = "No products available";
        } else if (selected.length === 0) {
            label.textContent = "Select products";
        } else if (selected.length === 1) {
            const product = products.find(p => p.id === selected[0]);
            label.textContent = product ? product.description : "1 product selected";
        } else {
            const total = products.filter(p => selected.includes(p.id)).reduce((s, p) => s + p.weight_kg, 0);
            label.textContent = `${selected.length} products selected · ${num(total)} kg`;
        }
    }

    $("productSelection").addEventListener("change", () => {
        $("orderProductsError").textContent = "";
        updateProductDropdownLabel();
        invalidateQuote();
    });

    // Close the dropdown when clicking outside of it or pressing Escape
    document.addEventListener("click", event => {
        const dropdown = $("productDropdown");
        if (dropdown.open && !dropdown.contains(event.target)) {
            dropdown.open = false;
        }
    });

    $("productDropdown").addEventListener("keydown", event => {
        if (event.key === "Escape") {
            $("productDropdown").open = false;
            $("productDropdownLabel").focus();
        }
    });

    $("productsList").addEventListener("click", event => {
        const button = event.target.closest("[data-remove]");
        if (button) removeProduct(Number(button.dataset.remove));
    });

    // =====================================
    // LEAFLET MAP (click to pick A and B)
    // =====================================

    const DEFAULT_MAP_MESSAGE = "Click the map to set the pickup (A), then the delivery (B).";

    let map = null;
    let markerLayer = null;
    let routeLayer = null;
    let routeBounds = null;
    let nextPoint = "origin";

    function pin(label, dropoff) {
        return L.divIcon({
            className: `map-pin ${dropoff ? "dropoff" : ""}`,
            html: label,
            iconSize: [32, 32],
            iconAnchor: [16, 16]
        });
    }

    function initMap() {
        const container = $("orderMap");

        if (typeof L === "undefined") {
            container.classList.add("map-unavailable");
            container.textContent = "The map could not be loaded. Type the coordinates instead.";
            $("mapMessage").textContent = "Map library unavailable.";
            return;
        }

        map = L.map(container).setView(DEFAULT_CENTER, 12);

        const tiles = L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
            maxZoom: 19,
            attribution: "&copy; <a href=\"https://www.openstreetmap.org/copyright\">OpenStreetMap</a> contributors"
        }).addTo(map);

        let tileWarningShown = false;
        tiles.on("tileerror", () => {
            if (tileWarningShown) return;
            tileWarningShown = true;
            $("mapMessage").textContent = "Some map tiles could not be loaded. Check your internet connection.";
        });

        markerLayer = L.layerGroup().addTo(map);
        routeLayer = L.layerGroup().addTo(map);

        map.on("click", event => {
            const lat = event.latlng.lat.toFixed(6);
            const lng = event.latlng.lng.toFixed(6);
            if (nextPoint === "origin") {
                $("originLat").value = lat;
                $("originLng").value = lng;
                nextPoint = "destination";
            } else {
                $("destLat").value = lat;
                $("destLng").value = lng;
                nextPoint = "origin";
            }
            invalidateQuote();
            updateMap();
        });

        $("mapMessage").textContent = DEFAULT_MAP_MESSAGE;

        // The map sits in a flex/sticky card: make sure Leaflet knows its real size.
        requestAnimationFrame(() => map.invalidateSize());
        window.addEventListener("load", () => map.invalidateSize());
        window.addEventListener("resize", () => map.invalidateSize());
    }

    // Silent read used for the live preview (no error messages).
    function peekPoint(latId, lngId) {
        const latRaw = $(latId).value.trim();
        const lngRaw = $(lngId).value.trim();
        if (latRaw === "" || lngRaw === "") return null;

        const lat = Number(latRaw);
        const lng = Number(lngRaw);

        if (!Number.isFinite(lat) || !Number.isFinite(lng) ||
            lat < -90 || lat > 90 || lng < -180 || lng > 180) {
            return null;
        }
        return [lat, lng];
    }

    // Markers + dashed straight line; the real road route is drawn after "Get price" (server uses OSRM).
    function updateMap(geometry) {
        if (!map) return;

        markerLayer.clearLayers();
        routeLayer.clearLayers();
        routeBounds = null;

        const origin = peekPoint("originLat", "originLng");
        const destination = peekPoint("destLat", "destLng");

        if (origin) {
            L.marker(origin, { icon: pin("A", false), title: "Pickup" })
                .bindPopup("Pickup location<br>" + origin.join(", "))
                .addTo(markerLayer);
        }

        if (destination) {
            L.marker(destination, { icon: pin("B", true), title: "Delivery" })
                .bindPopup("Delivery location<br>" + destination.join(", "))
                .addTo(markerLayer);
        }

        if (!origin || !destination) {
            $("mapMessage").textContent = origin ? "Now click the delivery location (B)." : DEFAULT_MAP_MESSAGE;
            return;
        }

        const line = geometry && geometry.length > 1
            ? L.polyline(geometry, { color: "#2563eb", weight: 5, opacity: 0.85 })
            : L.polyline([origin, destination], { color: "#64748b", weight: 3, dashArray: "6 8" });
        line.addTo(routeLayer);

        routeBounds = line.getBounds();
        map.invalidateSize();
        map.fitBounds(routeBounds, { padding: [45, 45], maxZoom: 15 });
        if (!geometry) $("mapMessage").textContent = "Click “Get price” to calculate the road route and the price.";
    }

    let previewTimer = null;
    ["originLat", "originLng", "destLat", "destLng"].forEach(id => {
        $(id).addEventListener("input", () => {
            invalidateQuote();
            clearTimeout(previewTimer);
            previewTimer = setTimeout(() => updateMap(), 450);
        });
    });

    $("fitMap").addEventListener("click", () => {
        if (map && routeBounds) {
            map.fitBounds(routeBounds, { padding: [45, 45], maxZoom: 15 });
        } else if (map) {
            map.setView(DEFAULT_CENTER, 12);
        }
    });

    // =====================================
    // PRICE QUOTE + CREATE ORDER (POST /pricing/quote, POST /orders)
    // =====================================

    function invalidateQuote() {
        $("quoteBox").innerHTML = "";
        $("placeOrder").disabled = true;
    }

    // Validates the form and returns the request body, or null (errors shown next to the fields).
    function readShipment(requireAddresses) {
        const fields = [
            ["originLat", "originLatError", -90, 90],
            ["originLng", "originLngError", -180, 180],
            ["destLat", "destLatError", -90, 90],
            ["destLng", "destLngError", -180, 180]
        ];

        const values = {};
        let valid = true;

        const ids = selectedProductIds();
        $("orderProductsError").textContent = ids.length === 0 ? "Please select at least one product." : "";
        if (ids.length === 0) valid = false;

        fields.forEach(([id, errorId, min, max]) => {
            clearError(id, errorId);

            const raw = $(id).value.trim();
            const number = Number(raw);

            if (raw === "" || !Number.isFinite(number) || number < min || number > max) {
                setError(id, errorId, raw === "" ? "Click the map or enter a value." : `Enter a number between ${min} and ${max}.`);
                valid = false;
            } else {
                values[id] = number;
            }
        });

        ["originAddress", "destAddress"].forEach(id => clearError(id, id + "Error"));
        if (requireAddresses) {
            ["originAddress", "destAddress"].forEach(id => {
                if ($(id).value.trim() === "") {
                    setError(id, id + "Error", "Write the address so the courier can find it.");
                    valid = false;
                }
            });
        }

        if (valid && values.originLat === values.destLat && values.originLng === values.destLng) {
            setError("destLat", "destLatError", "Destination must differ from the origin.");
            valid = false;
        }

        if (!valid) return null;

        return {
            product_ids: ids,
            origin_address: $("originAddress").value.trim(),
            destination_address: $("destAddress").value.trim(),
            origin_lat: values.originLat,
            origin_lng: values.originLng,
            destination_lat: values.destLat,
            destination_lng: values.destLng
        };
    }

    async function getQuote() {
        const shipment = readShipment(false);
        if (!shipment) return;
        clearTimeout(previewTimer);
        $("getQuote").disabled = true;
        try {
            const q = await api.post("/pricing/quote", shipment);
            updateMap(q.geometry);
            $("mapMessage").textContent = `${q.distance_source === "osrm" ? "Driving route" : "Straight line (routing unavailable)"}: ${q.distance_km} km`;
            $("quoteBox").innerHTML = `<table class="lg-table">
                <tr><td>Base fee</td><td>${money(q.base_fee)}</td></tr>
                <tr><td>Distance ${q.distance_km} km ${q.distance_source === "osrm" ? "(OSRM road)" : "(straight line)"}</td><td>${money(q.distance_fee)}</td></tr>
                <tr><td>Chargeable weight MAX(${num(q.actual_weight_kg)} kg, ${num(q.volume_m3)} m³ × 200 = ${num(q.volumetric_weight_kg)} kg) = ${num(q.chargeable_weight_kg)} kg</td><td>${money(q.weight_fee)}</td></tr>
                <tr class="total"><td>Total</td><td>${money(q.total_price)}</td></tr></table>`;
            $("placeOrder").disabled = false;
        } catch (e) {
            handleError(e);
        } finally {
            $("getQuote").disabled = false;
        }
    }

    $("getQuote").addEventListener("click", getQuote);
    ["originAddress", "destAddress"].forEach(id => $(id).addEventListener("input", () => clearError(id, id + "Error")));

    function resetOrderForm() {
        $("orderForm").reset();
        ["originLat", "originLng", "destLat", "destLng", "originAddress", "destAddress"].forEach(id => {
            clearError(id, id + "Error");
        });
        $("orderProductsError").textContent = "";
        $("productDropdown").open = false;
        nextPoint = "origin";
        invalidateQuote();
        updateProductDropdownLabel();
        updateMap();
    }

    $("clearOrder").addEventListener("click", resetOrderForm);

    $("orderForm").addEventListener("submit", async event => {
        event.preventDefault();
        const shipment = readShipment(true);
        if (!shipment) return;
        $("placeOrder").disabled = true;
        try {
            const result = await api.post("/orders", shipment);
            resetOrderForm();
            await loadOrders();
            toast(`Order #${result.order.id} created (${money(result.order.total_price)}). Pay it to send it to the nearest courier.`);
            location.hash = "#orders";
        } catch (e) {
            handleError(e);
            $("placeOrder").disabled = false;
        }
    });

    // =====================================
    // ORDERS (GET /orders, payment and RTO fee)
    // =====================================

    async function loadOrders() {
        orders = await api.get("/orders");
        loggedIn = true;
        $("clientAuth").hidden = true;
        renderOrders();
        renderStats();
    }

    function totalsOf(order) {
        if (order.products.length) {
            return order.products.reduce((sum, p) => ({
                weight: sum.weight + p.weight_kg * p.quantity,
                volume: sum.volume + p.volume_m3 * p.quantity
            }), { weight: 0, volume: 0 });
        }
        return { weight: order.declared_weight_kg, volume: order.volume_m3 };
    }

    function orderActions(order) {
        if (order.status === "Pending" && order.payment_status !== "Paid") {
            return `<div class="order-actions-row">
                <button type="button" class="btn btn-primary" data-pay="${order.id}">Pay ${money(order.total_price)}</button>
                <span class="subtle">Orders are offered to couriers only after payment.</span></div>`;
        }
        if (order.status === "Pending") {
            return `<p class="lg-banner info">Paid. Looking for the nearest available courier…${order.passed_count ? ` (${order.passed_count} courier(s) passed so far)` : ""}</p>`;
        }
        if (order.rto) {
            return `<div class="lg-banner warn"><strong>Shipment on hold (Return to Origin).</strong><br>${esc(order.rto.message)}
                <div class="lg-actions" style="margin-top:8px">
                    <button type="button" class="lg-btn" data-rto="${order.id}" data-resolution="deliver">Pay ${money(order.rto.amount_due)} &amp; deliver</button>
                    <button type="button" class="lg-btn outline" data-rto="${order.id}" data-resolution="return">Pay ${money(order.rto.amount_due)} &amp; return to origin</button>
                </div></div>`;
        }
        return "";
    }

    function renderOrderItem(order, isOpen) {
        const items = order.products;
        const totals = totalsOf(order);
        const count = items.length;
        const hasSig = Boolean(order.signature_url);

        return `<details class="history-item" name="client-order" data-id="${order.id}" ${isOpen ? "open" : ""}>
            <summary class="history-summary">
                <div class="history-summary-left">
                    <span class="history-chevron" aria-hidden="true">▸</span>
                    <strong class="history-id">#${order.id}</strong>
                    <span class="history-item-tag">${count ? `${count} product${count === 1 ? "" : "s"} · ` : ""}${num(totals.weight)} kg · ${num(totals.volume)} m³</span>
                </div>
                <div class="history-summary-right">
                    <span class="fee">${money(order.total_price)}</span>
                    <span class="history-date">${esc(date(order.created_at))}</span>
                    ${order.status === "Pending" ? `<span class="history-item-tag">${esc(order.payment_status)}</span>` : ""}
                    ${pill(order.status)}
                    ${hasSig ? '<span class="pod-pill">✍ e-POD</span>' : ""}
                </div>
            </summary>
            <div class="history-body">
                ${orderActions(order)}
                <div class="history-stops-grid">
                    <div class="stop">
                        <span class="stop-letter">A</span>
                        <h4>Pick up from</h4>
                        <p>${esc(order.origin_address)}</p>
                        <p class="subtle">GPS: ${order.origin.join(", ")}</p>
                    </div>
                    <div class="stop drop">
                        <span class="stop-letter">B</span>
                        <h4>${order.status === "Completed" ? "Delivered to" : "Deliver to"}</h4>
                        <p>${esc(order.destination_address)}</p>
                        <p class="subtle">GPS: ${order.destination.join(", ")}</p>
                    </div>
                </div>
                <div class="order-facts">
                    <div><span>Price</span>${money(order.total_price)} · ${esc(order.payment_status)}</div>
                    <div><span>Distance</span>${order.distance_km} km</div>
                    <div><span>Weight</span>declared ${kg(order.declared_weight_kg)}${order.actual_weight_kg !== null ? ` · measured ${kg(order.actual_weight_kg)}` : ""}</div>
                    <div><span>Courier</span>${esc(order.courier_name || "Not assigned yet")}</div>
                    <div><span>Vehicle</span>${order.vehicle ? `${esc(order.vehicle.vehicle_type)} · ${esc(order.vehicle.model)}` : "—"}</div>
                </div>
                ${count ? `<div>
                    <h4>Products</h4>
                    <ul class="client-order-products">
                        ${items.map(p => `<li><strong>${esc(p.description)}</strong> <span>${esc(categoryLabel(p.category))} · ${num(p.weight_kg)} kg · ${num(p.volume_m3)} m³</span></li>`).join("")}
                    </ul>
                </div>` : ""}
                <div class="history-timeline-box" style="padding-left:0">
                    <h4>Timeline</h4>
                    <div class="timeline">
                        ${order.timeline.map(e => `<p>${esc(e.label)} · ${esc(date(e.at))}</p>`).join("")}
                    </div>
                </div>
                ${hasSig ? `
                <div class="proof-card history-pod-box" style="margin-top: 12px;">
                    <h4>Electronic Proof of Delivery (e-POD)</h4>
                    <img src="${esc(order.signature_url)}" alt="Proof of delivery for order #${order.id}" class="signature-preview-img">
                </div>` : ""}
            </div>
        </details>`;
    }

    function renderOrders() {
        const openIds = new Set(Array.from(document.querySelectorAll("#ordersList details[open], #orderHistoryList details[open]"), d => d.dataset.id));
        const active = orders.filter(o => ACTIVE_STATUSES.includes(o.status));
        const history = orders.filter(o => HISTORY_STATUSES.includes(o.status));

        $("ordersList").innerHTML = active.length
            ? active.map(o => renderOrderItem(o, openIds.has(String(o.id)))).join("")
            : `<div class="empty-state"><strong>No active orders</strong>Create an order to see it here.</div>`;

        $("orderHistoryList").innerHTML = history.length
            ? history.map(o => renderOrderItem(o, openIds.has(String(o.id)))).join("")
            : `<div class="empty-state"><strong>No completed orders yet</strong>Delivered and returned orders will appear here.</div>`;
    }

    document.addEventListener("click", async event => {
        const button = event.target.closest("[data-pay], [data-rto]");
        if (!button) return;
        button.disabled = true;
        try {
            // WP1: start the payment at MockGateway and send the client to its checkout page.
            // MockGateway sends the client back to client.html?payment_intent=... (see handlePaymentReturn).
            const r = button.dataset.pay
                ? await api.post(`/orders/${button.dataset.pay}/pay`)
                : await api.post(`/orders/${button.dataset.rto}/rto/pay`, { resolution: button.dataset.resolution });
            window.location.href = r.payment_url;
        } catch (e) {
            button.disabled = false;
            handleError(e);
        }
    });

    // Back from MockGateway: the server asks MockGateway for the real result (never trusts the URL).
    async function handlePaymentReturn() {
        const params = new URLSearchParams(location.search);
        const intent = params.get("payment_intent");
        if (!intent) return;
        history.replaceState(null, "", location.pathname + "#orders");
        nav();
        try {
            const r = await api.post("/payments/confirm", { payment_intent: intent, redirect_status: params.get("redirect_status") });
            if (r.status === "Succeeded" && r.kind === "Adjustment") {
                toast(r.resolution === "return" ? "Fee paid. Your parcel will be returned to the origin." : "Fee paid. Your parcel is released for delivery.");
            } else if (r.status === "Succeeded") {
                toast(r.dispatched ? "Payment received. The nearest courier has 60 seconds to accept." : "Payment received. Waiting for an available courier.");
            } else if (r.status === "Failed") {
                banner(`Payment of ${money(r.amount)} for order #${r.order_id} failed or was cancelled. You can try again.`, "error");
            } else {
                banner("Your payment is still being processed. Please reload the page in a moment.", "info");
            }
        } catch (e) {
            handleError(e);
        }
    }

    // =====================================
    // DASHBOARD / SIDEBAR COUNTS
    // =====================================

    function renderStats() {
        const active = orders.filter(o => ACTIVE_STATUSES.includes(o.status)).length;
        const completed = orders.filter(o => o.status === "Completed").length;

        $("statTotal").textContent = orders.length;
        $("statActive").textContent = active;
        $("statCompleted").textContent = completed;
        $("statProducts").textContent = products.length;

        $("activeCount").textContent = active;
        $("productCount").textContent = products.length;
    }

    // =====================================
    // NAVIGATION
    // =====================================

    function nav() {
        const section = location.hash.slice(1) || "dashboard";

        document.querySelectorAll("[data-section]").forEach(link => {
            const active = link.dataset.section === section;
            link.classList.toggle("active", active);
            if (active) link.setAttribute("aria-current", "location");
            else link.removeAttribute("aria-current");
        });

        if (section === "create-order" && map) {
            setTimeout(() => map.invalidateSize(), 250);
        }
    }

    window.addEventListener("hashchange", nav);

    // =====================================
    // INITIALIZATION
    // =====================================

    renderProducts();
    renderOrders();
    initMap();
    nav();
    renderHeaderIdentity();
    handlePaymentReturn().finally(() => Promise.all([loadProducts(), loadOrders()]).catch(handleError));
    // Status changes made by couriers (accepted, picked up, delivered, RTO) appear without reloading.
    setInterval(() => { if (loggedIn) loadOrders().catch(() => {}); }, REFRESH_MS);
})();
