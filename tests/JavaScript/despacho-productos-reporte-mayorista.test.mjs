import test from "node:test";
import assert from "node:assert/strict";
import {
  mountWholesaleReport, normalizeWholesaleReport, renderWholesaleTable,
} from "../../public/js/despacho-productos-reporte-mayorista.js";

function report(section = "summary", productId = null, page = 1) {
  const totals = {
    received_count: 2, received_weight_kg: "2.345", dispatched_count: 1, dispatched_weight_kg: "1.234",
    amounts: [{ currency: "PEN", amount: "12.34" }],
  };
  const product = { ...totals, product_id: 7, product_name: "Pavo <grande>" };
  return {
    period: { from: "2026-12-15", to: "2026-12-15" }, branch: { name: "Principal" }, section,
    product_id: productId, summary: { ...totals, ticket_count: 1, product_count: 1 }, products: [product],
    details: section === "summary" ? [] : [{
      ...product, date_time: "2026-12-15 08:07:06", barcode: "9900000000011", weight_kg: "1.234",
      weight_source: "MANUAL", client: "<script>", truck_reference: "ABC-123", code: "CM-1", ...totals.amounts[0],
    }],
    pagination: section === "summary" ? null : { page, last_page: 2, total: 26 },
  };
}

test("separa las columnas por origen, conserva tres decimales y escapa datos históricos", () => {
  const summary = renderWholesaleTable(report());
  assert.match(summary, /Pavo &lt;grande&gt;/);
  assert.match(summary, /TOTAL DEL PERIODO/);
  assert.match(summary, /2\.345/);
  assert.match(summary, /PEN 12\.34/);
  const byClient = renderWholesaleTable({ ...report(), client_id: 4 });
  assert.match(byClient, /Despachos por producto/);
  assert.match(byClient, /PEN 12\.34/);
  assert.doesNotMatch(byClient, /Recibidas|Entrada|2\.345/);
  const receipts = renderWholesaleTable(report("receipts"));
  assert.match(receipts, /15\/12\/2026/);
  assert.match(receipts, /Manual/);
  assert.match(receipts, /data-delete-receipt="9900000000011"/);
  assert.doesNotMatch(summary, /data-delete-receipt/);
  assert.match(receipts, /9900000000011/);
  assert.doesNotMatch(receipts, /Cliente|Importe|ABC-123/);
  const trucks = renderWholesaleTable(report("dispatches"));
  assert.match(trucks, /ABC-123/);
  assert.match(trucks, /9900000000011/);
  assert.match(trucks, /PEN 12\.34/);
  assert.match(trucks, /&lt;script&gt;/);
  assert.doesNotMatch(trucks, /<script>|Manual|data-delete-receipt/);
});

test("rechaza una respuesta de otra sección o con detalle incompleto", () => {
  assert.throws(() => normalizeWholesaleReport(report("receipts"), "dispatches"), /incompleto/);
  assert.throws(() => normalizeWholesaleReport({ ...report("receipts"), pagination: null }, "receipts"), /incompleto/);
});

test("el PDF mayorista conserva los filtros y todas las páginas al elegir o quitar un cliente", async (t) => {
  const elements = new Map();
  const requests = [];
  const receipts = { dataset: { section: "receipts" }, setAttribute() {}, addEventListener() {} };
  const root = {
    dataset: { apiBase: "/despacho-productos/reporte-mayorista", pdfUrl: "/despacho-productos/reporte-mayorista/pdf" },
    querySelectorAll(selector) { return selector === "[data-section]" ? [receipts] : []; },
    querySelector(id) {
      if (!elements.has(id)) elements.set(id, {
        value: "", classList: { toggle() {} }, setAttribute() {}, removeAttribute() {},
        querySelector() { return {}; }, querySelectorAll() { return []; },
        addEventListener(event, callback) { this[event] = callback; },
      });
      return elements.get(id);
    },
  };
  const app = mountWholesaleReport(root, {
    apiRequest: async (path) => {
      requests.push(path);
      const params = new URL(path, "http://localhost").searchParams;
      const data = report(params.get("section"), Number(params.get("product_id")) || null, Number(params.get("page")) || 1);
      if (params.has("client_id")) {
        data.client_id = 4;
        data.client = { id: 4, name: "Mercado Central" };
      }
      return { data };
    },
    authSession: { getToken: () => null },
  });
  assert.equal(await app.ready, true);
  const product = root.querySelector("#pdgrProduct");
  product.value = "7";
  product.change();
  assert.equal(root.querySelector("#pdgrDownloadPdf").disabled, true);
  assert.equal(await app.loadReport(undefined, "dispatches", 2), true);
  assert.match(requests[1], /product_id=7&section=dispatches&page=2/);
  assert.equal(root.querySelector("#pdwrPage").textContent, "Página 2 de 2");
  assert.equal(root.querySelector("#pdwrNext").disabled, true);
  let url, filename;
  t.mock.method(globalThis, "fetch", async (input) => {
    url = new URL(input, "http://localhost");
    return new Response("%PDF", { headers: {
      "content-type": "application/pdf",
      "content-disposition": 'attachment; filename="reporte-mayorista-salidas-mercado-central-4-2026-12-15-2026-12-15.pdf"',
    } });
  });
  globalThis.document = {
    body: { append() {} },
    createElement: () => ({ click() { filename = this.download; }, remove() {} }),
  };
  globalThis.window = { setTimeout(callback) { callback(); } };
  t.after(() => { delete globalThis.document; delete globalThis.window; });
  await app.downloadPdf();
  assert.equal(url.pathname, root.dataset.pdfUrl);
  assert.deepEqual(Object.fromEntries(url.searchParams), {
    date_from: "2026-12-15", date_to: "2026-12-15", product_id: "7", section: "dispatches",
  });
  assert.equal(filename, "reporte-mayorista-salidas_2026-12-15.pdf");
  const client = root.querySelector("#pdgrClient");
  assert.equal(await app.loadReport(undefined, "receipts"), true);
  client.value = "4";
  client.change();
  assert.equal(receipts.disabled, true);
  assert.equal(root.querySelector("#pdwrClientHint").hidden, false);
  await app.downloadPdf();
  assert.equal(globalThis.fetch.mock.callCount(), 1);
  assert.equal(await app.loadReport(), true);
  assert.match(requests.at(-1), /product_id=7&client_id=4&section=dispatches/);
  assert.equal(await app.loadReport(undefined, "dispatches", 2), true);
  assert.match(requests.at(-1), /client_id=4&section=dispatches&page=2/);
  await app.downloadPdf();
  assert.deepEqual(Object.fromEntries(url.searchParams), {
    date_from: "2026-12-15", date_to: "2026-12-15", product_id: "7", client_id: "4", section: "dispatches",
  });
  assert.equal(filename, "reporte-mayorista-salidas-mercado-central-4-2026-12-15-2026-12-15.pdf");
  assert.equal(await app.loadReport(undefined, "summary"), true);
  assert.doesNotMatch(root.querySelector("#pdgrSummary").innerHTML, /Peso recibido/);
  client.value = "";
  client.change();
  assert.equal(receipts.disabled, false);
  assert.equal(root.querySelector("#pdwrClientHint").hidden, true);
  assert.equal(await app.loadReport(), true);
  assert.doesNotMatch(requests.at(-1), /client_id/);
  assert.match(root.querySelector("#pdgrSummary").innerHTML, /Peso recibido/);
  product.value = "";
  product.change();
  await app.downloadPdf();
  assert.equal(globalThis.fetch.mock.callCount(), 2);
});
