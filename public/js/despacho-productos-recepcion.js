import { apiRequest } from "./api-client.js";
import { RetailScaleController } from "./despacho-minorista-balanza.js?v=20261207-2";
import { productDispatchStation } from "./despacho-productos-despacho-utils.js?v=20261207-3";
import { printProductReceptionSticker } from "./product-dispatch-reception-printer.js?v=20261212-1";

const root = document.querySelector("#productReception");
const apiBase = root?.dataset.apiBase || "/despacho-productos";
const station = productDispatchStation(1);
const elements = {
  branch: document.querySelector("#prBranchName"),
  clock: document.querySelector("#prClock"),
  scaleStatus: document.querySelector("#prScaleStatus"),
  connectBle: document.querySelector("#prConnectBle"),
  connectSerial: document.querySelector("#prConnectSerial"),
  disconnectScale: document.querySelector("#prDisconnectScale"),
  product: document.querySelector("#prProduct"),
  productHelp: document.querySelector("#prProductHelp"),
  modeScale: document.querySelector("#prModeScale"),
  modeManual: document.querySelector("#prModeManual"),
  scalePanel: document.querySelector("#prScalePanel"),
  manualPanel: document.querySelector("#prManualPanel"),
  weightOrigin: document.querySelector("#prWeightOrigin"),
  readingState: document.querySelector("#prReadingState"),
  scaleWeight: document.querySelector("#prScaleWeight"),
  deviceName: document.querySelector("#prDeviceName"),
  manualWeight: document.querySelector("#prManualWeight"),
  save: document.querySelector("#prSaveReceipt"),
  saveLabel: document.querySelector("#prSaveLabel"),
  message: document.querySelector("#prMessage"),
  retryPrint: document.querySelector("#prRetryPrint"),
  history: document.querySelector("#prHistoryList"),
  refreshHistory: document.querySelector("#prRefreshHistory")
};

const state = {
  branch: null,
  products: [],
  tickets: [],
  scale: null,
  mode: "scale",
  loading: true,
  saving: false,
  pendingSubmission: null,
  pendingPrintTicket: null,
  lastTicket: null,
  needsZeroAfterReceipt: false
};

function escapeHtml(value) {
  return String(value ?? "")
    .replaceAll("&", "&amp;")
    .replaceAll("<", "&lt;")
    .replaceAll(">", "&gt;")
    .replaceAll('"', "&quot;")
    .replaceAll("'", "&#039;");
}

function formatWeight(value) {
  const number = Number(value);
  if (!Number.isFinite(number)) return "—";
  return new Intl.NumberFormat("es-CO", {
    minimumFractionDigits: 0,
    maximumFractionDigits: 3,
    useGrouping: false
  }).format(number);
}

function parseWeight(value) {
  const normalized = String(value ?? "").trim().replace(",", ".");
  if (!/^\d+(?:\.\d{1,3})?$/.test(normalized)) return NaN;
  const weight = Number(normalized);
  return Number.isFinite(weight) && weight > 0 && weight <= 999999999.999
    ? Math.round((weight + Number.EPSILON) * 1000) / 1000
    : NaN;
}

function formatDate(value) {
  const date = new Date(value);
  if (!Number.isFinite(date.getTime())) return "Fecha no disponible";
  return new Intl.DateTimeFormat("es-CO", { dateStyle: "short", timeStyle: "short" }).format(date);
}

function setMessage(message, tone = "") {
  elements.message.textContent = String(message || "");
  elements.message.className = `pr-message${tone ? ` is-${tone}` : ""}`;
}

function createReferenceId() {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (character) => {
    const random = Math.floor(Math.random() * 16);
    const value = character === "x" ? random : (random & 0x3) | 0x8;
    return value.toString(16);
  });
}

function currentScaleReading() {
  return state.scale?.getState?.() || {};
}

function currentManualWeight() {
  return parseWeight(elements.manualWeight.value);
}

function selectedProductId() {
  return Number(elements.product.value) || null;
}

function updateScaleZeroGate(reading) {
  if (!state.needsZeroAfterReceipt || !reading.isFresh || !Number.isFinite(reading.currentWeightKg)) return;
  if (reading.currentWeightKg <= 0.005) {
    state.needsZeroAfterReceipt = false;
    setMessage("La balanza confirmó cero. Ya puedes colocar el siguiente producto.", "success");
  }
}

function renderScale() {
  const reading = currentScaleReading();
  updateScaleZeroGate(reading);
  const status = reading.status || "offline";
  elements.scaleStatus.className = `pr-status-chip is-${status}`;
  const modeLabel = reading.connectionMode === "serial" ? "Serial" : "Bluetooth";
  const statusText = status === "connected"
    ? `${modeLabel} conectada`
    : status === "connecting"
      ? "Conectando balanza…"
      : status === "error"
        ? "Error de balanza"
        : "Balanza sin conectar";
  elements.scaleStatus.querySelector("span").textContent = statusText;
  elements.weightOrigin.textContent = reading.connectionMode === "serial"
    ? "Peso en vivo · Puerto serial"
    : "Peso en vivo · Bluetooth";
  elements.readingState.textContent = state.needsZeroAfterReceipt
    ? "Retira el producto y espera cero"
    : reading.isCaptureReady
      ? "Peso estable"
      : reading.isConnecting
        ? "Conectando…"
        : reading.isConnected && reading.inputStatus === "unstable"
          ? "Estabilizando…"
          : reading.isConnected
            ? "Esperando peso estable"
            : "Esperando balanza";
  elements.scaleWeight.innerHTML = `${reading.isFresh ? formatWeight(reading.currentWeightKg) : "—"}<small>kg</small>`;
  elements.deviceName.textContent = state.needsZeroAfterReceipt
    ? "Retira el producto recibido y coloca la balanza en cero para habilitar otra pesada."
    : reading.deviceName || reading.statusMessage || "Conecta la balanza para recibir una lectura estable.";
  elements.connectBle.disabled = reading.isConnecting || !reading.capabilities?.bluetooth || Boolean(state.pendingSubmission);
  elements.connectSerial.disabled = reading.isConnecting || !reading.capabilities?.serial || Boolean(state.pendingSubmission);
  elements.disconnectScale.hidden = !reading.isConnected;
  elements.disconnectScale.disabled = reading.isConnecting || Boolean(state.pendingSubmission);
}

function renderHistory() {
  if (!state.tickets.length) {
    elements.history.innerHTML = '<div class="pr-empty-state">Todavía no hay recepciones guardadas en esta sucursal.</div>';
    return;
  }

  elements.history.innerHTML = state.tickets.map((ticket) => `
    <article class="pr-history-item">
      <div class="pr-history-copy">
        <strong title="${escapeHtml(ticket.product_name)}">${escapeHtml(ticket.product_name)}</strong>
        <span>${escapeHtml(ticket.code || "Recepción")}</span>
        <small>${escapeHtml(formatDate(ticket.received_at))}</small>
      </div>
      <strong class="pr-history-weight">${escapeHtml(formatWeight(ticket.weight_kg))}<small>kg</small></strong>
      <button class="pr-reprint-button" type="button" data-pr-reprint="${Number(ticket.id)}">Imprimir etiqueta</button>
    </article>
  `).join("");
}

function render() {
  renderScale();
  const locked = state.saving || Boolean(state.pendingSubmission);
  elements.product.disabled = state.loading || state.products.length === 0 || locked;
  elements.modeScale.disabled = locked;
  elements.modeManual.disabled = locked;
  elements.modeScale.setAttribute("aria-pressed", String(state.mode === "scale"));
  elements.modeManual.setAttribute("aria-pressed", String(state.mode === "manual"));
  elements.scalePanel.hidden = state.mode !== "scale";
  elements.manualPanel.hidden = state.mode !== "manual";
  elements.manualWeight.disabled = locked;

  const hasProduct = Boolean(selectedProductId());
  const manualWeight = currentManualWeight();
  const reading = currentScaleReading();
  const readyWeight = state.mode === "manual"
    ? Number.isFinite(manualWeight)
    : Boolean(reading.isCaptureReady && !state.needsZeroAfterReceipt);
  const canSave = state.pendingSubmission
    ? !state.saving
    : hasProduct && readyWeight && !state.loading && !state.saving;
  elements.save.disabled = !canSave;
  elements.saveLabel.textContent = state.pendingSubmission
    ? "Reintentar guardado"
    : "Registrar recepción e imprimir etiqueta";
  elements.retryPrint.hidden = !state.pendingPrintTicket;
  renderHistory();
}

function renderProducts() {
  if (!state.products.length) {
    elements.product.innerHTML = '<option value="">No hay productos activos</option>';
    elements.productHelp.textContent = "Activa o crea productos en Administrar productos.";
    return;
  }
  elements.product.innerHTML = '<option value="">Selecciona un producto</option>' + state.products.map((product) => `
    <option value="${Number(product.id)}">${escapeHtml(product.name)}</option>
  `).join("");
}

async function loadHistory() {
  const response = await apiRequest(`${apiBase}/recepciones`);
  state.tickets = response?.data?.tickets || [];
  renderHistory();
}

function createScaleController(scaleConfiguration = {}) {
  const controller = new RetailScaleController({
    storageKey: "sistema-pollos-product-reception-scale-pending",
    onReading: render,
    onStatus: render,
    onRaw: ({ raw }) => {
      if (raw) elements.deviceName.title = `Trama: ${raw}`;
    }
  });
  const storageKey = station.scaleKey(state.branch?.id || "default");
  controller.setStorageKey(storageKey, { reload: true, persistCurrent: false });
  if (!controller.getState().autoConnectMode && scaleConfiguration.configuration) {
    controller.configureSerial(scaleConfiguration.configuration);
  }
  state.scale = controller;
  return controller;
}

async function load() {
  try {
    const [catalogResponse, historyResponse] = await Promise.all([
      apiRequest(`${apiBase}/catalogo`),
      apiRequest(`${apiBase}/recepciones`)
    ]);
    const catalog = catalogResponse?.data || {};
    state.branch = catalog.branch || null;
    state.products = (catalog.products || []).filter((product) => product?.id && product?.name);
    state.tickets = historyResponse?.data?.tickets || [];
    elements.branch.textContent = state.branch?.name || "Sucursal actual";
    renderProducts();
    const controller = createScaleController(catalog.scales?.[0] || catalog.scale || {});
    state.loading = false;
    render();
    setMessage(state.products.length
      ? "Selecciona el producto y usa la balanza o ingresa el peso manualmente."
      : "No hay productos activos para recibir. Revisa el catálogo de productos.", state.products.length ? "" : "error");
    void controller.restoreAuthorizedConnection().catch(() => {});
  } catch (error) {
    state.loading = false;
    elements.product.innerHTML = '<option value="">No se pudo cargar el catálogo</option>';
    elements.history.innerHTML = `<div class="pr-empty-state pr-history-error">${escapeHtml(error.message || "No se pudo cargar la recepción.")}</div>`;
    setMessage(error.message || "No se pudo cargar el catálogo de productos.", "error");
    render();
  }
}

function capturePayload() {
  const productId = selectedProductId();
  if (!productId) throw new Error("Selecciona el producto que vas a recibir.");

  if (state.mode === "manual") {
    const weight = currentManualWeight();
    if (!Number.isFinite(weight)) throw new Error("Ingresa un peso válido en kilogramos.");
    return {
      reference_id: createReferenceId(),
      product_id: productId,
      weight_kg: weight.toFixed(3),
      weight_source: "MANUAL"
    };
  }

  const reading = currentScaleReading();
  if (!reading.isCaptureReady) throw new Error("Espera una lectura estable de la balanza o cambia a peso manual.");
  if (state.needsZeroAfterReceipt) throw new Error("Retira el producto anterior y espera a que la balanza marque cero.");
  if (!reading.readingAt) throw new Error("La lectura no tiene una fecha válida. Espera a que la balanza vuelva a leer el peso.");
  return {
    reference_id: createReferenceId(),
    product_id: productId,
    weight_kg: Number(reading.currentWeightKg).toFixed(3),
    weight_source: "BALANZA_DESPACHO_PRODUCTOS",
    scale_reading: {
      raw_frame: reading.readingRaw || reading.lastRaw || null,
      connection_mode: reading.connectionMode,
      device_name: reading.deviceName || null,
      captured_at: reading.readingAt
    }
  };
}

function registerTicket(ticket) {
  state.lastTicket = ticket;
  state.tickets = [ticket, ...state.tickets.filter((item) => Number(item.id) !== Number(ticket.id))].slice(0, 20);
  renderHistory();
}

function printTicket(ticket) {
  state.pendingPrintTicket = ticket;
  render();
  try {
    printProductReceptionSticker(ticket, {
      onSuccess: () => {
        state.pendingPrintTicket = null;
        render();
        setMessage(`Recepción ${ticket.code} guardada y etiqueta enviada a imprimir.`, "success");
      },
      onError: (error) => {
        state.pendingPrintTicket = ticket;
        render();
        setMessage(`El ticket ${ticket.code} quedó guardado. ${error.message || "No se pudo abrir la impresión."}`, "error");
      }
    });
  } catch (error) {
    state.pendingPrintTicket = ticket;
    render();
    setMessage(`El ticket quedó guardado. ${error.message || "No se pudo preparar la etiqueta."}`, "error");
  }
}

async function saveReceipt() {
  if (state.saving) return;
  if (!state.pendingSubmission) {
    try {
      state.pendingSubmission = capturePayload();
    } catch (error) {
      setMessage(error.message, "error");
      return;
    }
  }

  const submitted = state.pendingSubmission;
  state.saving = true;
  setMessage("Guardando el ticket de recepción…");
  render();
  try {
    const response = await apiRequest(`${apiBase}/recepciones`, {
      method: "POST",
      body: JSON.stringify(submitted)
    });
    const ticket = response?.data?.ticket;
    if (!ticket?.id || !ticket?.qr_payload) throw new Error("La respuesta no contiene un ticket de recepción imprimible.");

    state.pendingSubmission = null;
    if (submitted.weight_source === "BALANZA_DESPACHO_PRODUCTOS") state.needsZeroAfterReceipt = true;
    if (state.mode === "manual") elements.manualWeight.value = "";
    registerTicket(ticket);
    setMessage(`Ticket ${ticket.code} guardado. Preparando su etiqueta…`, "success");
    render();
    printTicket(ticket);
  } catch (error) {
    if (error.status === 422) state.pendingSubmission = null;
    setMessage(error.message || "No se pudo guardar la recepción.", "error");
  } finally {
    state.saving = false;
    render();
  }
}

async function connectScale(mode) {
  if (!state.scale) return;
  setMessage(mode === "ble" ? "Selecciona tu balanza Bluetooth…" : "Selecciona el puerto de la balanza…");
  try {
    if (mode === "ble") await state.scale.connectBle();
    else await state.scale.connectSerial();
    render();
    setMessage("Balanza conectada. Esperando una lectura estable.", "success");
  } catch (error) {
    render();
    setMessage(error.message || "No se pudo conectar la balanza.", "error");
  }
}

elements.modeScale.addEventListener("click", () => {
  if (state.pendingSubmission) return;
  state.mode = "scale";
  render();
});

elements.modeManual.addEventListener("click", () => {
  if (state.pendingSubmission) return;
  state.mode = "manual";
  render();
});

elements.manualWeight.addEventListener("input", () => {
  if (!state.pendingSubmission) render();
});

elements.product.addEventListener("change", () => {
  if (!state.pendingSubmission) render();
});

elements.connectBle.addEventListener("click", () => void connectScale("ble"));
elements.connectSerial.addEventListener("click", () => void connectScale("serial"));
elements.disconnectScale.addEventListener("click", async () => {
  try {
    await state.scale?.disconnect();
    setMessage("Balanza desconectada.");
  } catch (error) {
    setMessage(error.message || "No se pudo desconectar la balanza.", "error");
  }
  render();
});
elements.save.addEventListener("click", () => void saveReceipt());
elements.retryPrint.addEventListener("click", () => {
  if (state.pendingPrintTicket) printTicket(state.pendingPrintTicket);
});
elements.refreshHistory.addEventListener("click", async () => {
  elements.refreshHistory.disabled = true;
  try {
    await loadHistory();
    setMessage("Recepciones recientes actualizadas.", "success");
  } catch (error) {
    setMessage(error.message || "No se pudieron actualizar los tickets.", "error");
  } finally {
    elements.refreshHistory.disabled = false;
  }
});
elements.history.addEventListener("click", (event) => {
  const button = event.target.closest("[data-pr-reprint]");
  if (!button) return;
  const ticket = state.tickets.find((item) => Number(item.id) === Number(button.dataset.prReprint));
  if (ticket) printTicket(ticket);
});

const updateClock = () => {
  elements.clock.textContent = new Intl.DateTimeFormat("es-CO", {
    hour: "2-digit",
    minute: "2-digit",
    hour12: true
  }).format(new Date());
};

updateClock();
window.setInterval(updateClock, 15000);
window.addEventListener("beforeunload", () => state.scale?.destroy?.(), { once: true });
void load();
