import { apiRequest } from "./api-client.js";
import {
  createIdempotencyKey,
  errorMessage,
  escapeHtml,
  formatMoney,
  initFinanceAccess,
  markFinanceAccessReady,
  setMessage
} from "./finanzas-common.js";

const byId = (id) => document.getElementById(id);
const elements = {
  account: byId("cashRegisterAccount"),
  saveDefault: byId("cashRegisterSaveDefault"),
  date: byId("cashRegisterDate"),
  liveStatus: byId("cashRegisterLiveStatus"),
  configMessage: byId("cashRegisterConfigMessage"),
  income: byId("cashRegisterIncome"),
  accountIncome: byId("cashRegisterAccountIncome"),
  collectionsByCollector: byId("cashRegisterCollectionsByCollector"),
  expense: byId("cashRegisterExpense"),
  net: byId("cashRegisterNet"),
  currentBalance: byId("cashRegisterCurrentBalance"),
  refresh: byId("cashRegisterRefresh"),
  listMessage: byId("cashRegisterListMessage"),
  list: byId("cashRegisterList"),
  add: byId("cashRegisterAdd"),
  dialog: byId("cashRegisterDialog"),
  form: byId("cashRegisterForm"),
  dialogEyebrow: byId("cashRegisterDialogEyebrow"),
  dialogTitle: byId("cashRegisterDialogTitle"),
  movementId: byId("cashRegisterMovementId"),
  direction: byId("cashRegisterDirection"),
  movementDate: byId("cashRegisterMovementDate"),
  amount: byId("cashRegisterAmount"),
  currencyPrefix: byId("cashRegisterCurrencyPrefix"),
  counterpartLabel: byId("cashRegisterCounterpartLabel"),
  counterpartType: byId("cashRegisterCounterpartType"),
  clientField: byId("cashRegisterClientField"),
  clientSearch: byId("cashRegisterClientSearch"),
  clientId: byId("cashRegisterClientId"),
  clientSuggestions: byId("cashRegisterClientSuggestions"),
  selectedClient: byId("cashRegisterSelectedClient"),
  stationField: byId("cashRegisterStationField"),
  station: byId("cashRegisterStation"),
  legacyStation: byId("cashRegisterLegacyStation"),
  clientAccountField: byId("cashRegisterClientAccountField"),
  clientAccount: byId("cashRegisterClientAccount"),
  legacyAccount: byId("cashRegisterLegacyAccount"),
  publicBalance: byId("cashRegisterPublicBalance"),
  otherCashField: byId("cashRegisterOtherCashField"),
  otherCashLabel: byId("cashRegisterOtherCashLabel"),
  otherCash: byId("cashRegisterOtherCash"),
  detail: byId("cashRegisterDetail"),
  formMessage: byId("cashRegisterFormMessage"),
  submit: byId("cashRegisterSubmit")
};

const canManage = document.body.dataset.canManageCash === "1";
const canReverse = document.body.dataset.canReverseCash === "1";
const POLL_INTERVAL = 3000;
const STORAGE_PREFIX = "sistema-pollos:finanzas:caja-efectivo:v1";
const EXPENSE_DESTINATION_LABELS = {
  ADMINISTRATIVO: "Administrativo",
  TRANSPORTE: "Transporte",
  DEPOSITO: "Depósito"
};
const channel = "BroadcastChannel" in window
  ? new BroadcastChannel("sistema-pollos-caja-efectivo")
  : null;

const state = {
  companyId: null,
  timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || "America/Lima",
  cashRegisters: [],
  clients: [],
  records: new Map(),
  loadPromise: null,
  pollingTimer: null,
  pendingKey: null,
  editingRecord: null,
  balanceRequest: 0,
  selectedClientId: null,
  activeSuggestion: -1,
  suggestionClients: [],
  saving: false,
  deletingId: null,
  receivingCollectionId: null,
  receivingCollectionValue: null,
  ledgerContentSignature: null
};

function storageKey() {
  return `${STORAGE_PREFIX}:${state.companyId || "empresa"}`;
}

function normalizedSearch(value) {
  return String(value || "")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLocaleLowerCase("es")
    .trim();
}

function dateParts(date = new Date(), includeTime = false) {
  const options = {
    timeZone: state.timezone,
    year: "numeric",
    month: "2-digit",
    day: "2-digit"
  };
  if (includeTime) {
    options.hour = "2-digit";
    options.minute = "2-digit";
    options.hourCycle = "h23";
  }
  const parts = new Intl.DateTimeFormat("en-CA", options)
    .formatToParts(date)
    .reduce((result, part) => ({ ...result, [part.type]: part.value }), {});
  const day = `${parts.year}-${parts.month}-${parts.day}`;
  return includeTime ? `${day}T${parts.hour}:${parts.minute}` : day;
}

function dateTimeInput(value = new Date()) {
  const date = value instanceof Date ? value : new Date(value);
  return Number.isNaN(date.getTime()) ? "" : dateParts(date, true);
}

function dateTimeInputForFilteredDay(day, value = new Date()) {
  const currentDateTime = dateTimeInput(value);
  if (!currentDateTime || !/^\d{4}-\d{2}-\d{2}$/.test(day)) return currentDateTime;
  return `${day}${currentDateTime.slice(10)}`;
}

function formatMovementTime(value) {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return String(value || "");
  return new Intl.DateTimeFormat("es-PE", {
    timeZone: state.timezone,
    hour: "2-digit",
    minute: "2-digit",
    day: "2-digit",
    month: "short"
  }).format(date);
}

function currencyPrefix(currency) {
  return currency === "USD" ? "$" : "S/";
}

function selectedCashRegister() {
  return state.cashRegisters.find((account) => String(account.id) === elements.account.value) || null;
}

function cashRegisterLabel(account) {
  const entity = account.entidad?.nombre_comercial || account.entidad?.razon_social;
  return entity ? `${account.alias} · ${entity} · ${account.moneda}` : `${account.alias} · ${account.moneda}`;
}

function readDefaultCashRegister() {
  try {
    const stored = JSON.parse(localStorage.getItem(storageKey()) || "null");
    const id = Number(stored?.cashRegisterId || 0);
    return state.cashRegisters.some((account) => Number(account.id) === id) ? String(id) : "";
  } catch {
    try {
      localStorage.removeItem(storageKey());
    } catch {
      // El navegador puede bloquear el almacenamiento; la vista sigue funcionando.
    }
    return "";
  }
}

function saveDefaultCashRegister() {
  const account = selectedCashRegister();
  if (!account) {
    setMessage(elements.configMessage, "Selecciona una caja antes de guardarla.", "error");
    return;
  }
  try {
    localStorage.setItem(storageKey(), JSON.stringify({ cashRegisterId: Number(account.id) }));
    setMessage(elements.configMessage, `${account.alias} quedó como caja predeterminada en este equipo.`, "success");
  } catch {
    setMessage(elements.configMessage, "El navegador no permitió guardar esta preferencia.", "error");
  }
}

function fillCashRegisters() {
  const previous = elements.account.value;
  elements.account.innerHTML = state.cashRegisters.length
    ? `<option value="">Selecciona una caja</option>${state.cashRegisters.map((account) =>
      `<option value="${account.id}">${escapeHtml(cashRegisterLabel(account))}</option>`
    ).join("")}`
    : '<option value="">No hay cajas activas configuradas</option>';

  const saved = readDefaultCashRegister();
  const validPrevious = state.cashRegisters.some((account) => String(account.id) === String(previous));
  elements.account.value = saved || (validPrevious ? previous : String(state.cashRegisters[0]?.id || ""));
  elements.saveDefault.disabled = !state.cashRegisters.length;
  elements.add.disabled = !state.cashRegisters.length || !canManage;
  elements.refresh.disabled = !state.cashRegisters.length;
  updateCurrency();
}

function updateCurrency() {
  const currency = selectedCashRegister()?.moneda || "PEN";
  elements.currencyPrefix.textContent = currencyPrefix(currency);
}

function accountIncomeText(income, fallbackCurrency) {
  if (!Array.isArray(income) || !income.length) return formatMoney(0, fallbackCurrency);
  return income.map((item) => {
    const currency = item?.moneda === "USD" ? "USD" : "PEN";
    return formatMoney(item?.importe || 0, currency);
  }).join(" · ");
}

function resetSummary() {
  const currency = selectedCashRegister()?.moneda || "PEN";
  elements.income.textContent = formatMoney(0, currency);
  elements.accountIncome.textContent = accountIncomeText([], currency);
  elements.collectionsByCollector.innerHTML = '<li class="is-empty">Sin deuda pendiente hasta la fecha seleccionada</li>';
  elements.expense.textContent = formatMoney(0, currency);
  elements.net.textContent = formatMoney(0, currency);
  elements.currentBalance.textContent = formatMoney(0, currency);
  elements.currentBalance.classList.remove("is-negative");
}

function counterpartDescription(record) {
  const counterpart = record.contraparte || {};
  if (record.estacion_minorista || counterpart.tipo === "CLIENTE") {
    const station = record.estacion_minorista ? `Despacho minorista ${record.estacion_minorista}` : null;
    const account = { GENERAL: "General (sin pavo)", PAVO: "Pavo" }[record.cuenta_cliente];
    return [counterpart.nombre, station, account, counterpart.documento].filter(Boolean).join(" · ");
  }
  if (["PROVEEDOR", "COBRANZA", "GASTO_EMPRESA"].includes(counterpart.tipo)) {
    return counterpart.documento
      ? `${counterpart.nombre} · ${counterpart.documento}`
      : counterpart.nombre;
  }
  if (["OTRA_CAJA", "CUENTA"].includes(counterpart.tipo)) {
    return counterpart.entidad
      ? `${counterpart.nombre} · ${counterpart.entidad}`
      : counterpart.nombre;
  }
  if (record.direccion === "EGRESO" && EXPENSE_DESTINATION_LABELS[record.contraparte_tipo]) {
    return EXPENSE_DESTINATION_LABELS[record.contraparte_tipo];
  }
  return counterpart.nombre || (record.direccion === "INGRESO" ? "Otro origen" : "Otro destino");
}

function ledgerKey(record) {
  if (record.row_key) return String(record.row_key);
  if (record.movimiento_caja_id) return `caja:${record.movimiento_caja_id}`;
  return `pago:${record.pago_id || record.id}`;
}

function traceDescription(record) {
  const trace = record.trazabilidad || {};
  const payment = trace.pago || {};
  const collection = trace.cobranza || record.cobranza;
  if (collection) {
    const collectionRole = {
      DETALLE_INICIAL: "detalle inicial",
      DETALLE_REASIGNADO: "detalle identificado",
      PENDIENTE_INICIAL: "saldo pendiente inicial",
      PENDIENTE_REASIGNADO: "saldo pendiente actualizado"
    }[collection.rol_pago] || "movimiento de cobranza";
    return [
      `Origen: Cobranza ${collection.codigo || `#${collection.id}`}`,
      collection.asignacion?.id
        ? `${collectionRole} · asignación #${collection.asignacion.id}`
        : collectionRole,
      collection.referencia ? `ref. ${collection.referencia}` : "",
      collection.cobrador?.nombre ? `cobrador ${collection.cobrador.nombre}` : "",
      payment.codigo ? `asiento ${payment.codigo}` : ""
    ].filter(Boolean).join(" · ");
  }

  const origin = trace.origen || record.origen || {};
  const originLabel = {
    CAJA_EFECTIVO: "Registro manual de caja",
    GASTO_EMPRESA: "Gasto de empresa",
    COMPRA: "Compra",
    MOVIMIENTO_FINANCIERO: "Movimiento financiero"
  }[origin.tipo] || "Movimiento financiero";
  return [
    `Origen: ${originLabel}`,
    origin.codigo || payment.codigo || "",
    origin.referencia ? `ref. ${origin.referencia}` : ""
  ].filter(Boolean).join(" · ");
}

function traceMarkup(record) {
  const description = escapeHtml(traceDescription(record));
  const url = String(record.origen?.url || "");
  if (url.startsWith("/") && !url.startsWith("//")) {
    return `<a class="fin-cash-item-trace" href="${escapeHtml(url)}" title="Abrir operacion de origen">${description}</a>`;
  }

  return `<span class="fin-cash-item-trace">${description}</span>`;
}

function shouldRenderCollectionReceipt(record, renderedCollections) {
  const collectionId = Number(record.cobranza?.id || 0);
  if (!collectionId || renderedCollections.has(collectionId)) return false;
  renderedCollections.add(collectionId);
  return true;
}

function collectionReceiptMarkup(record, renderedCollections) {
  const collection = record.cobranza;
  const collectionId = Number(collection?.id || 0);
  if (!shouldRenderCollectionReceipt(record, renderedCollections)) return "";

  const receipt = collection.recepcion_caja || {};
  const updating = Number(state.receivingCollectionId) === collectionId;
  const received = updating
    ? state.receivingCollectionValue === true
    : receipt.recibido === true;
  const receivedTrace = [
    receipt.usuario?.nombre,
    receipt.fecha_hora ? formatMovementTime(receipt.fecha_hora) : ""
  ].filter(Boolean).join(" · ");
  const stateLabel = received
    ? `Dinero en caja${receivedTrace ? ` · ${receivedTrace}` : ""}`
    : receipt.estado === "SIN_CONFIRMAR"
      ? "Recepción sin confirmar"
      : `Entrega física pendiente${receivedTrace ? ` · ${receivedTrace}` : ""}`;
  const disabled = !canManage || receipt.puede_actualizar === false || updating;
  const collectorId = Number(collection?.cobrador?.id || 0);

  return `<label class="fin-cash-received ${received ? "is-received" : "is-pending"}">
    <input
      type="checkbox"
      data-collection-cash-received="${collectionId}"
      data-collection-collector-id="${collectorId}"
      ${received ? "checked" : ""}
      ${disabled ? "disabled" : ""}
    >
    <span><b>Recibido</b><small>${updating ? "Guardando…" : escapeHtml(stateLabel)}</small></span>
  </label>`;
}

function collectionsByCollectorMarkup(collections, fallbackCurrency) {
  if (!Array.isArray(collections) || !collections.length) {
    return '<li class="is-empty">Sin deuda pendiente hasta la fecha seleccionada</li>';
  }

  return collections.map((item) => {
    const currency = item.moneda || fallbackCurrency;
    const vouchers = Number(item.cobranzas_count || 0);
    const pending = Number(item.importe_pendiente || 0);
    const unconfirmed = Number(item.importe_sin_confirmar || 0);
    const debt = item.importe_adeudado ?? pending + unconfirmed;
    const oldestDate = String(item.fecha_pendiente_mas_antigua || "");
    const dateMatch = oldestDate.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    const dateLabel = dateMatch ? `${dateMatch[3]}/${dateMatch[2]}/${dateMatch[1]}` : "";
    const collectorId = Number(item.cobrador?.id || 0);
    const collectorName = item.cobrador?.nombre || "Cobrador";
    const unknownCopy = unconfirmed > 0
      ? `<small>Incluye ${escapeHtml(formatMoney(item.importe_sin_confirmar, currency))} históricos sin confirmar</small>`
      : "";
    const openDate = dateMatch
      ? `<button class="fin-cash-collector-open" type="button" data-open-collection-date="${oldestDate}" data-open-collection-collector="${collectorId}" aria-label="Ver cobranzas pendientes de ${escapeHtml(collectorName)} del ${dateLabel}">Ver ${dateLabel}</button>`
      : "";

    return `<li>
      <span><b>${escapeHtml(collectorName)}</b><small>${vouchers} cobranza${vouchers === 1 ? "" : "s"} pendiente${vouchers === 1 ? "" : "s"}${dateLabel ? ` · desde ${dateLabel}` : ""}</small></span>
      <span><em>Debe entregar ${escapeHtml(formatMoney(debt, currency))}</em>${unknownCopy}${openDate}</span>
    </li>`;
  }).join("");
}

async function openPendingCollectionDate(button) {
  const date = String(button?.dataset.openCollectionDate || "");
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return;

  const collectorId = Number(button.dataset.openCollectionCollector || 0);
  elements.date.value = date;
  setMessage(elements.listMessage, "Mostrando las cobranzas pendientes de la fecha indicada…");
  await reloadLedgerAfterMutation();
  const receiptInput = collectorId
    ? elements.list.querySelector(`[data-collection-collector-id="${collectorId}"]`)
    : null;
  if (receiptInput) receiptInput.focus();
  elements.list.scrollIntoView({ block: "start" });
}

function renderLedger(records) {
  state.records = new Map(records.map((record) => [ledgerKey(record), record]));
  if (!records.length) {
    elements.list.innerHTML = '<li class="fin-cash-empty">No hay ingresos ni gastos registrados para esta caja en el día seleccionado.</li>';
    return;
  }

  const renderedCollections = new Set();
  elements.list.innerHTML = records.map((record) => {
    const key = ledgerKey(record);
    const income = record.direccion === "INGRESO";
    const sign = income ? "+" : "−";
    const edit = canManage && record.puede_editar && record.movimiento_caja_id
      ? `<button class="fin-btn fin-btn-ghost fin-btn-small" type="button" data-edit-cash="${escapeHtml(key)}">Editar</button>`
      : "";
    const deleting = state.deletingId === key;
    const code = record.codigo || record.movimiento_codigo || `#${record.pago_id || record.id}`;
    const remove = canReverse && record.puede_anular && record.movimiento_caja_id
      ? `<button
          class="fin-btn fin-btn-danger fin-btn-small"
          type="button"
          data-delete-cash="${escapeHtml(key)}"
          aria-haspopup="dialog"
          aria-label="Eliminar movimiento ${escapeHtml(code)}"
          ${deleting ? 'disabled aria-busy="true"' : ""}
        >${deleting ? "Eliminando…" : "Eliminar"}</button>`
      : "";
    const receipt = collectionReceiptMarkup(record, renderedCollections);
    const receiptState = record.cobranza?.recepcion_caja?.estado || "";
    return `<li class="fin-cash-item ${income ? "is-income" : "is-expense"} ${receiptState === "RECIBIDO" ? "is-collection-received" : receiptState ? "is-collection-pending" : ""}">
      <span class="fin-cash-direction" aria-hidden="true">${sign}</span>
      <span class="fin-cash-item-copy">
        <h3 class="fin-cash-item-title">${escapeHtml(record.detalle)}</h3>
        <span class="fin-cash-item-counterpart">${escapeHtml(counterpartDescription(record))}</span>
        ${traceMarkup(record)}
        <small>${escapeHtml(formatMovementTime(record.fecha_hora))} · ${escapeHtml(code)}${record.creado_por ? ` · ${escapeHtml(record.creado_por)}` : ""}</small>
      </span>
      <strong class="fin-cash-amount">${sign}${escapeHtml(formatMoney(record.importe, record.moneda))}</strong>
      <span class="fin-cash-item-action">${receipt}${edit}${remove}</span>
    </li>`;
  }).join("");
}

function applySummary(summary = {}) {
  const currency = summary.moneda || selectedCashRegister()?.moneda || "PEN";
  elements.income.textContent = formatMoney(summary.ingresos || 0, currency);
  elements.accountIncome.textContent = accountIncomeText(summary.ingresos_cuentas, currency);
  elements.collectionsByCollector.innerHTML = collectionsByCollectorMarkup(
    summary.cobranzas_por_cobrador,
    currency
  );
  elements.expense.textContent = formatMoney(summary.egresos || 0, currency);
  elements.net.textContent = formatMoney(summary.total || 0, currency);
  elements.net.classList.toggle("is-negative", Number(summary.total || 0) < 0);
  elements.currentBalance.textContent = formatMoney(summary.saldo_actual_caja || 0, currency);
  elements.currentBalance.classList.toggle("is-negative", Number(summary.saldo_actual_caja || 0) < 0);
}

async function loadCatalog() {
  const response = await apiRequest("/finanzas/caja-efectivo/catalogo");
  const catalog = response?.data || {};
  state.companyId = Number(catalog.empresa_id || 0) || null;
  state.timezone = catalog.timezone || state.timezone;
  state.cashRegisters = Array.isArray(catalog.cajas) ? catalog.cajas : [];
  state.clients = Array.isArray(catalog.clientes) ? catalog.clientes : [];
  if (!elements.date.value) elements.date.value = dateParts();
  fillCashRegisters();
  markFinanceAccessReady();

  if (!state.cashRegisters.length) {
    setMessage(elements.configMessage, "Primero crea una cuenta propia de tipo Caja en Empresas y cuentas.", "error");
  } else if (!canManage) {
    setMessage(elements.configMessage, "Puedes consultar la caja, pero no tienes permiso para registrar ajustes de efectivo.");
  }
}

async function loadLedger({ silent = false } = {}) {
  if (state.loadPromise) return state.loadPromise;
  const accountId = Number(elements.account.value || 0);
  const date = elements.date.value;
  if (!accountId || !date) {
    state.ledgerContentSignature = null;
    resetSummary();
    renderLedger([]);
    setMessage(elements.listMessage, "Selecciona una caja y una fecha para consultar los movimientos.");
    return null;
  }

  const requestSignature = `${accountId}:${date}`;
  if (!silent) setMessage(elements.listMessage, "Actualizando movimientos de efectivo…");
  state.loadPromise = (async () => {
    try {
      const params = new URLSearchParams({ caja_id: String(accountId), fecha: date });
      const response = await apiRequest(`/finanzas/caja-efectivo?${params}`);
      if (`${elements.account.value}:${elements.date.value}` !== requestSignature) return;
      const records = Array.isArray(response?.data) ? response.data : [];
      const summary = response?.resumen || {};
      const contentSignature = JSON.stringify({ records, summary });
      if (!silent || contentSignature !== state.ledgerContentSignature) {
        renderLedger(records);
        applySummary(summary);
        state.ledgerContentSignature = contentSignature;
      }
      const updatedAt = response?.meta?.actualizado_en;
      elements.liveStatus.textContent = updatedAt
        ? `Actualización automática activa · ${formatMovementTime(updatedAt)}`
        : "Actualización automática activa";
      setMessage(
        elements.listMessage,
        `${records.length} movimiento${records.length === 1 ? "" : "s"} en el día seleccionado.`,
      );
      markFinanceAccessReady();
    } catch (error) {
      if (`${elements.account.value}:${elements.date.value}` !== requestSignature) return;
      elements.liveStatus.textContent = "Intentando recuperar la actualización automática…";
      if (!silent) setMessage(elements.listMessage, errorMessage(error, "No se pudo cargar la caja."), "error");
    } finally {
      state.loadPromise = null;
    }
  })();

  return state.loadPromise;
}

async function reloadLedgerAfterMutation() {
  const pendingLoad = state.loadPromise;
  if (pendingLoad) await pendingLoad;
  return loadLedger();
}

function schedulePolling() {
  window.clearTimeout(state.pollingTimer);
  state.pollingTimer = window.setTimeout(async () => {
    if (!document.hidden && elements.account.value) await loadLedger({ silent: true });
    schedulePolling();
  }, POLL_INTERVAL);
}

async function loadApplication() {
  await loadCatalog();
  await loadLedger();
  schedulePolling();
}

function fillOtherCashRegisters(selected = "") {
  const current = selectedCashRegister();
  const options = state.cashRegisters.filter((account) =>
    String(account.id) !== String(current?.id)
      && account.moneda === current?.moneda
  );
  elements.otherCash.innerHTML = `<option value="">Selecciona la otra caja</option>${options.map((account) =>
    `<option value="${account.id}">${escapeHtml(cashRegisterLabel(account))}</option>`
  ).join("")}`;
  elements.otherCash.value = String(selected || "");
}

function counterpartOptions() {
  const income = elements.direction.value === "INGRESO";
  const current = elements.counterpartType.value;
  const options = income
    ? [
        ["CLIENTE", "De un cliente"],
        ["OTRA_CAJA", "De otra caja"],
        ["OTRO", "Otro origen"]
      ]
    : [
        ["ADMINISTRATIVO", "Administrativo"],
        ["TRANSPORTE", "Transporte"],
        ["DEPOSITO", "Depósito"],
        ["OTRA_CAJA", "Otra caja"]
      ];
  elements.counterpartType.innerHTML = options.map(([value, label]) =>
    `<option value="${value}">${label}</option>`
  ).join("");
  elements.counterpartType.value = options.some(([value]) => value === current)
    ? current
    : options[0][0];
}

function updateConditionalFields() {
  const income = elements.direction.value === "INGRESO";
  counterpartOptions();
  const type = elements.counterpartType.value;
  elements.counterpartLabel.innerHTML = `${income ? "¿De dónde viene el dinero?" : "Destino del gasto"} <b>*</b>`;
  elements.clientField.hidden = type !== "CLIENTE";
  elements.otherCashField.hidden = type !== "OTRA_CAJA";
  elements.otherCashLabel.innerHTML = `${income ? "Caja de origen" : "Caja de destino"} <b>*</b>`;
  if (type !== "CLIENTE") clearClient();
  if (type === "OTRA_CAJA") fillOtherCashRegisters(elements.otherCash.value);
}

function clientLabel(client) {
  return client.numero_documento
    ? `${client.nombre} · ${client.numero_documento}`
    : client.nombre;
}

function updateRetailStation(client) {
  const customerIncome = elements.direction.value === "INGRESO"
    && elements.counterpartType.value === "CLIENTE" && Boolean(client);
  const publicSale = customerIncome && client.venta_publico === true;
  const original = customerIncome && Number(state.editingRecord?.cliente?.id) === Number(client.id)
    ? state.editingRecord : null;
  const locked = Boolean(state.editingRecord) && !canReverse;
  elements.stationField.hidden = !publicSale;
  elements.station.disabled = !publicSale || locked;
  elements.legacyStation.hidden = !original || original.estacion_minorista != null;
  elements.station.value = original ? String(original.estacion_minorista ?? "") : "1";
  elements.clientAccountField.hidden = !customerIncome;
  elements.clientAccount.disabled = !customerIncome || locked;
  elements.legacyAccount.hidden = !original || original.cuenta_cliente != null;
  elements.clientAccount.required = elements.legacyAccount.hidden;
  elements.clientAccount.value = original ? (original.cuenta_cliente ?? "") : "GENERAL";
  state.balanceRequest++;
  elements.publicBalance.hidden = true;
}

async function loadPublicBalance() {
  const request = ++state.balanceRequest;
  const currency = selectedCashRegister()?.moneda;
  const visible = currency && !state.editingRecord && !elements.stationField.hidden && elements.station.value === "2";
  elements.publicBalance.hidden = !visible;
  if (!visible) return;

  const account = elements.clientAccount.value;
  const label = account === "PAVO" ? "Pavo" : "General (sin pavo)";
  elements.publicBalance.textContent = `Consultando saldo de ${label}…`;
  const params = new URLSearchParams({
    lado: "CXC", estacion_minorista: "2", cuenta_cliente: account, moneda: currency, per_page: "1"
  });
  try {
    const response = await apiRequest("/finanzas/cartera?" + params);
    if (request !== state.balanceRequest) return;
    const balance = Number(response.resumen?.saldo_publico);
    if (!Number.isFinite(balance)) throw new Error();
    const status = balance < 0 ? "Saldo a favor" : "Saldo por cobrar";
    elements.publicBalance.textContent = `${status} en ${label} · ${formatMoney(Math.abs(balance), currency)}`;
  } catch {
    if (request === state.balanceRequest) elements.publicBalance.textContent = "Saldo de Minorista 2 no disponible.";
  }
}

function clearClient() {
  state.selectedClientId = null;
  elements.clientId.value = "";
  if (elements.counterpartType.value !== "CLIENTE") elements.clientSearch.value = "";
  elements.selectedClient.textContent = "Selecciona el cliente que entregó el efectivo.";
  updateRetailStation(null);
  closeClientSuggestions();
}

function selectClient(client) {
  const changed = Number(state.selectedClientId) !== Number(client.id);
  state.selectedClientId = Number(client.id);
  elements.clientId.value = String(client.id);
  elements.clientSearch.value = clientLabel(client);
  elements.selectedClient.textContent = `Cliente seleccionado: ${clientLabel(client)}`;
  if (changed) updateRetailStation(client);
  closeClientSuggestions();
}

function matchingClients() {
  const query = normalizedSearch(elements.clientSearch.value);
  return state.clients.filter((client) =>
    !query || normalizedSearch(`${client.nombre} ${client.numero_documento || ""}`).includes(query)
  ).slice(0, 8);
}

function renderClientSuggestions() {
  state.suggestionClients = matchingClients();
  state.activeSuggestion = Math.min(state.activeSuggestion, state.suggestionClients.length - 1);
  elements.clientSuggestions.innerHTML = state.suggestionClients.length
    ? state.suggestionClients.map((client, index) => `<button
        id="cashRegisterClientOption${index}"
        class="fin-cash-suggestion ${index === state.activeSuggestion ? "is-active" : ""}"
        type="button"
        role="option"
        aria-selected="${index === state.activeSuggestion}"
        data-client-index="${index}"
      ><strong>${escapeHtml(client.nombre)}</strong><small>${escapeHtml(client.numero_documento || "Sin documento")}</small></button>`).join("")
    : '<p class="fin-cash-suggestion-empty">No se encontraron clientes.</p>';
  elements.clientSuggestions.hidden = false;
  elements.clientSearch.setAttribute("aria-expanded", "true");
  if (state.activeSuggestion >= 0) {
    elements.clientSearch.setAttribute("aria-activedescendant", `cashRegisterClientOption${state.activeSuggestion}`);
  } else {
    elements.clientSearch.removeAttribute("aria-activedescendant");
  }
}

function closeClientSuggestions() {
  state.activeSuggestion = -1;
  state.suggestionClients = [];
  elements.clientSuggestions.hidden = true;
  elements.clientSearch.setAttribute("aria-expanded", "false");
  elements.clientSearch.removeAttribute("aria-activedescendant");
}

function openCreateDialog() {
  if (!canManage || !selectedCashRegister()) return;
  state.editingRecord = null;
  state.pendingKey = createIdempotencyKey();
  elements.form.reset();
  elements.movementId.value = "";
  elements.dialogEyebrow.textContent = "Nuevo movimiento";
  elements.dialogTitle.textContent = "Registrar efectivo";
  elements.submit.textContent = "Guardar movimiento";
  elements.direction.value = "INGRESO";
  elements.movementDate.value = dateTimeInputForFilteredDay(elements.date.value);
  elements.counterpartType.value = "CLIENTE";
  elements.detail.value = "";
  clearClient();
  updateConditionalFields();
  updateCurrency();
  setMessage(elements.formMessage, "");
  elements.dialog.showModal();
  window.setTimeout(() => elements.amount.focus(), 40);
}

function openEditDialog(key) {
  const record = state.records.get(String(key));
  if (!record || !canManage || !record.puede_editar || !record.movimiento_caja_id) return;
  state.editingRecord = record;
  state.pendingKey = null;
  elements.form.reset();
  elements.movementId.value = String(record.movimiento_caja_id);
  elements.dialogEyebrow.textContent = "Corrección auditada";
  elements.dialogTitle.textContent = "Editar movimiento de efectivo";
  elements.submit.textContent = "Guardar cambios";
  elements.direction.value = record.direccion;
  elements.movementDate.value = dateTimeInput(record.fecha_hora);
  elements.amount.value = Number(record.importe).toFixed(2);
  elements.counterpartType.value = record.contraparte_tipo;
  elements.detail.value = record.detalle || "";
  counterpartOptions();
  elements.counterpartType.value = record.contraparte_tipo;
  clearClient();
  updateConditionalFields();
  if (record.contraparte_tipo === "CLIENTE") {
    const client = state.clients.find((item) => Number(item.id) === Number(record.contraparte?.id));
    if (client) selectClient(client);
  } else if (record.contraparte_tipo === "OTRA_CAJA") {
    fillOtherCashRegisters(record.contraparte?.id);
  }
  updateCurrency();
  setMessage(
    elements.formMessage,
    canReverse ? "" : "Puedes editar fecha y detalle; los cambios contables requieren permiso para anular.",
  );
  elements.dialog.showModal();
  window.setTimeout(() => elements.amount.focus(), 40);
}

function movementPayload() {
  const amount = Number(elements.amount.value || 0);
  const type = elements.counterpartType.value;
  return {
    caja_id: Number(elements.account.value),
    direccion: elements.direction.value,
    contraparte_tipo: type,
    cliente_id: type === "CLIENTE" ? Number(elements.clientId.value || 0) : null,
    ...(!elements.clientAccount.disabled && elements.clientAccount.value
      ? { cuenta_cliente: elements.clientAccount.value } : {}),
    ...(!elements.station.disabled && elements.station.value
      ? { estacion_minorista: Number(elements.station.value) } : {}),
    otra_caja_id: type === "OTRA_CAJA" ? Number(elements.otherCash.value || 0) : null,
    fecha_hora: elements.movementDate.value,
    importe: Number.isFinite(amount) ? amount.toFixed(2) : "",
    detalle: elements.detail.value.trim()
  };
}

async function saveMovement(event) {
  event.preventDefault();
  if (state.saving) return;
  const payload = movementPayload();
  if (!payload.caja_id || !payload.fecha_hora || Number(payload.importe) <= 0 || !payload.detalle) {
    setMessage(elements.formMessage, "Completa la fecha, el importe y el detalle del movimiento.", "error");
    return;
  }
  if (payload.contraparte_tipo === "CLIENTE" && !payload.cliente_id) {
    setMessage(elements.formMessage, "Busca y selecciona el cliente que entregó el efectivo.", "error");
    elements.clientSearch.focus();
    return;
  }
  if (payload.contraparte_tipo === "OTRA_CAJA" && !payload.otra_caja_id) {
    setMessage(elements.formMessage, "Selecciona la otra caja involucrada.", "error");
    elements.otherCash.focus();
    return;
  }

  const id = elements.movementId.value;
  const endpoint = id
    ? `/finanzas/caja-efectivo/${encodeURIComponent(id)}`
    : "/finanzas/caja-efectivo";
  if (!id) payload.idempotency_key = state.pendingKey || createIdempotencyKey();
  state.pendingKey = payload.idempotency_key || null;
  state.saving = true;
  elements.submit.disabled = true;
  setMessage(elements.formMessage, id ? "Guardando corrección…" : "Registrando efectivo…");
  try {
    await apiRequest(endpoint, {
      method: id ? "PUT" : "POST",
      body: JSON.stringify(payload)
    });
    state.pendingKey = null;
    elements.dialog.close();
    channel?.postMessage({ companyId: state.companyId, type: "cash-register-updated" });
    await reloadLedgerAfterMutation();
    setMessage(elements.listMessage, id ? "Movimiento actualizado correctamente." : "Movimiento registrado correctamente.", "success");
  } catch (error) {
    setMessage(elements.formMessage, errorMessage(error, "No se pudo guardar el movimiento."), "error");
  } finally {
    state.saving = false;
    elements.submit.disabled = false;
  }
}

async function deleteMovement(key) {
  const record = state.records.get(String(key));
  if (!record || !canReverse || !record.puede_anular || !record.movimiento_caja_id || state.deletingId !== null) return;

  const kind = record.direccion === "INGRESO" ? "ingreso" : "gasto";
  const amount = formatMoney(record.importe, record.moneda);
  const confirmed = window.confirm(
    `¿Eliminar este ${kind} de ${amount}?\n\nEl sistema conservará la trazabilidad mediante una reversa.`,
  );
  if (!confirmed) return;

  state.deletingId = ledgerKey(record);
  renderLedger([...state.records.values()]);
  setMessage(elements.listMessage, "Eliminando movimiento de efectivo…");

  try {
    await apiRequest(`/finanzas/caja-efectivo/${encodeURIComponent(record.movimiento_caja_id)}`, {
      method: "DELETE"
    });
    channel?.postMessage({ companyId: state.companyId, type: "cash-register-updated" });

    await reloadLedgerAfterMutation();

    state.deletingId = null;
    renderLedger([...state.records.values()]);
    setMessage(elements.listMessage, "Movimiento eliminado correctamente.", "success");
  } catch (error) {
    state.deletingId = null;
    renderLedger([...state.records.values()]);
    setMessage(elements.listMessage, errorMessage(error, "No se pudo eliminar el movimiento."), "error");
  }
}

async function updateCollectionCashReceipt(input) {
  const collectionId = Number(input?.dataset.collectionCashReceived || 0);
  const record = [...state.records.values()].find((item) =>
    Number(item.cobranza?.id || 0) === collectionId
  );
  if (!collectionId || !record || !canManage || state.receivingCollectionId !== null) return;

  const received = Boolean(input.checked);
  const receiptState = record.cobranza?.recepcion_caja || {};
  const expectedReceipt = receiptState.recibido === true
    ? true
    : receiptState.recibido === false ? false : null;
  const wasReceived = expectedReceipt === true;
  if (!received && wasReceived) {
    const confirmed = window.confirm(
      "¿Marcar esta cobranza nuevamente como pendiente?\n\nEl cambio quedará registrado en la auditoría.",
    );
    if (!confirmed) {
      input.checked = true;
      return;
    }
  }

  state.receivingCollectionId = collectionId;
  state.receivingCollectionValue = received;
  renderLedger([...state.records.values()]);
  setMessage(
    elements.listMessage,
    received ? "Confirmando recepción de la cobranza…" : "Marcando cobranza pendiente…",
  );

  try {
    await apiRequest(`/finanzas/cobranzas/${encodeURIComponent(collectionId)}/recepcion-caja`, {
      method: "PUT",
      body: JSON.stringify({ recibido: received, estado_esperado: expectedReceipt })
    });
    state.receivingCollectionId = null;
    state.receivingCollectionValue = null;
    channel?.postMessage({ companyId: state.companyId, type: "collection-cash-receipt-updated" });
    await reloadLedgerAfterMutation();
    setMessage(
      elements.listMessage,
      received
        ? "Cobranza confirmada como recibida en caja."
        : "Cobranza marcada como pendiente de entrega.",
      "success",
    );
  } catch (error) {
    state.receivingCollectionId = null;
    state.receivingCollectionValue = null;
    renderLedger([...state.records.values()]);
    setMessage(
      elements.listMessage,
      errorMessage(error, "No se pudo actualizar la recepción de la cobranza."),
      "error",
    );
  }
}

elements.saveDefault.addEventListener("click", saveDefaultCashRegister);
elements.account.addEventListener("change", async () => {
  updateCurrency();
  setMessage(elements.configMessage, "");
  await loadLedger();
});
elements.date.addEventListener("change", () => void loadLedger());
elements.refresh.addEventListener("click", () => void loadLedger());
elements.collectionsByCollector.addEventListener("click", (event) => {
  const openButton = event.target.closest("[data-open-collection-date]");
  if (openButton) void openPendingCollectionDate(openButton);
});
elements.add.addEventListener("click", openCreateDialog);
elements.direction.addEventListener("change", updateConditionalFields);
elements.counterpartType.addEventListener("change", updateConditionalFields);
elements.station.addEventListener("change", loadPublicBalance);
elements.clientAccount.addEventListener("change", loadPublicBalance);
elements.form.addEventListener("submit", saveMovement);
elements.list.addEventListener("click", (event) => {
  const editButton = event.target.closest("[data-edit-cash]");
  const deleteButton = event.target.closest("[data-delete-cash]");
  if (editButton) openEditDialog(editButton.dataset.editCash);
  if (deleteButton) void deleteMovement(deleteButton.dataset.deleteCash);
});
elements.list.addEventListener("change", (event) => {
  const receiptInput = event.target.closest("[data-collection-cash-received]");
  if (receiptInput) void updateCollectionCashReceipt(receiptInput);
});
document.querySelectorAll("[data-cash-dialog-close]").forEach((button) => {
  button.addEventListener("click", () => elements.dialog.close());
});

elements.clientSearch.addEventListener("input", () => {
  const selected = state.clients.find((client) => Number(client.id) === Number(state.selectedClientId));
  if (!selected || elements.clientSearch.value !== clientLabel(selected)) {
    clearClient();
    elements.selectedClient.textContent = "Selecciona una opción de la lista.";
  }
  state.activeSuggestion = -1;
  renderClientSuggestions();
});
elements.clientSearch.addEventListener("focus", renderClientSuggestions);
elements.clientSearch.addEventListener("blur", () => window.setTimeout(closeClientSuggestions, 120));
elements.clientSearch.addEventListener("keydown", (event) => {
  if (event.key === "ArrowDown" || event.key === "ArrowUp") {
    event.preventDefault();
    if (elements.clientSuggestions.hidden) renderClientSuggestions();
    const delta = event.key === "ArrowDown" ? 1 : -1;
    const length = state.suggestionClients.length;
    if (length) state.activeSuggestion = (state.activeSuggestion + delta + length) % length;
    renderClientSuggestions();
  } else if (event.key === "Enter" && state.activeSuggestion >= 0) {
    event.preventDefault();
    selectClient(state.suggestionClients[state.activeSuggestion]);
  } else if (event.key === "Escape") {
    closeClientSuggestions();
  }
});
elements.clientSuggestions.addEventListener("mousedown", (event) => event.preventDefault());
elements.clientSuggestions.addEventListener("click", (event) => {
  const option = event.target.closest("[data-client-index]");
  if (option) selectClient(state.suggestionClients[Number(option.dataset.clientIndex)]);
});

document.addEventListener("visibilitychange", () => {
  if (!document.hidden) void loadLedger({ silent: true });
});
window.addEventListener("focus", () => void loadLedger({ silent: true }));
window.addEventListener("storage", (event) => {
  if (event.key !== storageKey()) return;
  const saved = readDefaultCashRegister();
  if (saved && saved !== elements.account.value) {
    elements.account.value = saved;
    updateCurrency();
    void loadLedger();
  }
});
channel?.addEventListener("message", (event) => {
  if (Number(event.data?.companyId) === Number(state.companyId)) void loadLedger({ silent: true });
});
window.addEventListener("beforeunload", () => {
  window.clearTimeout(state.pollingTimer);
  channel?.close();
});

initFinanceAccess(loadApplication);
void loadApplication();
