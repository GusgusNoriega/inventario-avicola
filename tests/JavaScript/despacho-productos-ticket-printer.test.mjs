import assert from "node:assert/strict";
import test from "node:test";

import {
  buildProductDispatchTicketHtml,
  groupTicketItems,
  printProductDispatchTicket
} from "../../public/js/despacho-productos-ticket-printer.js";

test("la plantilla exclusiva de productos imprime control, lista y sus dos tablas", () => {
  const html = buildProductDispatchTicketHtml({
    data: {
      code: "PD-20260828-001",
      registered_at: "2026-08-28T10:00:00-05:00",
      product_ticket_title: "LA CENTRAL DEL\nPALACIO DE LOS POLLOS",
      ticket_title: "TÍTULO GENERAL QUE NO DEBE USARSE",
      client: { name: "Venta al público" },
      list_number: 3,
      currency: "S/",
      weighings: [
        {
          product_id: 7,
          variation_id: 71,
          quantity: 2,
          product: { id: 7, name: "Pavo" },
          variation: { id: 71, name: "Grande" },
          price_mode: "POR_KG",
          unit_price: "21.0000",
          read_weight_kg: "99.111",
          waste_total_grams: 850,
          tare_grams: 500,
          net_weight_kg: "10.080",
          amount: "211.68"
        },
        {
          product_id: 7,
          variation_id: 71,
          quantity: 1,
          product: { id: 7, name: "Pavo" },
          variation: { id: 71, name: "Grande" },
          price_mode: "POR_KG",
          unit_price: "21.00",
          net_weight_kg: "0.920",
          amount: "19.32"
        },
        {
          product_id: 9,
          quantity: 6,
          product: { id: 9, name: "Huevo" },
          price_mode: "POR_UNIDAD",
          unit_price: "0.8000",
          net_weight_kg: "1.012",
          amount: "4.80"
        }
      ],
      totals: { amount: "235.80" },
      ticket_message: "Gracias por su compra"
    }
  });

  assert.match(html, /LA CENTRAL DEL\nPALACIO DE LOS POLLOS/);
  assert.doesNotMatch(html, /TÍTULO GENERAL QUE NO DEBE USARSE/);
  assert.match(html, /CONTROL DE DESPACHO/);
  assert.doesNotMatch(html, /CAMIONES|DESTINATARIO|DESPACHADOR/);
  assert.match(html, /CONTROL DE PESO/);
  assert.match(html, /PD-20260828-001/);
  assert.match(html, /VENTA AL PÚBLICO - 3/);

  assert.equal((html.match(/<table/g) || []).length, 2);
  assert.match(html, /<table class="summary">[\s\S]*<th>TIPO<\/th><th>C\/A<\/th><th>P NETO<\/th>/);
  assert.match(html, /<table class="details">[\s\S]*<th>PRODUCTO<\/th><th>C\/A<\/th><th>P NETO<\/th><th>PRECIO<\/th><th>TOTAL<\/th>/);

  assert.equal((html.match(/Grande/g) || []).length, 3);
  assert.doesNotMatch(html, />Pavo · Grande</);
  assert.match(html, /10\.08/);
  assert.match(html, /0\.92/);
  assert.match(html, /<table class="details">[\s\S]*Grande<\/td>\s*<td class="number">3<\/td>\s*<td class="number">11<\/td>\s*<td class="number price">21<\/td>\s*<td class="number strong">231\.00<\/td>/);
  assert.doesNotMatch(html, /\/kg|\/und/);
  assert.match(html, /<td class="number">1\.01<\/td>/);
  assert.doesNotMatch(html, /1\.012/);
  assert.match(html, /TOT S\/<\/span><span>235\.80/);
  assert.match(html, /<p class="footer">Gracias por su compra<\/p>/);
  assert.doesNotMatch(html, />Merma</);
  assert.doesNotMatch(html, />Tara</);
  assert.doesNotMatch(html, /99\.111/);
  assert.doesNotMatch(html, /850|500/);
  assert.doesNotMatch(html, /merma|tara/i);
  assert.doesNotMatch(html, /Peso le[ií]do/i);
  assert.match(html, /body\{[^}]*font:10\.5px\/1\.15/);
  assert.match(html, /h1\{[^}]*font-size:15px/);
});

test("camiones identifica al destinatario y conserva gramos y precios de catálogo al agrupar", () => {
  const item = {
    product: { id: 7, name: "Pavo" }, quantity: 1, price_mode: "POR_KG",
    weight_source: "RECEPCION", unit_price: 18.1234, net_weight_kg: 12.345, amount: 223.73
  };
  const ticket = {
    code: "CM-20261215-001", dispatch_type: "CAMIONES", station: 3,
    list_number: 2, truck_reference: "ABC-123 <sur>",
    product_ticket_title: "AVÍCOLA", ticket_message: "Gracias por su compra",
    client: { name: "Mercado & Hijos" }, creator: { name: "Luis <A>" },
    registered_at: "2026-12-15T10:00:00-05:00",
    weighings: [
      { ...item, barcode: "9900000000013" },
      { ...item, barcode: "9900000000020", net_weight_kg: 1.234, amount: 22.36 },
      { ...item, barcode: "9900000000037", unit_price: 18.1235, amount: 223.73 }
    ],
    totals: { amount: 469.82, net_weight_kg: 25.924 }
  };
  const html = buildProductDispatchTicketHtml({ data: ticket });
  assert.match(html, /logo-avicola-negro\.png[^>]*>\s*<h1>AVÍCOLA<\/h1>/);
  assert.match(html, /DESPACHO MAYORISTA \/ CAMIONES/);
  assert.match(html, /CM-20261215-001/);
  assert.match(html, /DESTINATARIO[\s\S]*<strong>MERCADO &amp; HIJOS<\/strong>/);
  assert.match(html, /CARGA 2 · CAMIÓN \/ REF\. ABC-123 &lt;sur&gt;/);
  assert.match(html, /DESPACHADOR Luis &lt;A&gt;/);
  assert.match(html, /<table class="summary">[\s\S]*>12\.345<[\s\S]*>1\.234</);
  const details = html.split('<table class="details">')[1];
  assert.equal((details.match(/<td class="product">Pavo<\/td>/g) || []).length, 2);
  assert.match(details, />13\.579<[\s\S]*>18\.1234<[\s\S]*>246\.09</);
  assert.match(details, />12\.345<[\s\S]*>18\.1235<[\s\S]*>223\.73</);
  assert.match(details, /TOT S\/<\/span><span>469\.82/);
  assert.match(details, /Gracias por su compra/);
  assert.equal(buildProductDispatchTicketHtml({ data: { ticket } }, { logoView: "tickets" }), html);
});

test("camiones conserva el logo del primer despacho al reimprimir una venta al público", async (t) => {
  const h = printerLifecycleHarness(t);
  const storage = Object.getOwnPropertyDescriptor(globalThis, "sessionStorage");
  Object.defineProperty(globalThis, "sessionStorage", {
    configurable: true, value: { getItem: () => null, removeItem() {} }
  });
  t.after(() => {
    if (storage) Object.defineProperty(globalThis, "sessionStorage", storage);
    else delete globalThis.sessionStorage;
  });
  const request = t.mock.method(globalThis, "fetch", async () => Response.json({
    data: { enabled: true, width_mm: 20, png: null }
  }));
  const image = { style: {}, removeAttribute() {}, async decode() {} };
  let loading;
  document.body.appendChild = frame => {
    frame.contentWindow.document = { querySelector: () => image };
    loading = frame.listeners.load();
  };
  const ticket = {
    code: "CM-20261215-002", dispatch_type: "CAMIONES", list_number: 1,
    truck_reference: null, customer_label: "Venta al público"
  };
  printProductDispatchTicket(ticket, { ...h.options, logoView: "tickets" });
  await loading;
  h.run(150);
  assert.equal(request.mock.calls[0].arguments[0], "/api/v1/despacho-productos/logo-tickets?view=despacho_1");
  assert.match(image.src, /logo-avicola-negro\.png$/);
  assert.match(h.frames[0].srcdoc, /DESPACHO MAYORISTA \/ CAMIONES/);
  assert.match(h.frames[0].srcdoc, /VENTA AL PÚBLICO/);
  assert.doesNotMatch(h.frames[0].srcdoc, /CAMIÓN \/ REF\./);
  assert.deepEqual(h.calls, ["before", "print", "success"]);
});

test("el resumen agrupa solo pesadas equivalentes y conserva su orden", () => {
  const grouped = groupTicketItems([
    {
      product: { id: 1, name: "Pollo" },
      variation: { id: 10, name: "Gallo" },
      quantity: 1,
      price_mode: "POR_KG",
      unit_price: 5.5,
      net_weight_kg: 1.2,
      amount: 6.6
    },
    {
      product: { id: 1, name: "Pollo" },
      variation: { id: 10, name: "Gallo" },
      quantity: 2,
      price_mode: "POR_KG",
      unit_price: 5.5,
      net_weight_kg: 2.345,
      amount: 12.9
    },
    {
      product: { id: 1, name: "Pollo" },
      variation: { id: 10, name: "Gallo" },
      quantity: 1,
      price_mode: "POR_KG",
      unit_price: 6,
      net_weight_kg: 1,
      amount: 6
    },
    {
      product: { id: 1, name: "Pollo" },
      variation: { id: 11, name: "Milanesa" },
      quantity: 1,
      price_mode: "POR_KG",
      unit_price: 5.5,
      net_weight_kg: 0.5,
      amount: 2.75
    },
    {
      product: { id: 2, name: "Pollo" },
      variation: { id: 10, name: "Gallo" },
      quantity: 1,
      price_mode: "POR_KG",
      unit_price: 5.5,
      net_weight_kg: 0.4,
      amount: 2.2
    },
    {
      product: { id: 3, name: "Huevo" },
      quantity: 2,
      price_mode: "POR_UNIDAD",
      unit_price: 0.8,
      net_weight_kg: 0.4,
      amount: 1.6
    },
    {
      product: { id: 3, name: "Huevo" },
      quantity: 3,
      price_mode: "POR_UNIDAD",
      unit_price: 0.8,
      net_weight_kg: 0.6,
      amount: 2.4
    }
  ]);

  assert.equal(grouped.length, 5);
  assert.equal(grouped[0].variation.name, "Gallo");
  assert.equal(grouped[0].quantity, 3);
  assert.equal(grouped[0].net_weight_kg, 3.545);
  assert.equal(grouped[0].amount, 19.5);
  assert.equal(grouped[1].unit_price, 6);
  assert.equal(grouped[2].variation.name, "Milanesa");
  assert.equal(grouped[3].product.id, 2);
  assert.equal(grouped[4].quantity, 5);
  assert.equal(grouped[4].net_weight_kg, 1);
  assert.equal(grouped[4].amount, 4);
});

test("el ticket muestra máximo dos decimales y redondea después de agrupar los gramos originales", () => {
  const ticket = {
    code: "PD-PRECISION",
    registered_at: "2026-08-28T10:00:00-05:00",
    weighings: [
      {
        product_id: 1,
        product_name: "Pollo",
        quantity: 1,
        price_mode: "POR_KG",
        unit_price: "10.00",
        net_weight_kg: "1.234",
        amount: "12.34"
      },
      {
        product_id: 1,
        product_name: "Pollo",
        quantity: 1,
        price_mode: "POR_KG",
        unit_price: "10.00",
        net_weight_kg: "1.234",
        amount: "12.34"
      }
    ],
    totals: { amount: "24.68" }
  };
  const original = structuredClone(ticket);
  const grouped = groupTicketItems(ticket.weighings);
  const html = buildProductDispatchTicketHtml(ticket);
  const summary = html.match(/<table class="summary">([\s\S]*?)<\/table>/)?.[1] || "";
  const details = html.match(/<table class="details">([\s\S]*?)<\/table>/)?.[1] || "";
  const numericCells = [...html.matchAll(/<td class="number[^"]*">([^<]+)<\/td>/g)].map((match) => match[1]);

  assert.equal(grouped[0].net_weight_kg, 2.468, "La agrupación debe conservar los gramos originales.");
  assert.deepEqual(ticket, original, "La presentación no debe modificar el ticket recibido.");
  assert.equal((summary.match(/<td class="number">1\.23<\/td>/g) || []).length, 2);
  assert.match(details, /<td class="number">2\.47<\/td>/);
  assert.doesNotMatch(details, /<td class="number">2\.46<\/td>/);
  assert.ok(numericCells.length > 0);
  assert.ok(numericCells.every((value) => /^\d+(?:\.\d{1,2})?$/.test(value)), "Todas las celdas numéricas deben usar máximo dos decimales.");
  assert.match(html, /TOT S\/<\/span><span>24\.68<\/span>/);
});

test("el título propio y los datos del ticket se escapan antes de imprimir", () => {
  const html = buildProductDispatchTicketHtml({
    data: {
      code: "PD-002",
      registered_at: "2026-08-28T10:00:00-05:00",
      product_ticket_title: "<img src=x onerror=alert(1)>",
      customer_label: "Venta <b>especial</b>",
      list_number: 1,
      weighings: [{
        quantity: 1,
        product: { name: "<script>alert('producto')</script>" },
        price_mode: "POR_UNIDAD",
        unit_price: 0.8,
        net_weight_kg: 1.012,
        amount: 0.8
      }],
      totals: { amount: 0.8 }
    }
  }, {
    productTicketTitle: "TÍTULO DE RESPALDO"
  });

  assert.match(html, /&lt;img src=x onerror=alert\(1\)&gt;/);
  assert.match(html, /VENTA &lt;B&gt;ESPECIAL&lt;\/B&gt; - 1/);
  assert.match(html, /&lt;script&gt;alert\(&#039;producto&#039;\)&lt;\/script&gt;/);
  assert.doesNotMatch(html, /TÍTULO DE RESPALDO/);
  assert.doesNotMatch(html, /<img src=x onerror=alert\(1\)>/);
  assert.doesNotMatch(html, /<script>alert\('producto'\)<\/script>/);
});

test("el impresor tolera una respuesta envuelta como data.ticket", () => {
  const html = buildProductDispatchTicketHtml({ data: { ticket: {
    code: "PD-ENVUELTO",
    product_ticket_title: "CONTROL AVÍCOLA",
    customer_label: "Venta al público",
    list_number: 5,
    registered_at: "2026-08-28T10:00:00-05:00",
    weighings: [],
    totals: { amount: 0 }
  } } });

  assert.match(html, /CONTROL AVÍCOLA/);
  assert.match(html, /VENTA AL PÚBLICO - 5/);
  assert.match(html, /PD-ENVUELTO/);
  assert.equal((html.match(/Sin detalle/g) || []).length, 2);
});

test("un mensaje nulo del ticket elimina un pie almacenado previamente", () => {
  const html = buildProductDispatchTicketHtml({
    data: {
      code: "PD-SIN-PIE",
      ticket_message: null,
      weighings: [],
      totals: { amount: 0 }
    }
  }, {
    ticketMessage: "Mensaje anterior del catálogo"
  });

  assert.doesNotMatch(html, /Mensaje anterior del catálogo/);
  assert.doesNotMatch(html, /class="footer"/);
});

test("la impresión usa un marco oculto y abre directamente el diálogo del navegador", () => {
  const previousDocument = globalThis.document;
  const previousWindow = globalThis.window;
  const frameListeners = {};
  const printListeners = {};
  let appendedFrame = null;
  let removed = 0;
  let focused = 0;
  let printed = 0;
  let succeeded = 0;
  let clearedTimer = null;

  const printWindow = {
    addEventListener(type, listener) {
      printListeners[type] = listener;
    },
    focus() {
      focused += 1;
    },
    print() {
      printed += 1;
    }
  };
  const frame = {
    className: "",
    title: "",
    srcdoc: "",
    contentWindow: printWindow,
    setAttribute() {},
    addEventListener(type, listener) {
      frameListeners[type] = listener;
    },
    remove() {
      removed += 1;
    }
  };

  globalThis.document = {
    createElement(tagName) {
      assert.equal(tagName, "iframe");
      return frame;
    },
    body: {
      appendChild(node) {
        appendedFrame = node;
        frameListeners.load();
      }
    }
  };
  globalThis.window = {
    setTimeout(callback, delay) {
      if (delay < 1000) callback();
      return delay;
    },
    clearTimeout(timer) {
      clearedTimer = timer;
    }
  };

  try {
    assert.equal(printProductDispatchTicket({
      data: {
        code: "PD-DIRECTO",
        weighings: [],
        totals: { amount: 0 }
      }
    }, {
      onSuccess() {
        succeeded += 1;
      }
    }), true);

    assert.equal(appendedFrame, frame);
    assert.equal(frame.className, "ticket-print-frame");
    assert.equal(frame.title, "Impresión de PD-DIRECTO");
    assert.match(frame.srcdoc, /<!doctype html>/i);
    assert.doesNotMatch(frame.srcdoc, /window\.print\(\)|<script/i);
    assert.equal(focused, 1);
    assert.equal(printed, 1);
    assert.equal(succeeded, 1);
    assert.equal(removed, 0);

    printListeners.afterprint();
    assert.equal(clearedTimer, 60000);
    assert.equal(removed, 1);
  } finally {
    if (previousDocument === undefined) delete globalThis.document;
    else globalThis.document = previousDocument;
    if (previousWindow === undefined) delete globalThis.window;
    else globalThis.window = previousWindow;
  }
});

function printerLifecycleHarness(t, { failPrint = false, missingWindow = false } = {}) {
  const previousDocument = globalThis.document;
  const previousWindow = globalThis.window;
  t.after(() => {
    if (previousDocument === undefined) delete globalThis.document;
    else globalThis.document = previousDocument;
    if (previousWindow === undefined) delete globalThis.window;
    else globalThis.window = previousWindow;
  });
  const calls = [];
  const frames = [];
  const timers = new Map();
  let sequence = 0;
  globalThis.document = {
    createElement(tag) {
      assert.equal(tag, "iframe");
      const listeners = {};
      const printListeners = {};
      const frame = {
        setAttribute() {},
        addEventListener(type, callback) { listeners[type] = callback; },
        remove() { calls.push("remove"); },
        listeners, printListeners,
        contentWindow: missingWindow ? null : {
          addEventListener(type, callback) { printListeners[type] = callback; },
          focus() { calls.push("focus"); },
          print() { calls.push("print"); if (failPrint) throw new Error("Impresora no disponible"); }
        }
      };
      frames.push(frame);
      return frame;
    },
    body: { appendChild(frame) { frame.listeners.load(); } }
  };
  globalThis.window = {
    setTimeout(callback, delay) { const id = ++sequence; timers.set(id, { callback, delay }); return id; },
    clearTimeout(id) { timers.delete(id); }
  };
  return {
    calls, frames, timers,
    options: {
      focus: false,
      onBeforePrint: () => calls.push("before"),
      onAfterPrint: () => calls.push("after"),
      onSuccess: () => calls.push("success"),
      onError: () => calls.push("error")
    },
    run(delay) {
      for (const [id, timer] of [...timers]) {
        if (timer.delay !== delay) continue;
        timers.delete(id);
        timer.callback();
      }
    }
  };
}

test("el despacho imprime sin enfocar el marco y termina una sola vez al cerrar o cancelar el diálogo", (t) => {
  const h = printerLifecycleHarness(t);
  printProductDispatchTicket({ code: "PD-PRUEBA" }, h.options);
  h.run(150);
  assert.deepEqual(h.calls, ["before", "print", "success"]);
  h.frames[0].printListeners.afterprint();
  h.frames[0].printListeners.afterprint();
  assert.deepEqual(h.calls, ["before", "print", "success", "remove", "after"]);
  assert.equal(h.timers.size, 0);
});

test("una excepción de impresión libera el estado y permite reintentar el mismo ticket", (t) => {
  const h = printerLifecycleHarness(t, { failPrint: true });
  const ticket = { code: "PD-REINTENTO" };
  printProductDispatchTicket(ticket, h.options);
  h.run(150);
  assert.deepEqual(h.calls, ["before", "print", "remove", "after", "error"]);
  printProductDispatchTicket(ticket, h.options);
  h.run(150);
  assert.equal(h.frames.length, 2);
  assert.equal(h.frames[0].srcdoc, h.frames[1].srcdoc);
  assert.equal(h.calls.filter((call) => call === "after").length, 2);
});

test("la limpieza de respaldo libera la impresión aunque el navegador no emita afterprint", (t) => {
  const h = printerLifecycleHarness(t);
  printProductDispatchTicket({ code: "PD-RESPALDO" }, h.options);
  h.run(150);
  h.run(60000);
  h.frames[0].printListeners.afterprint();
  assert.equal(h.calls.filter((call) => call === "after").length, 1);
  assert.equal(h.calls.filter((call) => call === "remove").length, 1);
});

test("si el marco no carga, informa el error sin anunciar una impresión activa", (t) => {
  const h = printerLifecycleHarness(t, { missingWindow: true });
  printProductDispatchTicket({ code: "PD-ERROR" }, h.options);
  assert.deepEqual(h.calls, ["remove", "error"]);
});
