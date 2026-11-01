import assert from "node:assert/strict";
import test from "node:test";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import * as contract from "../../public/js/product-dispatch-customer-display.js";
import { formatWeightValue } from "../../public/js/despacho-productos-despacho-utils.js";
import { createProductCustomerDisplayWindowPlacement } from "../../public/js/product-dispatch-customer-display-window.js";

const consumerSource = readFileSync(new URL("../../public/js/despacho-productos-pantalla-cliente.js", import.meta.url), "utf8");
const dispatchSource = readFileSync(new URL("../../public/js/despacho-productos-despacho.js", import.meta.url), "utf8");

function consumerHarness() {
  let now = Date.parse("2026-11-01T15:00:00Z");
  const elements = new Map();
  const intervals = [];
  const channels = [];
  const storage = new Map();
  const listeners = new Map();
  function element() {
    return {
      textContent: "", children: [],
      classList: { add() {}, remove() {}, toggle() {} },
      addEventListener() {}, setAttribute() {}, close() {},
      append(...children) { this.children.push(...children); },
      replaceChildren(...children) { this.children = children; }
    };
  }
  class Clock extends Date { static now() { return now; } }
  const context = vm.createContext({
    ...contract, formatWeightValue, createProductCustomerDisplayWindowPlacement,
    productDispatchCustomerDisplayIsPrinting: (payload) => contract.productDispatchCustomerDisplayIsPrinting(payload, now),
    initializeProductCustomerDisplayTypography: () => ({ close() {} }),
    Date: Clock, URLSearchParams,
    location: { search: "?branch=4&user=17&source=dispatch-a" },
    document: {
      body: { dataset: { authenticatedUserId: "17" } },
      documentElement: {}, fullscreenElement: null,
      getElementById(id) {
        if (!elements.has(id)) elements.set(id, element());
        return elements.get(id);
      },
      createElement: element, createDocumentFragment: element,
      addEventListener() {}
    },
    localStorage: {
      getItem: (key) => storage.get(key) ?? null,
      setItem: (key, value) => storage.set(key, value),
      removeItem: (key) => storage.delete(key)
    },
    BroadcastChannel: class {
      constructor() { channels.push(this); }
      addEventListener(type, callback) { this.receive = callback; }
      postMessage() {}
    },
    addEventListener: (type, callback) => listeners.set(type, callback),
    setInterval: (callback) => intervals.push(callback),
    setTimeout() {}, clearTimeout() {}
  });
  vm.runInContext(consumerSource.replace(/^import[\s\S]*?;\r?\n/gm, ""), context);
  const receive = (payload) => channels[0].receive({ data: payload });
  return {
    get now() { return now; },
    text: (id) => elements.get(`productCustomerDisplay${id}`).textContent,
    receive,
    payload(overrides = {}) {
      return contract.buildProductDispatchCustomerDisplayPayload({
        branchId: 4, userId: 17, producerId: "dispatch-a", producerInstance: 1,
        revision: 1, updatedAt: new Date(now).toISOString(),
        companyTitle: "Empresa de prueba",
        activeList: { customer: "Cliente de prueba", rows: [{ name: "Pollo", quantity: 2, netWeightKg: 4, amount: 40 }] },
        ...overrides
      });
    },
    advance(milliseconds) { now += milliseconds; intervals.forEach((callback) => callback()); }
  };
}

test("la pantalla conserva cliente y total durante una impresión que supera los ocho segundos", () => {
  const h = consumerHarness();
  h.receive(h.payload({ printingUntil: h.now + 120000 }));
  h.advance(10000);
  assert.equal(h.text("Customer"), "Cliente de prueba");
  assert.equal(h.text("ListAmount"), "S/ 40.00");
  assert.equal(h.text("Status"), "Imprimiendo ticket…");
  h.receive(h.payload({ revision: 2, printingUntil: 0 }));
  assert.equal(h.text("Status"), "En vivo");
  h.advance(10000);
  assert.equal(h.text("Status"), "Esperando despacho");
});

test("acepta el aviso de impresión entregado después de una pausa del navegador", () => {
  const h = consumerHarness();
  const payload = h.payload({ printingUntil: h.now + 120000 });
  h.advance(15000);
  h.receive(payload);
  assert.equal(h.text("Customer"), "Cliente de prueba");
  h.advance(10000);
  assert.equal(h.text("Status"), "Imprimiendo ticket…");
});

test("una impresión sin respuesta no conserva datos del cliente indefinidamente", () => {
  const h = consumerHarness();
  h.receive(h.payload({ printingUntil: h.now + 120000 }));
  h.advance(120001);
  assert.equal(h.text("Status"), "Esperando despacho");
  assert.equal(h.text("Customer"), "Venta al público");
});

test("un cierre real de despacho limpia la pantalla incluso si estaba imprimiendo", () => {
  const h = consumerHarness();
  h.receive(h.payload({ printingUntil: h.now + 120000 }));
  h.receive({ type: contract.PRODUCT_DISPATCH_CUSTOMER_DISPLAY_RESET_TYPE, branchId: "4", userId: "17", producerId: "dispatch-a" });
  assert.equal(h.text("Status"), "Despacho cerrado");
  assert.equal(h.text("Customer"), "Venta al público");
});

test("una impresión de otra estación no prolonga la vida de los datos ni reemplaza al cliente", () => {
  const h = consumerHarness();
  h.receive(h.payload());
  h.receive(h.payload({ revision: 2, producerId: "dispatch-b", printingUntil: h.now + 120000 }));
  h.advance(10000);
  assert.equal(h.text("Status"), "Esperando despacho");
});

test("rechaza plazos de impresión ilimitados, inválidos o fechados en el futuro", () => {
  const h = consumerHarness();
  for (const printingUntil of [null, undefined, -1, NaN, Infinity, h.now + 120001]) {
    assert.equal(contract.productDispatchCustomerDisplayIsPrinting(h.payload({ printingUntil }), h.now), false);
  }
  assert.equal(contract.productDispatchCustomerDisplayIsPrinting(h.payload({
    updatedAt: new Date(h.now + 6000).toISOString(), printingUntil: h.now + 120000
  }), h.now), false);
});

function dispatchFunction(name) {
  const start = dispatchSource.indexOf(`function ${name}(`);
  assert.ok(start >= 0);
  const end = dispatchSource.indexOf("\nfunction ", start + 1);
  const asyncEnd = dispatchSource.indexOf("\nasync function ", start + 1);
  return dispatchSource.slice(start, Math.min(...[end, asyncEnd].filter((value) => value > start)));
}

test("Pantalla reutiliza la ventana sin navegar, y permite abrirla nuevamente si el usuario la cierra", () => {
  const opened = [];
  let focused = 0;
  const context = vm.createContext({
    URL, state: { loading: false },
    elements: { openCustomerDisplay: { href: "https://example.test/despacho-productos/pantalla-cliente" } },
    location: { href: "https://example.test/despacho-productos/despacho" },
    productCustomerDisplayBranchId: "4", currentUserId: "17",
    PRODUCT_CUSTOMER_DISPLAY_PRODUCER_ID: "dispatch-a",
    productCustomerDisplayWindow: null, productCustomerDisplayWindowUrl: "",
    publishProductCustomerDisplayState() {}, setMessage() { assert.fail("No hay bloqueo del navegador"); },
    open(...args) { const popup = { closed: false, focus() { focused++; } }; opened.push({ args, popup }); return popup; }
  });
  vm.runInContext(dispatchFunction("openProductCustomerDisplay"), context);
  context.openProductCustomerDisplay({ preventDefault() {} });
  context.openProductCustomerDisplay({ preventDefault() {} });
  assert.equal(opened.length, 1);
  assert.equal(focused, 2);
  opened[0].popup.closed = true;
  context.openProductCustomerDisplay({ preventDefault() {} });
  assert.equal(opened.length, 2);
  assert.equal(new URL(opened[1].args[0]).searchParams.get("source"), "dispatch-a");
});

test("cada impresión y reintento publica inicio y fin sin terminar otra impresión pendiente", () => {
  const jobs = new Map();
  const published = [];
  const context = vm.createContext({
    productCustomerDisplayPrintJobs: jobs,
    PRODUCT_DISPATCH_CUSTOMER_DISPLAY_PRINT_TTL_MS: 120000,
    publishProductCustomerDisplayState(force) { published.push({ force, jobs: jobs.size }); }
  });
  vm.runInContext(dispatchFunction("productCustomerDisplayPrintOptions"), context);
  const first = context.productCustomerDisplayPrintOptions();
  const second = context.productCustomerDisplayPrintOptions();
  assert.equal(first.focus, false);
  first.onBeforePrint(); second.onBeforePrint(); first.onAfterPrint(); second.onAfterPrint();
  assert.deepEqual(published, [
    { force: true, jobs: 1 }, { force: true, jobs: 2 },
    { force: true, jobs: 1 }, { force: true, jobs: 0 }
  ]);
  for (const name of ["saveActiveDraft", "retryPrint"]) {
    assert.match(dispatchFunction(name), /\.\.\.productCustomerDisplayPrintOptions\(\)/);
  }
});
