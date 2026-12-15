const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

export function validDate(value) {
  const text = String(value ?? "").trim();
  if (!DATE_PATTERN.test(text)) return "";
  const date = new Date(`${text}T00:00:00Z`);
  return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === text ? text : "";
}

export function escapeHtml(value) {
  return String(value ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
    .replaceAll(">", "&gt;").replaceAll('"', "&quot;").replaceAll("'", "&#039;");
}

export function validateFilters(filters = {}, { allowDefault = false } = {}) {
  const rawFrom = String(filters.date_from ?? "").trim();
  const rawTo = String(filters.date_to ?? "").trim();
  const product = String(filters.product_id ?? "").trim();
  const client = String(filters.client_id ?? "").trim();
  const extra = product ? { product_id: product } : {};
  if (product && !/^[1-9]\d*$/.test(product)) {
    return { valid: false, values: {}, errors: { product_id: "Selecciona un producto válido." } };
  }
  if (client && !/^[1-9]\d*$/.test(client)) {
    return { valid: false, values: {}, errors: { client_id: "Selecciona un cliente válido." } };
  }
  if (client) extra.client_id = client;
  if (allowDefault && !rawFrom && !rawTo) return { valid: true, values: extra, errors: {} };
  const from = validDate(rawFrom);
  const to = rawTo ? validDate(rawTo) : from;
  const errors = {};
  if (!from) errors.date_from = "Selecciona una fecha Desde válida.";
  if (rawTo && !to) errors.date_to = "Selecciona una fecha Hasta válida o déjala en blanco.";
  if (from && to && to < from) errors.date_to = "La fecha Hasta debe ser igual o posterior a Desde.";
  return { valid: !Object.keys(errors).length, values: { date_from: from, date_to: to, ...extra }, errors };
}

export function buildReportQuery(filters = {}, { allowDefault = false } = {}) {
  const result = validateFilters(filters, { allowDefault });
  if (!result.valid) throw new Error(Object.values(result.errors)[0]);
  return new URLSearchParams(result.values).toString();
}

export function filtersMatch(filters, reportFilters) {
  if (!reportFilters) return false;
  const requested = validateFilters(filters);
  const visible = validateFilters(reportFilters);
  return requested.valid && visible.valid
    && requested.values.date_from === visible.values.date_from
    && requested.values.date_to === visible.values.date_to
    && requested.values.product_id === visible.values.product_id
    && requested.values.client_id === visible.values.client_id;
}

export function buildReportPdfUrl(baseUrl, reportFilters) {
  const query = buildReportQuery(reportFilters);
  const raw = String(baseUrl || "");
  const hashPosition = raw.indexOf("#");
  const hash = hashPosition < 0 ? "" : raw.slice(hashPosition);
  const base = hashPosition < 0 ? raw : raw.slice(0, hashPosition);
  const queryPosition = base.indexOf("?");
  const path = queryPosition < 0 ? base : base.slice(0, queryPosition);
  const params = new URLSearchParams(queryPosition < 0 ? "" : base.slice(queryPosition + 1));
  ["preview", "product_id", "client_id", "page", "section"].forEach((key) => params.delete(key));
  if (reportFilters.section) params.set("section", reportFilters.section);
  new URLSearchParams(query).forEach((value, key) => params.set(key, value));
  return `${path}?${params.toString()}${hash}`;
}

// Keep decimal strings intact until formatting, including large quantities and amounts.
export function formatNumber(value, decimals = 0) {
  const raw = String(value ?? "0").trim();
  const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(raw);
  if (match && (match[3] || "").length <= decimals) {
    const integer = match[2].replace(/^0+(?=\d)/, "").replace(/\B(?=(\d{3})+(?!\d))/g, ",");
    const fraction = decimals ? `.${(match[3] || "").padEnd(decimals, "0")}` : "";
    return `${match[1]}${integer}${fraction}`;
  }
  const number = Number(value);
  return new Intl.NumberFormat("es-PE", {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  }).format(Number.isFinite(number) ? number : 0);
}

export function formatDate(value, long = false) {
  const normalized = validDate(value);
  if (!normalized) return "—";
  return new Intl.DateTimeFormat("es-PE", long
    ? { weekday: "long", day: "numeric", month: "long", year: "numeric", timeZone: "UTC" }
    : { day: "2-digit", month: "short", year: "numeric", timeZone: "UTC" })
    .format(new Date(`${normalized}T12:00:00Z`));
}

export function renderAmounts(amounts = []) {
  if (!amounts.length) return "—";
  return amounts.map(({ currency, amount }) => `<span class="pdgr-money-line">${escapeHtml(currency)} ${escapeHtml(formatNumber(amount, 2))}</span>`).join("");
}

export function mountProductDispatchReport(root, { apiRequest, authSession }, view) {
  const find = (name) => root.querySelector(`#pdgr${name}`);
  const fields = { date_from: find("DateFrom"), date_to: find("DateTo"), product_id: find("Product"), client_id: find("Client") };
  const ui = Object.fromEntries(["Filters", "Today", "Consult", "DownloadPdf", "Branch", "Message", "Report", "ReportTitle", "ReportPeriod", "PdfHint", "Status", "Spinner", "StatusTitle", "StatusDetail", "Retry", "GeneratedAt"].map((name) => [name, find(name)]));
  const state = { requestId: 0, loading: false, downloading: false, report: null, reportFilters: null, lastFilters: null, section: view.section, page: 1 };
  const selections = () => ({ product_id: fields.product_id.value, client_id: fields.client_id.value });
  const formFilters = () => ({ date_from: fields.date_from.value, date_to: fields.date_to.value, ...selections() });

  function message(text = "", error = false) {
    ui.Message.textContent = text;
    ui.Message.hidden = !text;
    ui.Message.classList.toggle("is-error", error);
  }

  function updateControls() {
    const busy = state.loading || state.downloading;
    const dirty = Boolean(state.reportFilters && !filtersMatch(formFilters(), state.reportFilters));
    [...Object.values(fields), ui.Consult, ui.Today, ui.Retry].forEach((element) => { element.disabled = busy; });
    ui.DownloadPdf.disabled = busy || !state.report || dirty;
    ui.PdfHint.hidden = !dirty;
    view.controls?.({ busy, dirty, section: state.section, report: state.report });
    ui.Report.setAttribute("aria-busy", String(state.loading));
    ui.Consult.querySelector("span").textContent = state.loading ? "Consultando…" : "Consultar";
    ui.DownloadPdf.querySelector("span").textContent = state.downloading ? "Preparando PDF…" : "Descargar PDF";
  }

  function status(kind, title = "", detail = "") {
    ui.Status.hidden = !kind;
    ui.Spinner.hidden = kind !== "loading";
    ui.Retry.hidden = kind !== "error";
    ui.StatusTitle.textContent = title;
    ui.StatusDetail.textContent = detail;
  }

  function renderReport(report) {
    const { from, to } = report.period;
    ui.ReportPeriod.textContent = from === to
      ? formatDate(from, true)
      : `${formatDate(from)} — ${formatDate(to)}`;
    ui.Branch.textContent = report.branch.name;
    const selected = fields.product_id.selectedOptions?.[0];
    if (report.product_id && selected) ui.ReportPeriod.textContent += ` · ${selected.textContent}`;
    if (report.client) {
      const documentLabel = [report.client.document_type, report.client.document].filter(Boolean).join(" ");
      ui.ReportPeriod.textContent += ` · Cliente · ${report.client.name}${documentLabel ? ` (${documentLabel})` : ""}`;
    }
    view.render(report, status);
    if (report.generated_at) {
      const generated = new Date(report.generated_at);
      if (!Number.isNaN(generated.getTime())) {
        try {
          ui.GeneratedAt.textContent = `Actualizado: ${new Intl.DateTimeFormat("es-PE", { dateStyle: "short", timeStyle: "short", ...(report.branch.timezone ? { timeZone: report.branch.timezone } : {}) }).format(generated)}`;
        } catch { ui.GeneratedAt.textContent = ""; }
      }
    }
  }

  async function loadReport(requestedFilters = formFilters(), section = state.section, page = 1) {
    const defaults = requestedFilters === null;
    const validation = validateFilters(requestedFilters ?? selections(), { allowDefault: defaults });
    Object.entries(fields).forEach(([key, field]) => { field.setAttribute("aria-invalid", String(Boolean(validation.errors[key]))); });
    if (!validation.valid) {
      message(Object.values(validation.errors)[0], true);
      fields[Object.keys(validation.errors)[0]].focus();
      updateControls();
      return false;
    }
    section = view.resolveSection?.(section, validation.values) ?? section;
    const requestId = ++state.requestId;
    state.lastFilters = defaults ? null : { ...requestedFilters };
    state.section = section;
    state.page = page;
    state.loading = true;
    state.report = null;
    state.reportFilters = null;
    message();
    view.reset();
    ui.GeneratedAt.textContent = "";
    status("loading", "Preparando el reporte…", "Estamos reuniendo los productos y sus totales.");
    ui.ReportPeriod.textContent = defaults ? "Consultando el día de hoy en la sucursal…" : "Consultando el periodo seleccionado…";
    updateControls();
    try {
      const params = new URLSearchParams(validation.values);
      if (section) params.set("section", section);
      if (page > 1) params.set("page", page);
      const response = await apiRequest(`${root.dataset.apiBase}${params.size ? `?${params}` : ""}`, { cache: "no-store" });
      if (requestId !== state.requestId) return false;
      const report = view.normalize(response, section);
      if (String(report.product_id ?? "") !== (validation.values.product_id ?? "")) {
        throw new Error("El producto del reporte no coincide con la consulta.");
      }
      if (String(report.client_id ?? "") !== (validation.values.client_id ?? "")
        || String(report.client?.id ?? "") !== (validation.values.client_id ?? "")) {
        throw new Error("El cliente del reporte no coincide con la consulta.");
      }
      state.report = report;
      state.reportFilters = { date_from: report.period.from, date_to: report.period.to, product_id: report.product_id, client_id: report.client_id, section };
      if (defaults) {
        fields.date_from.value = report.period.from;
        fields.date_to.value = "";
      }
      fields.product_id.value = String(report.product_id ?? "");
      fields.client_id.value = String(report.client_id ?? "");
      renderReport(report);
      return true;
    } catch (error) {
      if (requestId !== state.requestId) return false;
      state.report = null;
      state.reportFilters = null;
      status("error", "No pudimos cargar el reporte", error.message || "Vuelve a intentarlo en unos momentos.");
      ui.ReportPeriod.textContent = "La consulta no se completó.";
      message(error.message || "No se pudo consultar el reporte.", true);
      return false;
    } finally {
      if (requestId === state.requestId) {
        state.loading = false;
        updateControls();
      }
    }
  }

  async function downloadPdf() {
    if (state.loading || state.downloading || !state.report || !filtersMatch(formFilters(), state.reportFilters)) return;
    state.downloading = true;
    message();
    updateControls();
    try {
      const filters = { ...state.reportFilters };
      const url = buildReportPdfUrl(root.dataset.pdfUrl, filters);
      const headers = new Headers({ Accept: "application/pdf" });
      const token = authSession.getToken();
      if (token) headers.set("Authorization", `Bearer ${token}`);
      const response = await fetch(url, { headers, credentials: "same-origin", cache: "no-store" });
      const contentType = response.headers.get("content-type") || "";
      if (response.status === 401) {
        authSession.clear();
        window.dispatchEvent(new CustomEvent("auth:expired"));
      }
      if (!response.ok || !contentType.toLowerCase().includes("application/pdf")) {
        const error = contentType.includes("application/json") ? await response.json() : {};
        throw new Error(error.message || "No se pudo generar el PDF. Vuelve a intentarlo.");
      }
      const blobUrl = URL.createObjectURL(await response.blob());
      const link = document.createElement("a");
      link.href = blobUrl;
      const clientFile = filters.client_id && response.headers.get("content-disposition")?.match(/filename="([a-z0-9_-]+\.pdf)"/i)?.[1];
      const suffix = filters.client_id ? `-cliente-${filters.client_id}` : "";
      link.download = clientFile || `${view.filename(state.report)}${suffix}_${filters.date_from}${filters.date_to !== filters.date_from ? `_al_${filters.date_to}` : ""}.pdf`;
      document.body.append(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(blobUrl), 30000);
      message("El PDF está listo y se ha iniciado su descarga.");
    } catch (error) {
      message(error.message || "No se pudo descargar el PDF.", true);
    } finally {
      state.downloading = false;
      updateControls();
    }
  }

  ui.Filters.addEventListener("submit", (event) => { event.preventDefault(); void loadReport(); });
  ui.Today.addEventListener("click", () => { void loadReport(null); });
  ui.Retry.addEventListener("click", () => { void loadReport(state.lastFilters, state.section, state.page); });
  ui.DownloadPdf.addEventListener("click", () => { void downloadPdf(); });
  Object.values(fields).forEach((field) => {
    ["input", "change"].forEach((eventName) => field.addEventListener(eventName, () => {
      field.removeAttribute("aria-invalid");
      message();
      updateControls();
    }));
  });
  return { loadReport, downloadPdf, ready: loadReport(null) };
}
