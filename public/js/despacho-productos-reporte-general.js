import {
  validDate, mountProductDispatchReport,
  escapeHtml as escapeProductDispatchGeneralHtml,
  formatNumber as formatProductDispatchGeneralNumber,
  formatDate as formatProductDispatchGeneralDate,
  renderAmounts as renderProductDispatchGeneralAmounts,
} from "./product-dispatch-report.js?v=20261215-1";

export {
  escapeHtml as escapeProductDispatchGeneralHtml,
  validateFilters as validateProductDispatchGeneralFilters,
  buildReportQuery as buildProductDispatchGeneralQuery,
  filtersMatch as productDispatchGeneralFiltersMatch,
  buildReportPdfUrl as buildProductDispatchGeneralPdfUrl,
  formatNumber as formatProductDispatchGeneralNumber,
  formatDate as formatProductDispatchGeneralDate,
  renderAmounts as renderProductDispatchGeneralAmounts,
} from "./product-dispatch-report.js?v=20261215-1";

const METRICS = ["quantity", "read_weight_kg", "waste_weight_kg", "tare_weight_kg", "net_weight_kg"];
const COUNTS = ["day_count", "product_count", "ticket_count", "weighing_count"];

function normalizedTotals(source = {}) {
  const result = {};
  METRICS.forEach((key) => { result[key] = source[key] ?? "0"; });
  COUNTS.forEach((key) => { result[key] = Math.max(0, Number(source[key]) || 0); });
  result.amounts = (Array.isArray(source.amounts) ? source.amounts : []).map((item) => ({
    currency: String(item.currency ?? "").trim().toUpperCase(),
    amount: item.amount ?? "0",
  }));
  return result;
}

export function normalizeProductDispatchGeneralReport(response = {}) {
  const source = response?.data ?? response;
  const from = validDate(source?.period?.from);
  const to = validDate(source?.period?.to);
  if (!from || !to || to < from || !Array.isArray(source.days) || !source.summary) {
    throw new Error("El reporte recibido está incompleto. Vuelve a consultar.");
  }
  return {
    period: { from, to },
    product_id: source.product_id ?? null,
    client_id: source.client_id ?? null,
    client: source.client ?? null,
    today: validDate(source.today),
    generated_at: String(source.generated_at ?? ""),
    branch: {
      id: source.branch?.id ?? null,
      name: String(source.branch?.name ?? "Sucursal actual"),
      code: String(source.branch?.code ?? ""),
      timezone: String(source.branch?.timezone ?? ""),
    },
    summary: normalizedTotals(source.summary),
    days: source.days.map((day) => ({
      ...normalizedTotals(day),
      date: validDate(day.date),
      products: (Array.isArray(day.products) ? day.products : []).map((product) => {
        const productName = String(product.product_name ?? "Producto");
        const variationId = product.variation_id ?? null;
        const variationName = String(product.variation_name ?? "").trim()
          || (variationId !== null ? `Subproducto #${variationId}` : null);
        return {
          ...normalizedTotals(product),
          product_id: product.product_id ?? null,
          product_name: productName,
          variation_id: variationId,
          variation_name: variationName,
          display_name: String(product.display_name ?? (variationName ? `${productName} · ${variationName}` : productName)),
        };
      }).sort((a, b) => a.display_name.localeCompare(b.display_name, "es", { sensitivity: "base", numeric: true })),
    })).filter((day) => day.date).sort((a, b) => a.date.localeCompare(b.date)),
  };
}

function numericCells(row) {
  return `<td class="is-number">${formatProductDispatchGeneralNumber(row.quantity)}</td>
    <td class="is-number">${formatProductDispatchGeneralNumber(row.read_weight_kg, 3)}</td>
    <td class="is-number">${formatProductDispatchGeneralNumber(row.waste_weight_kg, 3)}</td>
    <td class="is-number">${formatProductDispatchGeneralNumber(row.tare_weight_kg, 3)}</td>
    <td class="is-number is-net">${formatProductDispatchGeneralNumber(row.net_weight_kg, 3)}</td>
    <td class="is-number is-amount">${renderProductDispatchGeneralAmounts(row.amounts)}</td>`;
}

export function renderProductDispatchGeneralDay(day, index = 0) {
  const date = new Date(`${validDate(day.date)}T12:00:00Z`);
  const month = Number.isNaN(date.getTime()) ? "" : new Intl.DateTimeFormat("es-PE", { month: "short", timeZone: "UTC" }).format(date);
  const escape = escapeProductDispatchGeneralHtml;
  return `<article class="pdgr-day pdgr-panel" aria-labelledby="pdgrDayTitle${index}">
    <header class="pdgr-day-heading">
      <div class="pdgr-day-date">
        <span class="pdgr-date-badge" aria-hidden="true"><strong>${escape(day.date.slice(-2))}</strong><span>${escape(month)}</span></span>
        <div><h3 id="pdgrDayTitle${index}">${escape(formatProductDispatchGeneralDate(day.date, true))}</h3>
          <p>${formatProductDispatchGeneralNumber(day.ticket_count)} ${day.ticket_count === 1 ? "ticket" : "tickets"} · ${formatProductDispatchGeneralNumber(day.weighing_count)} ${day.weighing_count === 1 ? "pesada" : "pesadas"}</p></div>
      </div>
      <span class="pdgr-day-count">${formatProductDispatchGeneralNumber(day.product_count)} ${day.product_count === 1 ? "producto" : "productos"}</span>
    </header>
    <div class="pdgr-table-wrap" tabindex="0" role="region" aria-label="Productos del ${escape(formatProductDispatchGeneralDate(day.date))}; tabla desplazable">
      <table class="pdgr-table">
        <thead><tr><th scope="col">Producto</th><th scope="col" class="is-number">Cantidad</th><th scope="col" class="is-number">Peso leído <small>kg</small></th><th scope="col" class="is-number">Merma <small>kg</small></th><th scope="col" class="is-number">Tara <small>kg</small></th><th scope="col" class="is-number">Peso neto <small>kg</small></th><th scope="col" class="is-number">Importe</th></tr></thead>
        <tbody>${day.products.map((product) => `<tr><th scope="row">${escape(product.display_name ?? product.product_name)}</th>${numericCells(product)}</tr>`).join("")}</tbody>
        <tfoot><tr><th scope="row">TOTAL DEL DÍA</th>${numericCells(day)}</tr></tfoot>
      </table>
    </div>
  </article>`;
}

export function mountProductDispatchGeneralReport(root, api) {
  const ui = Object.fromEntries(["ReportTitle", "Quantity", "ProductCount", "NetWeight", "WeighingCount", "Amounts", "TicketCount", "DayCount", "Days"].map((name) => [name, root.querySelector(`#pdgr${name}`)]));

  function resetSummary() {
    ["Quantity", "NetWeight", "Amounts", "TicketCount"].forEach((key) => { ui[key].textContent = "—"; });
    ui.ProductCount.textContent = "Productos del periodo";
    ui.WeighingCount.textContent = "Peso final despachado";
    ui.DayCount.textContent = "Días con despachos";
    ui.Days.innerHTML = "";
  }

  function renderReport(report, status) {
    const { from, to } = report.period;
    const isToday = from === to && from === report.today;
    ui.ReportTitle.textContent = isToday ? "Los despachos de hoy" : (from === to ? "Los despachos del día" : "Los despachos del periodo");
    ui.Quantity.textContent = formatProductDispatchGeneralNumber(report.summary.quantity);
    ui.ProductCount.textContent = `${formatProductDispatchGeneralNumber(report.summary.product_count)} ${report.summary.product_count === 1 ? "producto" : "productos"} en el periodo`;
    ui.NetWeight.textContent = formatProductDispatchGeneralNumber(report.summary.net_weight_kg, 3);
    ui.WeighingCount.textContent = `${formatProductDispatchGeneralNumber(report.summary.weighing_count)} ${report.summary.weighing_count === 1 ? "pesada registrada" : "pesadas registradas"}`;
    ui.Amounts.innerHTML = renderProductDispatchGeneralAmounts(report.summary.amounts);
    ui.TicketCount.textContent = formatProductDispatchGeneralNumber(report.summary.ticket_count);
    ui.DayCount.textContent = `${formatProductDispatchGeneralNumber(report.summary.day_count)} ${report.summary.day_count === 1 ? "día" : "días"} con despachos`;
    ui.Days.innerHTML = report.days.map(renderProductDispatchGeneralDay).join("");
    status(report.days.length ? "" : "empty", "Sin despachos en este periodo", "Selecciona otra fecha o amplía el rango para consultar los productos despachados.");
  }

  return mountProductDispatchReport(root, api, {
    normalize: normalizeProductDispatchGeneralReport,
    reset: resetSummary,
    render: renderReport,
    filename: () => "reporte-general",
  });
}

if (typeof document !== "undefined") {
  const root = document.getElementById("productDispatchGeneralReport");
  if (root) {
    import("./api-client.js").then((api) => mountProductDispatchGeneralReport(root, api)).catch(() => {
      const status = root.querySelector("#pdgrStatus");
      status.innerHTML = '<strong>No se pudo iniciar el reporte</strong><p>Recarga la página para volver a intentarlo.</p>';
      root.querySelector("#pdgrReport").setAttribute("aria-busy", "false");
    });
  }
}
