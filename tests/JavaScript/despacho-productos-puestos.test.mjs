import test from "node:test";
import assert from "node:assert/strict";
import { RetailScaleController } from "../../public/js/despacho-minorista-balanza.js";
import {
  buildDraftCollection, buildTicketPayload, productDispatchStation, productScaleReadingView
} from "../../public/js/despacho-productos-despacho-utils.js";

function port(productId) {
  let stream;
  return {
    getInfo: () => ({ usbVendorId: 1234, usbProductId: productId }),
    async open(options) {
      this.baudRate = options.baudRate;
      this.readable = new ReadableStream({ start(controller) { stream = controller; } });
    },
    send(weight) {
      stream.enqueue(new TextEncoder().encode(`ST,GS,+${weight}kg\r\n`));
    },
    async close() { this.readable = null; }
  };
}

function pair(ports) {
  const saved = new Map();
  const storage = { getItem: key => saved.get(key), setItem: (key, value) => saved.set(key, value) };
  const navigator = { serial: { getPorts: async () => ports } };
  return [1, 2].map(number => {
    const scope = productDispatchStation(number);
    const controller = new RetailScaleController({ storage, navigator, secureContext: true });
    controller.setStorageKey(scope.scaleKey(9), {
      pairedStorageKey: productDispatchStation(3 - number).scaleKey(9),
      persistCurrent: false
    });
    return controller;
  });
}

test("dos puertos simultáneos mantienen lecturas, listas, evidencia y reconexión propias", async (t) => {
  const ports = [port(1), port(2)];
  const [a, b] = pair(ports);
  t.after(() => Promise.all([a.destroy(), b.destroy()]));
  assert.deepEqual(await Promise.all([
    a.connectSerial({ port: ports[0], serialOptions: { baudRate: 9600 } }),
    b.connectSerial({ port: ports[1], serialOptions: { baudRate: 19200 } })
  ]), [true, true]);
  ports[0].send("002.500");
  ports[1].send("004.750");
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(a.getState().currentWeightKg, 2.5);
  assert.equal(b.getState().currentWeightKg, 4.75);
  assert.equal(a.getState().storageKey, "sistema-pollos-product-dispatch-scale-v1-branch-9");
  assert.notEqual(a.getState().storageKey, b.getState().storageKey);
  const drafts = new Map();
  for (const [index, controller] of [a, b].entries()) {
    const scope = productDispatchStation(index + 1);
    const lists = buildDraftCollection();
    const reading = controller.getState();
    assert.equal(reading.isCaptureReady, true);
    lists[0].items.push({
      product_id: 14, quantity: 1, unit_price: 10, price_mode: "POR_KG",
      weight_source: scope.scaleCodes[0], read_weight_kg: reading.currentWeightKg,
      scale_reading: { raw_frame: reading.readingRaw, captured_at: reading.readingAt }
    });
    drafts.set(scope.draftsKey(7, 9), JSON.stringify(lists));
  }
  assert.equal(drafts.size, 2);
  assert.ok(drafts.has("sistema-pollos-product-dispatch-drafts-v1-user-7-branch-9"));
  const tickets = Array.from(drafts.values(), raw => {
    const lists = buildDraftCollection(JSON.parse(raw));
    assert.equal(lists.length, 8);
    return buildTicketPayload(lists[0]);
  });
  assert.notEqual(tickets[0].draft_id, tickets[1].draft_id);
  assert.deepEqual(tickets.map(ticket => ticket.weighings[0].weight_source),
    ["BALANZA_DESPACHO_PRODUCTOS", "BALANZA_DESPACHO_PRODUCTOS_2"]);
  assert.match(tickets[1].weighings[0].scale_reading.raw_frame, /004\.750/);
  await a.disconnect();
  assert.equal(b.getState().currentWeightKg, 4.75);
  assert.equal(await a.restoreAuthorizedConnection(), true);
  assert.deepEqual(ports.map(device => device.baudRate), [9600, 19200]);
});

test("Despacho 2 restaura sus dos balanzas tras salir y volver a entrar", async (t) => {
  // Algunos adaptadores HC-05 anuncian los mismos IDs en Web Serial.
  const ports = [port(31), port(31)];
  const saved = new Map();
  const storage = {
    getItem: key => saved.get(key) ?? null,
    setItem: (key, value) => saved.set(key, value)
  };
  const navigator = { serial: { getPorts: async () => ports } };
  const scope = productDispatchStation(2);
  const keys = scope.scaleCodes.map((_, index) => scope.scaleKey(15, index));
  const controllers = [];
  const createControllers = () => scope.scaleCodes.map((_, index) => {
    const scale = new RetailScaleController({
      storage,
      navigator,
      secureContext: true,
      storageKey: scope.scaleKey("pending", index)
    });
    scale.setStorageKey(keys[index], {
      pairedStorageKeys: keys.filter(key => key !== keys[index]),
      reload: true,
      persistCurrent: false
    });
    controllers.push(scale);
    return scale;
  });
  t.after(() => Promise.all(controllers.map(scale => scale.destroy())));

  const beforeNavigation = createControllers();
  assert.deepEqual(await Promise.all(beforeNavigation.map((scale, index) => scale.connectSerial({
    port: ports[index],
    serialOptions: { baudRate: 9600 + index * 9600 }
  }))), [true, true]);
  await Promise.all(beforeNavigation.map(scale => scale.destroy()));
  for (const key of keys) {
    assert.equal(JSON.parse(saved.get(key))?.autoConnectMode, "serial");
  }

  const afterNavigation = createControllers();
  assert.deepEqual(
    afterNavigation.map(scale => scale.getState().autoConnectMode),
    ["serial", "serial"]
  );
  assert.deepEqual(
    await Promise.all(afterNavigation.map(scale => scale.restoreAuthorizedConnection())),
    [true, true]
  );
  assert.deepEqual(afterNavigation.map(scale => scale.getState().isConnected), [true, true]);

  ports[0].send("002.625");
  ports[1].send("003.875");
  await new Promise(resolve => setImmediate(resolve));
  assert.deepEqual(afterNavigation.map(scale => scale.getState().currentWeightKg), [2.625, 3.875]);
});

test("el puesto 2 conserva A y B en la misma lista y caducar una señal no invalida la otra", async t => {
  const scope = productDispatchStation(2);
  const ports = [port(11), port(22)];
  const scales = pair(ports);
  t.after(() => Promise.all(scales.map(scale => scale.destroy())));
  const lists = buildDraftCollection();
  await Promise.all(scales.map(async (scale, index) => {
    scale.setStorageKey(scope.scaleKey(10, index), {
      pairedStorageKeys: [scope.scaleKey(10, 1 - index), productDispatchStation(1).scaleKey(10)],
      persistCurrent: false
    });
    await scale.connectSerial({ port: ports[index] });
    ports[index].send(index ? "008.375" : "003.125");
  }));
  await new Promise(resolve => setImmediate(resolve));
  assert.notEqual(scales[0].getState().storageKey, scales[1].getState().storageKey);
  for (const [index, scale] of scales.entries()) {
    const reading = scale.getState();
    assert.equal(productScaleReadingView(reading).weight, index ? "8.375" : "3.125");
    lists[0].items.push({
      product_id: 9, quantity: 1, unit_price: 4, price_mode: "POR_KG",
      weight_source: scope.scaleCodes[index], read_weight_kg: reading.currentWeightKg,
      scale_reading: { raw_frame: reading.readingRaw, captured_at: reading.readingAt }
    });
  }
  const restored = buildDraftCollection(JSON.parse(JSON.stringify(lists)));
  const lines = buildTicketPayload(restored[0]).weighings;
  assert.deepEqual(lines.map(line => line.weight_source), ["BALANZA_DESPACHO_PRODUCTOS_2", "BALANZA_DESPACHO_PRODUCTOS_2B"]);
  assert.deepEqual(lines.map(line => line.read_weight_kg), ["3.125", "8.375"]);
  assert.match(lines[1].scale_reading.raw_frame, /008\.375/);
  scales[0]._state.readingAt = new Date(0).toISOString();
  assert.equal(scales[0].getState().isCaptureReady, false);
  assert.equal(productScaleReadingView(scales[0].getState()).weight, "—");
  assert.equal(scales[1].getState().isCaptureReady, true);
});

test("dos adaptadores iguales se restauran por índices y piden selección si uno desaparece", async (t) => {
  const ports = [port(1), port(1)];
  const [a, b] = pair(ports);
  t.after(() => Promise.all([a.destroy(), b.destroy()]));
  await a.connectSerial({ port: ports[0] });
  await b.connectSerial({ port: ports[1] });
  await a.disconnect();
  assert.equal(await a.restoreAuthorizedConnection(), true);
  assert.equal(a.getState().isConnected, true);
  await a.disconnect();
  ports.shift();
  assert.equal(await a.restoreAuthorizedConnection(), false);
  assert.match(a.getState().statusMessage, /manualmente/);
  assert.equal(b.getState().status, "connected");
});
