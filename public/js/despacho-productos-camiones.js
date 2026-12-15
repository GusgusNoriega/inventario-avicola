import { apiRequest } from "./api-client.js";
import { bindProductDispatchNumericKeypad } from "./despacho-productos-keyboards.js";
import { claimDispatchStation } from "./dispatch-integrity.js";
import { bindReceptionPager } from "./product-dispatch-reception-pager.js";
import { printProductDispatchTicket } from "./despacho-productos-ticket-printer.js?v=20261215-1";

const root = document.querySelector("#truckDispatch");
const apiBase = "/despacho-productos";
const elements = {
  branch: document.querySelector("#truckBranch"),
  scanner: document.querySelector("#truckScanner"),
  keyboard: document.querySelector("#truckKeyboard"),
  digits: document.querySelector("#truckDigits"),
  target: document.querySelector("#truckTarget"),
  message: document.querySelector("#truckMessage"),
  reload: document.querySelector("#truckReload"),
  reprint: document.querySelector("#truckReprint"),
  destination: document.querySelector("#truckDestination"),
  reference: document.querySelector("#truckReference"),
  search: document.querySelector("#truckSearch"),
  public: document.querySelector("#truckPublic"),
  clients: document.querySelector("#truckClients"),
  chosen: document.querySelector("#truckChosen"),
  applyDestination: document.querySelector("#truckApply"),
  confirm: document.querySelector("#truckConfirm"),
  confirmTitle: document.querySelector("#truckConfirmTitle"),
  recipient: document.querySelector("#truckRecipient"),
  plate: document.querySelector("#truckPlate"),
  summary: document.querySelector("#truckSummary"),
  prompt: document.querySelector("#truckPrompt"),
  proceed: document.querySelector("#truckProceed")
};

const loadCards = [...root.querySelectorAll(".truck-load")];
const loadItems = loadCards.map((card) => card.querySelector(".load-items"));
const showLoadPages = [];
let showClientPages;

const state = {
  branch: null,
  currency: "PEN",
  clients: [],
  loads: [],
  activeLoad: 0,
  loading: true,
  saving: false,
  processing: false,
  queue: [],
  destinationLoad: null,
  destinationClient: null,
  pendingSave: null,
  lastTicket: null,
  stationOwner: null,
  storageKey: "",
  restored: false
};

const numericKeypad = bindProductDispatchNumericKeypad({
  inputs: [{
    input: elements.digits,
    mode: "digits",
    maxLength: 13,
    onCommit: (value) => {
      enqueueBarcode(value);
    }
  }]
});

function createUuid() {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (character) => {
    const random = Math.floor(Math.random() * 16);
    const value = character === "x" ? random : (random & 0x3) | 0x8;
    return value.toString(16);
  });
}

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
  if (!Number.isFinite(number)) return "0,000 kg";
  return `${new Intl.NumberFormat("es-CO", {
    minimumFractionDigits: 3,
    maximumFractionDigits: 3,
    useGrouping: false
  }).format(number)} kg`;
}

function formatMoney(value) {
  const number = Number(value);
  if (!Number.isFinite(number)) return "—";
  return new Intl.NumberFormat("es-CO", {
    style: "currency",
    currency: state.currency || "PEN",
    currencyDisplay: "narrowSymbol",
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  }).format(number);
}

function setMessage(message, tone = "") {
  elements.message.textContent = String(message || "");
  elements.message.className = `truck-message${tone ? ` is-${tone}` : ""}`;
}

function createLoad(number, saved = {}) {
  return {
    number,
    draftId: typeof saved.draftId === "string" && saved.draftId ? saved.draftId : createUuid(),
    clientId: saved.clientId ? Number(saved.clientId) : null,
    truckReference: String(saved.truckReference || "").trim(),
    items: Array.isArray(saved.items) ? saved.items.filter((item) => item?.barcode).map(normalizeItem) : []
  };
}

function normalizeItem(item) {
  return {
    barcode: String(item.barcode || "").replace(/\D/g, "").slice(0, 13),
    code: String(item.code || "Etiqueta").trim(),
    product_id: Number(item.product_id || item.productId || 0),
    product_name: String(item.product_name || item.productName || "Producto").trim(),
    weight_kg: Number(item.weight_kg || item.weight || 0),
    weight_source: String(item.weight_source || "RECEPCION"),
    price_mode: String(item.price_mode || "POR_KG"),
    unit_price: Number(item.unit_price || 0),
    amount: Number(item.amount || 0)
  };
}

function currentLoad() {
  return state.loads[state.activeLoad];
}

function ownsStation() {
  return typeof state.stationOwner === "function" && state.stationOwner();
}

function selectedClient(load) {
  if (!load?.clientId) return null;
  return state.clients.find((client) => Number(client.id) === Number(load.clientId)) || null;
}

function destinationLabel(load) {
  return selectedClient(load)?.name || "Venta al público";
}

function itemAmount(item) {
  if (Number.isFinite(Number(item.amount))) return Number(item.amount);
  return (item.price_mode === "POR_KG" ? Number(item.weight_kg) : 1) * Number(item.unit_price);
}

function loadTotals(load) {
  return {
    weight: load.items.reduce((total, item) => total + (Number(item.weight_kg) || 0), 0),
    amount: load.items.reduce((total, item) => total + itemAmount(item), 0)
  };
}

function persist() {
  if (!state.storageKey || !state.restored || !ownsStation()) return;
  try {
    localStorage.setItem(state.storageKey, JSON.stringify(state.loads));
  } catch {
    // La operación sigue funcionando aunque el navegador no permita guardar el borrador.
  }
}

function loadItemMarkup(item) {
  return `<article class="truck-item">
    <span class="truck-item-index" aria-hidden="true">#</span>
    <span class="truck-item-copy"><strong>${escapeHtml(item.product_name)}</strong><small>${escapeHtml(item.code)} · ${escapeHtml(item.barcode)}</small></span>
    <span class="truck-item-weight">${escapeHtml(formatWeight(item.weight_kg))}</span>
    <span class="truck-item-price">${escapeHtml(formatMoney(itemAmount(item)))}</span>
    <button type="button" data-action="remove-item" data-barcode="${escapeHtml(item.barcode)}" aria-label="Quitar ${escapeHtml(item.product_name)}"><span aria-hidden="true">×</span></button>
  </article>`;
}

function renderLoadItems(index) {
  const load = state.loads[index];
  if (!load) return;
  showLoadPages[index](
    load.items,
    '<p class="truck-empty"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#scanIcon"/></svg><span>Escanea una etiqueta para agregar producto.</span></p>'
  );
}

function renderClients() {
  if (!showClientPages) return;
  const query = String(elements.search.value || "").trim().toLocaleLowerCase("es");
  const clients = state.clients.filter((client) => !query || [client.name, client.document, client.phone]
    .some((value) => String(value || "").toLocaleLowerCase("es").includes(query)));
  showClientPages(
    clients,
    '<p class="truck-client-empty">No encontramos clientes activos.</p>'
  );
}

function clientMarkup(client) {
  const active = Number(state.destinationClient || 0) === Number(client.id);
  const details = [client.document, client.phone].filter(Boolean).join(" · ");
  return `<button type="button" class="truck-client-option${active ? " is-active" : ""}" data-client-id="${Number(client.id)}" aria-pressed="${active}">
    <span class="truck-client-avatar">${escapeHtml(String(client.name || "?").trim().charAt(0).toLocaleUpperCase("es"))}</span>
    <span><strong>${escapeHtml(client.name)}</strong><small>${escapeHtml(details || "Cliente registrado")}</small></span>
  </button>`;
}

function renderLoad(index) {
  const load = state.loads[index];
  const card = loadCards[index];
  if (!load || !card) return;
  const totals = loadTotals(load);
  const destinationButton = card.querySelector("[data-action=destination]");
  const count = card.querySelector(".load-count");
  const weight = card.querySelector("[data-weight]");
  const amount = card.querySelector("[data-amount]");
  const clear = card.querySelector("[data-action=clear]");
  const save = card.querySelector("[data-action=save]");
  const select = card.querySelector("[data-action=select]");
  const selected = state.activeLoad === index;
  // Mientras el lector termina una cola, no permitimos vaciar, reasignar o
  // imprimir una carga a medias. El campo del lector permanece disponible
  // para que el siguiente código pueda seguir entrando en la cola.
  const busy = state.loading || state.saving || state.processing || state.pendingSave !== null || !ownsStation();
  select.disabled = busy;
  destinationButton.disabled = busy;
  clear.disabled = busy || !load.items.length;
  save.disabled = busy || !load.items.length;
  select.setAttribute("aria-pressed", String(selected));
  card.classList.toggle("is-active", selected);
  count.textContent = `${load.items.length} ${load.items.length === 1 ? "etiqueta" : "etiquetas"}`;
  destinationButton.querySelector("strong").textContent = destinationLabel(load);
  destinationButton.querySelector("small").textContent = load.truckReference || "Asignar cliente o placa";
  weight.textContent = formatWeight(totals.weight);
  amount.textContent = load.items.length ? formatMoney(totals.amount) : "—";
  renderLoadItems(index);
}

function render() {
  const load = currentLoad();
  elements.target.textContent = load ? `Carga ${load.number}` : "una carga";
  elements.scanner.disabled = state.loading || state.saving || state.pendingSave !== null || !ownsStation();
  elements.keyboard.disabled = elements.scanner.disabled;
  elements.reprint.disabled = !state.lastTicket || state.saving;
  loadCards.forEach((_, index) => renderLoad(index));
  if (elements.destination.open) {
    elements.chosen.textContent = state.destinationClient
      ? `Destino seleccionado: ${destinationLabel({ clientId: state.destinationClient })}`
      : "Destino seleccionado: Venta al público";
    elements.applyDestination.disabled = state.saving;
  }
}

function hasBarcode(barcode) {
  return state.loads.some((load) => load.items.some((item) => item.barcode === barcode))
    || state.queue.some((entry) => entry.barcode === barcode);
}

function enqueueBarcode(rawBarcode) {
  const barcode = String(rawBarcode || "").replace(/\D/g, "").slice(0, 13);
  if (!/^\d{13}$/.test(barcode)) return;
  if (hasBarcode(barcode)) {
    setMessage(`La etiqueta ${barcode} ya está en una carga.`, "error");
    elements.scanner.focus({ preventScroll: true });
    return;
  }
  if (state.loading || state.saving || !ownsStation()) return;
  state.queue.push({ barcode, loadIndex: state.activeLoad });
  elements.scanner.value = "";
  void processQueue();
}

async function processQueue() {
  if (state.processing || !state.queue.length) return;
  state.processing = true;
  render();
  const entry = state.queue.shift();
  try {
    const response = await apiRequest(`${apiBase}/camiones/etiquetas/${encodeURIComponent(entry.barcode)}`);
    const item = response?.data;
    if (!item?.barcode) throw new Error("La etiqueta no devolvió datos de recepción.");
    if (hasBarcode(item.barcode)) {
      setMessage(`La etiqueta ${item.barcode} ya está en una carga.`, "error");
    } else {
      state.loads[entry.loadIndex].items.push(normalizeItem(item));
      persist();
      setMessage(`${item.product_name} agregado a la Carga ${entry.loadIndex + 1}.`, "success");
    }
  } catch (error) {
    setMessage(error.message || `No se pudo leer la etiqueta ${entry.barcode}.`, "error");
  } finally {
    state.processing = false;
    render();
    elements.scanner.focus({ preventScroll: true });
    if (state.queue.length) void processQueue();
  }
}

function openDestination(index) {
  if (state.saving || state.processing || !state.loads[index]) return;
  const load = state.loads[index];
  state.destinationLoad = index;
  state.destinationClient = load.clientId;
  elements.reference.value = load.truckReference || "";
  elements.search.value = "";
  elements.public.setAttribute("aria-pressed", String(!state.destinationClient));
  renderClients();
  elements.destination.showModal();
  render();
}

function applyDestination() {
  const index = state.destinationLoad;
  const load = state.loads[index];
  if (!load || !ownsStation()) return;
  load.clientId = state.destinationClient ? Number(state.destinationClient) : null;
  load.truckReference = String(elements.reference.value || "").trim();
  persist();
  elements.destination.close();
  state.destinationLoad = null;
  render();
  setMessage(`Destino actualizado para la Carga ${index + 1}.`, "success");
}

function openSave(index) {
  const load = state.loads[index];
  if (!load?.items.length || state.saving || state.processing) return;
  const totals = loadTotals(load);
  state.pendingSave = index;
  elements.confirmTitle.textContent = `Confirmar Carga ${load.number}`;
  elements.recipient.textContent = destinationLabel(load);
  elements.plate.textContent = load.truckReference ? `Camión / referencia: ${load.truckReference}` : "Sin placa o referencia";
  elements.summary.innerHTML = `<span><b>${load.items.length}</b> etiquetas</span><span><b>${escapeHtml(formatWeight(totals.weight))}</b></span><span><b>${escapeHtml(formatMoney(totals.amount))}</b></span>`;
  elements.prompt.textContent = "Al confirmar, las etiquetas quedarán marcadas como despachadas y se imprimirá el ticket mayorista.";
  elements.proceed.textContent = "Confirmar e imprimir";
  elements.confirm.showModal();
  render();
}

function resetLoad(index) {
  state.loads[index] = createLoad(index + 1);
  persist();
}

function printTicket(ticket) {
  state.lastTicket = ticket;
  render();
  try {
    printProductDispatchTicket(ticket, {
      timezone: state.branch?.timezone,
      currency: state.currency,
      onSuccess: () => setMessage(`Ticket ${ticket.code} listo para el camión.`, "success"),
      onError: (error) => setMessage(`El ticket ${ticket.code} quedó guardado. ${error.message || "No se pudo abrir la impresión."}`, "error")
    });
  } catch (error) {
    setMessage(`El ticket ${ticket.code} quedó guardado. ${error.message || "No se pudo preparar la impresión."}`, "error");
  }
}

async function saveLoad() {
  const index = state.pendingSave;
  const load = state.loads[index];
  if (!load?.items.length || state.saving || state.processing || !ownsStation()) return;
  state.saving = true;
  render();
  setMessage(`Guardando la Carga ${load.number}…`);
  const payload = {
    draft_id: load.draftId,
    list_number: load.number,
    client_id: load.clientId,
    truck_reference: load.truckReference || null,
    items: load.items.map((item) => ({
      barcode: item.barcode,
      price_mode: item.price_mode,
      unit_price: Number(item.unit_price).toFixed(4)
    }))
  };
  try {
    const response = await apiRequest(`${apiBase}/camiones/tickets`, {
      method: "POST",
      body: JSON.stringify(payload)
    });
    const ticket = response?.data;
    if (!ticket?.id || ticket.station !== 3 || ticket.dispatch_type !== "CAMIONES") {
      throw new Error("El servidor no devolvió un ticket mayorista válido.");
    }
    if (elements.confirm.open) elements.confirm.close();
    state.pendingSave = null;
    resetLoad(index);
    render();
    setMessage(`Carga ${load.number} guardada como ${ticket.code}. Preparando ticket…`, "success");
    printTicket(ticket);
  } catch (error) {
    setMessage(error.message || "No se pudo guardar la carga.", "error");
  } finally {
    state.saving = false;
    render();
  }
}

function clearLoad(index) {
  const load = state.loads[index];
  if (!load?.items.length || state.saving || state.processing || !ownsStation()) return;
  if (!window.confirm(`¿Vaciar las ${load.items.length} etiquetas de la Carga ${load.number}?`)) return;
  state.loads[index] = createLoad(index + 1);
  persist();
  render();
  setMessage(`Carga ${index + 1} vaciada.`);
}

function restoreDrafts() {
  try {
    const saved = JSON.parse(localStorage.getItem(state.storageKey) || "[]");
    if (Array.isArray(saved)) {
      state.loads = [1, 2, 3].map((number, index) => createLoad(number, saved[index] || {}));
    }
  } catch {
    state.loads = [];
  }
  if (state.loads.length !== 3) state.loads = [1, 2, 3].map((number) => createLoad(number));
  state.restored = true;
}

function bindEvents() {
  loadCards.forEach((card, index) => {
    card.addEventListener("click", (event) => {
      const select = event.target.closest("[data-action=select]");
      if (select) {
        state.activeLoad = index;
        render();
        elements.scanner.focus({ preventScroll: true });
        setMessage(`Escanea para la Carga ${index + 1}.`);
        return;
      }
      const destination = event.target.closest("[data-action=destination]");
      if (destination) {
        openDestination(index);
        return;
      }
      const clear = event.target.closest("[data-action=clear]");
      if (clear) {
        clearLoad(index);
        return;
      }
      const save = event.target.closest("[data-action=save]");
      if (save) openSave(index);
      const remove = event.target.closest("[data-action=remove-item]");
      if (remove) {
        if (!ownsStation()) return;
        state.loads[index].items = state.loads[index].items.filter((item) => item.barcode !== remove.dataset.barcode);
        persist();
        render();
        setMessage("Etiqueta retirada de la carga.");
      }
    });
  });

  elements.scanner.addEventListener("input", () => {
    const digits = elements.scanner.value.replace(/\D/g, "").slice(0, 13);
    elements.scanner.value = digits;
    if (digits.length === 13) enqueueBarcode(digits);
  });
  elements.scanner.addEventListener("keydown", (event) => {
    if (/^\d$/.test(event.key)) {
      event.preventDefault();
      if (elements.scanner.value.length < 13) {
        elements.scanner.value += event.key;
        if (elements.scanner.value.length === 13) enqueueBarcode(elements.scanner.value);
      }
      return;
    }
    if (event.key === "Enter") {
      event.preventDefault();
      enqueueBarcode(elements.scanner.value);
    }
  });
  elements.keyboard.addEventListener("click", () => {
    elements.digits.value = "";
    numericKeypad.open(elements.digits);
  });
  elements.search.addEventListener("input", renderClients);
  elements.public.addEventListener("click", () => {
    state.destinationClient = null;
    elements.public.setAttribute("aria-pressed", "true");
    renderClients();
    render();
  });
  elements.clients.addEventListener("click", (event) => {
    const button = event.target.closest("[data-client-id]");
    if (!button) return;
    state.destinationClient = Number(button.dataset.clientId);
    elements.public.setAttribute("aria-pressed", "false");
    renderClients();
    render();
  });
  elements.applyDestination.addEventListener("click", applyDestination);
  elements.proceed.addEventListener("click", () => void saveLoad());
  root.addEventListener("click", (event) => {
    const close = event.target.closest("[data-close]");
    if (close) close.closest("dialog")?.close();
  });
  elements.confirm.addEventListener("close", () => {
    state.pendingSave = null;
    render();
  });
  elements.reprint.addEventListener("click", () => {
    if (state.lastTicket) printTicket(state.lastTicket);
  });
  elements.reload.addEventListener("click", () => void load());
}

async function load() {
  state.loading = true;
  elements.reload.hidden = true;
  render();
  try {
    const response = await apiRequest(`${apiBase}/catalogo`);
    const catalog = response?.data || {};
    state.branch = catalog.branch || null;
    state.currency = String(catalog.currency || "PEN").toUpperCase();
    state.clients = Array.isArray(catalog.clients) ? catalog.clients : [];
    elements.branch.textContent = state.branch?.name || "Sucursal actual";
    state.storageKey = `sistema-pollos-product-truck-v1-${root.dataset.userId || "guest"}-${state.branch?.id || "default"}`;
    restoreDrafts();
    state.loading = false;
    render();
    setMessage("Selecciona una carga y pasa las etiquetas por el lector.", "success");
    elements.scanner.focus({ preventScroll: true });
  } catch (error) {
    state.loading = false;
    elements.reload.hidden = false;
    setMessage(error.message || "No se pudo cargar el catálogo de despacho.", "error");
    render();
  }
}

for (let index = 0; index < loadItems.length; index += 1) {
  showLoadPages[index] = bindReceptionPager(loadItems[index], loadItemMarkup);
}
showClientPages = bindReceptionPager(elements.clients, clientMarkup);
bindEvents();
state.stationOwner = await claimDispatchStation("productos-camiones");
void load();
