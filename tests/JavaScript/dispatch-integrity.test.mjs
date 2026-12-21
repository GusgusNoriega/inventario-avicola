import assert from "node:assert/strict";
import test from "node:test";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import { matchesRetailTicket, matchesWholesaleTicket, wholesalePrintData, wholesaleTicketMismatch } from "../../public/js/dispatch-integrity.js";
import { buildWeightControlTicketHtml } from "../../public/js/ticket-printer.js";

const source = readFileSync(new URL("../../public/js/app.js", import.meta.url), "utf8");
const print = source.slice(source.indexOf("async function printDispatchTicket"), source.indexOf("function getDeliveryTrucks"));
const register = source.slice(source.indexOf("async function registerDispatchTicket"), source.indexOf("function buildSelectedTruckDetails"));
const ticket = {
  id: 19063, code: "D-20261206-034", operation_type: "DEVOLUCION", status: "CERRADO",
  draft_id: "draft-a", registered_at: "2026-12-06T17:07:42Z",
  destination: { type: "CLIENTE", id: 24, name: "Cliente A" },
  weighings: [{
    number: 1, chicken_type_code: "POLLO_VIVO", chicken_condition: "VIVO", birds_per_cage: 5,
    cage_count: 1, read_weight_kg: 19.7, gross_weight_kg: 19.7, tare_weight_kg: 7, net_weight_kg: 12.7
  }]
};
function wholesaleHarness() {
  const truck = {
    id: "1", draftId: ticket.draft_id, registration: { id: ticket.id, code: ticket.code },
    cages: [{ taraTotalKg: 7, pesoNetoKg: 12.7 }]
  };
  const payload = structuredClone(ticket);
  const result = { printed: [], cleared: [], errors: [], calls: 0 };
  const context = {
    state: { trucks: [truck] }, pendingTicketRegistrations: new Set(), pendingPrints: new Set(),
    resettingDay: false, ownsDispatchStation: () => true, normalizeTicketRegistration: (value) => value,
    renderSelectedTruckDetails() {}, buildDispatchTicketPayload: () => payload,
    matchesWholesaleTicket, wholesalePrintData,
    setFormMessage: (message) => result.errors.push(message),
    apiRequest: async (url, options) => {
      result.calls++;
      assert.equal(url, "/operacion/tickets/19063/impresion");
      assert.deepEqual(JSON.parse(options.body), { draft_id: "draft-a" });
      return { data: structuredClone(ticket) };
    },
    printWeightControlTicket: (data, callbacks) => { result.printed.push(data); callbacks.onSuccess(); },
    clearRegisteredTruckColumn: (id) => result.cleared.push(id)
  };
  vm.runInNewContext(print, context);
  return { truck, payload, result, context, run: () => context.printDispatchTicket("1") };
}

function dispatchExample() {
  const weighings = [127.1, 129].map((gross, i) => ({
    ...ticket.weighings[0], number: i + 1, birds_per_cage: 6, cage_count: 5,
    read_weight_kg: gross, gross_weight_kg: gross, tare_weight_kg: 35, net_weight_kg: i ? 94 : 92.1
  }));
  const payload = { ...ticket, operation_type: "DESPACHO", weighings };
  const saved = structuredClone(payload);
  saved.weighings.forEach((row) => { row.number = String(row.number); });
  const cages = weighings.map((row) => ({ taraTotalKg: row.tare_weight_kg, pesoNetoKg: row.net_weight_kg }));
  return { payload, saved, cages };
}

function registrationHarness() {
  const { payload, saved, cages } = dispatchExample();
  const { truck, context, result, run } = wholesaleHarness();
  Object.assign(truck, { cages, registration: null });
  Object.assign(context, {
    isJourneyConfigured: () => true, isTruckRegistered: () => false, requiresDelivery: () => false,
    buildDispatchTicketPayload: () => payload, wholesaleTicketMismatch, saveState() {}, renderAll() {},
    apiRequest: async () => ({ data: saved }),
    setFormMessage: (message, error, options) => { if (error) result.errors.push(options); }
  });
  vm.runInNewContext(register, context);
  return { truck, context, result, run, saved };
}

test("Mayorista 1 registra e imprime dos pesadas con números de orden en texto", async () => {
  const { truck, context, result, run, saved } = registrationHarness();
  await context.registerDispatchTicket(truck.id);
  assert.equal(truck.registration?.code, saved.code);
  await run();
  assert.deepEqual(result.cleared, [truck.id]);
  assert.deepEqual(result.printed[0].records.map((row) => row.netWeight), [92.1, 94]);
});

test("Mayorista 1 imprime solo el precio y la suma de las pesadas de pavo en un ticket mixto", () => {
  const turkey = {
    chicken_type_code: "PAVO", birds_per_cage: 2, cage_count: 1, gross_weight_kg: 20.01,
    tare_weight_kg: 9, net_weight_kg: 11.01, price_kg: 12.5, amount: 137.63
  };
  const data = wholesalePrintData({
    ...ticket,
    operation_type: "DESPACHO",
    weighings: [turkey, ticket.weighings[0], turkey]
  });
  const html = buildWeightControlTicketHtml(data).replace(/\s+/g, " ");
  assert.match(html, /PRECIO\/KG PAVO<\/span> <span>S\/ 12\.50<\/span>/);
  assert.match(html, /TOTAL PAVO<\/span> <span>S\/ 275\.26<\/span>/);
  assert.deepEqual(html.match(/S\/ [\d.]+/g), ["S/ 12.50", "S/ 275.26"]);
  assert.match(html, /<td>PV<\/td>.*<td>12\.70<\/td>/);
});

test("el ticket de Mayorista 1 suma solo los productos autorizados y descarta totales externos", () => {
  const data = wholesalePrintData({
    ...ticket, operation_type: "DESPACHO",
    weighings: [
      { ...ticket.weighings[0], price_kg: 8.5, amount: 107.95 },
      { ...ticket.weighings[0], chicken_type_code: "PAVO", price_kg: 10.1234, amount: 128.57 },
      { ...ticket.weighings[0], chicken_type_code: "POLLO_PELADO" }
    ]
  });
  data.totalAmount = 345.67;
  const partial = buildWeightControlTicketHtml(data).replace(/\s+/g, " ");
  assert.match(partial, /PRECIO\/KG PV<\/span> <span>S\/ 8\.50/);
  assert.match(partial, /PRECIO\/KG PAVO<\/span> <span>S\/ 10\.1234/);
  assert.match(partial, /SUBTOTAL VISIBLE<\/span> <span>S\/ 236\.52/);
  assert.doesNotMatch(partial, /345\.67|TOTAL TICKET|PRECIO\/KG PP/);
  data.records.pop();
  const all = buildWeightControlTicketHtml(data).replace(/\s+/g, " ");
  assert.match(all, /TOTAL TICKET<\/span> <span>S\/ 236\.52/);
  assert.doesNotMatch(all, /345\.67|SUBTOTAL VISIBLE/);
});

test("Mayorista 1 conserva la columna y muestra el código y la pesada que difiere", async () => {
  const { truck, context, result, saved } = registrationHarness();
  saved.weighings[1].gross_weight_kg = 130;
  saved.weighings[1].net_weight_kg = 95;
  await context.registerDispatchTicket(truck.id);
  assert.equal(truck.registration, null);
  assert.equal(truck.cages.length, 2);
  assert.equal(context.pendingTicketRegistrations.size, 0);
  assert.equal(result.errors[0].details[0].value, saved.code);
  assert.match(result.errors[0].details[1].value, /pesada 2/);
});

test("Mayorista 1 rechaza números de orden inválidos, pesadas incompletas y cambios de contenido", () => {
  const { payload, saved, cages } = dispatchExample();
  for (const change of [
    ...[0, "2", true, null, "1 kg", "1e0", ""].map((number) => ({ number })),
    { net_weight_kg: null }, { read_weight_kg: 127.2 }, { cage_count: 4 }, { birds_per_cage: 7 },
    { chicken_type_code: "POLLO_PELADO" }, { chicken_condition: "MUERTO" },
    { tare_weight_kg: 36, net_weight_kg: 91.1 }
  ]) {
    const altered = structuredClone(saved);
    Object.assign(altered.weighings[0], change);
    assert.equal(matchesWholesaleTicket(altered, payload, cages), false, JSON.stringify(change));
  }
  assert.equal(matchesWholesaleTicket({ ...saved, weighings: [null, null] }, payload, cages), false);
  assert.equal(matchesWholesaleTicket({ ...saved, weighings: saved.weighings.toReversed() }, payload, cages), false);
});

test("Mayorista rechaza el cliente y las tres pesadas locales de otra devolución", async () => {
  const { truck, payload, run, result } = wholesaleHarness();
  payload.destination.id = 66;
  truck.cages = [47.5, 97.3, 96].map((pesoNetoKg, i) => ({ pesoNetoKg, taraTotalKg: i ? 35 : 21 }));
  await run();
  assert.deepEqual(result.printed, []);
  assert.deepEqual(result.cleared, []);
  assert.equal(truck.cages.length, 3);
  assert.match(result.errors[0], /no coincide/);
});

test("una sola consulta e impresión ante doble clic, usando el registro confirmado", async () => {
  const { payload, result, run } = wholesaleHarness();
  payload.destination.name = "Nombre local obsoleto";
  await Promise.all([run(), run()]);
  assert.equal(result.calls, 1);
  assert.deepEqual(result.cleared, ["1"]);
  assert.equal(result.printed.length, 1);
  const html = buildWeightControlTicketHtml(result.printed[0]);
  assert.match(html, /Cliente A/i);
  assert.doesNotMatch(html, /obsoleto/);
  assert.match(html, /12\.70/);
});

test("ante fallos, cambios o respuestas incompletas no se imprime ni se libera la columna", async () => {
  for (const apiRequest of [
    async () => { throw new Error("sin conexión"); },
    async () => ({ data: { ...ticket, status: "ANULADO" } }),
    async () => ({ data: { ...ticket, draft_id: "otro" } }),
    async () => ({ data: { ...ticket, weighings: [] } }),
    async () => ({ data: { ...ticket, destination: { ...ticket.destination, id: 99 } } })
  ]) {
    const { context, result, run } = wholesaleHarness();
    context.apiRequest = apiRequest;
    await run();
    assert.equal(result.printed.length + result.cleared.length, 0);
    assert.equal(result.errors.length, 1);
    assert.equal(context.pendingPrints.size, 0);
  }
});

test("la lista minorista debe coincidir en destino, pesadas, tara, ajuste y operación", () => {
  const row = { number: 1, chicken_type_code: "POLLO_PELADO", adjustment: { code: "A" },
    tray_type_code: "B", birds_per_tray: 5, tray_count: 1, read_weight_kg: 12,
    gross_weight_kg: 12.25, tare_weight_kg: 2, net_weight_kg: 10.25 };
  const retail = { ...ticket, channel: "MINORISTA", client: { id: 7 }, weighings: [row] };
  const list = { draftId: "draft-a", clientId: "7", operationType: "DEVOLUCION", items: [{
    chickenTypeCode: "POLLO_PELADO", adjustmentCode: "A", trayTypeCode: "B", birdsPerTray: 5,
    trayCount: 1, readWeight: 12, grossWeight: 12.25, tareWeight: 2, netWeight: 10.25
  }] };
  assert.equal(matchesRetailTicket(retail, list), true);
  const numericText = { ...row, number: "1", birds_per_tray: "5", tray_count: "1", net_weight_kg: "10.250" };
  assert.equal(matchesRetailTicket({ ...retail, weighings: [numericText] }, list), true);
  list.items[0].id = "captura-1";
  const reassigned = { ...retail, draft_id: "draft-b" };
  const confirmation = { requested_draft_id: list.draftId, capture_ids: ["captura-1"] };
  assert.equal(matchesRetailTicket(reassigned, list, confirmation), true);
  assert.equal(matchesRetailTicket(reassigned, list, { ...confirmation, capture_ids: ["otra"] }), false);
  assert.equal(matchesRetailTicket(reassigned, list, { ...confirmation, requested_draft_id: "otro" }), false);
  assert.equal(matchesRetailTicket(retail, list, { ...confirmation, capture_ids: [] }), false);
  assert.equal(matchesRetailTicket({ ...retail, weighings: [{ ...row, tray_count: null }] }, list), false);
  for (const change of [{ client: null }, { operation_type: "DESPACHO" }, { draft_id: "otro" },
    { weighings: [{ ...row, read_weight_kg: 25 }] }, { weighings: [{ ...row, adjustment: { code: "B" } }] },
    { weighings: [{ ...row, read_weight_kg: "12 kg" }] }, { weighings: [null] },
    { weighings: [{ ...row, tare_weight_kg: 1, net_weight_kg: 11.25 }] }]) {
    assert.equal(matchesRetailTicket({ ...retail, ...change }, list), false);
  }
});

test("la misma estación bloquea otra pestaña y las demás siguen disponibles", async () => {
  const raw = readFileSync(new URL("../../public/js/dispatch-integrity.js", import.meta.url), "utf8");
  const locks = new Set();
  const open = async (name) => {
    const events = {};
    const context = {
      addEventListener: (event, callback) => { events[event] = callback; },
      document: { createElement: () => ({ addEventListener() {}, append() {}, showModal() {} }), body: { append() {} } },
      navigator: { locks: { request: async (key, options, callback) => {
        if (locks.has(key)) return callback(null);
        locks.add(key);
        await callback({ name: key });
        locks.delete(key);
      } } }
    };
    vm.runInNewContext(raw.replaceAll("export function", "function").replace("export async", "async"), context);
    const owns = await context.claimDispatchStation(name);
    return { owns, close: events.pagehide };
  };
  const first = await open("mayorista");
  await assert.rejects(open("mayorista"), /bloqueada/);
  assert.equal((await open("minorista-1")).owns(), true);
  assert.equal((await open("minorista-2")).owns(), true);
  assert.equal((await open("productos-1")).owns(), true);
  assert.equal((await open("productos-2")).owns(), true);
  await assert.rejects(open("productos-2"), /bloqueada/);
  first.close();
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(first.owns(), false);
  assert.equal((await open("mayorista")).owns(), true);
});
