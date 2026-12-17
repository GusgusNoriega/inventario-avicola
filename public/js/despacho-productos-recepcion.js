import { apiRequest } from "./api-client.js";
import { bindProductDispatchNumericKeypad } from "./despacho-productos-keyboards.js";
import { bindReceptionPager } from "./product-dispatch-reception-pager.js";
import { bindReceptionDeletion, receptionDeleteAction } from "./product-reception-delete.js";
import { normalizeRetailSerialOptions } from "./despacho-minorista-balanza.js?v=20261217-1";
import { receptionScaleFormat, receptionScalePreferences } from "./product-reception-scale.js?v=20261217-2";
import {
  normalizeQuickProductIds,
  productInitial
} from "./despacho-productos-despacho-utils.js?v=20261207-3";
import {
  previewProductReceptionSticker,
  printProductReceptionSticker,
  receptionStickerSettings
} from "./product-dispatch-reception-printer.js?v=20261215-1";

const root = document.querySelector("#productReception");
const apiBase = root?.dataset.apiBase || "/despacho-productos";
const elements = {
  branch: document.querySelector("#prBranchName"),
  clock: document.querySelector("#prClock"),
  scaleStatus: document.querySelector("#prScaleStatus"),
  scaleModes: document.querySelectorAll("#prScaleMode [data-pr-scale-mode]"),
  scaleTitle: document.querySelector("#prScaleTitle"),
  connectBle: document.querySelector("#prConnectBle"),
  connectSerial: document.querySelector("#prConnectSerial"),
  disconnectScale: document.querySelector("#prDisconnectScale"),
  scaleSettings: document.querySelector("#prScaleSettings"),
  scaleDialog: document.querySelector("#prScaleDialog"),
  scaleForm: document.querySelector("#prScaleForm"),
  scaleConnection: document.querySelector("#prScaleConnection"),
  scalePreview: document.querySelector("#prScalePreview"),
  scaleRaw: document.querySelector("#prScaleRaw"),
  scaleHelp: document.querySelector("#prScaleHelp"),
  scaleError: document.querySelector("#prScaleError"),
  scaleWidth: document.querySelector("#prScaleWidth"),
  forgetScale: document.querySelector("#prForgetScale"),
  quickProducts: document.querySelector("#prQuickProducts"),
  configureProducts: document.querySelector("#prConfigureProducts"),
  chooseAllProducts: document.querySelector("#prChooseAllProducts"),
  selectedProduct: document.querySelector("#prSelectedProduct"),
  productDialog: document.querySelector("#prProductDialog"),
  productSearch: document.querySelector("#prProductSearch"),
  productGrid: document.querySelector("#prProductGrid"),
  quickSettingsDialog: document.querySelector("#prQuickSettingsDialog"),
  quickSelection: document.querySelector("#prQuickSelection"),
  quickSearch: document.querySelector("#prQuickSearch"),
  quickResults: document.querySelector("#prQuickResults"),
  quickStatus: document.querySelector("#prQuickStatus"),
  saveQuickProducts: document.querySelector("#prSaveQuickProducts"),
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
  configureSticker: document.querySelector("#prConfigureSticker"),
  stickerDialog: document.querySelector("#prStickerDialog"),
  stickerForm: document.querySelector("#prStickerForm"),
  stickerName: document.querySelector("#prStickerName"),
  logoHeight: document.querySelector("#prLogoHeight"),
  barcodeHeight: document.querySelector("#prBarcodeHeight"),
  stickerPreview: document.querySelector("#prStickerPreview"),
  stickerStatus: document.querySelector("#prStickerStatus"),
  resetSticker: document.querySelector("#prResetSticker"),
  message: document.querySelector("#prMessage"),
  retryPrint: document.querySelector("#prRetryPrint"),
  history: document.querySelector("#prHistoryList"),
  barcodeLookupForm: document.querySelector("#prBarcodeLookupForm"),
  barcodeLookupInput: document.querySelector("#prBarcodeLookupInput"),
  enterBarcode: document.querySelector("#prEnterBarcode"),
  barcodeDigits: document.querySelector("#prBarcodeDigits"),
  barcodeLookupButton: document.querySelector("#prBarcodeLookupButton"),
  barcodeLookupStatus: document.querySelector("#prBarcodeLookupStatus"),
  barcodeLookupResult: document.querySelector("#prBarcodeLookupResult"),
  refreshHistory: document.querySelector("#prRefreshHistory")
};

const state = {
  branch: null,
  catalog: {},
  products: [],
  quickProductIds: [],
  quickProductSelection: [],
  selectedProductId: null,
  quickProductSaving: false,
  tickets: [],
  lookupTicket: null,
  lookingUpBarcode: false,
  barcodeLookupTimer: null,
  scale: null,
  scalePreferences: null,
  scalePaused: false,
  scaleBusy: false,
  pageHidden: false,
  mode: "scale",
  loading: true,
  saving: false,
  reprinting: false,
  pendingSubmission: null,
  pendingPrintTicket: null,
  lastTicket: null,
  needsZeroAfterReceipt: false
};

const numericKeypad = bindProductDispatchNumericKeypad({
  inputs: [{
    input: elements.manualWeight,
    valueName: "peso",
    valueArticle: "un"
  }, {
    input: elements.barcodeDigits,
    onCommit: (digits) => {
      elements.barcodeLookupInput.value = digits;
      void lookupTicketByBarcode();
    }
  }]
});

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
  return Number(state.selectedProductId) || null;
}

function updateScaleZeroGate(reading) {
  if (!state.needsZeroAfterReceipt || !reading.isFresh || !Number.isFinite(reading.currentWeightKg)) return;
  if (reading.currentWeightKg === 0) {
    state.needsZeroAfterReceipt = false;
    setMessage("La balanza confirmó cero. Ya puedes colocar el siguiente producto.", "success");
  }
}

function scaleHint(reading, showStorageWarning = true) {
  const { capabilities, isConnected, inputStatus } = reading;
  if (!capabilities) return "";
  if (!capabilities.secureContext) return "Abre la aplicación en HTTPS o localhost para conectar la balanza.";
  const ble = state.scalePreferences.mode === "ble";
  if (ble && !capabilities.bluetooth) return "Este navegador no ofrece BLE. Usa un navegador con Web Bluetooth.";
  if (!ble && !capabilities.serial) return "Este navegador no ofrece puertos seriales. Usa Chrome o Edge con Web Serial.";
  if (!isConnected) {
    if (reading.autoConnectMode === "ble" && !capabilities.bluetoothRestore && reading.status === "offline" && !state.scalePaused) {
      return "Pulsa «Conectar BLE» para volver a seleccionar la balanza guardada.";
    }
    if (!reading.autoConnectMode && reading.status === "offline") {
      return ble
        ? "Usa BLE para balanzas con Bluetooth de bajo consumo."
        : "Usa Serial para Bluetooth clásico emparejado, puerto COM o USB.";
    }
    return reading.statusMessage;
  }
  if (inputStatus === "invalid") return "No se reconoce el peso. Revisa el mensaje y el formato en Ajustes.";
  if (inputStatus === "stale") return "Sin lecturas recientes. Verifica el envío de peso y los ajustes de la balanza.";
  if (state.needsZeroAfterReceipt) return "Retira el producto y espera a que la balanza confirme cero.";
  if (showStorageWarning && !state.scalePreferences.persistent) return "El navegador bloqueó el almacenamiento. La conexión solo se conservará en esta vista.";
  if (reading.connectionMode === "ble" && !capabilities.bluetoothRestore) {
    return "Este navegador puede pedirte seleccionar otra vez la balanza al volver.";
  }
  return [reading.deviceName, reading.profileLabel].filter(Boolean).join(" · ");
}

function renderScaleMonitor(reading, label) {
  if (!elements.scaleDialog.open) return;
  elements.scaleConnection.textContent = label;
  elements.scalePreview.textContent = `${reading.isFresh ? formatWeight(reading.currentWeightKg) : "—"} kg`;
  elements.scaleRaw.textContent = reading.lastRaw || "Sin datos";
  const memory = state.scalePreferences?.persistent
    ? "Este navegador recuerda la balanza y los ajustes de cada conexión por sucursal."
    : "El navegador bloqueó el almacenamiento de esta preferencia.";
  elements.scaleHelp.textContent = [scaleHint(reading, false).replace(/([^.!?])$/, "$1."), memory].filter(Boolean).join(" ");
  elements.forgetScale.hidden = !reading.autoConnectMode;
  elements.scaleForm.querySelector("fieldset").disabled = Boolean(reading.isConnecting || state.scaleBusy);
}

function canSelectScaleMode(reading) {
  return Boolean(state.scale && !state.saving && !state.pendingSubmission && (!state.scaleBusy || reading.isConnecting));
}

function renderScale() {
  const reading = currentScaleReading();
  updateScaleZeroGate(reading);
  const status = reading.status || "offline";
  elements.scaleStatus.className = `pr-status-chip is-${status}`;
  const mode = state.scalePreferences?.mode;
  const modeLabel = mode === "ble" ? "BLE" : "Serial";
  const statusText = status === "connected"
    ? `${modeLabel} conectada`
    : status === "connecting"
      ? `Conectando ${modeLabel}…`
      : status === "error"
        ? "Error de balanza"
        : reading.autoConnectMode && !state.scalePaused ? "Balanza guardada" : "Balanza sin conectar";
  elements.scaleStatus.querySelector("span").textContent = statusText;
  elements.weightOrigin.textContent = reading.isConnected ? `Peso en vivo · ${modeLabel}` : "Peso en vivo";
  const statuses = { invalid: "Revisar lectura", stale: "Sin señal", unstable: "Estabilizando…" };
  let readingLabel = "Esperando balanza";
  if (reading.isConnecting) readingLabel = "Conectando…";
  if (reading.isConnected) {
    readingLabel = statuses[reading.inputStatus] || "Esperando peso";
    if (reading.isFresh) readingLabel = reading.currentWeightKg === 0 ? "En cero" : "Peso estable";
    if (state.needsZeroAfterReceipt) readingLabel = "Esperando cero";
  }
  elements.readingState.textContent = readingLabel;
  elements.scaleWeight.innerHTML = `${reading.isFresh ? formatWeight(reading.currentWeightKg) : "—"}<small>kg</small>`;
  const canSelect = canSelectScaleMode(reading);
  for (const button of elements.scaleModes) {
    button.setAttribute("aria-pressed", String(button.dataset.prScaleMode === mode));
    button.disabled = !canSelect;
  }
  elements.connectBle.hidden = mode !== "ble" || reading.isConnected;
  elements.connectSerial.hidden = mode !== "serial" || reading.isConnected;
  elements.deviceName.textContent = scaleHint(reading);
  elements.deviceName.title = reading.lastRaw || "";
  const supported = reading.capabilities?.secureContext
    && (mode === "ble" ? reading.capabilities.bluetooth : reading.capabilities.serial);
  elements.deviceName.classList.toggle("is-warning", status === "error" || ["invalid", "stale"].includes(reading.inputStatus)
    || Boolean(reading.capabilities && !supported));
  const busy = !canSelect || reading.isConnecting;
  elements.connectBle.disabled = busy || !supported || mode !== "ble";
  elements.connectSerial.disabled = busy || !supported || mode !== "serial";
  elements.disconnectScale.hidden = !reading.isConnected;
  elements.disconnectScale.disabled = busy;
  elements.scaleSettings.disabled = busy;
  renderScaleMonitor(reading, statusText);
}

function ticketMarkup(ticket, lookup = false) {
  const action = lookup ? "data-pr-lookup-reprint" : `data-pr-reprint="${Number(ticket.id)}"`;
  return `
    <article class="${lookup ? "pr-barcode-result" : "pr-history-item"}">
      <div class="pr-history-copy">
        <strong title="${escapeHtml(ticket.product_name)}">${escapeHtml(ticket.product_name)}</strong>
        <span>${escapeHtml(ticket.code || "Recepción")}</span>
        <small>${escapeHtml(formatDate(ticket.received_at))}</small>
      </div>
      <strong class="pr-history-weight">${escapeHtml(formatWeight(ticket.weight_kg))}<small>kg</small></strong>
      <div class="pr-ticket-actions">
        <button class="pr-reprint-button" type="button" ${action} aria-label="Imprimir etiqueta ${escapeHtml(ticket.code)}">Imprimir</button>
        ${receptionDeleteAction(ticket)}
      </div>
    </article>
  `;
}

const showTickets = bindReceptionPager(elements.history, ticketMarkup);
const showProducts = bindReceptionPager(elements.productGrid, productOptionMarkup);
const showQuickOptions = bindReceptionPager(elements.quickResults, quickOptionMarkup);

function renderHistory(reset = true) {
  showTickets(state.tickets, '<div class="pr-empty-state">Todavía no hay recepciones guardadas en esta sucursal.</div>', { reset });
}

function render() {
  renderScale();
  const locked = state.saving || Boolean(state.pendingSubmission);
  elements.configureProducts.disabled = state.loading || state.products.length < 4 || locked || state.quickProductSaving;
  elements.configureSticker.disabled = state.loading || !state.branch || locked;
  elements.chooseAllProducts.disabled = state.loading || state.products.length === 0 || locked;
  elements.quickProducts.querySelectorAll("button").forEach((button) => {
    button.disabled = locked;
  });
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
}

function stickerFormSettings(changedField) {
  return receptionStickerSettings({
    name: elements.stickerName.value,
    logo_height_mm: elements.logoHeight.valueAsNumber,
    barcode_height_mm: elements.barcodeHeight.valueAsNumber
  }, changedField);
}

function renderStickerSettings(settings) {
  for (const input of [elements.barcodeHeight, elements.logoHeight]) {
    input.value = settings[input.name];
    const value = `${input.valueAsNumber.toLocaleString("es-CO")} mm`;
    input.setAttribute("aria-valuetext", value);
    elements.stickerForm.querySelector(`output[for="${input.id}"]`).value = value;
  }
  const product = state.products.find(item => Number(item.id) === selectedProductId());
  previewProductReceptionSticker(elements.stickerPreview, {
    product_name: product?.name || "Pollo",
    weight_kg: "2.350",
    barcode_value: "4006381333931"
  }, settings);
  elements.stickerStatus.textContent = "";
}

function loadStickerSettings(saved) {
  const settings = receptionStickerSettings(saved);
  elements.stickerName.value = settings.name;
  renderStickerSettings(settings);
}

async function saveStickerSettings(event) {
  event.preventDefault();
  const fields = elements.stickerForm.querySelector("fieldset");
  if (fields.disabled) return;
  const settings = stickerFormSettings();
  fields.disabled = true;
  elements.stickerStatus.className = "pr-message";
  elements.stickerStatus.textContent = "Guardando…";
  try {
    const response = await apiRequest(`${apiBase}/configuracion`, {
      method: "PUT",
      body: JSON.stringify({ reception_sticker: settings })
    });
    state.catalog.reception_sticker = response.data.reception_sticker;
    elements.stickerDialog.close();
    setMessage("Configuración de etiqueta guardada para esta sucursal.", "success");
  } catch (error) {
    const firstError = Object.values(error.data?.errors || {}).flat()[0];
    elements.stickerStatus.className = "pr-message is-error";
    elements.stickerStatus.textContent = firstError || error.message || "No se pudo guardar la etiqueta.";
  } finally {
    fields.disabled = false;
  }
}

function productVisualMarkup(product, alt = "") {
  if (product?.image_url) {
    return `<img src="${escapeHtml(product.image_url)}" alt="${escapeHtml(alt || product.name)}" loading="lazy" data-pr-product-image data-pr-initial="${escapeHtml(productInitial(product.name))}">`;
  }
  return `<span class="pr-product-placeholder" aria-hidden="true">${escapeHtml(productInitial(product?.name))}</span>`;
}

function renderQuickProducts() {
  const productsById = new Map(state.products.map((product) => [Number(product.id), product]));
  const products = normalizeQuickProductIds(state.quickProductIds, state.products)
    .map((id) => productsById.get(id))
    .filter(Boolean);

  if (!products.length) {
    elements.quickProducts.innerHTML = '<div class="pr-product-empty">Agrega productos activos al catálogo para comenzar la recepción.</div>';
    return;
  }

  elements.quickProducts.innerHTML = products.map((product) => {
    const active = Number(product.id) === selectedProductId();
    return `<button class="pr-quick-product${active ? " is-active" : ""}" type="button" data-pr-quick-product="${Number(product.id)}" aria-pressed="${active}" aria-label="Seleccionar ${escapeHtml(product.name)}"${state.saving || state.pendingSubmission ? " disabled" : ""}>
      <span class="pr-quick-product-media">${productVisualMarkup(product)}</span>
      <strong title="${escapeHtml(product.name)}">${escapeHtml(product.name)}</strong>
    </button>`;
  }).join("");
}

function renderSelectedProduct() {
  const product = state.products.find((item) => Number(item.id) === selectedProductId());
  if (!product) {
    elements.selectedProduct.innerHTML = '<span class="pr-selected-product-placeholder" aria-hidden="true">?</span><span><small>Producto seleccionado</small><strong>Elige un producto</strong></span>';
    return;
  }

  elements.selectedProduct.innerHTML = `<span class="pr-selected-product-media">${productVisualMarkup(product, `Imagen de ${product.name}`)}</span>
    <span><small>Producto seleccionado</small><strong>${escapeHtml(product.name)}</strong></span>`;
}

function renderProducts() {
  renderQuickProducts();
  renderSelectedProduct();
}

function setSelectedProduct(productId) {
  if (state.saving || state.pendingSubmission) return;
  const product = state.products.find((item) => Number(item.id) === Number(productId));
  if (!product) return;
  state.selectedProductId = Number(product.id);
  renderProducts();
  render();
  if (elements.productDialog.open) elements.productDialog.close();
  setMessage("Cada pesada genera una etiqueta con su propio código de barras.");
}

function filteredProducts(query) {
  const needle = String(query || "").trim().toLocaleLowerCase("es");
  return state.products.filter((product) => !needle || [
    product.name,
    product.description
  ].some((value) => String(value || "").toLocaleLowerCase("es").includes(needle)));
}

function productOptionMarkup(product) {
  const active = Number(product.id) === selectedProductId();
  return `<button class="pr-product-option${active ? " is-active" : ""}" type="button" data-pr-product="${Number(product.id)}" aria-pressed="${active}">
    <span class="pr-product-option-media">${productVisualMarkup(product, `Imagen de ${product.name}`)}</span>
    <span class="pr-product-option-copy"><b title="${escapeHtml(product.name)}">${escapeHtml(product.name)}</b><small>${escapeHtml(product.description || "Producto disponible para recepción")}</small></span>
  </button>`;
}

function renderProductGrid() {
  showProducts(filteredProducts(elements.productSearch.value),
    '<div class="pr-dialog-empty"><strong>No encontramos productos</strong><span>Prueba con otro nombre o revisa el catálogo de productos.</span></div>');
}

function openProductDialog() {
  if (state.saving || state.pendingSubmission || !state.products.length) return;
  elements.productSearch.value = "";
  elements.productDialog.showModal();
  renderProductGrid();
  elements.productSearch.focus();
}

function quickProductSettingVisual(product) {
  return `<span class="pr-quick-setting-media">${productVisualMarkup(product)}</span>`;
}

function quickOptionMarkup(product) {
  const selectedIndex = state.quickProductSelection.findIndex((id) => Number(id) === Number(product.id));
  const selected = selectedIndex >= 0;
  return `<button class="${selected ? "is-selected" : ""}" type="button" data-pr-quick-toggle="${Number(product.id)}" aria-pressed="${selected}"${state.quickProductSaving ? " disabled" : ""}>
    ${quickProductSettingVisual(product)}<b title="${escapeHtml(product.name)}">${escapeHtml(product.name)}</b><i>${selected ? selectedIndex + 1 : "+"}</i>
  </button>`;
}

function renderQuickProductSettings(reset = false) {
  const selectedProducts = state.quickProductSelection
    .map((id) => state.products.find((product) => Number(product.id) === Number(id)))
    .filter(Boolean);
  const selectedCards = selectedProducts.map((product, index) => `
    <button type="button" data-pr-quick-remove="${Number(product.id)}" aria-label="Quitar ${escapeHtml(product.name)} de la posición ${index + 1}"${state.quickProductSaving ? " disabled" : ""}>
      <i>${index + 1}</i>${quickProductSettingVisual(product)}<b title="${escapeHtml(product.name)}">${escapeHtml(product.name)}</b>
    </button>`);

  while (selectedCards.length < 4) {
    selectedCards.push(`<span class="is-empty"><i>${selectedCards.length + 1}</i><b>Libre</b></span>`);
  }

  elements.quickSelection.innerHTML = selectedCards.join("");
  showQuickOptions(filteredProducts(elements.quickSearch.value),
    '<div class="pr-dialog-empty">No hay productos con ese nombre.</div>', { reset });

  elements.saveQuickProducts.disabled = state.quickProductSaving || selectedProducts.length !== 4;
}

function openQuickProductSettings() {
  if (state.saving || state.pendingSubmission || state.products.length < 4) {
    if (state.products.length < 4) setMessage("Necesitas al menos cuatro productos activos para configurar los accesos principales.", "error");
    return;
  }
  state.quickProductSelection = normalizeQuickProductIds(state.quickProductIds, state.products);
  elements.quickSearch.value = "";
  elements.quickStatus.textContent = "";
  elements.quickSettingsDialog.showModal();
  renderQuickProductSettings(true);
  elements.quickSearch.focus();
}

function toggleQuickProductSetting(productId) {
  if (state.quickProductSaving) return;
  const id = Number(productId);
  if (!state.products.some((product) => Number(product.id) === id)) return;
  const selectedIndex = state.quickProductSelection.findIndex((selectedId) => Number(selectedId) === id);
  if (selectedIndex >= 0) {
    state.quickProductSelection.splice(selectedIndex, 1);
    elements.quickStatus.textContent = "";
  } else if (state.quickProductSelection.length < 4) {
    state.quickProductSelection.push(id);
    elements.quickStatus.textContent = "";
  } else {
    elements.quickStatus.textContent = "Quita un producto para agregar otro.";
    return;
  }
  renderQuickProductSettings();
}

async function saveQuickProductSettings() {
  if (state.quickProductSaving || state.quickProductSelection.length !== 4) return;
  state.quickProductSaving = true;
  elements.quickStatus.textContent = "Guardando…";
  renderQuickProductSettings();
  try {
    const response = await apiRequest(`${apiBase}/configuracion`, {
      method: "PUT",
      body: JSON.stringify({ reception_quick_product_ids: [...state.quickProductSelection] })
    });
    state.quickProductIds = normalizeQuickProductIds(
      response?.data?.reception_quick_product_ids ?? state.quickProductSelection,
      state.products
    );
    state.quickProductSelection = [...state.quickProductIds];
    state.catalog.reception_quick_product_ids = [...state.quickProductIds];
    renderProducts();
    elements.quickSettingsDialog.close();
    setMessage("Los cuatro productos principales quedaron guardados.", "success");
  } catch (error) {
    elements.quickStatus.textContent = error.message || "No se pudo guardar la selección.";
  } finally {
    state.quickProductSaving = false;
    if (elements.quickSettingsDialog.open) renderQuickProductSettings();
    render();
  }
}

root.addEventListener("error", (event) => {
  const image = event.target;
  if (!(image instanceof HTMLImageElement) || !image.matches("[data-pr-product-image]")) return;
  const fallback = document.createElement("span");
  fallback.className = "pr-product-placeholder";
  fallback.setAttribute("aria-hidden", "true");
  fallback.textContent = image.dataset.prInitial || "?";
  image.replaceWith(fallback);
}, true);

async function loadHistory(reset = true) {
  const response = await apiRequest(`${apiBase}/recepciones`, { cache: "no-store" });
  state.tickets = response?.data?.tickets || [];
  renderHistory(reset);
}

function removeLocalReceipt(barcode) {
  state.tickets = state.tickets.filter(ticket => ticket.barcode_value !== barcode);
  if (state.lastTicket?.barcode_value === barcode) state.lastTicket = null;
  if (state.pendingPrintTicket?.barcode_value === barcode) state.pendingPrintTicket = null;
  if (state.lookupTicket?.barcode_value === barcode || elements.barcodeLookupInput.value.trim() === barcode) {
    window.clearTimeout(state.barcodeLookupTimer);
    state.lookupTicket = null;
    elements.barcodeLookupInput.value = "";
    elements.barcodeDigits.value = "";
    elements.barcodeLookupResult.replaceChildren();
    elements.barcodeLookupStatus.textContent = "";
  }
  renderHistory(false);
  render();
}

const openDeletion = bindReceptionDeletion(root, apiRequest, async (barcode, message) => {
  removeLocalReceipt(barcode);
  setMessage(message, "success");
  elements.refreshHistory.disabled = true;
  try {
    await loadHistory(false);
  } catch {
    setMessage(`${message} Actualiza la lista para consultar los demás tickets.`, "error");
  } finally {
    elements.refreshHistory.disabled = false;
  }
});

function selectForDeletion(event) {
  const action = event.target.closest("[data-delete-receipt]");
  if (!action) return;
  if (state.saving || state.reprinting || state.lookingUpBarcode || elements.refreshHistory.disabled) {
    setMessage("Espera a que termine la operación en curso para seleccionar la etiqueta.", "error");
    return;
  }
  const barcode = action.dataset.deleteReceipt;
  const ticket = state.lookupTicket?.barcode_value === barcode
    ? state.lookupTicket
    : state.tickets.find(item => item.barcode_value === barcode);
  if (!ticket) return;
  window.clearTimeout(state.barcodeLookupTimer);
  openDeletion(ticket, formatDate(ticket.received_at), formatWeight(ticket.weight_kg));
}

function initializeScale() {
  if (state.pageHidden || state.scale || !state.scalePreferences) return;
  let lastReading;
  state.scale = state.scalePreferences.createController({
    onStatus: render,
    onReading({ state: reading }) {
      // El controlador sigue renovando la fecha aunque no cambie la pantalla.
      const previous = lastReading;
      lastReading = reading;
      if (previous && previous.currentWeightKg === reading.currentWeightKg
        && previous.isFresh === reading.isFresh && previous.inputStatus === reading.inputStatus
        && previous.lastRaw === reading.lastRaw) return;
      render();
    }
  });
  render();
  void restoreScale();
}

async function restoreScale() {
  const scale = state.scale;
  const reading = currentScaleReading();
  if (!scale || state.scalePaused || state.scaleBusy || state.pageHidden || reading.isConnecting
    || reading.autoConnectMode !== state.scalePreferences.mode) return;
  try {
    await scale.restoreAuthorizedConnection();
  } catch (error) {
    if (scale === state.scale) setMessage(error.message || "No se pudo restaurar la balanza.", "error");
  }
}

async function load() {
  try {
    const [catalogResponse, historyResponse] = await Promise.all([
      apiRequest(`${apiBase}/catalogo`),
      apiRequest(`${apiBase}/recepciones`)
    ]);
    const catalog = catalogResponse?.data || {};
    state.catalog = catalog;
    state.branch = catalog.branch || null;
    state.products = (catalog.products || []).filter((product) => product?.id && product?.name);
    state.quickProductIds = normalizeQuickProductIds(catalog.reception_quick_product_ids, state.products);
    state.quickProductSelection = [...state.quickProductIds];
    state.tickets = historyResponse?.data?.tickets || [];
    elements.branch.textContent = state.branch?.name || "Sucursal actual";
    renderProducts();
    renderHistory();
    const scale = catalog.scales?.[0] || catalog.scale;
    state.scalePreferences = receptionScalePreferences(state.branch?.id || "default", {
      ...scale?.configuration, connectionMode: scale?.connection_mode
    });
    state.loading = false;
    initializeScale();
    setMessage(state.products.length
      ? "Selecciona el producto y usa la balanza o ingresa el peso manualmente."
      : "No hay productos activos para recibir. Revisa el catálogo de productos.", state.products.length ? "" : "error");
  } catch (error) {
    state.loading = false;
    renderProducts();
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
      settings: state.catalog.reception_sticker,
      onSuccess: () => {
        if (state.pendingPrintTicket !== ticket) return;
        state.pendingPrintTicket = null;
        render();
        setMessage(`Recepción ${ticket.code} guardada y etiqueta enviada a imprimir.`, "success");
      },
      onError: (error) => {
        if (state.pendingPrintTicket !== ticket) return;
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

async function reprintTicket(ticket) {
  if (state.reprinting) return;
  state.reprinting = true;
  try {
    // La entrada pudo eliminarse desde el reporte en otra pantalla.
    const result = await apiRequest(`${apiBase}/recepciones/codigo-barras/${ticket.barcode_value}`, { cache: "no-store" });
    if (result?.data?.ticket?.barcode_value !== ticket.barcode_value) throw new Error("No se pudo verificar la etiqueta.");
    printTicket(result.data.ticket);
  } catch (error) {
    if (error.status === 404) removeLocalReceipt(ticket.barcode_value);
    setMessage(error.message || "No se pudo verificar la etiqueta para reimprimirla.", "error");
  } finally {
    state.reprinting = false;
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
    if (!ticket?.id || !ticket?.barcode_value) throw new Error("La respuesta no contiene un ticket de recepción imprimible.");

    state.pendingSubmission = null;
    if (submitted.weight_source === "BALANZA_DESPACHO_PRODUCTOS") state.needsZeroAfterReceipt = true;
    if (state.mode === "manual") {
      elements.manualWeight.value = "";
      numericKeypad.refreshLabel(elements.manualWeight);
    }
    registerTicket(ticket);
    setMessage(`Ticket ${ticket.code} guardado. Preparando su etiqueta…`, "success");
    render();
    printTicket(ticket);
  } catch (error) {
    if (error.status === 422 || error.status === 409) state.pendingSubmission = null;
    setMessage(error.message || "No se pudo guardar la recepción.", "error");
  } finally {
    state.saving = false;
    render();
  }
}

async function lookupTicketByBarcode(event) {
  event?.preventDefault?.();
  window.clearTimeout(state.barcodeLookupTimer);
  if (state.lookingUpBarcode) return;

  const barcode = elements.barcodeLookupInput.value.trim();
  state.lookupTicket = null;
  elements.barcodeLookupResult.replaceChildren();
  if (!/^\d{13}$/.test(barcode)) {
    elements.barcodeLookupStatus.textContent = "Escanea un código de barras EAN-13 de recepción.";
    elements.barcodeLookupStatus.className = "pr-barcode-lookup-status is-error";
    elements.barcodeLookupInput.select();
    return;
  }

  state.lookingUpBarcode = true;
  elements.barcodeLookupButton.disabled = true;
  elements.enterBarcode.disabled = true;
  elements.barcodeLookupInput.disabled = true;
  elements.barcodeLookupStatus.textContent = "Buscando la pesada…";
  elements.barcodeLookupStatus.className = "pr-barcode-lookup-status";

  try {
    const response = await apiRequest(`${apiBase}/recepciones/codigo-barras/${encodeURIComponent(barcode)}`);
    const ticket = response?.data?.ticket;
    if (!ticket?.id) throw new Error("No se recibió información del ticket.");

    state.lookupTicket = ticket;
    elements.barcodeLookupResult.innerHTML = ticketMarkup(ticket, true);
    elements.barcodeLookupStatus.textContent = `Pesada encontrada para el código ${barcode}.`;
    elements.barcodeLookupStatus.className = "pr-barcode-lookup-status is-success";
  } catch (error) {
    elements.barcodeLookupStatus.textContent = `Código ${barcode} recibido. ${error.message || "No se encontró una pesada con ese código."}`;
    elements.barcodeLookupStatus.className = "pr-barcode-lookup-status is-error";
  } finally {
    state.lookingUpBarcode = false;
    elements.barcodeLookupButton.disabled = false;
    elements.enterBarcode.disabled = false;
    elements.barcodeLookupInput.disabled = false;
    elements.barcodeLookupInput.focus();
    elements.barcodeLookupInput.select();
  }
}

function selectScaleMode(mode) {
  const previous = state.scale;
  if (!canSelectScaleMode(currentScaleReading()) || mode === state.scalePreferences.mode) return;
  // Guardar antes de pedir permisos. destroy corta de inmediato las lecturas
  // y los reintentos, aunque el navegador siga buscando el equipo anterior.
  state.scalePreferences.selectMode(mode);
  state.scale = null;
  state.scaleBusy = false;
  state.scalePaused = false;
  void previous.destroy();
  initializeScale();
  if (state.scalePreferences.persistent) {
    setMessage("Comprueba que el peso coincida con el indicador antes de registrar.");
  } else {
    setMessage("El navegador bloqueó el almacenamiento. La elección solo se conserva en esta vista.", "error");
  }
}

async function connectScale() {
  const scale = state.scale;
  if (!scale || state.scaleBusy || state.saving || state.pendingSubmission) return;
  const mode = state.scalePreferences.mode;
  state.scalePaused = false;
  state.scaleBusy = true;
  renderScale();
  setMessage(mode === "ble" ? "Selecciona tu balanza BLE…" : "Selecciona el puerto Bluetooth clásico, COM o USB de la balanza…");
  try {
    const connected = await (mode === "ble" ? scale.connectBle() : scale.connectSerial());
    if (scale !== state.scale) return;
    const reading = currentScaleReading();
    if (!connected || !reading.isConnected) {
      state.scalePaused = true;
      setMessage(reading.statusMessage || "No se pudo conectar la balanza.", "error");
      return;
    }
    state.mode = "scale";
    setMessage("Balanza conectada. Verifica el peso antes de registrar.", "success");
  } catch (error) {
    if (scale === state.scale) setMessage(error.message || "No se pudo conectar la balanza.", "error");
  } finally {
    if (scale === state.scale) {
      state.scaleBusy = false;
      render();
    }
  }
}

function openScaleSettings() {
  if (!state.scale || state.scaleBusy || state.pendingSubmission) return;
  const mode = state.scalePreferences.mode;
  elements.scaleTitle.textContent = mode === "ble" ? "Ajustes de balanza BLE" : "Ajustes de balanza serial";
  for (const section of elements.scaleForm.querySelectorAll("[data-pr-settings]")) {
    section.hidden = section.dataset.prSettings !== mode;
    if (section.matches("option")) section.disabled = section.hidden;
    for (const field of section.querySelectorAll("input, select")) field.disabled = section.hidden;
  }
  const fields = elements.scaleForm.elements;
  const serial = currentScaleReading().serialOptions;
  if (![...fields.baudRate.options].some(option => Number(option.value) === serial.baudRate)) {
    fields.baudRate.add(new Option(String(serial.baudRate)));
  }
  for (const [key, value] of Object.entries({ ...serial, ...state.scalePreferences.format })) {
    fields.namedItem(key).value = value;
  }
  elements.scaleWidth.hidden = fields.framing.value !== "fixed";
  elements.scaleError.hidden = true;
  elements.scaleDialog.showModal();
  renderScale();
}

async function applyScaleSettings(forget = false) {
  const scale = state.scale;
  if (!scale || state.scaleBusy || state.pendingSubmission) return;
  try {
    const values = Object.fromEntries(new FormData(elements.scaleForm));
    const format = receptionScaleFormat(forget ? {} : values);
    const serial = state.scalePreferences.mode === "serial"
      ? (forget ? state.scalePreferences.serialDefaults : normalizeRetailSerialOptions(values)) : null;
    state.scaleBusy = true;
    renderScale();
    await scale.disconnect({ forget });
    if (state.scale !== scale) return;
    if (serial) scale.configureSerial(serial);
    state.scalePreferences.saveFormat(format);
    await scale.destroy();
    if (state.scale !== scale) return;
    state.scale = null;
    state.scaleBusy = false;
    state.scalePaused = forget;
    elements.scaleDialog.close();
    initializeScale();
    setMessage(forget
      ? "Se olvidó la balanza y se restablecieron los ajustes de esta conexión."
      : "Ajustes aplicados. Comprueba que el peso coincida con el indicador.", "success");
  } catch (error) {
    if (state.scale !== scale) return;
    state.scaleBusy = false;
    elements.scaleError.hidden = false;
    elements.scaleError.textContent = error.message || "No se pudieron aplicar los ajustes.";
    renderScale();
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

elements.quickProducts.addEventListener("click", (event) => {
  const button = event.target.closest("[data-pr-quick-product]");
  if (button) setSelectedProduct(button.dataset.prQuickProduct);
});
elements.chooseAllProducts.addEventListener("click", openProductDialog);
elements.configureProducts.addEventListener("click", openQuickProductSettings);
elements.productSearch.addEventListener("input", renderProductGrid);
elements.productGrid.addEventListener("click", (event) => {
  const button = event.target.closest("[data-pr-product]");
  if (button) setSelectedProduct(button.dataset.prProduct);
});
elements.quickSearch.addEventListener("input", () => renderQuickProductSettings(true));
elements.quickSelection.addEventListener("click", (event) => {
  const button = event.target.closest("[data-pr-quick-remove]");
  if (button) toggleQuickProductSetting(button.dataset.prQuickRemove);
});
elements.quickResults.addEventListener("click", (event) => {
  const button = event.target.closest("[data-pr-quick-toggle]");
  if (button) toggleQuickProductSetting(button.dataset.prQuickToggle);
});
elements.saveQuickProducts.addEventListener("click", () => void saveQuickProductSettings());
root.addEventListener("click", (event) => {
  const closeButton = event.target.closest("[data-pr-close]");
  if (!closeButton) return;
  const dialog = document.getElementById(closeButton.dataset.prClose);
  if (dialog?.open) dialog.close();
});

for (const button of elements.scaleModes) {
  button.addEventListener("click", () => selectScaleMode(button.dataset.prScaleMode));
}
elements.connectBle.addEventListener("click", () => void connectScale());
elements.connectSerial.addEventListener("click", () => void connectScale());
elements.scaleSettings.addEventListener("click", openScaleSettings);
elements.scaleForm.elements.framing.addEventListener("change", event => {
  elements.scaleWidth.hidden = event.target.value !== "fixed";
});
elements.scaleForm.addEventListener("submit", event => {
  event.preventDefault();
  void applyScaleSettings();
});
elements.forgetScale.addEventListener("click", () => void applyScaleSettings(true));
elements.disconnectScale.addEventListener("click", async () => {
  const scale = state.scale;
  if (!scale || state.scaleBusy) return;
  state.scalePaused = true;
  state.scaleBusy = true;
  renderScale();
  try {
    await scale.disconnect();
    if (scale === state.scale) setMessage("Balanza desconectada. Se intentará reconectar al volver a esta vista.");
  } catch (error) {
    if (scale === state.scale) setMessage(error.message || "No se pudo desconectar la balanza.", "error");
  } finally {
    if (scale === state.scale) {
      state.scaleBusy = false;
      render();
    }
  }
});
elements.save.addEventListener("click", () => void saveReceipt());
elements.configureSticker.addEventListener("click", () => {
  elements.stickerDialog.showModal();
  loadStickerSettings(state.catalog.reception_sticker);
});
elements.stickerForm.addEventListener("input", event => renderStickerSettings(stickerFormSettings(event.target.name)));
elements.resetSticker.addEventListener("click", () => loadStickerSettings());
elements.stickerForm.addEventListener("submit", saveStickerSettings);
elements.stickerDialog.addEventListener("cancel", event => {
  if (elements.stickerForm.querySelector("fieldset").disabled) event.preventDefault();
});
elements.retryPrint.addEventListener("click", () => {
  if (state.pendingPrintTicket) void reprintTicket(state.pendingPrintTicket);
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
elements.enterBarcode.addEventListener("click", () => {
  window.clearTimeout(state.barcodeLookupTimer);
  elements.barcodeDigits.value = elements.barcodeLookupInput.value;
  numericKeypad.open(elements.barcodeDigits);
});
elements.barcodeLookupInput.addEventListener("input", () => {
  window.clearTimeout(state.barcodeLookupTimer);
  state.lookupTicket = null;
  elements.barcodeLookupResult.replaceChildren();
  elements.barcodeLookupStatus.textContent = "";
  if (!/^\d{13}$/.test(elements.barcodeLookupInput.value.trim())) return;

  // Los lectores USB suelen escribir cada dígito como teclado, aunque no envíen Enter.
  state.barcodeLookupTimer = window.setTimeout(() => {
    void lookupTicketByBarcode();
  }, 250);
});
elements.barcodeLookupForm.addEventListener("submit", (event) => void lookupTicketByBarcode(event));
elements.barcodeLookupResult.addEventListener("click", selectForDeletion);
elements.history.addEventListener("click", selectForDeletion);
elements.barcodeLookupResult.addEventListener("click", (event) => {
  if (event.target.closest("[data-pr-lookup-reprint]") && state.lookupTicket) {
    void reprintTicket(state.lookupTicket);
  }
});
elements.history.addEventListener("click", (event) => {
  const button = event.target.closest("[data-pr-reprint]");
  if (!button) return;
  const ticket = state.tickets.find((item) => Number(item.id) === Number(button.dataset.prReprint));
  if (ticket) void reprintTicket(ticket);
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
window.addEventListener("pagehide", () => {
  state.pageHidden = true;
  const scale = state.scale;
  state.scale = null;
  state.scaleBusy = false;
  if (elements.scaleDialog.open) elements.scaleDialog.close();
  void scale?.destroy();
});
window.addEventListener("pageshow", event => {
  if (!event.persisted) return;
  state.pageHidden = false;
  state.scalePaused = false;
  initializeScale();
});
document.addEventListener("visibilitychange", () => {
  if (!document.hidden) void restoreScale();
});
window.addEventListener("focus", () => void restoreScale());
window.requestAnimationFrame(() => elements.barcodeLookupInput.focus({ preventScroll: true }));
void load();
