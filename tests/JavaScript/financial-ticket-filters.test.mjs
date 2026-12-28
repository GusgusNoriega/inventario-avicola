import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";

const source = readFileSync(new URL("../../public/js/finanzas-tickets.js", import.meta.url), "utf8");
const functions = source.slice(source.indexOf("function syncClientFilter"), source.indexOf("function invalidateTicketRequests"));

function form() {
  const fields = ["ticket", "client", "status", "module", "product", "saleType", "from", "until", "bulkOpen"];
  const elements = Object.fromEntries(fields.map(key => [key, { value: "" }]));
  elements.status.value = "VIGENTES";
  const state = { filterClientId: null, total: 31, priceTypes: [{ id: 8 }] };
  const bind = new Function("elements", "state", "canManage", "closeFilterClientSuggestions", functions +
    "return { currentFilters, syncClientFilter, validateFilters, queryFor, filterSnapshot, updateBulkAvailability };");
  return { elements, state, ...bind(elements, state, true, () => {}) };
}

test("cada filtro nuevo permite consultar por sí solo y respeta el rango completo", () => {
  for (const [key, value] of [["module", "MINORISTA_2"], ["product", "8"], ["saleType", "PUBLICO"]]) {
    const f = form();
    assert.ok(f.validateFilters(f.currentFilters()));
    f.elements[key].value = value;
    assert.equal(f.validateFilters(f.currentFilters()), "");
    f.elements.from.value = "2026-12-28T10:00";
    assert.ok(f.validateFilters(f.currentFilters()));
  }
});

test("paginar usa los filtros consultados y un cambio bloquea el ajuste de precios", () => {
  const f = form();
  f.elements.module.value = "MINORISTA_2";
  f.elements.product.value = "8";
  f.elements.saleType.value = "PUBLICO";
  f.state.appliedFilters = f.filterSnapshot(f.currentFilters());
  f.updateBulkAvailability();
  assert.equal(f.elements.bulkOpen.disabled, false);
  for (const key of ["module", "product", "saleType"]) {
    const old = f.elements[key].value;
    f.elements[key].value = "";
    f.updateBulkAvailability();
    assert.equal(f.elements.bulkOpen.disabled, true);
    assert.deepEqual(Object.fromEntries(f.queryFor(f.state.appliedFilters, 2)), {
      page: "2", estado: "VIGENTES", modulo: "MINORISTA_2", producto_id: "8", tipo_venta: "PUBLICO"
    });
    f.elements[key].value = old;
  }
});

test("sin cliente elimina la ficha elegida y permite volver a buscar al cambiar el tipo", () => {
  const f = form();
  f.state.filterClientId = 5;
  f.elements.client.value = "Venta Público";
  f.elements.saleType.value = "SIN_CLIENTE";
  f.syncClientFilter();
  assert.equal(f.elements.client.disabled, true);
  assert.deepEqual(Object.fromEntries(f.queryFor(f.currentFilters(), 1)), {
    page: "1", estado: "VIGENTES", tipo_venta: "SIN_CLIENTE"
  });
  f.elements.saleType.value = "";
  f.syncClientFilter();
  assert.equal(f.elements.client.disabled, false);
});

test("en un ticket mixto se destaca solo el subtotal del producto consultado", () => {
  const render = new Function("escapeHtml", "formatUnitPrice", "formatMoney",
    source.slice(source.indexOf("function pricesHtml"), source.indexOf("function statusHtml")) +
    "return pricesHtml;")(String, String, amount => "S/ " + amount);
  const ticket = { currency: "PEN", prices: [
    { chicken_type: { id: 2, name: "Pollo" }, price_kg: "8.00", subtotal: "56.00" },
    { chicken_type: { id: 8, name: "Pavo" }, price_kg: "10.00", subtotal: "95.00" }
  ] };
  const html = render(ticket, "8");
  assert.ok(html.includes("Pollo") && html.includes("Pavo"));
  assert.ok(html.includes("Subtotal S/ 95.00"));
  assert.ok(!html.includes("Subtotal S/ 56.00"));
  assert.ok(!render(ticket, "").includes("Subtotal"));
});
