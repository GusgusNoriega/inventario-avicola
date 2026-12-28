import test from "node:test";
import assert from "node:assert/strict";
import { bindRetailReportClient } from "../../public/js/retail-report-client.js";

function report(t) {
  globalThis.window = new EventTarget();
  t.after(() => { delete globalThis.window; });
  const station = new EventTarget();
  const search = new EventTarget();
  const select = {
    value: "",
    options: [
      { value: "", textContent: "General · Todos los despachos" },
      { value: "publico-2", textContent: "Venta al público · Sin cliente (Minorista 2)" },
      { value: "10", textContent: "VENTA PUBLICO · 12000000" },
      { value: "11", textContent: "Lucía Pérez · 12345678" },
      { value: "12", textContent: "Lucía Pérez · 99887766" },
    ],
    get selectedOptions() { return this.options.filter(option => option.value === this.value); },
  };
  bindRetailReportClient(station, search, select);
  return {
    select,
    available: () => select.options.filter(o => !o.hidden && !o.disabled).map(o => o.value),
    find(value) { search.value = value; search.dispatchEvent(new Event("input")); },
    module(value) { station.value = value; station.dispatchEvent(new Event("change")); },
  };
}

test("el reporte general separa la ficha Venta Público de los despachos sin cliente de Minorista 2", t => {
  const form = report(t);
  assert.deepEqual(form.available(), ["", "publico-2", "10", "11", "12"]);
  assert.equal(form.select.required, false);
  form.module("2");
  form.find("venta  público");
  assert.deepEqual(form.available(), ["publico-2", "10"]);
  form.select.value = "publico-2";
  form.module("1");
  assert.deepEqual(form.available(), ["10"]);
  assert.equal(form.select.value, "");
  assert.equal(form.select.required, true);
  form.find("Venta al Público");
  assert.deepEqual(form.available(), ["10"]);
  form.select.value = "10";
  form.module("2");
  assert.equal(form.select.value, "10");
});

test("buscar por nombre o documento exige elegir la ficha y limpiar restaura General", t => {
  const form = report(t);
  form.find("lucia pereZ");
  assert.deepEqual(form.available(), ["11", "12"]);
  form.select.value = "11";
  form.find("99887");
  assert.deepEqual(form.available(), ["12"]);
  assert.equal(form.select.value, "");
  assert.equal(form.select.required, true);
  form.find("inexistente");
  assert.deepEqual(form.available(), []);
  assert.equal(form.select.required, true);
  assert.equal(form.select.options[0].textContent, "Sin coincidencias");
  form.find("");
  assert.equal(form.select.value, "");
  assert.equal(form.select.required, false);
  assert.equal(form.select.options[0].textContent, "General · Todos los despachos");
});
