import test from "node:test";
import assert from "node:assert/strict";
import { setImmediate as settle, setTimeout as pause } from "node:timers/promises";
import { productDispatchStation } from "../../public/js/despacho-productos-despacho-utils.js";
import {
  parseReceptionScaleText, receptionScaleFormat, receptionScalePreferences
} from "../../public/js/product-reception-scale.js";

function memory() {
  const values = new Map();
  return { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) };
}

function serialPort(id = 100) {
  let stream;
  return {
    getInfo: () => ({ usbVendorId: 77, usbProductId: id }),
    openings: [],
    async open(options) {
      assert.ok(!this.readable, "el controlador anterior debía liberar el puerto");
      this.openings.push(options);
      this.readable = new ReadableStream({ start(controller) { stream = controller; } });
    },
    async send(...values) {
      for (const value of values) stream.enqueue(typeof value === "string" ? new TextEncoder().encode(value) : value);
      await settle();
    },
    async close() {
      assert.equal(this.readable.locked, false);
      this.readable = null;
    }
  };
}

function serialFixture(t, format = {}) {
  const storage = memory();
  const prefs = receptionScalePreferences(7, { baudRate: 4800 }, storage);
  prefs.saveFormat(format);
  const port = serialPort();
  const ports = [port];
  const serial = new EventTarget();
  let requests = 0;
  serial.requestPort = async () => { requests++; return port; };
  serial.getPorts = async () => ports;
  const create = (settings = prefs) => {
    const scale = settings.createController({ navigator: { serial }, secureContext: true });
    t.after(() => scale.destroy());
    return scale;
  };
  return { port, ports, serial, prefs, storage, create, get requests() { return requests; } };
}

test("recepción interpreta formatos numéricos de balanzas y prioriza el neto", () => {
  const samples = [
    ["ST,GS,+ 00012.500kg", 12.5], ["ST,NT,00012,500 kg", 12.5],
    ["S S      12.500 kg", 12.5], ["=0001.250", 1.25], ["+.725 kg", .725],
    [" 000045 ", 45], ["0", 0], ["2,5 lb", 1.134], ["2 LIBRAS", .907],
    ["PESO: 02350 grs", 2.35], ["12 onzas", .34], ["KG: 001,350", 1.35],
    ["ST 1,250.750 kg", 1250.75], ["PESO 1.250,750 kg", 1250.75],
    ["ST,GS,+ 0012.500 kg TARE 0.250 kg NET 12.250 kg", 12.25],
    ["BRUTO 10 kg TARA 2 kg NETO 8 kg", 8], ["G:15kg N:12kg T:3kg", 12],
    ["ST 12 kg NET 2 kg TARE 14 kg GROSS", 12], ["ST 14 kg GROSS 12 kg NET 2 kg TARE", 12],
    ["ST,G,+0015.35kg", 15.35], ["N.W.: 0.500kg", .5], ["G:12", 12], ["ST,NT,1250,g", 1.25],
    ["ID: 234 PESO 12 kg PRECIO 3.5 TOTAL 42.00", 12],
    ["US,NT,+ 8.3kg", 8.3], ["ST,GS,+000.12345kg", .123]
  ];
  for (const [text, kg] of samples) {
    const parsed = parseReceptionScaleText(text);
    assert.equal(parsed.weightKg, kg, text);
    assert.equal(parsed.rawText, text);
  }
});

test("la unidad por omisión y los decimales implícitos respetan los datos explícitos", () => {
  const grams = receptionScaleFormat({ unit: "g" });
  const fixed = receptionScaleFormat({ decimals: 3 });
  assert.equal(parseReceptionScaleText("0001250", grams).weightKg, 1.25);
  assert.equal(parseReceptionScaleText("0001250", fixed).weightKg, 1.25);
  assert.equal(parseReceptionScaleText("ST,GS,+2 kg", grams).weightKg, 2);
  assert.equal(parseReceptionScaleText("12.58 kg", fixed).weightKg, 12.58);
  assert.equal(parseReceptionScaleText("5", fixed).weightKg, .005);
  assert.equal(parseReceptionScaleText("052.100", receptionScaleFormat({ order: "reverse" })).weightKg, 1.25);
  assert.throws(() => receptionScaleFormat({ framing: "fixed", width: "0" }), /caracteres/);
  assert.throws(() => receptionScaleFormat({ service: "FF89" }), /ambos/);
  assert.throws(() => receptionScaleFormat({ service: "AB91", characteristic: "xyz" }), /UUID/);
});

test("no convierte precios, códigos, sobrecarga, movimiento, negativos o ruido en peso", () => {
  for (const text of [
    "OL 14 kg", "S I 2.500", "S D 20.00", "S U 20.00", "ERR03", "ERROR 1 kg", "MOTION 32",
    "TARE 1.000 kg", "12.500 kg T", "ST,NT,- 1.2kg", "−0,500kg", "003.00-", "ST,GS,+ 12.", "1234567890123",
    "PLU 123", "PRECIO 100", "TOTAL 20.00", "1.2 2.3", "4.0 kg 2.5 kg", "ST 1..2", "12.50�",
    "23:50:12", "01/02/2026", "BAT 80%", "COM5", "15 ml", "1000000000", "ST,NT,---"
  ]) assert.equal(parseReceptionScaleText(text).weightKg, null, text);
});

test("serial ensambla partes, procesa varias tramas de control y exige confirmación sin ST", async t => {
  const { create, port } = serialFixture(t);
  const scale = create();
  await scale.connectSerial();
  await port.send("\x02ST,GROSS 14.", "500 kg");
  assert.equal(scale.state.isCaptureReady, false);
  await port.send(" TARE 2.000 kg NET 12.500 kg\x03\r\n");
  assert.equal(scale.state.currentWeightKg, 12.5);
  assert.equal(scale.state.readingRaw, "ST,GROSS 14.500 kg TARE 2.000 kg NET 12.500 kg");
  await port.send("2,5\x00");
  assert.equal(scale.state.isCaptureReady, false);
  await port.send("2,5\x04");
  assert.equal(scale.state.currentWeightKg, 2.5);
  await port.send("US,GS,+001.5kg\nUS,GS,+001.5kg\n");
  assert.equal(scale.state.currentWeightKg, 1.5);
  await port.send("OL 0000\r");
  assert.equal(scale.state.isCaptureReady, false);
  await port.send("A".repeat(2050), "ST,NT,+10kg\rST,NT,+15kg\r");
  assert.equal(scale.state.currentWeightKg, 15);
});

test("una pausa entre envíos sin cierre exige dos lecturas coincidentes y se cancela al desconectar", async t => {
  const { create, port } = serialFixture(t);
  const scale = create();
  await scale.connectSerial();
  await port.send("0002.", "750");
  await pause(300);
  assert.equal(scale.state.isCaptureReady, false);
  await port.send("0002.750");
  await pause(300);
  assert.equal(scale.state.currentWeightKg, 2.75);
  await port.send("0002.750");
  await scale.disconnect();
  await pause(300);
  assert.equal(scale.state.currentWeightKg, null);
  assert.equal(scale.state.isCaptureReady, false);
});

test("modo por pulsación, longitud fija, dígitos invertidos y UTF-16 fragmentado", async t => {
  for (const [format, values, result] of [
    [{ transmission: "single" }, ["0003,75\r"], 3.75],
    [{ framing: "fixed", width: 6, decimals: 3 }, ["00", "1250001", "250"], 1.25],
    [{ framing: "equal", order: "reverse" }, ["=052.100=052.100="], 1.25],
    [{}, [Buffer.from("ST,GS,+11.22kg\r", "utf16le")], 11.22],
    [{}, [...Buffer.from("ST,GS,+12.25kg\r", "utf16le").swap16()].map(byte => Buffer.of(byte)), 12.25],
    [{}, [Buffer.from("\ufeffST,GS,+4.5kg\r", "utf16le")], 4.5],
    [{ encoding: "utf-16le" }, [Buffer.from("ST,+1.25kg\r", "utf16le")], 1.25],
    [{ encoding: "utf-16be" }, [Buffer.of(0), Buffer.from("ST,+2.25kg\r", "utf16le").swap16().subarray(1)], 2.25]
  ]) {
    const { create, port } = serialFixture(t, format);
    const scale = create();
    await scale.connectSerial();
    await port.send(...values);
    assert.equal(scale.state.currentWeightKg, result, JSON.stringify(format));
    assert.equal(scale.state.isCaptureReady, true);
    await scale.destroy();
  }
});

test("un cero aislado cerca de los cinco gramos nunca confirma que se retiró el producto", async t => {
  const { port, create } = serialFixture(t);
  const scale = create();
  await scale.connectSerial();
  await port.send("ST,NT,+0.004 kg\r");
  assert.equal(scale.state.isCaptureReady, true);
  await port.send("ST,NT,+0.000 kg\r");
  assert.equal(scale.state.isFresh, false);
  assert.equal(scale.state.isCaptureReady, false);
  await pause(275);
  await port.send("ST,NT,+0.000 kg\r");
  assert.equal(scale.state.isFresh, true);
  assert.equal(scale.state.currentWeightKg, 0);
  assert.equal(scale.state.isCaptureReady, false);
});

test("al volver restaura el puerto y el formato por sucursal, nunca el peso anterior", async t => {
  const f = serialFixture(t, { decimals: 3 });
  const scale = f.create();
  scale.configureSerial({ baudRate: 2400, dataBits: 7, parity: "even", stopBits: 2 });
  assert.equal(await scale.connectSerial(), true);
  await f.port.send("ST,NT,+0001250\r");
  assert.equal(scale.state.currentWeightKg, 1.25);
  await scale.destroy();
  const saved = JSON.parse(f.storage.getItem(scale.state.storageKey));
  assert.equal(saved.currentWeightKg, undefined);
  assert.equal(saved.readingRaw, undefined);
  assert.equal(f.storage.getItem(productDispatchStation(1).scaleKey(7)), null);
  const otherBranch = f.create(receptionScalePreferences(8, {}, f.storage));
  assert.equal(await otherBranch.restoreAuthorizedConnection(), false);

  const next = f.create(receptionScalePreferences(7, { baudRate: 9600 }, f.storage));
  assert.equal(next.state.currentWeightKg, null);
  const first = next.restoreAuthorizedConnection();
  assert.equal(next.restoreAuthorizedConnection(), first);
  assert.equal(await first, true);
  assert.equal(f.requests, 1);
  assert.equal(f.port.openings.length, 2);
  assert.deepEqual(f.port.openings[1], f.port.openings[0]);
  assert.equal(next.state.isCaptureReady, false);
  await f.port.send("ST,NT,+0002250\r");
  assert.equal(next.state.currentWeightKg, 2.25);
  assert.equal(next.state.readingRaw, "ST,NT,+0002250");
  assert.equal(next.state.readingSource, "serial");
});

test("la migración no modifica despacho 1 ni recupera una balanza olvidada", async t => {
  const storage = memory();
  const previous = JSON.stringify({ autoConnectMode: "ble", bleDeviceId: "anterior" });
  const key = productDispatchStation(1).scaleKey(9);
  storage.setItem(key, previous);
  const create = () => receptionScalePreferences(9, {}, storage).createController({ navigator: {} });
  const scale = create();
  t.after(() => scale.destroy());
  assert.equal(scale.state.bleDeviceId, "anterior");
  await scale.forgetConnection();
  assert.equal(storage.getItem(key), previous);
  const next = create();
  t.after(() => next.destroy());
  assert.equal(next.state.autoConnectMode, null);
  assert.equal(next.state.bleDeviceId, "");
});

test("al desenchufar pierde el peso, espera el mismo puerto y se reconecta sin otro selector", async t => {
  const f = serialFixture(t);
  const scale = f.create();
  await scale.connectSerial();
  await f.port.send("ST,NET 7kg\r");
  f.ports.pop();
  const event = new Event("disconnect");
  event.port = f.port;
  f.serial.dispatchEvent(event);
  await settle();
  assert.equal(scale.state.isCaptureReady, false);
  assert.equal(scale.state.currentWeightKg, null);
  assert.equal(await scale.restoreAuthorizedConnection(), false);
  f.ports.push(f.port);
  f.serial.dispatchEvent(new Event("connect"));
  await pause(35);
  assert.equal(scale.state.isConnected, true);
  assert.equal(f.requests, 1);
  await scale.disconnect();
  f.serial.dispatchEvent(new Event("connect"));
  await pause(35);
  assert.equal(scale.state.isConnected, false);
});

test("si dos adaptadores son idénticos no usa el orden del navegador para elegir uno", async t => {
  const f = serialFixture(t);
  const scale = f.create();
  await scale.connectSerial();
  await scale.destroy();
  const other = serialPort();
  f.ports.unshift(other);
  const next = f.create();
  assert.equal(await next.restoreAuthorizedConnection(), false);
  assert.match(next.state.statusMessage, /manualmente/);
  assert.equal(other.openings.length, 0);
  assert.equal(f.requests, 1);
});

test("si se eligió el primero de dos adaptadores idénticos, al quitarlo no usa el segundo", async t => {
  const f = serialFixture(t);
  const other = serialPort();
  f.ports.push(other);
  const scale = f.create();
  await scale.connectSerial();
  await scale.destroy();
  f.ports.shift();
  const next = f.create();
  assert.equal(await next.restoreAuthorizedConnection(), false);
  assert.equal(other.openings.length, 0);
});

test("cancelar el selector o fallar al abrir no reemplaza el puerto ni los baudios guardados", async t => {
  const f = serialFixture(t);
  const scale = f.create();
  await scale.connectSerial();
  await scale.disconnect();
  const saved = f.storage.getItem(scale.state.storageKey);
  f.serial.requestPort = async () => { throw new DOMException("Cancel", "NotFoundError"); };
  assert.equal(await scale.connectSerial({ baudRate: 115200 }), false);
  assert.match(scale.state.statusMessage, /cancelada/);
  assert.equal(scale.state.isConnected, false);
  f.serial.requestPort = async () => ({ open() { throw new DOMException("Busy", "InvalidStateError"); } });
  assert.equal(await scale.connectSerial(), false);
  assert.match(scale.state.statusMessage, /otra pantalla/);
  await scale.destroy();
  assert.equal(f.storage.getItem(scale.state.storageKey), saved);
});

function bleDevice(id, serviceId, properties = { notify: true }) {
  const characteristic = Object.assign(new EventTarget(), {
    properties,
    async startNotifications() {},
    async readValue() { throw new Error("Solo notifica"); },
    send(value) {
      this.value = typeof value === "string" ? new TextEncoder().encode(value) : value;
      this.dispatchEvent(new Event("characteristicvaluechanged"));
    }
  });
  const device = Object.assign(new EventTarget(), {
    id, name: "Indicador BLE",
    gatt: {
      connected: false,
      async connect() { this.connected = true; return this; },
      async getPrimaryService(uuid) {
        if (!uuid.startsWith(serviceId)) throw new Error("Servicio no disponible");
        return { getCharacteristic: async () => characteristic };
      },
      disconnect() { this.connected = false; }
    }
  });
  return { device, characteristic };
}

test("la elección persiste antes del permiso y cancelar BLE no reactiva el puerto recordado", async t => {
  const f = serialFixture(t);
  const serial = f.create();
  await serial.connectSerial();
  await serial.destroy();
  f.prefs.selectMode("ble");
  const load = () => receptionScalePreferences(7, { connectionMode: "SERIAL" }, f.storage);
  assert.equal(load().mode, "ble");
  assert.equal(receptionScalePreferences(8, {}, f.storage).mode, "serial");
  let checks = 0;
  f.serial.getPorts = async () => { checks++; return f.ports; };
  const bluetooth = {
    requestDevice: async () => { throw new DOMException("Cancel", "NotFoundError"); }
  };
  const options = { navigator: { serial: f.serial, bluetooth } };
  const ble = f.prefs.createController(options);
  t.after(() => ble.destroy());
  assert.equal(await ble.connectBle(), false);
  assert.match(ble.state.statusMessage, /cancelada/);
  assert.equal(load().mode, "ble");
  const next = load().createController(options);
  t.after(() => next.destroy());
  assert.equal(await next.restoreAuthorizedConnection(), false);
  f.serial.dispatchEvent(new Event("connect"));
  await pause(35);
  assert.equal(checks, 0);
  assert.equal(f.requests, 1);
  assert.equal(f.port.openings.length, 1);
  assert.equal(next.state.autoConnectMode, null);
});

test("Serial BT y BLE conservan permisos y formatos separados sin reutilizar la pesada", async t => {
  const f = serialFixture(t, { decimals: 3 });
  f.port.getInfo = () => ({ bluetoothServiceClassId: "00001101-0000-1000-8000-00805f9b34fb" });
  const { device, characteristic } = bleDevice("elegida", "0000ffe0");
  let blePickers = 0;
  let bleRestores = 0;
  const bluetooth = {
    async requestDevice() { blePickers++; return device; },
    async getDevices() { bleRestores++; return [device]; }
  };
  const create = prefs => {
    const scale = prefs.createController({ navigator: { serial: f.serial, bluetooth } });
    t.after(() => scale.destroy());
    return scale;
  };
  const serial = create(f.prefs);
  serial.configureSerial({ baudRate: 2400 });
  assert.equal(await serial.connectSerial(), true);
  await f.port.send("ST,NT,+0001250\r");
  assert.equal(serial.state.currentWeightKg, 1.25);
  f.prefs.selectMode("ble");
  await serial.destroy();
  assert.equal(f.port.readable, null);
  f.prefs.saveFormat({ framing: "ble", decimals: 2 });
  const ble = create(f.prefs);
  assert.equal(ble.state.currentWeightKg, null);
  assert.equal(await ble.connectBle(), true);
  characteristic.send("ST,NT,000250");
  assert.equal(ble.state.currentWeightKg, 2.5);
  f.prefs.selectMode("serial");
  await ble.destroy();
  assert.equal(device.gatt.connected, false);

  const reload = receptionScalePreferences(7, { connectionMode: "BLE" }, f.storage);
  assert.equal(reload.mode, "serial");
  assert.equal(reload.format.framing, "auto");
  assert.equal(reload.format.decimals, "3");
  const next = create(reload);
  assert.equal(await next.restoreAuthorizedConnection(), true);
  assert.equal(bleRestores, 0);
  assert.equal(f.port.openings[1].baudRate, 2400);
  characteristic.send("ST,NT,004500");
  assert.equal(next.state.isCaptureReady, false);
  await f.port.send("ST,NT,+0003500\r");
  assert.equal(next.state.currentWeightKg, 3.5);
  await next.forgetConnection();
  await next.destroy();
  reload.selectMode("ble");
  assert.equal(reload.format.framing, "ble");
  assert.equal(reload.format.decimals, "2");
  const last = create(reload);
  assert.equal(await last.restoreAuthorizedConnection(), true);
  assert.equal(last.state.currentWeightKg, null);
  assert.equal(bleRestores, 1);
  assert.equal(blePickers, 1);
  assert.equal(f.requests, 1);
});

test("una búsqueda BLE que termina tarde no interrumpe la conexión serial elegida", async t => {
  const f = serialFixture(t);
  const { device, characteristic } = bleDevice("guardada", "0000ffe0");
  f.prefs.selectMode("ble");
  const first = f.prefs.createController({ navigator: { bluetooth: { requestDevice: async () => device } } });
  await first.connectBle();
  await first.destroy();
  let resolveConnection;
  device.gatt.connect = () => new Promise(resolve => {
    resolveConnection = () => { device.gatt.connected = true; resolve(device.gatt); };
  });
  const old = f.prefs.createController({ navigator: { bluetooth: { getDevices: async () => [device] } } });
  const pending = old.restoreAuthorizedConnection();
  await settle();
  assert.equal(old.state.isConnecting, true);
  f.prefs.selectMode("serial");
  const closing = old.destroy();
  const serial = f.create();
  assert.equal(await serial.connectSerial(), true);
  await f.port.send("ST,NT,+2 kg\r");
  resolveConnection();
  assert.equal(await pending, false);
  await closing;
  characteristic.send("ST,NT,+3 kg\r");
  assert.equal(device.gatt.connected, false);
  assert.equal(serial.state.currentWeightKg, 2);
  assert.equal(receptionScalePreferences(7, {}, f.storage).mode, "serial");
});

test("al actualizar, conserva la conexión BLE de recepción y los baudios anteriores de serial", async t => {
  const storage = memory();
  const key = "sistema-pollos-product-reception-scale-v1-branch-1";
  storage.setItem(key, JSON.stringify({ autoConnectMode: "ble", bleDeviceId: "propia", serialOptions: { baudRate: 1200 } }));
  storage.setItem(key + "-format", JSON.stringify({ framing: "ble", service: "FFE0", characteristic: "FFE1" }));
  const prefs = receptionScalePreferences(1, {}, storage);
  assert.equal(prefs.mode, "ble");
  const ble = prefs.createController({ navigator: {} });
  t.after(() => ble.destroy());
  assert.equal(ble.state.bleDeviceId, "propia");
  assert.equal(prefs.format.framing, "ble");
  prefs.selectMode("serial");
  const serial = prefs.createController({ navigator: {} });
  t.after(() => serial.destroy());
  assert.equal(serial.state.autoConnectMode, null);
  assert.equal(serial.state.serialOptions.baudRate, 1200);
  assert.equal(prefs.format.framing, "auto");
  assert.equal(prefs.format.service, "");
  assert.throws(() => prefs.selectMode("otro"), /BLE o Serial/);
  assert.equal(receptionScalePreferences(1, {}, storage).mode, "serial");
});

test("BLE recupera por ID el perfil de texto personalizado y tolera que readValue falle", async t => {
  const storage = memory();
  const { device, characteristic } = bleDevice("elegida", "0000ab12", { notify: true, read: true });
  const other = bleDevice("mismo-nombre", "0000ab12").device;
  let requests = 0;
  const bluetooth = {
    requestDevice({ optionalServices }) {
      requests++;
      assert.ok(optionalServices.includes("0000ab12-0000-1000-8000-00805f9b34fb"));
      return device;
    },
    getDevices: async () => [other, device]
  };
  const options = { navigator: { bluetooth }, secureContext: true };
  const prefs = receptionScalePreferences(1, {}, storage);
  prefs.selectMode("ble");
  prefs.saveFormat({ service: "AB12", characteristic: "AB13" });
  const first = prefs.createController(options);
  t.after(() => first.destroy());
  assert.equal(await first.connectBle(), true);
  characteristic.send("ST,NT,000");
  assert.equal(first.state.isCaptureReady, false);
  characteristic.send("2.350kg\r");
  assert.equal(first.state.currentWeightKg, 2.35);
  await first.destroy();
  assert.equal(device.gatt.connected, false);
  const next = receptionScalePreferences(1, {}, storage).createController(options);
  t.after(() => next.destroy());
  assert.equal(await next.restoreAuthorizedConnection(), true);
  assert.equal(other.gatt.connected, false);
  assert.equal(requests, 1);
  assert.equal(next.state.isCaptureReady, false);
  characteristic.send("ST,NT,007.250 kg\n");
  assert.equal(next.state.currentWeightKg, 7.25);
  assert.equal(next.state.connectionMode, "ble");
});

test("BLE de texto sin salto de línea admite paquetes repetidos y el modo de una notificación por peso", async t => {
  for (const format of [{}, { framing: "ble", transmission: "single" }]) {
    const { device, characteristic } = bleDevice("uart", "0000ffe0");
    const prefs = receptionScalePreferences(3, {}, memory());
    prefs.selectMode("ble");
    prefs.saveFormat(format);
    const scale = prefs.createController({ navigator: { bluetooth: { requestDevice: async () => device } }, secureContext: true });
    t.after(() => scale.destroy());
    assert.equal(await scale.connectBle(), true);
    characteristic.send("+0001.750kg");
    if (!format.framing) {
      assert.equal(scale.state.isCaptureReady, false);
      characteristic.send("+0001.750kg");
    }
    assert.equal(scale.state.currentWeightKg, 1.75);
    assert.equal(scale.state.readingRaw, "+0001.750kg");
    assert.equal(scale.state.isCaptureReady, true);
    await scale.disconnect();
  }
});

test("sin getDevices, BLE reutiliza el dispositivo al volver desde la caché y respeta el permiso al recargar", async t => {
  const { device, characteristic } = bleDevice("sig", "0000181d");
  const storage = memory();
  let requests = 0;
  const options = { navigator: { bluetooth: { requestDevice() { requests++; return device; } } }, secureContext: true };
  const prefs = receptionScalePreferences(1, {}, storage);
  prefs.selectMode("ble");
  const first = prefs.createController(options);
  await first.connectBle();
  await first.destroy();
  const next = prefs.createController(options);
  t.after(() => next.destroy());
  assert.equal(await next.restoreAuthorizedConnection(), true);
  characteristic.send(new Uint8Array([0, 0xc4, 0x09]));
  assert.equal(next.state.currentWeightKg, 12.5);
  characteristic.send(new Uint8Array([0, 0xff, 0xff, 0x31, 0x32]));
  assert.equal(next.state.isCaptureReady, false);
  await next.destroy();
  const reload = receptionScalePreferences(1, {}, storage).createController(options);
  t.after(() => reload.destroy());
  assert.equal(await reload.restoreAuthorizedConnection(), false);
  assert.equal(reload.state.bleDeviceId, "sig");
  assert.equal(requests, 1);
});
