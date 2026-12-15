import { escapeHtml, formatNumber, mountProductDispatchReport, renderAmounts, validDate } from "./product-dispatch-report.js?v=20261215-1";
import { bindReceptionDeletion, receptionDeleteAction } from "./product-reception-delete.js";

const sections = {
  summary: { title: "Resumen por producto", file: "resumen", detail: "Entradas y salidas por producto" },
  receipts: { title: "Entradas de recepción mayorista", file: "entradas", detail: "Etiquetas recibidas" },
  dispatches: { title: "Salidas en camiones", file: "salidas", detail: "Etiquetas despachadas" },
};

export function normalizeWholesaleReport(response, section) {
  const data = response?.data ?? response;
  const from = validDate(data?.period?.from);
  const to = validDate(data?.period?.to);
  if (!from || !to || from > to || data.section !== section || !sections[section]
    || !data.branch || !data.summary || !Array.isArray(data.products) || !Array.isArray(data.details)
    || (section !== "summary" && !data.pagination)) {
    throw new Error("El reporte recibido está incompleto. Vuelve a consultar.");
  }
  return data;
}

const labels = (count) => `${formatNumber(count)} ${count === 1 ? "etiqueta" : "etiquetas"}`;
const kg = (weight) => `${formatNumber(weight, 3)} <em>kg</em>`;

function summaryCards({ summary: totals, section, client_id }) {
  const cards = [];
  if (client_id) {
    cards.push(["", "Productos distintos", formatNumber(totals.product_count), "Despachados al cliente"]);
  } else if (section !== "dispatches") {
    cards.push(["is-received", "Peso recibido", kg(totals.received_weight_kg), labels(totals.received_count)]);
  }
  if (section !== "receipts") {
    const tickets = `${formatNumber(totals.ticket_count)} ${totals.ticket_count === 1 ? "ticket" : "tickets"}`;
    cards.push(["is-dispatched", "Peso despachado", kg(totals.dispatched_weight_kg), `${labels(totals.dispatched_count)} · ${tickets}`]);
    cards.push(["is-amount", "Importe de las salidas", renderAmounts(totals.amounts), "Totales por moneda"]);
  } else {
    cards.push(["", "Productos distintos", formatNumber(totals.product_count), "En recepción mayorista"]);
  }
  return cards.map(([style, name, value, hint]) => `<article class="pdgr-summary-card pdgr-panel ${style}">
    <span>${name}</span><strong>${value}</strong><small>${hint}</small>
  </article>`).join("");
}

function summaryCells(row, showReceipts) {
  return `${showReceipts ? `<td class="is-number">${formatNumber(row.received_count)}</td>
    <td class="is-number is-received">${formatNumber(row.received_weight_kg, 3)}</td>` : ""}
    <td class="is-number">${formatNumber(row.dispatched_count)}</td>
    <td class="is-number is-dispatched">${formatNumber(row.dispatched_weight_kg, 3)}</td>
    <td class="is-number is-amount">${renderAmounts(row.amounts)}</td>`;
}

function summaryTable({ products, summary, client_id }) {
  const showReceipts = !client_id;
  const rows = products.map((product) => `<tr>
    <th scope="row"><button type="button" class="pdwr-product" data-product-id="${escapeHtml(product.product_id)}">${escapeHtml(product.product_name)}</button></th>
    ${summaryCells(product, showReceipts)}
  </tr>`);
  return `<thead><tr><th scope="col">Producto</th>
    ${showReceipts ? `<th scope="col" class="is-number">Recibidas <small>Etiquetas</small></th>
    <th scope="col" class="is-number">Entrada <small>kg</small></th>` : ""}
    <th scope="col" class="is-number">Despachadas <small>Etiquetas</small></th>
    <th scope="col" class="is-number">Salida <small>kg</small></th>
    <th scope="col" class="is-number">Importe <small>Salidas</small></th>
    </tr></thead><tbody>${rows.join("")}</tbody>
    <tfoot><tr><th scope="row">TOTAL DEL PERIODO</th>${summaryCells(summary, showReceipts)}</tr></tfoot>`;
}

function detailRow(row, incoming) {
  const [date, time] = row.date_time.split(" ");
  const source = row.weight_source === "MANUAL" ? "Manual" : "Balanza";
  return `<tr>
    <td class="pdwr-code">${escapeHtml(date.split("-").reverse().join("/"))}<small>${escapeHtml(time)}</small></td>
    <td class="pdwr-code">${escapeHtml(row.code)}${incoming ? "" : `<small>${escapeHtml(row.truck_reference || "Sin referencia")}</small>`}</td>
    ${incoming ? "" : `<td>${escapeHtml(row.client)}</td>`}
    <th scope="row">${escapeHtml(row.product_name)}</th>
    <td class="pdwr-code">${escapeHtml(row.barcode || "—")}</td>
    ${incoming ? `<td class="pdwr-code">${source}</td>` : ""}
    <td class="is-number ${incoming ? "is-received" : "is-dispatched"}">${formatNumber(row.weight_kg, 3)}</td>
    ${incoming ? `<td class="pdwr-action">${receptionDeleteAction(row)}</td>` : `<td class="is-number is-amount">${renderAmounts([row])}</td>`}
  </tr>`;
}

function detailTable({ section, details }) {
  const incoming = section === "receipts";
  return `<thead><tr><th scope="col">Fecha y hora</th>
    ${incoming ? '<th scope="col">Recepción</th>' : '<th scope="col">Ticket <small>Camión</small></th><th scope="col">Cliente</th>'}
    <th scope="col">Producto</th><th scope="col">Código de barras</th>
    ${incoming ? '<th scope="col">Origen</th>' : ""}
    <th scope="col" class="is-number">Peso (kg)</th>
    ${incoming ? '<th scope="col" class="pdwr-action">Acción</th>' : '<th scope="col" class="is-number">Importe</th>'}
    </tr></thead><tbody>${details.map((row) => detailRow(row, incoming)).join("")}</tbody>`;
}

export function renderWholesaleTable(report) {
  return `<div class="pdgr-table-wrap" tabindex="0" role="region" aria-label="${detailTitle(report)}">
    <table class="pdgr-table">${report.section === "summary" ? summaryTable(report) : detailTable(report)}</table></div>`;
}

function detailTitle(report) {
  return report.client_id && report.section === "summary" ? "Despachos por producto" : sections[report.section].detail;
}

export function mountWholesaleReport(root, api) {
  const find = (id) => root.querySelector(`#${id}`);
  const tabs = root.querySelectorAll("[data-section]");
  const product = find("pdgrProduct");
  const client = find("pdgrClient");
  const summary = find("pdgrSummary");
  const table = find("pdgrDays");
  const pager = find("pdwrPager");
  const previous = find("pdwrPrevious");
  const next = find("pdwrNext");
  let currentPage = 1;
  let receipts = [];

  const controller = mountProductDispatchReport(root, api, {
    section: "summary",
    resolveSection: (section, filters) => section === "receipts" && filters.client_id ? "dispatches" : section,
    normalize: normalizeWholesaleReport,
    filename: (report) => `reporte-mayorista-${sections[report.section].file}`,
    reset() {
      receipts = [];
      summary.hidden = table.hidden = pager.hidden = true;
      table.innerHTML = "";
      find("pdwrDetailHint").textContent = "";
      find("pdwrActionStatus").hidden = true;
    },
    controls({ busy, dirty, section, report }) {
      find("pdwrClientHint").hidden = !client.value;
      tabs.forEach((tab) => {
        tab.disabled = busy || (tab.dataset.section === "receipts" && Boolean(client.value));
        tab.setAttribute("aria-pressed", String(tab.dataset.section === section));
      });
      find("pdgrReportTitle").textContent = sections[section].title;
      find("pdwrDetailTitle").textContent = report ? detailTitle(report) : sections[section].detail;
      const pages = report?.pagination;
      previous.disabled = busy || dirty || !pages || pages.page <= 1;
      next.disabled = busy || dirty || !pages || pages.page >= pages.last_page;
      table.querySelectorAll("[data-product-id]").forEach((button) => { button.disabled = busy; });
      table.querySelectorAll("[data-delete-receipt]").forEach((button) => { button.disabled = busy || dirty; });
    },
    render(report, status) {
      const { section, pagination } = report;
      find("pdwrScope").textContent = report.client_id
        ? "Solo se incluyen los tickets de camiones vigentes de este cliente, según la fecha de despacho de la sucursal."
        : "Cada movimiento cuenta en su fecha de recepción o de despacho en la sucursal. Se excluyen los tickets eliminados.";
      currentPage = pagination?.page ?? 1;
      receipts = section === "receipts" ? report.details : [];
      const empty = !(section === "summary" ? report.products : report.details).length;
      summary.innerHTML = summaryCards(report);
      summary.hidden = false;
      status(empty ? "empty" : "", "Sin movimientos para esta consulta", "Prueba con otro producto o amplía el periodo.");
      if (empty) return;
      find("pdwrDetailHint").textContent = section === "summary"
        ? "Selecciona el nombre de un producto para filtrarlo."
        : `${labels(pagination.total)} · El PDF incluye todas las páginas.`;
      table.innerHTML = renderWholesaleTable(report);
      table.hidden = false;
      if (pagination?.last_page > 1) {
        find("pdwrPage").textContent = `Página ${currentPage} de ${pagination.last_page}`;
        pager.hidden = false;
      }
    },
  });

  const openDeletion = bindReceptionDeletion(root, api.apiRequest, async (barcode, message) => {
    const updated = await controller.loadReport(undefined, "receipts", currentPage);
    const status = find("pdwrActionStatus");
    status.textContent = updated ? message : `${message} Vuelve a consultar para actualizar los totales.`;
    status.hidden = false;
    status.scrollIntoView({ block: "nearest" });
  });

  tabs.forEach((tab) => tab.addEventListener("click", () => {
    void controller.loadReport(undefined, tab.dataset.section);
  }));
  table.addEventListener("click", (event) => {
    const action = event.target.closest("[data-delete-receipt]");
    if (action && !action.disabled) {
      const row = receipts.find(item => item.barcode === action.dataset.deleteReceipt);
      if (row) {
        const [date, time] = row.date_time.split(" ");
        openDeletion(row, `${date.split("-").reverse().join("/")} ${time}`, formatNumber(row.weight_kg, 3));
      }
      return;
    }
    const button = event.target.closest("[data-product-id]");
    if (!button || button.disabled) return;
    // Otra estación puede registrar un producto después de abrir esta pantalla.
    if (![...product.options].some((option) => option.value === button.dataset.productId)) {
      product.add(new Option(button.textContent, button.dataset.productId));
    }
    product.value = button.dataset.productId;
    void controller.loadReport();
  });
  async function changePage(page) {
    if (await controller.loadReport(undefined, undefined, page)) {
      find("pdwrDetailTitle").scrollIntoView({ block: "start" });
    }
  }
  previous.addEventListener("click", () => { void changePage(currentPage - 1); });
  next.addEventListener("click", () => { void changePage(currentPage + 1); });
  return controller;
}

if (typeof document !== "undefined") {
  const root = document.getElementById("productDispatchWholesaleReport");
  if (root) {
    import("./api-client.js").then((api) => mountWholesaleReport(root, api)).catch(() => {
      root.querySelector("#pdgrStatus").innerHTML = "<strong>No se pudo iniciar el reporte</strong><p>Recarga la página para volver a intentarlo.</p>";
      root.querySelector("#pdgrReport").setAttribute("aria-busy", "false");
    });
  }
}
