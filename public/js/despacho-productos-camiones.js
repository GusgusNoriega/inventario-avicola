import { apiRequest } from "./api-client.js";
import { createUuid, currencyLabel, escapeHtml, formatMoney as dispatchMoney, priceModeLabel } from "./despacho-productos-despacho-utils.js";
import { bindProductDispatchNumericKeypad } from "./despacho-productos-keyboards.js";
import { claimDispatchStation } from "./dispatch-integrity.js";
import { bindReceptionPager } from "./product-dispatch-reception-pager.js";
import { printProductDispatchTicket } from "./despacho-productos-ticket-printer.js?v=20261215-1";

const root = document.querySelector("#truckDispatch");
const apiBase = "/despacho-productos";
const MAX_LABELS = 100;
const SCANNER_PAUSE_MS = 500;
const elements = {
  branch: document.querySelector("#truckBranch"),
  clock: document.querySelector("#truckClock"),
  textSize: document.querySelector("#truckTextSize"),
  scanner: document.querySelector("#truckScanner"),
  keyboard: document.querySelector("#truckKeyboard"),
  digits: document.querySelector("#truckDigits"),
  target: document.querySelector("#truckTarget"),
  message: document.querySelector("#truckMessage"),
  reload: document.querySelector("#truckReload"),
  reprint: document.querySelector("#truckReprint"),
  scanIssue: document.querySelector("#truckScanIssue"),
  scanTitle: document.querySelector("#truckScanTitle"),
  scanReason: document.querySelector("#truckScanReason"),
  scanDetails: document.querySelector("#truckScanDetails"),
  scanContinue: document.querySelector("#truckScanContinue"),
  destination: document.querySelector("#truckDestination"),
  destinationTitle: document.querySelector("#truckDestinationTitle"),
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
  prices: document.querySelector("#truckPrices"),
  priceList: document.querySelector("#truckPriceList"),
  unitPrice: document.querySelector("#truckUnitPrice"),
  prompt: document.querySelector("#truckPrompt"),
  proceed: document.querySelector("#truckProceed")
};

const loadCards = [...root.querySelectorAll(".truck-load")];
const loadItems = loadCards.map((card) => card.querySelector(".load-items"));
const showLoadPages = [];
let showClientPages;
let showPricePages;
let lastDigitAt = 0;

const state = {
  branch: null,
  currency: "PEN",
  clients: [],
  loads: [],
  activeLoad: 0,
  loading: true,
  saving: false,
  printing: false,
  queue: [],
  scanIssues: [],
  destinationLoad: null,
  destinationClient: null,
  pendingAction: null,
  priceEditor: null,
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
  }, {
    input: elements.unitPrice,
    mode: "decimal",
    decimalPlaces: 4,
    maxLength: 10,
    valueName: "precio",
    onCommit: (value) => {
      if (state.priceEditor) applyPrice(state.priceEditor, value);
    }
  }]
});

const weightFormatter = new Intl.NumberFormat("es-PE", {
  minimumFractionDigits: 3,
  maximumFractionDigits: 3,
  useGrouping: false
});

function formatWeight(value) {
  return `${weightFormatter.format(value)} kg`;
}

function formatMoney(value) {
  return dispatchMoney(value, state.currency);
}

function formatPrice(value) {
  const price = value.toLocaleString("es-PE", { minimumFractionDigits: 2, maximumFractionDigits: 4 });
  return `${currencyLabel(state.currency)} ${price}`;
}

function setMessage(message, tone = "") {
  elements.message.textContent = String(message || "");
  elements.message.className = `truck-message${tone ? ` is-${tone}` : ""}`;
}

function errorMessage(error, fallback) {
  return Object.values(error.data?.errors || {}).flat().find(Boolean) || error.message || fallback;
}

function createLoad(number, saved = {}) {
  const items = Array.isArray(saved.items) ? saved.items.filter((item) => item?.barcode).map(normalizeItem) : [];
  const priceOverrides = {};
  for (const { product_id } of items) {
    const price = Number(saved.priceOverrides?.[product_id]);
    if (product_id > 0 && price >= 0.0001 && price <= 9999999999.9999 && Number(price.toFixed(4)) === price) {
      priceOverrides[product_id] = price;
    }
  }
  return {
    number,
    draftId: typeof saved.draftId === "string" && saved.draftId ? saved.draftId : createUuid(),
    clientId: saved.clientId ? Number(saved.clientId) : null,
    truckReference: String(saved.truckReference || "").trim(),
    items,
    priceOverrides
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

function canScan() {
  return state.restored && !state.loading && !state.saving && !state.pendingAction
    && !elements.destination.open && !elements.scanIssue.open && ownsStation();
}

function focusScanner() {
  if (!elements.scanner.disabled && !document.querySelector("dialog[open]")) {
    elements.scanner.focus({ preventScroll: true });
  }
}

function startClock(timeZone) {
  const options = { hour: "2-digit", minute: "2-digit", hour12: true };
  let formatter;
  try {
    formatter = new Intl.DateTimeFormat("es-CO", { ...options, timeZone: timeZone || undefined });
  } catch {
    formatter = new Intl.DateTimeFormat("es-CO", options);
  }
  const update = () => { elements.clock.textContent = formatter.format(new Date()); };
  update();
  window.setInterval(update, 15000);
}

function bindTextSize() {
  const key = `sistema-pollos-product-truck-large-${root.dataset.userId || "guest"}`;
  function apply(large) {
    root.classList.toggle("is-large", large);
    elements.textSize.setAttribute("aria-pressed", String(large));
  }
  try {
    apply(localStorage.getItem(key) === "true");
  } catch {
    apply(false);
  }
  elements.textSize.addEventListener("click", () => {
    const large = !root.classList.contains("is-large");
    apply(large);
    try {
      localStorage.setItem(key, String(large));
    } catch {
      // La preferencia sigue activa en esta pantalla.
    }
    // El tamaño de fila puede cambiar aunque la altura de la lista se mantenga.
    state.loads.forEach((load, index) => {
      if (load.items.length) renderLoadItems(index);
    });
    focusScanner();
  });
}

function selectedClient(load) {
  if (!load?.clientId) return null;
  return state.clients.find((client) => Number(client.id) === Number(load.clientId)) || null;
}

function destinationLabel(load) {
  return load.clientId ? selectedClient(load)?.name || "Cliente no disponible" : "Venta al público";
}

function itemCents(load, item) {
  const price = load.priceOverrides[item.product_id];
  if (price === undefined) return Math.round(item.amount * 100);
  // Redondear cada etiqueta a centavos antes de sumar, incluso en los medios centavos.
  const grams = item.price_mode === "POR_KG" ? Math.round(item.weight_kg * 1000) : 1000;
  const scaled = BigInt(grams) * BigInt(Math.round(price * 10000));
  return Number((scaled + 50000n) / 100000n);
}

function loadTotals(load) {
  return {
    weight: load.items.reduce((total, item) => total + (Number(item.weight_kg) || 0), 0),
    amount: load.items.reduce((total, item) => total + itemCents(load, item), 0) / 100
  };
}

function productPrices(load) {
  const products = new Map();
  for (const item of load.items) {
    if (!products.has(item.product_id)) {
      products.set(item.product_id, { item, count: 0, price: load.priceOverrides[item.product_id] });
    }
    products.get(item.product_id).count++;
  }
  return [...products.values()];
}

function persist() {
  if (!state.storageKey || !state.restored || !ownsStation()) return;
  try {
    localStorage.setItem(state.storageKey, JSON.stringify(state.loads));
  } catch {
    // La operación sigue funcionando aunque el navegador no permita guardar el borrador.
  }
}

function priceButton(item, price, content) {
  const label = `Cambiar precio de ${item.product_name}, ${formatPrice(price ?? item.unit_price)} ${priceModeLabel(item.price_mode)}`;
  return `<button type="button" class="truck-price-button${price !== undefined ? " is-manual" : ""}" data-action="edit-price" data-barcode="${item.barcode}" aria-label="${escapeHtml(label)}" title="${escapeHtml(label)}" aria-haspopup="dialog" aria-controls="pddNumericKeypad">
    <svg aria-hidden="true"><use href="#priceIcon"/></svg>${content}
  </button>`;
}

function loadItemMarkup(item) {
  return `<article class="truck-item">
    <span class="truck-item-index" aria-hidden="true">${item.position}</span>
    <span class="truck-item-copy"><strong>${escapeHtml(item.product_name)}</strong><small title="${escapeHtml(item.code)}">${escapeHtml(item.barcode)}</small></span>
    ${priceButton(item, item.priceOverride, `<span class="truck-item-weight">${escapeHtml(formatWeight(item.weight_kg))}</span>
      <span class="truck-item-price">${escapeHtml(formatMoney(item.cents / 100))}</span>`)}
    <button type="button" data-action="remove-item" data-barcode="${escapeHtml(item.barcode)}" aria-label="Quitar ${escapeHtml(item.product_name)}, etiqueta ${item.position}"><span aria-hidden="true">×</span></button>
  </article>`;
}

function productPriceMarkup({ item, count, price }) {
  const restore = `Restablecer precio de ${item.product_name} a ${formatPrice(item.unit_price)}`;
  return `<div class="truck-product-price">
    <span class="truck-item-copy">
      <strong>${escapeHtml(item.product_name)}</strong>
      <small>${count} ${count === 1 ? "etiqueta" : "etiquetas"} · ${priceModeLabel(item.price_mode)}</small>
    </span>
    ${priceButton(item, price, `<strong>${escapeHtml(formatPrice(price ?? item.unit_price))}</strong>`)}
    ${price !== undefined ? `<button type="button" class="pr-action-button" data-action="restore-price" data-barcode="${item.barcode}" aria-label="${escapeHtml(restore)}" title="${escapeHtml(restore)}">
      <svg aria-hidden="true"><use href="#restoreIcon"/></svg><span>Restablecer</span>
    </button>` : ""}
  </div>`;
}

function renderLoadItems(index, reset = false) {
  const load = state.loads[index];
  if (!load) return;
  const hint = index === state.activeLoad ? "Escanea la primera etiqueta" : "Toca para seleccionar";
  showLoadPages[index](
    load.items.map((item, i) => ({
      ...item, position: i + 1, cents: itemCents(load, item), priceOverride: load.priceOverrides[item.product_id]
    })).reverse(),
    `<p class="truck-empty"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#scanIcon"/></svg><span>${hint}</span></p>`,
    { reset }
  );
}

function renderClients(reset = true) {
  if (!showClientPages) return;
  const query = String(elements.search.value || "").trim().toLocaleLowerCase("es");
  const clients = state.clients.filter((client) => !query || [client.name, client.document, client.phone]
    .some((value) => String(value || "").toLocaleLowerCase("es").includes(query)));
  showClientPages(
    clients,
    '<p class="truck-client-empty">No encontramos clientes activos.</p>',
    { reset }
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

function renderLoad(index, ready) {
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
  // Se puede cambiar de columna mientras el servidor verifica las lecturas anteriores.
  const busy = !ready || state.queue.length > 0;
  select.disabled = !ready;
  destinationButton.disabled = busy;
  clear.disabled = busy || !load.items.length;
  save.disabled = clear.disabled || state.printing;
  loadItems[index].querySelectorAll("button").forEach(button => { button.disabled = busy; });
  select.setAttribute("aria-pressed", String(selected));
  card.classList.toggle("is-active", selected);
  count.textContent = `${load.items.length} ${load.items.length === 1 ? "etiqueta" : "etiquetas"}`;
  destinationButton.querySelector("strong").textContent = destinationLabel(load);
  destinationButton.querySelector("small").textContent = load.truckReference || "Asignar cliente o placa";
  weight.textContent = formatWeight(totals.weight);
  amount.textContent = load.items.length ? formatMoney(totals.amount) : "—";
  if (!load.items.length) renderLoadItems(index);
}

function render() {
  const load = currentLoad();
  const ready = canScan();
  elements.target.textContent = load ? `Carga ${load.number}` : "una carga";
  elements.scanner.disabled = !ready;
  elements.keyboard.disabled = !ready;
  elements.reprint.disabled = !ready || !state.lastTicket || state.printing || state.queue.length > 0;
  loadCards.forEach((_, index) => renderLoad(index, ready));
  if (elements.destination.open) {
    const selected = { clientId: state.destinationClient };
    elements.chosen.textContent = `Destino · ${destinationLabel(selected)}`;
    elements.applyDestination.disabled = Boolean(selected.clientId && !selectedClient(selected));
  }
  if (elements.confirm.open) {
    elements.prices.inert = state.saving;
    elements.confirm.querySelectorAll("[data-close], #truckProceed").forEach(button => { button.disabled = state.saving; });
  }
}

function selectLoad(index, productName = "") {
  if (state.activeLoad !== index) elements.scanner.value = "";
  state.activeLoad = index;
  render();
  focusScanner();
  setMessage(productName
    ? `Carga ${index + 1} · ${productName}`
    : `Escanea para la carga ${index + 1}.`);
}

function scanDate(value, timeZone) {
  const date = new Date(value);
  if (!value || !Number.isFinite(date.getTime())) return "Sin fecha";
  const options = { dateStyle: "medium", timeStyle: "medium" };
  try {
    return date.toLocaleString("es-PE", { ...options, timeZone });
  } catch {
    return date.toLocaleString("es-PE", options);
  }
}

function branchLabel(branch) {
  return [branch?.name, branch?.code].filter(Boolean).join(" · ") || "Sin información";
}

function scanDetails({ barcode, ticket, reception_id, current_branch }) {
  const rows = [];
  if (ticket) {
    rows.push(["Ticket de recepción", [ticket.code, `N.º ${ticket.id}`].filter(Boolean).join(" · "), true]);
  } else if (reception_id) {
    rows.push(["N.º leído en el código", reception_id, true]);
  }
  rows.push(["Código de barras", barcode, true]);
  if (ticket) rows.push(["Sucursal de origen", branchLabel(ticket.branch), true]);
  rows.push(["Sucursal actual", branchLabel(current_branch || state.branch)]);

  if (ticket) {
    const timeZone = ticket.branch?.timezone || state.branch?.timezone;
    const dispatch = ticket.dispatch;
    const status = ticket.deleted_at ? "Eliminada" : dispatch ? "Despachada" : "Sin despachar";
    const source = ticket.weight_source === "MANUAL" ? "Manual" : "Balanza";
    rows.push(
      ["Producto", `${ticket.product_name}${ticket.product_active === false ? " (inactivo)" : ""}`],
      ["Peso recibido", formatWeight(ticket.weight_kg)],
      ["Fecha y hora de recepción", scanDate(ticket.received_at, timeZone)],
      ["Registrado por", ticket.creator_name || "Sin información"],
      ["Origen del peso", ticket.scale_reading_id ? `${source} · Lectura n.º ${ticket.scale_reading_id}` : source],
      ["Estado de la recepción", status]
    );
    if (ticket.deleted_at) rows.push(["Fecha de eliminación", scanDate(ticket.deleted_at, timeZone)]);
    if (dispatch) {
      rows.push(
        ["Ticket de despacho", dispatch.code, true],
        ["Fecha y hora de despacho", scanDate(dispatch.registered_at, timeZone)],
        ["Carga de salida", dispatch.list_number],
        ["Placa o referencia", dispatch.truck_reference || "Sin referencia"]
      );
    }
    if (ticket.unit_price != null && ticket.amount != null) {
      rows.push(
        ["Precio de catálogo", `${formatPrice(ticket.unit_price)} ${priceModeLabel(ticket.price_mode)}`],
        ["Importe según catálogo", formatMoney(ticket.amount)]
      );
    }
  }
  return rows.map(([label, value, highlight]) => `<div${highlight ? ' class="scan-highlight"' : ""}>
    <dt>${escapeHtml(label)}</dt><dd>${escapeHtml(value)}</dd></div>`).join("");
}

function reportScanIssue(loadIndex, barcode, message, details = {}) {
  state.scanIssues.push({ ...details, loadIndex, barcode, message });
  setMessage(`Carga ${loadIndex + 1} · ${message}`, "error");
}

// Termina las lecturas ya recibidas antes de mostrar los avisos, uno por uno.
function resumeScanner() {
  if (state.queue.length || document.querySelector("dialog[open]")) return;
  // Si la respuesta llega entre dos dígitos del siguiente código, deja terminar al lector.
  if (state.scanIssues.length && elements.scanner.value && Date.now() - lastDigitAt < SCANNER_PAUSE_MS) {
    window.setTimeout(resumeScanner, SCANNER_PAUSE_MS);
    return;
  }
  const issue = state.scanIssues.shift();
  if (!issue) {
    focusScanner();
    return;
  }
  elements.scanner.value = "";
  elements.scanTitle.textContent = `No se agregó a la carga ${issue.loadIndex + 1}`;
  elements.scanReason.textContent = issue.message;
  elements.scanDetails.innerHTML = scanDetails(issue);
  elements.scanContinue.textContent = state.scanIssues.length
    ? `Siguiente aviso (${state.scanIssues.length})`
    : "Volver al lector";
  elements.scanIssue.showModal();
  elements.scanDetails.parentElement.scrollTop = 0;
  render();
}

function enqueueBarcode(rawBarcode) {
  elements.scanner.value = "";
  if (!canScan()) return;
  const barcode = String(rawBarcode).trim();
  if (!/^\d{13}$/.test(barcode)) {
    reportScanIssue(state.activeLoad, barcode, "Código incompleto. Vuelve a escanear los 13 dígitos de la etiqueta.");
    resumeScanner();
    return;
  }
  const pending = state.queue.find(entry => !entry.blocked && entry.barcode === barcode);
  if (pending) {
    pending.repeats.add(state.activeLoad);
    setMessage(`Etiqueta repetida. Se está verificando para la carga ${pending.loadIndex + 1}.`, "error");
    return;
  }
  // Consultar también las etiquetas bloqueadas localmente para mostrar el ticket actualizado.
  const duplicate = state.loads.findIndex(load => load.items.some(item => item.barcode === barcode));
  const queued = state.queue.filter(entry => !entry.blocked && entry.loadIndex === state.activeLoad).length;
  let blocked = "";
  if (duplicate >= 0) {
    blocked = `Etiqueta repetida. Ya está en la carga ${duplicate + 1}.`;
  } else if (currentLoad().items.length + queued >= MAX_LABELS) {
    blocked = `La carga ${currentLoad().number} admite hasta ${MAX_LABELS} etiquetas.`;
  }

  state.queue.push({ barcode, loadIndex: state.activeLoad, blocked, repeats: new Set() });
  if (state.queue.length === 1) void processQueue();
  if (blocked) setMessage(blocked, "error");
}

async function processQueue() {
  if (!state.scanIssues.length) setMessage("Verificando etiqueta…");
  render();
  while (state.queue.length) {
    const { barcode, loadIndex, blocked, repeats } = state.queue[0];
    try {
      const response = await apiRequest(`${apiBase}/camiones/etiquetas/${barcode}`, { cache: "no-store" });
      if (!ownsStation()) return;
      const item = response?.data;
      if (item?.barcode !== barcode) throw new Error("El código recibido no coincide con la etiqueta.");
      if (blocked) {
        reportScanIssue(loadIndex, barcode, blocked, { ticket: item });
      } else {
        state.loads[loadIndex].items.push(normalizeItem(item));
        persist();
        renderLoadItems(loadIndex, true);
        if (!state.scanIssues.length) setMessage(`${item.product_name} · Carga ${loadIndex + 1}`, "success");
      }
      for (const index of repeats) {
        reportScanIssue(index, barcode, `Etiqueta repetida. Ya está en la carga ${loadIndex + 1}.`, { ticket: item });
      }
    } catch (error) {
      if (!ownsStation()) return;
      const details = error.data?.barcode === barcode ? error.data : {};
      const message = error instanceof TypeError
        ? "No se pudo verificar el ticket. Revisa la conexión y vuelve a escanear."
        : errorMessage(error, "No se pudo verificar el ticket. Vuelve a escanear.");
      for (const index of new Set([loadIndex, ...repeats])) {
        reportScanIssue(index, barcode, [blocked, message].filter(Boolean).join(" "), details);
      }
    } finally {
      state.queue.shift();
      render();
    }
  }
  resumeScanner();
}

function openDestination(index) {
  const load = state.loads[index];
  elements.scanner.value = "";
  state.destinationLoad = index;
  state.destinationClient = load.clientId;
  elements.destinationTitle.textContent = `Destino de la carga ${load.number}`;
  elements.reference.value = load.truckReference || "";
  elements.search.value = "";
  elements.public.setAttribute("aria-pressed", String(!state.destinationClient));
  elements.destination.showModal();
  renderClients();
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
  selectLoad(index);
  setMessage(`Carga ${load.number} · ${destinationLabel(load)}`, "success");
}

function editPrice(index, button) {
  const load = state.loads[index];
  const item = load.items.find(row => row.barcode === button.dataset.barcode);
  if (!item?.product_id || state.saving || state.queue.length || !ownsStation()) return;
  const editor = { index, item };
  if (button.dataset.action === "restore-price") {
    applyPrice(editor, item.unit_price);
    return;
  }
  state.priceEditor = editor;
  elements.scanner.value = "";
  const rows = load.items.filter(row => row.product_id === item.product_id);
  // Hasta la etiqueta más liviana debe sumar al menos un centavo al redondear.
  const minGrams = item.price_mode === "POR_KG" ? Math.min(...rows.map(row => Math.round(row.weight_kg * 1000))) : 1000;
  const input = elements.unitPrice;
  input.min = String(Math.ceil(50000 / minGrams) / 10000);
  input.value = String(load.priceOverrides[item.product_id] ?? item.unit_price);
  input.dataset.pddKeypadLabel = item.product_name;
  input.dataset.pddKeypadValueLabel = `Precio ${priceModeLabel(item.price_mode)} (${currencyLabel(state.currency)})`;
  input.dataset.pddKeypadHint = `Se aplica a ${rows.length} ${rows.length === 1 ? "etiqueta" : "etiquetas"} de la carga ${load.number} · Catálogo ${formatPrice(item.unit_price)}`;
  numericKeypad.open(input);
}

function applyPrice({ index, item }, price) {
  const load = state.loads[index];
  if (state.saving || !ownsStation() || !load.items.includes(item)) return;
  if (price === item.unit_price) delete load.priceOverrides[item.product_id];
  else load.priceOverrides[item.product_id] = price;
  persist();
  renderLoadItems(index);
  if (elements.confirm.open) renderReview(load, false);
  render();
  setMessage(`Carga ${load.number} · ${item.product_name} · ${formatPrice(price)} ${priceModeLabel(item.price_mode)}`, "success");
}

function renderReview(load, reset = true) {
  const clearing = state.pendingAction.action === "clear";
  const totals = loadTotals(load);
  elements.summary.innerHTML = `<span><b>${load.items.length}</b>${load.items.length === 1 ? "Etiqueta" : "Etiquetas"}</span>
    <span><b>${escapeHtml(formatWeight(totals.weight))}</b>Peso</span>
    <span><b>${escapeHtml(formatMoney(totals.amount))}</b>Importe</span>`;
  elements.prompt.classList.remove("is-error");
  elements.prompt.textContent = clearing
    ? "Se quitarán las etiquetas y el destino de esta carga. Podrás volver a escanearlas."
    : "Se registrará el despacho y se imprimirá el ticket mayorista.";
  elements.prices.hidden = clearing;
  if (!clearing) {
    const products = productPrices(load);
    elements.priceList.style.setProperty("--price-count", products.length);
    showPricePages(products, "", { reset });
  }
}

function openConfirmation(index, action) {
  const load = state.loads[index];
  if (!load.items.length || (action === "save" && state.printing)) return;
  const clearing = action === "clear";
  state.pendingAction = { index, action };
  elements.scanner.value = "";
  elements.confirmTitle.textContent = `${clearing ? "Vaciar" : "Confirmar"} carga ${load.number}`;
  elements.recipient.textContent = destinationLabel(load);
  elements.plate.textContent = load.truckReference || "Sin placa o referencia";
  elements.proceed.classList.toggle("is-danger", clearing);
  elements.proceed.textContent = clearing ? "Vaciar carga" : "Confirmar e imprimir";
  elements.confirm.showModal();
  renderReview(load);
  render();
}

function resetLoad(index) {
  state.loads[index] = createLoad(index + 1);
  persist();
}

function printTicket(ticket) {
  if (state.printing || !ownsStation()) return;
  state.lastTicket = ticket;
  state.printing = true;
  render();
  function finish(error) {
    state.printing = false;
    render();
    focusScanner();
    if (error) {
      setMessage(`Ticket ${ticket.code} guardado. ${error.message || "Vuelve a imprimirlo."}`, "error");
    } else {
      setMessage(`Ticket ${ticket.code} listo para el camión.`, "success");
    }
  }
  try {
    printProductDispatchTicket(ticket, {
      focus: false,
      timezone: state.branch?.timezone,
      currency: state.currency,
      onAfterPrint: focusScanner,
      onSuccess: () => finish(),
      onError: finish
    });
  } catch (error) {
    finish(error);
  }
}

async function confirmAction() {
  if (!state.pendingAction || state.saving || state.queue.length || !ownsStation()) return;
  const { index, action } = state.pendingAction;
  const load = state.loads[index];
  if (!load.items.length) return;
  if (action === "clear") {
    resetLoad(index);
    elements.confirm.close();
    setMessage(`Carga ${load.number} vaciada.`);
    return;
  }
  const invalid = load.items.find(item => itemCents(load, item) < 1);
  if (invalid) {
    elements.prompt.classList.add("is-error");
    elements.prompt.textContent = `Ajusta el precio de ${invalid.product_name}. Cada etiqueta debe sumar al menos 0.01.`;
    return;
  }
  state.saving = true;
  elements.prompt.classList.remove("is-error");
  elements.prompt.textContent = `Guardando la carga ${load.number}…`;
  render();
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
  const overrides = Object.entries(load.priceOverrides);
  if (overrides.length) {
    payload.price_overrides = overrides.map(([id, price]) => ({
      product_id: Number(id), unit_price: price.toFixed(4)
    }));
  }
  try {
    const response = await apiRequest(`${apiBase}/camiones/tickets`, {
      method: "POST",
      body: JSON.stringify(payload)
    });
    if (!ownsStation()) return;
    const ticket = response?.data;
    if (!ticket?.id || ticket.station !== 3 || ticket.dispatch_type !== "CAMIONES"
        || ticket.draft_id !== payload.draft_id || ticket.list_number !== payload.list_number
        || (ticket.client?.id ?? null) !== payload.client_id
        || ticket.weighings?.length !== payload.items.length
        || !load.items.every((item, i) => {
          const line = ticket.weighings[i];
          const price = load.priceOverrides[item.product_id];
          return item.barcode === line?.barcode && (price === undefined
            || (Number(line.unit_price) === price && Math.round(line.amount * 100) === itemCents(load, item)));
        })) {
      throw new Error("El ticket recibido no coincide con la carga. Verifica el historial antes de reintentar.");
    }
    resetLoad(index);
    elements.confirm.close();
    setMessage(`Carga ${load.number} guardada como ${ticket.code}. Preparando ticket…`, "success");
    printTicket(ticket);
  } catch (error) {
    const message = errorMessage(error, "No se pudo guardar la carga.");
    elements.prompt.classList.add("is-error");
    elements.prompt.textContent = message;
    setMessage(message, "error");
  } finally {
    state.saving = false;
    render();
  }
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

function bindScanner() {
  elements.scanner.addEventListener("input", () => {
    const digits = elements.scanner.value.replace(/\D/g, "");
    elements.scanner.value = digits;
    lastDigitAt = Date.now();
    if (digits.length >= 13) enqueueBarcode(digits);
  });

  // Un lector USB emula un teclado. También se reciben dígitos si el último
  // toque dejó el foco en un botón. Los diálogos usan sus propios teclados.
  document.addEventListener("keydown", (event) => {
    if (event.defaultPrevented || event.ctrlKey || event.altKey || event.metaKey
        || elements.scanner.disabled || document.querySelector("dialog[open]")) return;
    const scanner = elements.scanner;
    if (/^\d$/.test(event.key)) {
      event.preventDefault();
      focusScanner();
      lastDigitAt = Date.now();
      scanner.value += event.key;
      if (scanner.value.length === 13) enqueueBarcode(scanner.value);
    } else if (event.key === "Enter" || event.key === "Tab") {
      // Consumir el sufijo inmediato del lector sin impedir la navegación por Tab.
      if (!scanner.value && Date.now() - lastDigitAt > SCANNER_PAUSE_MS) return;
      event.preventDefault();
      if (scanner.value) enqueueBarcode(scanner.value);
    } else if (event.target === scanner && ["Backspace", "Delete", "Escape"].includes(event.key)) {
      event.preventDefault();
      scanner.value = event.key === "Backspace" ? scanner.value.slice(0, -1) : "";
    }
  });
  elements.keyboard.addEventListener("click", () => {
    elements.digits.value = elements.scanner.value;
    elements.scanner.value = "";
    numericKeypad.open(elements.digits);
  });
  // Un lector USB también escribe en el teclado de precios. Descartar sus 13
  // dígitos antes de que el Enter del lector confirme un precio truncado.
  const keypad = document.querySelector("#pddNumericKeypad");
  let priceDigits = 0;
  let lastPriceDigitAt = 0;
  keypad.addEventListener("keydown", (event) => {
    if (!state.priceEditor) return;
    const suffix = priceDigits >= 13 && ["Enter", "Tab"].includes(event.key);
    if (/^\d$/.test(event.key)) {
      if (event.timeStamp - lastPriceDigitAt > 500) priceDigits = 0;
      lastPriceDigitAt = event.timeStamp;
      priceDigits++;
    } else {
      priceDigits = 0;
    }
    if (priceDigits < 13 && !suffix) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    if (priceDigits !== 13) return;
    numericKeypad.open(elements.unitPrice);
    document.querySelector("#pddNumericKeypadMessage").textContent = "Lectura ignorada. Cierra el teclado para escanear.";
  }, true);
  keypad.addEventListener("click", () => { priceDigits = 0; });
  keypad.addEventListener("close", () => {
    priceDigits = 0;
    state.priceEditor = null;
    resumeScanner();
  });
}

function bindEvents() {
  loadCards.forEach((card, index) => {
    card.addEventListener("click", (event) => {
      if (!canScan()) return;
      const button = event.target.closest("button");
      if (event.target.closest(".pr-pages")) {
        if (event.detail) focusScanner();
        return;
      }
      const action = button?.dataset.action;
      if (!button || action === "select") {
        const row = event.target.closest(".truck-item");
        selectLoad(index, row?.querySelector(".truck-item-copy strong")?.textContent);
        return;
      }
      if (button.disabled || state.queue.length) return;
      if (action === "destination") {
        openDestination(index);
      } else if (action === "save" || action === "clear") {
        openConfirmation(index, action);
      } else if (action === "edit-price") {
        editPrice(index, button);
      } else if (action === "remove-item") {
        const load = state.loads[index];
        const removed = load.items.find(item => item.barcode === button.dataset.barcode);
        load.items = load.items.filter(item => item.barcode !== button.dataset.barcode);
        if (removed && !load.items.some(item => item.product_id === removed.product_id)) {
          delete load.priceOverrides[removed.product_id];
        }
        persist();
        renderLoadItems(index);
        render();
        focusScanner();
        setMessage(`Etiqueta retirada de la carga ${load.number}.`);
      }
    });
  });

  bindScanner();
  bindTextSize();
  elements.search.addEventListener("input", () => renderClients());
  elements.public.addEventListener("click", () => {
    state.destinationClient = null;
    elements.public.setAttribute("aria-pressed", "true");
    renderClients(false);
    render();
  });
  elements.clients.addEventListener("click", (event) => {
    const button = event.target.closest("[data-client-id]");
    if (!button) return;
    state.destinationClient = Number(button.dataset.clientId);
    elements.public.setAttribute("aria-pressed", "false");
    renderClients(false);
    render();
  });
  elements.applyDestination.addEventListener("click", applyDestination);
  elements.priceList.addEventListener("click", (event) => {
    const button = event.target.closest("button[data-action]");
    if (button && state.pendingAction?.action === "save") editPrice(state.pendingAction.index, button);
  });
  elements.proceed.addEventListener("click", () => void confirmAction());
  root.addEventListener("click", (event) => {
    const close = event.target.closest("[data-close]");
    if (close && !state.saving) close.closest("dialog")?.close();
  });
  elements.scanIssue.addEventListener("close", () => {
    render();
    resumeScanner();
  });
  elements.destination.addEventListener("close", () => {
    state.destinationLoad = null;
    render();
    resumeScanner();
  });
  elements.confirm.addEventListener("cancel", (event) => {
    if (state.saving) event.preventDefault();
  });
  elements.confirm.addEventListener("close", () => {
    state.pendingAction = null;
    render();
    resumeScanner();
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
    if (!catalog.branch?.id) throw new Error("No se pudo identificar la sucursal.");
    state.branch = catalog.branch;
    state.currency = String(catalog.currency || "PEN").toUpperCase();
    state.clients = Array.isArray(catalog.clients) ? catalog.clients : [];
    elements.branch.textContent = state.branch?.name || "Sucursal actual";
    state.storageKey = `sistema-pollos-product-truck-v1-${root.dataset.userId || "guest"}-${state.branch.id}`;
    restoreDrafts();
    state.loading = false;
    render();
    state.loads.forEach((load, index) => {
      if (load.items.length) renderLoadItems(index, true);
    });
    startClock(state.branch.timezone);
    setMessage("Toca una carga y escanea las etiquetas.", "success");
    focusScanner();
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
showPricePages = bindReceptionPager(elements.priceList, productPriceMarkup);
bindEvents();
state.stationOwner = await claimDispatchStation("productos-camiones");
void load();
