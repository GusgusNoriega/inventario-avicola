import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { setImmediate } from "node:timers/promises";

const view = readFileSync(new URL("../../resources/views/finanzas-movimiento.blade.php", import.meta.url), "utf8");

class Field {
  value = "";
  selectedOptions = [];
  classList = { toggle() {}, remove() {} };
  handlers = {};
  addEventListener(name, handler) { this.handlers[name] = handler; }
  setAttribute() {}
  removeAttribute() {}
  change(value) {
    this.value = value;
    this.handlers.change();
  }
}

async function mount(t, portfolio) {
  const fields = new Map([...view.matchAll(/id="([^"]+)"/g)].map(([, id]) => [id, new Field()]));
  const field = (name) => fields.get("finance" + name);
  const input = (name) => field("Movement" + name);
  const mode = new Field();
  mode.value = "COBRO_CLIENTE";
  input("Form").reset = () => {
    for (const item of fields.values()) item.value = "";
    input("Currency").value = "PEN";
    input("ClientAccount").value = "GENERAL";
    input("RetailStation").value = "1";
  };
  input("Form").reset();
  const posts = [];
  const queries = [];
  const globals = {
    document: {
      body: { dataset: {} }, cookie: "XSRF-TOKEN=test", addEventListener() {},
      getElementById: (id) => fields.get(id),
      querySelectorAll: (selector) => selector.includes("financeMovementType") ? [mode] : [],
      querySelector: (selector) => selector.includes("financeMovementType") ? mode : new Field()
    },
    window: { location: { search: "" }, addEventListener() {}, setTimeout() {}, clearTimeout() {} },
    sessionStorage: { getItem() {}, removeItem() {} },
    fetch: async (path, options) => {
      const { pathname, searchParams } = new URL(path, "https://avicola.test");
      if (options.method === "POST") {
        posts.push(JSON.parse(options.body));
        return Response.json({ data: { id: posts.length } });
      }
      if (pathname.endsWith("/catalogo")) {
        return Response.json({ clientes: [{ id: 7, venta_publico: true }, { id: 8 }], metodos_pago: [{ id: 3 }] });
      }
      if (pathname.endsWith("/entidades")) return Response.json({ data: [{ id: 4, cuentas: [{ id: 5 }] }] });
      if (pathname.endsWith("/cartera")) {
        queries.push(searchParams);
        return Response.json(await portfolio(searchParams));
      }
      return Response.json({ data: posts.filter((post) => post.tipo === searchParams.get("tipo")) });
    }
  };
  const originalFetch = globalThis.fetch;
  Object.assign(globalThis, globals);
  t.after(() => {
    for (const key of Object.keys(globals)) delete globalThis[key];
    globalThis.fetch = originalFetch;
  });
  await import(`../../public/js/finanzas-movimiento.js?test=${encodeURIComponent(t.name)}`);
  await setImmediate();
  async function save() {
    input("Destination").value = "5";
    input("Method").value = "3";
    input("Amount").value = "20";
    await input("Form").handlers.submit({ preventDefault() {} });
    await setImmediate();
    return posts.at(-1);
  }
  function apply(id) {
    input("Amount").value = "20";
    field("ApplicationsPanel").handlers.change({
      target: { closest: () => ({ dataset: { debtId: String(id), debtToggle: "CXC" }, checked: true }) }
    });
  }
  return { input, field, mode, queries, save, apply };
}

test("Venta público conserva el cobro habitual y separa las aplicaciones de Minorista 2", async (t) => {
  const { input, field, queries, apply, save } = await mount(t, (params) => {
    const second = params.get("estacion_minorista") === "2";
    return {
      data: [{ id: second ? 9 : 6, saldo_pendiente: "12.00" }],
      resumen: second ? { saldo_publico: "8.75" } : {}
    };
  });
  input("Client").change("8");
  assert.equal(input("RetailStationField").hidden, true);
  input("Client").change("7");
  await setImmediate();
  assert.equal(input("RetailStationField").hidden, false);
  assert.equal(input("RetailStation").value, "1");
  assert.equal(queries.at(-1).get("cliente_id"), "7");
  const general = await save();
  assert.equal(general.tipo, "COBRO_CLIENTE");
  assert.equal(general.cliente_id, 7);
  assert.ok(!("estacion_minorista" in general));
  assert.equal(input("Client").value, "7");
  apply(6);
  input("RetailStation").change("2");
  await setImmediate();
  assert.equal(queries.at(-1).get("estacion_minorista"), "2");
  assert.equal(queries.at(-1).has("cliente_id"), false);
  assert.match(field("RetailBalance").textContent, /8\.75/);
  apply(9);
  const second = await save();
  assert.equal(second.tipo, "COBRO_MINORISTA");
  assert.equal(second.cliente_id, null);
  assert.equal(second.estacion_minorista, 2);
  assert.deepEqual(second.aplicaciones, [{ comprobante_id: 9, lado: "CXC", importe_aplicado: "12.00" }]);
  assert.equal(input("Client").value, "");
  assert.equal(input("RetailStation").value, "1");
  assert.match(input("Message").textContent, /historial de Cobro minorista/);
});

test("el cobro anónimo de Minorista 2 admite anticipos y descarta respuestas de la cuenta anterior", async (t) => {
  let finish;
  const delayed = new Promise((resolve) => { finish = resolve; });
  const { input, field, mode, save } = await mount(t, (params) => params.get("cuenta_cliente") === "GENERAL"
    ? delayed : { data: [], resumen: { saldo_publico: "-5.20" } });
  mode.change("COBRO_MINORISTA");
  input("RetailStation").change("2");
  input("ClientAccount").change("PAVO");
  await setImmediate();
  finish({ data: [{ id: 42, saldo_pendiente: 10 }], resumen: { saldo_publico: "10.00" } });
  await setImmediate();
  assert.match(field("RetailBalanceLabel").textContent, /A favor/);
  assert.match(field("RetailBalance").textContent, /5\.20/);
  assert.equal(field("CxcList").innerHTML, "");
  const payment = await save();
  assert.equal(payment.cliente_id, null);
  assert.equal(payment.cuenta_cliente, "PAVO");
  assert.equal(payment.estacion_minorista, 2);
  assert.deepEqual(payment.aplicaciones, []);
  assert.match(field("DailyRows").innerHTML, /Despacho minorista 2/);
  assert.equal(input("RetailStation").value, "1");
  const standard = await save();
  assert.equal(standard.tipo, "COBRO_MINORISTA");
  assert.equal(standard.cliente_id, null);
  assert.ok(!("estacion_minorista" in standard));
  assert.ok(!("cuenta_cliente" in standard));
});

test("cargar más tickets conserva los abonos y cambiar de módulo los descarta", async (t) => {
  const { input, field, apply, save } = await mount(t, (params) => ({
    data: [{ id: Number(params.get("page") || 7), saldo_pendiente: "5.00" }],
    resumen: { saldo_publico: "10.00" }, meta: { last_page: 2 }
  }));
  input("Client").change("7");
  input("RetailStation").change("2");
  await setImmediate();
  apply(1);
  assert.equal(field("RetailMore").hidden, false);
  field("RetailMore").handlers.click();
  await setImmediate();
  apply(2);
  assert.match(input("CxcApplied").textContent, /10\.00/);
  assert.equal(field("RetailMore").hidden, true);
  input("RetailStation").change("1");
  assert.equal(field("RetailBalanceLine").hidden, true);
  assert.equal(field("CxcList").innerHTML, "");
  const payment = await save();
  assert.equal(payment.cliente_id, 7);
  assert.deepEqual(payment.aplicaciones, []);
});
