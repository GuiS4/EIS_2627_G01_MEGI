// =====================================
// COURIERFLOW - VEHICLES MANAGEMENT (PHP REST API + MySQL)
// =====================================

(() => {
    "use strict";

    const api = window.CFApi;
    const vehicleForm = document.getElementById("vehicleForm");
    const vehiclesList = document.getElementById("vehiclesList");
    const vehicleMessage = document.getElementById("vehicleMessage");
    const vehicleTypeSelect = document.getElementById("vehicleType");
    const maxWeightInput = document.getElementById("maxWeight");
    const maxVolumeInput = document.getElementById("maxVolume");

    let currentUser = null;
    let vehicleTypes = [];
    let vehicles = [];

    // =====================================
    // DATE & MESSAGE HELPERS
    // =====================================

    function todayISO() {
        const now = new Date();
        const year = now.getFullYear();
        const month = String(now.getMonth() + 1).padStart(2, "0");
        const day = String(now.getDate()).padStart(2, "0");
        return `${year}-${month}-${day}`;
    }

    function isExpired(dateString) {
        return !dateString || dateString < todayISO();
    }

    function formatDateDDMMYYYY(value) {
        if (!value) return "—";
        const str = String(value).trim();
        const isoMatch = /^(\d{4})-(\d{2})-(\d{2})/.exec(str);
        if (isoMatch) {
            return `${isoMatch[3]}/${isoMatch[2]}/${isoMatch[1]}`;
        }
        return api.date(value);
    }

    function showVehicleMessage(message, type) {
        if (!vehicleMessage) return;
        vehicleMessage.textContent = message;
        vehicleMessage.className = "vehicle-message " + type;
    }

    function canManageVehicle(vehicle) {
        if (!currentUser) return false;
        if (currentUser.role === "staff" || currentUser.role === "admin") return true;
        return Number(vehicle.courier_id) === Number(currentUser.id);
    }

    // =====================================
    // VEHICLE TYPE CAPACITY AUTO-FILL
    // =====================================

    function syncTypeCapacity() {
        if (!vehicleTypeSelect || !maxWeightInput || !maxVolumeInput) return;
        const selected = vehicleTypes.find(t => t.name === vehicleTypeSelect.value);
        if (!selected) return;
        maxWeightInput.value = String(selected.max_weight_kg);
        maxVolumeInput.value = String(selected.max_volume_m3);
    }

    if (vehicleTypeSelect) {
        vehicleTypeSelect.addEventListener("change", syncTypeCapacity);
    }

    // =====================================
    // DATA LOADING
    // =====================================

    async function loadIdentity() {
        try {
            currentUser = await api.get("/me");
            const label = document.getElementById("courierWorkspaceLabel");
            const avatar = document.getElementById("courierAvatar");
            const roleLabel = currentUser.role.charAt(0).toUpperCase() + currentUser.role.slice(1);
            if (label) label.textContent = `${roleLabel} · ${currentUser.name}`;
            if (avatar) avatar.textContent = api.initials(currentUser.name) || "CR";

            if (!["courier", "staff", "admin"].includes(currentUser.role)) {
                showVehicleMessage("Only Courier, Staff, or Admin accounts can manage vehicles.", "error");
                return false;
            }
            return true;
        } catch (err) {
            if (err.status === 401 || err.status === 403) {
                window.location.href = "login.html";
                return false;
            }
            showVehicleMessage(err.message || "Unable to verify session.", "error");
            return false;
        }
    }

    async function loadVehicleTypes() {
        try {
            vehicleTypes = await api.get("/vehicle-types");
            if (vehicleTypeSelect && vehicleTypes.length > 0) {
                const currentValue = vehicleTypeSelect.value;
                vehicleTypeSelect.replaceChildren();
                const placeholder = document.createElement("option");
                placeholder.value = "";
                placeholder.textContent = "Select vehicle type";
                vehicleTypeSelect.appendChild(placeholder);
                vehicleTypes.forEach(t => {
                    const opt = document.createElement("option");
                    opt.value = t.name;
                    opt.textContent = `${t.name} (max ${t.max_weight_kg} kg · ${t.max_volume_m3} m³)`;
                    vehicleTypeSelect.appendChild(opt);
                });
                if (currentValue) vehicleTypeSelect.value = currentValue;
            }
        } catch (_) {
            // Keep static dropdown options if type list fails
        }
    }

    async function loadVehicles() {
        try {
            vehicles = await api.get("/vehicles");
            renderVehicles();
        } catch (err) {
            showVehicleMessage(err.message || "Unable to load vehicles from server.", "error");
        }
    }

    async function syncCourierSidebarCounts() {
        const availEl = document.getElementById("availableCount");
        const activeEl = document.getElementById("activeCount");
        if ((!availEl && !activeEl) || !currentUser || currentUser.role !== "courier") return;

        try {
            const [proposals, orders] = await Promise.all([
                api.get("/courier/proposals").catch(() => []),
                api.get("/courier/orders").catch(() => [])
            ]);
            const availCount = Array.isArray(proposals) ? proposals.length : 0;
            const activeCount = Array.isArray(orders)
                ? orders.filter(o => o && (o.status === "Initiated" || o.status === "In Progress" || o.status === "RTO Hold")).length
                : 0;
            if (availEl) availEl.textContent = String(availCount);
            if (activeEl) activeEl.textContent = String(activeCount);
        } catch (_) {
            // Non-critical sidebar counter update
        }
    }

    // =====================================
    // VEHICLE REGISTRATION (POST /api/vehicles)
    // =====================================

    if (vehicleForm) {
        vehicleForm.addEventListener("submit", async function(event) {
            event.preventDefault();

            const type = vehicleTypeSelect.value;
            const model = document.getElementById("vehicleModel").value.trim();
            const plate = document.getElementById("licensePlate").value.trim().toUpperCase();
            const weightRaw = maxWeightInput.value;
            const volumeRaw = maxVolumeInput.value;
            const weight = Number(weightRaw);
            const volume = Number(volumeRaw);
            const insuranceExpiry = document.getElementById("insuranceExpiry").value;
            const inspectionExpiry = document.getElementById("inspectionExpiry").value;
            const insuranceFile = document.getElementById("insuranceDoc").files[0];
            const inspectionFile = document.getElementById("inspectionDoc").files[0];

            if (!type || !model || !plate) {
                showVehicleMessage("Please complete all vehicle information.", "error");
                return;
            }
            if (weightRaw === "" || volumeRaw === "" || !Number.isFinite(weight) || !Number.isFinite(volume) || weight <= 0 || volume <= 0) {
                showVehicleMessage("Weight and volume must be positive numbers.", "error");
                return;
            }
            if (!insuranceExpiry || !inspectionExpiry) {
                showVehicleMessage("Please enter both document expiry dates.", "error");
                return;
            }
            if (!insuranceFile || !inspectionFile) {
                showVehicleMessage("Please select both certificates.", "error");
                return;
            }

            const allowedExtensions = /\.(pdf|png|jpe?g)$/i;
            if (!allowedExtensions.test(insuranceFile.name) || !allowedExtensions.test(inspectionFile.name)) {
                showVehicleMessage("Certificates must be PDF, JPG or PNG files.", "error");
                return;
            }

            const submitBtn = vehicleForm.querySelector('button[type="submit"]');
            if (submitBtn) submitBtn.disabled = true;

            try {
                await api.post("/vehicles", {
                    vehicle_type: type,
                    model: model,
                    license_plate: plate,
                    insurance_expiry_date: insuranceExpiry,
                    inspection_expiry_date: inspectionExpiry,
                    insurance_document_name: insuranceFile.name,
                    inspection_document_name: inspectionFile.name
                });

                vehicleForm.reset();
                showVehicleMessage("Vehicle registered on server. Pending staff approval.", "success");
                await loadVehicles();
            } catch (err) {
                showVehicleMessage(err.message || "Unable to register vehicle.", "error");
            } finally {
                if (submitBtn) submitBtn.disabled = false;
            }
        });
    }

    // =====================================
    // VEHICLE LIST (ACCORDION)
    // =====================================

    function renderVehicles() {
        if (!vehiclesList) return;
        vehiclesList.replaceChildren();

        if (!vehicles.length) {
            const empty = document.createElement("p");
            empty.className = "empty-state";
            empty.textContent = "No vehicles registered yet.";
            vehiclesList.appendChild(empty);
            return;
        }

        vehicles.forEach(function(vehicle) {
            const details = document.createElement("details");
            details.className = "vehicle-accordion-item";
            details.name = "vehicle-accordion";

            details.addEventListener("toggle", function() {
                if (this.open) {
                    vehiclesList.querySelectorAll("details.vehicle-accordion-item").forEach(function(other) {
                        if (other !== details && other.open) other.open = false;
                    });
                }
            });

            const summary = document.createElement("summary");
            summary.className = "vehicle-accordion-summary";

            const summaryLeft = document.createElement("div");
            summaryLeft.className = "vehicle-summary-left";

            const chevron = document.createElement("span");
            chevron.className = "vehicle-chevron";
            chevron.setAttribute("aria-hidden", "true");
            chevron.textContent = "▸";

            const summaryText = document.createElement("div");
            summaryText.className = "vehicle-summary-text";

            const titleRow = document.createElement("div");
            titleRow.className = "vehicle-title-row";

            const title = document.createElement("h3");
            title.className = "vehicle-summary-title";
            title.textContent = vehicle.model;

            const plate = document.createElement("span");
            plate.className = "vehicle-summary-plate";
            plate.textContent = vehicle.license_plate;

            const typeBadge = document.createElement("span");
            typeBadge.className = "vehicle-summary-type";
            typeBadge.textContent = vehicle.vehicle_type;

            titleRow.append(title, plate, typeBadge);

            const sub = document.createElement("p");
            sub.className = "vehicle-summary-sub";

            const submitterLabel = document.createElement("span");
            submitterLabel.textContent = "Submitted by ";
            const submitterName = document.createElement("strong");
            submitterName.textContent = vehicle.submitted_by_courier_name || "Courier";

            const dot = document.createElement("span");
            dot.textContent = " · ";

            const capacitySpan = document.createElement("span");
            capacitySpan.textContent = `${vehicle.max_weight_kg} kg · ${vehicle.max_volume_m3} m³`;

            sub.append(submitterLabel, submitterName, dot, capacitySpan);

            summaryText.append(titleRow, sub);
            summaryLeft.append(chevron, summaryText);

            const summaryRight = document.createElement("div");
            summaryRight.className = "vehicle-summary-right";

            const status = document.createElement("span");
            status.className = "vehicle-status " + (vehicle.approval_status || "pending").toLowerCase();
            status.textContent = vehicle.approval_status;

            summaryRight.appendChild(status);
            summary.append(summaryLeft, summaryRight);

            const body = document.createElement("div");
            body.className = "vehicle-accordion-body";

            const infoGrid = document.createElement("div");
            infoGrid.className = "vehicle-info";

            const fields = [
                ["Submitted By", vehicle.submitted_by_courier_name || "Courier"],
                ["Vehicle Type", vehicle.vehicle_type],
                ["License Plate", vehicle.license_plate],
                ["Max Weight", `${vehicle.max_weight_kg} kg`],
                ["Max Volume", `${vehicle.max_volume_m3} m³`],
                ["Insurance Expiry", formatDateDDMMYYYY(vehicle.insurance_expiry_date)],
                ["Inspection Expiry", formatDateDDMMYYYY(vehicle.inspection_expiry_date)],
                ["Insurance File", vehicle.insurance_document_name],
                ["Inspection File", vehicle.inspection_document_name]
            ];

            if (vehicle.approved_by_name) {
                fields.push(["Reviewed By", vehicle.approved_by_name]);
            }

            fields.forEach(function(field) {
                const wrapper = document.createElement("div");
                const label = document.createElement("span");
                label.textContent = field[0];
                const value = document.createElement("strong");
                value.textContent = field[1];
                wrapper.append(label, value);
                infoGrid.appendChild(wrapper);
            });

            const expired = isExpired(vehicle.insurance_expiry_date) || isExpired(vehicle.inspection_expiry_date);
            const warning = document.createElement("p");
            warning.className = expired ? "document-warning" : "document-valid";
            warning.textContent = expired
                ? "Document expired: vehicle unavailable for allocation."
                : "Documents are within their validity dates.";

            const canDelete = canManageVehicle(vehicle);
            const actionsRow = document.createElement("div");
            actionsRow.className = "vehicle-accordion-actions";

            const deleteButton = document.createElement("button");
            deleteButton.type = "button";
            deleteButton.className = "vehicle-delete";
            deleteButton.textContent = "Delete Vehicle";
            deleteButton.disabled = !canDelete;
            if (!canDelete) {
                deleteButton.title = "Only the courier who submitted this vehicle (or Staff/Admin) can delete it.";
            }

            deleteButton.addEventListener("click", async function(event) {
                event.stopPropagation();
                if (!canManageVehicle(vehicle)) return;
                if (!confirm(`Delete vehicle ${vehicle.model} (${vehicle.license_plate})?`)) return;

                deleteButton.disabled = true;
                try {
                    await api.del(`/vehicles/${vehicle.id}`);
                    showVehicleMessage(`Vehicle ${vehicle.license_plate} deleted.`, "success");
                    await loadVehicles();
                } catch (err) {
                    deleteButton.disabled = false;
                    showVehicleMessage(err.message || "Unable to delete vehicle.", "error");
                }
            });

            actionsRow.appendChild(deleteButton);
            body.append(infoGrid, warning, actionsRow);
            details.append(summary, body);
            vehiclesList.appendChild(details);
        });
    }

    // Repurpose the legacy "Reset demo data" button to refresh live server data
    const resetDemoBtn = document.getElementById("resetDemo");
    if (resetDemoBtn) {
        resetDemoBtn.textContent = "Refresh from server";
        resetDemoBtn.addEventListener("click", async function() {
            await Promise.all([loadVehicleTypes(), loadVehicles(), syncCourierSidebarCounts()]);
            showVehicleMessage("Fleet list refreshed from the CourierFlow server.", "success");
        });
    }

    // =====================================
    // INITIALIZATION
    // =====================================

    (async function init() {
        const ok = await loadIdentity();
        if (!ok) return;
        await Promise.all([loadVehicleTypes(), loadVehicles(), syncCourierSidebarCounts()]);
    })();
})();
