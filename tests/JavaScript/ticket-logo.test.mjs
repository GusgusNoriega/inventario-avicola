import test from "node:test";
import assert from "node:assert/strict";
import { buildWeightControlTicketHtml } from "../../public/js/ticket-printer.js";
import { buildWeightControlTicketHtml as wholesaleTwo } from "../../public/js/despacho-mayorista-2-ticket-printer.js";
import { buildProductDispatchTicketHtml } from "../../public/js/despacho-productos-ticket-printer.js";
import { DEFAULT_LOGO, prepareTicketLogo } from "../../public/js/ticket-logo.js";
import { printTicketHtml } from "../../public/js/ticket-print-frame.js";

test("todos los formatos imprimen una sola imagen centrada antes del título", () => {
  for (const html of [
    buildWeightControlTicketHtml({ channel: "MINORISTA" }),
    buildWeightControlTicketHtml({ channel: "MAYORISTA" }),
    buildWeightControlTicketHtml({ operationType: "DEVOLUCION" }),
    wholesaleTwo({}),
    wholesaleTwo({ channel: "MINORISTA" }),
    buildProductDispatchTicketHtml({ code: "P-1" })
  ]) {
    assert.equal(html.match(/class="ticket-logo"/g)?.length, 1);
    assert.match(html, /<img class="ticket-logo"[^>]*logo-avicola-negro\.png[^>]*width:20mm[^>]*>\s*<h1/);
  }
});

function mockSettings(t, data) {
  const storage = globalThis.sessionStorage;
  Object.defineProperty(globalThis, "sessionStorage", {
    configurable: true, value: { getItem: () => null, removeItem() {} }
  });
  t.after(() => Object.defineProperty(globalThis, "sessionStorage", { configurable: true, value: storage }));
  return t.mock.method(globalThis, "fetch", async (url) => {
    assert.equal(url, "/api/v1/logo-tickets");
    return Response.json({ data });
  });
}

test("consulta la configuración vigente en cada reimpresión y espera la imagen", async (t) => {
  const settings = { png: "YWJj", width_mm: 38 };
  const request = mockSettings(t, settings);
  const image = { style: {}, removeAttribute() {}, decode: t.mock.fn(async () => {}) };
  await prepareTicketLogo(image);
  assert.equal(image.src, "data:image/png;base64,YWJj");
  assert.equal(image.style.width, "38mm");
  settings.png = null;
  settings.width_mm = 20;
  await prepareTicketLogo(image);
  assert.equal(image.src, DEFAULT_LOGO);
  assert.equal(image.style.width, "20mm");
  assert.equal(request.mock.callCount(), 2);
  assert.equal(image.decode.mock.callCount(), 2);
});

test("un logo ilegible cierra el marco y permite reintentar sin imprimir el ticket incompleto", async (t) => {
  mockSettings(t, { png: "mal", width_mm: 20 });
  const image = { style: {}, removeAttribute() {}, async decode() { throw new Error("PNG ilegible"); } };
  const frame = {
    setAttribute() {}, addEventListener(type, callback) { this.load = callback; },
    contentWindow: { document: { querySelector: () => image } }, remove: t.mock.fn()
  };
  const previous = globalThis.document;
  globalThis.document = { createElement: () => frame, body: { appendChild() {} } };
  t.after(() => { globalThis.document = previous; });
  const onError = t.mock.fn();
  printTicketHtml("", "Prueba", { onError });
  await frame.load();
  assert.equal(frame.remove.mock.callCount(), 1);
  assert.match(onError.mock.calls[0].arguments[0].message, /logo/);
});
