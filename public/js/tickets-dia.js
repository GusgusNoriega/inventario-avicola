import { apiRequest } from "./api-client.js";
import { printDailySummary } from "./daily-summary-printer.js";

const root = document.querySelector("[data-daily-tickets]");
const clientTotals = document.getElementById("dailyClientTotals");
const clientGrandTotal = document.getElementById("dailyClientGrandTotal");
const clientTable = document.querySelector(".daily-client-table");
const journeyFilter = document.getElementById("dailyJourneyFilter");
const journeyDate = document.getElementById("dailyJourneyDate");
const journeyStation = document.getElementById("dailyJourneyStation");
const journeySubmit = document.getElementById("dailyJourneySubmit");
const journeyPrint = document.getElementById("dailyJourneyPrint");
const journeyMeta = document.getElementById("dailyJourneyMeta");
const journeyWindow = document.getElementById("dailyJourneyWindow");
const adminSection = document.getElementById("dailyTicketAdmin");
const ticketFilters = document.getElementById("dailyTicketFilters");
const ticketSearch = document.getElementById("dailyTicketSearch");
const ticketStatus = document.getElementById("dailyTicketStatus");
const ticketRows = document.getElementById("dailyTicketRows");
const ticketFeedback = document.getElementById("dailyTicketFeedback");
const voidModal = document.getElementById("dailyTicketVoidModal");
const voidForm = document.getElementById("dailyTicketVoidForm");
const voidCode = document.getElementById("dailyTicketVoidCode");
const voidReason = document.getElementById("dailyTicketVoidReason");
const voidError = document.getElementById("dailyTicketVoidError");
const voidSubmit = document.getElementById("dailyTicketVoidSubmit");
const voidClose = document.getElementById("dailyTicketVoidClose");
const voidCancel = document.getElementById("dailyTicketVoidCancel");
const CHICKEN_TYPE_SHORT_LABELS = {
  POLLO_VIVO: "P V",
  POLLO_MUERTO: "P M",
  POLLO_PELADO: "P P",
  POLLO_BENEFICIADO: "P B"
};
let tickets = [];
let selectedTicket = null;
let loadedJourneyDate = "";
let loadedJourneyStation = "";
let loadedJourneyWindow = "";
let loadedClientSummaries = [];
let loadedPrintTotals = null;

function escapeHtml(value) {
  return String(value ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");
}

function formatNumber(value) {
  return new Intl.NumberFormat("es-PE").format(Number(value || 0));
}

function formatWeight(value) {
  return `${Number(value || 0).toFixed(3)} kg`;
}

function printPriceValue(value) {
  if (value === null || value === undefined || value === "") return "SIN PRECIO";

  return String(value);
}

function printAmountValue(value) {
  if (value === null || value === undefined || value === "") return "";

  const numericValue = Number(value);
  return Number.isFinite(numericValue) ? String(numericValue) : "";
}

function summarizedPrintPrice(rows) {
  const items = Array.isArray(rows) ? rows : [];

  if (!items.length || items.some((row) => String(row.price_kg ?? "").trim() === "")) {
    return "SIN PRECIO";
  }

  const prices = new Map();
  items.forEach((row) => {
    const value = String(row.price_kg).trim();
    const numericValue = Number(value);
    const key = Number.isFinite(numericValue) ? numericValue.toFixed(4) : value;

    if (!prices.has(key)) prices.set(key, value);
  });

  return prices.size > 1 ? "VARIOS" : prices.values().next().value;
}

function moneyCents(value) {
  const match = String(value ?? "").trim().match(/^([+-]?)(\d+)(?:\.(\d{1,2}))?$/);
  if (!match) return null;

  const whole = Number(match[2]);
  const decimals = Number((match[3] || "").padEnd(2, "0"));
  const cents = (whole * 100) + decimals;

  if (!Number.isSafeInteger(cents)) return null;

  return match[1] === "-" ? -cents : cents;
}

function summarizedPrintAmount(rows) {
  const items = Array.isArray(rows) ? rows : [];
  if (!items.length) return null;

  let totalCents = 0;
  for (const row of items) {
    const cents = moneyCents(row.amount);
    if (cents === null || !Number.isSafeInteger(totalCents + cents)) return null;
    totalCents += cents;
  }

  return (totalCents / 100).toFixed(2);
}

function formatDate(value) {
  if (!value) return "--";

  const date = new Date(`${String(value).slice(0, 10)}T00:00:00`);
  return Number.isNaN(date.getTime())
    ? escapeHtml(value)
    : new Intl.DateTimeFormat("es-PE").format(date);
}

function journeyDateLabel(value) {
  if (!value) return "--";

  const date = new Date(`${String(value).slice(0, 10)}T00:00:00`);
  return Number.isNaN(date.getTime())
    ? String(value)
    : new Intl.DateTimeFormat("es-PE", {
      day: "2-digit",
      month: "long",
      year: "numeric"
    }).format(date);
}

function journeyWindowLabel(range) {
  const fromDate = range?.from_date;
  const fromTime = range?.from_time;
  const toDate = range?.to_date;
  const toTime = range?.to_time;

  if (!fromDate || !fromTime || !toDate || !toTime) {
    return "Horario operativo no disponible.";
  }

  const note = range.mode === "journey"
    ? " Los tickets se incluyen completos según su primera pesada."
    : "";
  return `Desde ${formatDate(fromDate)} a las ${fromTime} hasta ${formatDate(toDate)} a las ${toTime} (hora final no incluida).${note}`;
}

function normalizeCode(value) {
  return String(value || "").trim().toUpperCase();
}

function selectedRetailStation() {
  const station = String(journeyStation?.value || "");

  return station === "1" || station === "2" ? station : "";
}

function reportScopeLabel() {
  const station = selectedRetailStation();

  if (station === "1") return "Despacho minorista 1";
  if (station === "2") return "Despacho minorista 2";

  return "Todos los despachos";
}

function reportGroupLabel(item) {
  if (item?.group_type === "RETAIL_MODULE") {
    const station = Number(item.retail_station);
    if (station === 1 || station === 2) return `Despacho minorista ${station}`;
  }

  return item?.client?.name || "Cliente sin registrar";
}

function renderClientTypes(types) {
  const items = Array.isArray(types) ? types : [];

  if (!items.length) {
    return "--";
  }

  return items.map((type) => {
    const code = normalizeCode(type.code);
    const label = CHICKEN_TYPE_SHORT_LABELS[code] || type.name || code || "--";

    return `<span class="daily-client-type" title="${escapeHtml(type.name || label)}">${escapeHtml(label)}</span>`;
  }).join("");
}

function renderMessage(message) {
  if (clientGrandTotal) {
    clientGrandTotal.hidden = true;
    clientGrandTotal.innerHTML = "";
  }

  clientTotals.innerHTML = `
    <tr>
      <td colspan="9" class="customer-history-empty-cell">${escapeHtml(message)}</td>
    </tr>
  `;
}

export function renderDailySummaryTotalRow(totals = {}) {
  const amountComplete = totals.amount_complete !== false && totals.amount !== null;
  const printableAmount = amountComplete
    ? printAmountValue(totals.amount)
    : "SIN PRECIO";

  return `
    <tr class="daily-summary-total" data-print-price="" data-print-amount="${escapeHtml(printableAmount)}">
      <td colspan="2"><strong>TOTAL GENERAL</strong></td>
      <td><strong>${formatNumber(totals.cages)}</strong></td>
      <td><strong>${formatNumber(totals.trays)}</strong></td>
      <td><strong>${formatNumber(totals.birds)}</strong></td>
      <td data-print-weight="${Number(totals.gross_weight_kg || 0)}"><strong>${formatWeight(totals.gross_weight_kg)}</strong></td>
      <td data-print-weight="${Number(totals.tare_weight_kg || 0)}"><strong>${formatWeight(totals.tare_weight_kg)}</strong></td>
      <td class="daily-client-return" data-print-weight="${Number(totals.return_net_weight_kg || 0)}"><strong>${formatWeight(totals.return_net_weight_kg)}</strong></td>
      <td class="daily-client-net" data-print-weight="${Number(totals.net_weight_kg || 0)}"><strong>${formatWeight(totals.net_weight_kg)}</strong></td>
    </tr>
  `;
}

function renderGrandTotal(totals) {
  if (!clientGrandTotal) return;

  clientGrandTotal.innerHTML = renderDailySummaryTotalRow(totals || {});
  clientGrandTotal.hidden = false;
}

function renderClientTotals(clients, printTotals) {
  const items = Array.isArray(clients) ? clients : [];

  if (!items.length) {
    renderMessage("No hay movimientos para el día consultado.");
    renderGrandTotal(printTotals);
    return;
  }

  clientTotals.innerHTML = items.map((item) => `
    <tr>
      <td class="daily-client-name"><strong>${escapeHtml(reportGroupLabel(item))}</strong></td>
      <td><div class="daily-client-types">${renderClientTypes(item.chicken_types)}</div></td>
      <td>${formatNumber(item.cages)}</td>
      <td>${formatNumber(item.trays)}</td>
      <td>${formatNumber(item.birds)}</td>
      <td data-print-weight="${Number(item.gross_weight_kg || 0)}">${formatWeight(item.gross_weight_kg)}</td>
      <td data-print-weight="${Number(item.tare_weight_kg || 0)}">${formatWeight(item.tare_weight_kg)}</td>
      <td class="daily-client-return" data-print-weight="${Number(item.return_net_weight_kg || 0)}"><strong>${formatWeight(item.return_net_weight_kg)}</strong></td>
      <td class="daily-client-net" data-print-weight="${Number(item.net_weight_kg || 0)}"><strong>${formatWeight(item.net_weight_kg)}</strong></td>
    </tr>
  `).join("");

  renderGrandTotal(printTotals);
}

export function renderClientPrintRows(clients) {
  const items = Array.isArray(clients) ? clients : [];

  return items
    .filter((item) => Array.isArray(item.print_rows) && item.print_rows.length > 0)
    .map((item) => {
      const rows = item.print_rows;
      const price = summarizedPrintPrice(rows);
      const amount = summarizedPrintAmount(rows);

      return `
        <tr data-print-price="${escapeHtml(printPriceValue(price))}" data-print-amount="${escapeHtml(printAmountValue(amount))}">
          <td class="daily-client-name"><strong>${escapeHtml(reportGroupLabel(item))}</strong></td>
          <td><div class="daily-client-types">${renderClientTypes(item.chicken_types)}</div></td>
          <td>${formatNumber(item.cages)}</td>
          <td>${formatNumber(item.trays)}</td>
          <td>${formatNumber(item.birds)}</td>
          <td data-print-weight="${Number(item.gross_weight_kg || 0)}">${formatWeight(item.gross_weight_kg)}</td>
          <td data-print-weight="${Number(item.tare_weight_kg || 0)}">${formatWeight(item.tare_weight_kg)}</td>
          <td class="daily-client-return" data-print-weight="${Number(item.return_net_weight_kg || 0)}"><strong>${formatWeight(item.return_net_weight_kg)}</strong></td>
          <td class="daily-client-net" data-print-weight="${Number(item.net_weight_kg || 0)}"><strong>${formatWeight(item.net_weight_kg)}</strong></td>
        </tr>
      `;
    })
    .join("");
}

function buildDailySummaryPrintTable() {
  const printTable = clientTable?.cloneNode(true);
  const printBody = printTable?.querySelector("tbody");
  const printCaption = printTable?.querySelector("caption");

  if (!printTable || !printBody) return null;

  if (printCaption) {
    printCaption.classList.remove("sr-only");
    printCaption.textContent = `Despacho: ${reportScopeLabel()}`;
    printCaption.setAttribute(
      "style",
      "caption-side:top;padding:0 0 8px;text-align:left;font-size:18px;font-weight:800"
    );
  }

  printBody.innerHTML = renderClientPrintRows(loadedClientSummaries) || `
    <tr>
      <td colspan="9" class="customer-history-empty-cell">No hay movimientos para el día consultado.</td>
    </tr>
  `;

  return printTable;
}

function statusLabel(status) {
  return status === "ANULADO"
    ? "Anulado"
    : status === "CERRADO"
      ? "Vigente"
      : status || "--";
}

function renderTicketRows() {
  if (!ticketRows) return;

  const selectedStatus = String(ticketStatus?.value || "");
  const search = normalizeCode(ticketSearch?.value);
  const items = tickets.filter((ticket) => {
    const matchesStatus = !selectedStatus || ticket.status === selectedStatus;
    const matchesSearch = !search || normalizeCode(ticket.code).includes(search);

    return matchesStatus && matchesSearch;
  });

  if (!items.length) {
    ticketRows.innerHTML = `
      <tr>
        <td colspan="8" class="customer-history-empty-cell">No hay tickets que coincidan con la consulta.</td>
      </tr>
    `;
    if (ticketFeedback) {
      ticketFeedback.textContent = `0 de ${tickets.length} ticket(s) coinciden con el filtro.`;
    }
    return;
  }

  ticketRows.innerHTML = items.map((ticket) => {
    const isVoided = ticket.status === "ANULADO";
    const historical = ticket.historical_summary || ticket.summary || {};
    const voidDetails = isVoided
      ? `<small class="daily-ticket-void-details">${escapeHtml(ticket.void_reason || "Sin motivo registrado")} · ${escapeHtml(ticket.voided_by?.name || "Administrador")}</small>`
      : "";
    const action = ticket.can_void
      ? `<button class="btn btn-danger daily-ticket-void-button" type="button" data-ticket-id="${Number(ticket.id)}">Anular</button>`
      : `<span class="daily-ticket-readonly">Solo consulta</span>`;

    return `
      <tr class="${isVoided ? "is-voided" : ""}">
        <td><strong>${escapeHtml(ticket.code)}</strong></td>
        <td>${formatDate(ticket.operating_date)}</td>
        <td>${escapeHtml(ticket.channel)}</td>
        <td>${escapeHtml(ticket.operation_type)}</td>
        <td>${escapeHtml(ticket.destination?.name || "Sin destino")}</td>
        <td>${formatWeight(historical.net_weight_kg)}</td>
        <td>
          <span class="daily-ticket-status ${isVoided ? "is-voided" : "is-active"}">${escapeHtml(statusLabel(ticket.status))}</span>
          ${voidDetails}
        </td>
        <td>${action}</td>
      </tr>
    `;
  }).join("");

  if (ticketFeedback) {
    const voided = items.filter((ticket) => ticket.status === "ANULADO").length;
    ticketFeedback.textContent = `${items.length} de ${tickets.length} ticket(s) · ${voided} anulado(s).`;
  }
}

function renderAdminTickets(data) {
  const canManage = data?.access?.is_administrator === true;

  if (!canManage || !adminSection) {
    if (adminSection) adminSection.hidden = true;
    return;
  }

  adminSection.hidden = false;
  tickets = Array.isArray(data.tickets) ? data.tickets : [];
  renderTicketRows();
}

function ticketEndpoint() {
  const params = new URLSearchParams({ include_voided: "1" });
  if (journeyDate?.value) params.set("date", journeyDate.value);
  if (selectedRetailStation()) params.set("retail_station", selectedRetailStation());

  return `/operacion/tickets-dia/impresion?${params.toString()}`;
}

function updateJourneyContext(data) {
  const operatingDate = String(data?.operating_date || journeyDate?.value || "");
  const label = journeyDateLabel(operatingDate);
  const retailStation = selectedRetailStation();

  loadedJourneyDate = operatingDate;
  loadedJourneyStation = retailStation;
  loadedJourneyWindow = journeyWindowLabel(data?.range);
  if (journeyDate) journeyDate.value = operatingDate;
  if (journeyMeta) journeyMeta.textContent = `Jornada operativa del ${label} · ${reportScopeLabel()}.`;
  if (journeyWindow) journeyWindow.textContent = loadedJourneyWindow;

  if (operatingDate && window.history?.replaceState) {
    const url = new URL(window.location.href);
    url.searchParams.set("date", operatingDate);
    if (retailStation) {
      url.searchParams.set("retail_station", retailStation);
    } else {
      url.searchParams.delete("retail_station");
    }
    window.history.replaceState({}, "", `${url.pathname}${url.search}${url.hash}`);
  }
}

function setJourneyLoading(loading) {
  if (journeyDate) journeyDate.disabled = loading;
  if (journeyStation) journeyStation.disabled = loading;
  if (journeySubmit) {
    journeySubmit.disabled = loading;
    journeySubmit.textContent = loading ? "Consultando..." : "Ver jornada";
  }
  if (journeyPrint) journeyPrint.disabled = loading || !loadedJourneyDate;
}

function errorMessage(error) {
  const errors = error?.data?.errors;
  if (errors && typeof errors === "object") {
    const first = Object.values(errors).flat().find(Boolean);
    if (first) return String(first);
  }

  return error?.message || "No se pudo completar la operación.";
}

function openVoidModal(ticket) {
  selectedTicket = ticket;
  if (voidCode) voidCode.textContent = ticket.code || "--";
  if (voidReason) voidReason.value = "";
  if (voidError) voidError.textContent = "";
  if (voidModal) voidModal.hidden = false;
  document.body.classList.add("daily-ticket-modal-open");
  window.setTimeout(() => voidReason?.focus(), 0);
}

function closeVoidModal() {
  selectedTicket = null;
  if (voidModal) voidModal.hidden = true;
  document.body.classList.remove("daily-ticket-modal-open");
}

async function loadDailyClientTotals() {
  loadedJourneyDate = "";
  loadedJourneyStation = "";
  loadedJourneyWindow = "";
  loadedClientSummaries = [];
  loadedPrintTotals = null;
  renderMessage("Cargando resultados del día...");
  if (ticketFeedback) ticketFeedback.textContent = "Cargando tickets...";
  setJourneyLoading(true);

  try {
    const response = await apiRequest(ticketEndpoint());
    const data = response.data || {};
    const clients = data.summary?.by_client || [];
    updateJourneyContext(data);
    loadedClientSummaries = Array.isArray(clients) ? clients : [];
    loadedPrintTotals = data.summary?.print_totals || null;
    renderClientTotals(loadedClientSummaries, loadedPrintTotals);
    renderAdminTickets(data);
    return true;
  } catch (error) {
    renderMessage(error?.message || "No se pudo cargar el resumen de la jornada.");
    if (ticketFeedback) ticketFeedback.textContent = errorMessage(error);
    return false;
  } finally {
    setJourneyLoading(false);
  }
}

if (root && clientTotals) {
  const requestedFilters = new URLSearchParams(window.location.search);
  const requestedDate = requestedFilters.get("date");
  const requestedStation = requestedFilters.get("retail_station");
  if (journeyDate && /^\d{4}-\d{2}-\d{2}$/.test(requestedDate || "")) {
    journeyDate.value = requestedDate;
  }
  if (journeyStation && (requestedStation === "1" || requestedStation === "2")) {
    journeyStation.value = requestedStation;
  }
  loadDailyClientTotals();
}

journeyFilter?.addEventListener("submit", (event) => {
  event.preventDefault();
  loadDailyClientTotals();
});

journeyPrint?.addEventListener("click", async () => {
  if (!loadedJourneyDate
    || journeyDate?.value !== loadedJourneyDate
    || selectedRetailStation() !== loadedJourneyStation) {
    const loaded = await loadDailyClientTotals();
    if (!loaded) return;
  }

  const printableTable = buildDailySummaryPrintTable();

  printDailySummary({
    dateLabel: journeyDateLabel(loadedJourneyDate),
    windowLabel: loadedJourneyWindow,
    table: printableTable,
    onError: () => renderMessage("No se pudo preparar la impresión de la jornada.")
  });
});

ticketFilters?.addEventListener("submit", (event) => {
  event.preventDefault();
  renderTicketRows();
});

ticketStatus?.addEventListener("change", renderTicketRows);

ticketRows?.addEventListener("click", (event) => {
  const button = event.target.closest("[data-ticket-id]");
  if (!button) return;

  const ticket = tickets.find((item) => Number(item.id) === Number(button.dataset.ticketId));
  if (ticket?.can_void) openVoidModal(ticket);
});

voidForm?.addEventListener("submit", async (event) => {
  event.preventDefault();
  if (!selectedTicket || !voidReason || !voidSubmit || !voidError) return;

  const reason = voidReason.value.trim();
  if (reason.length < 3) {
    voidError.textContent = "Escribe un motivo de al menos 3 caracteres.";
    voidReason.focus();
    return;
  }

  voidSubmit.disabled = true;
  voidSubmit.textContent = "Anulando...";
  voidError.textContent = "";

  try {
    const response = await apiRequest(`/operacion/tickets/${Number(selectedTicket.id)}/anular`, {
      method: "POST",
      body: JSON.stringify({ motivo: reason })
    });
    closeVoidModal();
    if (ticketFeedback) ticketFeedback.textContent = response.message || "Ticket anulado correctamente.";
    await loadDailyClientTotals();
  } catch (error) {
    voidError.textContent = errorMessage(error);
  } finally {
    voidSubmit.disabled = false;
    voidSubmit.textContent = "Confirmar anulación";
  }
});

voidClose?.addEventListener("click", closeVoidModal);
voidCancel?.addEventListener("click", closeVoidModal);
voidModal?.addEventListener("click", (event) => {
  if (event.target === voidModal) closeVoidModal();
});
window.addEventListener("keydown", (event) => {
  if (event.key === "Escape" && voidModal && !voidModal.hidden) closeVoidModal();
});
